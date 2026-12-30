<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Invoicing;

use OCA\LibreFinance\Domain\Invoicing\LateCharges;
use OCA\LibreFinance\Domain\Invoicing\TaxCalculator;
use PHPUnit\Framework\TestCase;

final class LateChargesTest extends TestCase {
    private const RATES = ['graceDays' => 0, 'fineBps' => 200, 'monthlyInterestBps' => 100];

    /** @param list<array{string,int}> $payments @return array{int,int} */
    private static function late(array $payments, string $on, array $rates = self::RATES, int $amount = 100000): array {
        $result = LateCharges::accrued([['position' => 1, 'dueOn' => '2027-01-10', 'amountMinor' => $amount]],
            array_map(static fn(array $p): array => ['on' => $p[0], 'amountMinor' => $p[1]], $payments), $rates, $on);
        return [$result['fineMinor'], $result['interestMinor']];
    }

    public function testFineOnceAndInterestPerDay(): void {
        self::assertSame([0, 0], self::late([], '2027-01-10'));
        self::assertSame([2000, 33], self::late([], '2027-01-11'));
        self::assertSame([2000, 1000], self::late([], '2027-02-09'));
    }

    public function testInterestFollowsWhatStaysOpen(): void {
        // 100000 for 15 days, then 40000 for 15 more.
        self::assertSame([2000, 700], self::late([['2027-01-25', 60000]], '2027-02-09'));
        // Paid in full on the 15th day: nothing accrues later.
        self::assertSame([2000, 500], self::late([['2027-01-25', 100000]], '2027-06-01'));
        // A payment after the day of the calculation is not known yet.
        self::assertSame([2000, 33], self::late([['2027-01-25', 100000]], '2027-01-11'));
    }

    public function testGraceForgivesOnlyWhatIsPaidWithinIt(): void {
        $rates = ['graceDays' => 5] + self::RATES;
        self::assertSame([0, 0], self::late([], '2027-01-15', $rates));
        self::assertSame([0, 0], self::late([['2027-01-15', 100000]], '2027-03-01', $rates));
        self::assertSame([800, 80], self::late([['2027-01-15', 60000]], '2027-01-16', $rates));
    }

    public function testPaymentsFillInstallmentsInOrder(): void {
        $result = LateCharges::accrued([['position' => 1, 'dueOn' => '2027-01-10', 'amountMinor' => 100], ['position' => 2, 'dueOn' => '2027-02-10', 'amountMinor' => 100]],
            [['on' => '2027-01-05', 'amountMinor' => 150]], self::RATES, '2027-02-11');
        self::assertSame([2], array_column($result['installments'], 'position'));
        self::assertSame(50, $result['installments'][0]['overdueMinor']);
        self::assertSame(1, $result['fineMinor']);
    }

    public function testTheLargestAmountStaysExact(): void {
        $max = TaxCalculator::MAX_MINOR;
        self::assertSame([$max, intdiv($max, 30)], self::late([], '2027-01-11', ['graceDays' => 0, 'fineBps' => 10000, 'monthlyInterestBps' => 10000], $max));
    }
}
