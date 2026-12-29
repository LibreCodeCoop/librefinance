<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DateTimeImmutable;
use DomainException;
use OCA\LibreFinance\Domain\Accounting\AccountHierarchy;
use OCA\LibreFinance\Domain\Accounting\AccountNature;
use OCA\LibreFinance\Domain\Accounting\CashFlowActivity;
use OCP\DB\Exception as DatabaseException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Account reporting nature and mappings of accounts to external code schemes.
 *
 * Reads need accounts.read; changes need accounts.manage and are audited.
 * Nothing here touches postings or balances. For one account and scheme the
 * validity ranges (inclusive calendar days) never overlap.
 */
class AccountMappingService {
    public const PAGE_SIZE = 200;
    private const TABLE = 'lf_account_mappings';

    public function __construct(
        private IDBConnection $db,
        private WriteService $writer,
        private AccessService $access,
        private AccountSchemeRegistry $schemes,
    ) {}

    /** @return list<array{id:string,label:string,appId:string}> */
    public function schemes(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.read');
        $result = [];
        foreach ($this->schemes->all() as $scheme) {
            $result[] = ['id' => $scheme->id(), 'label' => $scheme->label(), 'appId' => $scheme->appId()];
        }
        return $result;
    }

    /** @return array{mappings:list<array<string,mixed>>,nextAfterId:?int} */
    public function list(int $spaceId, ?string $scheme = null, ?int $accountId = null, int $afterId = 0): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.read');
        if ($afterId < 0) {
            throw new DomainException('invalid_cursor');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::TABLE)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')->setMaxResults(self::PAGE_SIZE + 1);
        if ($scheme !== null && $scheme !== '') {
            $q->andWhere($q->expr()->eq('scheme', $q->createNamedParameter($scheme)));
        }
        if ($accountId !== null) {
            $q->andWhere($q->expr()->eq('account_id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
        }
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > self::PAGE_SIZE;
        $rows = array_slice($rows, 0, self::PAGE_SIZE);
        return [
            'mappings' => array_map(fn (array $r): array => $this->cast($r), $rows),
            'nextAfterId' => $more ? (int)end($rows)['id'] : null,
        ];
    }

    /** @return array<string,mixed> */
    public function create(int $spaceId, int $accountId, string $scheme, string $code, string $validFrom,
        ?string $validThrough = null): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        $descriptor = $this->schemes->get($scheme);
        if ($descriptor === null) {
            throw new DomainException('account_scheme_not_found');
        }
        $code = trim($code);
        if (!$descriptor->isValidCode($code)) {
            throw new DomainException('invalid_account_scheme_code');
        }
        self::assertDate($validFrom);
        if ($validThrough !== null && $validThrough !== '') {
            self::assertDate($validThrough);
            if ($validThrough < $validFrom) {
                throw new DomainException('invalid_mapping_period');
            }
        } else {
            $validThrough = null;
        }
        $this->db->beginTransaction();
        try {
            $this->requireAccount($spaceId, $accountId);
            if ($this->overlaps($spaceId, $accountId, $scheme, $validFrom, $validThrough)) {
                throw new DomainException('account_mapping_overlap');
            }
            try {
                $this->writer->insert(self::TABLE, [
                    'space_id' => $spaceId, 'account_id' => $accountId, 'scheme' => $scheme, 'code' => $code,
                    'valid_from' => $validFrom, 'valid_through' => $validThrough,
                    'created_by' => $this->access->uid(), 'created_at' => time(),
                ]);
            } catch (DatabaseException $e) {
                if ($e->getReason() === DatabaseException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                    throw new DomainException('account_mapping_overlap', previous: $e);
                }
                throw $e;
            }
            $id = (int)$this->db->lastInsertId('*PREFIX*' . self::TABLE);
            $this->audit($spaceId, 'account.mapping.created', $id);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->cast($this->row($spaceId, $id));
    }

    /** @return array{deleted:bool,id:int} */
    public function delete(int $spaceId, int $mappingId): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        $this->db->beginTransaction();
        try {
            $this->row($spaceId, $mappingId);
            $q = $this->db->getQueryBuilder();
            $q->delete(self::TABLE)
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($mappingId, IQueryBuilder::PARAM_INT)))
                ->executeStatement();
            $this->audit($spaceId, 'account.mapping.deleted', $mappingId);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return ['deleted' => true, 'id' => $mappingId];
    }

    /**
     * Store or clear (null) the nature override of an account.
     * @return array{id:int,nature:string,natureOverride:?string}
     */
    public function setNature(int $spaceId, int $accountId, ?string $nature): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        $override = ($nature === null || $nature === '') ? null : AccountNature::assertValid($nature);
        $this->db->beginTransaction();
        try {
            $account = $this->requireAccount($spaceId, $accountId);
            $this->writer->update('lf_accounts', ['nature' => $override],
                ['space_id' => $spaceId, 'id' => $accountId]);
            $this->audit($spaceId, 'account.nature.updated', $accountId, 'account');
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return ['id' => $accountId, 'nature' => AccountNature::effective((string)$account['class'], $override),
            'natureOverride' => $override];
    }

    /**
     * Store the activity of an account in the cash flow statement.
     * @return array{id:int,cashFlowActivity:string}
     */
    public function setCashFlowActivity(int $spaceId, int $accountId, string $activity): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        $stored = CashFlowActivity::stored($activity);
        $this->db->beginTransaction();
        try {
            $account = $this->requireAccount($spaceId, $accountId);
            if ((string)$account['kind'] !== AccountHierarchy::KIND_LEAF || (bool)$account['is_bank']) {
                throw new DomainException('account_without_cash_flow_activity');
            }
            $this->writer->update('lf_accounts', ['cash_flow_activity' => $stored],
                ['space_id' => $spaceId, 'id' => $accountId]);
            $this->audit($spaceId, 'account.cash_flow_activity.updated', $accountId, 'account');
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return ['id' => $accountId, 'cashFlowActivity' => $activity];
    }

    /**
     * Active leaf accounts without a mapping of the scheme valid on the date.
     * @return array{scheme:string,date:string,leafAccounts:int,mapped:int,unmapped:list<array{id:int,code:string,name:string}>}
     */
    public function completeness(int $spaceId, string $scheme, string $date): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.read');
        if ($this->schemes->get($scheme) === null) {
            throw new DomainException('account_scheme_not_found');
        }
        self::assertDate($date);
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'code', 'name')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('kind', $q->createNamedParameter(AccountHierarchy::KIND_LEAF)))
            ->andWhere($q->expr()->eq('active', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->orderBy('code', 'ASC');
        $leaves = $q->executeQuery()->fetchAllAssociative();
        $m = $this->db->getQueryBuilder();
        $m->selectDistinct('account_id')->from(self::TABLE)
            ->where($m->expr()->eq('space_id', $m->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($m->expr()->eq('scheme', $m->createNamedParameter($scheme)))
            ->andWhere($m->expr()->lte('valid_from', $m->createNamedParameter($date)))
            ->andWhere($m->expr()->orX(
                $m->expr()->isNull('valid_through'),
                $m->expr()->gte('valid_through', $m->createNamedParameter($date)),
            ));
        $mapped = [];
        foreach ($m->executeQuery()->fetchFirstColumn() as $id) {
            $mapped[(int)$id] = true;
        }
        $unmapped = [];
        foreach ($leaves as $leaf) {
            if (!isset($mapped[(int)$leaf['id']])) {
                $unmapped[] = ['id' => (int)$leaf['id'], 'code' => (string)$leaf['code'], 'name' => (string)$leaf['name']];
            }
        }
        return ['scheme' => $scheme, 'date' => $date, 'leafAccounts' => count($leaves),
            'mapped' => count($leaves) - count($unmapped), 'unmapped' => $unmapped];
    }

    /** @return array<string,mixed> */
    private function requireAccount(int $spaceId, int $accountId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'class', 'nature', 'kind', 'is_bank')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
        // Serializes concurrent mapping changes of one account (SQLite serializes writers).
        if ($this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
            $q->forUpdate();
        }
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new DomainException('account_not_found');
        }
        return $row;
    }

    /** @return array<string,mixed> */
    private function row(int $spaceId, int $mappingId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::TABLE)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($mappingId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new DomainException('account_mapping_not_found');
        }
        return $row;
    }

    private function overlaps(int $spaceId, int $accountId, string $scheme, string $from, ?string $through): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from(self::TABLE)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('account_id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('scheme', $q->createNamedParameter($scheme)))
            // Existing range ends on or after the new start (or is open-ended)...
            ->andWhere($q->expr()->orX(
                $q->expr()->isNull('valid_through'),
                $q->expr()->gte('valid_through', $q->createNamedParameter($from)),
            ))
            ->setMaxResults(1);
        if ($through !== null) {
            // ...and starts on or before the new end.
            $q->andWhere($q->expr()->lte('valid_from', $q->createNamedParameter($through)));
        }
        return $q->executeQuery()->fetchAssociative() !== false;
    }

    /** @return array<string,mixed> */
    private function cast(array $row): array {
        $scheme = $this->schemes->get((string)$row['scheme']);
        $code = (string)$row['code'];
        return [
            'id' => (int)$row['id'],
            'accountId' => (int)$row['account_id'],
            'scheme' => (string)$row['scheme'],
            'schemeInstalled' => $scheme !== null,
            'code' => $code,
            'codeLabel' => $scheme?->describeCode($code),
            'validFrom' => (string)$row['valid_from'],
            'validThrough' => $row['valid_through'] === null ? null : (string)$row['valid_through'],
        ];
    }

    private static function assertDate(string $date): void {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new DomainException('invalid_date');
        }
    }

    private function audit(int $spaceId, string $action, int $entityId, string $entity = 'account_mapping'): void {
        $this->writer->insert('lf_audit', [
            'space_id' => $spaceId, 'actor_uid' => $this->access->uid(), 'action' => $action,
            'entity' => $entity, 'entity_id' => $entityId, 'occurred_at' => time(),
        ]);
    }
}
