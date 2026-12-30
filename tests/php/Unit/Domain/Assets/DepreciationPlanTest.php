<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Assets;

use DomainException;
use OCA\LibreFinance\Domain\Assets\DepreciationPlan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DepreciationPlanTest extends TestCase {
    /** @return iterable<string,array{int,int}> */
    public static function plans(): iterable {
        yield 'divides exactly' => [120000, 60];
        yield 'does not divide' => [100000, 7];
        yield 'less than one unit a month' => [5, 60];
        yield 'nothing' => [0, 12];
        yield 'one month' => [999, 1];
        yield 'fifty years of a large amount' => [900719925474099, 600];
    }

    #[DataProvider('plans')]
    public function testMonthsAddUpToTheDepreciableAmount(int $amount, int $months): void {
        $parts = array_map(static fn(int $n): int => DepreciationPlan::amount($amount, $months, $n), range(1, $months));
        $this->assertSame($amount, array_sum($parts));
        $this->assertLessThanOrEqual(1, max($parts) - min($parts));
        $this->assertSame(0, DepreciationPlan::amount($amount, $months, $months + 1));
        $this->assertSame(0, DepreciationPlan::amount($amount, $months, 0));
    }

    public function testExample(): void {
        $this->assertSame([14286, 14285, 14286, 14286, 14286, 14285, 14286],
            array_map(static fn(int $n): int => DepreciationPlan::amount(100000, 7, $n), range(1, 7)));
    }

    public function testAnAmountNeedsMonths(): void {
        $this->expectException(DomainException::class);
        DepreciationPlan::amount(1, 0, 1);
    }

    public function testMonths(): void {
        $this->assertSame('2027-01', DepreciationPlan::month('2026-12-31', 1));
        $this->assertSame('2025-12', DepreciationPlan::month('2026-01', -1));
        $this->assertSame('2026-12', DepreciationPlan::month('2026-12-31'));
        $this->assertSame(13, DepreciationPlan::between('2025-12-31', '2027-01'));
        $this->assertSame(-1, DepreciationPlan::between('2026-01', '2025-12'));
        $this->assertSame('2028-02-29', DepreciationPlan::lastDay('2028-02'));
    }
}
