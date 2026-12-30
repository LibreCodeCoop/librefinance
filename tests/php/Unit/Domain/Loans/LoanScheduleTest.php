<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Loans;

use DomainException;
use OCA\LibreFinance\Domain\Loans\LoanSchedule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LoanScheduleTest extends TestCase {
    /** @param list<array{int,int,int}> $expected principal, interest, balance */
    private function assertRows(array $expected, array $rows): void {
        $this->assertSame($expected, array_map(array_values(...), $rows));
    }

    /**
     * 1,000.00 at 3% a month in 4 installments.
     * https://pt.wikipedia.org/wiki/Tabela_Price, read on 2026-12-29, gives the same installment (269.03) and the
     * same first two rows. It carries unrounded balances, so its third row is 15.45 and 253.58; here every
     * payment is whole cents: 514.77 * 3% = 15.44, and the last installment closes the balance.
     */
    public function testFixedInstallmentReference(): void {
        $this->assertSame(26903, LoanSchedule::installment(100000, 3000000, 4));
        $this->assertRows([[23903, 3000, 76097], [24620, 2283, 51477], [25359, 1544, 26118], [26118, 784, 0]],
            LoanSchedule::rows('fixed', 100000, 3000000, 4));
    }

    /**
     * The same loan with constant amortization.
     * https://pt.wikipedia.org/wiki/Sistema_de_Amortização_Constante, read on 2026-12-29.
     */
    public function testConstantAmortizationReference(): void {
        $this->assertRows([[25000, 3000, 75000], [25000, 2250, 50000], [25000, 1500, 25000], [25000, 750, 0]],
            LoanSchedule::rows('constant', 100000, 3000000, 4));
    }

    /** @return iterable<string,array{string,int,int,int}> */
    public static function loans(): iterable {
        foreach (['fixed', 'constant'] as $method) {
            yield $method . ' without interest' => [$method, 100001, 0, 7];
            yield $method . ' one installment' => [$method, 999, 1234567, 1];
            yield $method . ' thirty years' => [$method, 35000000, 797414, 360];
            yield $method . ' largest' => [$method, LoanSchedule::MAX_PRINCIPAL, 1000000, 600];
        }
    }

    #[DataProvider('loans')]
    public function testPrincipalAddsUpExactly(string $method, int $principal, int $rate, int $count): void {
        $rows = LoanSchedule::rows($method, $principal, $rate, $count);
        $this->assertCount($count, $rows);
        $this->assertSame($principal, array_sum(array_column($rows, 'principalMinor')));
        $this->assertSame(0, $rows[$count - 1]['balanceMinor']);
        $balance = $principal;
        foreach ($rows as $row) {
            $this->assertSame(LoanSchedule::interest($balance, $rate), $row['interestMinor']);
            $balance = $row['balanceMinor'];
        }
        if ($method === 'fixed' && $count > 1) {
            $totals = array_map(static fn(array $r): int => $r['principalMinor'] + $r['interestMinor'], $rows);
            $this->assertCount(1, array_unique(array_slice($totals, 0, -1)));
            $this->assertLessThan($count, abs(end($totals) - $totals[0]) / (1 + $rate / LoanSchedule::RATE_SCALE) ** $count);
        }
    }

    public function testAKeptAmountEndsSooner(): void {
        $this->assertRows([[25353, 1550, 26319], [26113, 790, 206], [206, 6, 0]], LoanSchedule::rows('fixed', 51672, 3000000, 3, 26903));
        $this->assertRows([[25000, 1200, 15000], [15000, 450, 0]], LoanSchedule::rows('constant', 40000, 3000000, 3, 25000));
    }

    public function testRates(): void {
        $this->assertSame(1500000, LoanSchedule::rate('1.5'));
        $this->assertSame(797414, LoanSchedule::rate('0.797414'));
        $this->assertSame(0, LoanSchedule::rate('0'));
        $this->expectException(DomainException::class);
        LoanSchedule::rate('1,5');
    }

    public function testInstallmentsThatPayNothingAreRefused(): void {
        $this->expectException(DomainException::class);
        LoanSchedule::rows('constant', 5, 1000000, 60);
    }

    public function testDueDatesKeepTheDay(): void {
        $this->assertSame(['2027-01-31', '2027-02-28', '2027-03-31', '2028-02-29'],
            array_map(static fn(int $n): string => LoanSchedule::dueOn('2027-01-31', $n), [0, 1, 2, 13]));
    }
}
