<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Reports;

use DomainException;
use OCA\LibreFinance\Domain\Reports\CashFlowStatement;
use PHPUnit\Framework\TestCase;

final class CashFlowStatementTest extends TestCase {
    private static function account(int $id, string $class, int $movement, ?string $activity = null, bool $cash = false,
        int $opening = 0, ?string $nature = null, string $kind = 'leaf'): array {
        return ['id' => $id, 'code' => (string)$id, 'name' => 'Synthetic ' . $id, 'class' => $class, 'kind' => $kind,
            'nature' => $nature, 'isCash' => $cash, 'activity' => $activity,
            'openingMinor' => $opening, 'movementMinor' => $movement];
    }

    /** @return array<int, int> */
    private static function lines(array $statement, string $activity): array {
        return array_column($statement['sections'][$activity]['lines'], 'amountMinor', 'accountId');
    }

    public function testExplainsTheChangeInCashByActivity(): void {
        // Sale 1000 (600 received), depreciation 50, machine 400 paid, loan 300 received, interest 20 paid.
        $statement = CashFlowStatement::build([
            self::account(1, 'asset', 480, null, true, 100),
            self::account(2, 'asset', 400, null, false, 70),
            self::account(3, 'asset', 400, 'investing'),
            self::account(4, 'asset', -50),
            self::account(5, 'liability', -300, 'financing'),
            self::account(6, 'revenue', -1000),
            self::account(7, 'expense', 50),
            self::account(8, 'expense', 20, 'financing'),
            self::account(9, 'asset', 480, null, false, 0, null, 'group'),
        ]);
        self::assertSame(930, $statement['netResultMinor']);
        self::assertSame([2 => -400, 4 => 50, 8 => 20], self::lines($statement, 'operating'));
        self::assertSame(600, $statement['sections']['operating']['totalMinor']);
        self::assertSame([3 => -400], self::lines($statement, 'investing'));
        self::assertSame([5 => 300, 8 => -20], self::lines($statement, 'financing'));
        self::assertSame(['reclassified', 'result'], [$statement['sections']['operating']['lines'][2]['type'],
            $statement['sections']['financing']['lines'][1]['type']]);
        self::assertSame([100, 480, 580, 0, true], [$statement['openingCashMinor'], $statement['changeMinor'],
            $statement['closingCashMinor'], $statement['differenceMinor'], $statement['balanced']]);
    }

    public function testMemorandumAgainstCashIsADifference(): void {
        $statement = CashFlowStatement::build([
            self::account(1, 'asset', -30, null, true),
            self::account(2, 'asset', 30, null, false, 0, 'memorandum'),
        ]);
        self::assertSame([], $statement['sections']['operating']['lines']);
        self::assertSame(-30, $statement['differenceMinor']);
        self::assertFalse($statement['balanced']);
    }

    public function testAnUnknownStoredActivityIsRefused(): void {
        $this->expectException(DomainException::class);
        CashFlowStatement::build([self::account(1, 'asset', 1, 'unknown')]);
    }
}
