<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\PublicAPI\RegisterModulesEvent;
use OCA\LibreFinance\PublicAPI\ModuleDescriptor;
use OCP\App\IAppManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\IDBConnection;

final class ModuleService {
    /** Built-in modules a workspace only sees after a manager turns them on. */
    private const OFF_BY_DEFAULT = ['librefinance_stock'];

    public function __construct(
        private AccessService $access,
        private IEventDispatcher $events,
        private IAppManager $apps,
        private IUserSession $session,
        private IURLGenerator $urls,
        private IDBConnection $db,
        private WriteService $write,
        private SaasPolicyRuntimeGate $policies,
    ) {}

    /** @return array<string,ModuleDescriptor> */
    private function discover(): array {
        $event = new RegisterModulesEvent();
        $this->events->dispatchTyped($event);
        $user = $this->session->getUser();
        $enabled = $user !== null ? $this->apps->getEnabledAppsForUser($user) : [];
        $internal = [
            'librefinance_banking' => new ModuleDescriptor(
                'librefinance_banking', 'Banking and reconciliation',
                'Bank statements, transfers and reconciliation',
                'librefinance.page.index'),
            'librefinance_obligations' => new ModuleDescriptor(
                'librefinance_obligations', 'Payables and receivables',
                'Bills, obligations, due dates and settlements',
                'librefinance.page.index'),
            'librefinance_invoicing' => new ModuleDescriptor(
                'librefinance_invoicing', 'Sales, purchases and taxes',
                'Commercial invoices and jurisdiction-specific tax rules',
                'librefinance.page.index'),
            'librefinance_reports' => new ModuleDescriptor(
                'librefinance_reports', 'Financial reports',
                'Profit and loss, cash flow, trial balance and saved reports',
                'librefinance.page.index'),
            'librefinance_stock' => new ModuleDescriptor(
                'librefinance_stock', 'Stock control',
                'Quantities of the products, stock in and out, and minimum quantities',
                'librefinance.page.index'),
            'librefinance_import' => new ModuleDescriptor(
                'librefinance_import', 'Data import and migration',
                'Approved imports, source identity mapping and reconciliation',
                'librefinance.page.index', 'manager'),
        ];
        // A legacy optional app might still be enabled during a developer
        // upgrade. It must never shadow a built-in domain or its permissions.
        $external = array_filter($event->modules(), static fn(ModuleDescriptor $d): bool =>
            $d->isCompatible() && in_array($d->appId, $enabled, true) && !isset($internal[$d->appId]));
        return $internal + $external;
    }

    /** @return array<string,mixed> */
    public function listForSpace(int $spaceId): array {
        $role = $this->access->requireRole($spaceId, 'viewer');
        $modules = [];
        foreach ($this->discover() as $id => $module) {
            if (AccessService::rank($role) < AccessService::rank($module->requiredRole)) {
                continue;
            }
            $blockedByPolicy = $this->blockedByPolicy($spaceId, $id);
            $modules[] = [
                'id' => $id,
                'name' => $module->name,
                'description' => $module->description,
                'requiredRole' => $module->requiredRole,
                'contractVersion' => $module->contractVersion,
                'enabled' => $this->enabledInSpace($spaceId, $id, $blockedByPolicy),
                // This is informational only; requireEnabled re-checks server policy.
                'blockedByPolicy' => $blockedByPolicy,
                'url' => $this->urls->linkToRoute($module->routeName, ['spaceId' => $spaceId]),
            ];
        }
        return ['modules' => $modules];
    }

    public function requireEnabled(int $spaceId, string $moduleId, string $role = 'viewer'): void {
        // Enforce both the endpoint role and the module's registered minimum.
        // Hiding a module from the UI is never a substitute for PHP authorization.
        $actualRole = $this->access->requireRole($spaceId, $role);
        $this->requireInstalledAndEnabled($spaceId, $moduleId, $actualRole);
    }

    /** Core operation-level gate; retain the module's own minimum and policy. */
    public function requireEnabledForCapability(int $spaceId, string $moduleId, string $capability): void {
        $actualRole = $this->access->requireFinancialCapability($spaceId, $capability);
        $this->requireInstalledAndEnabled($spaceId, $moduleId, $actualRole);
        // A caller's module must not substitute for the domain whose data
        // or migration operation it requests through the public FinanceApi.
        $domain = match ($capability) {
            'reports.read', 'reports.manage', 'reports.analyze', 'reports.export' => 'librefinance_reports',
            'imports.read', 'imports.apply' => 'librefinance_import',
            default => null,
        };
        if ($domain !== null && $domain !== $moduleId) {
            $this->requireInstalledAndEnabled($spaceId, $domain, $actualRole);
        }
    }

    private function requireInstalledAndEnabled(int $spaceId, string $moduleId, string $actualRole): void {
        $module = $this->discover()[$moduleId] ?? null;
        if ($module === null) {
            throw new DomainException('module_not_found');
        }
        if (AccessService::rank($actualRole) < AccessService::rank($module->requiredRole)) {
            throw new DomainException('permission_denied');
        }
        if (!$this->enabledInSpace($spaceId, $moduleId)) {
            throw new DomainException('module_disabled');
        }
    }

    /** Whether a module is installed and enabled in a space, for a caller whose own access was checked another way. */
    public function isEnabledInSpace(int $spaceId, string $moduleId): bool {
        return isset($this->discover()[$moduleId]) && $this->enabledInSpace($spaceId, $moduleId);
    }

    public function toggle(int $spaceId, string $id, bool $enabled): array {
        $this->access->requireFinancialCapability($spaceId, 'modules.configure');
        if (!isset($this->discover()[$id])) {
            throw new DomainException('module_not_found');
        }
        $key = ['space_id' => $spaceId, 'module_id' => $id];
        $values = ['enabled' => $enabled ? 1 : 0];
        if ($this->flagExists($spaceId, $id)) {
            $this->write->update('lf_module_flags', $values, $key);
        } else {
            try {
                $this->write->insert('lf_module_flags', $key + $values);
            } catch (\OCP\DB\Exception $e) {
                // Another request may have created the same unique flag after
                // our read. Only recover when the precise scoped row exists;
                // preserve unrelated database errors and recheck authority.
                if ($e->getReason() !== \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION
                    || !$this->flagExists($spaceId, $id)) {
                    throw $e;
                }
                $this->access->requireFinancialCapability($spaceId, 'modules.configure');
                if (!isset($this->discover()[$id])) {
                    throw new DomainException('module_not_found');
                }
                $this->write->update('lf_module_flags', $values, $key);
            }
        }
        // Return the effective state, not a misleading 'enabled' response
        // when an ancestor policy still prohibits the module.
        $blockedByPolicy = $this->blockedByPolicy($spaceId, $id);
        return ['id' => $id, 'enabled' => $this->enabledInSpace($spaceId, $id, $blockedByPolicy),
            'blockedByPolicy' => $blockedByPolicy];
    }

    private function flagExists(int $spaceId, string $id): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_module_flags')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('module_id', $q->createNamedParameter($id)));
        return $q->executeQuery()->fetchOne() !== false;
    }

    /** Does not grant access or reveal a parent's confidential settings. */
    private function blockedByPolicy(int $spaceId, string $id): bool {
        $policy = match ($id) {
            'librefinance_import' => 'imports.enabled',
            'librefinance_reports' => 'modules.reports.enabled',
            'librefinance_nfse' => 'regional.nfseDrafts.enabled',
            default => null,
        };
        return $policy !== null
            && $this->policies->workspace($spaceId, $policy)['effectiveValue'] !== true;
    }

    private function enabledInSpace(int $spaceId, string $id, ?bool $blockedByPolicy = null): bool {
        // Runtime policy and local flags both restrict access. Backend gates
        // always re-resolve policy unless a single response already resolved it.
        if (($blockedByPolicy ?? $this->blockedByPolicy($spaceId, $id)) === true) {
            return false;
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'enabled')->from('lf_module_flags')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('module_id', $q->createNamedParameter($id)));
        $found = $q->executeQuery()->fetchAssociative();
        return $found === false ? !in_array($id, self::OFF_BY_DEFAULT, true) : (bool)$found['enabled'];
    }
}
