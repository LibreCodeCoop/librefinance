<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use OCA\LibreFinance\Domain\Accounting\AccountHierarchy;
use OCA\LibreFinance\Domain\Accounting\AccountNature;
use OCA\LibreFinance\Domain\Accounting\BuiltinAccountTemplates;
use OCA\LibreFinance\PublicAPI\AccountTemplateInterface;
use OCA\LibreFinance\PublicAPI\RegisterAccountTemplatesEvent;
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;

/**
 * Installed chart of accounts templates: the built-in starters plus those that
 * enabled apps register through RegisterAccountTemplatesEvent. Each template
 * is returned as a plain array: id, version, appId, label, mappingsValidFrom
 * and accounts (with optional nature and mappings).
 */
class AccountTemplateRegistry {
    public const MAX_MAPPINGS_PER_ACCOUNT = 5;
    private const ID_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,63}$/D';

    /** @var array<string, array<string,mixed>>|null */
    private ?array $cache = null;

    public function __construct(
        private IEventDispatcher $events,
        private IAppManager $apps,
    ) {}

    /** @return array<string, array<string,mixed>> built-ins first, then registered templates by id */
    public function all(): array {
        if ($this->cache === null) {
            $event = new RegisterAccountTemplatesEvent();
            $this->events->dispatchTyped($event);
            $this->cache = self::evaluate(
                $event->templates(),
                fn (string $appId): bool => $this->apps->isEnabledForUser($appId),
                $event->overflowed(),
            );
        }
        return $this->cache;
    }

    /** @return array<string,mixed>|null */
    public function get(string $id): ?array {
        return $this->all()[$id] ?? null;
    }

    /**
     * Pure classification. Built-in ids are reserved. Duplicated ids refuse
     * every claimant; invalid templates, templates whose descriptor throws and
     * templates of disabled apps are dropped; an overflow keeps only built-ins.
     *
     * @param list<AccountTemplateInterface> $templates
     * @param callable(string):bool $appEnabled
     * @return array<string, array<string,mixed>>
     */
    public static function evaluate(array $templates, callable $appEnabled, bool $overflowed): array {
        $result = [];
        foreach (BuiltinAccountTemplates::all() as $builtin) {
            $result[$builtin['id']] = $builtin;
        }
        if ($overflowed) {
            return $result;
        }
        $byId = [];
        $count = [];
        foreach ($templates as $template) {
            $normalized = self::normalize($template);
            if ($normalized === null || isset($result[$normalized['id']])) {
                continue;
            }
            $count[$normalized['id']] = ($count[$normalized['id']] ?? 0) + 1;
            $byId[$normalized['id']] = $normalized;
        }
        ksort($byId, SORT_STRING);
        foreach ($byId as $id => $normalized) {
            if ($count[$id] === 1 && $appEnabled($normalized['appId'])) {
                $result[$id] = $normalized;
            }
        }
        return $result;
    }

    /** @return array<string,mixed>|null null when the descriptor is unusable */
    private static function normalize(AccountTemplateInterface $template): ?array {
        try {
            $id = $template->id();
            $appId = $template->appId();
            $accounts = $template->accounts();
            $normalized = ['id' => $id, 'version' => $template->version(), 'appId' => $appId,
                'label' => $template->label(), 'mappingsValidFrom' => null, 'accounts' => $accounts];
            if (preg_match(self::ID_PATTERN, $id) !== 1 || $appId === '' || $appId === BuiltinAccountTemplates::APP_ID) {
                return null;
            }
            AccountHierarchy::previewTemplate($normalized);
            $hasMappings = false;
            foreach ($accounts as $account) {
                $hasMappings = self::checkExtras($account) || $hasMappings;
            }
            if ($hasMappings) {
                $from = $template->mappingsValidFrom();
                if (!self::isDate($from)) {
                    return null;
                }
                $normalized['mappingsValidFrom'] = $from;
            }
            return $normalized;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Validate the optional nature and mappings of one template account.
     * @param array<string,mixed> $account
     * @return bool whether the account carries mappings
     */
    private static function checkExtras(array $account): bool {
        $nature = $account['nature'] ?? null;
        if ($nature !== null) {
            if (!is_string($nature)) {
                throw new \DomainException('invalid_account_nature');
            }
            AccountNature::assertValid($nature);
        }
        $mappings = $account['mappings'] ?? [];
        if (!is_array($mappings) || count($mappings) > self::MAX_MAPPINGS_PER_ACCOUNT) {
            throw new \DomainException('invalid_template_mapping');
        }
        foreach ($mappings as $scheme => $code) {
            if (!is_string($scheme) || preg_match(self::ID_PATTERN, $scheme) !== 1
                || !is_string($code) || trim($code) === '' || strlen(trim($code)) > 64) {
                throw new \DomainException('invalid_template_mapping');
            }
        }
        return $mappings !== [];
    }

    private static function isDate(mixed $value): bool {
        if (!is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) !== 1) {
            return false;
        }
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }
}
