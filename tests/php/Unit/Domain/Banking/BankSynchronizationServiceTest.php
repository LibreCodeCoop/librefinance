<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking;

use DomainException;
use OCA\LibreFinance\Domain\Banking\BankSynchronizationService;
use OCA\LibreFinance\Domain\Banking\BankSyncCheckpointService;
use OCA\LibreFinance\Domain\Banking\Providers\BankStatementEntry;
use PHPUnit\Framework\TestCase;

final class BankSynchronizationServiceTest extends TestCase {
    private const NOW = 1_800_000_000 + 12_345;

    private static function limit(): int {
        return intdiv(self::NOW, BankSynchronizationService::DAY) * BankSynchronizationService::DAY;
    }

    public function testInitialWindowIsBoundedAndDayAligned(): void {
        $plan = BankSynchronizationService::plan(null, self::NOW, 90);
        $this->assertNotNull($plan);
        $this->assertSame(self::limit() - 90 * 86400, $plan['start']);
        $this->assertSame($plan['start'] + 31 * 86400, $plan['end']);
        $this->assertTrue($plan['hasMore']);
        $this->assertSame(0, $plan['start'] % 86400);
    }

    public function testShortHistoryEndsAtTheLastCompletedDay(): void {
        $plan = BankSynchronizationService::plan(null, self::NOW, 5);
        $this->assertSame(self::limit() - 5 * 86400, $plan['start']);
        $this->assertSame(self::limit(), $plan['end']);
        $this->assertFalse($plan['hasMore']);
    }

    public function testIncrementalWindowStartsAtTheStoredEnd(): void {
        $stored = self::limit() - 10 * 86400;
        $plan = BankSynchronizationService::plan($stored, self::NOW);
        $this->assertSame($stored, $plan['start']);
        $this->assertSame(self::limit(), $plan['end']);
        $this->assertFalse($plan['hasMore']);
    }

    public function testWindowSpanNeverExceedsTheMaximum(): void {
        $plan = BankSynchronizationService::plan(self::limit() - 200 * 86400, self::NOW);
        $this->assertSame(BankSynchronizationService::MAX_WINDOW_DAYS * 86400, $plan['end'] - $plan['start']);
        $this->assertTrue($plan['hasMore']);
    }

    public function testReconnectedConnectionPlansTheSameInitialWindowAsTheFirstOne(): void {
        // A recreated connection has no stored end: it re-reads the initial window, and the
        // overlap is absorbed by connection-independent entry identities in the ingestion.
        $this->assertSame(BankSynchronizationService::plan(null, self::NOW, 90),
            BankSynchronizationService::plan(null, self::NOW, 90));
        $first = BankSynchronizationService::batchKey(1, 10, 20, 'abc');
        $second = BankSynchronizationService::batchKey(2, 10, 20, 'abc');
        $this->assertNotSame($first, $second);
        $this->assertSame(str_replace('sync-c1-', '', $first), str_replace('sync-c2-', '', $second));
    }

    public function testEveryIngestionConflictCollapsesToTheEvidenceConflictCode(): void {
        foreach (['bank_import_conflict', 'provider_batch_conflict'] as $code) {
            $this->assertSame('sync_evidence_conflict',
                BankSynchronizationService::failureCode(new DomainException($code)));
        }
    }

    public function testNothingToDoWhenCaughtUp(): void {
        $this->assertNull(BankSynchronizationService::plan(self::limit(), self::NOW));
        $this->assertNull(BankSynchronizationService::plan(self::limit() + 5, self::NOW));
    }

    public function testHistoryLimits(): void {
        foreach ([0, -1, BankSynchronizationService::MAX_HISTORY_DAYS + 1] as $days) {
            try {
                BankSynchronizationService::plan(null, self::NOW, $days);
                $this->fail('history accepted: ' . $days);
            } catch (DomainException $e) {
                $this->assertSame('sync_history_invalid', $e->getMessage());
            }
        }
        $this->assertNotNull(BankSynchronizationService::plan(null, self::NOW, BankSynchronizationService::MAX_HISTORY_DAYS));
    }

    public function testBatchKeyIsStableAndBounded(): void {
        $key = BankSynchronizationService::batchKey(7, 100, 200);
        $this->assertSame($key, BankSynchronizationService::batchKey(7, 100, 200));
        $this->assertNotSame($key, BankSynchronizationService::batchKey(7, 100, 300));
        $this->assertSame(1, preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/D', $key));
    }

    public function testEntryWindowIsHalfOpen(): void {
        $start = 1_799_971_200; // a UTC midnight
        $end = $start + 2 * 86400;
        $date = fn(int $ts): string => gmdate('Y-m-d', $ts);
        $this->assertTrue(BankSynchronizationService::entryInWindow($date($start), $start, $end));
        $this->assertTrue(BankSynchronizationService::entryInWindow($date($end - 86400), $start, $end));
        $this->assertFalse(BankSynchronizationService::entryInWindow($date($end), $start, $end));
        $this->assertFalse(BankSynchronizationService::entryInWindow($date($start - 86400), $start, $end));
    }

    public function testEntryLimitMatchesTheIngestionBatchLimit(): void {
        $this->assertSame(100, BankSynchronizationService::MAX_ENTRIES);
        $this->assertSame(1000, BankSynchronizationService::MAX_WINDOW_ENTRIES);
        $this->assertSame('sync-c7-1-2-abc', BankSynchronizationService::batchKey(7, 1, 2, 'abc'));
        $this->assertLessThan(BankSyncCheckpointService::MAX_TTL, BankSynchronizationService::LEASE_TTL + 1);
    }

    public function testPaddedDescriptionIsTrimmedBeforeStaging(): void {
        $padded = new BankStatementEntry('e1', '2026-12-01', 100, "  Card purchase \n");
        $clean = BankSynchronizationService::normalize($padded);
        $this->assertSame('Card purchase', $clean->description);
        $this->assertSame('e1', $clean->externalId);
        $this->assertSame('2026-12-01', $clean->date);
        $this->assertSame(100, $clean->amountMinor);
        $this->assertEquals($clean, BankSynchronizationService::normalize($padded));
    }

    public function testTrimmedDescriptionIsLeftUnchanged(): void {
        $entry = new BankStatementEntry('e2', '2026-12-01', -5, 'Card purchase');
        $this->assertSame($entry, BankSynchronizationService::normalize($entry));
    }

    public function testFailureCodes(): void {
        $this->assertSame('sync_evidence_conflict', BankSynchronizationService::failureCode(new DomainException('bank_import_conflict')));
        $this->assertSame('sync_evidence_conflict', BankSynchronizationService::failureCode(new DomainException('provider_batch_conflict')));
        $this->assertSame('sync_lease_stale', BankSynchronizationService::failureCode(new DomainException('sync_lease_stale')));
        $this->assertSame('sync_provider_failed', BankSynchronizationService::failureCode(new DomainException('Free text from a provider')));
        $this->assertSame('sync_provider_failed', BankSynchronizationService::failureCode(new \RuntimeException('secret')));
    }

    public function testEveryAllowlistedCodeIsSurfaced(): void {
        foreach (array_merge(BankSynchronizationService::PROVIDER_CODES, BankSynchronizationService::CORE_CODES) as $code) {
            $this->assertSame($code, BankSynchronizationService::providerFailureCode(new DomainException($code)));
            $this->assertSame($code, BankSynchronizationService::failureCode(new DomainException($code)));
        }
        $this->assertSame(['sync_rate_limited', 'sync_access_rejected', 'sync_provider_unavailable',
            'sync_binding_mismatch', 'sync_review_required', 'sync_reader_unavailable'],
            BankSynchronizationService::PROVIDER_CODES);
    }

    public function testUnknownMalformedOverlongAndFreeTextCodesAreGeneric(): void {
        foreach (['sync_unknown_code', 'sync_', 'SYNC_RATE_LIMITED', 'sync_rate_limited ', "sync_rate_limited\n",
            'https://bank.example/x?token=abc', 'Rate limited by provider', '', str_repeat('sync_a', 30),
            'permission_denied', 'sync_checkpoint_backwards'] as $text) {
            $this->assertSame('sync_provider_failed',
                BankSynchronizationService::providerFailureCode(new DomainException($text)), $text);
        }
        $this->assertSame('sync_provider_failed',
            BankSynchronizationService::providerFailureCode(new \RuntimeException('sync_rate_limited')));
        $this->assertSame('sync_provider_failed',
            BankSynchronizationService::providerFailureCode(new \InvalidArgumentException('sync_access_rejected')));
        // A provider cannot smuggle a staging or conflict code through the boundary.
        foreach (['bank_import_conflict', 'import_currency_mismatch', 'space_not_found'] as $code) {
            $this->assertSame('sync_provider_failed',
                BankSynchronizationService::providerFailureCode(new DomainException($code)), $code);
        }
    }

    public function testCoreAndStagingCodesKeepTheirPreExistingIdentifier(): void {
        foreach (['import_currency_mismatch', 'connection_unavailable', 'space_not_found',
            'sync_window_invalid', 'sync_checkpoint_backwards', 'permission_denied'] as $code) {
            $this->assertSame($code, BankSynchronizationService::failureCode(new DomainException($code)), $code);
        }
        $this->assertSame('sync_evidence_conflict',
            BankSynchronizationService::failureCode(new DomainException('invalid_import_batch')));
        foreach (['Free text', 'https://bank.example/x', str_repeat('a', 65), ''] as $text) {
            $this->assertSame('sync_provider_failed',
                BankSynchronizationService::failureCode(new DomainException($text)), $text);
        }
    }

    public function testFailureCodeValidation(): void {
        BankSyncCheckpointService::validateFailureCode('sync_window_incomplete');
        foreach (['', 'Upper', 'with space', '1abc', str_repeat('a', 65)] as $code) {
            try {
                BankSyncCheckpointService::validateFailureCode($code);
                $this->fail('code accepted: ' . $code);
            } catch (DomainException $e) {
                $this->assertSame('sync_failure_code_invalid', $e->getMessage());
            }
        }
    }

    public function testRecentWindowWaitsUntilTheClosedDaysAreCaughtUp(): void {
        $day = BankSynchronizationService::DAY;
        $now = 20_000 * $day + 3_600;
        $this->assertNull(BankSynchronizationService::recentWindow(null, $now));
        $this->assertNull(BankSynchronizationService::recentWindow(20_000 * $day - $day, $now));
    }

    public function testRecentWindowCoversThePreviousAndTheCurrentUtcDay(): void {
        $day = BankSynchronizationService::DAY;
        $now = 20_000 * $day + 3_600;
        $window = BankSynchronizationService::recentWindow(20_000 * $day, $now);
        $this->assertSame(['start' => 19_999 * $day, 'end' => 20_001 * $day], $window);
        $this->assertSame(BankSynchronizationService::RECENT_DAYS * $day, $window['end'] - $window['start']);
        // Whole days, within the provider's window limit.
        $this->assertSame(0, $window['start'] % $day);
        $this->assertLessThanOrEqual(BankSynchronizationService::MAX_WINDOW_DAYS * $day, $window['end'] - $window['start']);
    }

    public function testRecentWindowNeverOverlapsAClosedDayBatchKey(): void {
        $day = BankSynchronizationService::DAY;
        $now = 20_000 * $day + 10;
        $recent = BankSynchronizationService::recentWindow(20_000 * $day, $now);
        $closed = BankSynchronizationService::plan(19_990 * $day, $now);
        $this->assertNotNull($closed);
        // A closed window always ends at the current UTC day, the recent one past it.
        $this->assertLessThan($recent['end'], $closed['end']);
        $this->assertNotSame(BankSynchronizationService::batchKey(7, $closed['start'], $closed['end'], 'f'),
            BankSynchronizationService::batchKey(7, $recent['start'], $recent['end'], 'f'));
    }

    public function testScheduleIntervalDefaultsAndClamps(): void {
        $this->assertSame(300, BankSynchronizationService::SCHEDULE_INTERVAL);
        $this->assertSame(BankSynchronizationService::SCHEDULE_INTERVAL, BankSynchronizationService::scheduleInterval(''));
        $this->assertSame(BankSynchronizationService::SCHEDULE_INTERVAL, BankSynchronizationService::scheduleInterval('abc'));
        $this->assertSame(BankSynchronizationService::SCHEDULE_INTERVAL, BankSynchronizationService::scheduleInterval('-5'));
        $this->assertSame(BankSynchronizationService::MIN_SCHEDULE_INTERVAL, BankSynchronizationService::scheduleInterval('1'));
        $this->assertSame(120, BankSynchronizationService::scheduleInterval('120'));
        $this->assertSame(BankSynchronizationService::MAX_SCHEDULE_INTERVAL, BankSynchronizationService::scheduleInterval('999999'));
    }
}
