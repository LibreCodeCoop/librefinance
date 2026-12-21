<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\PublicAPI;

use InvalidArgumentException;
use OCA\LibreFinance\PublicAPI\FiscalDocumentTax;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FiscalDocumentTaxTest extends TestCase {
    public function testKeepsExactValues(): void {
        $tax = new FiscalDocumentTax('IBS_MUN', 100000, 0, '0.0500', true, '000', '000001');
        self::assertSame([
            'tax' => 'IBS_MUN',
            'baseMinor' => 100000,
            'amountMinor' => 0,
            'rate' => '0.0500',
            'withheld' => true,
            'situation' => '000',
            'classification' => '000001',
        ], $tax->toArray());
    }

    /** @return iterable<string, array{string, int, int, ?string, ?string, string}> */
    public static function invalid(): iterable {
        yield 'lower tax' => ['cbs', 1, 1, null, null, 'invalid_fiscal_tax'];
        yield 'empty tax' => ['', 1, 1, null, null, 'invalid_fiscal_tax'];
        yield 'negative base' => ['CBS', -1, 1, null, null, 'invalid_fiscal_tax_amount'];
        yield 'negative amount' => ['CBS', 1, -1, null, null, 'invalid_fiscal_tax_amount'];
        yield 'comma rate' => ['CBS', 1, 1, '0,9', null, 'invalid_fiscal_tax_rate'];
        yield 'negative rate' => ['CBS', 1, 1, '-1', null, 'invalid_fiscal_tax_rate'];
        yield 'code with space' => ['CBS', 1, 1, null, '00 1', 'invalid_fiscal_tax_code'];
    }

    #[DataProvider('invalid')]
    public function testRejectsInvalidLines(string $tax, int $base, int $amount, ?string $rate, ?string $code, string $error): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($error);
        new FiscalDocumentTax($tax, $base, $amount, $rate, false, $code);
    }
}
