<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Pricing;

use OCA\LibreFinance\Domain\Pricing\PriceRules;
use PHPUnit\Framework\TestCase;

final class PriceRulesTest extends TestCase {
    public function testEachModeGivesAnExactPrice(): void {
        self::assertSame(750, PriceRules::unitPrice('price', 750, 1000));
        self::assertSame(900, PriceRules::unitPrice('fixed', 100, 1000));
        self::assertSame(0, PriceRules::unitPrice('fixed', 2000, 1000));
        self::assertSame(900, PriceRules::unitPrice('percent', 1000, 1000));
        self::assertSame(2, PriceRules::unitPrice('percent', 5000, 5), 'half a cent of discount rounds up');
        self::assertSame(50_000_000_000_000, PriceRules::unitPrice('percent', 5000, 100_000_000_000_000));
        self::assertSame(0, PriceRules::unitPrice('percent', 10000, 999));
    }

    public function testWithoutARuleTheCataloguePriceStays(): void {
        self::assertSame(['rule' => null, 'unitPriceMinor' => 1000], PriceRules::choose(1000, 1, []));
        self::assertNull(PriceRules::choose(1000, 4, [self::rule(1, 'everyone', 5, 'price', 1)])['rule']);
    }

    public function testAListForTheCustomerWinsEvenWhenItIsDearer(): void {
        $chosen = PriceRules::choose(1000, 1, [self::rule(1, 'everyone', 1, 'price', 500), self::rule(2, 'customers', 1, 'price', 900)]);
        self::assertSame([2, 900], [$chosen['rule']['listId'], $chosen['unitPriceMinor']]);
        // Also when its price is above the catalogue.
        self::assertSame(1200, PriceRules::choose(1000, 1, [self::rule(2, 'customers', 1, 'price', 1200)])['unitPriceMinor']);
    }

    public function testInsideAListTheHighestReachedQuantityApplies(): void {
        $rules = [self::rule(1, 'everyone', 10, 'price', 950), self::rule(1, 'everyone', 1, 'price', 900), self::rule(1, 'everyone', 20, 'price', 100)];
        self::assertSame(950, PriceRules::choose(1000, 12, $rules)['unitPriceMinor']);
    }

    public function testBetweenListsTheLowestPriceThenTheOldestAppliesInAnyOrder(): void {
        $rules = [self::rule(3, 'everyone', 1, 'price', 800), self::rule(2, 'everyone', 1, 'percent', 2000), self::rule(1, 'everyone', 1, 'price', 900)];
        self::assertSame(2, PriceRules::choose(1000, 1, $rules)['rule']['listId']);
        self::assertSame(2, PriceRules::choose(1000, 1, array_reverse($rules))['rule']['listId']);
    }

    public function testTheLimitCountsALowerPriceAndADiscountTogether(): void {
        self::assertFalse(PriceRules::exceeds(1000, 3, 950, 150, 1000), 'exactly the limit');
        self::assertTrue(PriceRules::exceeds(1000, 3, 950, 151, 1000));
        self::assertFalse(PriceRules::exceeds(1000, 3, 1100, 300, 0), 'a higher price covers the discount');
        self::assertTrue(PriceRules::exceeds(1, 1, 0, 0, 9999));
    }

    /** @return array{listId:int,scope:string,minQuantity:int,mode:string,value:int} */
    private static function rule(int $list, string $scope, int $min, string $mode, int $value): array {
        return ['listId' => $list, 'scope' => $scope, 'minQuantity' => $min, 'mode' => $mode, 'value' => $value];
    }
}
