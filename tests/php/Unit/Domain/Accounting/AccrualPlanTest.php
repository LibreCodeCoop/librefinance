<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Accounting;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\AccrualPlan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccrualPlanTest extends TestCase {
    private const RESULT = 9;
    private const ACCOUNTS = ['receivable' => 1, 'payable' => 2, 'salesTax' => 3, 'withheldAsset' => 4, 'withheldDebt' => 5];

    private static function document(string $kind, int $subtotal, int $tax = 0, int $withheld = 0): array {
        return ['kind' => $kind, 'subtotal_minor' => $subtotal, 'tax_minor' => $tax, 'withheld_minor' => $withheld,
            'total_minor' => $subtotal + $tax - $withheld];
    }

    /** @return iterable<string,array{array,array<int,int>}> */
    public static function documents(): iterable {
        yield 'sale' => [self::document('invoice', 1000), [1 => 1000, 9 => -1000]];
        yield 'sale with taxes' => [self::document('invoice', 1000, 50, 110), [1 => 940, 4 => 110, 9 => -1000, 3 => -50]];
        yield 'bill' => [self::document('bill', 1000), [2 => -1000, 9 => 1000]];
        yield 'bill with taxes' => [self::document('bill', 1000, 50, 110), [2 => -940, 5 => -110, 9 => 1050]];
        yield 'everything withheld' => [self::document('bill', 1000, 0, 1000), [5 => -1000, 9 => 1000]];
    }

    #[DataProvider('documents')]
    public function testLegsBalance(array $document, array $expected): void {
        $legs = array_column(AccrualPlan::legs($document, self::RESULT, self::ACCOUNTS), 'functionalMinor', 'accountId');
        $this->assertSame($expected, $legs);
        $this->assertSame(0, array_sum($legs));
    }

    public function testATaxWithoutItsAccountIsRefused(): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('accrual_tax_account_missing');
        AccrualPlan::legs(self::document('invoice', 1000, 50), self::RESULT, ['salesTax' => null] + self::ACCOUNTS);
    }

    public function testTotalsThatDoNotMatchAreRefused(): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invoice_totals_mismatch');
        AccrualPlan::legs(['total_minor' => 999] + self::document('invoice', 1000), self::RESULT, self::ACCOUNTS);
    }

    public function testShareRoundsHalfUpAndEndsAtTheWhole(): void {
        $this->assertSame(333, AccrualPlan::share(1000, 1, 3));
        $this->assertSame(667, AccrualPlan::share(1000, 2, 3));
        $this->assertSame(1, AccrualPlan::share(1, 1, 2));
        $this->assertSame(0, AccrualPlan::share(1000, 0, 3));
        $this->assertSame(1000, AccrualPlan::share(1000, 3, 3));
    }

    public function testShareOfLargeAmountsDoesNotOverflow(): void {
        $this->assertSame(2_000_000_000_000_000, AccrualPlan::share(4_000_000_000_000_000, 4_500_000_000_000_000, 9_000_000_000_000_000));
    }
}
