<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Purchasing;

use OCA\LibreFinance\Domain\Purchasing\SupplierInvoiceLines;
use PHPUnit\Framework\TestCase;

final class SupplierInvoiceLinesTest extends TestCase {
    private static function item(string $quantity, int $net, string $name = 'Paper'): array {
        return ['code' => 'P', 'description' => $name, 'unit' => 'KG', 'quantity' => $quantity, 'netMinor' => $net];
    }

    private static function of(array $items, int $total, int $max = 100): array {
        $lines = SupplierInvoiceLines::of($items, $total, 'Whole', 'Other', $max);
        self::assertSame($total, array_sum(array_map(static fn(array $line): int => $line['quantity'] * $line['unitPriceMinor'], $lines)));
        return array_map(array_values(...), $lines);
    }

    public function testWholeUnitsWithAnExactPriceStayAsTheyAre(): void {
        self::assertSame([['Paper', 10, 2500]], self::of([self::item('10', 25000)], 25000));
    }

    public function testAnythingElseBecomesOneUnitThatTellsTheQuantity(): void {
        self::assertSame([['Paper (2.5 KG)', 1, 1000], ['Paper (3 KG)', 1, 1000], ['Paper (0 KG)', 1, 0], ['Paper (2000000 KG)', 1, 2000000]],
            self::of([self::item('2.5', 1000), self::item('3', 1000), self::item('0', 0), self::item('2000000', 2000000)], 2002000));
    }

    public function testFreightAndTaxesComeInOneLine(): void {
        self::assertSame([['Paper', 2, 500], ['Other', 1, 250]], self::of([self::item('2', 1000)], 1250));
    }

    public function testADiscountOnTheWholeInvoiceOrTooManyItemsGiveOneLine(): void {
        self::assertSame([['Whole', 1, 900]], self::of([self::item('2', 1000)], 900));
        self::assertSame([['Whole', 1, 2000]], self::of([self::item('1', 1000), self::item('1', 1000)], 2000, 2));
        self::assertSame([['Whole', 1, 500]], self::of([], 500));
        self::assertSame([['Whole', 1, 500]], self::of([self::item('1', -100), self::item('1', 600)], 500));
    }
}
