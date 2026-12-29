<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Reports;

use DomainException;
use OCA\LibreFinance\Domain\Reports\EquityChanges;
use PHPUnit\Framework\TestCase;

final class EquityChangesTest extends TestCase {
    /** @param array{int,int,int} $sums opening, year-end closing and other movements, debit positive */
    private static function account(int $id, string $code, string $class, array $sums, string $kind = 'leaf',
        ?int $parent = null, ?string $nature = null): array {
        return ['id' => $id, 'code' => $code, 'name' => 'Synthetic ' . $code, 'class' => $class, 'kind' => $kind,
            'parentId' => $parent, 'nature' => $nature,
            'openingMinor' => $sums[0], 'closingMinor' => $sums[1], 'otherMinor' => $sums[2]];
    }

    /** @return list<int> */
    private static function amounts(array $line): array {
        return [$line['openingMinor'], $line['resultMinor'], $line['transferredMinor'], $line['otherMinor'], $line['closingMinor']];
    }

    public function testAClosedYearMovesTheResultInsideEquity(): void {
        $statement = EquityChanges::build([
            self::account(1, '1', 'asset', [9000, 0, 500]),
            self::account(2, '3', 'equity', [0, 0, 0], 'group'),
            self::account(3, '3.1', 'equity', [-5000, 0, -1000], 'leaf', 2),
            self::account(4, '3.2', 'equity', [0, -70, 0], 'leaf', 2),
            self::account(5, '3.3', 'equity', [-400, -630, 100], 'leaf', 2),
            self::account(6, '4', 'revenue', [0, 1000, -1000]),
            self::account(7, '5', 'expense', [0, -300, 300]),
        ]);
        self::assertSame([2, 3, 4, 5], array_column($statement['accounts'], 'id'));
        self::assertSame([0, 1, 1, 1], array_column($statement['accounts'], 'depth'));
        self::assertSame([5400, 0, 700, 900, 7000], self::amounts($statement['accounts'][0]));
        self::assertSame([400, 0, 630, -100, 930], self::amounts($statement['accounts'][3]));
        self::assertSame([0, 700, -700, 0, 0], self::amounts($statement['unclosedResult']));
        self::assertSame([5400, 700, 0, 900, 7000], self::amounts($statement['totals']));
    }

    public function testALossNotClosedYetReducesTheTotal(): void {
        $statement = EquityChanges::build([
            self::account(1, '3', 'equity', [-1000, 0, 0]),
            self::account(2, '5', 'expense', [200, 0, 50]),
        ]);
        self::assertSame([-200, -50, 0, 0, -250], self::amounts($statement['unclosedResult']));
        self::assertSame([800, -50, 0, 0, 750], self::amounts($statement['totals']));
    }

    public function testOnlyEffectiveEquityAccountsEnter(): void {
        $statement = EquityChanges::build([
            self::account(1, '2', 'liability', [-900, 0, 0]),
            self::account(2, '3', 'equity', [-100, 0, 0], 'leaf', null, 'memorandum'),
            self::account(3, '3.9', 'equity', [0, 0, 0]),
        ]);
        self::assertSame([], $statement['accounts']);
        self::assertSame([0, 0, 0, 0, 0], self::amounts($statement['totals']));
    }

    public function testAmountsOutOfRangeAreRefused(): void {
        $this->expectException(DomainException::class);
        EquityChanges::build([
            self::account(1, '3.1', 'equity', [-PHP_INT_MAX, 0, 0]),
            self::account(2, '3.2', 'equity', [-PHP_INT_MAX, 0, 0]),
        ]);
    }
}
