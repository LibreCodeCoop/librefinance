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
    private function connections(array $enabled): BankConnectionService {
        return new class($enabled) extends BankConnectionService {
            /** @param list<int> $ids */
            public function __construct(private array $ids) {}

            public function isAutoSyncEnabled(int $spaceId, int $connectionId): bool {
                return in_array($connectionId, $this->ids, true);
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
    private function sync(array $enabled, array $failures, array $windows, array &$calls): BankSynchronizationService {
        $sync = new class($failures, $windows, $calls) extends BankSynchronizationService {
            public function __construct(private array $failures, private array $windows, private array &$calls) {}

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
        $property->setValue($sync, $this->connections($enabled));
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
}
