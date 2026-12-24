<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinance\Service;

use DomainException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Cross-module journal references are owned by the core and remain valid
 * while a module is disabled. Every call is inside the caller's transaction.
 * No module-specific class or table is referenced.
 */
final class JournalClaimService {
    /** account_id of a claim of the whole journal; account ids start at 1. */
    private const WHOLE_JOURNAL = 0;

    public function __construct(
        private IDBConnection $db,
        private AccessService $access,
        private FiscalPeriodService $periods,
    ) {}

    /** Lock journal row on engines supporting SELECT FOR UPDATE. */
    private function journal(int $spaceId, int $journalId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'status', 'reversed_journal_id', 'effective_on')->from('lf_journals')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
        // SQLite obtains its write lock on insert; FOR UPDATE is unsupported.
        if ($this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
            $q->forUpdate();
        }
        $journal = $q->executeQuery()->fetchAssociative();
        if ($journal === false) {
            throw new DomainException('journal_not_found');
        }
        return $journal;
    }

    /**
     * A reference can be one-to-one per module and journal, while independent
     * modules may refer to the same journal (e.g. bank feed and invoice).
     *
     * With $accountId the module claims only the posting of that account, so the two
     * bank statements of one transfer each keep their own claim. A claim of the whole
     * journal (null) and claims of its postings exclude each other.
     */
    public function claim(int $spaceId, int $journalId, string $moduleId, string $reference,
        ?int $accountId = null): void {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        if (!preg_match('/^librefinance_[a-z][a-z0-9_]{2,40}$/', $moduleId)
            || !preg_match('/^[A-Za-z0-9_.:-]{4,64}$/', $reference)
            || ($accountId !== null && $accountId < 1)) {
            throw new DomainException('invalid_journal_claim');
        }
        // Lock order: the period covering the journal date first, then the
        // journal row. The effective date of a posted journal never changes.
        $d = $this->db->getQueryBuilder();
        $d->select('effective_on')->from('lf_journals')
            ->where($d->expr()->eq('space_id', $d->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($d->expr()->eq('id', $d->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
        $effectiveOn = $d->executeQuery()->fetchOne();
        if ($effectiveOn === false) {
            // A journal not visible to this snapshot cannot be claimed; the
            // journal row is never locked before its period.
            throw new DomainException('journal_not_found');
        }
        $periodClosed = $this->periods->lockPeriodClosed($spaceId, (string)$effectiveOn);
        try {
            $journal = $this->journal($spaceId, $journalId);
        } catch (\OCP\DB\Exception $e) {
            throw $this->concurrentModification($e);
        }
        // A posted effective date never changes; fail closed rather than
        // lock a different period after the journal lock is held.
        if ((string)$journal['effective_on'] !== (string)$effectiveOn) {
            throw new DomainException('journal_not_available');
        }
        if ($journal['status'] !== 'posted' || $journal['reversed_journal_id'] !== null) {
            throw new DomainException('journal_not_available');
        }
        $c = $this->db->getQueryBuilder();
        $c->select('id')->from('lf_journal_claims')
            ->where($c->expr()->eq('space_id', $c->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($c->expr()->eq('journal_id', $c->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
            ->andWhere($c->expr()->eq('module_id', $c->createNamedParameter($moduleId)));
        if ($accountId !== null) {
            $c->andWhere($c->expr()->in('account_id', $c->createNamedParameter(
                [self::WHOLE_JOURNAL, $accountId], IQueryBuilder::PARAM_INT_ARRAY)));
        }
        $claimed = $c->executeQuery()->fetchOne() !== false;
        // An already recorded claim is an exact replay and keeps its existing
        // journal_already_claimed answer; a new claim in a closed period is denied.
        if ($periodClosed && !$claimed) {
            throw new DomainException('fiscal_period_closed');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_journals')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('reversed_journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
        // Locking read so a reversal committed after this transaction's
        // snapshot is still seen (REPEATABLE READ engines).
        if ($this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
            $q->forUpdate();
        }
        try {
            $reversed = $q->executeQuery()->fetchOne() !== false;
        } catch (\OCP\DB\Exception $e) {
            throw $this->concurrentModification($e);
        }
        if ($reversed) {
            throw new DomainException('journal_not_available');
        }
        // The unique index only sees equal account ids; this covers a claim of the whole
        // journal next to claims of its postings, under the journal row lock.
        if ($claimed) {
            throw new DomainException('journal_already_claimed');
        }
        $q = $this->db->getQueryBuilder();
        $q->insert('lf_journal_claims')->values([
            'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
            'journal_id' => $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT),
            'module_id' => $q->createNamedParameter($moduleId),
            'account_id' => $q->createNamedParameter($accountId ?? self::WHOLE_JOURNAL, IQueryBuilder::PARAM_INT),
            'reference' => $q->createNamedParameter($reference),
            'claimed_by' => $q->createNamedParameter($this->access->uid()),
            'claimed_at' => $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
        ]);
        try {
            $q->executeStatement();
        } catch (\OCP\DB\Exception $e) {
            if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('journal_already_claimed', previous: $e);
            }
            throw $e;
        }
    }

    /**
     * Delete only the claim of one module reference on one journal, inside the
     * caller's transaction. Lock order matches claim(): fiscal period, journal
     * row, then the claim row. Never touches journal, posting or balance rows.
     *
     * @return array{id:int,module_id:string,reference:string}
     */
    public function release(int $spaceId, int $journalId, string $moduleId, string $reference): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        if (!preg_match('/^librefinance_[a-z][a-z0-9_]{2,40}$/', $moduleId)
            || !preg_match('/^[A-Za-z0-9_.:-]{4,64}$/', $reference)) {
            throw new DomainException('invalid_journal_claim');
        }
        $d = $this->db->getQueryBuilder();
        $d->select('effective_on')->from('lf_journals')
            ->where($d->expr()->eq('space_id', $d->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($d->expr()->eq('id', $d->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
        $effectiveOn = $d->executeQuery()->fetchOne();
        if ($effectiveOn === false) {
            throw new DomainException('journal_not_found');
        }
        if ($this->periods->lockPeriodClosed($spaceId, (string)$effectiveOn)) {
            throw new DomainException('fiscal_period_closed');
        }
        try {
            $this->journal($spaceId, $journalId);
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'module_id', 'reference')->from('lf_journal_claims')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('module_id', $q->createNamedParameter($moduleId)));
            if ($this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
                $q->forUpdate();
            }
            // A module may hold one claim per posting; only the one with this reference is released.
            $claims = $q->executeQuery()->fetchAllAssociative();
            $claim = array_values(array_filter($claims,
                static fn(array $row): bool => (string)$row['reference'] === $reference))[0] ?? null;
            if ($claims === []) {
                // Distinguish a claim owned by another module from a missing one.
                $o = $this->db->getQueryBuilder();
                $o->select('id')->from('lf_journal_claims')
                    ->where($o->expr()->eq('space_id', $o->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($o->expr()->eq('journal_id', $o->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
                if ($o->executeQuery()->fetchOne() !== false) {
                    throw new DomainException('journal_claim_owner_mismatch');
                }
                throw new DomainException('journal_claim_not_found');
            }
        } catch (\OCP\DB\Exception $e) {
            throw $this->concurrentModification($e);
        }
        if ($claim === null) {
            throw new DomainException('journal_claim_owner_mismatch');
        }
        $x = $this->db->getQueryBuilder();
        $x->delete('lf_journal_claims')
            ->where($x->expr()->eq('id', $x->createNamedParameter((int)$claim['id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($x->expr()->eq('space_id', $x->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($x->expr()->eq('journal_id', $x->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
            ->andWhere($x->expr()->eq('module_id', $x->createNamedParameter($moduleId)))
            ->andWhere($x->expr()->eq('reference', $x->createNamedParameter($reference)));
        if ($x->executeStatement() !== 1) {
            throw new DomainException('journal_claim_not_found');
        }
        return ['id' => (int)$claim['id'], 'module_id' => $moduleId, 'reference' => $reference];
    }

    /**
     * MariaDB with snapshot isolation (error 1020, "record has changed since
     * last read") rejects a locking read of a row another connection changed
     * after this transaction's snapshot. The journal was modified concurrently,
     * so it is no longer available; any other database error propagates.
     */
    private function concurrentModification(\OCP\DB\Exception $e): \Throwable {
        $driver = $e->getPrevious();
        $code = $driver !== null ? (int)$driver->getCode() : 0;
        $text = strtolower($e->getMessage() . ' ' . ($driver !== null ? $driver->getMessage() : ''));
        // PostgreSQL REPEATABLE READ: the journal row has a newer committed
        // version (a reversal), SQLSTATE 40001.
        if ($code === 1020 || str_contains($text, 'record has changed since last read')
            || str_contains($text, 'could not serialize access')) {
            return new DomainException('journal_not_available', previous: $e);
        }
        return $e;
    }

    /**
     * @param list<string> $keptModules claims of these modules stay valid after the reversal (the
     *     original journal is never changed), so they do not block it; only core callers pass them
     */
    public function assertReversible(int $spaceId, int $journalId, array $keptModules = []): void {
        $this->access->requireFinancialCapability($spaceId, 'ledger.reverse');
        $this->journal($spaceId, $journalId);
        $this->assertNotClaimedLockFree($spaceId, $journalId, $keptModules);
    }

    /**
     * Lock-free claim check; requires ledger.reverse, never takes a row lock.
     *
     * @param list<string> $keptModules claims of these modules are ignored
     */
    public function assertNotClaimedLockFree(int $spaceId, int $journalId, array $keptModules = []): void {
        $this->access->requireFinancialCapability($spaceId, 'ledger.reverse');
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_journal_claims')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
        if ($keptModules !== []) {
            $q->andWhere($q->expr()->notIn('module_id',
                $q->createNamedParameter(array_values($keptModules), IQueryBuilder::PARAM_STR_ARRAY)));
        }
        if ($q->executeQuery()->fetchOne() !== false) {
            throw new DomainException('journal_claimed');
        }
    }
}
