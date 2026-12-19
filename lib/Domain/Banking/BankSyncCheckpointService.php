<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DomainException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Durable synchronization progress and an expiring, fenced lease per bank
 * connection (#352). Service-only: a future worker is not an HTTP client, runs
 * as the reserved core service actor and never as a user session. Writes pass
 * BankConnectionService::requireExecutionContext() first, so a paused, revoked,
 * foreign-workspace or unknown connection is rejected before any write.
 *
 * Window rule (no accounting policy is invented): a completed window is the
 * half-open unix-second interval [start, end). The checkpoint never advances
 * for an incomplete window, for end <= start, or when end is before the stored
 * end. Each acquisition raises the fence, so a stale holder can never renew,
 * release or complete. No credential, secret or credential reference is stored
 * or returned; history rows are append-only and survive revocation.
 */
final class BankSyncCheckpointService {
    /** Reserved non-user identity: ':' is not a valid Nextcloud uid character. */
    public const SERVICE_ACTOR = 'librefinance:core-service';
    public const MIN_TTL = 1;
    public const MAX_TTL = 3600;
    private const HISTORY_PAGE = 100;

    public function __construct(
        private IDBConnection $db,
        private BankConnectionService $connections,
        private ITimeFactory $clock,
    ) {}

    /** Pure rule: holder is a bounded opaque worker id. */
    public static function validateHolder(string $holder): void {
        if (preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $holder) !== 1) {
            throw new DomainException('sync_holder_invalid');
        }
    }

    public static function validateTtl(int $ttl): void {
        if ($ttl < self::MIN_TTL || $ttl > self::MAX_TTL) {
            throw new DomainException('sync_ttl_invalid');
        }
    }

    /** Pure rule: half-open window, completeness and monotonic end. */
    public static function validateWindow(int $start, int $end, bool $complete, ?int $storedEnd): void {
        if (!$complete) {
            throw new DomainException('sync_window_incomplete');
        }
        if ($start < 0 || $end <= $start) {
            throw new DomainException('sync_window_invalid');
        }
        if ($storedEnd !== null && $end < $storedEnd) {
            throw new DomainException('sync_checkpoint_backwards');
        }
    }

    /** Pure rule: the holder and fence match and the lease has not expired. */
    public static function leaseValid(?string $storedHolder, int $storedFence, ?int $expiresAt,
        string $holder, int $fence, int $now): bool {
        return $storedHolder !== null && $storedHolder === $holder && $storedFence === $fence
            && $expiresAt !== null && $expiresAt > $now;
    }

    /**
     * @return array<string,mixed> lease: spaceId, connectionId, fence, expiresAt, revision
     */
    public function acquire(int $spaceId, int $connectionId, string $holder, int $ttl): array {
        $this->connections->requireExecutionContext($spaceId, $connectionId);
        self::validateHolder($holder);
        self::validateTtl($ttl);
        $now = $this->clock->getTime();
        $this->ensureRow($spaceId, $connectionId, $now);
        $row = $this->row($spaceId, $connectionId);
        if ($row['lease_holder'] !== null && (int)$row['lease_expires_at'] > $now) {
            throw new DomainException('sync_lease_held');
        }
        $fence = (int)$row['fence'] + 1;
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $q->update('lfb_sync_checkpoints')
                ->set('lease_holder', $q->createNamedParameter($holder))
                ->set('lease_expires_at', $q->createNamedParameter($now + $ttl, IQueryBuilder::PARAM_INT))
                ->set('fence', $q->createNamedParameter($fence, IQueryBuilder::PARAM_INT))
                ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
                ->where($this->key($q, $spaceId, $connectionId))
                ->andWhere($q->expr()->eq('fence', $q->createNamedParameter((int)$row['fence'], IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->orX(
                    $q->expr()->isNull('lease_holder'),
                    $q->expr()->lte('lease_expires_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT)),
                ));
            if ($q->executeStatement() !== 1) {
                // A concurrent acquirer won the compare-and-swap.
                throw new DomainException('sync_lease_held');
            }
            $this->appendHistory($spaceId, $connectionId, 'acquired', $fence, (int)$row['revision'], null, null, $holder, $now);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return ['spaceId' => $spaceId, 'connectionId' => $connectionId, 'fence' => $fence,
            'expiresAt' => $now + $ttl, 'revision' => (int)$row['revision']];
    }

    /** @return array<string,mixed> */
    public function renew(int $spaceId, int $connectionId, string $holder, int $fence, int $ttl): array {
        $this->connections->requireExecutionContext($spaceId, $connectionId);
        self::validateHolder($holder);
        self::validateTtl($ttl);
        $now = $this->clock->getTime();
        $q = $this->db->getQueryBuilder();
        $q->update('lfb_sync_checkpoints')
            ->set('lease_expires_at', $q->createNamedParameter($now + $ttl, IQueryBuilder::PARAM_INT))
            ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->where($this->key($q, $spaceId, $connectionId))
            ->andWhere($q->expr()->eq('lease_holder', $q->createNamedParameter($holder)))
            ->andWhere($q->expr()->eq('fence', $q->createNamedParameter($fence, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('lease_expires_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT)));
        if ($q->executeStatement() !== 1) {
            throw new DomainException('sync_lease_stale');
        }
        return ['spaceId' => $spaceId, 'connectionId' => $connectionId, 'fence' => $fence,
            'expiresAt' => $now + $ttl, 'revision' => (int)$this->row($spaceId, $connectionId)['revision']];
    }

    public function release(int $spaceId, int $connectionId, string $holder, int $fence): void {
        $this->connections->requireExecutionContext($spaceId, $connectionId);
        self::validateHolder($holder);
        $now = $this->clock->getTime();
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $q->update('lfb_sync_checkpoints')
                ->set('lease_holder', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
                ->set('lease_expires_at', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
                ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
                ->where($this->key($q, $spaceId, $connectionId))
                ->andWhere($q->expr()->eq('lease_holder', $q->createNamedParameter($holder)))
                ->andWhere($q->expr()->eq('fence', $q->createNamedParameter($fence, IQueryBuilder::PARAM_INT)));
            if ($q->executeStatement() !== 1) {
                throw new DomainException('sync_lease_stale');
            }
            $row = $this->row($spaceId, $connectionId);
            $this->appendHistory($spaceId, $connectionId, 'released', $fence, (int)$row['revision'], null, null, $holder, $now);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Advance the checkpoint to the completed window [windowStart, windowEnd).
     *
     * @return array<string,mixed>
     */
    public function complete(int $spaceId, int $connectionId, string $holder, int $fence,
        int $windowStart, int $windowEnd, bool $complete = true, ?int $stagedCount = null): array {
        $this->connections->requireExecutionContext($spaceId, $connectionId);
        self::validateHolder($holder);
        $now = $this->clock->getTime();
        $this->db->beginTransaction();
        try {
            $row = $this->row($spaceId, $connectionId);
            if (!self::leaseValid($row['lease_holder'] === null ? null : (string)$row['lease_holder'],
                (int)$row['fence'], $row['lease_expires_at'] === null ? null : (int)$row['lease_expires_at'],
                $holder, $fence, $now)) {
                throw new DomainException('sync_lease_stale');
            }
            self::validateWindow($windowStart, $windowEnd, $complete,
                $row['window_end'] === null ? null : (int)$row['window_end']);
            $revision = (int)$row['revision'];
            $q = $this->db->getQueryBuilder();
            $q->update('lfb_sync_checkpoints')
                ->set('window_start', $q->createNamedParameter($windowStart, IQueryBuilder::PARAM_INT))
                ->set('window_end', $q->createNamedParameter($windowEnd, IQueryBuilder::PARAM_INT))
                ->set('revision', $q->createNamedParameter($revision + 1, IQueryBuilder::PARAM_INT))
                ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
                ->set('last_status', $q->createNamedParameter('ok'))
                ->set('last_failure_code', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
                ->set('last_attempt_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
                ->set('last_success_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
                ->set('staged_count', $q->createNamedParameter($stagedCount ?? 0, IQueryBuilder::PARAM_INT))
                ->set('pending_start', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
                ->where($this->key($q, $spaceId, $connectionId))
                ->andWhere($q->expr()->eq('revision', $q->createNamedParameter($revision, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('lease_holder', $q->createNamedParameter($holder)))
                ->andWhere($q->expr()->eq('fence', $q->createNamedParameter($fence, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->gt('lease_expires_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT)));
            if ($q->executeStatement() !== 1) {
                throw new DomainException('sync_lease_stale');
            }
            $this->appendHistory($spaceId, $connectionId, 'completed', $fence, $revision + 1,
                $windowStart, $windowEnd, $holder, $now);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->present($this->row($spaceId, $connectionId), $now);
    }

    /**
     * Durable resume point (end of the last completed window) for a worker,
     * after requireExecutionContext(); null before the first completed window.
     */
    public function resumePoint(int $spaceId, int $connectionId): ?int {
        $this->connections->requireExecutionContext($spaceId, $connectionId);
        $row = $this->row($spaceId, $connectionId);
        return $row['window_end'] === null ? null : (int)$row['window_end'];
    }

    /**
     * Fix the start of the initial window once (first writer wins, under the
     * current lease) and return the stored value, so a retry after an
     * interrupted or failed first run covers the same range. Completed
     * checkpoint progress is never touched.
     */
    public function claimInitialStart(int $spaceId, int $connectionId, string $holder, int $fence,
        int $candidate): int {
        self::validateHolder($holder);
        $now = $this->clock->getTime();
        $q = $this->db->getQueryBuilder();
        $q->update('lfb_sync_checkpoints')
            ->set('pending_start', $q->createNamedParameter($candidate, IQueryBuilder::PARAM_INT))
            ->where($this->key($q, $spaceId, $connectionId))
            ->andWhere($q->expr()->isNull('pending_start'))
            ->andWhere($q->expr()->isNull('window_end'))
            ->andWhere($q->expr()->eq('lease_holder', $q->createNamedParameter($holder)))
            ->andWhere($q->expr()->eq('fence', $q->createNamedParameter($fence, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('lease_expires_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT)));
        $q->executeStatement();
        $row = $this->row($spaceId, $connectionId);
        if ($row['lease_holder'] !== $holder || (int)$row['fence'] !== $fence) {
            throw new DomainException('sync_lease_stale');
        }
        return ($row['pending_start'] ?? null) === null ? $candidate : (int)$row['pending_start'];
    }

    /** Pure rule: a failure code is a short lowercase identifier, never free text. */
    public static function validateFailureCode(string $code): void {
        if (preg_match('/\A[a-z][a-z0-9_]{1,63}\z/D', $code) !== 1) {
            throw new DomainException('sync_failure_code_invalid');
        }
    }

    /**
     * Record a failed attempt for the CURRENT lease only. The checkpoint window
     * and revision are never touched; a stale holder or fence records nothing.
     * Only the actionable code is stored (no message, payload or credential).
     */
    public function recordFailure(int $spaceId, int $connectionId, string $holder, int $fence,
        string $failureCode): void {
        self::validateHolder($holder);
        self::validateFailureCode($failureCode);
        $now = $this->clock->getTime();
        $q = $this->db->getQueryBuilder();
        $q->update('lfb_sync_checkpoints')
            ->set('last_status', $q->createNamedParameter('failed'))
            ->set('last_failure_code', $q->createNamedParameter($failureCode))
            ->set('last_attempt_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->where($this->key($q, $spaceId, $connectionId))
            ->andWhere($q->expr()->eq('lease_holder', $q->createNamedParameter($holder)))
            ->andWhere($q->expr()->eq('fence', $q->createNamedParameter($fence, IQueryBuilder::PARAM_INT)));
        $q->executeStatement();
    }

    /**
     * Record a successful attempt that does not complete a window (near-real-time
     * refresh) for the CURRENT lease only: clears a previous failure so the
     * status reflects the recovery. Window, revision and history are untouched;
     * a stale holder or fence records nothing.
     */
    public function recordSuccess(int $spaceId, int $connectionId, string $holder, int $fence): void {
        self::validateHolder($holder);
        $now = $this->clock->getTime();
        $q = $this->db->getQueryBuilder();
        $q->update('lfb_sync_checkpoints')
            ->set('last_status', $q->createNamedParameter('ok'))
            ->set('last_failure_code', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
            ->set('last_attempt_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->set('last_success_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->where($this->key($q, $spaceId, $connectionId))
            ->andWhere($q->expr()->eq('lease_holder', $q->createNamedParameter($holder)))
            ->andWhere($q->expr()->eq('fence', $q->createNamedParameter($fence, IQueryBuilder::PARAM_INT)));
        $q->executeStatement();
    }

    /**
     * Checkpoint, revision and lease status for a reader with bank.read. The
     * lease holder is never returned.
     *
     * @return array<string,mixed>
     */
    public function status(int $spaceId, int $connectionId): array {
        $this->connections->requireReadableConnection($spaceId, $connectionId);
        $now = $this->clock->getTime();
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_sync_checkpoints')->where($this->key($q, $spaceId, $connectionId));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            return ['connectionId' => $connectionId, 'windowStart' => null, 'windowEnd' => null,
                'revision' => 0, 'fence' => 0, 'leased' => false, 'leaseExpiresAt' => null,
                'lastStatus' => null, 'lastFailureCode' => null, 'lastAttemptAt' => null,
                'lastSuccessAt' => null, 'stagedCount' => null];
        }
        return $this->present($row, $now);
    }

    /**
     * One bounded page of append-only history (oldest first), readable after
     * the connection was revoked.
     *
     * @return array<string,mixed>
     */
    public function history(int $spaceId, int $connectionId, int $afterId = 0): array {
        $this->connections->requireReadableConnection($spaceId, $connectionId);
        if ($afterId < 0) {
            throw new DomainException('invalid_cursor');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_sync_history')->where($this->key($q, $spaceId, $connectionId))
            ->andWhere($q->expr()->gt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')->setMaxResults(self::HISTORY_PAGE + 1);
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > self::HISTORY_PAGE;
        $rows = array_slice($rows, 0, self::HISTORY_PAGE);
        $entries = array_map(static fn(array $r): array => ['id' => (int)$r['id'],
            'event' => (string)$r['event'], 'fence' => (int)$r['fence'], 'revision' => (int)$r['revision'],
            'windowStart' => $r['window_start'] === null ? null : (int)$r['window_start'],
            'windowEnd' => $r['window_end'] === null ? null : (int)$r['window_end'],
            'actorUid' => (string)$r['actor_uid'], 'occurredAt' => (int)$r['occurred_at']], $rows);
        return ['history' => $entries, 'nextAfterId' => $more ? (int)end($rows)['id'] : null];
    }

    private function key(IQueryBuilder $q, int $spaceId, int $connectionId): \OCP\DB\QueryBuilder\ICompositeExpression {
        return $q->expr()->andX(
            $q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)),
            $q->expr()->eq('connection_id', $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT)),
        );
    }

    private function ensureRow(int $spaceId, int $connectionId, int $now): void {
        $q = $this->db->getQueryBuilder();
        $q->insert('lfb_sync_checkpoints')->values([
            'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
            'connection_id' => $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT),
            'revision' => $q->createNamedParameter(0, IQueryBuilder::PARAM_INT),
            'fence' => $q->createNamedParameter(0, IQueryBuilder::PARAM_INT),
            'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
            'updated_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
        ]);
        try {
            $q->executeStatement();
        } catch (DbException $e) {
            // A concurrent first acquirer created the single row.
            if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
        }
    }

    /** @return array<string,mixed> */
    private function row(int $spaceId, int $connectionId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_sync_checkpoints')->where($this->key($q, $spaceId, $connectionId));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            // Only possible for a connection that never acquired a lease.
            throw new DomainException('sync_lease_stale');
        }
        return $row;
    }

    private function appendHistory(int $spaceId, int $connectionId, string $event, int $fence, int $revision,
        ?int $start, ?int $end, string $holder, int $now): void {
        $q = $this->db->getQueryBuilder();
        $q->insert('lfb_sync_history')->values([
            'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
            'connection_id' => $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT),
            'event' => $q->createNamedParameter($event),
            'fence' => $q->createNamedParameter($fence, IQueryBuilder::PARAM_INT),
            'revision' => $q->createNamedParameter($revision, IQueryBuilder::PARAM_INT),
            'window_start' => $q->createNamedParameter($start, $start === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
            'window_end' => $q->createNamedParameter($end, $end === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
            'holder' => $q->createNamedParameter($holder),
            'actor_uid' => $q->createNamedParameter(self::SERVICE_ACTOR),
            'occurred_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
        ])->executeStatement();
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function present(array $row, int $now): array {
        $expires = $row['lease_expires_at'] === null ? null : (int)$row['lease_expires_at'];
        return ['connectionId' => (int)$row['connection_id'],
            'windowStart' => $row['window_start'] === null ? null : (int)$row['window_start'],
            'windowEnd' => $row['window_end'] === null ? null : (int)$row['window_end'],
            'revision' => (int)$row['revision'], 'fence' => (int)$row['fence'],
            'leased' => $row['lease_holder'] !== null && $expires !== null && $expires > $now,
            'leaseExpiresAt' => $row['lease_holder'] === null ? null : $expires,
            'lastStatus' => ($row['last_status'] ?? null) === null ? null : (string)$row['last_status'],
            'lastFailureCode' => ($row['last_failure_code'] ?? null) === null ? null : (string)$row['last_failure_code'],
            'lastAttemptAt' => ($row['last_attempt_at'] ?? null) === null ? null : (int)$row['last_attempt_at'],
            'lastSuccessAt' => ($row['last_success_at'] ?? null) === null ? null : (int)$row['last_success_at'],
            'stagedCount' => ($row['staged_count'] ?? null) === null ? null : (int)$row['staged_count']];
    }
}
