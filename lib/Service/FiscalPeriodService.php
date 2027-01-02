<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use OCP\DB\Exception as DatabaseException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Versioned accounting periods, owned by one workspace, and their closure.
 *
 * Defining, editing or preparing a period never blocks a posting. Closing a
 * period (status 'closed') is a server-enforced invariant: every new posting,
 * reversal and journal claim dated inside a closed period is rejected by
 * assertPostingAllowed() inside the caller's authoritative transaction. A
 * closed period is only changed by an explicit, audited reopen(). Corrections
 * are linked reversals or adjustments dated in an open period; posted history
 * is never altered.
 *
 * LOCK ORDER (one order everywhere): 1. the covering period row, 2. account
 * rows (ascending id), 3. journal, claim and payment rows (ascending id).
 * close()/reopen() lock the workspace row first and then the period row. A
 * posting dated inside a covered period locks only the period row first. A
 * posting dated outside every period, on a non-SQLite engine, finds no row to
 * lock, so lockPeriodClosed() then locks the workspace row and rereads the
 * period row: workspace row, then period row, the same order close() and
 * reopen() use, so the order stays acyclic. A concurrent close and post
 * therefore serialize; the loser re-reads fresh state and is accepted or
 * rejected with fiscal_period_closed. SQLite serializes writers.
 *
 * Dates are canonical calendar days (Y-m-d) with INCLUSIVE bounds and no time
 * zone. Capability workspace.configure (manager, owner) governs every read
 * and mutation of periods, closure and reopening; it grants nothing else.
 */
class FiscalPeriodService {
    public const CAPABILITY = 'workspace.configure';
    public const PAGE_SIZE = 50;
    public const MAX_PERIODS_PER_YEAR = 60;
    /** Posting into a closed period is rejected (see assertPostingAllowed). */
    public const ENFORCEMENT = 'closed_periods';
    public const STATUS_OPEN = 'open';
    public const STATUS_CLOSED = 'closed';
    private const KEY_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,63}$/D';
    private const MIN_YEAR = 1900;
    private const MAX_YEAR = 2100;

    public function __construct(
        private IDBConnection $db,
        private WriteService $writer,
        private AccessService $access,
    ) {}

    /** @return array{contractVersion:int,postingEnforcement:string,years:list<array<string,mixed>>,nextAfterId:?int} */
    public function list(int $spaceId, int $afterId = 0): array {
        $this->access->requireFinancialCapability($spaceId, self::CAPABILITY);
        if ($afterId < 0) {
            throw new DomainException('invalid_cursor');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_fiscal_years')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')->setMaxResults(self::PAGE_SIZE + 1);
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > self::PAGE_SIZE;
        $rows = array_slice($rows, 0, self::PAGE_SIZE);
        $periods = [];
        if ($rows !== []) {
            $ids = array_map(static fn(array $r): int => (int)$r['id'], $rows);
            $p = $this->db->getQueryBuilder();
            $p->select('*')->from('lf_fiscal_periods')
                ->where($p->expr()->eq('space_id', $p->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($p->expr()->in('year_id', $p->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
                ->orderBy('starts_on', 'ASC')->addOrderBy('id', 'ASC');
            foreach ($p->executeQuery()->fetchAllAssociative() as $row) {
                $periods[(int)$row['year_id']][] = $row;
            }
        }
        $years = [];
        foreach ($rows as $row) {
            $years[] = self::castYear($row, $periods[(int)$row['id']] ?? []);
        }
        return [
            'contractVersion' => 1,
            'postingEnforcement' => self::ENFORCEMENT,
            'years' => $years,
            'nextAfterId' => $more ? (int)end($rows)['id'] : null,
        ];
    }

    /**
     * Authorized read-only HTTP lookup of the definitions covering a date.
     * @return array<string,mixed>
     */
    public function lookup(int $spaceId, string $date): array {
        $this->access->requireFinancialCapability($spaceId, self::CAPABILITY);
        self::assertDate($date);
        $found = $this->resolve($spaceId, $date);
        return [
            'contractVersion' => 1,
            'date' => $date,
            'year' => $found['year'],
            'period' => $found['period'],
            'postingEnforcement' => self::ENFORCEMENT,
        ];
    }

    /**
     * Pure lookup contract for a future posting lock. Performs NO capability
     * check: the caller is the posting path, which has already authorized the
     * actor for its own capability. Bounds are inclusive. A date outside every
     * definition yields null year and period; that is not an error.
     *
     * @return array{year:?array<string,mixed>,period:?array<string,mixed>}
     */
    public function resolve(int $spaceId, string $date): array {
        self::assertDate($date);
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_fiscal_years')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->lte('starts_on', $q->createNamedParameter($date)))
            ->andWhere($q->expr()->gte('ends_on', $q->createNamedParameter($date)))
            ->setMaxResults(1);
        $year = $q->executeQuery()->fetchAssociative();
        $p = $this->db->getQueryBuilder();
        $p->select('*')->from('lf_fiscal_periods')
            ->where($p->expr()->eq('space_id', $p->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($p->expr()->lte('starts_on', $p->createNamedParameter($date)))
            ->andWhere($p->expr()->gte('ends_on', $p->createNamedParameter($date)))
            ->setMaxResults(1);
        $period = $p->executeQuery()->fetchAssociative();
        return [
            'year' => $year === false ? null : self::castYear($year, null),
            'period' => $period === false ? null : self::castPeriod($period),
        ];
    }

    public function createYear(int $spaceId, string $key, string $label, string $startsOn, string $endsOn): array {
        $key = self::key($key);
        $label = self::label($label);
        self::range($startsOn, $endsOn);
        return $this->mutate($spaceId, function (string $actor, int $now) use ($spaceId, $key, $label, $startsOn, $endsOn): array {
            $this->assertKeyFree('lf_fiscal_years', $spaceId, $key);
            $this->assertNoOverlap('lf_fiscal_years', $spaceId, $startsOn, $endsOn, 0, 'fiscal_year_overlap');
            $this->writer->insert('lf_fiscal_years', [
                'space_id' => $spaceId, 'public_key' => $key, 'label' => $label,
                'starts_on' => $startsOn, 'ends_on' => $endsOn, 'status' => 'draft', 'revision' => 1,
                'created_by' => $actor, 'created_at' => $now, 'updated_by' => $actor, 'updated_at' => $now,
            ]);
            $id = (int)$this->db->lastInsertId('*PREFIX*lf_fiscal_years');
            $this->audit($spaceId, $actor, 'fiscal_year.created', 'fiscal_year', $id, $now);
            return ['year' => $this->yearWithPeriods($spaceId, $id)];
        });
    }

    public function updateYear(int $spaceId, int $yearId, string $label, string $startsOn, string $endsOn,
        int $expectedRevision): array {
        $label = self::label($label);
        self::range($startsOn, $endsOn);
        self::revision($expectedRevision);
        return $this->mutate($spaceId, function (string $actor, int $now) use (
            $spaceId, $yearId, $label, $startsOn, $endsOn, $expectedRevision
        ): array {
            $year = $this->requireYear($spaceId, $yearId);
            self::requireRevision($year, $expectedRevision);
            self::requireDraft($year);
            $this->assertNoOverlap('lf_fiscal_years', $spaceId, $startsOn, $endsOn, $yearId, 'fiscal_year_overlap');
            foreach ($this->periodRows($spaceId, $yearId) as $period) {
                if ((string)$period['starts_on'] < $startsOn || (string)$period['ends_on'] > $endsOn) {
                    throw new DomainException('fiscal_period_outside_year');
                }
            }
            $this->bump('lf_fiscal_years', $spaceId, $yearId, $expectedRevision, [
                'label' => $label, 'starts_on' => $startsOn, 'ends_on' => $endsOn,
            ], $actor, $now);
            $this->audit($spaceId, $actor, 'fiscal_year.updated', 'fiscal_year', $yearId, $now);
            return ['year' => $this->yearWithPeriods($spaceId, $yearId)];
        });
    }

    /** Deletes a draft definition and its draft periods. Nothing else references them. */
    public function deleteYear(int $spaceId, int $yearId, int $expectedRevision): array {
        self::revision($expectedRevision);
        return $this->mutate($spaceId, function (string $actor, int $now) use ($spaceId, $yearId, $expectedRevision): array {
            $year = $this->requireYear($spaceId, $yearId);
            self::requireRevision($year, $expectedRevision);
            self::requireDraft($year);
            foreach (['lf_fiscal_periods' => 'year_id', 'lf_fiscal_years' => 'id'] as $table => $column) {
                $d = $this->db->getQueryBuilder();
                $d->delete($table)
                    ->where($d->expr()->eq('space_id', $d->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($d->expr()->eq($column, $d->createNamedParameter($yearId, IQueryBuilder::PARAM_INT)))
                    ->executeStatement();
            }
            $this->audit($spaceId, $actor, 'fiscal_year.deleted', 'fiscal_year', $yearId, $now);
            return ['deleted' => true, 'id' => $yearId];
        });
    }

    /**
     * draft -> ready_for_closure. Requires a contiguous period set. This is a
     * preparation marker only: it does not lock, close or block anything.
     */
    public function prepareYear(int $spaceId, int $yearId, int $expectedRevision): array {
        self::revision($expectedRevision);
        return $this->mutate($spaceId, function (string $actor, int $now) use ($spaceId, $yearId, $expectedRevision): array {
            $year = $this->requireYear($spaceId, $yearId);
            self::requireRevision($year, $expectedRevision);
            self::requireDraft($year);
            if (!self::isContiguous($year, $this->periodRows($spaceId, $yearId))) {
                throw new DomainException('fiscal_year_not_contiguous');
            }
            $this->bump('lf_fiscal_years', $spaceId, $yearId, $expectedRevision,
                ['status' => 'ready_for_closure'], $actor, $now);
            $this->audit($spaceId, $actor, 'fiscal_year.prepared', 'fiscal_year', $yearId, $now);
            return ['year' => $this->yearWithPeriods($spaceId, $yearId)];
        });
    }

    /**
     * ready_for_closure -> draft, so a definition can be corrected again.
     *
     * @param \Closure(string):void|null $undoClosing receives the last day of the year and undoes its result
     *     closing in the same transaction (YearEndClosingService::reopenYear)
     */
    public function reopenYear(int $spaceId, int $yearId, int $expectedRevision, ?\Closure $undoClosing = null): array {
        self::revision($expectedRevision);
        return $this->mutate($spaceId, function (string $actor, int $now) use ($spaceId, $yearId, $expectedRevision, $undoClosing): array {
            $year = $this->requireYear($spaceId, $yearId);
            self::requireRevision($year, $expectedRevision);
            if ((string)$year['status'] !== 'ready_for_closure') {
                throw new DomainException('fiscal_year_not_prepared');
            }
            foreach ($this->periodRows($spaceId, $yearId) as $period) {
                if (self::isClosedRow($period)) {
                    // Definitions of a year with a closed period stay frozen.
                    throw new DomainException('fiscal_year_has_closed_periods');
                }
            }
            if ($undoClosing !== null) {
                $undoClosing((string)$year['ends_on']);
            }
            $this->bump('lf_fiscal_years', $spaceId, $yearId, $expectedRevision,
                ['status' => 'draft'], $actor, $now);
            $this->audit($spaceId, $actor, 'fiscal_year.reverted_to_draft', 'fiscal_year', $yearId, $now);
            return ['year' => $this->yearWithPeriods($spaceId, $yearId)];
        });
    }

    /** $expectedYearRevision guards the whole period set of the year. */
    public function createPeriod(int $spaceId, int $yearId, string $key, string $label, string $startsOn,
        string $endsOn, int $expectedYearRevision): array {
        $key = self::key($key);
        $label = self::label($label);
        self::range($startsOn, $endsOn);
        self::revision($expectedYearRevision);
        return $this->mutate($spaceId, function (string $actor, int $now) use (
            $spaceId, $yearId, $key, $label, $startsOn, $endsOn, $expectedYearRevision
        ): array {
            $year = $this->requireYear($spaceId, $yearId);
            self::requireRevision($year, $expectedYearRevision);
            self::requireDraft($year);
            if ($startsOn < (string)$year['starts_on'] || $endsOn > (string)$year['ends_on']) {
                throw new DomainException('fiscal_period_outside_year');
            }
            if (count($this->periodRows($spaceId, $yearId)) >= self::MAX_PERIODS_PER_YEAR) {
                throw new DomainException('fiscal_period_limit');
            }
            $this->assertKeyFree('lf_fiscal_periods', $spaceId, $key);
            $this->assertNoOverlap('lf_fiscal_periods', $spaceId, $startsOn, $endsOn, 0, 'fiscal_period_overlap');
            $this->writer->insert('lf_fiscal_periods', [
                'space_id' => $spaceId, 'year_id' => $yearId, 'public_key' => $key, 'label' => $label,
                'starts_on' => $startsOn, 'ends_on' => $endsOn, 'revision' => 1,
                'created_by' => $actor, 'created_at' => $now, 'updated_by' => $actor, 'updated_at' => $now,
            ]);
            $id = (int)$this->db->lastInsertId('*PREFIX*lf_fiscal_periods');
            $this->bump('lf_fiscal_years', $spaceId, $yearId, $expectedYearRevision, [], $actor, $now);
            $this->audit($spaceId, $actor, 'fiscal_period.created', 'fiscal_period', $id, $now);
            return ['year' => $this->yearWithPeriods($spaceId, $yearId)];
        });
    }

    public function updatePeriod(int $spaceId, int $periodId, string $label, string $startsOn, string $endsOn,
        int $expectedRevision): array {
        $label = self::label($label);
        self::range($startsOn, $endsOn);
        self::revision($expectedRevision);
        return $this->mutate($spaceId, function (string $actor, int $now) use (
            $spaceId, $periodId, $label, $startsOn, $endsOn, $expectedRevision
        ): array {
            $period = $this->requirePeriod($spaceId, $periodId);
            self::requireRevision($period, $expectedRevision);
            $yearId = (int)$period['year_id'];
            $year = $this->requireYear($spaceId, $yearId);
            self::requireDraft($year);
            if ($startsOn < (string)$year['starts_on'] || $endsOn > (string)$year['ends_on']) {
                throw new DomainException('fiscal_period_outside_year');
            }
            $this->assertNoOverlap('lf_fiscal_periods', $spaceId, $startsOn, $endsOn, $periodId, 'fiscal_period_overlap');
            $this->bump('lf_fiscal_periods', $spaceId, $periodId, $expectedRevision, [
                'label' => $label, 'starts_on' => $startsOn, 'ends_on' => $endsOn,
            ], $actor, $now);
            $this->bump('lf_fiscal_years', $spaceId, $yearId, (int)$year['revision'], [], $actor, $now);
            $this->audit($spaceId, $actor, 'fiscal_period.updated', 'fiscal_period', $periodId, $now);
            return ['year' => $this->yearWithPeriods($spaceId, $yearId)];
        });
    }

    public function deletePeriod(int $spaceId, int $periodId, int $expectedRevision): array {
        self::revision($expectedRevision);
        return $this->mutate($spaceId, function (string $actor, int $now) use ($spaceId, $periodId, $expectedRevision): array {
            $period = $this->requirePeriod($spaceId, $periodId);
            self::requireRevision($period, $expectedRevision);
            $yearId = (int)$period['year_id'];
            $year = $this->requireYear($spaceId, $yearId);
            self::requireDraft($year);
            $d = $this->db->getQueryBuilder();
            $d->delete('lf_fiscal_periods')
                ->where($d->expr()->eq('space_id', $d->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($d->expr()->eq('id', $d->createNamedParameter($periodId, IQueryBuilder::PARAM_INT)))
                ->executeStatement();
            $this->bump('lf_fiscal_years', $spaceId, $yearId, (int)$year['revision'], [], $actor, $now);
            $this->audit($spaceId, $actor, 'fiscal_period.deleted', 'fiscal_period', $periodId, $now);
            return ['year' => $this->yearWithPeriods($spaceId, $yearId)];
        });
    }

    /**
     * open -> closed. Requires the parent year to be ready_for_closure. Records
     * actor, reason, resulting revision and cutoff (the period's last day) in
     * the period, in the append-only event table and in the audit trail.
     */
    public function close(int $spaceId, int $periodId, int $expectedRevision, string $reason): array {
        $reason = self::reason($reason);
        self::revision($expectedRevision);
        return $this->mutate($spaceId, function (string $actor, int $now) use (
            $spaceId, $periodId, $expectedRevision, $reason
        ): array {
            // Lock the period first; sample the transition time only after any
            // in-flight posting that held the lock has committed.
            $period = $this->requirePeriod($spaceId, $periodId, true);
            $now = max($now, time());
            self::requireRevision($period, $expectedRevision);
            if (self::isClosedRow($period)) {
                throw new DomainException('fiscal_period_already_closed');
            }
            $year = $this->requireYear($spaceId, (int)$period['year_id']);
            if ((string)$year['status'] !== 'ready_for_closure') {
                throw new DomainException('fiscal_year_not_prepared');
            }
            $cutoff = (string)$period['ends_on'];
            $revision = $expectedRevision + 1;
            $this->bump('lf_fiscal_periods', $spaceId, $periodId, $expectedRevision, [
                'status' => self::STATUS_CLOSED, 'closed_at' => $now, 'closed_by' => $actor,
                'close_reason' => $reason, 'close_revision' => $revision, 'cutoff' => $cutoff,
            ], $actor, $now);
            $auditId = $this->audit($spaceId, $actor, 'fiscal_period.closed', 'fiscal_period', $periodId, $now);
            $this->event($spaceId, $periodId, 'close', $actor, $reason, $revision, $cutoff, $auditId, $now);
            return ['year' => $this->yearWithPeriods($spaceId, (int)$period['year_id']),
                'period' => self::castPeriod($this->requirePeriod($spaceId, $periodId))];
        });
    }

    /**
     * closed -> open, explicit and audited, with a mandatory reason. Changes
     * only the period state; no posted fact and no access grant is touched.
     */
    public function reopen(int $spaceId, int $periodId, int $expectedRevision, string $reason): array {
        $reason = self::reason($reason);
        self::revision($expectedRevision);
        return $this->mutate($spaceId, function (string $actor, int $now) use (
            $spaceId, $periodId, $expectedRevision, $reason
        ): array {
            $period = $this->requirePeriod($spaceId, $periodId, true);
            $now = max($now, time());
            self::requireRevision($period, $expectedRevision);
            if (!self::isClosedRow($period)) {
                throw new DomainException('fiscal_period_not_closed');
            }
            $cutoff = (string)$period['cutoff'];
            $revision = $expectedRevision + 1;
            $this->bump('lf_fiscal_periods', $spaceId, $periodId, $expectedRevision, [
                'status' => self::STATUS_OPEN, 'closed_at' => null, 'closed_by' => null,
                'close_reason' => null, 'close_revision' => null, 'cutoff' => null,
            ], $actor, $now);
            $auditId = $this->audit($spaceId, $actor, 'fiscal_period.reopened', 'fiscal_period', $periodId, $now);
            $this->event($spaceId, $periodId, 'reopen', $actor, $reason, $revision, $cutoff, $auditId, $now);
            return ['year' => $this->yearWithPeriods($spaceId, (int)$period['year_id']),
                'period' => self::castPeriod($this->requirePeriod($spaceId, $periodId))];
        });
    }

    /**
     * Posting guard. MUST be called by every posting path inside its own open
     * authoritative transaction, after its capability check and after its
     * idempotent-replay lookup (a replay writes nothing and is never denied).
     * Performs NO capability check. Locks the covering period row (first in the
     * lock order) so a concurrent close() or reopen() serializes with the
     * caller. A date outside every period definition stays allowed.
     *
     * @throws DomainException fiscal_period_closed
     */
    public function assertPostingAllowed(int $spaceId, string $date): void {
        if ($this->lockPeriodClosed($spaceId, $date)) {
            throw new DomainException('fiscal_period_closed');
        }
    }

    /**
     * Locks the covering period row and reports whether it is closed. For
     * callers that must resolve an idempotent replay before denying.
     */
    public function lockPeriodClosed(int $spaceId, string $date): bool {
        try {
            self::assertDate($date);
        } catch (DomainException) {
            return false;
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'status')->from('lf_fiscal_periods')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->lte('starts_on', $q->createNamedParameter($date)))
            ->andWhere($q->expr()->gte('ends_on', $q->createNamedParameter($date)))
            ->setMaxResults(1);
        $sqlite = $this->db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE;
        if ($sqlite) {
            // SQLite has no row locks: take the single write lock now so close
            // and post serialize instead of failing later on snapshot promotion.
            $lock = $this->db->getQueryBuilder();
            $lock->update('lf_fiscal_periods')->set('id', 'id')
                ->where($lock->expr()->eq('space_id', $lock->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($lock->expr()->lte('starts_on', $lock->createNamedParameter($date)))
                ->andWhere($lock->expr()->gte('ends_on', $lock->createNamedParameter($date)));
            $this->contended(static fn () => $lock->executeStatement());
        } else {
            $q->forUpdate();
        }
        $row = $this->contended(static fn () => $q->executeQuery()->fetchAssociative());
        if ($row === false && !$sqlite) {
            // No covering period: an empty locking read locks nothing on some
            // engines, so a period could be defined, prepared and closed over
            // this date while the caller's transaction is open. Definition and
            // closure writes serialize on the workspace row (mutate()), so take
            // that lock now (no period lock is held in this branch, keeping the
            // order space row -> period row acyclic) and read again with a
            // locking read, which sees the latest committed state.
            $space = $this->db->getQueryBuilder();
            $space->update('lf_spaces')->set('id', 'id')
                ->where($space->expr()->eq('id', $space->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
            $this->contended(static fn () => $space->executeStatement());
            $row = $this->contended(static fn () => $q->executeQuery()->fetchAssociative());
        }
        return $row !== false && (string)$row['status'] === self::STATUS_CLOSED;
    }

    /**
     * Runs one locking statement and maps lock contention to
     * account_reference_busy, keeping the database exception as previous so
     * callers can tell whether a retry is worthwhile.
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    private function contended(callable $fn): mixed {
        try {
            return $fn();
        } catch (DatabaseException $e) {
            $message = strtolower($e->getMessage());
            if (in_array($e->getReason(), [
                DatabaseException::REASON_DEADLOCK,
                DatabaseException::REASON_LOCK_WAIT_TIMEOUT,
            ], true) || str_contains($message, 'database is locked') || str_contains($message, 'database is busy')) {
                throw new DomainException('account_reference_busy', previous: $e);
            }
            throw $e;
        }
    }

    /**
     * Whether an account_reference_busy denial is transient and worth a retry
     * from a fresh transaction: SQLite contention or a deadlock. A non-SQLite
     * lock-wait timeout already waited a full timeout and is surfaced at once.
     */
    public static function isRetryableBusy(DomainException $e): bool {
        if ($e->getMessage() !== 'account_reference_busy') {
            return false;
        }
        $previous = $e->getPrevious();
        if (!$previous instanceof DatabaseException) {
            return true;
        }
        $message = strtolower($previous->getMessage());
        return $previous->getReason() === DatabaseException::REASON_DEADLOCK
            || str_contains($message, 'database is locked')
            || str_contains($message, 'database is busy');
    }

    /** @param array<string,mixed> $row */
    private static function isClosedRow(array $row): bool {
        return (string)($row['status'] ?? self::STATUS_OPEN) === self::STATUS_CLOSED;
    }

    private static function reason(string $reason): string {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 255 || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new DomainException('invalid_fiscal_reason');
        }
        return $reason;
    }

    private function event(int $spaceId, int $periodId, string $action, string $actor, string $reason,
        int $revision, string $cutoff, int $auditId, int $now): void {
        $this->writer->insert('lf_fiscal_period_events', [
            'space_id' => $spaceId, 'period_id' => $periodId, 'action' => $action, 'actor_uid' => $actor,
            'reason' => $reason, 'revision' => $revision, 'cutoff' => $cutoff,
            'audit_id' => $auditId, 'occurred_at' => $now,
        ]);
    }

    /**
     * True when the periods, ordered by start, begin on the year's first day,
     * each follows the previous day exactly and the last ends on the year's last day.
     * @param array<string,mixed> $year
     * @param list<array<string,mixed>> $periods
     */
    public static function isContiguous(array $year, array $periods): bool {
        if ($periods === []) {
            return false;
        }
        usort($periods, static fn(array $a, array $b): int => strcmp((string)$a['starts_on'], (string)$b['starts_on']));
        $expected = (string)$year['starts_on'];
        foreach ($periods as $period) {
            if ((string)$period['starts_on'] !== $expected) {
                return false;
            }
            $expected = self::nextDay((string)$period['ends_on']);
        }
        return $expected === self::nextDay((string)$year['ends_on']);
    }

    public static function nextDay(string $date): string {
        $day = self::assertDate($date);
        return $day->modify('+1 day')->format('Y-m-d');
    }

    /** Strict calendar day, including 29 February only in leap years. */
    public static function assertDate(string $date): DateTimeImmutable {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date) !== 1) {
            throw new DomainException('invalid_fiscal_date');
        }
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($day === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $day->format('Y-m-d') !== $date
            || (int)$day->format('Y') < self::MIN_YEAR || (int)$day->format('Y') > self::MAX_YEAR) {
            throw new DomainException('invalid_fiscal_date');
        }
        return $day;
    }

    private static function range(string $startsOn, string $endsOn): void {
        self::assertDate($startsOn);
        self::assertDate($endsOn);
        if ($startsOn > $endsOn) {
            throw new DomainException('invalid_fiscal_range');
        }
    }

    private static function key(string $key): string {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new DomainException('invalid_fiscal_key');
        }
        return $key;
    }

    private static function label(string $label): string {
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > 120 || preg_match('/[\x00-\x1F\x7F]/', $label) === 1) {
            throw new DomainException('invalid_fiscal_label');
        }
        return $label;
    }

    private static function revision(int $revision): void {
        if ($revision < 1) {
            throw new DomainException('invalid_revision');
        }
    }

    /** @param array<string,mixed> $row */
    private static function requireRevision(array $row, int $expected): void {
        if ((int)$row['revision'] !== $expected) {
            throw new DomainException('revision_conflict');
        }
    }

    /** @param array<string,mixed> $year */
    private static function requireDraft(array $year): void {
        if ((string)$year['status'] !== 'draft') {
            throw new DomainException('fiscal_year_not_draft');
        }
    }

    /**
     * Serializes definition writes of one workspace (row lock on the workspace
     * row; database lock on SQLite) so overlap and contiguity checks cannot race.
     */
    private function mutate(int $spaceId, callable $work): array {
        // Transient contention (SQLite writer lock, deadlock) rolled the whole
        // transaction back before any write: retry from a fresh transaction,
        // as the posting paths do, so close/reopen serialize with posts and
        // other closes and end in 200 or a deterministic state error. A
        // non-SQLite lock-wait timeout is not retried (it already waited).
        $sqlite = $this->db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE;
        for ($retries = 0; ; ++$retries) {
            try {
                return $this->mutateOnce($spaceId, $work);
            } catch (DomainException $e) {
                $previous = $e->getPrevious();
                $retryable = $e->getMessage() === 'fiscal_period_busy'
                    && $previous instanceof DatabaseException
                    && ($sqlite || $previous->getReason() === DatabaseException::REASON_DEADLOCK);
                if (!$retryable || $retries >= 19) {
                    throw $e;
                }
                usleep(30000);
            }
        }
    }

    private function mutateOnce(int $spaceId, callable $work): array {
        $this->access->requireFinancialCapability($spaceId, self::CAPABILITY);
        $actor = $this->access->uid();
        $this->db->beginTransaction();
        try {
            $lock = $this->db->getQueryBuilder();
            $lock->update('lf_spaces')->set('id', 'id')
                ->where($lock->expr()->eq('id', $lock->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->executeStatement();
            $result = $work($actor, time());
            $this->access->requireFinancialCapability($spaceId, self::CAPABILITY);
            $this->db->commit();
            return $result;
        } catch (DatabaseException $e) {
            $this->db->rollBack();
            if ($e->getReason() === DatabaseException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('fiscal_key_conflict');
            }
            if (in_array($e->getReason(), [
                DatabaseException::REASON_DEADLOCK,
                DatabaseException::REASON_LOCK_WAIT_TIMEOUT,
            ], true) || (str_contains(strtolower($e->getMessage()), 'database is locked')
                && str_contains(strtoupper($e->getMessage()), 'SQLSTATE[HY000]'))) {
                // Retryable contention (SQLite writer lock, deadlock, lock
                // timeout): nothing was written; the caller re-reads and retries.
                throw new DomainException('fiscal_period_busy', previous: $e);
            }
            throw $e;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** @return array<string,mixed> */
    private function requireYear(int $spaceId, int $yearId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_fiscal_years')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($yearId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            // Same answer for absent and other-workspace identifiers.
            throw new DomainException('fiscal_year_not_found');
        }
        return $row;
    }

    /** @return array<string,mixed> */
    private function requirePeriod(int $spaceId, int $periodId, bool $lock = false): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_fiscal_periods')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($periodId, IQueryBuilder::PARAM_INT)));
        if ($lock && $this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
            $q->forUpdate();
        }
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new DomainException('fiscal_period_not_found');
        }
        return $row;
    }

    /** @return list<array<string,mixed>> */
    private function periodRows(int $spaceId, int $yearId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_fiscal_periods')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('year_id', $q->createNamedParameter($yearId, IQueryBuilder::PARAM_INT)))
            ->orderBy('starts_on', 'ASC')->addOrderBy('id', 'ASC');
        return $q->executeQuery()->fetchAllAssociative();
    }

    /** @return array<string,mixed> */
    private function yearWithPeriods(int $spaceId, int $yearId): array {
        return self::castYear($this->requireYear($spaceId, $yearId), $this->periodRows($spaceId, $yearId));
    }

    private function assertKeyFree(string $table, int $spaceId, string $key): void {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from($table)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('public_key', $q->createNamedParameter($key)))
            ->setMaxResults(1);
        if ($q->executeQuery()->fetchOne() !== false) {
            throw new DomainException('fiscal_key_conflict');
        }
    }

    private function assertNoOverlap(string $table, int $spaceId, string $startsOn, string $endsOn,
        int $exceptId, string $error): void {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from($table)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->lte('starts_on', $q->createNamedParameter($endsOn)))
            ->andWhere($q->expr()->gte('ends_on', $q->createNamedParameter($startsOn)))
            ->andWhere($q->expr()->neq('id', $q->createNamedParameter($exceptId, IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        if ($q->executeQuery()->fetchOne() !== false) {
            throw new DomainException($error);
        }
    }

    /** @param array<string,scalar|null> $values Revision always advances by one. */
    private function bump(string $table, int $spaceId, int $id, int $expectedRevision, array $values,
        string $actor, int $now): void {
        $q = $this->db->getQueryBuilder();
        $q->update($table);
        foreach ($values as $name => $value) {
            $q->set($name, $q->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
        }
        $q->set('revision', $q->createNamedParameter($expectedRevision + 1, IQueryBuilder::PARAM_INT))
            ->set('updated_by', $q->createNamedParameter($actor))
            ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('revision', $q->createNamedParameter($expectedRevision, IQueryBuilder::PARAM_INT)));
        if ($q->executeStatement() !== 1) {
            throw new DomainException('revision_conflict');
        }
    }

    /** @return int Identifier of the audit row, stored with closure events. */
    private function audit(int $spaceId, string $actor, string $action, string $entity, int $entityId, int $now): int {
        $this->writer->insert('lf_audit', [
            'space_id' => $spaceId, 'actor_uid' => $actor, 'action' => $action,
            'entity' => $entity, 'entity_id' => $entityId, 'occurred_at' => $now,
        ]);
        return (int)$this->db->lastInsertId('*PREFIX*lf_audit');
    }

    /**
     * @param array<string,mixed> $row
     * @param list<array<string,mixed>>|null $periods null omits the nested list
     * @return array<string,mixed>
     */
    private static function castYear(array $row, ?array $periods): array {
        $out = [
            'id' => (int)$row['id'],
            'spaceId' => (int)$row['space_id'],
            'key' => (string)$row['public_key'],
            'label' => (string)$row['label'],
            'startsOn' => (string)$row['starts_on'],
            'endsOn' => (string)$row['ends_on'],
            'status' => (string)$row['status'],
            'revision' => (int)$row['revision'],
            'createdBy' => (string)$row['created_by'],
            'createdAt' => (int)$row['created_at'],
            'updatedBy' => (string)$row['updated_by'],
            'updatedAt' => (int)$row['updated_at'],
        ];
        if ($periods !== null) {
            $out['contiguous'] = self::isContiguous($row, $periods);
            $out['periods'] = array_map([self::class, 'castPeriod'], $periods);
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function castPeriod(array $row): array {
        return [
            'id' => (int)$row['id'],
            'spaceId' => (int)$row['space_id'],
            'yearId' => (int)$row['year_id'],
            'key' => (string)$row['public_key'],
            'label' => (string)$row['label'],
            'startsOn' => (string)$row['starts_on'],
            'endsOn' => (string)$row['ends_on'],
            'status' => self::isClosedRow($row) ? self::STATUS_CLOSED : self::STATUS_OPEN,
            'revision' => (int)$row['revision'],
            'closedAt' => ($row['closed_at'] ?? null) === null ? null : (int)$row['closed_at'],
            'closedBy' => ($row['closed_by'] ?? null) === null ? null : (string)$row['closed_by'],
            'reason' => ($row['close_reason'] ?? null) === null ? null : (string)$row['close_reason'],
            'closeRevision' => ($row['close_revision'] ?? null) === null ? null : (int)$row['close_revision'],
            'cutoff' => ($row['cutoff'] ?? null) === null ? null : (string)$row['cutoff'],
            'createdBy' => (string)$row['created_by'],
            'createdAt' => (int)$row['created_at'],
            'updatedBy' => (string)$row['updated_by'],
            'updatedAt' => (int)$row['updated_at'],
        ];
    }
}
