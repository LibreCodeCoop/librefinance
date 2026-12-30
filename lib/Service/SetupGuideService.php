<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\Domain\Setup\SetupChecklist;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;

/**
 * The first-setup checklist of one person in one workspace. The steps are done
 * when the workspace has the records; only the person's own choices (purpose,
 * skipped steps, hidden) are stored, in the Nextcloud per-user app config.
 */
final class SetupGuideService {
    private const APP = 'librefinance';
    private const KEY = 'setup_guide_';
    /** Account created with every workspace (SpaceService::create). */
    private const SEEDED_CASH = '1000';

    public function __construct(private AccessService $access, private IConfig $config, private IDBConnection $db) {}

    /** @return array{purpose:string,hidden:bool,steps:list<array{id:string,done:bool,skipped:bool}>} */
    public function read(int $spaceId): array {
        $role = $this->access->requireFinancialCapability($spaceId, 'workspace.read');
        $done = $this->done($spaceId);
        $stored = json_decode($this->config->getUserValue($this->access->uid(), self::APP, self::KEY . $spaceId, ''), true);
        $stored = is_array($stored) ? $stored : [];
        try {
            $purpose = SetupChecklist::purpose((string)($stored['purpose'] ?? ''));
            $skipped = SetupChecklist::skipped((array)($stored['skipped'] ?? []));
        } catch (DomainException) {
            $purpose = $this->kind($spaceId) === 'personal' ? 'personal' : 'organization';
            $skipped = [];
        }
        return [
            'purpose' => $purpose,
            // A workspace already in use does not get a checklist that nobody asked for.
            'hidden' => (bool)($stored['hidden'] ?? $done['entry']),
            'steps' => SetupChecklist::steps($purpose, $role, $done, $skipped),
        ];
    }

    /**
     * @param array<mixed> $skipped
     * @return array{purpose:string,hidden:bool,steps:list<array{id:string,done:bool,skipped:bool}>}
     */
    public function save(int $spaceId, string $purpose, bool $hidden, array $skipped): array {
        $this->access->requireFinancialCapability($spaceId, 'workspace.read');
        $this->config->setUserValue($this->access->uid(), self::APP, self::KEY . $spaceId, json_encode([
            'purpose' => SetupChecklist::purpose($purpose),
            'hidden' => $hidden,
            'skipped' => SetupChecklist::skipped($skipped),
        ], JSON_THROW_ON_ERROR));
        return $this->read($spaceId);
    }

    /** @return array<string,bool> */
    private function done(int $spaceId): array {
        return [
            'company' => $this->has('lf_companies', $spaceId, ['active' => true]),
            'account' => $this->has('lf_accounts', $spaceId, ['active' => true, 'is_bank' => true],
                static fn(IQueryBuilder $q) => $q->expr()->neq('code', $q->createNamedParameter(self::SEEDED_CASH))),
            'opening' => $this->has('lf_journals', $spaceId, [],
                static fn(IQueryBuilder $q) => $q->expr()->like('external_key', $q->createNamedParameter('opening:%'))),
            'categories' => $this->has('lf_categories', $spaceId, ['active' => true]),
            'contacts' => $this->has('lf_contacts', $spaceId, ['active' => true]),
            'people' => $this->has('lf_members', $spaceId, [],
                static fn(IQueryBuilder $q) => $q->expr()->neq('role', $q->createNamedParameter('owner')))
                || $this->has('lf_group_grants', $spaceId, []),
            'entry' => $this->has('lf_journals', $spaceId, [],
                static fn(IQueryBuilder $q) => $q->expr()->notLike('external_key', $q->createNamedParameter('opening:%'))),
        ];
    }

    /**
     * @param array<string,bool> $flags
     * @param ?callable(IQueryBuilder):string $condition
     */
    private function has(string $table, int $spaceId, array $flags, ?callable $condition = null): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('space_id')->from($table)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        foreach ($flags as $column => $value) {
            $q->andWhere($q->expr()->eq($column, $q->createNamedParameter($value, IQueryBuilder::PARAM_BOOL)));
        }
        if ($condition !== null) {
            $q->andWhere($condition($q));
        }
        return $q->executeQuery()->fetchOne() !== false;
    }

    private function kind(int $spaceId): string {
        $q = $this->db->getQueryBuilder();
        $q->select('kind')->from('lf_spaces')
            ->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return (string)$q->executeQuery()->fetchOne();
    }
}
