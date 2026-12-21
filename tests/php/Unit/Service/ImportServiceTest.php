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

    /** @return array<string,mixed> */
    private static function bill(array $over = []): array {
        return [...[
            'sourceId' => 'bill-1', 'number' => ' hb-1 ', 'supplierSourceId' => 'supplier-1',
            'issueOn' => '2024-03-10', 'dueOn' => '2024-04-10', 'reference' => ' PO-1 ',
            'currency' => 'brl', 'currencyScale' => 2, 'status' => ' Partial ',
            'totalMinor' => 11000, 'subtotalMinor' => 10000, 'taxMinor' => 1000,
            'paidMinor' => 4000, 'country' => 'br', 'region' => null,
            'unmappedFields' => ['notes', 'attachments', 'notes'],
            'lines' => [['sourceId' => 'l1', 'description' => ' Synthetic goods ',
                'quantity' => 2, 'unitPriceMinor' => 5000, 'discountMinor' => 0,
                'taxRuleSourceIds' => ['vat-1', 'vat-1']]],
        ], ...$over];
    }

    public function testBillKeepsExactAmountsStatusEvidenceAndUnmappedFields(): void {
        $rows = $this->call('normalizeBills', [self::bill()]);
        self::assertSame('HB-1', $rows[0]['number']);
        self::assertSame('partial', $rows[0]['status']);
        self::assertSame(11000, $rows[0]['totalMinor']);
        self::assertSame(4000, $rows[0]['paidMinor']);
        self::assertSame(['attachments', 'notes'], $rows[0]['unmappedFields']);
        self::assertSame(['vat-1'], $rows[0]['lines'][0]['taxRuleSourceIds']);
        self::assertSame(2, $rows[0]['lines'][0]['quantity']);
    }
    public function testBillSourceEvidenceIsKeptExactAndLegacyRowsKeepTheirShape(): void {
        $legacy = $this->call('normalizeBills', [self::bill()]);
        foreach (['sourceNumber', 'notes', 'orderReference'] as $key) {
            self::assertArrayNotHasKey($key, $legacy[0], 'a legacy row keeps its previous shape and payload hash');
        }
        $markup = '<img src=x onerror=alert(1)> & "q"';
        $rows = $this->call('normalizeBills', [self::bill(['sourceNumber' => ' nf-0042/a ',
            'notes' => $markup, 'orderReference' => 'po-9'])]);
        self::assertSame('HB-1', $rows[0]['number'], 'the native number is never rewritten');
        self::assertSame(' nf-0042/a ', $rows[0]['sourceNumber']);
        self::assertSame($markup, $rows[0]['notes']);
        self::assertSame('po-9', $rows[0]['orderReference']);
        $multiline = "Cooperado: A, CPF: 1, Valor: R$ 1,00\n\tCooperado: B";
        $rows = $this->call('normalizeBills', [self::bill(['notes' => $multiline . str_repeat('x', 9000)])]);
        self::assertSame($multiline . str_repeat('x', 9000), $rows[0]['notes'], 'notes keep lines and tabs');
        $sales = $this->call('normalizeSalesInvoices', [(function (): array {
            $row = self::bill(['sourceNumber' => 'S-1']);
            $row['customerSourceId'] = $row['supplierSourceId'];
            unset($row['supplierSourceId']);
            return $row;
        })()]);
        self::assertSame('S-1', $sales[0]['sourceNumber']);
    }

    public function testBillSourceEvidenceRejectsOversizedEmptyOrControlText(): void {
        foreach ([['sourceNumber' => str_repeat('x', 81)], ['notes' => str_repeat('x', 10001)], ['notes' => "a\r\nb"],
            ['orderReference' => str_repeat('x', 81)], ['sourceNumber' => ''],
            ['notes' => "a\x00b"], ['orderReference' => 5]] as $bad) {
            try {
                $this->call('normalizeBills', [self::bill($bad)]);
                self::fail('Expected rejection');
            } catch (DomainException $e) {
                self::assertSame('invalid_import_bill', $e->getMessage());
            }
        }
    }

    public function testSourceDeletionInstantIsCarriedOnlyWhenExact(): void {
        $rows = $this->call('normalizeBills', [self::bill(['sourceDeletedAt' => '2025-12-01T10:20:30Z'])]);
        self::assertSame('2025-12-01T10:20:30Z', $rows[0]['sourceDeletedAt']);
        self::assertArrayNotHasKey('sourceDeletedAt', $this->call('normalizeBills', [self::bill()])[0]);
        foreach (['2025-12-01 10:20:30', '2025-12-01T10:20:30', '2025-02-30T10:20:30Z', '', 5] as $bad) {
            try {
                $this->call('normalizeBills', [self::bill(['sourceDeletedAt' => $bad])]);
                self::fail('Expected rejection of ' . json_encode($bad));
            } catch (DomainException $e) {
                self::assertSame('invalid_import_bill', $e->getMessage());
            }
        }
    }

    public function testHistoricalDocumentNumbersKeepInternalSpacesAndRejectControls(): void {
        $rows = $this->call('normalizeBills', [self::bill(['number' => ' Receipt 2026 / 12 '])]);
        self::assertSame('RECEIPT 2026 / 12', $rows[0]['number']);
        foreach (["Receipt\t12", "Receipt\n12", 'Receipt@12'] as $invalid) {
            try {
                $this->call('normalizeBills', [self::bill(['number' => $invalid])]);
                self::fail('Expected rejection of invalid document number');
            } catch (DomainException $e) {
                self::assertSame('invalid_import_bill', $e->getMessage());
            }
        }
        $this->expectExceptionMessage('duplicate_import_bill');
        $this->call('normalizeBills', [self::bill(['number' => 'Receipt 12']),
            self::bill(['sourceId' => 'bill-2', 'number' => ' receipt 12 '])]);
    }

    public function testHistoricalWithholdingRequiresIndependentTotalsAndUniqueEvidence(): void {
        $component = ['source_id' => '17', 'tax_id' => '3', 'label' => 'Retention',
            'rate_bps' => 1000, 'amount_minor' => 149];
        $line = ['description' => 'Historical', 'quantity' => 1, 'unitPriceMinor' => 1500,
            'recordedWithholdings' => [$component]];
        $bill = self::bill(['totalMinor' => 1351, 'subtotalMinor' => 1500, 'taxMinor' => 0,
            'paidMinor' => 0, 'withheldMinor' => 149, 'status' => 'open', 'lines' => [$line]]);
        $rows = $this->call('normalizeBills', [$bill]);
        self::assertSame(149, $rows[0]['withheldMinor']);
        self::assertSame([$component], $rows[0]['lines'][0]['recordedWithholdings']);
        foreach ([
            ['withheldMinor' => null], ['subtotalMinor' => null], ['taxMinor' => null],
            ['lines' => [$line, $line]],
            ['lines' => [array_replace($line, ['taxRuleSourceIds' => ['rule-1']])]],
        ] as $override) {
            try {
                $this->call('normalizeBills', [array_replace($bill, $override)]);
                self::fail('Expected invalid historical evidence rejection');
            } catch (DomainException $e) {
                self::assertSame('invalid_import_bill', $e->getMessage());
            }
        }
    }

    public function testMissingPaymentEvidenceStaysNullAndIsNeverInferred(): void {
        $rows = $this->call('normalizeBills', [self::bill(['paidMinor' => null])]);
        self::assertNull($rows[0]['paidMinor']);
    }

    public function testFractionalQuantityIsKeptAsTextNeverRounded(): void {
        $rows = $this->call('normalizeBills', [self::bill(['lines' => [[
            'description' => 'Fractional', 'quantity' => '1.5', 'unitPriceMinor' => 100]]])]);
        self::assertSame('1.5', $rows[0]['lines'][0]['quantity']);
    }

    public function testNegativeAdjustmentRequiresExplicitZeroDiscountAndNoTaxEvidence(): void {
        $adjust = static fn(array $line): array => self::bill(['totalMinor' => 900, 'subtotalMinor' => null,
            'taxMinor' => null, 'lines' => [['description' => 'Positive', 'quantity' => 1,
                'unitPriceMinor' => 1000, 'discountMinor' => 0, 'taxRuleSourceIds' => []],
                ['description' => 'Adjustment', 'quantity' => -1, 'unitPriceMinor' => 100] + $line]]);
        // Positive control: explicit zero discount and an explicit empty tax list.
        $rows = $this->call('normalizeBills', [$adjust(['discountMinor' => 0, 'taxRuleSourceIds' => []])]);
        self::assertSame(-1, $rows[0]['lines'][1]['quantity']);
        // Negative controls: absence, null, a discount or a tax rule are never zero evidence.
        foreach ([[], ['discountMinor' => 0], ['taxRuleSourceIds' => []],
            ['discountMinor' => null, 'taxRuleSourceIds' => []],
            ['discountMinor' => 0, 'taxRuleSourceIds' => null],
            ['discountMinor' => 5, 'taxRuleSourceIds' => []],
            ['discountMinor' => 0, 'taxRuleSourceIds' => ['vat-1']]] as $line) {
            try {
                $this->call('normalizeBills', [$adjust($line)]);
                self::fail('Expected rejection of a negative adjustment without explicit zero evidence');
            } catch (DomainException $e) {
                self::assertSame('invalid_import_bill', $e->getMessage());
            }
        }
        // A textual negative quantity is held to the same rule.
        $this->expectExceptionMessage('invalid_import_bill');
        $this->call('normalizeBills', [self::bill(['lines' => [['description' => 'Adjustment',
            'quantity' => '-1.5', 'unitPriceMinor' => 100]]])]);
    }

    public function testNegativeAdjustmentWithRecordedWithholdingIsRejectedByParser(): void {
        $component = ['source_id' => '17', 'tax_id' => '3', 'label' => 'Retention',
            'rate_bps' => 1000, 'amount_minor' => 10];
        $this->expectExceptionMessage('invalid_import_bill');
        $this->call('normalizeBills', [self::bill(['totalMinor' => 90, 'subtotalMinor' => 100, 'taxMinor' => 0,
            'paidMinor' => 0, 'withheldMinor' => 10, 'status' => 'open', 'lines' => [[
                'description' => 'Adjustment', 'quantity' => -1, 'unitPriceMinor' => 100,
                'discountMinor' => 0, 'taxRuleSourceIds' => [], 'recordedWithholdings' => [$component]]]])]);
    }

    public function testTaxRevisionHashDistinguishesRevisionsOfOneSourceRule(): void {
        $a = $this->call('taxRevisionHashes', [self::tax()]);
        $same = $this->call('taxRevisionHashes', [self::tax()]);
        $other = $this->call('taxRevisionHashes', [self::tax(['rateBps' => 600])]);
        self::assertSame($a, $same);
        self::assertArrayHasKey('tax-1', $a);
        self::assertNotSame($a['tax-1'], $other['tax-1']);
    }

    public function testBillRejectsFloatsUnknownKeysBadDatesAndDuplicates(): void {
        foreach ([['totalMinor' => 110.5], ['unexpected' => true], ['issueOn' => '2024-02-30'],
            ['dueOn' => "2024-04-10\0"], ['lines' => []], ['paidMinor' => -1],
            ['currencyScale' => 9], ['number' => 'a'], ['sourceId' => "b1\n"]] as $bad) {
            try {
                $this->call('normalizeBills', [self::bill($bad)]);
                self::fail('Expected rejection');
            } catch (DomainException $e) {
                self::assertSame('invalid_import_bill', $e->getMessage());
            }
        }
        $this->expectExceptionMessage('duplicate_import_bill');
        $this->call('normalizeBills', [self::bill(), self::bill(['sourceId' => 'bill-2'])]);
    }

    public function testDistinctCanonicalSourceIdsStillNormalize(): void {
        $rows = $this->call('normalizeBills', [self::bill(['sourceId' => 'b1']),
            self::bill(['sourceId' => 'b2', 'number' => 'HB-2'])]);
        self::assertCount(2, $rows);
    }

    public function testStatusEvidenceNeverInfersSettlement(): void {
        $reasons = fn(string $status, ?int $paid, int $total = 1000): array =>
            $this->call('billStatusReasons', ['status' => $status, 'paidMinor' => $paid,
                'totalMinor' => $total]);
        self::assertSame([], $reasons('open', 0));
        self::assertSame(['bill_payment_evidence_missing'], $reasons('open', null));
        self::assertSame(['bill_payment_inconsistent'], $reasons('open', 1));
        self::assertSame([], $reasons('partial', 400));
        self::assertSame(['bill_payment_inconsistent'], $reasons('partial', 0));
        self::assertSame(['bill_payment_inconsistent'], $reasons('partial', 1000));
        self::assertSame(['bill_payment_evidence_missing'], $reasons('partial', null));
        self::assertSame([], $reasons('paid', 1000));
        self::assertSame(['bill_payment_evidence_missing'], $reasons('paid', null));
        self::assertSame(['bill_payment_inconsistent'], $reasons('paid', 999));
        self::assertSame(['bill_payment_inconsistent'], $reasons('paid', 1001));
        self::assertSame(['bill_payment_inconsistent'], $reasons('paid', 0, 0));
        self::assertSame([], $reasons('draft', 0));
        self::assertSame([], $reasons('cancelled', 0));
        self::assertSame(['bill_payment_evidence_missing'], $reasons('cancelled', null));
        self::assertSame(['bill_payment_inconsistent'], $reasons('draft', 1));
        self::assertSame(['bill_payment_inconsistent'], $reasons('cancelled', 1000));
        self::assertSame(['bill_payment_inconsistent'], $reasons('draft', 0, 0));
        self::assertSame(['bill_status_unknown'], $reasons('void', null));
    }

    /** @return array<string,mixed> */
    private static function sale(array $over = []): array {
        $row = self::bill();
        $row['customerSourceId'] = $row['supplierSourceId'];
        unset($row['supplierSourceId']);
        return [...$row, ...['sourceId' => 'sale-1', 'number' => 'inv-1'], ...$over];
    }

    public function testSalesInvoiceKeepsExactAmountsStatusAndCustomerMapping(): void {
        $rows = $this->call('normalizeSalesInvoices', [self::sale()]);
        self::assertSame('INV-1', $rows[0]['number']);
        self::assertSame('supplier-1', $rows[0]['customerSourceId']);
        self::assertArrayNotHasKey('supplierSourceId', $rows[0]);
        self::assertSame(11000, $rows[0]['totalMinor']);
        self::assertSame(4000, $rows[0]['paidMinor']);
        self::assertSame('partial', $rows[0]['status']);
        self::assertSame(['attachments', 'notes'], $rows[0]['unmappedFields']);
    }

    public function testSalesInvoiceRejectsPurchaseShapeFloatsAndDuplicates(): void {
        foreach ([['totalMinor' => 110.5], ['unexpected' => true], ['issueOn' => '2024-02-30'],
            ['lines' => []], ['paidMinor' => -1], ['customerSourceId' => "c\n"]] as $bad) {
            try {
                $this->call('normalizeSalesInvoices', [self::sale($bad)]);
                self::fail('Expected rejection');
            } catch (DomainException $e) {
                self::assertSame('invalid_import_sales_invoice', $e->getMessage());
            }
        }
        try {
            $this->call('normalizeSalesInvoices', [self::bill()]);
            self::fail('A purchase-shaped row must never be accepted as a sale');
        } catch (DomainException $e) {
            self::assertSame('invalid_import_sales_invoice', $e->getMessage());
        }
        $this->expectExceptionMessage('duplicate_import_sales_invoice');
        $this->call('normalizeSalesInvoices', [self::sale(),
            self::sale(['sourceId' => 'sale-2'])]);
    }

    /** @return array<string,mixed> */
    private static function definition(array $over = []): array {
        return [...['sourceId' => 'def-1', 'key' => 'region', 'label' => 'Region', 'type' => 'select',
            'entityKind' => 'contact', 'required' => false, 'options' => ['north', 'south']], ...$over];
    }

    /** @return array<string,mixed> */
    private static function customValue(array $over = []): array {
        return [...['sourceId' => 'val-1', 'entityKind' => 'contact', 'entitySourceId' => 'c1',
            'definitionSourceId' => 'def-1', 'type' => 'select', 'value' => 'north'], ...$over];
    }

    public function testCustomDefinitionKeepsKeyTypeOptionsAndRequiredFlagExactly(): void {
        $rows = $this->call('normalizeCustomDefinitions', [self::definition(),
            self::definition(['sourceId' => 'def-2', 'key' => 'score', 'type' => 'number',
                'options' => [], 'required' => true, 'entityKind' => 'item'])]);
        self::assertSame(self::definition(), $rows[0]);
        self::assertSame('number', $rows[1]['type']);
        self::assertTrue($rows[1]['required']);
        self::assertSame([], $rows[1]['options']);
        self::assertSame('item', $rows[1]['entityKind']);
    }

    public function testJournalCustomFieldsAreAcceptedForImportedCashHistory(): void {
        $definition = self::definition(['entityKind' => 'journal', 'type' => 'text', 'options' => []]);
        self::assertSame($definition, $this->call('normalizeCustomDefinitions', [$definition])[0]);
        $value = self::customValue(['entityKind' => 'journal', 'entitySourceId' => 'tx-9', 'type' => 'text',
            'value' => '2026-03']);
        self::assertSame('tx-9', $this->call('normalizeCustomValues', [$value])[0]['entitySourceId']);
        self::assertContains('journal', \OCA\LibreFinance\Service\ImportService::customEntityKinds());
        self::assertNotContains('company', \OCA\LibreFinance\Service\ImportService::customEntityKinds());
    }

    public function testCustomDefinitionRejectsUnsupportedTypeEntityAndInexactText(): void {
        foreach ([['type' => 'currency'], ['entityKind' => 'company'], ['entityKind' => 'ledger'],
            ['key' => 'Region'], ['key' => ' region'], ['label' => ' Region '], ['unexpected' => 1],
            ['required' => 1], ['options' => ['north', 'north']], ['options' => []],
            ['type' => 'text', 'options' => ['x']], ['sourceId' => 'bad id']] as $bad) {
            try {
                $this->call('normalizeCustomDefinitions', [self::definition($bad)]);
                self::fail('Expected rejection of ' . json_encode($bad));
            } catch (DomainException $e) {
                self::assertSame('invalid_import_custom_field', $e->getMessage());
            }
        }
        $this->expectExceptionMessage('duplicate_import_custom_field');
        $this->call('normalizeCustomDefinitions', [self::definition(),
            self::definition(['sourceId' => 'def-2'])]);
    }

    public function testCustomValueKeepsExactStringsAndBooleans(): void {
        $rows = $this->call('normalizeCustomValues', [self::customValue(),
            self::customValue(['sourceId' => 'val-2', 'definitionSourceId' => 'def-2', 'type' => 'number',
                'value' => '10.50']),
            self::customValue(['sourceId' => 'val-3', 'definitionSourceId' => 'def-3', 'type' => 'boolean',
                'value' => false, 'entityKind' => 'invoice'])]);
        self::assertSame('north', $rows[0]['value']);
        self::assertSame('10.50', $rows[1]['value']);
        self::assertFalse($rows[2]['value']);
        self::assertSame('invoice', $rows[2]['entityKind']);
    }

    public function testCustomValueRejectsCoercibleOrMalformedValues(): void {
        foreach ([['value' => 10.5, 'type' => 'number'], ['value' => 1, 'type' => 'integer'],
            ['value' => 'true', 'type' => 'boolean'], ['value' => true, 'type' => 'text'],
            ['value' => ''], ['entityKind' => 'company'], ['type' => 'currency'],
            ['entitySourceId' => 'bad id'], ['unexpected' => 1]] as $bad) {
            try {
                $this->call('normalizeCustomValues', [self::customValue($bad)]);
                self::fail('Expected rejection of ' . json_encode($bad));
            } catch (DomainException $e) {
                self::assertSame('invalid_import_custom_value', $e->getMessage());
            }
        }
        $this->expectExceptionMessage('duplicate_import_custom_value');
        $this->call('normalizeCustomValues', [self::customValue(), self::customValue(['sourceId' => 'val-2'])]);
    }

    public function testDefinitionIdentityComparesTypeOptionsAndRequiredFlagOnly(): void {
        $destination = ['id' => 7, 'key' => 'region', 'type' => 'select', 'required' => false,
            'active' => true, 'options' => ['north', 'south']];
        self::assertTrue($this->call('sameDefinition', $destination, self::definition(['label' => 'Other label'])));
        foreach ([['type' => 'text', 'options' => []], ['options' => ['north']], ['required' => true]] as $diff) {
            self::assertFalse($this->call('sameDefinition', $destination, self::definition($diff)));
        }
        self::assertFalse($this->call('sameDefinition', ['active' => false] + $destination, self::definition()));
    }

    public function testExplicitEmptyOptionsQualifyLikeOmittedOnNonSelectAndSelectStaysRejected(): void {
        foreach (['text', 'number', 'boolean'] as $type) {
            $rows = $this->call('normalizeCustomDefinitions', [self::definition(
                ['type' => $type, 'options' => []])]);
            self::assertSame([], $rows[0]['options']);
        }
        $this->expectExceptionMessage('invalid_import_custom_field');
        $this->call('normalizeCustomDefinitions', [self::definition(['options' => []])]);
    }

    /**
     * @param array<string,mixed> $batch
     * @param array<string,array<string,array<string,mixed>>> $existing
     * @param list<array<string,mixed>> $live Destination definitions of the kind
     * @param array<int,array<string,mixed>> $stored [entityId][fieldId] => value
     * @param array<int,bool> $entities Entity IDs that exist (0 => any entity of the kind)
     * @return array{0:list<array<string,mixed>>,1:list<array<string,mixed>>,2:array<string,int>}
     */
    private function inspectCustom(array $batch, array $existing, array $live, array $stored = [],
        array $entities = []): array {
        $finance = $this->createStub(\OCA\LibreFinance\PublicAPI\FinanceApi::class);
        $finance->method('importCustomFieldDefinitions')->willReturn($live);
        $finance->method('importCustomFieldValues')->willReturn($stored);
        $finance->method('importCustomFieldEntities')->willReturnCallback(
            static fn(int $s, string $m, string $k, array $ids = []): array => $ids === []
                ? ($entities[0] ?? false ? [0 => true] : [])
                : array_intersect_key($entities, array_flip($ids)));
        $service = (new ReflectionClass(ImportService::class))->newInstanceWithoutConstructor();
        $property = new \ReflectionProperty(ImportService::class, 'finance');
        $property->setValue($service, $finance);
        $existing += ['contact' => [], 'item' => [], 'bill' => [], 'salesInvoice' => [],
            'customField' => [], 'customValue' => []];
        $issues = [];
        $records = [];
        $counts = ['new' => 0, 'unchanged' => 0, 'conflict' => 0];
        $method = new \ReflectionMethod(ImportService::class, 'inspectCustomFields');
        $method->invokeArgs($service, [1, $batch, $existing, &$issues, &$records, &$counts]);
        return [$issues, $records, $counts];
    }

    /** @return array<string,mixed> */
    private static function liveDefinition(array $over = []): array {
        return [...['id' => 7, 'key' => 'region', 'type' => 'select', 'required' => false,
            'active' => true, 'options' => ['north', 'south']], ...$over];
    }

    public function testMappedDefinitionIsUnchangedOnlyWhileTheExactLiveDefinitionMatches(): void {
        $row = self::definition();
        $existing = ['customField' => ['def-1' => ['target_id' => 7,
            'payload_hash' => $this->call('rowHash', $row)]]];
        $batch = ['customFieldDefinitions' => [$row], 'customFieldValues' => []];
        [$issues, , $counts] = $this->inspectCustom($batch, $existing, [self::liveDefinition()]);
        self::assertSame([], $issues);
        self::assertSame(1, $counts['unchanged']);
        foreach ([['active' => false], ['type' => 'text', 'options' => []], ['required' => true],
            ['options' => ['north']], ['key' => 'other']] as $drift) {
            [$issues, , $counts] = $this->inspectCustom($batch, $existing,
                [self::liveDefinition($drift)]);
            self::assertSame([['kind' => 'customField', 'sourceId' => 'def-1',
                'reason' => 'custom_field_definition_drifted']], $issues, json_encode($drift));
            self::assertSame(1, $counts['conflict']);
        }
        // The mapped target is gone and only a different definition with the key remains.
        [$issues] = $this->inspectCustom($batch, $existing, [self::liveDefinition(['id' => 8])]);
        self::assertSame('custom_field_definition_drifted', $issues[0]['reason']);
    }

    public function testMappedValueIsUnchangedOnlyWhileTheLiveTypedValueIsIdentical(): void {
        $definition = self::definition();
        $value = self::customValue();
        $existing = [
            'contact' => ['c1' => ['target_id' => 5]],
            'customField' => ['def-1' => ['target_id' => 7, 'payload_hash' => $this->call('rowHash', $definition)]],
            'customValue' => ['val-1' => ['target_id' => 9, 'payload_hash' => $this->call('rowHash', $value)]],
        ];
        $batch = ['customFieldDefinitions' => [$definition], 'customFieldValues' => [$value]];
        $run = fn(array $stored, array $live): array => $this->inspectCustom($batch, $existing,
            [$live], $stored, [5 => true]);
        [$issues, , $counts] = $run([5 => ['7' => 'north']], self::liveDefinition());
        self::assertSame([], $issues);
        self::assertSame(2, $counts['unchanged']);
        foreach (['changed' => [5 => ['7' => 'south']], 'cleared' => [], 'null' => [5 => ['7' => null]]] as $name => $stored) {
            [$issues, , $counts] = $run($stored, self::liveDefinition());
            self::assertSame([['kind' => 'customValue', 'sourceId' => 'val-1',
                'reason' => 'custom_field_value_drifted']], $issues, $name);
            self::assertSame(1, $counts['conflict']);
        }
        // A deactivated definition reports on both the definition and its value.
        [$issues] = $run([5 => ['7' => 'north']], self::liveDefinition(['active' => false]));
        self::assertSame(['custom_field_definition_drifted', 'custom_field_definition_inactive'],
            array_column($issues, 'reason'));
    }

    public function testRequiredDefinitionIsRefusedWithSameKindNewEntityEvenInEmptyWorkspace(): void {
        $required = self::definition(['sourceId' => 'def-r', 'key' => 'must', 'type' => 'text',
            'required' => true, 'options' => []]);
        $contact = ['sourceId' => 'c1'];
        // Same-kind new entity in the same batch: refused although nothing exists yet.
        [$issues, , $counts] = $this->inspectCustom(
            ['customFieldDefinitions' => [$required], 'customFieldValues' => [], 'contacts' => [$contact]],
            [], []);
        self::assertSame([['kind' => 'customField', 'sourceId' => 'def-r',
            'reason' => 'required_custom_field_existing_entities']], $issues);
        self::assertSame(1, $counts['conflict']);
        // Controls: definition-only in an empty workspace and other-kind entities succeed.
        [$issues, , $counts] = $this->inspectCustom(
            ['customFieldDefinitions' => [$required], 'customFieldValues' => []], [], []);
        self::assertSame([], $issues);
        self::assertSame(1, $counts['new']);
        [$issues] = $this->inspectCustom(['customFieldDefinitions' => [$required],
            'customFieldValues' => [], 'items' => [['sourceId' => 'i1']]], [], []);
        self::assertSame([], $issues);
        // An already-populated workspace is still refused.
        [$issues] = $this->inspectCustom(['customFieldDefinitions' => [$required],
            'customFieldValues' => []], [], [], [], [0 => true]);
        self::assertSame('required_custom_field_existing_entities', $issues[0]['reason']);
    }

    /** @return string Wire JSON of a one-contact synthetic neutral bundle. */
    private static function neutralBundle(bool $withLayout): string {
        $wire = static fn(mixed $v): string => json_encode($v, JSON_THROW_ON_ERROR
            | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
        $fields = ['name' => 'Synthetic customer', 'contact_kind' => 'customer'];
        if ($withLayout) {
            $fields = ['layout' => 'librefinance.neutral.contact.v1'] + $fields;
        }
        $chunk = $wire(['format' => 'librefinance.interchange.chunk.v1', 'id' => 'c-0', 'workspaceId' => 'A',
            'resource' => 'contacts', 'records' => [['id' => 'c1', 'version' => '1', 'kind' => 'master_data',
                'state' => 'active', 'createdAt' => null, 'updatedAt' => null, 'money' => [],
                'references' => [], 'artifacts' => [], 'fields' => (object)$fields]]]);
        $manifest = $wire(['format' => 'librefinance.interchange.v1',
            'source' => ['system' => 'synthetic', 'instanceId' => 'svc-example', 'version' => '1'],
            'snapshotId' => 's1', 'cutoff' => '2025-02-01T00:00:00Z',
            'workspaces' => [['id' => 'A', 'resources' => [['resource' => 'contacts', 'status' => 'complete', 'count' => 1]]]],
            'chunks' => [['id' => 'c-0', 'workspaceId' => 'A', 'resource' => 'contacts', 'count' => 1,
                'bytes' => strlen($chunk), 'sha256' => hash('sha256', $chunk)]], 'artifacts' => []]);
        return $wire(['manifest' => $manifest, 'chunks' => ['c-0' => $chunk]]);
    }

    public function testInterchangeRecordsQualifiesOnlyLayoutConformantRecords(): void {
        $ok = $this->call('interchangeRecords', self::neutralBundle(true), 50, 0);
        self::assertSame('complete', $ok['status']);
        self::assertFalse($ok['applyAuthorized']);
        self::assertTrue($ok['records']['items'][0]['qualified']);
        self::assertSame('Synthetic customer', $ok['records']['items'][0]['values']['name']);
        $legacy = $this->call('interchangeRecords', self::neutralBundle(false), 50, 0);
        self::assertSame('complete', $legacy['status']);
        self::assertFalse($legacy['records']['items'][0]['qualified']);
        self::assertSame(['layout_missing'], $legacy['records']['items'][0]['reasons']);
    }

    public function testInterchangeRecordsRejectsBadLimitsAndBundles(): void {
        foreach ([[self::neutralBundle(true), 0, 0], [self::neutralBundle(true), 101, 0],
            [self::neutralBundle(true), 10, -1], ['', 10, 0], ['{"x":1}', 10, 0], ['[]', 10, 0]] as [$json, $limit, $offset]) {
            try {
                $this->call('interchangeRecords', $json, $limit, $offset);
                self::fail('Expected rejection');
            } catch (DomainException $e) {
                self::assertContains($e->getMessage(), ['invalid_import_limits', 'invalid_import_bundle']);
            }
        }
    }

    public function testNeutralEvidenceBindingIsOptionalAndMustBeAFullSha256(): void {
        $method = new \ReflectionMethod(ImportService::class, 'validateBinding');
        $method->invoke(null, '');
        $method->invoke(null, str_repeat('a', 64));
        foreach ([str_repeat('A', 64), str_repeat('a', 63), str_repeat('a', 65), 'not-a-hash', ' '] as $bad) {
            try {
                $method->invoke(null, $bad);
                self::fail('Expected rejection of a malformed evidence binding');
            } catch (DomainException $e) {
                self::assertSame('invalid_import_plan_binding', $e->getMessage());
            }
        }
    }

    /** @return array<string,mixed> */
    private function parseContacts(array $contacts): array {
        return $this->call('parse', json_encode(['format' => 'librefinance.normalized.v1',
            'source' => ['system' => 'generic', 'companyId' => 'synthetic'],
            'contacts' => $contacts, 'categories' => []], JSON_THROW_ON_ERROR));
    }

    private static function contactRow(array $over = []): array {
        return [...['sourceId' => 'c-1', 'name' => 'Synthetic contact', 'kind' => 'customer'], ...$over];
    }

    public function testContactProfileIsNormalizedAndLegacyRowsKeepTheirShape(): void {
        $legacy = $this->parseContacts([self::contactRow()])['contacts'][0];
        self::assertArrayNotHasKey('profile', $legacy);
        self::assertSame(['sourceId', 'name', 'kind', 'email', 'taxId'], array_keys($legacy));
        $row = $this->parseContacts([self::contactRow([
            'contactPerson' => 'Pessoa Sintética', 'billingAddress' => ['postalCode' => '00123-000', 'country' => 'BR'],
            'shippingAddress' => null, 'phone' => null])])['contacts'][0];
        self::assertSame(['contactPerson' => 'Pessoa Sintética',
            'billingAddress' => ['postalCode' => '00123-000', 'country' => 'BR']], $row['profile']);
        self::assertArrayNotHasKey('shippingAddress', $row['profile']);
    }

    public function testInvalidContactProfileIsRejectedWithStableError(): void {
        foreach ([['website' => 'ftp://example.invalid'], ['billingAddress' => ['country' => 'br']],
            ['phone' => 12], ['shippingAddress' => ['bogus' => 'x']], ['billingAddress' => 'Rua']] as $bad) {
            try {
                $this->parseContacts([self::contactRow($bad)]);
                self::fail('Expected rejection');
            } catch (DomainException $e) {
                self::assertSame('invalid_import_contact', $e->getMessage());
            }
        }
    }

    public function testContactBillingAddressStaysOutOfTheReplayHash(): void {
        $address = ['billingAddress' => ['line1' => 'Rua Sintética, 100', 'city' => 'Cidade Exemplo',
            'region' => 'SP', 'postalCode' => '00000-000', 'country' => 'BR']];
        $legacy = $this->parseContacts([self::contactRow()])['contacts'][0];
        $withAddress = $this->parseContacts([self::contactRow($address)])['contacts'][0];
        self::assertSame($address, $withAddress['profile'], 'new imports still carry the address');
        // A contact imported without an address replays unchanged once its source sends one.
        self::assertSame($this->call('rowHash', $legacy), $this->call('rowHash', $withAddress));
        self::assertTrue($this->call('sameRow', $this->call('rowHash', $legacy), $withAddress));
        // Other profile data stays in the hash, with or without the address.
        $person = $this->parseContacts([self::contactRow(['phone' => '+55 11 0000-0000'])])['contacts'][0];
        $personAddress = $this->parseContacts([self::contactRow(['phone' => '+55 11 0000-0000'] + $address)])['contacts'][0];
        self::assertSame($this->call('rowHash', $person), $this->call('rowHash', $personAddress));
        self::assertNotSame($this->call('rowHash', $legacy), $this->call('rowHash', $person));
        $shipping = $this->parseContacts([self::contactRow(['shippingAddress' => ['city' => 'Outra']])])['contacts'][0];
        self::assertNotSame($this->call('rowHash', $legacy), $this->call('rowHash', $shipping));
        // A contact stored with its address under the former hash stays unchanged.
        self::assertTrue($this->call('sameRow', $this->call('storedRowHash', $withAddress), $withAddress));
        // Identity changes are still a changed source record.
        $renamed = $this->parseContacts([self::contactRow(['name' => 'Other name'] + $address)])['contacts'][0];
        self::assertFalse($this->call('sameRow', $this->call('rowHash', $legacy), $renamed));
        self::assertFalse($this->call('sameRow', $this->call('storedRowHash', $withAddress), $renamed));
    }

    public function testBindingIsAnOptionalTrailingHookOfPlanAndApplyOnly(): void {
        // Existing callers (no binding) keep their exact plan hash and behavior.
        foreach (['mappingPlan', 'apply'] as $name) {
            $parameters = (new \ReflectionMethod(ImportService::class, $name))->getParameters();
            $last = end($parameters);
            self::assertSame('binding', $last->getName());
            self::assertTrue($last->isOptional());
            self::assertSame('', $last->getDefaultValue());
        }
        // Staged context (verified instance, tax dependencies) uses dedicated entries.
        foreach (['stagedMappingPlan', 'stagedApply'] as $name) {
            $parameters = (new \ReflectionMethod(ImportService::class, $name))->getParameters();
            $names = array_map(static fn($p) => $p->getName(), $parameters);
            self::assertContains('binding', $names);
            if ($name === 'stagedApply') {
                // Only the staged apply takes the in-transaction hook, after the stage context.
                $hook = array_pop($parameters);
                self::assertSame('beforeCommit', $hook->getName());
                self::assertTrue($hook->isOptional());
                self::assertNull($hook->getDefaultValue());
                array_pop($names);
            }
            self::assertSame('stage', end($names));
        }
    }

    public function testStageRequiresBindingAndVerifiedInstance(): void {
        $this->call('validateStage', str_repeat('a', 64), ['instanceId' => 'inst-1', 'taxDependencies' => []]);
        foreach ([['', ['instanceId' => 'inst-1', 'taxDependencies' => []]],
            [str_repeat('a', 64), ['taxDependencies' => []]],
            [str_repeat('a', 64), ['instanceId' => '', 'taxDependencies' => []]],
            [str_repeat('a', 64), ['instanceId' => 'inst-1']]] as [$binding, $stage]) {
            try {
                $this->call('validateStage', $binding, $stage);
                self::fail('Expected rejection of an unverified stage');
            } catch (DomainException $e) {
                self::assertSame('invalid_import_plan_binding', $e->getMessage());
            }
        }
    }

    public function testRevisionMismatchDetectsChangedRateEvenWhenTotalWouldMatch(): void {
        $mappedHash = $this->call('taxRevisionHashes', [self::tax()])['tax-1'];
        $existing = ['taxRule' => ['tax-1' => ['payload_hash' => $mappedHash]]];
        // Matching captured revision: no mismatch.
        self::assertSame([], $this->call('taxRevisionMismatches', [self::tax()], $existing));
        // A changed rate is a different revision whatever rounding would yield.
        self::assertSame(['tax-1'], $this->call('taxRevisionMismatches',
            [self::tax(['rateBps' => 501])], $existing));
        // An unmapped rule is not a mismatch (it is reviewed as not imported).
        self::assertSame([], $this->call('taxRevisionMismatches', [self::tax()], ['taxRule' => []]));
    }

    public function testBatchTaxOverlapSweepKeepsAmbiguityAndDisjointPeriods(): void {
        $rule = static fn(string $code, ?string $from, ?string $through): array
            => ['code' => $code, 'validFrom' => $from, 'validThrough' => $through];
        // A=[1,10] hides C=[5,6] behind B=[2,3]: all three are ambiguous.
        $flagged = $this->call('overlappingTaxRuleIndexes', [
            $rule('X', '2020-01-01', '2020-01-10'), $rule('X', '2020-01-02', '2020-01-03'),
            $rule('X', '2020-01-05', '2020-01-06')]);
        self::assertSame([0, 1, 2], array_keys($flagged));
        // Valid disjoint periods, another code and an unknown start are not flagged.
        self::assertSame([], $this->call('overlappingTaxRuleIndexes', [
            $rule('X', '2020-01-01', '2020-01-31'), $rule('X', '2020-02-01', null),
            $rule('Y', '2020-01-15', '2020-01-20'), $rule('X', null, null)]));
        // An open-ended revision overlaps any later start of the same code.
        self::assertSame([0, 1], array_keys($this->call('overlappingTaxRuleIndexes', [
            $rule('X', '2020-01-01', null), $rule('X', '2021-01-01', '2021-12-31')])));
    }

    public function testBatchTaxOverlapSweepIsNotQuadratic(): void {
        $rules = [];
        for ($i = 0; $i < 20000; ++$i) {
            $rules[] = ['code' => 'X', 'validFrom' => sprintf('%04d-01-01', 1000 + intdiv($i, 12)),
                'validThrough' => null];
        }
        // Chain of open-ended revisions: only a linear sweep finishes promptly.
        $start = microtime(true);
        $flagged = $this->call('overlappingTaxRuleIndexes', $rules);
        self::assertCount(20000, $flagged);
        self::assertLessThan(5.0, microtime(true) - $start);
    }

    public function testNegativeAdjustmentWithRecordedWithholdingIsRejected(): void {
        $this->expectExceptionMessage('invalid_import_bill');
        $this->call('normalizeBills', [self::bill(['lines' => [['description' => 'Adjustment',
            'quantity' => -1, 'unitPriceMinor' => 100, 'discountMinor' => 0,
            'taxRuleSourceIds' => [], 'recordedWithholdings' => []]]])]);
    }
}
