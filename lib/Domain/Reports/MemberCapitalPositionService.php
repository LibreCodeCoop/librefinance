<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Reports;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\AccountHierarchy;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\FiscalPeriodService;
use OCA\LibreFinance\Service\LedgerService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Imported member capital positions (cota parte): what each member subscribed and paid in up to a date.
 *
 * Each position is ONE historical journal on its date (key hmcp:...), debit-positive legs: the unpaid
 * subscribed capital account (contra equity) +(subscribed - paid in), the subscribed capital account
 * -subscribed and the counter account +paid in (the paid-in cash is already in the imported opening
 * balances, so the counter is normally the opening equity account). The subscribed and unpaid postings are
 * attributed to the member in lf_member_equity (capital, annual, competence = position month) with the
 * evidence id "import:<key>", which the member equity report accepts while this position exists: the
 * member's net capital in that report is the paid-in amount.
 *
 * Every reason NOT to post is decided by a read-only preflight (a failure inside the nested ledger
 * transaction would make the import transaction rollback-only). An exact replay writes nothing; a
 * different payload under the same source identity is reported as member_capital_conflict, never
 * overwritten.
 */
final class MemberCapitalPositionService {
    public const KEY_PREFIX = 'hmcp:';
    public const EVIDENCE_PREFIX = 'import:';
    private const MODULE = 'librefinance_reports';
    private const MAX_MINOR = 9000000000000;
    public const PAGE_SIZE = 200;
    private const DATE = '/\A(?!0000)[0-9]{4}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12][0-9]|3[01])\z/';

    public function __construct(
        private FinanceApi $finance,
        private IDBConnection $db,
        private LedgerService $ledger,
        private FiscalPeriodService $periods,
        private AccessService $access,
    ) {}

    /** Deterministic journal key of one source position (53 characters, ledger key alphabet). */
    public static function key(string $system, string $companyId, string $sourceId): string {
        return self::KEY_PREFIX . substr(hash('sha256', json_encode(['librefinance.member-capital-position.v1',
            $system, $companyId, $sourceId], JSON_THROW_ON_ERROR)), 0, 48);
    }

    /**
     * Import mapped positions inside the caller's transaction.
     *
     * @param list<array{key:string,sourceSystem:string,sourceId:string,contactId:?int,asOf:string,
     *     sourceCompanyId:string,subscribedMinor:int,paidInMinor:int,currency:string,subscribedAccountCode:string,
     *     unpaidAccountCode:string,counterAccountCode:string,memo:string}> $rows
     * @return array{created:int,replayed:int,unresolved:list<array{sourceId:string,reason:string}>}
     */
    public function importHistorical(int $spaceId, array $rows): array {
        $out = ['created' => 0, 'replayed' => 0, 'unresolved' => []];
        if ($rows === []) {
            return $out;
        }
        if (($denied = $this->permissionReason($spaceId)) !== null) {
            foreach ($rows as $row) {
                $out['unresolved'][] = ['sourceId' => (string)$row['sourceId'], 'reason' => $denied];
            }
            return $out;
        }
        $functional = $this->spaceCurrency($spaceId);
        $codes = [];
        foreach ($rows as $row) {
            foreach (['subscribedAccountCode', 'unpaidAccountCode', 'counterAccountCode'] as $k) {
                $codes[(string)$row[$k]] = true;
            }
        }
        $accounts = $this->accountsByCode($spaceId, array_keys($codes));
        $contacts = $this->existingContacts($spaceId, array_values(array_filter(array_map(
            static fn(array $r): ?int => $r['contactId'] ?? null, $rows))));
        $customRequired = $this->journalCustomFieldRequired($spaceId);
        $uid = $this->access->uid();
        foreach ($rows as $row) {
            $sourceId = (string)$row['sourceId'];
            $reason = $this->rowReason($spaceId, $row, $accounts, $contacts, $functional, $customRequired, false);
            if ($reason !== null) {
                $out['unresolved'][] = ['sourceId' => $sourceId, 'reason' => $reason];
                continue;
            }
            $s = (int)$row['subscribedMinor'];
            $p = (int)$row['paidInMinor'];
            $subscribed = (int)$accounts[$row['subscribedAccountCode']]['id'];
            $unpaid = (int)$accounts[$row['unpaidAccountCode']]['id'];
            $counter = (int)$accounts[$row['counterAccountCode']]['id'];
            $legs = [$unpaid => $s - $p, $subscribed => -$s, $counter => $p];
            $existing = $this->position($spaceId, (string)$row['key']);
            if ($existing !== null) {
                $same = (int)$existing['contact_id'] === (int)$row['contactId']
                    && (string)$existing['as_of'] === (string)$row['asOf']
                    && (int)$existing['subscribed_minor'] === $s && (int)$existing['paid_in_minor'] === $p
                    && (string)$existing['currency'] === (string)$row['currency']
                    && $this->journalMatches($spaceId, (int)$existing['journal_id'], (string)$row['asOf'], $legs);
                if ($same) {
                    // A replay is never denied: a later period close or archived account does not refuse it.
                    $out['replayed']++;
                } else {
                    $out['unresolved'][] = ['sourceId' => $sourceId, 'reason' => 'member_capital_conflict'];
                }
                continue;
            }
            if ($this->journalIdByKey($spaceId, (string)$row['key']) !== null) {
                // A journal under this key without its position is never adopted or doubled.
                $out['unresolved'][] = ['sourceId' => $sourceId, 'reason' => 'member_capital_conflict'];
                continue;
            }
            $reason = $this->rowReason($spaceId, $row, $accounts, $contacts, $functional, $customRequired, true);
            if ($reason !== null) {
                $out['unresolved'][] = ['sourceId' => $sourceId, 'reason' => $reason];
                continue;
            }
            $ledgerLegs = [];
            foreach ($legs as $accountId => $amount) {
                if ($amount !== 0) {
                    $ledgerLegs[] = ['accountId' => $accountId, 'functionalMinor' => $amount, 'kind' => 'conversion'];
                }
            }
            $journal = $this->ledger->postHistoricalJournal($spaceId, (string)$row['asOf'], (string)$row['memo'],
                (string)$row['key'], $ledgerLegs);
            $journalId = (int)$journal['id'];
            $evidenceId = self::EVIDENCE_PREFIX . (string)$row['key'];
            $now = time();
            $i = $this->db->getQueryBuilder();
            $i->insert('lf_member_capital_positions')->values([
                'space_id' => $i->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                'contact_id' => $i->createNamedParameter((int)$row['contactId'], IQueryBuilder::PARAM_INT),
                'as_of' => $i->createNamedParameter((string)$row['asOf']),
                'subscribed_minor' => $i->createNamedParameter($s, IQueryBuilder::PARAM_INT),
                'paid_in_minor' => $i->createNamedParameter($p, IQueryBuilder::PARAM_INT),
                'currency' => $i->createNamedParameter((string)$row['currency']),
                'journal_id' => $i->createNamedParameter($journalId, IQueryBuilder::PARAM_INT),
                'evidence_id' => $i->createNamedParameter($evidenceId),
                'source_system' => $i->createNamedParameter((string)$row['sourceSystem']),
                'source_company_id' => $i->createNamedParameter((string)$row['sourceCompanyId']),
                'source_record_id' => $i->createNamedParameter($sourceId),
                'created_by' => $i->createNamedParameter($uid),
                'created_at' => $i->createNamedParameter($now, IQueryBuilder::PARAM_INT),
            ])->executeStatement();
            [$year, $month] = array_map('intval', explode('-', substr((string)$row['asOf'], 0, 7)));
            foreach ($this->postings($spaceId, $journalId) as $posting) {
                if ((int)$posting['account_id'] !== $subscribed && (int)$posting['account_id'] !== $unpaid) {
                    continue;
                }
                $a = $this->db->getQueryBuilder();
                $a->insert('lf_member_equity')->values([
                    'space_id' => $a->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                    'posting_id' => $a->createNamedParameter((int)$posting['id'], IQueryBuilder::PARAM_INT),
                    'contact_id' => $a->createNamedParameter((int)$row['contactId'], IQueryBuilder::PARAM_INT),
                    'competence_year' => $a->createNamedParameter($year, IQueryBuilder::PARAM_INT),
                    'competence_month' => $a->createNamedParameter($month, IQueryBuilder::PARAM_INT),
                    'classification' => $a->createNamedParameter('capital'),
                    'origin' => $a->createNamedParameter('annual'),
                    'evidence_id' => $a->createNamedParameter($evidenceId),
                    'created_by' => $a->createNamedParameter($uid),
                    'created_at' => $a->createNamedParameter($now, IQueryBuilder::PARAM_INT),
                ])->executeStatement();
            }
            $out['created']++;
        }
        usort($out['unresolved'], static fn(array $a, array $b): int => strcmp($a['sourceId'], $b['sourceId']));
        return $out;
    }

    /**
     * Evidence ids "import:<key>" of positions of this workspace (the member equity report treats them as
     * available evidence while the position exists).
     *
     * @param list<string> $evidenceIds
     * @return array<string,true>
     */
    public function availableImportEvidence(int $spaceId, array $evidenceIds): array {
        $ids = array_values(array_unique(array_filter($evidenceIds,
            static fn(string $id): bool => str_starts_with($id, self::EVIDENCE_PREFIX . self::KEY_PREFIX))));
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->select('evidence_id')->from('lf_member_capital_positions')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('evidence_id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
            foreach ($q->executeQuery()->fetchFirstColumn() as $id) {
                $out[(string)$id] = true;
            }
        }
        return $out;
    }

    /**
     * One keyset page of imported positions (member, subscribed, paid in, unpaid) and the workspace totals.
     *
     * @return array<string,mixed>
     */
    public function list(int $spaceId, int $afterId = 0, int $limit = self::PAGE_SIZE): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'reports.read');
        if ($afterId < 0) {
            throw new DomainException('invalid_cursor');
        }
        if ($limit < 1 || $limit > self::PAGE_SIZE) {
            throw new DomainException('invalid_limit');
        }
        $currency = $this->spaceCurrency($spaceId);
        $q = $this->db->getQueryBuilder();
        $q->select('m.id', 'm.contact_id', 'm.as_of', 'm.subscribed_minor', 'm.paid_in_minor', 'm.currency',
                'm.journal_id', 'm.source_system')
            ->selectAlias('c.name', 'contact_name')
            ->from('lf_member_capital_positions', 'm')
            ->leftJoin('m', 'lf_contacts', 'c', 'c.id = m.contact_id AND c.space_id = m.space_id')
            ->where($q->expr()->eq('m.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('m.id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('m.id', 'ASC')
            ->setMaxResults($limit + 1);
        $rows = $q->executeQuery()->fetchAllAssociative();
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $items = [];
        foreach ($rows as $r) {
            $s = (int)$r['subscribed_minor'];
            $p = (int)$r['paid_in_minor'];
            $items[] = ['id' => (int)$r['id'], 'contactId' => (int)$r['contact_id'],
                'contactName' => $r['contact_name'] === null ? null : (string)$r['contact_name'],
                'asOf' => (string)$r['as_of'], 'subscribedMinor' => (string)$s, 'paidInMinor' => (string)$p,
                'unpaidMinor' => (string)($s - $p), 'currency' => (string)$r['currency'],
                'journalId' => (int)$r['journal_id'], 'sourceSystem' => (string)$r['source_system']];
        }
        $t = $this->db->getQueryBuilder();
        $t->select($t->func()->count('id', 'n'))
            ->selectAlias($t->func()->sum('subscribed_minor'), 's')
            ->selectAlias($t->func()->sum('paid_in_minor'), 'p')
            ->from('lf_member_capital_positions')
            ->where($t->expr()->eq('space_id', $t->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $tot = $t->executeQuery()->fetchAssociative() ?: ['n' => 0, 's' => 0, 'p' => 0];
        $s = (int)($tot['s'] ?? 0);
        $p = (int)($tot['p'] ?? 0);
        return ['currency' => $currency,
            'currencyPrecision' => CurrencyMetadata::readMetadata($currency)['currencyPrecision'],
            'positions' => $items, 'hasMore' => $hasMore,
            'nextCursor' => $hasMore && $items !== [] ? $items[array_key_last($items)]['id'] : null,
            'totals' => ['count' => (int)($tot['n'] ?? 0), 'subscribedMinor' => (string)$s,
                'paidInMinor' => (string)$p, 'unpaidMinor' => (string)($s - $p)]];
    }

    private function permissionReason(int $spaceId): ?string {
        try {
            $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        } catch (DomainException $e) {
            if ($e->getMessage() !== 'permission_denied') {
                throw $e;
            }
            return 'ledger_permission_denied';
        }
        // Attributions in lf_member_equity are written only by holders of the member equity gate, as in
        // MemberEquityReportService::attribute(); decided before any ledger write.
        try {
            $this->finance->requireModuleCapability($spaceId, self::MODULE, 'reports.manage');
        } catch (DomainException $e) {
            if (!in_array($e->getMessage(), ['permission_denied', 'module_disabled', 'module_not_found'], true)) {
                throw $e;
            }
            return 'member_equity_permission_denied';
        }
        return null;
    }

    /**
     * @param array<string,array<string,mixed>> $accounts
     * @param array<int,true> $contacts
     */
    private function rowReason(int $spaceId, array $row, array $accounts, array $contacts, string $functional,
        bool $customRequired, bool $forWrite): ?string {
        $s = $row['subscribedMinor'] ?? null;
        $p = $row['paidInMinor'] ?? null;
        if (!is_int($s) || !is_int($p) || $s <= 0 || $p < 0 || $p > $s || $s > self::MAX_MINOR
            || preg_match(self::DATE, (string)($row['asOf'] ?? '')) !== 1) {
            return 'amount_invalid';
        }
        // The member equity report reads competence years 2000..2100 only (MemberEquityReportService).
        $year = (int)substr((string)$row['asOf'], 0, 4);
        if ($year < 2000 || $year > 2100) {
            return 'date_out_of_range';
        }
        $contactId = $row['contactId'] ?? null;
        if (!is_int($contactId) || !isset($contacts[$contactId])) {
            return 'contact_unmapped';
        }
        $roles = ['subscribedAccountCode' => 'equity', 'unpaidAccountCode' => 'equity', 'counterAccountCode' => null];
        $ids = [];
        foreach ($roles as $k => $class) {
            if (!isset($accounts[(string)($row[$k] ?? '')])) {
                return 'account_code_unmapped';
            }
        }
        foreach ($roles as $k => $class) {
            $a = $accounts[(string)$row[$k]];
            if (($forWrite && !(bool)$a['active']) || (bool)$a['is_bank']
                || ($a['kind'] ?? AccountHierarchy::KIND_LEAF) !== AccountHierarchy::KIND_LEAF
                || ($class !== null && (string)$a['class'] !== $class)) {
                return 'account_class_incompatible';
            }
            $ids[(int)$a['id']] = true;
        }
        if (count($ids) !== 3) {
            return 'account_class_incompatible';
        }
        foreach ($roles as $k => $class) {
            if ((string)$accounts[(string)$row[$k]]['currency'] !== $functional) {
                return 'currency_not_functional';
            }
        }
        if ((string)$row['currency'] !== $functional) {
            return 'currency_not_functional';
        }
        if (!$forWrite) {
            return null;
        }
        if ($this->periods->lockPeriodClosed($spaceId, (string)$row['asOf'])) {
            return 'fiscal_period_closed';
        }
        return $customRequired ? 'journal_custom_field_required' : null;
    }

    /** @return array<string,array<string,mixed>> */
    private function accountsByCode(int $spaceId, array $codes): array {
        $out = [];
        foreach (array_chunk($codes, 500) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'code', 'active', 'is_bank', 'kind', 'class', 'currency')->from('lf_accounts')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('code', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
            foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
                $out[(string)$r['code']] = $r;
            }
        }
        return $out;
    }

    /** @return array<int,true> */
    private function existingContacts(int $spaceId, array $ids): array {
        $out = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->select('id')->from('lf_contacts')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($q->executeQuery()->fetchFirstColumn() as $id) {
                $out[(int)$id] = true;
            }
        }
        return $out;
    }

    private function spaceCurrency(int $spaceId): string {
        $q = $this->db->getQueryBuilder();
        $q->select('currency')->from('lf_spaces')
            ->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $c = $q->executeQuery()->fetchOne();
        if ($c === false) {
            throw new DomainException('space_not_found');
        }
        return (string)$c;
    }

    private function journalCustomFieldRequired(int $spaceId): bool {
        $f = $this->db->getQueryBuilder();
        $f->select('id')->from('lf_custom_fields')
            ->where($f->expr()->eq('space_id', $f->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($f->expr()->eq('entity_kind', $f->createNamedParameter('journal')))
            ->andWhere($f->expr()->eq('required', $f->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->andWhere($f->expr()->eq('active', $f->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->setMaxResults(1);
        return $f->executeQuery()->fetchOne() !== false;
    }

    /** @return ?array<string,mixed> */
    private function position(int $spaceId, string $key): ?array {
        // The key hashes source system, source company and source id: one position per source identity,
        // also when several source companies are bound to the same workspace.
        $q = $this->db->getQueryBuilder();
        $q->select('contact_id', 'as_of', 'subscribed_minor', 'paid_in_minor', 'currency', 'journal_id')
            ->from('lf_member_capital_positions')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('evidence_id', $q->createNamedParameter(self::EVIDENCE_PREFIX . $key)));
        $r = $q->executeQuery()->fetchAssociative();
        return $r === false ? null : $r;
    }

    private function journalIdByKey(int $spaceId, string $key): ?int {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_journals')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('external_key', $q->createNamedParameter($key)));
        $id = $q->executeQuery()->fetchOne();
        return $id === false ? null : (int)$id;
    }

    /** @param array<int,int> $legs account id => signed amount (0 = no posting) */
    private function journalMatches(int $spaceId, int $journalId, string $date, array $legs): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('effective_on')->from('lf_journals')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
        $on = $q->executeQuery()->fetchOne();
        if ($on === false || substr((string)$on, 0, 10) !== $date) {
            return false;
        }
        $stored = [];
        foreach ($this->postings($spaceId, $journalId) as $p) {
            $stored[(int)$p['account_id']] = ($stored[(int)$p['account_id']] ?? 0) + (int)$p['amount_minor'];
        }
        foreach ($legs as $accountId => $amount) {
            if (($stored[$accountId] ?? 0) !== $amount) {
                return false;
            }
        }
        return true;
    }

    /** @return list<array<string,mixed>> */
    private function postings(int $spaceId, int $journalId): array {
        $p = $this->db->getQueryBuilder();
        $p->select('id', 'account_id', 'amount_minor')->from('lf_postings')
            ->where($p->expr()->eq('space_id', $p->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($p->expr()->eq('journal_id', $p->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC');
        return $p->executeQuery()->fetchAllAssociative();
    }
}
