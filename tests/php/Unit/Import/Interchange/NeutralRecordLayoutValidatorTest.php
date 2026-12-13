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
        self::assertSame(['invoices', 'invoice_lines'], array_slice(NeutralRecordLayout::resources(), 7));
        self::assertSame([], array_intersect(NeutralRecordLayout::UNSUPPORTED, NeutralRecordLayout::resources()));
        // invoices/invoice_lines left UNSUPPORTED on purpose (issue #400); every other listed resource stays unsupported.
        self::assertNotContains('invoices', NeutralRecordLayout::UNSUPPORTED);
        self::assertNotContains('invoice_lines', NeutralRecordLayout::UNSUPPORTED);
        self::assertNull(NeutralRecordLayout::forResource('taxes'));
        self::assertNull(NeutralRecordLayout::forResource('transfers'));
        self::assertSame('librefinance.neutral.invoice.v1', NeutralRecordLayout::forResource('invoices')['id']);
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
}
