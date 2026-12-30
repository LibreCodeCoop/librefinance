<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Budgets;

use OCA\LibreFinance\Domain\Budgets\BudgetComparison;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BudgetComparisonTest extends TestCase {
    private const MONTHS = ['2026-01', '2026-02', '2026-03'];

    private static function item(string $month, int $amount, string $direction = 'expense', int $category = 1, ?int $value = null): array {
        return ['direction' => $direction, 'categoryId' => $category, 'valueId' => $value, 'month' => $month, 'amountMinor' => $amount];
    }

    public function testAMonthWithoutABudgetIsNotAZeroBudget(): void {
        $result = BudgetComparison::build(self::MONTHS, [self::item('2026-01', 1000), self::item('2026-02', 0)],
            [self::item('2026-01', 400), self::item('2026-02', 1), self::item('2026-03', 700)], 80);
        [$january, $february, $march] = $result['rows'][0]['months'];
        $this->assertSame([1000, 400, 600, 40, 'ok'], [$january['budgetMinor'], $january['actualMinor'],
            $january['differenceMinor'], $january['usedPercent'], $january['state']]);
        $this->assertSame([0, 1, -1, null, 'over'], [$february['budgetMinor'], $february['actualMinor'],
            $february['differenceMinor'], $february['usedPercent'], $february['state']]);
        $this->assertSame([null, 700, null, null, 'no_budget'], [$march['budgetMinor'], $march['actualMinor'],
            $march['differenceMinor'], $march['usedPercent'], $march['state']]);
        // The whole actual amount is shown; only the months with a budget are compared with it.
        $total = $result['totals']['expense'];
        $this->assertSame([1000, 1101, 401, 599], [$total['budgetMinor'], $total['actualMinor'],
            $total['comparableMinor'], $total['differenceMinor']]);
        $this->assertNull($result['totals']['income']['budgetMinor']);
    }

    /** @return iterable<string,array{int,int,string,string}> */
    public static function states(): iterable {
        yield 'below the warning' => [1000, 799, 'expense', 'ok'];
        yield 'at the warning' => [1000, 800, 'expense', 'warning'];
        yield 'all of it' => [1000, 1000, 'expense', 'warning'];
        yield 'one cent above' => [1000, 1001, 'expense', 'over'];
        yield 'nothing planned, nothing spent' => [0, 0, 'expense', 'ok'];
        yield 'a refund' => [1000, -50, 'expense', 'ok'];
        yield 'more income than planned' => [1000, 5000, 'income', 'ok'];
        yield 'rounding never hides the limit' => [3, 2, 'expense', 'ok'];
    }

    #[DataProvider('states')]
    public function testWarnings(int $budget, int $actual, string $direction, string $state): void {
        $result = BudgetComparison::build(self::MONTHS, [self::item('2026-01', $budget, $direction)],
            [self::item('2026-01', $actual, $direction)], 80);
        $this->assertSame($state, $result['rows'][0]['months'][0]['state']);
        $this->assertSame($state, $result['totals'][$direction]['state']);
    }

    public function testCategoriesAndValuesAreNeverMixed(): void {
        $result = BudgetComparison::build(self::MONTHS, [self::item('2026-01', 10, 'expense', 2, 7), self::item('2026-01', 20, 'income', 1)],
            [self::item('2026-01', 5, 'expense', 2, 8), self::item('2026-01', 6, 'expense', 2), self::item('2026-01', 4, 'expense', 2)], 80);
        $this->assertSame([['income', 1, null], ['expense', 2, null], ['expense', 2, 7], ['expense', 2, 8]],
            array_map(static fn(array $r): array => [$r['direction'], $r['categoryId'], $r['valueId']], $result['rows']));
        $this->assertSame([10, 15, 0], [$result['totals']['expense']['budgetMinor'], $result['totals']['expense']['actualMinor'],
            $result['totals']['expense']['comparableMinor']]);
    }
}
