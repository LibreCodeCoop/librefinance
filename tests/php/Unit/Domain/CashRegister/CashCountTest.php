<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\CashRegister;

use DomainException;
use OCA\LibreFinance\Domain\CashRegister\CashCount;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CashCountTest extends TestCase {
    /** @param array{int,int,?int,?int} $expected opening difference, expected, count difference and difference */
    #[DataProvider('counts')]
    public function testCountsAreComparedWithTheRecordedMovements(array $input, array $expected): void {
        self::assertSame($expected, array_values(CashCount::result(...$input)));
    }

    public static function counts(): array {
        return [
            'open session' => [[10000, 10000, 5000, 2000, null], [0, 13000, null, null]],
            'all matches' => [[10000, 10000, 5000, 2000, 13000], [0, 13000, 0, 0]],
            'missing at closing' => [[10000, 10000, 5000, 2000, 12950], [0, 13000, -50, -50]],
            'left over at closing' => [[10000, 10000, 0, 0, 10001], [0, 10000, 1, 1]],
            'missing at opening' => [[10000, 9900, 0, 0, 9900], [-100, 9900, 0, -100]],
            'opening and closing cancel' => [[10000, 9900, 0, 0, 10000], [-100, 9900, 100, 0]],
            'the ledger was negative' => [[-500, 0, 0, 0, 0], [500, 0, 0, 500]],
        ];
    }

    #[DataProvider('refused')]
    public function testImpossibleAmountsAreRefused(int $opening, int $in, int $out, ?int $counted): void {
        $this->expectException(DomainException::class);
        CashCount::result(0, $opening, $in, $out, $counted);
    }

    public static function refused(): array {
        return [[-1, 0, 0, null], [0, 0, 0, -1], [0, -1, 0, null], [0, 0, -1, null], [CashCount::MAX_MINOR + 1, 0, 0, null]];
    }
}
