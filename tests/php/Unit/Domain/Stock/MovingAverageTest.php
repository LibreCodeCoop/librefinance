<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Stock;

use OCA\LibreFinance\Domain\Stock\MovingAverage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MovingAverageTest extends TestCase {
    /** Worked by hand: value, part, whole, share. */
    public static function shares(): array {
        return [
            // 10 units for 100.00 and 10 for 130.00 are worth 230.00: 4 of them cost 46.00.
            'two purchases at different prices' => [23000, 4000, 20000, 4600],
            // 10.00 for 3 units: 3.33, then half of 6.67 is 3.335, then what is left.
            'first of three' => [1000, 1000, 3000, 333],
            'half is rounded up' => [667, 1000, 2000, 334],
            'the last units take everything' => [333, 1000, 1000, 333],
            'part of a kilogram' => [1999, 250, 1000, 500],
            'nothing' => [1999, 0, 1000, 0],
            'units without value' => [0, 500, 1000, 0],
            'more units than before' => [500, 3000, 1000, 1500],
        ];
    }

    #[DataProvider('shares')]
    public function testShare(int $value, int $part, int $whole, int $expected): void {
        self::assertSame($expected, MovingAverage::share($value, $part, $whole));
    }

    public function testLargeNumbersStayExact(): void {
        self::assertSame(4500000000000, MovingAverage::share(9000000000000, 500000000000, 1000000000000));
        self::assertSame(8999999999991, MovingAverage::share(9000000000000, 999999999999, 1000000000000));
    }

    public function testPartsAlwaysAddUpToTheTotal(): void {
        $value = 100001;
        $left = 7000;
        $sum = 0;
        foreach ([1333, 2, 999, 4000, 666] as $part) {
            $cost = MovingAverage::share($value, $part, $left);
            $sum += $cost;
            $value -= $cost;
            $left -= $part;
        }
        self::assertSame([100001, 0, 0], [$sum, $value, $left]);
    }

    public function testRefusesWhatIsNotAShare(): void {
        $this->expectException(\InvalidArgumentException::class);
        MovingAverage::share(-1, 1, 1);
    }
}
