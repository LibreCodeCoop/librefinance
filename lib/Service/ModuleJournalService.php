<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\AccountHierarchy;
use OCA\LibreFinance\Domain\Accounting\ModuleJournalRequest;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Balanced non-cash journals posted by an extension module (FinanceApi::postModuleJournals), for
 * example the capital retained from a member's production in a payroll closing, and their reversal
 * (voidModuleJournals). Callers pass the FinanceApi capability gate first.
 *
 * One request is one transaction, all or nothing: the covering fiscal periods are locked first (a closed
 * one is fiscal_period_closed), then every account of the request (ascending id), and each journal goes
 * through the normal ledger boundary (LedgerService::postJournal) under a ledger key derived from the
 * module, its key and the journal's position (ModuleJournalRequest::journalKey). Each journal gets an
 * lf_module_journals row; the module's key and the request hash decide a replay (same journals, nothing
 * written) or idempotency_conflict. Lines may only use active leaf accounts of the book currency that are
 * NOT bank accounts (bank_account_not_allowed): bank balances never change. A line with memberContactId on
 * an equity-class account (the member's capital leg, the same rule as imported capital positions) is
 * attributed to that contact in lf_member_equity with the classification `retained_pending`, so the
 * member's attributions sum to the retention; memberContactId on any other leg (for example the liability
 * counter leg) is validated but not attributed. The member equity report does not count retained_pending
 * as capital or reserve and the imported capital positions (lf_member_capital_positions) never read it.
 */
final class ModuleJournalService {
    private const TABLE = 'lf_module_journals';
    public const EVIDENCE_PREFIX = 'module-journal:';

    public function __construct(
        private IDBConnection $db,
        private LedgerService $ledger,
        private FiscalPeriodService $periods,
        private AccountReferenceGuard $accounts,
        private AccessService $access,
    ) {}

    /**
     * @param array<mixed> $journals
     * @return array{replayed:bool,currency:string,journals:list<array<string,mixed>>}
     */
    public function post(int $spaceId, string $moduleId, string $key, array $journals, string $currency): array {
        ModuleJournalRequest::assertKey($key);
        ['journals' => $journals, 'hash' => $hash] = ModuleJournalRequest::normalize($journals, $currency);
        $uid = $this->access->uid();
        $prior = $this->rows($spaceId, $moduleId, $key);
        if ($prior !== []) {
            // Decided before any mutable state: a replay is never denied by a later period close.
            return $this->replay($spaceId, $prior, $hash, $currency);
        }
        $nested = $this->db->inTransaction();
        $this->db->beginTransaction();
        try {
            $dates = array_values(array_unique(array_column($journals, 'date')));
            sort($dates);
            foreach ($dates as $date) {
                if ($this->periods->lockPeriodClosed($spaceId, $date)) {
                    throw new DomainException('fiscal_period_closed');
                }
            }
            $ids = [];
            $members = [];
            foreach ($journals as $journal) {
                foreach ($journal['lines'] as $line) {
                    $ids[$line['accountId']] = true;
                    if ($line['memberContactId'] !== null) {
                        $members[$line['memberContactId']] = true;
                    }
                }
            }
            $ids = array_keys($ids);
            sort($ids, SORT_NUMERIC);
            foreach ($ids as $id) {
                $this->accounts->reserve($spaceId, $id);
            }
            $equity = $this->requireAccounts($spaceId, $ids, $currency);
            $this->requireContacts($spaceId, array_keys($members));
            $now = time();
            foreach ($journals as $seq => $journal) {
                $ledgerKey = ModuleJournalRequest::journalKey($moduleId, $key, $seq);
                $posted = $this->ledger->postJournal($spaceId, $journal['date'], $journal['description'], $ledgerKey,
                    ModuleJournalRequest::legs($journal));
                if ($posted['replayed']) {
                    // A journal already holds the derived key without this module's row: never adopted.
                    throw new DomainException('idempotency_conflict');
                }
                $journalId = (int)$posted['id'];
                $this->insert(self::TABLE, ['space_id' => $spaceId, 'module_id' => $moduleId, 'op_key' => $key,
                    'request_hash' => $hash, 'seq' => $seq, 'journal_id' => $journalId,
                    'reference' => $journal['reference'], 'created_by' => $uid, 'created_at' => $now]);
                $postings = $this->postingIds($spaceId, $journalId);
                foreach ($journal['lines'] as $index => $line) {
                    // Only the member's capital leg (an equity account) is attributed, as for imported capital
                    // positions: a member on the counter leg would cancel the retention in a per-member sum.
                    if ($line['memberContactId'] !== null && isset($equity[$line['accountId']])) {
                        $this->attribute($spaceId, $postings[$index], $line['memberContactId'], $journal['date'],
                            $ledgerKey, $uid, $now);
                    }
                }
            }
            $result = $this->result($spaceId, $this->rows($spaceId, $moduleId, $key), false, $currency);
            $this->db->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            // A concurrent identical request may have committed first: only an exact match replays. Inside a
            // caller's transaction the failed state is not re-read: the caller retries under the same key.
            if (!$nested && !($e instanceof DomainException && $e->getMessage() === 'idempotency_conflict')) {
                $prior = $this->rows($spaceId, $moduleId, $key);
                if ($prior !== []) {
                    return $this->replay($spaceId, $prior, $hash, $currency);
                }
            }
            throw $e;
        }
    }

    /**
     * Reverse every journal of the module's key through the native reversal (dated today; a closed
     * current period is fiscal_period_closed). Convergent rather than atomic: each journal is reversed in
     * its own ledger transaction and recorded, journals already reversed are kept, so a retry completes an
     * interrupted void and a repeated void changes nothing. Member attributions are carried to the
     * reversal postings, so the member's pending retention nets to zero.
     *
     * @return array{journals:list<array<string,mixed>>}
     */
    public function void(int $spaceId, string $moduleId, string $key, string $reason, string $currency): array {
        ModuleJournalRequest::assertKey($key);
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 255 || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new DomainException('invalid_reason');
        }
        $uid = $this->access->uid();
        $rows = $this->rows($spaceId, $moduleId, $key);
        if ($rows === []) {
            throw new DomainException('module_journals_not_found');
        }
        foreach ($rows as $row) {
            if ($row['reversal_journal_id'] !== null) {
                continue;
            }
            $journalId = (int)$row['journal_id'];
            $reversal = (int)$this->ledger->reverse($spaceId, $journalId)['id'];
            $this->db->beginTransaction();
            try {
                $this->carryAttributions($spaceId, $journalId, $reversal, $uid);
                $q = $this->db->getQueryBuilder();
                $q->update(self::TABLE)
                    ->set('reversal_journal_id', $q->createNamedParameter($reversal, IQueryBuilder::PARAM_INT))
                    ->set('voided_by', $q->createNamedParameter($uid))
                    ->set('voided_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
                    ->set('void_reason', $q->createNamedParameter($reason))
                    ->where($q->expr()->eq('id', $q->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->isNull('reversal_journal_id'))
                    ->executeStatement();
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
        }
        return ['journals' => $this->result($spaceId, $this->rows($spaceId, $moduleId, $key), false,
            $currency)['journals']];
    }

    /** @return list<array<string,mixed>> */
    private function rows(int $spaceId, string $moduleId, string $key): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'seq', 'journal_id', 'request_hash', 'reference', 'reversal_journal_id')->from(self::TABLE)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('module_id', $q->createNamedParameter($moduleId)))
            ->andWhere($q->expr()->eq('op_key', $q->createNamedParameter($key)))
            ->orderBy('seq', 'ASC');
        return $q->executeQuery()->fetchAllAssociative();
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array{replayed:bool,currency:string,journals:list<array<string,mixed>>}
     */
    private function replay(int $spaceId, array $rows, string $hash, string $currency): array {
        if (!hash_equals((string)$rows[0]['request_hash'], $hash)) {
            throw new DomainException('idempotency_conflict');
        }
        return $this->result($spaceId, $rows, true, $currency);
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array{replayed:bool,currency:string,journals:list<array<string,mixed>>}
     */
    private function result(int $spaceId, array $rows, bool $replayed, string $currency): array {
        $journals = [];
        foreach ($rows as $row) {
            $journalId = (int)$row['journal_id'];
            $q = $this->db->getQueryBuilder();
            $q->select('p.id', 'p.account_id', 'p.amount_minor')->selectAlias('m.contact_id', 'member_contact_id')
                ->from('lf_postings', 'p')
                ->leftJoin('p', 'lf_member_equity', 'm', 'm.posting_id = p.id AND m.space_id = p.space_id')
                ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('p.journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
                ->orderBy('p.id', 'ASC');
            $postings = [];
            foreach ($q->executeQuery()->fetchAllAssociative() as $p) {
                $postings[] = ['id' => (int)$p['id'], 'accountId' => (int)$p['account_id'],
                    'amountMinor' => (int)$p['amount_minor'],
                    'memberContactId' => $p['member_contact_id'] === null ? null : (int)$p['member_contact_id']];
            }
            $journals[] = ['seq' => (int)$row['seq'], 'journalId' => $journalId,
                'reference' => $row['reference'] === null ? null : (string)$row['reference'],
                'reversalJournalId' => $row['reversal_journal_id'] === null ? null : (int)$row['reversal_journal_id'],
                'postings' => $postings];
        }
        return ['replayed' => $replayed, 'currency' => $currency, 'journals' => $journals];
    }

    /**
     * Under the account reservations: every account is an active leaf of this space in the book currency
     * and never a bank account.
     *
     * @param list<int> $ids
     * @return array<int,true> the equity-class accounts among them
     */
    private function requireAccounts(int $spaceId, array $ids, string $currency): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'active', 'currency', 'kind', 'is_bank', 'class')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        $found = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $a) {
            $found[(int)$a['id']] = $a;
        }
        $equity = [];
        foreach ($ids as $id) {
            $a = $found[$id] ?? null;
            if ($a === null || !(bool)$a['active']) {
                throw new DomainException('account_not_found');
            }
            if ((bool)$a['is_bank']) {
                throw new DomainException('bank_account_not_allowed');
            }
            if ((string)($a['kind'] ?? AccountHierarchy::KIND_LEAF) !== AccountHierarchy::KIND_LEAF) {
                throw new DomainException('account_not_postable');
            }
            if ((string)$a['currency'] !== $currency) {
                throw new DomainException('account_currency_mismatch');
            }
            if ((string)$a['class'] === 'equity') {
                $equity[$id] = true;
            }
        }
        return $equity;
    }

    /** @param list<int> $ids */
    private function requireContacts(int $spaceId, array $ids): void {
        if ($ids === []) {
            return;
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_contacts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        if (count($q->executeQuery()->fetchFirstColumn()) !== count($ids)) {
            throw new DomainException('contact_not_found');
        }
    }

    /** @return list<int> posting ids of a journal in insertion (leg) order */
    private function postingIds(int $spaceId, int $journalId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_postings')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC');
        return array_map('intval', $q->executeQuery()->fetchFirstColumn());
    }

    private function attribute(int $spaceId, int $postingId, int $contactId, string $date, string $ledgerKey,
        string $uid, int $now): void {
        $this->insert('lf_member_equity', ['space_id' => $spaceId, 'posting_id' => $postingId,
            'contact_id' => $contactId, 'competence_year' => (int)substr($date, 0, 4),
            'competence_month' => (int)substr($date, 5, 2), 'classification' => ModuleJournalRequest::CLASSIFICATION,
            'origin' => 'production', 'evidence_id' => self::EVIDENCE_PREFIX . $ledgerKey,
            'created_by' => $uid, 'created_at' => $now]);
    }

    /**
     * Attribute each reversal posting like the original posting it negates (same account, opposite
     * amount, matched in id order); reversal postings already attributed are kept.
     */
    private function carryAttributions(int $spaceId, int $journalId, int $reversalId, string $uid): void {
        $read = function (int $id) use ($spaceId): array {
            $q = $this->db->getQueryBuilder();
            $q->select('p.id', 'p.account_id', 'p.amount_minor', 'm.contact_id', 'm.competence_year',
                    'm.competence_month', 'm.evidence_id')
                ->from('lf_postings', 'p')
                ->leftJoin('p', 'lf_member_equity', 'm', 'm.posting_id = p.id AND m.space_id = p.space_id')
                ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('p.journal_id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
                ->orderBy('p.id', 'ASC');
            return $q->executeQuery()->fetchAllAssociative();
        };
        $reversal = $read($reversalId);
        $used = [];
        foreach ($read($journalId) as $original) {
            if ($original['contact_id'] === null) {
                continue;
            }
            foreach ($reversal as $i => $r) {
                if (isset($used[$i]) || (int)$r['account_id'] !== (int)$original['account_id']
                    || (int)$r['amount_minor'] !== -(int)$original['amount_minor']) {
                    continue;
                }
                $used[$i] = true;
                if ($r['contact_id'] === null) {
                    $this->insert('lf_member_equity', ['space_id' => $spaceId, 'posting_id' => (int)$r['id'],
                        'contact_id' => (int)$original['contact_id'],
                        'competence_year' => (int)$original['competence_year'],
                        'competence_month' => (int)$original['competence_month'],
                        'classification' => ModuleJournalRequest::CLASSIFICATION, 'origin' => 'production',
                        'evidence_id' => (string)$original['evidence_id'], 'created_by' => $uid,
                        'created_at' => time()]);
                }
                break;
            }
        }
    }

    /** @param array<string,mixed> $values */
    private function insert(string $table, array $values): void {
        $q = $this->db->getQueryBuilder();
        $q->insert($table);
        foreach ($values as $column => $value) {
            $q->setValue($column, $q->createNamedParameter($value, match (true) {
                $value === null => IQueryBuilder::PARAM_NULL,
                is_int($value) => IQueryBuilder::PARAM_INT,
                default => IQueryBuilder::PARAM_STR,
            }));
        }
        $q->executeStatement();
    }
}
