<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use DomainException;
use OCA\LibreFinance\Service\ImportService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** Pure normalization of item and tax-rule rows; synthetic data only. */
final class ImportServiceTest extends TestCase {
    private function call(string $method, mixed ...$args): mixed {
        $service = (new ReflectionClass(ImportService::class))->newInstanceWithoutConstructor();
        $m = new \ReflectionMethod(ImportService::class, $method);
        return $m->invoke($service, ...$args);
    }

    /** @return array<string,mixed> */
    private static function item(array $over = []): array {
        return [...[
            'sourceId' => 'item-1', 'sku' => ' sku-1 ', 'name' => ' Synthetic widget ',
            'kind' => 'product', 'currency' => 'brl', 'currencyScale' => 2,
            'unitPriceMinor' => 1050, 'unitCode' => ' un ', 'unitLabel' => 'Unit',
            'salePriceMinor' => 1050, 'purchasePriceMinor' => 0, 'enabled' => false,
        ], ...$over];
    }

    /** @return array<string,mixed> */
    private static function tax(array $over = []): array {
        return [...[
            'sourceId' => 'tax-1', 'code' => 'iss-sp', 'label' => 'Synthetic ISS',
            'country' => 'br', 'region' => 'sp', 'kind' => 'sales', 'rateBps' => 500,
            'inclusive' => false, 'validFrom' => '2020-01-01', 'validThrough' => '2023-12-31',
            'sourceRef' => 'synthetic-evidence-1',
        ], ...$over];
    }

    public function testItemKeepsExactPricesScaleUnitAndActiveState(): void {
        $rows = $this->call('normalizeItems', [self::item()]);
        self::assertSame('SKU-1', $rows[0]['sku']);
        self::assertSame('BRL', $rows[0]['currency']);
        self::assertSame(2, $rows[0]['currencyScale']);
        self::assertSame(1050, $rows[0]['salePriceMinor']);
        self::assertSame(0, $rows[0]['purchasePriceMinor']);
        self::assertSame('UN', $rows[0]['unitCode']);
        self::assertFalse($rows[0]['enabled']);
    }

    public function testMissingSalePriceStaysMissingAndIsNeverInferred(): void {
        $rows = $this->call('normalizeItems', [self::item(['salePriceMinor' => null])]);
        self::assertNull($rows[0]['salePriceMinor']);
        self::assertSame(1050, $rows[0]['unitPriceMinor']);
    }

    public function testItemRejectsUnknownKeysFractionalAndNegativePrices(): void {
        foreach ([['extra' => 1], ['salePriceMinor' => 10.5], ['purchasePriceMinor' => -1],
            ['currencyScale' => '2'], ['sku' => 'bad sku']] as $bad) {
            try {
                $this->call('normalizeItems', [self::item($bad)]);
                self::fail('Expected rejection');
            } catch (DomainException $e) {
                self::assertSame('invalid_import_item', $e->getMessage());
            }
        }
    }

    public function testDuplicateSkuInOneBatchIsRejected(): void {
        $this->expectExceptionMessage('duplicate_import_item');
        $this->call('normalizeItems', [self::item(), self::item(['sourceId' => 'item-2'])]);
    }

    public function testTaxRuleKeepsIdentityKindRateInclusionAndPeriod(): void {
        $rows = $this->call('normalizeTaxRules', [self::tax()]);
        self::assertSame('ISS-SP', $rows[0]['code']);
        self::assertSame('BR', $rows[0]['country']);
        self::assertSame('SP', $rows[0]['region']);
        self::assertSame('sales', $rows[0]['kind']);
        self::assertSame(500, $rows[0]['rateBps']);
        self::assertFalse($rows[0]['inclusive']);
        self::assertSame('2020-01-01', $rows[0]['validFrom']);
        self::assertSame('2023-12-31', $rows[0]['validThrough']);
    }

    public function testUnknownValidityClassificationAndRateStayNullNotInvented(): void {
        $rows = $this->call('normalizeTaxRules', [self::tax([
            'kind' => null, 'inclusive' => null, 'validFrom' => null, 'sourceRef' => null,
            'rateBps' => null])]);
        foreach (['kind', 'inclusive', 'validFrom', 'sourceRef', 'rateBps'] as $field) {
            self::assertNull($rows[0][$field]);
        }
    }

    public function testRatePrecisionFinerThanBasisPointsIsUnknownNeverRounded(): void {
        $exact = $this->call('normalizeTaxRules', [self::tax([
            'rateBps' => null, 'sourceRatePercent' => '12.50'])]);
        self::assertSame(1250, $exact[0]['rateBps']);
        $fine = $this->call('normalizeTaxRules', [self::tax([
            'rateBps' => 1250, 'sourceRatePercent' => '12.505'])]);
        self::assertNull($fine[0]['rateBps']);
        $zeros = $this->call('normalizeTaxRules', [self::tax([
            'rateBps' => null, 'sourceRatePercent' => '3.1500'])]);
        self::assertSame(315, $zeros[0]['rateBps']);
    }

    public function testContradictoryRateEvidenceIsRejected(): void {
        $this->expectExceptionMessage('invalid_import_tax_rule');
        $this->call('normalizeTaxRules', [self::tax([
            'rateBps' => 500, 'sourceRatePercent' => '6.00'])]);
    }

    public function testInvalidPeriodAndUnknownKindValueAreRejected(): void {
        foreach ([['validThrough' => '2019-12-31'], ['validFrom' => '2020-02-30'],
            ['kind' => 'regime-x'], ['unexpected' => true],
            ['validFrom' => "2020-01-01\0"], ['validThrough' => "2024-12-31\0"]] as $bad) {
            try {
                $this->call('normalizeTaxRules', [self::tax($bad)]);
                self::fail('Expected rejection');
            } catch (DomainException $e) {
                self::assertSame('invalid_import_tax_rule', $e->getMessage());
            }
        }
    }

    public function testSameCodeRevisionsWithDistinctSourceIdsAreAccepted(): void {
        $rows = $this->call('normalizeTaxRules', [self::tax(),
            self::tax(['sourceId' => 'tax-2', 'validFrom' => '2024-01-01',
                'validThrough' => null, 'rateBps' => 600])]);
        self::assertCount(2, $rows);
        self::assertNull($rows[1]['validThrough']);
    }
}
