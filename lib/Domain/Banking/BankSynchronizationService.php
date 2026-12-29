<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use OCA\LibreFinance\Domain\Banking\Providers\BankProviderRegistry;
use OCA\LibreFinance\Domain\Banking\Providers\BankStatementEntry;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Bounded synchronization lifecycle of ONE bank connection. It composes the
 * existing services and adds no parallel facility:
 *
 *  1. BankConnectionService::requireExecutionContext(): enabled, read-only,
 *     authorized account and workspace; nothing is written before this passes.
 *  2. BankSyncCheckpointService::acquire(): expiring, fenced lease.
 *  3. A bounded half-open window [start, end) is fetched from the registered
 *     provider (read-only; never a payment, Pix or posting).
 *  4. ProviderStatementIngestionService::accept(): PENDING evidence with stable
 *     identities; a replay is idempotent, a conflict rejects the whole batch.
 *  5. BankSyncCheckpointService::complete() only after staging was verified.
 *
 * Windows are whole UTC days. The initial window starts a bounded number of
 * days back; an incremental window starts at the stored checkpoint end. A
 * window spans at most MAX_WINDOW_DAYS and holds at most MAX_WINDOW_ENTRIES
 * entries, staged in deterministic chunks of at most MAX_ENTRIES (see
 * BankSyncBatchPlanner); the checkpoint advances only after every chunk.
 * An incomplete, conflicting or over-limit result never advances the
 * checkpoint, staged pending evidence is kept, and the next run resumes from
 * the durable checkpoint (an expired lease or restart needs no recovery step).
 * Only a failure code and counters are stored, never a provider message,
 * payload or credential. A run is explicit (manual) or triggered by the opt-in
 * BankSynchronizationJob (#372), which only calls run() as the service actor.
 */
class BankSynchronizationService {
    public const DAY = 86400;
    public const MAX_WINDOW_DAYS = 31;
    public const DEFAULT_HISTORY_DAYS = 90;
    public const MAX_HISTORY_DAYS = 366;
    /** Entries per ingestion batch (chunk). */
    public const MAX_ENTRIES = ProviderStatementIngestionService::MAX_ENTRIES;
    /** Entries per whole window (processed in chunks of MAX_ENTRIES). */
    public const MAX_WINDOW_ENTRIES = BankSyncBatchPlanner::WINDOW_LIMIT;
    public const LEASE_TTL = 300;
    public const CATCHUP_CONNECTIONS = 10;
    public const CATCHUP_WINDOWS = 3;
    /**
     * Days re-read by the near-real-time refresh: the last completed UTC day and
     * the current, still open one. Bank dates are local (for example UTC-3), so
     * the previous UTC day is re-read until it is certainly closed at the bank.
     */
    public const RECENT_DAYS = 2;
    /** Default seconds between scheduled passes: near real time with the usual 5-minute system cron. */
    public const SCHEDULE_INTERVAL = 300;
    public const MIN_SCHEDULE_INTERVAL = 60;
    public const MAX_SCHEDULE_INTERVAL = 3600;

    /** Failures of the ingestion that mean the evidence conflicts with stored evidence. */
    private const CONFLICT_CODES = ['bank_import_conflict', 'provider_batch_conflict',
        'invalid_import_transaction', 'invalid_import_batch'];

    /** Provider-facing failure codes (documented in BankProviderInterface). */
    public const PROVIDER_CODES = ['sync_rate_limited', 'sync_access_rejected', 'sync_provider_unavailable',
        'sync_binding_mismatch', 'sync_review_required', 'sync_reader_unavailable'];

    /** Core codes kept for compatibility (lease codes are raised by the checkpoint service). */
    public const CORE_CODES = ['sync_evidence_conflict', 'sync_result_invalid', 'sync_result_too_large',
        'sync_result_out_of_window', 'sync_staging_unverified', 'sync_connection_inactive',
        'sync_history_invalid', 'sync_provider_failed', 'sync_window_incomplete',
        'sync_lease_held', 'sync_lease_stale'];

    public function __construct(
        private BankConnectionService $connections,
        private BankSyncCheckpointService $checkpoints,
        private BankProviderRegistry $providers,
        private ProviderStatementIngestionService $ingestion,
        private ITimeFactory $clock,
    ) {}

    /**
     * Pure rule: the next half-open window, or null when the checkpoint is
     * already at the last completed UTC day.
     *
     * @return ?array{start:int,end:int,hasMore:bool}
     */
    public static function plan(?int $storedEnd, int $now, int $historyDays = self::DEFAULT_HISTORY_DAYS): ?array {
        if ($historyDays < 1 || $historyDays > self::MAX_HISTORY_DAYS) {
            throw new DomainException('sync_history_invalid');
        }
        $limit = intdiv($now, self::DAY) * self::DAY;
        $start = $storedEnd ?? $limit - $historyDays * self::DAY;
        if ($start < 0) {
            $start = 0;
        }
        if ($start >= $limit) {
            return null;
        }
        $end = min($limit, $start + self::MAX_WINDOW_DAYS * self::DAY);
        return ['start' => $start, 'end' => $end, 'hasMore' => $end < $limit];
    }

    /**
     * Pure rule: the near-real-time window [last completed day, end of today),
     * or null while the closed-day history is not caught up (the regular window
     * comes first, so no gap is ever skipped). It never moves the checkpoint.
     *
     * @return ?array{start:int,end:int}
     */
    public static function recentWindow(?int $storedEnd, int $now): ?array {
        $limit = intdiv($now, self::DAY) * self::DAY;
        if ($storedEnd === null || $storedEnd < $limit) {
            return null;
        }
        return ['start' => $limit - (self::RECENT_DAYS - 1) * self::DAY, 'end' => $limit + self::DAY];
    }

    /** Pure rule: configured schedule interval in seconds; empty or invalid means the default. */
    public static function scheduleInterval(string $value): int {
        if (preg_match('/\A[0-9]{1,6}\z/D', $value) !== 1) {
            return self::SCHEDULE_INTERVAL;
        }
        return max(self::MIN_SCHEDULE_INTERVAL, min(self::MAX_SCHEDULE_INTERVAL, (int)$value));
    }

    /** Pure rule: stable, bounded batch key for a window (a replay reuses it). */
    public static function batchKey(int $connectionId, int $start, int $end, ?string $fingerprint = null): string {
        return 'sync-c' . $connectionId . '-' . $start . '-' . $end
            . ($fingerprint === null ? '' : '-' . $fingerprint);
    }

    /** Pure rule: the entry's UTC day overlaps the half-open window. */
    public static function entryInWindow(string $date, int $start, int $end): bool {
        $day = (new DateTimeImmutable($date . ' 00:00:00', new DateTimeZone('UTC')))->getTimestamp();
        return $day < $end && $day + self::DAY > $start;
    }

    /**
     * Pure rule for a failure raised at the PROVIDER boundary (fetch() and the
     * result collection): closed allowlist. Only a DomainException whose message
     * is an exact member of PROVIDER_CODES or CORE_CODES is surfaced; everything
     * else (unknown, malformed, overlong, free text, any other Throwable) is the
     * generic sync_provider_failed. Nothing of the input is kept.
     */
    public static function providerFailureCode(\Throwable $e): string {
        if ($e instanceof DomainException
            && (in_array($e->getMessage(), self::PROVIDER_CODES, true)
                || in_array($e->getMessage(), self::CORE_CODES, true))) {
            return $e->getMessage();
        }
        return 'sync_provider_failed';
    }

    /**
     * Pure rule for the code recorded and surfaced by run(). Core and staging
     * failures keep their pre-#373 identifier and HTTP mapping (a short
     * identifier of a DomainException); conflicts collapse to
     * sync_evidence_conflict; anything else is sync_provider_failed. Provider
     * failures were already restricted by providerFailureCode().
     */
    public static function failureCode(\Throwable $e): string {
        $code = $e->getMessage();
        if ($e instanceof DomainException) {
            if (in_array($code, self::CONFLICT_CODES, true)) {
                return 'sync_evidence_conflict';
            }
            if (preg_match('/\A[a-z][a-z0-9_]{1,63}\z/D', $code) === 1) {
                return $code;
            }
        }
        return 'sync_provider_failed';
    }

    /**
     * Run one window. Exceptions are DomainException codes; failures after the
     * lease was taken are also recorded as safe status.
     *
     * @return array{status:string,windowStart:?int,windowEnd:?int,entries:int,created:int,skipped:int,hasMore:bool}
     */
    public function run(int $spaceId, int $connectionId, ?string $holder = null,
        int $historyDays = self::DEFAULT_HISTORY_DAYS): array {
        $context = $this->connections->requireExecutionContext($spaceId, $connectionId);
        if ($historyDays < 1 || $historyDays > self::MAX_HISTORY_DAYS) {
            throw new DomainException('sync_history_invalid');
        }
        $holder ??= 'sync:' . bin2hex(random_bytes(8));
        $lease = $this->checkpoints->acquire($spaceId, $connectionId, $holder, self::LEASE_TTL);
        $fence = (int)$lease['fence'];
        $committed = false;
        try {
            $now = $this->clock->getTime();
            $stored = $this->checkpoints->resumePoint($spaceId, $connectionId);
            if ($stored === null) {
                // Initial window: fixed once before the fetch and reused until it completes.
                $first = self::plan(null, $now, $historyDays);
                $stored = $this->checkpoints->claimInitialStart($spaceId, $connectionId, $holder, $fence,
                    (int)$first['start']);
            }
            $plan = self::plan($stored, $now, $historyDays);
            if ($plan === null) {
                return ['status' => 'up_to_date', 'windowStart' => null, 'windowEnd' => null,
                    'entries' => 0, 'created' => 0, 'skipped' => 0, 'hasMore' => false];
            }
            $provider = $this->providers->provider($context->providerId);
            if ($provider === null) {
                throw new DomainException('sync_connection_inactive');
            }
            $this->checkpoints->renew($spaceId, $connectionId, $holder, $fence, self::LEASE_TTL);
            try {
                $entries = $this->collect($provider->fetch($context,
                    (new DateTimeImmutable('@' . $plan['start']))->setTimezone(new DateTimeZone('UTC')),
                    (new DateTimeImmutable('@' . $plan['end']))->setTimezone(new DateTimeZone('UTC'))),
                    $plan['start'], $plan['end']);
            } catch (\Throwable $e) {
                // Provider text is never trusted: only an allowlisted code passes
                // through, and the provider exception is deliberately not chained.
                throw new DomainException(self::providerFailureCode($e));
            }
            $staged = ['entries' => 0, 'created' => 0, 'skipped' => 0];
            // Deterministic chunks of at most BATCH_SIZE; the lease is renewed (and a
            // stale worker rejected by the fence) before and after every chunk.
            foreach (BankSyncBatchPlanner::plan($entries) as $chunk) {
                $this->checkpoints->renew($spaceId, $connectionId, $holder, $fence, self::LEASE_TTL);
                $result = $this->ingestion->accept($spaceId, $connectionId,
                    self::batchKey($connectionId, $plan['start'], $plan['end'], BankSyncBatchPlanner::fingerprint($chunk)),
                    $chunk, $context->currency);
                if ((int)$result['entries'] !== count($chunk)
                    || (int)$result['created'] + (int)$result['skipped'] !== count($chunk)) {
                    throw new DomainException('sync_staging_unverified');
                }
                $staged['entries'] += (int)$result['entries'];
                $staged['created'] += (int)$result['created'];
                $staged['skipped'] += (int)$result['skipped'];
                $this->checkpoints->renew($spaceId, $connectionId, $holder, $fence, self::LEASE_TTL);
            }
            $this->checkpoints->renew($spaceId, $connectionId, $holder, $fence, self::LEASE_TTL);
            // Only after EVERY chunk was staged and verified.
            $this->checkpoints->complete($spaceId, $connectionId, $holder, $fence,
                $plan['start'], $plan['end'], true, $staged['created']);
            $committed = true;
            return ['status' => 'completed', 'windowStart' => $plan['start'], 'windowEnd' => $plan['end'],
                'entries' => $staged['entries'], 'created' => $staged['created'],
                'skipped' => $staged['skipped'], 'hasMore' => $plan['hasMore']];
        } catch (\Throwable $e) {
            if ($committed) {
                throw $e;
            }
            $code = self::failureCode($e);
            try {
                $this->checkpoints->recordFailure($spaceId, $connectionId, $holder, $fence, $code);
            } catch (\Throwable) {
                // Status is best effort: the original failure code must surface.
            }
            throw $e instanceof DomainException && $e->getMessage() === $code ? $e : new DomainException($code);
        } finally {
            try {
                $this->checkpoints->release($spaceId, $connectionId, $holder, $fence);
            } catch (\Throwable) {
                // Expired, taken over, deactivated or a storage error: the lease
                // expires on its own and must not replace the run outcome.
            }
        }
    }

    /**
     * Near-real-time read of the recent window (see recentWindow()) for a caught-up
     * connection: the same context gate, fenced lease, provider fetch, window
     * check and verified chunked staging as run(), but the checkpoint is NOT
     * completed, because the current day is still open at the bank. Entries
     * already staged are idempotent replays (same identity, date, amount and
     * description); a changed entry rejects its batch as an evidence conflict.
     *
     * @return array{status:string,windowStart:?int,windowEnd:?int,entries:int,created:int,skipped:int,hasMore:bool}
     */
    public function refreshRecent(int $spaceId, int $connectionId, ?string $holder = null): array {
        $context = $this->connections->requireExecutionContext($spaceId, $connectionId);
        $holder ??= 'sync:' . bin2hex(random_bytes(8));
        $lease = $this->checkpoints->acquire($spaceId, $connectionId, $holder, self::LEASE_TTL);
        $fence = (int)$lease['fence'];
        try {
            $window = self::recentWindow($this->checkpoints->resumePoint($spaceId, $connectionId),
                $this->clock->getTime());
            if ($window === null) {
                return ['status' => 'not_caught_up', 'windowStart' => null, 'windowEnd' => null,
                    'entries' => 0, 'created' => 0, 'skipped' => 0, 'hasMore' => false];
            }
            $provider = $this->providers->provider($context->providerId);
            if ($provider === null) {
                throw new DomainException('sync_connection_inactive');
            }
            try {
                $entries = $this->collect($provider->fetch($context,
                    (new DateTimeImmutable('@' . $window['start']))->setTimezone(new DateTimeZone('UTC')),
                    (new DateTimeImmutable('@' . $window['end']))->setTimezone(new DateTimeZone('UTC'))),
                    $window['start'], $window['end']);
            } catch (\Throwable $e) {
                throw new DomainException(self::providerFailureCode($e));
            }
            $staged = ['entries' => 0, 'created' => 0, 'skipped' => 0];
            foreach (BankSyncBatchPlanner::plan($entries) as $chunk) {
                $this->checkpoints->renew($spaceId, $connectionId, $holder, $fence, self::LEASE_TTL);
                $result = $this->ingestion->accept($spaceId, $connectionId,
                    self::batchKey($connectionId, $window['start'], $window['end'], BankSyncBatchPlanner::fingerprint($chunk)),
                    $chunk, $context->currency);
                if ((int)$result['entries'] !== count($chunk)
                    || (int)$result['created'] + (int)$result['skipped'] !== count($chunk)) {
                    throw new DomainException('sync_staging_unverified');
                }
                $staged['entries'] += (int)$result['entries'];
                $staged['created'] += (int)$result['created'];
                $staged['skipped'] += (int)$result['skipped'];
            }
            $this->checkpoints->recordSuccess($spaceId, $connectionId, $holder, $fence);
            return ['status' => 'refreshed', 'windowStart' => $window['start'], 'windowEnd' => $window['end'],
                'entries' => $staged['entries'], 'created' => $staged['created'],
                'skipped' => $staged['skipped'], 'hasMore' => false];
        } catch (\Throwable $e) {
            $code = self::failureCode($e);
            try {
                $this->checkpoints->recordFailure($spaceId, $connectionId, $holder, $fence, $code);
            } catch (\Throwable) {
                // Status is best effort: the original failure code must surface.
            }
            throw $e instanceof DomainException && $e->getMessage() === $code ? $e : new DomainException($code);
        } finally {
            try {
                $this->checkpoints->release($spaceId, $connectionId, $holder, $fence);
            } catch (\Throwable) {
                // The lease expires on its own.
            }
        }
    }

    /**
     * One bounded scheduled catch-up pass (#372), session-free. Scans at most
     * $maxConnections opted-in active connections after the keyset cursor
     * (wrapping to the start once the end is reached, so every eligible
     * connection is eventually reached) and runs at most $maxWindows windows
     * each through run(), so eligibility, lease, fence, checkpoint and pending
     * staging are unchanged. A failure or lease contention is isolated to its
     * connection and never advances its checkpoint. Only codes and counters are
     * returned.
     *
     * @return array{nextAfterId:int,connections:int,windows:int,created:int,failed:int,skipped:int,codes:list<string>}
     */
    public function catchUp(int $afterId, int $maxConnections = self::CATCHUP_CONNECTIONS,
        int $maxWindows = self::CATCHUP_WINDOWS, string $holder = BankSyncCheckpointService::SERVICE_ACTOR): array {
        $page = $this->connections->scanAutoSync(max(0, $afterId), $maxConnections);
        // Wrap only when the scan truly reached the end; a budget continuation is honored.
        if ($page['items'] === [] && $page['nextAfterId'] === null && $afterId > 0) {
            $page = $this->connections->scanAutoSync(0, $maxConnections);
        }
        $out = ['nextAfterId' => (int)($page['nextAfterId'] ?? 0), 'connections' => 0, 'windows' => 0,
            'created' => 0, 'failed' => 0, 'skipped' => 0, 'codes' => []];
        foreach ($page['items'] as $item) {
            $out['connections']++;
            for ($window = 0; $window < $maxWindows; $window++) {
                // Opt-in may be withdrawn after the scan: no new scheduled window then.
                if (!$this->connections->isAutoSyncEnabled($item['spaceId'], $item['connectionId'])) {
                    $out['skipped']++;
                    $out['codes'][] = 'sync_auto_disabled';
                    break;
                }
                try {
                    // Unattended-only lifecycle gate; manual run() is unaffected.
                    $this->connections->requireScheduledExecutionContext($item['spaceId'], $item['connectionId']);
                    $result = $this->run($item['spaceId'], $item['connectionId'], $holder);
                } catch (\Throwable $e) {
                    $code = $e instanceof DomainException ? self::failureCode($e) : 'sync_failed';
                    $out['codes'][] = $code;
                    $out[$code === 'sync_lease_held' || $code === 'sync_connection_inactive'
                        ? 'skipped' : 'failed']++;
                    break;
                }
                if ($result['status'] === 'completed') {
                    $out['windows']++;
                    $out['created'] += $result['created'];
                }
                if ($result['status'] !== 'completed' || !$result['hasMore']) {
                    if ($result['status'] === 'up_to_date' || $result['status'] === 'completed') {
                        $this->refreshRecentInto($item['spaceId'], $item['connectionId'], $holder, $out);
                    }
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * Scheduled near-real-time step of one caught-up connection; its outcome is
     * folded into the catch-up counters exactly like a window. A failure after
     * some chunks were staged keeps that evidence but, as for run(), only the
     * failure is counted.
     *
     * @param array{nextAfterId:int,connections:int,windows:int,created:int,failed:int,skipped:int,codes:list<string>} $out
     */
    private function refreshRecentInto(int $spaceId, int $connectionId, string $holder, array &$out): void {
        // The refresh is its own unattended read: opt-in and the scheduled lifecycle
        // gate are checked again, as before any scheduled window.
        if (!$this->connections->isAutoSyncEnabled($spaceId, $connectionId)) {
            $out['skipped']++;
            $out['codes'][] = 'sync_auto_disabled';
            return;
        }
        try {
            $this->connections->requireScheduledExecutionContext($spaceId, $connectionId);
            $recent = $this->refreshRecent($spaceId, $connectionId, $holder);
        } catch (\Throwable $e) {
            $code = $e instanceof DomainException ? self::failureCode($e) : 'sync_failed';
            $out['codes'][] = $code;
            $out[$code === 'sync_lease_held' || $code === 'sync_connection_inactive' ? 'skipped' : 'failed']++;
            return;
        }
        if ($recent['status'] === 'refreshed') {
            $out['windows']++;
            $out['created'] += $recent['created'];
        }
    }

    /**
     * Staging requires a trimmed description; identity, date, amount and
     * counterparty are kept exactly. Already-trimmed entries are returned unchanged.
     */
    public static function normalize(BankStatementEntry $entry): BankStatementEntry {
        $description = trim($entry->description);
        if ($description === $entry->description) {
            return $entry;
        }
        return new BankStatementEntry($entry->externalId, $entry->date, $entry->amountMinor, $description,
            $entry->counterparty);
    }

    /**
     * Read at most MAX_WINDOW_ENTRIES entries; anything unreadable, foreign to the
     * window or over the limit means the result is not trustworthy.
     *
     * @param iterable<mixed> $result
     * @return list<BankStatementEntry>
     */
    private function collect(iterable $result, int $start, int $end): array {
        $entries = [];
        foreach ($result as $entry) {
            if (!($entry instanceof BankStatementEntry)) {
                throw new DomainException('sync_result_invalid');
            }
            if (count($entries) >= self::MAX_WINDOW_ENTRIES) {
                throw new DomainException('sync_result_too_large');
            }
            if (!self::entryInWindow($entry->date, $start, $end)) {
                throw new DomainException('sync_result_out_of_window');
            }
            $entries[] = self::normalize($entry);
        }
        // Canonical order: a retry returning the same entries in another order
        // is an idempotent replay, while changed content still conflicts.
        usort($entries, static fn(BankStatementEntry $a, BankStatementEntry $b): int
            => strcmp($a->externalId, $b->externalId));
        return $entries;
    }
}
