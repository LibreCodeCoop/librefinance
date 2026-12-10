<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use DomainException;
use OCA\LibreFinance\Import\Interchange\BundleValidator;
use OCA\LibreFinance\Service\NeutralBundleImportService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Pure mapping of synthetic neutral bundles (no database, capability or write).
 * Controls are computed independently from the synthetic amounts below.
 */
final class NeutralBundleImportServiceTest extends TestCase {
    private static function enc(mixed $value): string {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS);
    }

    /** @return array<string,mixed> */
    private static function rec(string $id, string $kind, array $observed, array $money = [],
        array $refs = []): array {
        return ['id' => $id, 'version' => 'v1', 'kind' => $kind, 'state' => 'active',
            'createdAt' => null, 'updatedAt' => null, 'money' => $money, 'references' => $refs,
            'artifacts' => [], 'fields' => ['observed' => $observed]];
    }

    /** @return array<string,mixed> */
    private static function brl(string $role, string $minor, string $currency = 'BRL'): array {
        return ['role' => $role, 'minor' => $minor, 'currency' => $currency, 'scale' => 2];
    }

    /** @return array<string,mixed> */
    private static function ref(string $ws, string $resource, string $id, string $role, string $type = 'reference'): array {
        return ['workspaceId' => $ws, 'resource' => $resource, 'id' => $id, 'role' => $role, 'type' => $type];
    }

    /** @return array<string,mixed> */
    private static function contact(string $id, array $over = []): array {
        return self::rec($id, 'master_data', [...['name' => 'Synthetic ' . $id, 'kind' => 'vendor'], ...$over]);
    }

    /** @return array<string,mixed> */
    private static function bill(string $ws, string $id, string $number, string $total, string $supplier,
        array $observed = [], array $money = []): array {
        return self::rec($id, 'commercial_document', [...['number' => $number, 'issue_on' => '2026-01-05',
            'due_on' => '2026-02-05', 'status' => 'open', 'country' => 'BR'], ...$observed],
            [...[self::brl('total', $total), self::brl('paid', '0')], ...$money],
            [self::ref($ws, 'contacts', $supplier, 'contact')]);
    }

    /** @return array<string,mixed> */
    private static function line(string $ws, string $id, string $bill, string $unit, array $over = []): array {
        return self::rec($id, 'commercial_document', [...['description' => 'Synthetic line ' . $id,
            'quantity' => 1], ...$over], [self::brl('unit_price', $unit)],
            [self::ref($ws, 'bills', $bill, 'bill', 'parent')]);
    }

    /**
     * @param array<string,array<string,list<array<string,mixed>>>> $workspaces ws => resource => records
     * @param array<string,array<string,string>> $unavailable ws => resource => status
     * @return array{0:string,1:array<string,string>}
     */
    private static function bundle(array $workspaces, int $per = 250, array $unavailable = [],
        string $instance = 'inst-1'): array {
        $manifest = ['format' => BundleValidator::FORMAT,
            'source' => ['system' => 'generic', 'instanceId' => $instance, 'version' => '1'],
            'snapshotId' => 'snap-1', 'cutoff' => '2026-01-31T00:00:00Z',
            'workspaces' => [], 'chunks' => [], 'artifacts' => []];
        $chunks = [];
        foreach ($workspaces as $ws => $resources) {
            $declared = [];
            foreach ($resources as $resource => $records) {
                $declared[] = ['resource' => $resource, 'status' => $records === [] ? 'empty' : 'complete',
                    'count' => count($records)];
                foreach (array_chunk($records, $per) as $part) {
                    $id = 'c' . (count($manifest['chunks']) + 1);
                    $text = self::enc(['format' => BundleValidator::CHUNK_FORMAT, 'id' => $id,
                        'workspaceId' => $ws, 'resource' => $resource, 'records' => $part]);
                    $manifest['chunks'][] = ['id' => $id, 'workspaceId' => $ws, 'resource' => $resource,
                        'count' => count($part), 'bytes' => strlen($text), 'sha256' => hash('sha256', $text)];
                    $chunks[$id] = $text;
                }
            }
            foreach ($unavailable[$ws] ?? [] as $resource => $status) {
                $declared[] = ['resource' => $resource, 'status' => $status, 'count' => null];
            }
            $manifest['workspaces'][] = ['id' => $ws, 'resources' => $declared];
        }
        return [self::enc($manifest), $chunks];
    }

    /**
     * @param array<string,string> $chunks
     * @param ?array<string,string> $bound
     * @return array<string,mixed>
     */
    private function build(string $manifestText, array $chunks, string $ws, ?array $bound = null): array {
        $report = (new BundleValidator())->inspect($manifestText, $chunks);
        $manifest = json_decode($manifestText, true, 32, JSON_THROW_ON_ERROR);
        $workspace = null;
        foreach ($manifest['workspaces'] as $candidate) {
            if ($candidate['id'] === $ws) {
                $workspace = $candidate;
            }
        }
        $service = (new ReflectionClass(NeutralBundleImportService::class))->newInstanceWithoutConstructor();
        return (new ReflectionMethod(NeutralBundleImportService::class, 'build'))->invoke($service,
            $manifestText, $manifest, $report, $workspace, 'generic', 'inst-1', $bound ?? [$ws => 'inst-1']);
    }

    /** @return list<string> */
    private static function codes(array $mapped, string $code): array {
        $out = [];
        foreach ($mapped['diagnostics'] as $d) {
            if ($d['code'] === $code) {
                $out[] = $d['resource'] . '/' . ($d['recordId'] ?? '-') . '/' . ($d['field'] ?? '-');
            }
        }
        return $out;
    }

    /** @return array<string,list<array<string,mixed>>> */
    private static function company(string $ws): array {
        return [
            'accounts' => [self::rec('cash', 'master_data', ['code' => 'cx', 'name' => 'Cash', 'kind' => 'cash',
                'enabled' => true, 'balance_as_of' => '2026-01-31'],
                [self::brl('opening_balance', '10000'), self::brl('current_balance', '-250')])],
            'contacts' => [self::contact('vendor-1')],
            'categories' => [
                self::rec('a-child', 'master_data', ['code' => 'CHILD', 'name' => 'Child', 'kind' => 'expense'], [],
                    [self::ref($ws, 'categories', 'z-parent', 'parent_category')]),
                self::rec('z-parent', 'master_data', ['code' => 'PARENT', 'name' => 'Parent', 'kind' => 'expense']),
            ],
            'items' => [self::rec('item-1', 'master_data', ['sku' => 'sku-1', 'name' => 'Widget',
                'kind' => 'product', 'enabled' => true], [self::brl('unit_price', '1050')])],
            'bills' => [
                self::bill($ws, 'b1', 'nb-1', '30000', 'vendor-1'),
                self::bill($ws, 'b2', 'nb-2', '1050', 'vendor-1'),
            ],
            'bill_lines' => [
                self::line($ws, 'l1', 'b1', '10000'), self::line($ws, 'l2', 'b1', '20000'),
                self::line($ws, 'l3', 'b2', '1050'),
            ],
        ];
    }

    public function testMapsVerifiedLayoutsWithExactIndependentControlsAndDependencyOrder(): void {
        [$manifest, $chunks] = self::bundle(['co-a' => self::company('co-a'),
            'co-b' => ['contacts' => [self::contact('vendor-1')],
                'bills' => [self::bill('co-b', 'b9', 'nb-9', '999', 'vendor-1')],
                'bill_lines' => [self::line('co-b', 'l9', 'b9', '999')]]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertCount(2, $mapped['batches'], 'catalog batch, then the bills batch');
        $first = json_decode($mapped['batches'][0]['json'], true);
        $second = json_decode($mapped['batches'][1]['json'], true);
        self::assertSame('librefinance.normalized.v1', $first['format']);
        self::assertSame(['system' => 'generic', 'companyId' => 'co-a'], $first['source']);
        self::assertSame(['accounts', 'categories', 'contacts', 'format', 'items', 'source'],
            array_keys($first) === [] ? [] : (static function (array $keys): array { sort($keys); return $keys; })(array_keys($first)));
        self::assertSame(['z-parent', 'a-child'], array_column($first['categories'], 'sourceId'),
            'parents precede children regardless of origin ID order');
        self::assertSame('z-parent', $first['categories'][1]['parentSourceId']);
        self::assertSame(-250, $first['accounts'][0]['currentBalanceMinor']);
        self::assertSame(10000, $first['accounts'][0]['openingBalanceMinor']);
        self::assertSame(['bills', 'format', 'source'], (static function (array $keys): array { sort($keys); return $keys; })(array_keys($second)),
            'bills never share a batch with their supplier');
        // Independent controls: 10000 + 20000 = 30000 and 1050; company B is never combined.
        self::assertSame([30000, 1050], array_column($second['bills'], 'totalMinor'));
        self::assertSame([10000, 20000], array_column($second['bills'][0]['lines'], 'unitPriceMinor'));
        self::assertSame([['control' => 'bills_total', 'currency' => 'BRL', 'minor' => '31050'],
            ['control' => 'accounts_current_balance', 'currency' => 'BRL', 'minor' => '-250']], $mapped['controls']);
        self::assertSame(['verified' => 3, 'mapped' => 3, 'withheld' => 0], $mapped['records']['bill_lines']);
        self::assertNull($second['bills'][0]['subtotalMinor']);
        self::assertNull($second['bills'][0]['taxMinor']);
        self::assertSame(0, $second['bills'][0]['paidMinor'], 'explicit source zero is kept, never invented');
        self::assertSame([], $second['bills'][0]['lines'][0]['taxRuleSourceIds']);
        self::assertSame('open', $second['bills'][0]['status']);
        $this->assertNoPostingWords($mapped['batches'][1]['json']);
    }

    private function assertNoPostingWords(string $json): void {
        foreach (['journal', 'payment', 'settlement'] as $word) {
            self::assertStringNotContainsStringIgnoringCase($word, $json);
        }
    }

    public function testIdenticalBatchesAndMappingHashAfterRepartition(): void {
        $outputs = [];
        foreach ([250, 3, 1] as $per) {
            [$manifest, $chunks] = self::bundle(['co-a' => self::company('co-a')], $per);
            $mapped = $this->build($manifest, $chunks, 'co-a');
            $outputs[] = [array_column($mapped['batches'], 'sha256'), $mapped['mappingHash'],
                hash('sha256', $manifest)];
        }
        self::assertSame($outputs[0][0], $outputs[1][0]);
        self::assertSame($outputs[0][0], $outputs[2][0]);
        self::assertSame($outputs[0][1], $outputs[1][1]);
        self::assertSame($outputs[0][1], $outputs[2][1]);
        self::assertNotSame($outputs[0][2], $outputs[2][2], 'the manifest hash (source evidence) does change');
    }

    public function testUnavailableAndUnsupportedCollectionsStayIndividuallyVisibleNeverZero(): void {
        $resources = self::company('co-a');
        $resources['invoices'] = [self::rec('inv-1', 'commercial_document', ['number' => 'S1'])];
        [$manifest, $chunks] = self::bundle(['co-a' => $resources],
            250, ['co-a' => ['settlements' => 'access_denied', 'payments' => 'unavailable']]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertSame(['payments/-/-', 'settlements/-/-'], self::codes($mapped, 'unavailable_collection'));
        self::assertSame(['invoices/-/-'], self::codes($mapped, 'unsupported_resource'));
        $states = array_column($mapped['coverage'], 'state', 'resource');
        self::assertSame('unsupported', $states['invoices']);
        self::assertSame('unavailable', $states['settlements']);
        self::assertSame('mapped', $states['bills']);
        foreach ($mapped['coverage'] as $row) {
            if ($row['state'] === 'unavailable') {
                self::assertNull($row['declaredCount'], 'unknown count is never zero');
            }
        }
        $json = implode('', array_column($mapped['batches'], 'json'));
        self::assertStringNotContainsString('inv-1', $json);
    }

    public function testUndeclaredSupportedCollectionIsUnknownNotEmpty(): void {
        [$manifest, $chunks] = self::bundle(['co-a' => ['contacts' => [self::contact('vendor-1')]]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        $states = array_column($mapped['coverage'], 'state', 'resource');
        self::assertSame('unavailable', $states['bills']);
        self::assertSame('unavailable', $states['accounts']);
        self::assertContains('bills/-/-', self::codes($mapped, 'unavailable_collection'));
    }

    public function testAbsentMoneyAndStatusProduceNoRowAndAreNeverInferred(): void {
        $resources = self::company('co-a');
        $resources['items'] = [self::rec('item-1', 'master_data', ['sku' => 'sku-1', 'name' => 'Widget',
            'kind' => 'product', 'enabled' => true], [])];
        $resources['accounts'][0]['money'] = [self::brl('opening_balance', '10000')];
        $resources['bills'][0] = self::bill('co-a', 'b1', 'nb-1', '30000', 'vendor-1', ['status' => null]);
        $resources['bills'][1]['money'] = [self::brl('paid', '0')];
        [$manifest, $chunks] = self::bundle(['co-a' => $resources]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertContains('items/item-1/unit_price', self::codes($mapped, 'unqualified_field'));
        self::assertContains('accounts/cash/current_balance', self::codes($mapped, 'unqualified_field'));
        self::assertContains('bills/b1/status', self::codes($mapped, 'unqualified_field'));
        self::assertContains('bills/b2/total', self::codes($mapped, 'unqualified_field'));
        self::assertSame(['verified' => 1, 'mapped' => 0, 'withheld' => 1], $mapped['records']['items']);
        self::assertSame(['verified' => 2, 'mapped' => 0, 'withheld' => 2], $mapped['records']['bills']);
        self::assertSame([], $mapped['controls'], 'no row, so no zero control');
    }

    public function testMissingPaidEvidenceStaysNullAndIncompatibleLayoutsAreWithheld(): void {
        $resources = self::company('co-a');
        $resources['bills'][1] = self::bill('co-a', 'b2', 'nb-2', '1050', 'vendor-1', [], []);
        $resources['bills'][1]['money'] = [self::brl('total', '1050')];
        $resources['bills'][] = self::bill('co-a', 'b3', 'nb-3', '500', 'vendor-1');
        $resources['bills'][] = self::bill('co-a', 'b4', 'nb-4', '700', 'vendor-1');
        $resources['bill_lines'][] = self::line('co-a', 'l4', 'b4', '700');
        $resources['bill_lines'][3]['money'] = [self::brl('unit_price', '700', 'USD')];
        [$manifest, $chunks] = self::bundle(['co-a' => $resources]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        $bills = json_decode($mapped['batches'][1]['json'], true)['bills'];
        self::assertSame(['b1', 'b2'], array_column($bills, 'sourceId'));
        self::assertNull($bills[1]['paidMinor'], 'absent paid amount is not zero');
        $incompatible = self::codes($mapped, 'incompatible_bill_layout');
        self::assertContains('bills/b3/bill_lines', $incompatible, 'a bill without lines');
        self::assertContains('bills/b4/bill_lines', $incompatible, 'a bill with a mismatched line');
        self::assertContains('bill_lines/l4/unit_price', self::codes($mapped, 'currency_mismatch'));
    }

    public function testUnresolvedAndWithheldReferencesAreReportedPerRecord(): void {
        $resources = self::company('co-a');
        $resources['contacts'] = [self::contact('vendor-1', ['kind' => null])];
        // A parent cycle can never be ordered: both categories are withheld.
        $resources['categories'][1]['references'] = [self::ref('co-a', 'categories', 'a-child', 'parent_category')];
        [$manifest, $chunks] = self::bundle(['co-a' => $resources]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertContains('contacts/vendor-1/kind', self::codes($mapped, 'unqualified_field'));
        $unresolved = self::codes($mapped, 'unresolved_reference');
        self::assertContains('bills/b1/contact', $unresolved);
        self::assertContains('bills/b2/contact', $unresolved);
        self::assertContains('categories/a-child/parent_category', $unresolved);
        self::assertContains('categories/z-parent/parent_category', $unresolved);
    }

    public function testMissingChunkWithholdsWholeResourceAndItsRecords(): void {
        [$manifest, $chunks] = self::bundle(['co-a' => self::company('co-a')], 1);
        $descriptors = json_decode($manifest, true)['chunks'];
        $contactChunk = null;
        foreach ($descriptors as $d) {
            if ($d['resource'] === 'contacts') {
                $contactChunk = $d['id'];
            }
        }
        unset($chunks[$contactChunk]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        $states = array_column($mapped['coverage'], 'state', 'resource');
        self::assertSame('unavailable', $states['contacts']);
        self::assertSame('chunk_unverified', array_column($mapped['coverage'], 'reason', 'resource')['contacts']);
        self::assertSame(['verified' => 0, 'mapped' => 0, 'withheld' => 0], $mapped['records']['contacts']);
        self::assertContains('bills/b1/contact', self::codes($mapped, 'unresolved_reference'));
        self::assertSame('incomplete', $mapped['bundleStatus']);
    }

    public function testCorruptChunkFailsClosed(): void {
        [$manifest, $chunks] = self::bundle(['co-a' => self::company('co-a')]);
        $id = array_key_first($chunks);
        $chunks[$id] = str_replace('"v1"', '"v2"', $chunks[$id]);
        $this->expectExceptionMessage('interchange_content_integrity');
        $this->build($manifest, $chunks, 'co-a');
    }

    public function testSourceBindingIsRequiredAndMustMatchTheBundleInstance(): void {
        [$manifest, $chunks] = self::bundle(['co-a' => self::company('co-a')]);
        foreach ([[[], 'source_binding_required'], [['co-a' => 'other-instance'], 'source_binding_conflict'],
            [['co-b' => 'inst-1'], 'source_binding_required']] as [$bound, $code]) {
            try {
                $this->build($manifest, $chunks, 'co-a', $bound);
                self::fail('Expected ' . $code);
            } catch (DomainException $e) {
                self::assertSame($code, $e->getMessage());
            }
        }
    }

    public function testBatchesStayWithinRecordAndByteLimitsInStableOrder(): void {
        $contacts = [];
        for ($i = 250; $i >= 1; --$i) {
            $contacts[] = self::contact(sprintf('c-%03d', $i), ['name' => str_repeat('N', 140)]);
        }
        [$manifest, $chunks] = self::bundle(['co-a' => ['contacts' => $contacts]], 100);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertSame(3, count($mapped['batches']));
        $ids = [];
        foreach ($mapped['batches'] as $batch) {
            self::assertLessThanOrEqual(100, $batch['records']);
            self::assertLessThanOrEqual(131072, strlen($batch['json']));
            self::assertSame(strlen($batch['json']), $batch['bytes']);
            foreach (json_decode($batch['json'], true)['contacts'] as $row) {
                $ids[] = $row['sourceId'];
            }
        }
        $sorted = $ids;
        sort($sorted, SORT_STRING);
        self::assertSame($sorted, $ids);
        self::assertCount(250, array_unique($ids));
    }

    public function testBindingChangesWithManifestWorkspaceMappingSpaceAndBatch(): void {
        $service = (new ReflectionClass(NeutralBundleImportService::class))->newInstanceWithoutConstructor();
        $binding = new ReflectionMethod(NeutralBundleImportService::class, 'binding');
        $base = ['manifestSha256' => str_repeat('a', 64), 'system' => 'generic', 'instanceId' => 'inst-1',
            'workspaceId' => 'co-a', 'mappingHash' => str_repeat('b', 64),
            'batches' => [['sha256' => str_repeat('c', 64)], ['sha256' => str_repeat('d', 64)]]];
        $reference = $binding->invoke($service, 1, $base, 0);
        self::assertSame($reference, $binding->invoke($service, 1, $base, 0));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $reference);
        foreach ([[2, $base, 0], [1, $base, 1],
            [1, [...$base, 'manifestSha256' => str_repeat('e', 64)], 0],
            [1, [...$base, 'workspaceId' => 'co-b'], 0],
            [1, [...$base, 'mappingHash' => str_repeat('f', 64)], 0],
            [1, [...$base, 'instanceId' => 'inst-2'], 0]] as [$space, $mapping, $index]) {
            self::assertNotSame($reference, $binding->invoke($service, $space, $mapping, $index));
        }
    }

    public function testLargeRowsSplitByTheByteLimitNotOnlyTheRecordLimit(): void {
        $items = [];
        for ($i = 1; $i <= 60; ++$i) {
            $items[] = self::rec(sprintf('i-%03d', $i), 'master_data', ['sku' => sprintf('S%03d', $i),
                'name' => 'Item ' . $i, 'kind' => 'product', 'enabled' => true,
                'description' => str_repeat('D', 4000)], [self::brl('unit_price', '100')]);
        }
        [$manifest, $chunks] = self::bundle(['co-a' => ['items' => $items]], 50);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertGreaterThan(1, count($mapped['batches']));
        $total = 0;
        foreach ($mapped['batches'] as $batch) {
            self::assertLessThanOrEqual(131072, strlen($batch['json']));
            self::assertLessThanOrEqual(100, $batch['records']);
            $total += $batch['records'];
        }
        self::assertSame(60, $total);
    }
}
