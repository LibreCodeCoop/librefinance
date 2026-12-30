<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Invoicing;

use DomainException;
use OCA\LibreFinance\Domain\Invoicing\ForeignAmounts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ForeignAmountsTest extends TestCase {
    private static function line(int $quantity, int $price): array {
        return ['description' => 'x', 'quantity' => $quantity, 'unitPriceMinor' => $price];
    }

    /** @param list<int> $books */
    #[DataProvider('invoices')]
    public function testTheTotalIsConvertedOnceAndTheLinesAddUp(array $lines, string $rate, int $total, int $book, array $books): void {
        $result = ForeignAmounts::convert($lines, 2, 2, $rate);
        self::assertSame([$total, $book, $books], [$result['totalMinor'], $result['bookMinor'], array_column($result['lines'], 'bookMinor')]);
        self::assertSame($book, array_sum($books));
    }

    public static function invoices(): array {
        return [
            // 1,000.00 x 5.25 = 5,250.00
            'exact' => [[self::line(10, 10000)], '5.25', 100000, 525000, [525000]],
            // 100.01 x 5.4321 = 543.264321
            'rounded down' => [[self::line(1, 10001)], '5.4321', 10001, 54326, [54326]],
            // 0.33 x 5.5 = 1.815, then 0.66 = 3.63 and 0.99 = 5.445: alone each line would be 1.82 and the sum 5.46
            'three equal lines' => [[self::line(1, 33), self::line(1, 33), self::line(1, 33)], '5.5', 99, 545, [182, 181, 182]],
            'a free line' => [[self::line(1, 100), self::line(5, 0)], '6', 100, 600, [600, 0]],
        ];
    }

    #[DataProvider('badLines')]
    public function testInvalidLinesAreRefused(array $lines): void {
        $this->expectException(DomainException::class);
        ForeignAmounts::convert($lines, 2, 2, '5');
    }

    public static function badLines(): array {
        return ['none' => [[]], 'zero' => [[self::line(1, 0)]], 'quantity' => [[self::line(0, 100)]], 'negative' => [[self::line(1, -1)]],
            'overflow' => [[self::line(PHP_INT_MAX, 2)]], 'too much' => [[self::line(2, ForeignAmounts::MAX_MINOR)]]];
    }

    /** 1,000.00 at 5.25: 400.00 brings 2,150.00 gross (gain 50.00), 600.00 brings 3,065.00 gross (loss 85.00). */
    public function testPartialPaymentsAtDifferentRates(): void {
        self::assertSame(['settledMinor' => 210000, 'differenceMinor' => 5000], ForeignAmounts::payment(525000, 100000, 40000, 214000, 1000));
        self::assertSame(['settledMinor' => 315000, 'differenceMinor' => -8500], ForeignAmounts::payment(315000, 60000, 60000, 305000, 1500));
    }

    /** 543.26 for 100.01 in three parts: 181.05 + 181.05 + 181.16. */
    public function testThePartsLeaveNothing(): void {
        [$book, $foreign, $parts] = [54326, 10001, []];
        foreach ([3333, 3333, 3335] as $part) {
            $parts[] = $settled = ForeignAmounts::payment($book, $foreign, $part, 1, 0)['settledMinor'];
            $book -= $settled;
            $foreign -= $part;
        }
        self::assertSame([[18105, 18105, 18116], 0, 0], [$parts, $book, $foreign]);
    }

    #[DataProvider('badPayments')]
    public function testInvalidPaymentsAreRefused(string $error, array $payment): void {
        $this->expectExceptionMessage($error);
        ForeignAmounts::payment(...$payment);
    }

    public static function badPayments(): array {
        return [['invoice_overpayment', [500, 100, 101, 505, 0]], ['invalid_payment', [500, 100, 0, 1, 0]], ['invalid_payment', [500, 100, 1, 0, 5]],
            ['invalid_payment', [500, 100, 1, 5, -1]], 'nothing settled' => ['invalid_payment', [1, 100, 1, 1, 0]],
            'nothing left for the rest' => ['invalid_payment', [1, 100, 99, 1, 0]]];
    }
}
