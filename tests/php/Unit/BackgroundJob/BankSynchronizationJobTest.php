<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\BackgroundJob;

use DomainException;
use OCA\LibreFinance\Domain\Banking\BankConnectionService;
use OCA\LibreFinance\Domain\Banking\BankSyncCheckpointService;
use OCA\LibreFinance\Domain\Banking\BankSynchronizationService;
use PHPUnit\Framework\TestCase;

/**
 * The scheduled job delegates its whole bounded pass to
 * BankSynchronizationService::catchUp(); the pass is exercised here without
 * any Nextcloud runtime, database or provider.
 */
final class BankSynchronizationJobTest extends TestCase {
    /** @param list<int> $enabled ids (space = id) with auto_sync */
    private function connections(array $enabled, int $enabledChecks = PHP_INT_MAX): BankConnectionService {
        return new class($enabled, $enabledChecks) extends BankConnectionService {
            /** @param list<int> $ids */
            public function __construct(private array $ids, private int $enabledChecks) {}

            public function isAutoSyncEnabled(int $spaceId, int $connectionId): bool {
                // Simulates an opt-out committed after the given number of checks.
                return $this->enabledChecks-- > 0 && in_array($connectionId, $this->ids, true);
            }

            public function requireScheduledExecutionContext(int $spaceId, int $connectionId): \OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext {
                return new \OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext($spaceId, 1, 'prov', 'BRL', "prov/space-{$spaceId}/account-1", null);
            }

            public function scanAutoSync(int $afterId, int $limit): array {
                $ids = array_values(array_filter($this->ids, static fn(int $id): bool => $id > $afterId));
                sort($ids);
                $page = array_slice($ids, 0, $limit);
                return ['items' => array_map(static fn(int $id): array => ['spaceId' => $id, 'connectionId' => $id], $page),
                    'nextAfterId' => count($ids) > $limit ? end($page) : null];
            }
        };
    }

    /**
     * @param list<int> $enabled
     * @param array<int,string> $failures connection id => failure code
     * @param array<int,int> $windows connection id => windows pending
     * @param list<array{0:int,1:?string}> $calls
     */
    private function sync(array $enabled, array $failures, array $windows, array &$calls,
        ?array &$refreshes = null, array $refreshFailures = [], int $refreshCreated = 0,
        int $enabledChecks = PHP_INT_MAX): BankSynchronizationService {
        $refreshes ??= [];
        $sync = new class($failures, $windows, $calls, $refreshes, $refreshFailures, $refreshCreated) extends BankSynchronizationService {
            public function __construct(private array $failures, private array $windows, private array &$calls,
                private array &$refreshes, private array $refreshFailures, private int $refreshCreated) {}

            public function refreshRecent(int $spaceId, int $connectionId, ?string $holder = null): array {
                $this->refreshes[] = [$connectionId, $holder];
                if (isset($this->refreshFailures[$connectionId])) {
                    throw new DomainException($this->refreshFailures[$connectionId]);
                }
                return ['status' => 'refreshed', 'windowStart' => 0, 'windowEnd' => 1, 'entries' => $this->refreshCreated,
                    'created' => $this->refreshCreated, 'skipped' => 0, 'hasMore' => false];
            }

            public function run(int $spaceId, int $connectionId, ?string $holder = null,
                int $historyDays = self::DEFAULT_HISTORY_DAYS): array {
                $this->calls[] = [$connectionId, $holder];
                if (isset($this->failures[$connectionId])) {
                    throw new DomainException($this->failures[$connectionId]);
                }
                $left = $this->windows[$connectionId] ?? 0;
                $this->windows[$connectionId] = max(0, $left - 1);
                return ['status' => 'completed', 'windowStart' => 0, 'windowEnd' => 1, 'entries' => 1,
                    'created' => 1, 'skipped' => 0, 'hasMore' => $left > 1];
            }
        };
        $property = new \ReflectionProperty(BankSynchronizationService::class, 'connections');
        $property->setValue($sync, $this->connections($enabled, $enabledChecks));
        return $sync;
    }

    public function testNothingRunsWhenNoConnectionIsEnabled(): void {
        $calls = [];
        $out = $this->sync([], [], [], $calls)->catchUp(0);
        $this->assertSame([], $calls);
        $this->assertSame(0, $out['connections']);
        $this->assertSame(0, $out['nextAfterId']);
    }

    public function testRunsAsServiceActorWithBoundedWindows(): void {
        $calls = [];
        $out = $this->sync([1], [], [1 => 99], $calls)->catchUp(0);
        $this->assertCount(BankSynchronizationService::CATCHUP_WINDOWS, $calls);
        $this->assertSame(BankSyncCheckpointService::SERVICE_ACTOR, $calls[0][1]);
        $this->assertSame(BankSynchronizationService::CATCHUP_WINDOWS, $out['windows']);
    }

    public function testFailureAndContentionAreIsolatedPerConnection(): void {
        $calls = [];
        $out = $this->sync([1, 2, 3], [1 => 'sync_lease_held', 2 => 'sync_provider_failed'], [], $calls)->catchUp(0);
        $this->assertSame([1, 2, 3], array_map(static fn(array $c): int => $c[0], $calls));
        $this->assertSame(1, $out['skipped']);
        $this->assertSame(1, $out['failed']);
        $this->assertSame(1, $out['created']);
        $this->assertSame(['sync_lease_held', 'sync_provider_failed'], $out['codes']);
    }

    public function testWindowLimitsAllowMultiBatchWindowsPerRun(): void {
        // A window may hold more entries than one ingestion batch; the job only delegates to run().
        $this->assertGreaterThan(BankSynchronizationService::MAX_ENTRIES, BankSynchronizationService::MAX_WINDOW_ENTRIES);
        $calls = [];
        $out = $this->sync([1], [1 => 'sync_lease_stale'], [], $calls)->catchUp(0);
        $this->assertSame(1, $out['failed']);
        $this->assertSame(['sync_lease_stale'], $out['codes']);
        $this->assertSame(0, $out['windows']);
    }

    public function testConnectionsPerExecutionAreBounded(): void {
        $calls = [];
        $out = $this->sync(range(1, 40), [], [], $calls)->catchUp(0);
        $this->assertSame(BankSynchronizationService::CATCHUP_CONNECTIONS, $out['connections']);
        $this->assertSame(BankSynchronizationService::CATCHUP_CONNECTIONS, $out['nextAfterId']);
    }

    public function testCursorGivesFairnessOverPagesAndWraps(): void {
        $ids = range(1, BankSynchronizationService::CATCHUP_CONNECTIONS * 2 + 3);
        $calls = [];
        $sync = $this->sync($ids, [], [], $calls);
        $cursor = 0;
        for ($i = 0; $i < 3; $i++) {
            $cursor = $sync->catchUp($cursor)['nextAfterId'];
        }
        $seen = array_unique(array_map(static fn(array $c): int => $c[0], $calls));
        sort($seen);
        $this->assertSame($ids, $seen);
        $this->assertSame(0, $cursor);
        // The cursor wrapped: the next pass starts again at the first connection.
        $calls = [];
        $sync->catchUp($cursor);
        $this->assertSame(1, $calls[0][0]);
    }

    public function testStaleCursorPastTheEndWraps(): void {
        $calls = [];
        $out = $this->sync([1, 2], [], [], $calls)->catchUp(500);
        $this->assertSame(2, $out['connections']);
        $this->assertSame(0, $out['nextAfterId']);
    }

    public function testCaughtUpConnectionGetsTheNearRealTimeRefresh(): void {
        $calls = [];
        $refreshes = [];
        $out = $this->sync([1], [], [], $calls, $refreshes, [], 2)->catchUp(0);
        $this->assertCount(1, $calls);
        $this->assertSame([[1, BankSyncCheckpointService::SERVICE_ACTOR]], $refreshes);
        // One closed-day window plus the refresh of the recent window.
        $this->assertSame(2, $out['windows']);
        $this->assertSame(3, $out['created']);
        $this->assertSame(0, $out['failed']);
    }

    public function testNoRefreshWhileClosedDayHistoryRemains(): void {
        $calls = [];
        $refreshes = [];
        $this->sync([1], [], [1 => 99], $calls, $refreshes)->catchUp(0);
        $this->assertSame([], $refreshes);
    }

    public function testNoRefreshAfterAFailedWindow(): void {
        $calls = [];
        $refreshes = [];
        $out = $this->sync([1], [1 => 'sync_provider_unavailable'], [], $calls, $refreshes)->catchUp(0);
        $this->assertSame([], $refreshes);
        $this->assertSame(['sync_provider_unavailable'], $out['codes']);
    }

    public function testRefreshFailureIsCountedAndIsolatedPerConnection(): void {
        $calls = [];
        $refreshes = [];
        $out = $this->sync([1, 2], [], [], $calls, $refreshes,
            [1 => 'sync_rate_limited'])->catchUp(0);
        $this->assertSame([1, 2], array_map(static fn(array $c): int => $c[0], $refreshes));
        $this->assertSame(1, $out['failed']);
        $this->assertSame(['sync_rate_limited'], $out['codes']);
        // Both closed-day windows and the second connection's refresh still count.
        $this->assertSame(3, $out['windows']);
    }

    public function testRefreshLeaseContentionIsSkippedNotFailed(): void {
        $calls = [];
        $refreshes = [];
        $out = $this->sync([1], [], [], $calls, $refreshes, [1 => 'sync_lease_held'])->catchUp(0);
        $this->assertSame(1, $out['skipped']);
        $this->assertSame(0, $out['failed']);
    }

    public function testOptOutBeforeTheRefreshSkipsIt(): void {
        $calls = [];
        $refreshes = [];
        // The opt-in holds for the closed-day window, then is withdrawn.
        $out = $this->sync([1], [], [], $calls, $refreshes, [], 0, 1)->catchUp(0);
        $this->assertCount(1, $calls);
        $this->assertSame([], $refreshes);
        $this->assertSame(1, $out['skipped']);
        $this->assertSame(['sync_auto_disabled'], $out['codes']);
        $this->assertSame(1, $out['windows']);
    }
}
