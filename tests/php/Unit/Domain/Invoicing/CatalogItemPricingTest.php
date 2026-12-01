<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Invoicing;

use DomainException;
use OCA\LibreFinance\Domain\Invoicing\CatalogItemPricing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CatalogItemPricingTest extends TestCase {

    public function testProductWithDistinctPrices(): void {
        $r = CatalogItemPricing::normalize([
            'kind' => 'product', 'unit_price_minor' => 1500,
            'unit_code' => ' un ', 'unit_label' => ' Unit ',
            'sale_price_minor' => 1500, 'purchase_price_minor' => 900,
        ]);
        self::assertSame('UN', $r['unit_code']);
        self::assertSame('Unit', $r['unit_label']);
        self::assertSame(1500, $r['unit_price_minor']);
        self::assertSame(1500, $r['sale_price_minor']);
        self::assertSame(900, $r['purchase_price_minor']);
        self::assertTrue($r['active']);
        self::assertSame('catalog-item-pricing.v1', $r['mapping']['version']);
        self::assertSame('explicit', $r['mapping']['sale_price']);
        self::assertSame('explicit', $r['mapping']['purchase_price']);
    }

    public function testServiceWithZeroPurchaseAndMissingSale(): void {
        $r = CatalogItemPricing::normalize([
            'kind' => 'service', 'unit_price_minor' => 5000,
            'unit_code' => 'H', 'unit_label' => 'Hour', 'purchase_price_minor' => 0,
        ]);
        self::assertSame(0, $r['purchase_price_minor']);
        self::assertNull($r['sale_price_minor']);
        self::assertSame('explicit', $r['mapping']['purchase_price']);
        self::assertSame('missing', $r['mapping']['sale_price']);
        self::assertSame(5000, $r['mapping']['legacy_unit_price_minor']);
    }

    public function testMissingPricesAreNeverInferredFromLegacy(): void {
        $r = CatalogItemPricing::normalize(['kind' => 'product', 'unit_price_minor' => 700]);
        self::assertSame(700, $r['unit_price_minor']);
        self::assertNull($r['sale_price_minor']);
        self::assertNull($r['purchase_price_minor']);
        self::assertNull($r['unit_code']);
        self::assertNull($r['unit_label']);
        self::assertSame('missing', $r['mapping']['sale_price']);
        self::assertSame('missing', $r['mapping']['purchase_price']);
    }

    public function testArchivedItemKeepsPrices(): void {
        $r = CatalogItemPricing::normalize([
            'kind' => 'product', 'unit_price_minor' => 0, 'active' => false,
            'sale_price_minor' => 0, 'purchase_price_minor' => 250,
        ]);
        self::assertFalse($r['active']);
        self::assertSame(0, $r['unit_price_minor']);
        self::assertSame(0, $r['sale_price_minor']);
        self::assertSame(250, $r['purchase_price_minor']);
    }

    public function testBoundaryAndBlankUnits(): void {
        $r = CatalogItemPricing::normalize([
            'kind' => 'product', 'unit_price_minor' => 9000000000000,
            'sale_price_minor' => 9000000000000, 'unit_code' => '  ', 'unit_label' => '',
        ]);
        self::assertSame(9000000000000, $r['sale_price_minor']);
        self::assertNull($r['unit_code']);
        self::assertNull($r['unit_label']);
    }

    /** @param array<string,mixed> $input */
    #[DataProvider('invalidProvider')]
    public function testInvalid(array $input, string $error): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($error);
        CatalogItemPricing::normalize($input);
    }

    public static function invalidProvider(): array {
        $base = ['kind' => 'product', 'unit_price_minor' => 100];
        return [
            'bad kind' => [['kind' => 'bundle'] + $base, 'invalid_item_kind'],
            'missing legacy' => [['kind' => 'product'], 'invalid_unit_price'],
            'null legacy' => [['unit_price_minor' => null] + $base, 'invalid_unit_price'],
            'negative legacy' => [['unit_price_minor' => -1] + $base, 'invalid_unit_price'],
            'negative sale' => [['sale_price_minor' => -1] + $base, 'invalid_sale_price'],
            'sale too large' => [['sale_price_minor' => 9000000000001] + $base, 'invalid_sale_price'],
            'sale float' => [['sale_price_minor' => 10.5] + $base, 'invalid_sale_price'],
            'sale string' => [['sale_price_minor' => '10'] + $base, 'invalid_sale_price'],
            'purchase too large' => [['purchase_price_minor' => 9000000000001] + $base, 'invalid_purchase_price'],
            'purchase bool' => [['purchase_price_minor' => false] + $base, 'invalid_purchase_price'],
            'code chars' => [['unit_code' => 'a b'] + $base, 'invalid_unit_code'],
            'code too long' => [['unit_code' => str_repeat('A', 17)] + $base, 'invalid_unit_code'],
            'code not string' => [['unit_code' => 5] + $base, 'invalid_unit_code'],
            'label too long' => [['unit_label' => str_repeat('x', 41)] + $base, 'invalid_unit_label'],
            'label control' => [['unit_label' => "a\nb"] + $base, 'invalid_unit_label'],
            'active not bool' => [['active' => 1] + $base, 'invalid_active'],
        ];
    }
}
