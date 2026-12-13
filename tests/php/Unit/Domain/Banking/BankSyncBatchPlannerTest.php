<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking;

use DomainException;
use OCA\LibreFinance\Domain\Banking\BankSyncBatchPlanner;
use OCA\LibreFinance\Domain\Banking\BankSynchronizationService;
use OCA\LibreFinance\Domain\Banking\Providers\BankStatementEntry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BankSyncBatchPlannerTest extends TestCase {
    /** @return list<BankStatementEntry> */
    private static function entries(int $n, string $prefix = 'e'): array {
        $out = [];
        for ($i = 0; $i < $n; ++$i) {
            $out[] = new BankStatementEntry(sprintf('%s%05d', $prefix, $i), '2026-12-01', 100 + $i, 'Entry');
        }
        return $out;
    }

    /** @return array<string,array{int,list<int>}> */
    public static function boundaries(): array {
        return [
            '0' => [0, []], '1' => [1, [1]], '99' => [99, [99]], '100' => [100, [100]],
            '101' => [101, [100, 1]], '200' => [200, [100, 100]], '201' => [201, [100, 100, 1]],
            '1000' => [1000, array_fill(0, 10, 100)],
        ];
    }

    #[DataProvider('boundaries')]
    public function testBoundarySizes(int $count, array $sizes): void {
        $chunks = BankSyncBatchPlanner::plan(self::entries($count));
        $this->assertSame($sizes, array_map('count', $chunks));
    }

    public function testOverTheWindowLimitIsRejected(): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('sync_result_too_large');
        BankSyncBatchPlanner::plan(self::entries(1001));
    }

    public function testLimitsMatchTheService(): void {
        $this->assertSame(100, BankSyncBatchPlanner::BATCH_SIZE);
        $this->assertSame(1000, BankSynchronizationService::MAX_WINDOW_ENTRIES);
    }

    public function testDuplicateIdentityIsRejected(): void {
        $entries = self::entries(3);
        $entries[] = new BankStatementEntry('e00001', '2026-12-02', 5, 'Dup');
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_import_transaction');
        BankSyncBatchPlanner::plan($entries);
    }

    public function testOrderIsDeterministicByDateThenIdentity(): void {
        $a = new BankStatementEntry('b', '2026-12-01', 1, 'A');
        $b = new BankStatementEntry('a', '2026-12-02', 2, 'B');
        $c = new BankStatementEntry('c', '2026-12-01', 3, 'C');
        $expected = [['b', 'c', 'a']];
        foreach ([[$a, $b, $c], [$c, $b, $a], [$b, $a, $c]] as $input) {
            $this->assertSame($expected, array_map(
                static fn(array $chunk): array => array_map(static fn($e): string => $e->externalId, $chunk),
                BankSyncBatchPlanner::plan($input)));
        }
    }

    public function testIdentityIsIndependentOfBatchBoundaries(): void {
        $base = self::entries(150);
        $late = array_merge($base, [new BankStatementEntry('e00000a', '2026-12-01', 7, 'Late')]);
        $ids = static fn(array $chunks): array => array_merge(...array_map(
            static fn(array $c): array => array_map(static fn($e): string => $e->externalId, $c), $chunks));
        $before = $ids(BankSyncBatchPlanner::plan($base));
        $after = $ids(BankSyncBatchPlanner::plan($late));
        $this->assertSame([], array_values(array_diff($before, $after)));
        $this->assertSame(['e00000a'], array_values(array_diff($after, $before)));
        $this->assertNotSame(
            BankSyncBatchPlanner::fingerprint(BankSyncBatchPlanner::plan($base)[0]),
            BankSyncBatchPlanner::fingerprint(BankSyncBatchPlanner::plan($late)[0]));
    }

    public function testFingerprintIsStableAndKeyIsBounded(): void {
        $chunk = self::entries(5);
        $this->assertSame(BankSyncBatchPlanner::fingerprint($chunk), BankSyncBatchPlanner::fingerprint($chunk));
        $key = BankSynchronizationService::batchKey(7, 100, 200, BankSyncBatchPlanner::fingerprint($chunk));
        $this->assertSame(1, preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/D', $key));
    }

    public function testInvalidBatchSizeIsRejected(): void {
        $this->expectException(DomainException::class);
        BankSyncBatchPlanner::plan(self::entries(1), 101);
    }
}
