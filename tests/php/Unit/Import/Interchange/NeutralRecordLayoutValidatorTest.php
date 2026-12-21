<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Import\Interchange;

use DomainException;
use OCA\LibreFinance\Import\Interchange\BundleValidator;
use OCA\LibreFinance\Import\Interchange\NeutralRecordLayout;
use OCA\LibreFinance\Import\Interchange\NeutralRecordLayoutValidator;
use PHPUnit\Framework\TestCase;

/**
 * Independent synthetic bundles, written without any converter. Every monetary
 * figure below was calculated by hand, not by the code under test:
 *   bill-1 (BRL, scale 2): line-1 2 x 4000 - 500 = 7500, line-2 1 x 2500 - 0 = 2500,
 *   subtotal 10000, tax 10% = 1000, total 11000, paid 4000.
 *   bill-k (KWD, scale 3): 2 x 1250 = 2500, tax 0, total 2500, paid 0.
 */
final class NeutralRecordLayoutValidatorTest extends TestCase {
    private const OPTION = ['limit' => 100];

    private static function wire(mixed $v): string {
        return json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
    }

    /** @return array<string,mixed> */
    private static function m(string $role, string $minor, string $currency = 'BRL', int $scale = 2): array {
        return ['role' => $role, 'minor' => $minor, 'currency' => $currency, 'scale' => $scale];
    }

    /** @return array<string,mixed> */
    private static function ref(string $w, string $resource, string $id, string $role, string $type = 'reference'): array {
        return ['workspaceId' => $w, 'resource' => $resource, 'id' => $id, 'role' => $role, 'type' => $type];
    }

    /** @return array<string,mixed> */
    private static function rec(string $id, string $kind, string $layout, array $fields,
        array $money = [], array $refs = [], string $state = 'active'): array {
        return ['id' => $id, 'version' => '1', 'kind' => $kind, 'state' => $state,
            'createdAt' => '2025-01-01T00:00:00Z', 'updatedAt' => '2025-01-02T00:00:00Z',
            'money' => $money, 'references' => $refs, 'artifacts' => [],
            'fields' => (object)(['layout' => $layout] + $fields)];
    }

    /** @return array<string,array<string,list<array<string,mixed>>>> */
    private static function resources(): array {
        $contact = static fn(string $id, string $name): array => self::rec($id, 'master_data',
            'librefinance.neutral.contact.v1', ['name' => $name, 'contact_kind' => 'vendor']);
        $bill = static fn(string $w, string $id, string $number, string $cur, int $scale, array $amounts): array =>
            self::rec($id, 'commercial_document', 'librefinance.neutral.bill.v1',
                ['number' => $number, 'issue_on' => '2024-03-01', 'due_on' => '2024-03-31',
                    'status' => 'partial', 'country' => 'BR'],
                array_map(static fn(string $role, string $minor): array => self::m($role, $minor, $cur, $scale),
                    array_keys($amounts), array_values($amounts)),
                [self::ref($w, 'contacts', 'sup-1', 'supplier')]);
        $line = static fn(string $w, string $id, string $bill, string $qty, string $unit, string $discount,
            string $cur, int $scale, array $tax): array => self::rec($id, 'commercial_document',
            'librefinance.neutral.bill_line.v1',
            ['description' => 'Synthetic line ' . $id, 'quantity' => $qty, 'tax_evidence' => $tax === [] ? 'none' : 'rules'],
            [self::m('unit_price', $unit, $cur, $scale), self::m('discount', $discount, $cur, $scale)],
            array_merge([self::ref($w, 'bills', $bill, 'bill', 'parent')],
                array_map(static fn(string $t): array => self::ref($w, 'tax_rules', $t, 'tax_rule'), $tax)));
        return [
            'A' => [
                'contacts' => [$contact('sup-1', 'Synthetic supplier A')],
                'tax_rules' => [self::rec('iss', 'master_data', 'librefinance.neutral.tax_rule.v1', [
                    'code' => 'ISS-SP', 'label' => 'Synthetic ISS', 'country' => 'BR', 'region' => 'SP',
                    'tax_kind' => 'sales', 'rate_bps' => 1000, 'inclusive' => false,
                    'valid_from' => '2020-01-01', 'source_ref' => 'synthetic-evidence-1'])],
                'bills' => [$bill('A', 'bill-1', 'B-1', 'BRL', 2,
                    ['total' => '11000', 'subtotal' => '10000', 'tax' => '1000', 'paid' => '4000'])],
                'bill_lines' => [
                    $line('A', 'line-1', 'bill-1', '2', '4000', '500', 'BRL', 2, ['iss']),
                    $line('A', 'line-2', 'bill-1', '1', '2500', '0', 'BRL', 2, ['iss']),
                ],
            ],
            'B' => [
                'contacts' => [$contact('sup-1', 'Synthetic supplier B')],
                'bills' => [$bill('B', 'bill-k', 'K-1', 'KWD', 3,
                    ['total' => '2500', 'subtotal' => '2500', 'tax' => '0', 'paid' => '0'])],
                'bill_lines' => [$line('B', 'line-k', 'bill-k', '2', '1250', '0', 'KWD', 3, [])],
            ],
        ];
    }

    /**
     * @param array<string,array<string,list<array<string,mixed>>>> $resources
     * @return array{0:string,1:array<string,string>}
     */
    private static function bundle(array $resources, int $perChunk = 250): array {
        $manifest = ['format' => BundleValidator::FORMAT,
            'source' => ['system' => 'synthetic', 'instanceId' => 'layout-example', 'version' => '1'],
            'snapshotId' => 'snapshot-1', 'cutoff' => '2025-02-01T00:00:00Z',
            'workspaces' => [], 'chunks' => [], 'artifacts' => []];
        $chunks = [];
        foreach ($resources as $w => $byResource) {
            $declared = [];
            foreach ($byResource as $name => $records) {
                $declared[] = ['resource' => $name, 'status' => 'complete', 'count' => count($records)];
                foreach (array_chunk($records, $perChunk) as $part) {
                    $id = 'c-' . count($chunks);
                    $chunks[$id] = self::wire(['format' => BundleValidator::CHUNK_FORMAT, 'id' => $id,
                        'workspaceId' => $w, 'resource' => $name, 'records' => $part]);
                    $manifest['chunks'][] = ['id' => $id, 'workspaceId' => $w, 'resource' => $name,
                        'count' => count($part), 'bytes' => strlen($chunks[$id]), 'sha256' => hash('sha256', $chunks[$id])];
                }
            }
            $manifest['workspaces'][] = ['id' => $w, 'resources' => $declared];
        }
        return [self::wire($manifest), $chunks];
    }

    /** @return array<string,mixed> */
    private static function go(array $resources, int $perChunk = 250, ?array $drop = null): array {
        [$manifest, $chunks] = self::bundle($resources, $perChunk);
        if ($drop !== null) {
            foreach (json_decode($manifest, true)['chunks'] as $d) {
                if ($d['workspaceId'] === $drop[0] && $d['resource'] === $drop[1]) unset($chunks[$d['id']]);
            }
        }
        return (new BundleValidator())->inspect($manifest, $chunks, [], null, null, self::OPTION);
    }

    /** @return array<string,mixed> */
    private static function item(array $result, string $key): array {
        foreach ($result['records']['items'] as $item) {
            if ($item['key'] === $key) return $item;
        }
        self::fail('missing item ' . $key);
    }

    public function testCatalogAndBillsQualifyWithExactIndependentlyCalculatedMoney(): void {
        $result = self::go(self::resources());
        self::assertSame('complete', $result['status']);
        self::assertSame(8, $result['records']['total']);
        self::assertSame(8, $result['records']['qualifiedRecords']);
        self::assertSame(0, $result['records']['unqualifiedRecords']);
        self::assertFalse($result['records']['applyAuthorized']);
        self::assertFalse($result['records']['sourceAttested']);
        $bill = self::item($result, 'A/bills/bill-1');
        self::assertSame(2, $bill['values']['lineCount']);
        $money = array_column($bill['values']['money'], 'minor', 'role');
        self::assertSame(['paid' => '4000', 'subtotal' => '10000', 'tax' => '1000', 'total' => '11000'], $money);
        $lines = self::item($result, 'A/bill_lines/line-1')['values']['money'];
        self::assertSame(7500, 2 * (int)$lines[1]['minor'] - (int)$lines[0]['minor']);
        self::assertSame('10000', (string)(7500 + 2500));
        $kwd = self::item($result, 'B/bills/bill-k');
        self::assertTrue($kwd['qualified']);
        self::assertSame(3, $kwd['values']['money'][0]['scale']);
        self::assertSame('KWD', $kwd['values']['money'][0]['currency']);
        self::assertSame('B/contacts/sup-1', self::item($result, 'B/contacts/sup-1')['key']);
        self::assertStringNotContainsString('artifacts', self::wire($result['records']['items']));
    }

    public function testContactProfileFieldsQualifyOnlyWhenWellFormedAndStayOptional(): void {
        $contact = static fn(string $id, array $extra): array => self::rec($id, 'master_data',
            'librefinance.neutral.contact.v1', ['name' => 'Synthetic ' . $id, 'contact_kind' => 'customer'] + $extra);
        $result = self::go(['A' => ['contacts' => [
            $contact('full', ['contact_person' => 'Pessoa Sintética', 'phone' => '+55 21 0000-0000',
                'website' => 'https://example.invalid', 'billing_line1' => 'Rua Exemplo', 'billing_postal_code' => '00123-000',
                'billing_country' => 'BR', 'shipping_city' => 'Lisboa', 'shipping_country' => 'PT']),
            $contact('legacy', []),
            $contact('lower-country', ['billing_country' => 'br']),
            $contact('long-phone', ['phone' => str_repeat('1', 61)]),
            $contact('padded', ['contact_person' => ' padded ']),
            $contact('control', ['shipping_line1' => "a\nb"]),
            $contact('typed', ['billing_city' => 12]),
        ]]]);
        self::assertTrue(self::item($result, 'A/contacts/full')['qualified']);
        self::assertSame('PT', self::item($result, 'A/contacts/full')['values']['shipping_country']);
        self::assertTrue(self::item($result, 'A/contacts/legacy')['qualified']);
        foreach (['lower-country', 'long-phone', 'padded', 'control', 'typed'] as $id) {
            self::assertFalse(self::item($result, 'A/contacts/' . $id)['qualified'], $id);
        }
    }

    public function testDefaultInspectIsUnchangedByTheOption(): void {
        [$manifest, $chunks] = self::bundle(self::resources());
        $validator = new BundleValidator();
        $default = $validator->inspect($manifest, $chunks);
        self::assertArrayNotHasKey('records', $default);
        $with = $validator->inspect($manifest, $chunks, [], null, null, self::OPTION);
        unset($with['records']);
        self::assertSame($default, $with);
    }

    public function testResultsDoNotDependOnChunkRepartition(): void {
        $whole = self::go(self::resources(), 250);
        $split = self::go(self::resources(), 1);
        self::assertGreaterThan(count(self::bundle(self::resources(), 250)[1]), count(self::bundle(self::resources(), 1)[1]));
        self::assertSame($whole['records'], $split['records']);
        self::assertSame($whole['recordIndex'], $split['recordIndex']);
    }

    public function testIncompleteQuantityTaxStatusAndPaymentEvidenceIsUnqualifiedNotInferred(): void {
        $r = self::resources();
        unset($r['A']['bill_lines'][0]['fields']->quantity);
        unset($r['A']['bill_lines'][1]['fields']->tax_evidence);
        unset($r['A']['bills'][0]['fields']->status);
        $r['A']['bills'][0]['money'] = array_values(array_filter($r['A']['bills'][0]['money'],
            static fn(array $m): bool => $m['role'] !== 'paid'));
        $result = self::go($r);
        self::assertSame(['field_missing:quantity'], self::item($result, 'A/bill_lines/line-1')['reasons']);
        self::assertSame(['field_missing:tax_evidence'], self::item($result, 'A/bill_lines/line-2')['reasons']);
        $bill = self::item($result, 'A/bills/bill-1');
        self::assertSame(['field_missing:status', 'line_unqualified', 'money_missing:paid'], $bill['reasons']);
        self::assertNull($bill['values']);
        self::assertTrue(self::item($result, 'B/bills/bill-k')['qualified']);
        self::assertSame('complete', $result['status']);
    }

    public function testFractionalZeroAndConflictingTaxEvidenceStayUnqualified(): void {
        $r = self::resources();
        $r['A']['bill_lines'][0]['fields']->quantity = '0';
        $r['A']['bill_lines'][1]['fields']->tax_evidence = 'none';
        $result = self::go($r);
        self::assertSame(['field_invalid:quantity'], self::item($result, 'A/bill_lines/line-1')['reasons']);
        self::assertSame(['tax_evidence_conflict'], self::item($result, 'A/bill_lines/line-2')['reasons']);
        $r = self::resources();
        $r['A']['bill_lines'][0]['fields']->quantity = '1.5';
        self::assertTrue(self::item(self::go($r), 'A/bill_lines/line-1')['qualified']);
    }

    public function testWrongCurrencyScaleOrReferenceIsUnqualified(): void {
        $r = self::resources();
        $r['A']['bill_lines'][0]['money'] = [self::m('unit_price', '4000', 'USD'), self::m('discount', '500', 'USD')];
        $r['A']['bill_lines'][1]['money'] = [self::m('unit_price', '2500', 'BRL', 3), self::m('discount', '0', 'BRL', 3)];
        $r['A']['bills'][0]['references'] = [self::ref('A', 'tax_rules', 'iss', 'supplier')];
        $result = self::go($r);
        self::assertSame(['currency_mismatch_parent'], self::item($result, 'A/bill_lines/line-1')['reasons']);
        self::assertSame(['currency_mismatch_parent', 'currency_scale_mismatch'],
            self::item($result, 'A/bill_lines/line-2')['reasons']);
        self::assertSame(['line_unqualified', 'reference_invalid:supplier'],
            self::item($result, 'A/bills/bill-1')['reasons']);
        $r = self::resources();
        $r['A']['bills'][0]['money'][1] = self::m('subtotal', '10000', 'USD');
        self::assertContains('currency_inconsistent', self::item(self::go($r), 'A/bills/bill-1')['reasons']);
    }

    public function testBillSourceEvidenceIsOptionalExactAndBounded(): void {
        // Legacy bills without the evidence fields keep qualifying.
        self::assertTrue(self::item(self::go(self::resources()), 'A/bills/bill-1')['qualified']);
        $r = self::resources();
        $f = $r['A']['bills'][0]['fields'];
        $f->source_number = 'nf-0001/2023';
        $f->notes = '<b>Original</b> "note" & more';
        $f->order_reference = 'PO-7788';
        $f->order_reference_verified = true;
        self::assertTrue(self::item(self::go($r), 'A/bills/bill-1')['qualified']);
        foreach (['source_number' => 81, 'notes' => 10001, 'order_reference' => 81] as $field => $length) {
            $r = self::resources();
            $r['A']['bills'][0]['fields']->{$field} = str_repeat('x', $length);
            self::assertSame(['field_invalid:' . $field], self::item(self::go($r), 'A/bills/bill-1')['reasons']);
        }
        // The original source number is exact evidence, distinct from the native number.
        $r = self::resources();
        $r['A']['bills'][0]['fields']->source_number = ' Nb 30 ';
        $item = self::item(self::go($r), 'A/bills/bill-1');
        self::assertTrue($item['qualified']);
        self::assertSame(' Nb 30 ', $item['values']['source_number']);
        // Notes keep several lines and tabs exactly, up to 10000 characters; other controls are refused.
        $r['A']['bills'][0]['fields']->notes = "Cooperado: A, CPF: 1, Valor: R$ 1,00\n\tsecond line\n";
        $item = self::item(self::go($r), 'A/bills/bill-1');
        self::assertTrue($item['qualified']);
        self::assertSame("Cooperado: A, CPF: 1, Valor: R$ 1,00\n\tsecond line\n", $item['values']['notes']);
        $r['A']['bills'][0]['fields']->notes = str_repeat('x', 10000);
        self::assertTrue(self::item(self::go($r), 'A/bills/bill-1')['qualified']);
        foreach (["line\r\nbreak", "a\x00b", "\n\n"] as $invalid) {
            $r['A']['bills'][0]['fields']->notes = $invalid;
            self::assertSame(['field_invalid:notes'], self::item(self::go($r), 'A/bills/bill-1')['reasons']);
        }
        foreach (["\0bad", '   '] as $invalid) {
            $r = self::resources();
            $r['A']['bills'][0]['fields']->source_number = $invalid;
            self::assertSame(['field_invalid:source_number'], self::item(self::go($r), 'A/bills/bill-1')['reasons']);
        }
        $r = self::resources();
        $r['A']['bills'][0]['fields']->number = ' NB 30 ';
        self::assertSame(['field_invalid:number'], self::item(self::go($r), 'A/bills/bill-1')['reasons']);
        // A verification mark without an order reference is contradictory.
        $r = self::resources();
        $r['A']['bills'][0]['fields']->order_reference_verified = true;
        self::assertSame(['field_invalid:order_reference_verified'],
            self::item(self::go($r), 'A/bills/bill-1')['reasons']);
        // An explicit false without a reference qualifies (control).
        $r = self::resources();
        $r['A']['bills'][0]['fields']->order_reference_verified = false;
        self::assertTrue(self::item(self::go($r), 'A/bills/bill-1')['qualified']);
    }

    public function testInvoiceLayoutAcceptsTheSameSourceEvidenceFields(): void {
        $fields = NeutralRecordLayout::all()['invoices']['fields'];
        foreach (['source_number', 'notes', 'order_reference', 'order_reference_verified'] as $name) {
            self::assertArrayHasKey($name, $fields);
            self::assertFalse($fields[$name]['required']);
            self::assertArrayHasKey($name, NeutralRecordLayout::all()['bills']['fields']);
        }
    }

    public function testInclusiveWithholdingTaxRuleIsUnqualified(): void {
        $r = self::resources();
        $r['A']['tax_rules'][0]['fields']->tax_kind = 'withholding';
        $r['A']['tax_rules'][0]['fields']->inclusive = true;
        self::assertSame(['field_invalid:inclusive'], self::item(self::go($r), 'A/tax_rules/iss')['reasons']);
        $r['A']['tax_rules'][0]['fields']->inclusive = false;
        self::assertTrue(self::item(self::go($r), 'A/tax_rules/iss')['qualified']);
    }

    public function testLegacyUnsupportedAndUnknownLayoutsAreTransportOnly(): void {
        $r = self::resources();
        unset($r['A']['contacts'][0]['fields']->layout);
        $r['A']['bill_lines'][1]['fields']->layout = 'librefinance.neutral.bill_line.v2';
        // The original unsupported-resource journey, on a resource that is still unsupported
        // (invoices gained a layout in issue #400, so they follow the contact path below).
        $r['B']['taxes'] = [self::rec('inv-1', 'commercial_document', 'x', ['note' => 'synthetic'])];
        $r['B']['invoices'] = [self::rec('inv-2', 'commercial_document', 'x', ['note' => 'synthetic'])];
        $result = self::go($r);
        self::assertSame('complete', $result['status']);
        self::assertSame(['layout_missing'], self::item($result, 'A/contacts/sup-1')['reasons']);
        self::assertSame(['layout_version_unsupported'], self::item($result, 'A/bill_lines/line-2')['reasons']);
        self::assertSame(['layout_unsupported_resource'], self::item($result, 'B/taxes/inv-1')['reasons']);
        self::assertSame([['workspaceId' => 'B', 'resource' => 'taxes', 'records' => 1]],
            $result['records']['diagnostics']['unsupportedLayouts']);
        self::assertSame('librefinance.neutral.contact.v1', self::item($result, 'A/contacts/sup-1')['layout']);
        self::assertNull(self::item($result, 'B/taxes/inv-1')['layout']);
        // A legacy invoice that does not carry the current layout is transport only: never qualified.
        self::assertFalse(self::item($result, 'B/invoices/inv-2')['qualified']);
        self::assertContains('layout_version_unsupported', self::item($result, 'B/invoices/inv-2')['reasons']);
        self::assertSame('librefinance.neutral.invoice.v1', self::item($result, 'B/invoices/inv-2')['layout']);
    }

    public function testEnvelopeKindMustMatchTheLayoutKind(): void {
        $r = self::resources();
        $r['B']['contacts'][0]['kind'] = 'accounting_entry';
        $result = self::go($r);
        self::assertSame('complete', $result['status']);
        $wrong = self::item($result, 'B/contacts/sup-1');
        self::assertFalse($wrong['qualified']);
        self::assertSame(['kind_mismatch'], $wrong['reasons']);
        self::assertNull($wrong['values']);
        self::assertTrue(self::item($result, 'A/contacts/sup-1')['qualified']);
        self::assertTrue(self::item($result, 'A/bills/bill-1')['qualified']);
    }

    public function testMissingChunksAndUnavailableCollectionsAreReportedDeterministically(): void {
        $result = self::go(self::resources(), 1, ['A', 'contacts']);
        self::assertSame('incomplete', $result['status']);
        self::assertSame([], $result['recordIndex']);
        self::assertSame([['workspaceId' => 'A', 'resource' => 'contacts', 'status' => 'chunks_missing']],
            $result['records']['diagnostics']['unavailableCollections']);
        self::assertSame([['key' => 'A/bills/bill-1', 'role' => 'supplier', 'target' => 'A/contacts/sup-1',
            'reason' => 'target_unavailable']], $result['records']['diagnostics']['unresolvedRelations']);
        self::assertContains('relation_unavailable:supplier', self::item($result, 'A/bills/bill-1')['reasons']);
        self::assertFalse(self::item($result, 'A/bills/bill-1')['qualified']);
        $lines = self::go(self::resources(), 250, ['A', 'bill_lines']);
        self::assertSame(['lines_unavailable'], self::item($lines, 'A/bills/bill-1')['reasons']);
        self::assertSame($lines['records'], self::go(self::resources(), 1, ['A', 'bill_lines'])['records']);
    }

    public function testSourceIdentifiersLongerThanTheImporterLimitAreUnqualified(): void {
        foreach ([1, 250] as $perChunk) {
            foreach ([80, 81] as $length) {
                $bill = 'b' . str_repeat('x', $length - 1);
                $supplier = 's' . str_repeat('y', $length - 1);
                $json = str_replace(['"bill-1"', '"sup-1"'], ['"' . $bill . '"', '"' . $supplier . '"'],
                    self::wire(self::resources()));
                $result = self::go(json_decode($json, true, 32, JSON_THROW_ON_ERROR), $perChunk);
                $b = self::item($result, 'A/bills/' . $bill);
                $s = self::item($result, 'A/contacts/' . $supplier);
                $line = self::item($result, 'A/bill_lines/line-1');
                if ($length === 80) {
                    self::assertTrue($b['qualified'], 'bill at 80 characters');
                    self::assertTrue($s['qualified']);
                    self::assertTrue($line['qualified']);
                } else {
                    self::assertSame(['field_invalid:id', 'line_unqualified', 'reference_invalid:supplier'], $b['reasons']);
                    self::assertSame(['field_invalid:id'], $s['reasons']);
                    self::assertSame(['reference_invalid:bill'], $line['reasons']);
                }
            }
        }
    }

    public function testCorruptChunkKeepsTheExistingErrorBehavior(): void {
        [$manifest, $chunks] = self::bundle(self::resources());
        $chunks['c-0'] = str_replace('Synthetic supplier A', 'Synthetic supplier X', $chunks['c-0']);
        foreach ([null, self::OPTION] as $option) {
            try {
                (new BundleValidator())->inspect($manifest, $chunks, [], null, null, $option);
                self::fail('corrupt chunk accepted');
            } catch (DomainException $e) {
                self::assertSame('interchange_content_integrity', $e->getMessage());
            }
        }
    }

    public function testOptionIsBoundedAndPaged(): void {
        [$manifest, $chunks] = self::bundle(self::resources());
        $v = new BundleValidator();
        $page = $v->inspect($manifest, $chunks, [], null, null, ['limit' => 4, 'offset' => 2])['records'];
        self::assertCount(4, $page['items']);
        self::assertSame(6, $page['nextOffset']);
        self::assertSame(8, $page['total']);
        $last = $v->inspect($manifest, $chunks, [], null, null, ['limit' => 4, 'offset' => 6])['records'];
        self::assertNull($last['nextOffset']);
        self::assertCount(2, $last['items']);
        foreach ([['limit' => 0], ['limit' => 101], ['offset' => -1], ['other' => 1]] as $bad) {
            try {
                $v->inspect($manifest, $chunks, [], null, null, $bad);
                self::fail('invalid option accepted');
            } catch (DomainException $e) {
                self::assertSame('invalid_interchange_records_option', $e->getMessage());
            }
        }
    }

    public function testLayoutDefinitionsAreVersionedAndUnsupportedResourcesAreExplicit(): void {
        $ids = array_column(NeutralRecordLayout::all(), 'id');
        self::assertSame(count($ids), count(array_unique($ids)));
        foreach ($ids as $id) self::assertMatchesRegularExpression('/^librefinance\.neutral\.[a-z_]+\.v1$/D', $id);
        // Original layouts keep their position; issue #400 only appends the invoice layouts.
        self::assertSame(['accounts', 'contacts', 'categories', 'items', 'tax_rules', 'bills', 'bill_lines'],
            array_slice(NeutralRecordLayout::resources(), 0, 7));
        // Issue #401 appends the financial-effect layouts, so the original "everything after the
        // seven master/bill layouts" check is applied to the resources without those effect layouts.
        // The optional derived historical_payments resource sits between payments and reconciliations.
        $effects = ['movements', 'transfer_legs', 'settlements', 'payments', 'historical_payments', 'reconciliations'];
        $withoutEffects = array_values(array_diff(NeutralRecordLayout::resources(), $effects));
        self::assertSame(['invoices', 'invoice_lines'], array_slice($withoutEffects, 7));
        self::assertSame($effects, array_slice(NeutralRecordLayout::resources(), 9));
        // Issue #443: the attachment relationship layout is defined and qualified, but listed apart.
        self::assertSame(['attachments'], NeutralRecordLayout::relationships());
        self::assertNotContains('attachments', NeutralRecordLayout::resources());
        self::assertSame('librefinance.neutral.attachment.v1', NeutralRecordLayout::forResource('attachments')['id']);
        self::assertSame([], array_intersect(NeutralRecordLayout::UNSUPPORTED, NeutralRecordLayout::resources()));
        // Issue #442: the optional custom-field layouts are listed apart and appended after everything else.
        $custom = ['custom_field_definitions', 'custom_field_values'];
        self::assertSame($custom, NeutralRecordLayout::CUSTOM_FIELD_RESOURCES);
        self::assertSame([], array_intersect($custom, NeutralRecordLayout::resources()));
        $coreCount = count(NeutralRecordLayout::resources());
        self::assertSame(15, $coreCount);
        self::assertSame($custom, array_slice(NeutralRecordLayout::allResources(), $coreCount));
        self::assertSame(NeutralRecordLayout::resources(), array_slice(NeutralRecordLayout::allResources(), 0, $coreCount));
        self::assertSame([], array_intersect(NeutralRecordLayout::UNSUPPORTED, $custom));
        // invoices/invoice_lines left UNSUPPORTED on purpose (issue #400); every other listed resource stays unsupported.
        self::assertNotContains('invoices', NeutralRecordLayout::UNSUPPORTED);
        self::assertNotContains('invoice_lines', NeutralRecordLayout::UNSUPPORTED);
        self::assertNull(NeutralRecordLayout::forResource('taxes'));
        self::assertNull(NeutralRecordLayout::forResource('transfers'));
        self::assertSame('librefinance.neutral.invoice.v1', NeutralRecordLayout::forResource('invoices')['id']);
    }

    public function testCustomFieldLayoutsQualifyExactValuesAndRejectInexactOnes(): void {
        $definition = static fn(array $fields): array => self::rec('cf-1', 'master_data',
            'librefinance.neutral.custom_field_definition.v1', $fields);
        $value = static fn(array $fields): array => self::rec('cv-1', 'master_data',
            'librefinance.neutral.custom_field_value.v1', $fields);
        $good = ['key' => 'region_code', 'label' => 'Region', 'field_type' => 'select',
            'entity_kind' => 'contact', 'required' => false, 'options' => ['north', 'south']];
        $goodValue = ['entity_kind' => 'contact', 'entity_id' => 'sup-1',
            'definition_key' => 'region_code', 'value' => 'north'];
        $base = self::resources();
        $run = function (array $definitionFields, array $valueFields) use ($definition, $value, $base): array {
            $base['A']['custom_field_definitions'] = [$definition($definitionFields)];
            $base['A']['custom_field_values'] = [$value($valueFields)];
            return self::go($base);
        };
        $ok = $run($good, $goodValue);
        self::assertTrue(self::item($ok, 'A/custom_field_definitions/cf-1')['qualified']);
        self::assertTrue(self::item($ok, 'A/custom_field_values/cv-1')['qualified']);
        $bad = $run(['options' => ['north', 'north']] + $good, ['value' => ' padded '] + $goodValue);
        self::assertSame(['field_invalid:options'], self::item($bad, 'A/custom_field_definitions/cf-1')['reasons']);
        self::assertSame(['field_invalid:value'], self::item($bad, 'A/custom_field_values/cv-1')['reasons']);
        $bad = $run(['key' => 'Region'] + $good, ['entity_id' => 'bad id'] + $goodValue);
        self::assertSame(['field_invalid:key'], self::item($bad, 'A/custom_field_definitions/cf-1')['reasons']);
        self::assertSame(['field_invalid:entity_id'], self::item($bad, 'A/custom_field_values/cv-1')['reasons']);
        $missing = $good;
        unset($missing['required']);
        self::assertSame(['field_missing:required'],
            self::item($run($missing, $goodValue), 'A/custom_field_definitions/cf-1')['reasons']);
    }

    public function testCustomFieldDefinitionExplicitEmptyOptionsQualifyLikeOmittedOptions(): void {
        $definition = static fn(array $fields): array => self::rec('cf-1', 'master_data',
            'librefinance.neutral.custom_field_definition.v1', $fields);
        $text = ['key' => 'note_code', 'label' => 'Note', 'field_type' => 'text',
            'entity_kind' => 'contact', 'required' => false];
        $run = function (array $fields) use ($definition): array {
            $base = self::resources();
            $base['A']['custom_field_definitions'] = [$definition($fields)];
            return self::go($base);
        };
        $omitted = self::item($run($text), 'A/custom_field_definitions/cf-1');
        $explicit = self::item($run($text + ['options' => []]), 'A/custom_field_definitions/cf-1');
        self::assertTrue($omitted['qualified']);
        self::assertTrue($explicit['qualified']);
        self::assertSame($omitted['reasons'], $explicit['reasons']);
        // Control: duplicated options are still rejected.
        self::assertSame(['field_invalid:options'], self::item(
            $run($text + ['options' => ['a', 'a']]), 'A/custom_field_definitions/cf-1')['reasons']);
    }

    public function testInvoiceAndInvoiceLineLayoutsQualifyAndRejectInconsistentRecords(): void {
        $rec = static fn(string $id, array $fields, array $money, array $refs): array => [
            'id' => $id, 'version' => 1, 'kind' => 'commercial_document', 'state' => 'active',
            'createdAt' => '2026-01-01T00:00:00Z', 'updatedAt' => '2026-01-01T00:00:00Z',
            'money' => $money, 'references' => $refs, 'artifacts' => [], 'fields' => $fields];
        $m = static fn(string $role, string $minor): array => ['role' => $role, 'minor' => $minor,
            'currency' => 'BRL', 'scale' => 2];
        $ref = static fn(string $res, string $id, string $role, string $type): array => [
            'workspaceId' => 'w', 'resource' => $res, 'id' => $id, 'role' => $role, 'type' => $type];
        $entry = static fn(string $res, array $record): array => ['workspaceId' => 'w', 'resource' => $res,
            'id' => $record['id'], 'version' => 1, 'sha256' => str_repeat('a', 64), 'state' => 'active',
            'record' => $record];
        $contact = $rec('c1', ['layout' => 'librefinance.neutral.contact.v1', 'name' => 'Cliente',
            'contact_kind' => 'customer'], [], []);
        $contact['kind'] = 'master_data';
        $invoice = static fn(array $fields = [], ?array $money = null): array => $rec('i1', $fields + [
            'layout' => 'librefinance.neutral.invoice.v1', 'number' => 'INV-1', 'issue_on' => '2026-01-10',
            'due_on' => '2026-02-10', 'status' => 'partial', 'country' => 'BR'],
            $money ?? [$m('total', '1000'), $m('subtotal', '1000'), $m('tax', '0'), $m('paid', '400')],
            [$ref('contacts', 'c1', 'customer', 'reference')]);
        $line = $rec('l1', ['layout' => 'librefinance.neutral.invoice_line.v1', 'description' => 'Servico',
            'quantity' => '1', 'tax_evidence' => 'none'], [$m('unit_price', '1000'), $m('discount', '0')],
            [$ref('invoices', 'i1', 'invoice', 'parent')]);
        $states = ['w/contacts' => 'complete', 'w/invoices' => 'complete', 'w/invoice_lines' => 'complete'];
        $run = static function (array $inv, array $ln) use ($entry, $contact, $states): array {
            $out = [];
            foreach ((new NeutralRecordLayoutValidator())->qualify([
                'w/contacts/c1' => $entry('contacts', $contact), 'w/invoices/i1' => $entry('invoices', $inv),
                'w/invoice_lines/l1' => $entry('invoice_lines', $ln)], $states, [])['items'] as $item) {
                $out[$item['resource']] = $item;
            }
            return $out;
        };
        $ok = $run($invoice(), $line);
        self::assertTrue($ok['invoices']['qualified'], implode(',', $ok['invoices']['reasons']));
        self::assertTrue($ok['invoice_lines']['qualified']);
        self::assertSame(1, $ok['invoices']['values']['lineCount']);
        // A missing paid evidence is never an inferred zero.
        $missing = $run($invoice(money: [$m('total', '1000'), $m('subtotal', '1000'), $m('tax', '0')]), $line);
        self::assertContains('money_missing:paid', $missing['invoices']['reasons']);
        // A line in another currency than its invoice is unqualified.
        $usd = $line;
        $usd['money'] = [['role' => 'unit_price', 'minor' => '1000', 'currency' => 'USD', 'scale' => 2],
            ['role' => 'discount', 'minor' => '0', 'currency' => 'USD', 'scale' => 2]];
        self::assertContains('currency_mismatch_parent', $run($invoice(), $usd)['invoice_lines']['reasons']);
        // A bill-shaped reference role is rejected on an invoice.
        $wrong = $invoice();
        $wrong['references'][0]['role'] = 'supplier';
        $rejected = $run($wrong, $line)['invoices'];
        self::assertFalse($rejected['qualified']);
        self::assertContains('reference_missing:customer', $rejected['reasons']);
    }

    /**
     * Financial-effect records of workspace A (hand-calculated): bill-1 outstanding is
     * 11000 total - 4000 paid = 7000; payment p1 posted journal 5 of 7000 settles it exactly.
     *
     * @return array<string,list<array<string,mixed>>>
     */
    private static function effectResources(string $settlementAmount = '7000', string $paymentAmount = '7000'): array {
        $acc = static fn(string $id): array => self::rec($id, 'master_data', 'librefinance.neutral.account.v1',
            ['code' => strtoupper($id), 'name' => 'Synthetic ' . $id, 'account_kind' => 'bank', 'enabled' => true,
                'balance_as_of' => '2024-12-31'],
            [self::m('opening_balance', '0'), self::m('current_balance', '0')]);
        $account = static fn(string $id): array => self::ref('A', 'accounts', $id, 'account');
        $leg = static fn(string $id, string $acct, string $other, string $dir): array => self::rec($id, 'bank_evidence',
            'librefinance.neutral.transfer_leg.v1',
            ['origin_id' => $id, 'date' => '2024-04-01', 'direction' => $dir, 'description' => 'Synthetic transfer'],
            [self::m('amount', '1500')],
            [$account($acct), self::ref('A', 'transfer_legs', $other, 'counterpart')]);
        return [
            'accounts' => [$acc('acc-1'), $acc('acc-2')],
            'movements' => [self::rec('mv-1', 'bank_evidence', 'librefinance.neutral.movement.v1',
                ['origin_id' => 'mv-1', 'date' => '2024-04-02', 'direction' => 'out', 'description' => 'Synthetic payment'],
                [self::m('amount', $paymentAmount)], [$account('acc-1')])],
            'transfer_legs' => [$leg('tl-out', 'acc-1', 'tl-in', 'out'), $leg('tl-in', 'acc-2', 'tl-out', 'in')],
            'payments' => [self::rec('p1', 'settlement', 'librefinance.neutral.payment.v1',
                ['origin_id' => 'p1', 'date' => '2024-04-02', 'counteraccount' => 'AP-1', 'posted_journal_id' => 5],
                [self::m('amount', $paymentAmount)], [$account('acc-1')])],
            'settlements' => [self::rec('s1', 'settlement', 'librefinance.neutral.settlement.v1',
                ['origin_id' => 's1', 'date' => '2024-04-02'], [self::m('amount', $settlementAmount)],
                [self::ref('A', 'bills', 'bill-1', 'document'), self::ref('A', 'payments', 'p1', 'payment')])],
            'reconciliations' => [self::rec('r1', 'bank_evidence', 'librefinance.neutral.reconciliation.v1',
                ['origin_id' => 'r1', 'date' => '2024-04-02', 'posted_journal_id' => 5, 'evidence' => 'Statement line 1'],
                [self::m('amount', $paymentAmount)], [self::ref('A', 'movements', 'mv-1', 'movement'),
                    self::ref('A', 'payments', 'p1', 'payment')])],
        ];
    }

    /** @return array<string,mixed> */
    private static function goEffects(array $effects): array {
        $r = self::resources();
        $r['A'] = array_merge($r['A'], $effects);
        return self::go($r);
    }

    /** @param array<string,mixed> $override */
    private static function attachment(string $id, array $override = [], string $subject = 'bill-1',
        string $subjectResource = 'bills'): array {
        return self::rec($id, 'source_only', 'librefinance.neutral.attachment.v1',
            $override + ['origin_id' => $id, 'subject_type' => 'bill', 'role' => 'original',
                'size' => 12, 'sha256' => hash('sha256', 'synthetic-' . $id)],
            [], [self::ref('A', $subjectResource, $subject, 'subject')]);
    }

    public function testAttachmentRelationshipsQualifyOnlyExactSubjectRoleSizeAndHash(): void {
        $layout = NeutralRecordLayout::forResource('attachments');
        self::assertSame('librefinance.neutral.attachment.v1', $layout['id']);
        self::assertSame(\OCA\LibreFinance\Service\EvidenceService::MAX_BYTES, $layout['fields']['size']['max']);
        self::assertSame(0, $layout['fields']['size']['min']);
        $result = self::goEffects(['attachments' => [
            self::attachment('att-1'),
            self::attachment('att-zero', ['size' => 0]),
            self::attachment('att-max', ['size' => \OCA\LibreFinance\Service\EvidenceService::MAX_BYTES]),
            self::attachment('att-big', ['size' => \OCA\LibreFinance\Service\EvidenceService::MAX_BYTES + 1]),
            self::attachment('att-neg', ['size' => -1]),
            self::attachment('att-upper', ['sha256' => strtoupper(hash('sha256', 'x'))]),
            self::attachment('att-short', ['sha256' => 'abc']),
            self::attachment('att-role', ['role' => 'copy']),
            self::attachment('att-origin', ['origin_id' => 'other']),
            self::attachment('att-type', ['subject_type' => 'invoice']),
            self::attachment('att-bad-subject', [], 'sup-1', 'contacts'),
        ]]);
        foreach (['att-1', 'att-zero', 'att-max'] as $id) {
            $item = self::item($result, 'A/attachments/' . $id);
            self::assertTrue($item['qualified'], $id . ' ' . json_encode($item['reasons']));
        }
        self::assertSame('original', self::item($result, 'A/attachments/att-1')['values']['role']);
        $reasons = static fn(string $id): array => self::item($result, 'A/attachments/' . $id)['reasons'];
        self::assertContains('field_invalid:size', $reasons('att-big'));
        self::assertContains('field_invalid:size', $reasons('att-neg'));
        self::assertContains('field_invalid:sha256', $reasons('att-upper'));
        self::assertContains('field_invalid:sha256', $reasons('att-short'));
        self::assertContains('field_invalid:role', $reasons('att-role'));
        self::assertContains('field_invalid:origin_id', $reasons('att-origin'));
        self::assertContains('field_invalid:subject_type', $reasons('att-type'));
        self::assertContains('reference_invalid:subject', $reasons('att-bad-subject'));
    }

    public function testDuplicateAttachmentRelationshipsAreAllRejected(): void {
        $hash = hash('sha256', 'same-bytes');
        $result = self::goEffects(['attachments' => [
            self::attachment('att-a', ['sha256' => $hash]),
            self::attachment('att-b', ['sha256' => $hash]),
            self::attachment('att-c', ['sha256' => $hash, 'role' => 'derivative']),
        ]]);
        self::assertContains('duplicate_attachment', self::item($result, 'A/attachments/att-a')['reasons']);
        self::assertContains('duplicate_attachment', self::item($result, 'A/attachments/att-b')['reasons']);
        self::assertTrue(self::item($result, 'A/attachments/att-c')['qualified']);
    }

    public function testEffectLayoutsQualifyOnlyExactBoundedPairedAndEvidencedRecords(): void {
        $result = self::goEffects(self::effectResources());
        foreach (['accounts/acc-1', 'movements/mv-1', 'transfer_legs/tl-out', 'transfer_legs/tl-in',
            'payments/p1', 'settlements/s1', 'reconciliations/r1'] as $key) {
            $item = self::item($result, 'A/' . $key);
            self::assertTrue($item['qualified'], $key . ' ' . json_encode($item['reasons']));
        }
        self::assertSame(5, self::item($result, 'A/payments/p1')['values']['posted_journal_id']);
    }

    public function testSettlementAboveThePaymentOrDocumentOutstandingIsUnresolved(): void {
        // 7001 exceeds both the bill outstanding (7000) and, being unequal to the payment, the payment.
        $over = self::effectResources('7001', '7001');
        $result = self::goEffects($over);
        $item = self::item($result, 'A/settlements/s1');
        self::assertFalse($item['qualified']);
        self::assertContains('document_overapplied', $item['reasons']);
        $partial = self::goEffects(self::effectResources('6999', '7000'));
        self::assertContains('settlement_payment_amount_conflict',
            self::item($partial, 'A/settlements/s1')['reasons']);
    }

    /**
     * Adds payment p2 (amount 2, journal 6) and settlement s2 of 1 against it and bill-1.
     *
     * @return array<string,list<array<string,mixed>>>
     */
    private static function withConflictingPeer(): array {
        $e = self::effectResources();
        $e['payments'][] = self::rec('p2', 'settlement', 'librefinance.neutral.payment.v1',
            ['origin_id' => 'p2', 'date' => '2024-04-02', 'counteraccount' => 'AP-1', 'posted_journal_id' => 6],
            [self::m('amount', '2')], [self::ref('A', 'accounts', 'acc-1', 'account')]);
        $e['settlements'][] = self::rec('s2', 'settlement', 'librefinance.neutral.settlement.v1',
            ['origin_id' => 's2', 'date' => '2024-04-02'], [self::m('amount', '1')],
            [self::ref('A', 'bills', 'bill-1', 'document'), self::ref('A', 'payments', 'p2', 'payment')]);
        return $e;
    }

    public function testConflictingSettlementDoesNotWithholdAValidPeer(): void {
        $alone = self::goEffects(self::effectResources());
        self::assertTrue(self::item($alone, 'A/settlements/s1')['qualified']);
        $result = self::goEffects(self::withConflictingPeer());
        $valid = self::item($result, 'A/settlements/s1');
        self::assertTrue($valid['qualified'], json_encode($valid['reasons']));
        $bad = self::item($result, 'A/settlements/s2');
        self::assertFalse($bad['qualified']);
        self::assertContains('settlement_payment_amount_conflict', $bad['reasons']);
        self::assertNotContains('document_overapplied', $valid['reasons']);
    }

    public function testIncompleteSettlementCollectionDefersAggregateQualification(): void {
        $e = self::withConflictingPeer();
        // Equal amounts, so only the aggregate bound (7000 + 1 > 7000) would reject them.
        $e['payments'][1]['money'] = [self::m('amount', '1')];
        $r = self::resources();
        $r['A'] = array_merge($r['A'], $e);
        [$manifest, $chunks] = self::bundle($r, 1);
        foreach (json_decode($manifest, true)['chunks'] as $d) {
            if ($d['workspaceId'] === 'A' && $d['resource'] === 'settlements' && $d['id'] !== null) {
                unset($chunks[$d['id']]);
                break;
            }
        }
        $result = (new BundleValidator())->inspect($manifest, $chunks, [], null, null, self::OPTION);
        self::assertSame('incomplete', $result['status']);
        $delivered = self::item($result, 'A/settlements/s2');
        self::assertFalse($delivered['qualified']);
        self::assertContains('collection_incomplete', $delivered['reasons']);
    }

    public function testDeclaredTruncatedSettlementCollectionDefersEvenWhenEveryChunkIsDelivered(): void {
        $r = self::resources();
        $r['A'] = array_merge($r['A'], self::withConflictingPeer());
        [$manifest, $chunks] = self::bundle($r, 1);
        $decoded = json_decode($manifest, true);
        foreach ($decoded['workspaces'] as &$w) {
            foreach ($w['resources'] as &$res) {
                if ($w['id'] === 'A' && $res['resource'] === 'settlements') {
                    $res['status'] = 'truncated';
                    $res['count'] = null;
                }
            }
            unset($res);
        }
        unset($w);
        $result = (new BundleValidator())->inspect(self::wire($decoded), $chunks, [], null, null, self::OPTION);
        $item = self::item($result, 'A/settlements/s2');
        self::assertFalse($item['qualified']);
        self::assertContains('collection_incomplete', $item['reasons']);
        // Positive control: the same records in a complete collection are not deferred.
        $control = self::item(self::goEffects(self::effectResources()), 'A/settlements/s1');
        self::assertTrue($control['qualified'], json_encode($control['reasons']));
    }

    /** @return array<string,mixed> */
    private static function inspectWithStatus(string $resource): array {
        $r = self::resources();
        $r['A'] = array_merge($r['A'], self::effectResources());
        [$manifest, $chunks] = self::bundle($r, 1);
        $decoded = json_decode($manifest, true);
        foreach ($decoded['workspaces'] as &$w) {
            foreach ($w['resources'] as &$res) {
                if ($w['id'] === 'A' && $res['resource'] === $resource) {
                    $res['status'] = 'truncated';
                    $res['count'] = null;
                }
            }
            unset($res);
        }
        unset($w);
        return (new BundleValidator())->inspect(self::wire($decoded), $chunks, [], null, null, self::OPTION);
    }

    public function testIncompleteReconciliationsNeverWithholdASettlementButIncompletePaymentsDo(): void {
        $result = self::inspectWithStatus('reconciliations');
        $settlement = self::item($result, 'A/settlements/s1');
        self::assertTrue($settlement['qualified'], json_encode($settlement['reasons']));
        self::assertContains('collection_incomplete', self::item($result, 'A/reconciliations/r1')['reasons']);
        $result = self::inspectWithStatus('payments');
        self::assertContains('collection_incomplete', self::item($result, 'A/settlements/s1')['reasons']);
        self::assertContains('collection_incomplete', self::item($result, 'A/reconciliations/r1')['reasons']);
    }

    public function testSettlementsSharingAPaymentNeverWithholdAValidPeerOfTheSameBill(): void {
        // bill-1 has 7000 outstanding: s1 pays 7000 through p1; s2 and s3 pay 1 each through p2.
        $e = self::effectResources();
        $e['payments'][] = self::rec('p2', 'settlement', 'librefinance.neutral.payment.v1',
            ['origin_id' => 'p2', 'date' => '2024-04-02', 'counteraccount' => 'AP-1', 'posted_journal_id' => 6],
            [self::m('amount', '1')], [self::ref('A', 'accounts', 'acc-1', 'account')]);
        foreach (['s2', 's3'] as $id) {
            $e['settlements'][] = self::rec($id, 'settlement', 'librefinance.neutral.settlement.v1',
                ['origin_id' => $id, 'date' => '2024-04-02'], [self::m('amount', '1')],
                [self::ref('A', 'bills', 'bill-1', 'document'), self::ref('A', 'payments', 'p2', 'payment')]);
        }
        $result = self::goEffects($e);
        $valid = self::item($result, 'A/settlements/s1');
        self::assertTrue($valid['qualified'], json_encode($valid['reasons']));
        foreach (['s2', 's3'] as $id) {
            $bad = self::item($result, 'A/settlements/' . $id);
            self::assertFalse($bad['qualified']);
            self::assertContains('payment_multiple_settlements', $bad['reasons']);
            self::assertNotContains('document_overapplied', $bad['reasons']);
        }
    }

    public function testPaymentWithoutExplicitCounteraccountOrJournalIsNeverInferred(): void {
        $e = self::effectResources();
        $fields = (array)$e['payments'][0]['fields'];
        unset($fields['counteraccount']);
        $e['payments'][0]['fields'] = (object)$fields;
        $item = self::item(self::goEffects($e), 'A/payments/p1');
        self::assertFalse($item['qualified']);
        self::assertContains('field_missing:counteraccount', $item['reasons']);
        $e = self::effectResources();
        $fields = (array)$e['payments'][0]['fields'];
        $fields['posted_journal_id'] = '5';
        $e['payments'][0]['fields'] = (object)$fields;
        self::assertContains('field_invalid:posted_journal_id',
            self::item(self::goEffects($e), 'A/payments/p1')['reasons']);
    }

    public function testSourceOnlyPaymentAndReconciliationQualifyWithoutADestinationJournal(): void {
        $e = self::effectResources();
        $p = (array)$e['payments'][0]['fields'];
        unset($p['posted_journal_id']);
        $e['payments'][0]['fields'] = (object)$p;
        $r = (array)$e['reconciliations'][0]['fields'];
        unset($r['posted_journal_id']);
        $e['reconciliations'][0]['fields'] = (object)$r;
        $result = self::goEffects($e);
        foreach (['payments/p1', 'settlements/s1', 'reconciliations/r1'] as $key) {
            $item = self::item($result, 'A/' . $key);
            self::assertTrue($item['qualified'], $key . ' ' . json_encode($item['reasons']));
        }
        self::assertArrayNotHasKey('posted_journal_id', self::item($result, 'A/payments/p1')['values']);
        // Contradictory evidence: an explicit journal on one side only is never reconciled silently.
        $e = self::effectResources();
        $p = (array)$e['payments'][0]['fields'];
        unset($p['posted_journal_id']);
        $e['payments'][0]['fields'] = (object)$p;
        self::assertContains('payment_journal_conflict',
            self::item(self::goEffects($e), 'A/reconciliations/r1')['reasons']);
    }

    public function testSourceOnlyReconciliationsCompetingForOnePaymentStayUnresolved(): void {
        $e = self::effectResources();
        $p = (array)$e['payments'][0]['fields'];
        unset($p['posted_journal_id']);
        $e['payments'][0]['fields'] = (object)$p;
        $r = (array)$e['reconciliations'][0]['fields'];
        unset($r['posted_journal_id']);
        $e['reconciliations'][0]['fields'] = (object)$r;
        $second = $e['reconciliations'][0];
        $second['id'] = 'r2';
        $fields = (array)$second['fields'];
        $fields['origin_id'] = 'r2';
        $second['fields'] = (object)$fields;
        $e['reconciliations'][] = $second;
        $result = self::goEffects($e);
        self::assertContains('duplicate_payment_reconciliation', self::item($result, 'A/reconciliations/r1')['reasons']);
        self::assertContains('duplicate_payment_reconciliation', self::item($result, 'A/reconciliations/r2')['reasons']);
    }

    public function testOrphanedAndConflictingTransferLegsAreUnresolved(): void {
        $e = self::effectResources();
        $e['transfer_legs'] = [$e['transfer_legs'][0]];
        try {
            // An orphaned leg never reaches qualification: the bundle fails closed.
            self::goEffects($e);
            self::fail('orphaned transfer leg accepted');
        } catch (DomainException $ex) {
            self::assertSame('interchange_missing_reference', $ex->getMessage());
        }
        $e = self::effectResources();
        $e['transfer_legs'][1]['money'] = [self::m('amount', '1501')];
        $result = self::goEffects($e);
        self::assertContains('transfer_pair_conflict', self::item($result, 'A/transfer_legs/tl-out')['reasons']);
        self::assertContains('transfer_pair_conflict', self::item($result, 'A/transfer_legs/tl-in')['reasons']);
    }

    public function testReconciliationNeedsEqualAmountAndOneJournalPerMovement(): void {
        $e = self::effectResources();
        $e['reconciliations'][0]['money'] = [self::m('amount', '6999')];
        self::assertContains('reconciliation_amount_conflict',
            self::item(self::goEffects($e), 'A/reconciliations/r1')['reasons']);
        $e = self::effectResources();
        $dup = $e['reconciliations'][0];
        $dup['id'] = 'r2';
        $fields = (array)$dup['fields'];
        $fields['origin_id'] = 'r2';
        $dup['fields'] = (object)$fields;
        $e['reconciliations'][] = $dup;
        $result = self::goEffects($e);
        self::assertContains('duplicate_reconciliation', self::item($result, 'A/reconciliations/r1')['reasons']);
        self::assertContains('duplicate_reconciliation', self::item($result, 'A/reconciliations/r2')['reasons']);
    }

    /** @return array<string,mixed> effect resources whose payment and reconciliation are source-only */
    private static function sourceOnlyEffects(string $movementMinor): array {
        $e = self::effectResources();
        $p = (array)$e['payments'][0]['fields'];
        unset($p['posted_journal_id']);
        $e['payments'][0]['fields'] = (object)$p;
        $r = (array)$e['reconciliations'][0]['fields'];
        unset($r['posted_journal_id']);
        $e['reconciliations'][0]['fields'] = (object)$r;
        $e['movements'][0]['money'] = [self::m('amount', $movementMinor)];
        $e['reconciliations'][0]['money'] = [self::m('amount', $movementMinor)];
        return $e;
    }

    public function testSourceOnlyReconciliationMustMatchThePaymentAmountAndTheSettlementStillQualifies(): void {
        $result = self::goEffects(self::sourceOnlyEffects('6999'));
        $rec = self::item($result, 'A/reconciliations/r1');
        self::assertFalse($rec['qualified']);
        self::assertContains('reconciliation_payment_amount_conflict', $rec['reasons']);
        self::assertTrue(self::item($result, 'A/settlements/s1')['qualified']);
        // Control: the exact 7,000 outflow stays qualified.
        $control = self::item(self::goEffects(self::sourceOnlyEffects('7000')), 'A/reconciliations/r1');
        self::assertTrue($control['qualified'], json_encode($control['reasons']));
    }

    public function testReconciliationFollowsItsPaymentWhenThePaymentIsDeferred(): void {
        $result = self::inspectWithStatus('settlements');
        self::assertContains('collection_incomplete', self::item($result, 'A/payments/p1')['reasons']);
        $rec = self::item($result, 'A/reconciliations/r1');
        self::assertFalse($rec['qualified']);
        self::assertContains('collection_incomplete', $rec['reasons']);
    }

    public function testTruncatedTransferLegsDeferTheirPairWhileACompleteCollectionQualifies(): void {
        $result = self::inspectWithStatus('transfer_legs');
        foreach (['A/transfer_legs/tl-out', 'A/transfer_legs/tl-in'] as $key) {
            $item = self::item($result, $key);
            self::assertFalse($item['qualified']);
            self::assertContains('collection_incomplete', $item['reasons']);
        }
        $complete = self::goEffects(self::effectResources());
        self::assertTrue(self::item($complete, 'A/transfer_legs/tl-out')['qualified']);
        self::assertTrue(self::item($complete, 'A/transfer_legs/tl-in')['qualified']);
    }

    public function testOriginIdMustEqualTheRecordIdAndZeroAmountsAreRefused(): void {
        $e = self::effectResources();
        $fields = (array)$e['movements'][0]['fields'];
        $fields['origin_id'] = 'mv-2';
        $e['movements'][0]['fields'] = (object)$fields;
        self::assertContains('field_invalid:origin_id', self::item(self::goEffects($e), 'A/movements/mv-1')['reasons']);
        $e = self::effectResources();
        $e['movements'][0]['money'] = [self::m('amount', '0')];
        self::assertContains('money_invalid:amount', self::item(self::goEffects($e), 'A/movements/mv-1')['reasons']);
    }
}
