<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Stock;

use DomainException;
use OCA\LibreFinance\Domain\Stock\Quantity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuantityTest extends TestCase {
    public function testReadsAndWritesExactly(): void {
        foreach (['0' => 0, '12' => 12000, '1.5' => 1500, '0.001' => 1, '999999999.999' => 999999999999] as $text => $quantity) {
            self::assertSame($quantity, Quantity::parse((string)$text, 3));
            self::assertSame((string)$text, Quantity::format($quantity));
        }
        self::assertSame('1.5', Quantity::format(Quantity::parse('1.500', 1)));
        self::assertSame(-250, Quantity::parse('-0.25', 2, true));
        self::assertSame('-0.25', Quantity::format(-250));
    }

    #[DataProvider('refused')]
    public function testRefuses(string $text, int $decimals, string $code): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($code);
        Quantity::parse($text, $decimals);
    }

    public static function refused(): array {
        return [['', 0, 'invalid_stock_quantity'], ['1,5', 3, 'invalid_stock_quantity'], ['-1', 0, 'invalid_stock_quantity'],
            ['1e3', 0, 'invalid_stock_quantity'], ['01', 0, 'invalid_stock_quantity'], ['1.0001', 3, 'invalid_stock_quantity'],
            ['1000000000', 0, 'invalid_stock_quantity'], ["1\n", 0, 'invalid_stock_quantity'],
            ['1.5', 0, 'stock_quantity_too_precise'], ['1.25', 1, 'stock_quantity_too_precise']];
    }
}
