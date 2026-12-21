<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Reports;

use OCA\LibreFinance\Domain\Reports\BalanceSheet;
use PHPUnit\Framework\TestCase;

final class BalanceSheetTest extends TestCase {
    private static function account(int $id, string $code, string $class, int $balance, string $kind = 'leaf',
        ?int $parent = null, ?string $nature = null): array {
        return ['id' => $id, 'code' => $code, 'name' => 'Synthetic ' . $code, 'class' => $class, 'kind' => $kind,
            'parentId' => $parent, 'nature' => $nature, 'balanceMinor' => $balance];
    }

    public function testGroupsRollUpAndTheStatementBalances(): void {
        $sheet = BalanceSheet::build([
            self::account(1, '1', 'asset', 0, 'group'),
            self::account(2, '1.1', 'asset', 0, 'group', 1),
            self::account(3, '1.1.01', 'asset', 70000, 'leaf', 2),
            self::account(4, '1.1.02', 'asset', 30000, 'leaf', 2),
            self::account(5, '2.1.01', 'liability', -40000),
            self::account(6, '2.3.01', 'equity', -50000),
            self::account(7, '3.1.01', 'revenue', -25000),
            self::account(8, '4.1.01', 'expense', 15000),
        ]);
        self::assertSame(100000, $sheet['sections']['asset']['totalMinor']);
        self::assertSame([100000, 100000, 70000, 30000], array_column($sheet['sections']['asset']['accounts'], 'amountMinor'));
        self::assertSame([0, 1, 2, 2], array_column($sheet['sections']['asset']['accounts'], 'depth'));
        self::assertSame(40000, $sheet['sections']['liability']['totalMinor']);
        self::assertSame(50000, $sheet['sections']['equity']['totalMinor']);
        self::assertSame(10000, $sheet['unclosedResultMinor']);
        self::assertSame(100000, $sheet['liabilitiesAndEquityMinor']);
        self::assertTrue($sheet['balanced']);
    }

    public function testAbnormalBalancesKeepTheirSign(): void {
        $sheet = BalanceSheet::build([
            self::account(1, '1', 'asset', -500),
            self::account(2, '2', 'liability', 300),
            self::account(3, '3', 'revenue', 200),
        ]);
        self::assertSame(-500, $sheet['sections']['asset']['totalMinor']);
        self::assertSame(-300, $sheet['sections']['liability']['totalMinor']);
        self::assertSame(-200, $sheet['unclosedResultMinor']);
        self::assertSame(0, $sheet['differenceMinor']);
    }

    public function testMemorandumAndOtherStayOutOfTheTotals(): void {
        $sheet = BalanceSheet::build([
            self::account(1, '1', 'asset', 1000),
            self::account(2, '2', 'equity', -1000),
            self::account(3, '9.1', 'asset', 777, 'leaf', null, 'memorandum'),
            self::account(4, '9.2', 'liability', -777, 'leaf', null, 'memorandum'),
            self::account(5, '9.9', 'asset', 5, 'leaf', null, 'other'),
        ]);
        self::assertSame(1000, $sheet['sections']['asset']['totalMinor']);
        self::assertSame([777, -777], array_column($sheet['sections']['memorandum']['accounts'], 'amountMinor'));
        self::assertSame([5], array_column($sheet['sections']['other']['accounts'], 'amountMinor'));
        self::assertTrue($sheet['balanced']);
    }

    public function testAnOverriddenChildDoesNotRollIntoItsParent(): void {
        $sheet = BalanceSheet::build([
            self::account(1, '1', 'asset', 0, 'group'),
            self::account(2, '1.1', 'asset', 100, 'leaf', 1),
            self::account(3, '1.9', 'asset', 40, 'leaf', 1, 'memorandum'),
            self::account(4, '2', 'equity', -100),
        ]);
        self::assertSame([100, 100], array_column($sheet['sections']['asset']['accounts'], 'amountMinor'));
        self::assertSame([['id' => 3, 'depth' => 0]], array_map(
            static fn (array $a): array => ['id' => $a['id'], 'depth' => $a['depth']], $sheet['sections']['memorandum']['accounts']));
        self::assertSame(100, $sheet['sections']['asset']['totalMinor']);
    }

    public function testZeroAccountsAreOmitted(): void {
        $sheet = BalanceSheet::build([self::account(1, '1', 'asset', 0), self::account(2, '2', 'revenue', 0)]);
        self::assertSame([], $sheet['sections']['asset']['accounts']);
        self::assertSame(0, $sheet['unclosedResultMinor']);
        self::assertTrue($sheet['balanced']);
    }
}
