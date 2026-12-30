<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Statements;

use OCA\LibreFinance\Domain\Statements\StatementCalculator;
use PHPUnit\Framework\TestCase;

final class StatementCalculatorTest extends TestCase {
    /** @return array<string,mixed> */
    private static function document(int $id, string $issued, int $amount, int $paid = 0, string $currency = 'BRL'): array {
        return ['id' => $id, 'number' => 'F' . $id, 'description' => '', 'currency' => $currency, 'issuedOn' => $issued, 'dueOn' => '2027-01-20',
            'amountMinor' => $amount, 'paidMinor' => $paid];
    }

    public function testTheClosingBalanceIsWhatIsOpenOnTheLastDay(): void {
        $documents = [self::document(1, '2026-12-01', 1000, 1000), self::document(2, '2027-01-10', 500, 200), self::document(3, '2027-02-01', 900)];
        $payments = [1 => [['on' => '2026-12-20', 'amountMinor' => 300], ['on' => '2027-02-05', 'amountMinor' => 700]],
            2 => [['on' => '2027-01-15', 'amountMinor' => 200]]];
        [$january] = StatementCalculator::accounts($documents, $payments, '2027-01-01', '2027-01-31');
        self::assertSame([700, 500, 200, 1000, 1000], [$january['openingMinor'], $january['billedMinor'], $january['paidMinor'], $january['closingMinor'],
            $january['overdueMinor']]);
        self::assertSame([[1, 700], [2, 300]], array_map(static fn(array $d): array => [$d['documentId'], $d['openMinor']], $january['open']));
        self::assertSame([1200, 1000], array_column($january['entries'], 'balanceMinor'));
        [$february] = StatementCalculator::accounts($documents, $payments, '2027-02-01', '2027-02-28');
        self::assertSame($january['closingMinor'], $february['openingMinor'], 'the next period starts where this one ended');
        self::assertSame(1200, $february['closingMinor']);
    }

    public function testCurrenciesAreNeverAdded(): void {
        $accounts = StatementCalculator::accounts([self::document(1, '2027-01-02', 100), self::document(2, '2027-01-02', 5, 0, 'EUR')], [], '2027-01-01', '2027-01-31');
        self::assertSame([['BRL', 100], ['EUR', 5]], array_map(static fn(array $a): array => [$a['currency'], $a['closingMinor']], $accounts));
    }

    public function testAnAdvancePaymentWaitsForItsDocument(): void {
        $documents = [self::document(1, '2027-01-10', 100, 40)];
        $payments = [1 => [['on' => '2026-12-28', 'amountMinor' => 40]]];
        self::assertSame([], StatementCalculator::accounts($documents, $payments, '2026-12-01', '2026-12-31'));
        [$account] = StatementCalculator::accounts($documents, $payments, '2027-01-01', '2027-01-31');
        self::assertSame([0, 60], [$account['openingMinor'], $account['closingMinor']]);
    }

    public function testAnUndatedImportedPaymentIsSaidToBeSo(): void {
        [$account] = StatementCalculator::accounts([self::document(1, '2027-01-10', 100, 30)], [], '2027-01-01', '2027-01-31');
        self::assertSame(['document', 'undated_payment'], array_column($account['entries'], 'type'));
        self::assertSame(70, $account['closingMinor']);
    }

    public function testPaymentsThatDoNotAddUpAreRefused(): void {
        $this->expectExceptionMessage('statement_inconsistent');
        StatementCalculator::accounts([self::document(1, '2027-01-10', 100, 30)], [1 => [['on' => '2027-01-11', 'amountMinor' => 31]]], '2027-01-01', '2027-01-31');
    }
}
