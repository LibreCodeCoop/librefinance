<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Invoicing;

use DomainException;
use OCA\LibreFinance\Domain\Invoicing\CreditSplit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CreditSplitTest extends TestCase {
    private const NONE = ['subtotal_minor' => 0, 'tax_minor' => 0, 'withheld_minor' => 0, 'total_minor' => 0];

    private static function document(int $subtotal, int $tax = 0, int $withheld = 0): array {
        return ['subtotal_minor' => $subtotal, 'tax_minor' => $tax, 'withheld_minor' => $withheld,
            'total_minor' => $subtotal + $tax - $withheld];
    }

    public function testAPartFollowsTheProportionOfTheDocument(): void {
        $this->assertSame(['subtotal_minor' => 5000, 'tax_minor' => 500, 'withheld_minor' => 0, 'total_minor' => 5500],
            CreditSplit::next(self::document(10000, 1000), self::NONE, 5500));
    }

    /** @return iterable<string,array{array,list<int>}> */
    public static function sequences(): iterable {
        yield 'thirds' => [self::document(13332, 1000, 167), [5000, 4165, 5000]];
        yield 'cents' => [self::document(10, 1, 1), array_fill(0, 10, 1)];
        yield 'almost all tax' => [self::document(1, 100), [33, 33, 35]];
        yield 'no tax' => [self::document(1001), [334, 334, 333]];
    }

    #[DataProvider('sequences')]
    public function testPartsAddUpExactlyToTheDocument(array $document, array $amounts): void {
        $sum = self::NONE;
        foreach ($amounts as $amount) {
            $part = CreditSplit::next($document, $sum, $amount);
            $this->assertSame($amount, $part['subtotal_minor'] + $part['tax_minor'] - $part['withheld_minor']);
            foreach ($part as $key => $value) {
                $this->assertGreaterThanOrEqual(0, $value);
                $sum[$key] += $value;
                $this->assertLessThanOrEqual($document[$key], $sum[$key]);
            }
        }
        $this->assertSame($document, $sum);
    }

    /** @return iterable<string,array{array,array,int,string}> */
    public static function refusals(): iterable {
        yield 'zero' => [self::document(100), self::NONE, 0, 'invalid_amount'];
        yield 'negative' => [self::document(100), self::NONE, -1, 'invalid_amount'];
        yield 'more than the document' => [self::document(100, 10), self::NONE, 111, 'credit_exceeds_invoice'];
        yield 'more than what is left' => [self::document(100), self::document(60), 41, 'credit_exceeds_invoice'];
        yield 'totals that do not match' => [['total_minor' => 99] + self::document(100), self::NONE, 1, 'invoice_totals_mismatch'];
    }

    #[DataProvider('refusals')]
    public function testRefusals(array $document, array $credited, int $amount, string $code): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($code);
        CreditSplit::next($document, $credited, $amount);
    }
}
