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
}
