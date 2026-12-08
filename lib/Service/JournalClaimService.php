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
     */
    public function claim(int $spaceId, int $journalId, string $moduleId, string $reference): void {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        if (!preg_match('/^librefinance_[a-z][a-z0-9_]{2,40}$/', $moduleId)
            || !preg_match('/^[A-Za-z0-9_.:-]{4,64}$/', $reference)) {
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
        if ($periodClosed) {
            // An already recorded claim is an exact replay and keeps its
            // existing journal_already_claimed answer; a new claim is denied.
            $c = $this->db->getQueryBuilder();
            $c->select('id')->from('lf_journal_claims')
                ->where($c->expr()->eq('space_id', $c->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($c->expr()->eq('journal_id', $c->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
                ->andWhere($c->expr()->eq('module_id', $c->createNamedParameter($moduleId)));
            if ($c->executeQuery()->fetchOne() === false) {
                throw new DomainException('fiscal_period_closed');
            }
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
        $q = $this->db->getQueryBuilder();
        $q->insert('lf_journal_claims')->values([
            'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
            'journal_id' => $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT),
            'module_id' => $q->createNamedParameter($moduleId),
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

    public function assertReversible(int $spaceId, int $journalId): void {
        $this->access->requireFinancialCapability($spaceId, 'ledger.reverse');
        $this->journal($spaceId, $journalId);
        $this->assertNotClaimedLockFree($spaceId, $journalId);
    }

    /** Lock-free claim check; requires ledger.reverse, never takes a row lock. */
    public function assertNotClaimedLockFree(int $spaceId, int $journalId): void {
        $this->access->requireFinancialCapability($spaceId, 'ledger.reverse');
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_journal_claims')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
        if ($q->executeQuery()->fetchOne() !== false) {
            throw new DomainException('journal_claimed');
        }
    }
}
