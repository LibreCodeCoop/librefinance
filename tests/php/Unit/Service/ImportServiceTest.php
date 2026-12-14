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
        self::assertSame(['bill_status_unknown'], $reasons('cancelled', null));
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

    public function testBindingIsAnOptionalTrailingHookOfPlanAndApplyOnly(): void {
        // Existing callers (no binding) keep their exact plan hash and behavior.
        foreach (['mappingPlan', 'apply'] as $name) {
            $parameters = (new \ReflectionMethod(ImportService::class, $name))->getParameters();
            $last = end($parameters);
            self::assertSame('binding', $last->getName());
            self::assertTrue($last->isOptional());
            self::assertSame('', $last->getDefaultValue());
        }
    }
}
