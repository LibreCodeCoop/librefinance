<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Orders;

use OCA\LibreFinance\Domain\Orders\OrderQuantities;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OrderQuantitiesTest extends TestCase {
    public function testPartsAreComparedWithWhatIsLeft(): void {
        self::assertSame(['parts' => [1 => 2], 'exceeds' => false], OrderQuantities::parts([['lineId' => 1, 'quantity' => 2], ['lineId' => 2, 'quantity' => 0]], [1 => 2, 2 => 5]));
        self::assertTrue(OrderQuantities::parts([['lineId' => 1, 'quantity' => 3]], [1 => 2])['exceeds']);
        // A line already over its quantity has nothing left, not a negative rest.
        self::assertTrue(OrderQuantities::parts([['lineId' => 1, 'quantity' => 1]], [1 => -4])['exceeds']);
    }

    /** @return iterable<string,array{array<mixed>}> */
    public static function invalidParts(): iterable {
        yield 'nothing' => [[]];
        yield 'only zeros' => [[['lineId' => 1, 'quantity' => 0]]];
        yield 'a line of another order' => [[['lineId' => 9, 'quantity' => 1]]];
        yield 'the same line twice' => [[['lineId' => 1, 'quantity' => 1], ['lineId' => 1, 'quantity' => 1]]];
        yield 'negative' => [[['lineId' => 1, 'quantity' => -1]]];
        yield 'not a whole number' => [[['lineId' => 1, 'quantity' => 1.5]]];
        yield 'not a part' => [['x']];
    }

    /** @param array<mixed> $asked */
    #[DataProvider('invalidParts')]
    public function testInvalidPartsAreRefused(array $asked): void {
        $this->expectExceptionMessage('invalid_order_quantity');
        OrderQuantities::parts($asked, [1 => 5]);
    }

    public function testDiscountPartsAddUpToTheDiscountOfTheLine(): void {
        $used = 0;
        $before = 0;
        foreach ([1 => 33, 2 => 67] as $quantity => $expected) {
            $part = OrderQuantities::discount(100, 3, $before, $used, $quantity);
            self::assertSame($expected, $part);
            $used += $part;
            $before += $quantity;
        }
        self::assertSame(100, $used);
        self::assertSame(0, OrderQuantities::discount(100, 3, 3, 100, 1), 'more than the order takes no more discount');
    }

    public function testAnInvoiceGrewWhenItHasMoreUnitsInAllOrOfOneItem(): void {
        self::assertFalse(OrderQuantities::grew(['A' => 2, 'B' => 1], ['A' => 2]));
        self::assertFalse(OrderQuantities::grew(['A' => 2], ['A renamed' => 2]));
        self::assertTrue(OrderQuantities::grew(['A' => 2, 'B' => 1], ['A' => 3]));
        self::assertTrue(OrderQuantities::grew(['A' => 2], ['A' => 2, 'C' => 1]));
    }
}
