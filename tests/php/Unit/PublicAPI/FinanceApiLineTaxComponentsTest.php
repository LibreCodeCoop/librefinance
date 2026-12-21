<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\PublicAPI;

use OCA\LibreFinance\Domain\Invoicing\TaxCalculator;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class FinanceApiLineTaxComponentsTest extends TestCase {
    /** @return array<string,mixed> */
    private static function project(array $line): array {
        return (new ReflectionMethod(FinanceApi::class, 'lineTaxComponents'))->invoke(null, $line);
    }

    private static function rule(int $id, string $code, string $kind, int $bps, bool $inclusive = false): array {
        return ['id' => $id, 'code' => $code, 'kind' => $kind, 'rate_bps' => $bps, 'inclusive' => $inclusive];
    }

    public function testMultiComponentLineExposesEachComponent(): void {
        $rules = [self::rule(11, 'PIS', 'withholding', 65), self::rule(12, 'COFINS', 'withholding', 300),
            self::rule(13, 'IRRF', 'withholding', 150)];
        $calc = TaxCalculator::calculateComponents(1, 100000, 0, $rules);
        $line = ['quantity' => 1, 'unit_price_minor' => 100000, 'tax_rule_id' => null,
            'tax_snapshot' => json_encode(['contractVersion' => $calc['contractVersion'], 'isFiscalDocument' => false,
                'grossMinor' => $calc['grossMinor'], 'discountMinor' => 0, 'rules' => $rules,
                'components' => $calc['components']]),
            'base_minor' => $calc['baseMinor'], 'tax_minor' => $calc['taxMinor'],
            'withheld_minor' => $calc['withheldMinor'], 'total_minor' => $calc['totalMinor']];
        $out = self::project($line);
        $this->assertSame(0, $out['discountMinor']);
        $this->assertSame([11, 12, 13], array_column($out['taxComponents'], 'taxRuleId'));
        $this->assertSame(['PIS', 'COFINS', 'IRRF'], array_column($out['taxComponents'], 'code'));
        $this->assertSame([650, 3000, 1500], array_column($out['taxComponents'], 'withheldMinor'));
        $this->assertSame([0, 0, 0], array_column($out['taxComponents'], 'taxMinor'));
        $this->assertSame([100000, 100000, 100000], array_column($out['taxComponents'], 'baseMinor'));
        $this->assertSame([false, false, false], array_column($out['taxComponents'], 'recorded'));
    }

    public function testInclusiveComponentReportsTax(): void {
        $rules = [self::rule(21, 'ISS', 'sales', 500, true), self::rule(22, 'IRRF', 'withholding', 150)];
        $calc = TaxCalculator::calculateComponents(1, 10500, 500, $rules);
        $line = ['quantity' => 1, 'unit_price_minor' => 10500, 'tax_rule_id' => null,
            'tax_snapshot' => json_encode(['contractVersion' => $calc['contractVersion'], 'isFiscalDocument' => false,
                'grossMinor' => 10500, 'discountMinor' => 500, 'rules' => $rules, 'components' => $calc['components']]),
            'base_minor' => $calc['baseMinor'], 'tax_minor' => $calc['taxMinor'],
            'withheld_minor' => $calc['withheldMinor'], 'total_minor' => $calc['totalMinor']];
        $out = self::project($line);
        $this->assertSame(500, $out['discountMinor']);
        $this->assertSame([true, false], array_column($out['taxComponents'], 'inclusive'));
        $this->assertSame([$calc['taxMinor'], 0], array_column($out['taxComponents'], 'taxMinor'));
        $this->assertSame([0, $calc['withheldMinor']], array_column($out['taxComponents'], 'withheldMinor'));
    }

    public function testRecordedWithholdingIsEvidenceWithoutRule(): void {
        $recorded = [['source_id' => 'L1:INSS', 'tax_id' => 'INSS', 'label' => 'INSS retido', 'rate_bps' => 1100,
            'amount_minor' => 11000]];
        $calc = TaxCalculator::calculateRecordedWithholding(1, 100000, 0, $recorded);
        $line = ['quantity' => 1, 'unit_price_minor' => 100000, 'tax_rule_id' => null,
            'tax_snapshot' => json_encode(['contractVersion' => $calc['contractVersion'], 'isFiscalDocument' => false,
                'grossMinor' => 100000, 'discountMinor' => 0, 'recordedWithholdings' => $recorded]),
            'base_minor' => $calc['baseMinor'], 'tax_minor' => 0, 'withheld_minor' => 11000,
            'total_minor' => $calc['totalMinor']];
        $c = self::project($line)['taxComponents'];
        $this->assertCount(1, $c);
        $this->assertNull($c[0]['taxRuleId']);
        $this->assertSame('INSS', $c[0]['sourceTaxId']);
        $this->assertSame('INSS retido', $c[0]['code']);
        $this->assertTrue($c[0]['recorded']);
        $this->assertSame(11000, $c[0]['withheldMinor']);
    }

    public function testSingleRuleUntaxedAndInconsistentLinesHaveNoComponents(): void {
        $base = ['quantity' => 1, 'unit_price_minor' => 1000, 'base_minor' => 1000, 'tax_minor' => 0,
            'withheld_minor' => 0, 'total_minor' => 1000];
        $this->assertSame([], self::project($base + ['tax_rule_id' => 5,
            'tax_snapshot' => json_encode(self::rule(5, 'VAT', 'vat', 0))])['taxComponents']);
        $this->assertSame([], self::project($base + ['tax_rule_id' => null, 'tax_snapshot' => null])['taxComponents']);
        // Stored amounts that do not reconcile with the snapshot: no components (the reader fails closed).
        $bad = array_replace($base, ['withheld_minor' => 7, 'total_minor' => 993]) + ['tax_rule_id' => null,
            'tax_snapshot' => json_encode(['contractVersion' => TaxCalculator::CONTRACT_VERSION, 'isFiscalDocument' => false,
                'grossMinor' => 1000, 'discountMinor' => 0, 'rules' => [], 'components' => []])];
        $this->assertSame([], self::project($bad)['taxComponents']);
    }
}
