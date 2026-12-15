<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Invoicing;

use DomainException;
use OCA\LibreFinance\Domain\Invoicing\TaxCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TaxCalculatorTest extends TestCase {

    /** Independently hand-calculated minor-unit examples at scales 0, 2 and 3. */
    #[DataProvider('scaleExamplesProvider')]
    public function testCalculateIsScaleIndependentInMinorUnits(int $quantity, int $unit, array $rule, array $expected): void {
        self::assertSame($expected, TaxCalculator::calculate($quantity, $unit, $rule));
    }

    public static function scaleExamplesProvider(): array {
        $vat = ['rate_bps' => 750, 'kind' => 'vat', 'inclusive' => false];
        return [
            'scale0 exact' => [3, 1000, ['rate_bps' => 1000, 'kind' => 'vat', 'inclusive' => false],
                ['baseMinor' => 3000, 'taxMinor' => 300, 'withheldMinor' => 0, 'totalMinor' => 3300]],
            'scale2 half-up 74.925' => [3, 333, $vat,
                ['baseMinor' => 999, 'taxMinor' => 75, 'withheldMinor' => 0, 'totalMinor' => 1074]],
            'scale3 half-up 749.925' => [3, 3333, $vat,
                ['baseMinor' => 9999, 'taxMinor' => 750, 'withheldMinor' => 0, 'totalMinor' => 10749]],
            'scale3 inclusive exact' => [1, 1075, ['rate_bps' => 750, 'kind' => 'vat', 'inclusive' => true],
                ['baseMinor' => 1000, 'taxMinor' => 75, 'withheldMinor' => 0, 'totalMinor' => 1075]],
            // Withholding: 999 * 500 / 10000 = 49.95 -> 50; total 999 - 50 = 949.
            'scale0 withholding half-up 49.95' => [3, 333, ['rate_bps' => 500, 'kind' => 'withholding', 'inclusive' => false],
                ['baseMinor' => 999, 'taxMinor' => 0, 'withheldMinor' => 50, 'totalMinor' => 949]],
            // 1990 * 250 / 10000 = 49.75 -> 50; total 1940.
            'scale2 withholding half-up 49.75' => [1, 1990, ['rate_bps' => 250, 'kind' => 'withholding', 'inclusive' => false],
                ['baseMinor' => 1990, 'taxMinor' => 0, 'withheldMinor' => 50, 'totalMinor' => 1940]],
            // 2501 * 1000 / 10000 = 250.1 -> 250; total 2251.
            'scale3 withholding rounds down 250.1' => [1, 2501, ['rate_bps' => 1000, 'kind' => 'withholding', 'inclusive' => false],
                ['baseMinor' => 2501, 'taxMinor' => 0, 'withheldMinor' => 250, 'totalMinor' => 2251]],
            // 7 * 143 = 1001; 1001 * 150 / 10000 = 15.015 -> 15; total 1016.
            'scale3 exclusive rounds down 15.015' => [7, 143, ['rate_bps' => 150, 'kind' => 'vat', 'inclusive' => false],
                ['baseMinor' => 1001, 'taxMinor' => 15, 'withheldMinor' => 0, 'totalMinor' => 1016]],
            // Inclusive 7%: 107 * 700 / 10700 = 7 exactly; base 100.
            'scale0 inclusive exact' => [1, 107, ['rate_bps' => 700, 'kind' => 'vat', 'inclusive' => true],
                ['baseMinor' => 100, 'taxMinor' => 7, 'withheldMinor' => 0, 'totalMinor' => 107]],
            // Inclusive 7%: 1999 * 700 / 10700 = 130.78 -> 131; base 1999 - 131 = 1868.
            'scale2 inclusive rounds up 130.78' => [1, 1999, ['rate_bps' => 700, 'kind' => 'vat', 'inclusive' => true],
                ['baseMinor' => 1868, 'taxMinor' => 131, 'withheldMinor' => 0, 'totalMinor' => 1999]],
        ];
    }

    #[DataProvider('validCalculationsProvider')]
    public function testCalculate(int $quantity, int $unitPriceMinor, ?array $rule, array $expected): void {
        $result = TaxCalculator::calculate($quantity, $unitPriceMinor, $rule);
        self::assertSame($expected, $result);
    }

    public static function validCalculationsProvider(): array {
        return [
            'no_rule' => [
                2,
                1000,
                null,
                ['baseMinor' => 2000, 'taxMinor' => 0, 'withheldMinor' => 0, 'totalMinor' => 2000]
            ],
            'zero_price' => [
                5,
                0,
                ['rate_bps' => 2000, 'kind' => 'vat', 'inclusive' => false],
                ['baseMinor' => 0, 'taxMinor' => 0, 'withheldMinor' => 0, 'totalMinor' => 0]
            ],
            'zero_rate' => [
                3,
                500,
                ['rate_bps' => 0, 'kind' => 'vat', 'inclusive' => false],
                ['baseMinor' => 1500, 'taxMinor' => 0, 'withheldMinor' => 0, 'totalMinor' => 1500]
            ],
            'exclusive_vat' => [
                2,
                10000,
                ['rate_bps' => 2000, 'kind' => 'vat', 'inclusive' => false],
                ['baseMinor' => 20000, 'taxMinor' => 4000, 'withheldMinor' => 0, 'totalMinor' => 24000]
            ],
            'inclusive_vat' => [
                1,
                12000,
                ['rate_bps' => 2000, 'kind' => 'vat', 'inclusive' => true],
                ['baseMinor' => 10000, 'taxMinor' => 2000, 'withheldMinor' => 0, 'totalMinor' => 12000]
            ],
            'withholding' => [
                1,
                10000,
                ['rate_bps' => 1000, 'kind' => 'withholding', 'inclusive' => false],
                ['baseMinor' => 10000, 'taxMinor' => 0, 'withheldMinor' => 1000, 'totalMinor' => 9000]
            ],
            'half_cent_rounding_up' => [
                1,
                125,
                ['rate_bps' => 2000, 'kind' => 'vat', 'inclusive' => false],
                ['baseMinor' => 125, 'taxMinor' => 25, 'withheldMinor' => 0, 'totalMinor' => 150]
            ],
            'half_cent_rounding_down' => [
                1,
                115,
                ['rate_bps' => 2000, 'kind' => 'vat', 'inclusive' => false],
                ['baseMinor' => 115, 'taxMinor' => 23, 'withheldMinor' => 0, 'totalMinor' => 138]
            ],
            'rounding_up_5000_bps' => [
                1,
                1,
                ['rate_bps' => 5000, 'kind' => 'vat', 'inclusive' => false],
                ['baseMinor' => 1, 'taxMinor' => 1, 'withheldMinor' => 0, 'totalMinor' => 2]
            ],
            'rounding_down_4999_bps' => [
                1,
                1,
                ['rate_bps' => 4999, 'kind' => 'vat', 'inclusive' => false],
                ['baseMinor' => 1, 'taxMinor' => 0, 'withheldMinor' => 0, 'totalMinor' => 1]
            ],
            'valid_boundary_max_minor' => [
                1,
                TaxCalculator::MAX_MINOR,
                null,
                ['baseMinor' => TaxCalculator::MAX_MINOR, 'taxMinor' => 0, 'withheldMinor' => 0, 'totalMinor' => TaxCalculator::MAX_MINOR]
            ],
            'valid_boundary_max_quantity' => [
                100000,
                90000000,
                null,
                ['baseMinor' => 9000000000000, 'taxMinor' => 0, 'withheldMinor' => 0, 'totalMinor' => 9000000000000]
            ]
        ];
    }

    #[DataProvider('invalidLineAmountProvider')]
    public function testCalculateInvalidLineAmount(int $quantity, int $unitPriceMinor, ?array $rule): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessageMatches('/^invalid_line_amount$/');
        TaxCalculator::calculate($quantity, $unitPriceMinor, $rule);
    }

    public static function invalidLineAmountProvider(): array {
        return [
            'quantity_too_low' => [0, 100, null],
            'quantity_too_high' => [100001, 100, null],
            'unit_price_negative' => [1, -1, null],
            'unit_price_too_high' => [1, TaxCalculator::MAX_MINOR + 1, null],
            'gross_overflow' => [2, TaxCalculator::MAX_MINOR, null],
        ];
    }

    #[DataProvider('invalidTaxRuleProvider')]
    public function testCalculateInvalidTaxRule(int $quantity, int $unitPriceMinor, ?array $rule): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessageMatches('/^invalid_tax_rule$/');
        TaxCalculator::calculate($quantity, $unitPriceMinor, $rule);
    }

    public static function invalidTaxRuleProvider(): array {
        return [
            'rate_negative' => [1, 100, ['rate_bps' => -1, 'kind' => 'vat', 'inclusive' => false]],
            'rate_too_high' => [1, 100, ['rate_bps' => 100001, 'kind' => 'vat', 'inclusive' => false]],
            'invalid_kind' => [1, 100, ['rate_bps' => 1000, 'kind' => 'unknown', 'inclusive' => false]],
            'inclusive_withholding' => [1, 100, ['rate_bps' => 1000, 'kind' => 'withholding', 'inclusive' => true]],
        ];
    }

    private static function rule(string $kind, int $rate, bool $inclusive = false): array {
        return ['rate_bps' => $rate, 'kind' => $kind, 'inclusive' => $inclusive];
    }

    public function testComponentsMatchLegacySingleRule(): void {
        $legacy = TaxCalculator::calculate(2, 10000, self::rule('vat', 2000));
        $v1 = TaxCalculator::calculateComponents(2, 10000, 0, [self::rule('vat', 2000)]);
        foreach (['baseMinor', 'taxMinor', 'withheldMinor', 'totalMinor'] as $k) {
            self::assertSame($legacy[$k], $v1[$k]);
        }
        self::assertSame(TaxCalculator::CONTRACT_VERSION, $v1['contractVersion']);
        self::assertFalse($v1['isFiscalDocument']);
    }

    public function testDiscountAdditiveTaxesAndWithholding(): void {
        // gross 20000, discount 5000 -> base 15000; 2000 bps = 3000; 500 bps = 750;
        // withholding 1000 bps = 1500; total = 15000 + 3750 - 1500 = 17250.
        $r = TaxCalculator::calculateComponents(2, 10000, 5000, [
            self::rule('vat', 2000), self::rule('other', 500), self::rule('withholding', 1000),
        ]);
        self::assertSame(20000, $r['grossMinor']);
        self::assertSame(15000, $r['baseMinor']);
        self::assertSame(3750, $r['taxMinor']);
        self::assertSame(1500, $r['withheldMinor']);
        self::assertSame(17250, $r['totalMinor']);
        self::assertSame([3000, 750, 1500], array_column($r['components'], 'amountMinor'));
    }

    public function testZeroAndRoundingBoundary(): void {
        $zero = TaxCalculator::calculateComponents(1, 100, 100, [self::rule('vat', 2000)]);
        self::assertSame(0, $zero['totalMinor']);
        // 125 * 2000 / 10000 = 25 exactly; 115 -> 23 (half-up); 1 @ 4999 -> 0.
        self::assertSame(23, TaxCalculator::calculateComponents(1, 115, 0, [self::rule('vat', 2000)])['taxMinor']);
        self::assertSame(0, TaxCalculator::calculateComponents(1, 1, 0, [self::rule('vat', 4999)])['taxMinor']);
        self::assertSame(1, TaxCalculator::calculateComponents(1, 1, 0, [self::rule('vat', 5000)])['taxMinor']);
    }

    public function testInclusiveWithDiscount(): void {
        // net 12000 inclusive 2000 bps -> tax 2000, base 10000.
        $r = TaxCalculator::calculateComponents(1, 13000, 1000, [self::rule('vat', 2000, true)]);
        self::assertSame([10000, 2000, 12000], [$r['baseMinor'], $r['taxMinor'], $r['totalMinor']]);
    }

    #[DataProvider('invalidComponentProvider')]
    public function testComponentsRejected(int $discount, array $rules, string $error): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($error);
        TaxCalculator::calculateComponents(1, 1000, $discount, $rules);
    }

    public static function invalidComponentProvider(): array {
        return [
            'negative_discount' => [-1, [], 'invalid_discount'],
            'discount_above_gross' => [1001, [], 'invalid_discount'],
            'two_inclusive' => [0, [self::rule('vat', 1000, true), self::rule('other', 500, true)], 'unsupported_tax_combination'],
            'mixed_inclusive_exclusive' => [0, [self::rule('vat', 1000, true), self::rule('other', 500)], 'unsupported_tax_combination'],
            'too_many' => [0, array_fill(0, 11, self::rule('vat', 1)), 'unsupported_tax_combination'],
            'inclusive_withholding' => [0, [self::rule('withholding', 100, true)], 'invalid_tax_rule'],
            'withheld_exceeds_total' => [0, [self::rule('withholding', 60000), self::rule('withholding', 60000)], 'invalid_invoice_total'],
        ];
    }

    public function testInclusiveTaxWithWithholdingUsesExtractedBase(): void {
        // gross 12000, discount 0; inclusive 2000 bps: tax = 12000*2000/12000 = 2000, base 10000.
        // withholding 1500 bps on base 10000 = 1500; total = 10000 + 2000 - 1500 = 10500.
        $r = TaxCalculator::calculateComponents(1, 12000, 0, [
            self::rule('vat', 2000, true), self::rule('withholding', 1500),
        ]);
        self::assertSame([10000, 2000, 1500, 10500],
            [$r['baseMinor'], $r['taxMinor'], $r['withheldMinor'], $r['totalMinor']]);
        self::assertSame([10000, 10000], array_column($r['components'], 'taxableBaseMinor'));
        self::assertSame([2000, 1500], array_column($r['components'], 'amountMinor'));
    }

    public function testInclusiveRoundingHalfUp(): void {
        // net 105 inclusive 500 bps: 105*500/10500 = 5 exactly; base 100.
        // net 110 inclusive 500 bps: 55000/10500 = 5.238 -> 5; base 105.
        // net 1 inclusive 5000 bps: 5000/15000 = 0.33 -> 0; base 1.
        // net 3 inclusive 5000 bps: 15000/15000 = 1; base 2.
        self::assertSame([100, 5], $this->baseTax(105, 500));
        self::assertSame([105, 5], $this->baseTax(110, 500));
        self::assertSame([1, 0], $this->baseTax(1, 5000));
        self::assertSame([2, 1], $this->baseTax(3, 5000));
    }

    /** @return array{0:int,1:int} */
    private function baseTax(int $price, int $rate): array {
        $r = TaxCalculator::calculateComponents(1, $price, 0, [self::rule('vat', $rate, true)]);
        return [$r['baseMinor'], $r['taxMinor']];
    }

    public function testWithholdingRoundsHalfUpPerComponent(): void {
        // 1 @ 5000 bps = 0.5 -> 1 each; two components withhold 2, total 1 - 2 < 0 is rejected,
        // so use base 3: 3*1500/10000 = 0.45 -> 0 ; 3*1667/10000 = 0.5001 -> 1.
        $r = TaxCalculator::calculateComponents(1, 3, 0, [
            self::rule('withholding', 1500), self::rule('withholding', 1667),
        ]);
        self::assertSame([0, 1], array_column($r['components'], 'amountMinor'));
        self::assertSame(1, $r['withheldMinor']);
        self::assertSame(2, $r['totalMinor']);
    }

    public function testComponentsPreserveRuleMetadataAndPositions(): void {
        $a = self::rule('vat', 1000) + ['id' => 7, 'code' => 'SYN-A'];
        $b = self::rule('other', 0) + ['id' => 9];
        $r = TaxCalculator::calculateComponents(1, 1000, 0, [$a, $b]);
        self::assertSame([1, 2], array_column($r['components'], 'position'));
        self::assertSame([7, 9], array_column($r['components'], 'ruleId'));
        self::assertSame(['SYN-A', null], array_column($r['components'], 'code'));
        self::assertSame([100, 0], array_column($r['components'], 'amountMinor'));
    }

    public function testComponentsRejectInvalidLineAmount(): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_line_amount');
        TaxCalculator::calculateComponents(2, TaxCalculator::MAX_MINOR, 0, []);
    }

    /** @param array<mixed> $rules */
    #[DataProvider('malformedRulesProvider')]
    public function testComponentsRejectMalformedRules(array $rules, string $error): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($error);
        TaxCalculator::calculateComponents(1, 1000, 0, $rules);
    }

    public static function malformedRulesProvider(): array {
        return [
            'not_an_array_rule' => [['vat'], 'invalid_tax_rule'],
            'missing_inclusive' => [[['rate_bps' => 100, 'kind' => 'vat']], 'invalid_tax_rule'],
            'missing_rate' => [[['kind' => 'vat', 'inclusive' => false]], 'invalid_tax_rule'],
            'fractional_rate' => [[['rate_bps' => 12.5, 'kind' => 'vat', 'inclusive' => false]], 'invalid_tax_rule'],
            'non_numeric_rate' => [[['rate_bps' => 'abc', 'kind' => 'vat', 'inclusive' => false]], 'invalid_tax_rule'],
            'array_kind' => [[['rate_bps' => 100, 'kind' => ['vat'], 'inclusive' => false]], 'invalid_tax_rule'],
            'unknown_kind' => [[self::rule('unknown', 100)], 'invalid_tax_rule'],
            'rate_too_high' => [[self::rule('vat', 100001)], 'invalid_tax_rule'],
            'negative_rate' => [[self::rule('vat', -1)], 'invalid_tax_rule'],
            'keyed_rules' => [['a' => self::rule('vat', 100)], 'unsupported_tax_combination'],
        ];
    }

    public function testComponentsAcceptIntegerStringRate(): void {
        $r = TaxCalculator::calculateComponents(1, 1000, 0,
            [['rate_bps' => '2000', 'kind' => 'vat', 'inclusive' => false]]);
        self::assertSame(200, $r['taxMinor']);
    }

    public function testComponentsOverflow(): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_invoice_total');
        TaxCalculator::calculateComponents(1, TaxCalculator::MAX_MINOR, 0, [self::rule('vat', 10000)]);
    }

    public function testComponentsAggregateTaxMayExceedBoundWhenWithholdingOffsets(): void {
        $max = TaxCalculator::MAX_MINOR;
        $result = TaxCalculator::calculateComponents(1, $max, 0, [
            self::rule('vat', 10000), self::rule('vat', 10000),
            self::rule('withholding', 10000), self::rule('withholding', 10000),
        ]);
        $this->assertSame($max * 2, $result['taxMinor']);
        $this->assertSame($max * 2, $result['withheldMinor']);
        $this->assertSame($max, $result['totalMinor']);
    }

    #[DataProvider('invalidInvoiceTotalProvider')]
    public function testCalculateInvalidInvoiceTotal(int $quantity, int $unitPriceMinor, ?array $rule): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessageMatches('/^invalid_invoice_total$/');
        TaxCalculator::calculate($quantity, $unitPriceMinor, $rule);
    }

    public static function invalidInvoiceTotalProvider(): array {
        return [
            'total_overflow' => [
                1,
                TaxCalculator::MAX_MINOR,
                ['rate_bps' => 10000, 'kind' => 'vat', 'inclusive' => false]
            ],
            'withheld_exceeding_base' => [
                1,
                100,
                ['rate_bps' => 20000, 'kind' => 'withholding', 'inclusive' => false]
            ],
        ];
    }

    /** Hand-calculated stored line: gross 10000 - discount 1000 = base 9000, VAT 1800, withholding 450. */
    private static function storedLine(array $override = []): array {
        return array_replace([
            'quantity' => 1, 'unit_price_minor' => 10000, 'base_minor' => 9000, 'tax_minor' => 1800,
            'withheld_minor' => 450, 'total_minor' => 10350, 'tax_snapshot' => [
                'contractVersion' => TaxCalculator::CONTRACT_VERSION, 'grossMinor' => 10000, 'discountMinor' => 1000,
                'components' => [
                    ['kind' => 'vat', 'code' => 'VAT', 'ruleId' => 1, 'rateBps' => 2000, 'inclusive' => false,
                        'taxableBaseMinor' => 9000, 'amountMinor' => 1800],
                    ['kind' => 'withholding', 'code' => 'WHT', 'ruleId' => 2, 'rateBps' => 500, 'inclusive' => false,
                        'taxableBaseMinor' => 9000, 'amountMinor' => 450],
                ]],
        ], $override);
    }

    public function testHistoricalWithholdingUsesRecordedAmountsAndReconciles(): void {
        // Two exact recorded components need not equal today's percentage
        // calculation: the original allocation and rounding are historical.
        $components = [
            ['source_id' => '17', 'tax_id' => '3', 'label' => 'Synthetic retention A', 'rate_bps' => 150, 'amount_minor' => 149],
            ['source_id' => '18', 'tax_id' => '4', 'label' => 'Synthetic retention B', 'rate_bps' => 300, 'amount_minor' => 301],
        ];
        $snapshot = ['contractVersion' => 'librefinance.historical-withholding.v1',
            'isFiscalDocument' => false, 'grossMinor' => 10000, 'discountMinor' => 0,
            'recordedWithholdings' => $components];
        $line = ['quantity' => 2, 'unit_price_minor' => 5000, 'base_minor' => 10000,
            'tax_minor' => 0, 'withheld_minor' => 450, 'total_minor' => 9550, 'tax_snapshot' => $snapshot];
        $result = TaxCalculator::reconcileLine($line);
        self::assertNotNull($result);
        self::assertSame([149, 301], array_column($result['components'], 'amountMinor'));
        self::assertSame(['withholding', 'withholding'], array_column($result['components'], 'kind'));
        self::assertNull(TaxCalculator::reconcileLine(array_replace($line, ['withheld_minor' => 449, 'total_minor' => 9551])));
        foreach ([
            array_replace($components[0], ['amount_minor' => -1]),
            array_replace($components[0], ['amount_minor' => 10001]),
            array_replace($components[0], ['rate_bps' => '150']),
            array_replace($components[0], ['source_id' => '18']),
            array_replace($components[0], ['unexpected' => true]),
        ] as $invalid) {
            $bad = $snapshot;
            $bad['recordedWithholdings'][0] = $invalid;
            self::assertNull(TaxCalculator::reconcileLine(array_replace($line, ['tax_snapshot' => $bad])));
        }
    }

    public function testHistoricalAdjustmentReconciliationPreservesSignedAmounts(): void {
        $line = ['quantity' => -2, 'unit_price_minor' => 500, 'base_minor' => -1000,
            'tax_minor' => 0, 'withheld_minor' => 0, 'total_minor' => -1000,
            'tax_snapshot' => ['contractVersion' => 'librefinance.historical-adjustment.v1',
                'isFiscalDocument' => false, 'grossMinor' => -1000,
                'discountMinor' => 0, 'components' => []]];
        self::assertSame(['discountMinor' => 0, 'components' => []], TaxCalculator::reconcileLine($line));
        self::assertNull(TaxCalculator::reconcileLine(array_replace($line, ['tax_snapshot' => null])));
        self::assertNull(TaxCalculator::reconcileLine(array_replace($line, ['base_minor' => -900, 'total_minor' => -900])));
        self::assertNull(TaxCalculator::reconcileLine(array_replace($line, ['tax_minor' => 10, 'total_minor' => -990])));
    }

    public function testReconcileLineNormalizesTheStoredVersionedSnapshot(): void {
        $result = TaxCalculator::reconcileLine(self::storedLine());
        $this->assertSame(1000, $result['discountMinor']);
        $this->assertSame(['vat', 'withholding'], array_column($result['components'], 'kind'));
        $this->assertSame([1800, 450], array_column($result['components'], 'amountMinor'));
        // The stored snapshot may arrive as the JSON text of the database column.
        $json = self::storedLine();
        $json['tax_snapshot'] = json_encode($json['tax_snapshot'], JSON_THROW_ON_ERROR);
        $this->assertSame($result, TaxCalculator::reconcileLine($json));
    }

    public function testReconcileLineAcceptsLegacyUntaxedAndSingleRuleLines(): void {
        $untaxed = ['quantity' => 2, 'unit_price_minor' => 500, 'base_minor' => 1000, 'tax_minor' => 0,
            'withheld_minor' => 0, 'total_minor' => 1000, 'tax_snapshot' => null];
        $this->assertSame(['discountMinor' => 0, 'components' => []], TaxCalculator::reconcileLine($untaxed));
        $legacy = ['quantity' => 1, 'unit_price_minor' => 10000, 'base_minor' => 10000, 'tax_minor' => 2000,
            'withheld_minor' => 0, 'total_minor' => 12000,
            'tax_snapshot' => ['id' => 7, 'code' => 'VAT', 'kind' => 'vat', 'rate_bps' => 2000, 'inclusive' => false]];
        $result = TaxCalculator::reconcileLine($legacy);
        $this->assertSame(0, $result['discountMinor']);
        $this->assertSame([['kind' => 'vat', 'code' => 'VAT', 'ruleId' => 7, 'rateBps' => 2000,
            'inclusive' => false, 'taxableBaseMinor' => 10000, 'amountMinor' => 2000]], $result['components']);
    }

    #[DataProvider('inconsistentStoredLines')]
    public function testReconcileLineOmitsIncompleteOrInconsistentEvidence(array $override): void {
        $this->assertNull(TaxCalculator::reconcileLine(self::storedLine($override)));
    }

    public static function inconsistentStoredLines(): array {
        $snapshot = self::storedLine()['tax_snapshot'];
        $component = static function (int $index, array $change) use ($snapshot): array {
            $snapshot['components'][$index] = array_replace($snapshot['components'][$index], $change);
            return ['tax_snapshot' => $snapshot];
        };
        return [
            'total does not add up' => [['total_minor' => 10351]],
            'tax differs from components' => [['tax_minor' => 1801, 'total_minor' => 10351]],
            'component amount tampered' => [$component(0, ['amountMinor' => 1799])],
            'unknown component kind' => [$component(0, ['kind' => 'magic'])],
            'discount differs from gross minus base' => [['tax_snapshot' => array_replace($snapshot, ['discountMinor' => 900])]],
            'gross does not match quantity times unit' => [['quantity' => 2]],
            'missing amount field' => [['base_minor' => null]],
            'snapshot is not an object' => [['tax_snapshot' => 'not-json']],
            'untaxed line with tax' => [['tax_snapshot' => null]],
            'component taxable base differs from line base' => [$component(0, ['taxableBaseMinor' => 1])],
            'withholding component taxable base differs' => [$component(1, ['taxableBaseMinor' => 8999])],
            'negative stored rate' => [$component(0, ['rateBps' => -1])],
            'rate above the writer maximum' => [$component(0, ['rateBps' => 100001])],
            'inclusive withholding component' => [$component(1, ['inclusive' => true])],
            // Legacy withholding snapshot: every other check passes, only total >= 0 rejects it.
            'negative stored total' => [['quantity' => 1, 'unit_price_minor' => 100, 'base_minor' => 100,
                'tax_minor' => 0, 'withheld_minor' => 110, 'total_minor' => -10,
                'tax_snapshot' => ['id' => 3, 'code' => 'WHT', 'kind' => 'withholding', 'rate_bps' => 1000,
                    'inclusive' => false]]],
        ];
    }

    public function testReconcileLineAcceptsSameShapeWithNonNegativeTotal(): void {
        $result = TaxCalculator::reconcileLine(['quantity' => 1, 'unit_price_minor' => 200, 'base_minor' => 200,
            'tax_minor' => 0, 'withheld_minor' => 110, 'total_minor' => 90,
            'tax_snapshot' => ['id' => 3, 'code' => 'WHT', 'kind' => 'withholding', 'rate_bps' => 1000,
                'inclusive' => false]]);
        $this->assertSame(110, $result['components'][0]['amountMinor']);
    }

    public function testReconcileLineAcceptsComponentBaseEqualToLineBase(): void {
        $result = TaxCalculator::reconcileLine(self::storedLine());
        $this->assertSame([9000, 9000], array_column($result['components'], 'taxableBaseMinor'));
    }

    public function testReconcileLineRejectsInclusiveLegacyWithholding(): void {
        $line = static fn (bool $inclusive): array => ['quantity' => 1, 'unit_price_minor' => 100,
            'base_minor' => 100, 'tax_minor' => 0, 'withheld_minor' => 10, 'total_minor' => 90,
            'tax_snapshot' => ['id' => 3, 'code' => 'WHT', 'kind' => 'withholding', 'rate_bps' => 1000,
                'inclusive' => $inclusive]];
        $this->assertNull(TaxCalculator::reconcileLine($line(true)));
        $result = TaxCalculator::reconcileLine($line(false));
        $this->assertCount(1, $result['components']);
        $this->assertFalse($result['components'][0]['inclusive']);
        $this->assertSame(10, $result['components'][0]['amountMinor']);
    }
}
