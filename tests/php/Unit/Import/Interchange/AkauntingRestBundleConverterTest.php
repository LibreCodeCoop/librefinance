<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Import\Interchange;

use DomainException;
use OCA\LibreFinance\Import\Interchange\AkauntingRestBundleConverter;
use OCA\LibreFinance\Import\Interchange\BundleValidator;
use OCA\LibreFinance\Import\Interchange\ControlTotalComparator;
use PHPUnit\Framework\TestCase;

final class AkauntingRestBundleConverterTest extends TestCase {
    private const ALPHA = 'synthetic-alpha:1';
    private const BETA = 'synthetic-beta:1';
    private const CUTOFF = '2026-12-02T23:23:01Z';
    private const SNAPSHOT = 'synthetic-snapshot';

    private AkauntingRestBundleConverter $converter;

    protected function setUp(): void {
        parent::setUp();
        $this->converter = new AkauntingRestBundleConverter();
    }

    /** @return array<string,mixed> */
    private static function fixture(): array {
        return (require dirname(__DIR__, 4) . '/import/fixtures/akaunting-profile-v1.php')['observed']['instances'];
    }

    private static function single(array $data): array {
        return ['pages' => [['cursor' => null, 'next' => null, 'total' => count($data), 'data' => $data]]];
    }

    /** Builds REST-named rows from the independent synthetic fixture (neutral names there). */
    private static function bundle(): array {
        $instances = [];
        foreach (self::fixture() as $label => $f) {
            $lines = [];
            $bills = [];
            foreach ($f['bills'] as $b) {
                $lines = [];
                foreach ($b['lines'] as $l) {
                    $lines[] = ['id' => (int)$l['id'], 'document_id' => (int)$b['id'], 'item_id' => (int)$l['item'],
                        'price' => $l['price'], 'total' => $l['total']];
                }
                $bills[] = ['id' => (int)$b['id'], 'type' => 'bill', 'document_number' => $b['number'],
                    'status' => $b['status'], 'issued_at' => $b['issuedAt'], 'due_at' => $b['dueAt'],
                    'amount' => $b['amount'], 'currency_code' => $b['currency'],
                    'category_id' => (int)$b['category'], 'contact_id' => (int)$b['contact'],
                    'items' => ['data' => $lines]];
            }
            $instances[$label] = ['collections' => [
                'accounts' => self::single(array_map(static fn(array $a): array => ['id' => (int)$a['id'],
                    'name' => $a['name'], 'type' => $a['type'], 'currency_code' => $a['currency']], $f['accounts'])),
                'categories' => self::single(array_map(static fn(array $c): array => ['id' => (int)$c['id'],
                    'name' => $c['name'], 'type' => $c['type'], 'parent_id' => null], $f['categories'])),
                'items' => self::single(array_map(static fn(array $i): array => ['id' => (int)$i['id'],
                    'name' => $i['name'], 'category_id' => (int)$i['category'],
                    'sale_price' => $i['salePrice'], 'purchase_price' => $i['purchasePrice']], $f['items'])),
                'contacts' => self::single(array_map(static fn(array $c): array => ['id' => (int)$c['id'],
                    'name' => $c['name'], 'type' => $c['type']], $f['contacts'])),
                'transactions' => self::single(array_map(static fn(array $t): array => ['id' => (int)$t['id'],
                    'type' => $t['type'], 'number' => $t['number'], 'paid_at' => $t['paidAt'],
                    'amount' => $t['amount'], 'currency_code' => $t['currency'],
                    'account_id' => (int)$t['account'], 'category_id' => (int)$t['category'],
                    'contact_id' => $t['contact'] === null ? null : (int)$t['contact'],
                    'document_id' => $t['document'] === null ? null : (int)$t['document'],
                    'parent_id' => null, 'split_id' => null], $f['transactions'])),
                'bills' => self::single($bills),
                'invoices' => self::single([]), 'taxes' => self::single([]),
                'transfers' => self::single([]), 'reconciliations' => self::single([]),
            ]];
        }
        return ['profile' => 'akaunting-3.3.2-public-rest-json', 'sourceVersion' => '3.3.2',
            'cutoff' => self::CUTOFF, 'snapshotId' => self::SNAPSHOT, 'unavailable' => ['extension.example'],
            'instances' => $instances];
    }

    private static function evidence(array $override = []): array {
        $unit = ['currency' => 'USD', 'scale' => 2];
        $money = [];
        foreach ([self::ALPHA, self::BETA] as $label) {
            $money[$label] = ['accounts' => $unit, 'items' => $unit, 'transactions' => $unit,
                'bills' => $unit, 'bill_lines' => $unit];
        }
        return $override + ['instanceId' => 'synthetic-akaunting', 'snapshotId' => self::SNAPSHOT,
            'cutoff' => self::CUTOFF, 'money' => $money];
    }

    private function expectCode(string $code, callable $operation, string $leak = ''): void {
        try {
            $operation();
        } catch (DomainException $e) {
            $this->assertSame($code, $e->getMessage());
            if ($leak !== '') {
                $this->assertStringNotContainsString($leak, $e->getMessage());
            }
            return;
        }
        $this->fail('Unexpected acceptance, expected ' . $code);
    }

    /** @return list<array<string,mixed>> */
    private static function records(array $converted, string $workspace, string $resource): array {
        $manifest = json_decode($converted['manifest'], true, 32, JSON_THROW_ON_ERROR);
        $records = [];
        foreach ($manifest['chunks'] as $desc) {
            if ($desc['workspaceId'] === $workspace && $desc['resource'] === $resource) {
                $chunk = json_decode($converted['chunks'][$desc['id']], true, 32, JSON_THROW_ON_ERROR);
                array_push($records, ...$chunk['records']);
            }
        }
        return $records;
    }

    /** Independent decimal-string arithmetic over the fixture rows; no converter code. */
    private static function cents(string $decimal): int {
        [$whole, $fraction] = explode('.', $decimal);
        return (int)$whole * 100 + (int)$fraction;
    }

    public function testIdentityContentIndexAndExactMinorUnits(): void {
        $converted = $this->converter->convert(self::bundle(), self::evidence());
        $inspection = $converted['inspection'];
        $this->assertSame('complete', $inspection['status']);
        $this->assertFalse($inspection['applyAuthorized']);
        $this->assertFalse($inspection['sourceAttested']);
        $this->assertTrue($inspection['mappingRequired']);
        $this->assertSame(2, $inspection['workspaceCount']);
        $this->assertSame(30, $inspection['observedRecords']);
        $this->assertSame(['system' => 'akaunting', 'instanceId' => 'synthetic-akaunting'],
            $inspection['sourceIdentity']);
        $this->assertSame('3.3.2', $inspection['sourceVersion']);
        $index = $inspection['recordIndex'];
        // Overlapping native IDs stay apart; the bill payment is emitted once, as a payment.
        $this->assertArrayHasKey('synthetic-alpha:1/settlements/1', $index);
        $this->assertArrayHasKey('synthetic-beta:1/settlements/1', $index);
        $this->assertNotSame($index['synthetic-alpha:1/settlements/1']['sha256'],
            $index['synthetic-beta:1/settlements/1']['sha256']);
        $this->assertArrayHasKey('synthetic-alpha:1/settlements/3', $index);
        $this->assertArrayNotHasKey('synthetic-alpha:1/payments/3', $index);
        $this->assertSame('settlement', $index['synthetic-alpha:1/settlements/3']['kind']);
        $this->assertSame('commercial_document', $index['synthetic-alpha:1/bills/1']['kind']);
        $this->assertSame('master_data', $index['synthetic-alpha:1/contacts/2']['kind']);

        $income = self::records($converted, self::ALPHA, 'settlements')[0];
        $this->assertSame([['role' => 'amount', 'minor' => '12345', 'currency' => 'USD', 'scale' => 2]], $income['money']);
        $payment = self::records($converted, self::ALPHA, 'settlements')[2];
        $this->assertContains(['workspaceId' => self::ALPHA, 'resource' => 'bills', 'id' => '1',
            'role' => 'bill', 'type' => 'parent'], $payment['references']);
        $this->assertContains(['workspaceId' => self::ALPHA, 'resource' => 'contacts', 'id' => '2',
            'role' => 'contact', 'type' => 'reference'], $payment['references']);
        $this->assertContains(['workspaceId' => self::ALPHA, 'resource' => 'accounts', 'id' => '1',
            'role' => 'account', 'type' => 'reference'], $payment['references']);
        $line = self::records($converted, self::ALPHA, 'bill_lines')[0];
        $this->assertSame([['role' => 'price', 'minor' => '525', 'currency' => 'USD', 'scale' => 2],
            ['role' => 'total', 'minor' => '1050', 'currency' => 'USD', 'scale' => 2]], $line['money']);
        $this->assertSame('parent', $line['references'][0]['type']);

        $manifest = json_decode($converted['manifest'], true, 32, JSON_THROW_ON_ERROR);
        $resources = array_column($manifest['workspaces'], 'resources', 'id')[self::ALPHA];
        $status = array_column($resources, 'status', 'resource');
        $this->assertSame('empty', $status['invoices']);
        $this->assertSame('complete', $status['settlements']);
        $this->assertArrayNotHasKey('payments', $status);
        $this->assertArrayNotHasKey('reports', $status);
        $this->assertSame('missing_capability', $converted['unavailable'][self::ALPHA]['reports']);
        $this->assertSame('missing_capability', $converted['unavailable'][self::ALPHA]['extension.example']);
        $this->assertArrayNotHasKey('invoices', $converted['unavailable'][self::ALPHA]);
        foreach ($manifest['chunks'] as $desc) {
            $this->assertLessThanOrEqual(250, $desc['count']);
        }
        $this->assertSame($converted, $this->converter->convert(self::bundle(), self::evidence()));
    }

    public function testHandCalculatedControlsMatchPerCompanyAndCurrency(): void {
        $converted = $this->converter->convert(self::bundle(), self::evidence());
        $source = [];
        $destination = [];
        $plan = [];
        foreach (self::fixture() as $label => $f) {
            // Re-derived from the synthetic rows by decimal-string arithmetic.
            $income = 0;
            $expense = 0;
            $linked = 0;
            foreach ($f['transactions'] as $t) {
                if ($t['type'] === 'income') {
                    $income += self::cents($t['amount']);
                } else {
                    $expense += self::cents($t['amount']);
                    if ($t['document'] !== null) {
                        $linked += self::cents($t['amount']);
                    }
                }
            }
            $bill = array_sum(array_map(static fn(array $b): int => self::cents($b['amount']), $f['bills']));
            $this->assertSame([$f['controls']['incomeMinor'], $f['controls']['expenseMinor'], $f['controls']['billMinor'],
                $f['controls']['netMinor']], [$income, $expense, $bill, $income - $expense]);

            $neutralIncome = 0;
            $neutralExpense = 0;
            $neutralLinked = 0;
            foreach (['settlements'] as $resource) {
                foreach (self::records($converted, $label, $resource) as $record) {
                    $this->assertSame('USD', $record['money'][0]['currency']);
                    $minor = (int)$record['money'][0]['minor'];
                    if ($record['fields']['observed']['type'] === 'income') {
                        $neutralIncome += $minor;
                    } else {
                        $neutralExpense += $minor;
                        foreach ($record['references'] as $reference) {
                            $neutralLinked += $reference['type'] === 'parent' && $reference['resource'] === 'bills' ? $minor : 0;
                        }
                    }
                }
            }
            $neutralBill = (int)self::records($converted, $label, 'bills')[0]['money'][0]['minor'];
            $this->assertSame([$f['controls']['incomeMinor'], $f['controls']['expenseMinor'],
                $f['controls']['billMinor']], [$neutralIncome, $neutralExpense, $neutralBill]);

            $plan[] = ['sourceWorkspaceId' => $label, 'destinationWorkspaceId' => $label, 'currency' => 'USD',
                'scale' => 2, 'requiredControls' => ['settlement_net', 'obligation_outstanding']];
            $source[] = ['workspaceId' => $label, 'currency' => 'USD', 'scale' => 2, 'controls' => [
                ['name' => 'settlement_net', 'minor' => (string)$f['controls']['netMinor']],
                ['name' => 'obligation_outstanding', 'minor' => (string)$f['controls']['billOutstandingMinor']]]];
            $destination[] = ['workspaceId' => $label, 'currency' => 'USD', 'scale' => 2, 'controls' => [
                ['name' => 'settlement_net', 'minor' => (string)($neutralIncome - $neutralExpense)],
                ['name' => 'obligation_outstanding', 'minor' => (string)($neutralBill - $neutralLinked)]]];
        }
        $comparator = new ControlTotalComparator();
        $result = $comparator->compare(self::CUTOFF, $plan, ['cutoff' => self::CUTOFF, 'scopes' => $source],
            ['cutoff' => self::CUTOFF, 'scopes' => $destination]);
        $this->assertSame(['status' => 'matched', 'diagnostics' => []], $result);
        // A changed control for one company is a difference; companies are never combined.
        $destination[0]['controls'][0]['minor'] = '1';
        $different = $comparator->compare(self::CUTOFF, $plan, ['cutoff' => self::CUTOFF, 'scopes' => $source],
            ['cutoff' => self::CUTOFF, 'scopes' => $destination]);
        $this->assertSame('different', $different['status']);
    }

    public function testUnknownFieldsLifecycleTimestampsAndAbsentAmountsArePreserved(): void {
        $bundle = self::bundle();
        $c = &$bundle['instances'][self::ALPHA]['collections'];
        $c['transactions']['pages'][0]['data'][1]['x_unmapped_flag'] = 'kept-a';
        $c['transactions']['pages'][0]['data'][1]['x_nested'] = ['n' => 'kept-b', 'list' => [1, null, true]];
        $c['transactions']['pages'][0]['data'][1]['created_at'] = '2026-01-10T20:00:00-03:00';
        $c['transactions']['pages'][0]['data'][1]['updated_at'] = '2026-01-10 21:00:00';
        $c['items']['pages'][0]['data'][0]['purchase_price'] = null;
        $c['items']['pages'][0]['data'][0]['enabled'] = false;
        unset($c['items']['pages'][0]['data'][0]['sale_price']);
        $c['contacts']['pages'][0]['data'][0]['deleted_at'] = '2026-01-12T00:00:00+00:00';
        $c['bills']['pages'][0]['data'][0]['totals'] = ['data' => [['code' => 'sub_total', 'amount' => '10.50']]];
        $c['bills']['pages'][0]['data'][0]['amount'] = ['unexpected' => 'shape'];
        unset($c);
        $converted = $this->converter->convert($bundle, self::evidence());

        $tx = self::records($converted, self::ALPHA, 'settlements')[1];
        $this->assertSame('preserved_unmapped', $tx['fields']['unmapped']['status']);
        $this->assertSame(['x_unmapped_flag' => 'kept-a', 'x_nested' => ['n' => 'kept-b', 'list' => [1, null, true]]],
            $tx['fields']['unmapped']['fields']);
        $this->assertSame('2026-01-10T23:00:00Z', $tx['createdAt']);
        $this->assertNull($tx['updatedAt']);
        $this->assertSame('none', self::records($converted, self::BETA, 'settlements')[0]['fields']['unmapped']['status']);

        $item = self::records($converted, self::ALPHA, 'items')[0];
        $this->assertSame([], $item['money']);
        $this->assertSame(['sale_price' => 'absent', 'purchase_price' => 'null'], $item['fields']['absent']);
        $this->assertSame('archived', $item['state']);
        $this->assertSame('deleted', self::records($converted, self::ALPHA, 'contacts')[0]['state']);
        $this->assertSame('active', self::records($converted, self::ALPHA, 'contacts')[1]['state']);

        $bill = self::records($converted, self::ALPHA, 'bills')[0];
        $this->assertSame('partial', $bill['fields']['observed']['status']);
        $this->assertSame([], $bill['money']);
        $this->assertSame(['amount' => 'unsupported'], $bill['fields']['absent']);
        $this->assertSame(['unexpected' => 'shape'], $bill['fields']['unmapped']['fields']['amount']);
        $this->assertSame(['data' => [['code' => 'sub_total', 'amount' => '10.50']]],
            $bill['fields']['unmapped']['fields']['totals']);
        $this->assertSame('complete', $converted['inspection']['status']);
    }

    public function testSourceIdentityIsCallerSuppliedAndStableAcrossRosterChanges(): void {
        $full = $this->converter->convert(self::bundle(), self::evidence());
        $bundle = self::bundle();
        unset($bundle['instances'][self::BETA]);
        $evidence = self::evidence();
        unset($evidence['money'][self::BETA]);
        $alphaOnly = $this->converter->convert($bundle, $evidence);
        $this->assertSame($full['inspection']['sourceIdentity'], $alphaOnly['inspection']['sourceIdentity']);
        $replay = (new BundleValidator())->inspect($alphaOnly['manifest'], $alphaOnly['chunks'],
            $alphaOnly['artifacts'], null, $full['inspection']);
        $this->assertSame(15, $replay['unchanged']);
        $this->assertSame(0, $replay['absentFromSnapshot']);
        $this->assertSame(0, $replay['conflicts']);
        // Long workspace labels never leak into the identity, and the identity must be explicit and bounded.
        $labels = [];
        $bundle = self::bundle();
        $template = $bundle['instances'][self::ALPHA];
        $bundle['instances'] = [];
        $evidence = self::evidence();
        $evidence['money'] = [];
        foreach (['p', 'q', 'r'] as $letter) {
            $label = $letter . str_repeat('a', 49) . ':1';
            $labels[] = $label;
            $bundle['instances'][$label] = $template;
            $evidence['money'][$label] = self::evidence()['money'][self::ALPHA];
        }
        $converted = $this->converter->convert($bundle, $evidence);
        $manifest = json_decode($converted['manifest'], true, 32, JSON_THROW_ON_ERROR);
        $this->assertSame($labels, array_column($manifest['workspaces'], 'id'));
        $this->assertSame('synthetic-akaunting', $converted['inspection']['sourceIdentity']['instanceId']);
        foreach ([str_repeat('a', 129), 'bad id', '', 7, null] as $invalid) {
            $this->expectCode('akaunting_invalid_evidence', fn() => $this->converter->convert(self::bundle(),
                self::evidence(['instanceId' => $invalid])));
        }
        $missing = self::evidence();
        unset($missing['instanceId']);
        $this->expectCode('akaunting_invalid_evidence', fn() => $this->converter->convert(self::bundle(), $missing));
    }

    public function testSnapshotIdOutsideTheWireFormatIsRejectedExplicitly(): void {
        $bundle = self::bundle();
        $bundle['snapshotId'] = 'rest/2026-12-02';
        $this->expectCode('akaunting_snapshot_id_unsupported', fn() => $this->converter->convert($bundle,
            self::evidence(['snapshotId' => 'rest/2026-12-02'])));
        $bundle['snapshotId'] = 'rest-2026-12-02';
        $converted = $this->converter->convert($bundle, self::evidence(['snapshotId' => 'rest-2026-12-02']));
        $this->assertSame('complete', $converted['inspection']['status']);
    }

    public function testBillLineMoneyMustAgreeWithTheParentBillCurrency(): void {
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0]['currency_code'] = 'EUR';
        $evidence = self::evidence();
        $evidence['money'][self::ALPHA]['bills']['currency'] = 'EUR';
        $this->expectCode('akaunting_currency_mismatch', fn() => $this->converter->convert($bundle, $evidence));
        $evidence['money'][self::ALPHA]['bill_lines']['currency'] = 'EUR';
        $line = self::records($this->converter->convert($bundle, $evidence), self::ALPHA, 'bill_lines')[0];
        $this->assertSame('EUR', $line['money'][0]['currency']);
        $this->assertSame('525', $line['money'][0]['minor']);
        // A parent without a verifiable currency cannot vouch for line money.
        $bundle = self::bundle();
        $row = &$bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0];
        unset($row['currency_code']);
        $row['amount'] = null;
        unset($row);
        $this->expectCode('akaunting_currency_mismatch', fn() => $this->converter->convert($bundle, self::evidence()));
    }

    public function testTransactionIdentityIsStableWhenItsBillLinkChanges(): void {
        $pinned = ['versions' => [self::ALPHA => ['transactions' => ['2' => 'v-2']]]];
        $before = $this->converter->convert(self::bundle(), self::evidence($pinned));
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][1]['document_id'] = 1;
        $after = $this->converter->convert($bundle, self::evidence($pinned));
        $this->assertSame(array_keys($before['inspection']['recordIndex']), array_keys($after['inspection']['recordIndex']));
        $tx = self::records($after, self::ALPHA, 'settlements')[1];
        $this->assertContains(['workspaceId' => self::ALPHA, 'resource' => 'bills', 'id' => '1',
            'role' => 'bill', 'type' => 'parent'], $tx['references']);
        $replay = (new BundleValidator())->inspect($after['manifest'], $after['chunks'], $after['artifacts'], null,
            $before['inspection']);
        $this->assertSame(1, $replay['conflicts']);
        $this->assertSame(0, $replay['absentFromSnapshot']);
        $this->assertSame(29, $replay['unchanged']);
    }

    public function testChunksRespectTheByteLimitAndPreserveRecordOrder(): void {
        $bundle = self::bundle();
        $contacts = [];
        for ($i = 1; $i <= 250; ++$i) {
            $contacts[] = ['id' => $i, 'name' => 'Synthetic contact ' . $i, 'type' => 'vendor',
                'x_note' => str_repeat('n', 4000)];
        }
        $bundle['instances'][self::ALPHA]['collections']['contacts'] = self::single($contacts);
        $converted = $this->converter->convert($bundle, self::evidence());
        $this->assertSame('complete', $converted['inspection']['status']);
        $manifest = json_decode($converted['manifest'], true, 32, JSON_THROW_ON_ERROR);
        $parts = array_values(array_filter($manifest['chunks'],
            static fn(array $d): bool => $d['workspaceId'] === self::ALPHA && $d['resource'] === 'contacts'));
        $this->assertGreaterThan(1, count($parts));
        foreach ($parts as $desc) {
            // Headroom for the longest ID BundleRepacker can assign.
            $this->assertLessThanOrEqual(1048576 - 3, $desc['bytes']);
            $this->assertLessThanOrEqual(250, $desc['count']);
        }
        $ids = array_map(static fn(array $r): string => $r['id'], self::records($converted, self::ALPHA, 'contacts'));
        $this->assertSame(array_map('strval', range(1, 250)), $ids);
        $repacked = $this->converter->repartition($converted, 50);
        $after = (new BundleValidator())->inspect($repacked['manifest'], $repacked['chunks'], $repacked['artifacts'],
            null, $converted['inspection']);
        $this->assertSame($converted['inspection']['recordIndex'], $after['recordIndex']);
    }

    public function testRepartitionIsLosslessAndKeepsIdenticalIndex(): void {
        $converted = $this->converter->convert(self::bundle(), self::evidence());
        $repacked = $this->converter->repartition($converted, 1);
        $this->assertGreaterThan(count($converted['chunks']), count($repacked['chunks']));
        $after = (new BundleValidator())->inspect($repacked['manifest'], $repacked['chunks'], $repacked['artifacts'],
            null, $converted['inspection']);
        $this->assertSame($converted['inspection']['recordIndex'], $after['recordIndex']);
        $this->assertSame(30, $after['unchanged']);
        $this->assertSame(0, $after['conflicts']);
    }

    public function testModifiedContentChangesHashAndIsAConflictAgainstPreviousInventory(): void {
        $versions = ['versions' => [self::ALPHA => ['transactions' => ['1' => 'v-1']]]];
        $before = $this->converter->convert(self::bundle(), self::evidence($versions));
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0]['amount'] = '123.46';
        $after = $this->converter->convert($bundle, self::evidence($versions));
        $key = 'synthetic-alpha:1/settlements/1';
        $this->assertSame('v-1', $after['inspection']['recordIndex'][$key]['version']);
        $this->assertNotSame($before['inspection']['recordIndex'][$key]['sha256'],
            $after['inspection']['recordIndex'][$key]['sha256']);
        $replay = (new BundleValidator())->inspect($after['manifest'], $after['chunks'], $after['artifacts'],
            null, $before['inspection']);
        $this->assertSame(1, $replay['conflicts']);
        $this->assertSame(29, $replay['unchanged']);
        $this->assertFalse($replay['applyAuthorized']);
        // Without pinned evidence the version is derived from the observed row, never invented.
        $derived = $this->converter->convert($bundle, self::evidence());
        $this->assertStringStartsWith('row-', $derived['inspection']['recordIndex'][$key]['version']);
    }

    public function testMissingRelationsAreRejected(): void {
        foreach ([
            'bills' => ['bills', 0],
            'accounts' => ['accounts', 0],
            'contacts' => ['contacts', 1],
        ] as $name => [$collection, $row]) {
            $bundle = self::bundle();
            $page = &$bundle['instances'][self::ALPHA]['collections'][$collection]['pages'][0];
            array_splice($page['data'], $row, 1);
            $page['total'] = count($page['data']);
            unset($page);
            $this->expectCode('akaunting_missing_reference', fn() => $this->converter->convert($bundle, self::evidence()));
        }
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['bills']['pages'][0]['data'][0]['items']['data'][0]['item_id'] = 9;
        $this->expectCode('akaunting_missing_reference', fn() => $this->converter->convert($bundle, self::evidence()));
    }

    public function testAbsentAmountIsNeverZero(): void {
        $bundle = self::bundle();
        unset($bundle['instances'][self::BETA]['collections']['transactions']['pages'][0]['data'][1]['amount']);
        $converted = $this->converter->convert($bundle, self::evidence());
        $record = self::records($converted, self::BETA, 'settlements')[1];
        $this->assertSame([], $record['money']);
        $this->assertSame(['amount' => 'absent'], $record['fields']['absent']);
        $bundle['instances'][self::BETA]['collections']['transactions']['pages'][0]['data'][1]['amount'] = '0.00';
        $zero = self::records($this->converter->convert($bundle, self::evidence()), self::BETA, 'settlements')[1];
        $this->assertSame('0', $zero['money'][0]['minor']);
    }

    public function testPrecisionNumericAndCurrencyEvidenceAreEnforced(): void {
        $cases = [
            'akaunting_money_excess_precision' => '12.345',
            'akaunting_money_not_numeric' => '1e3',
            'akaunting_money_inexact' => 12.5,
        ];
        foreach ($cases as $code => $value) {
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0]['amount'] = $value;
            $this->expectCode($code, fn() => $this->converter->convert($bundle, self::evidence()), '12.345');
        }
        foreach (['abc', '1,5', '', '+5.00', '5.', '.5'] as $value) {
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0]['amount'] = $value;
            $this->expectCode('akaunting_money_not_numeric', fn() => $this->converter->convert($bundle, self::evidence()));
        }
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0]['currency_code'] = 'EUR';
        $this->expectCode('akaunting_currency_mismatch', fn() => $this->converter->convert($bundle, self::evidence()));

        $evidence = self::evidence();
        $evidence['money'][self::ALPHA]['transactions']['currency'] = 'EUR';
        $this->expectCode('akaunting_currency_mismatch', fn() => $this->converter->convert(self::bundle(), $evidence));
        $evidence = self::evidence();
        unset($evidence['money'][self::ALPHA]['transactions']);
        $this->expectCode('akaunting_money_evidence_missing', fn() => $this->converter->convert(self::bundle(), $evidence));
        $evidence = self::evidence();
        $evidence['money'][self::ALPHA]['transactions']['scale'] = 1;
        $this->expectCode('akaunting_money_excess_precision', fn() => $this->converter->convert(self::bundle(), $evidence));
        $evidence = self::evidence();
        $evidence['money'][self::ALPHA]['transactions']['scale'] = 12;
        $this->expectCode('akaunting_invalid_evidence', fn() => $this->converter->convert(self::bundle(), $evidence));
        // A larger verified scale stays exact: 123.45 at scale 3 is 123450.
        $evidence = self::evidence();
        $evidence['money'][self::ALPHA]['transactions']['scale'] = 3;
        $converted = $this->converter->convert(self::bundle(), $evidence);
        $this->assertSame('123450', self::records($converted, self::ALPHA, 'settlements')[0]['money'][0]['minor']);
    }

    public function testEvidenceMustMatchTheBundleAndBeUsed(): void {
        foreach ([['snapshotId', 'other'], ['cutoff', '2026-12-02T23:23:02Z']] as [$key, $value]) {
            $this->expectCode('akaunting_invalid_evidence',
                fn() => $this->converter->convert(self::bundle(), self::evidence([$key => $value])));
        }
        $this->expectCode('akaunting_invalid_evidence',
            fn() => $this->converter->convert(self::bundle(), ['snapshotId' => self::SNAPSHOT, 'cutoff' => self::CUTOFF]));
        $this->expectCode('akaunting_invalid_evidence', fn() => $this->converter->convert(self::bundle(),
            self::evidence(['versions' => [self::ALPHA => ['transactions' => ['99' => 'v-1']]]])));
        $this->expectCode('akaunting_invalid_evidence', fn() => $this->converter->convert(self::bundle(),
            self::evidence(['money' => ['other:1' => ['transactions' => ['currency' => 'USD', 'scale' => 2]]]])));
    }

    public function testEmptyOnlyResourcesRejectRowsAndUnavailableIsNeverEmpty(): void {
        foreach (['invoices', 'taxes', 'transfers', 'reconciliations'] as $resource) {
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections'][$resource] = self::single([['id' => 1]]);
            $this->expectCode('akaunting_collection_unsupported', fn() => $this->converter->convert($bundle, self::evidence()));
        }
        $bundle = self::bundle();
        unset($bundle['instances'][self::ALPHA]['collections']['invoices']);
        $converted = $this->converter->convert($bundle, self::evidence());
        $this->assertSame('unavailable', $converted['unavailable'][self::ALPHA]['invoices']);
        $manifest = json_decode($converted['manifest'], true, 32, JSON_THROW_ON_ERROR);
        $alpha = array_column(array_column($manifest['workspaces'], 'resources', 'id')[self::ALPHA], 'status', 'resource');
        $this->assertArrayNotHasKey('invoices', $alpha);
        $beta = array_column(array_column($manifest['workspaces'], 'resources', 'id')[self::BETA], 'status', 'resource');
        $this->assertSame('empty', $beta['invoices']);

        foreach (['contacts' => 'akaunting_collection_unavailable'] as $resource => $code) {
            $bundle = self::bundle();
            unset($bundle['instances'][self::ALPHA]['collections'][$resource]);
            $this->expectCode($code, fn() => $this->converter->convert($bundle, self::evidence()));
        }
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['accounts']['pages'][0]['next'] = 'missing';
        $this->expectCode('akaunting_collection_truncated', fn() => $this->converter->convert($bundle, self::evidence()));
    }

    public function testBareAndCrossInstanceIdentitiesAreRejected(): void {
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0]['contact_id'] = 'synthetic-beta:1:contacts:1';
        $this->expectCode('akaunting_collection_invalid_response', fn() => $this->converter->convert($bundle, self::evidence()));
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['transactions']['pages'][0]['data'][0]['company_id'] = 2;
        $this->expectCode('akaunting_collection_invalid_response', fn() => $this->converter->convert($bundle, self::evidence()));

        $artifact = ['workspaceId' => self::ALPHA, 'record' => '1', 'role' => 'evidence',
            'mediaType' => 'text/plain', 'bytes' => 'synthetic'];
        $this->expectCode('akaunting_artifact_reference_invalid', fn() => $this->converter->convert(self::bundle(),
            self::evidence(['artifacts' => ['bare' => $artifact]])));
        $this->expectCode('akaunting_artifact_scope_mismatch', fn() => $this->converter->convert(self::bundle(),
            self::evidence(['artifacts' => ['cross' => ['record' => 'synthetic-beta:1:bills:1'] + $artifact]])));
        $this->expectCode('akaunting_artifact_scope_mismatch', fn() => $this->converter->convert(self::bundle(),
            self::evidence(['artifacts' => ['foreign' => ['record' => 'synthetic-gamma:1:bills:1'] + $artifact]])));
    }

    public function testUnsupportedProfilesAndFormatsAreRejected(): void {
        foreach ([['profile', 'akaunting-3.3.2-manual-csv'], ['profile', 'akaunting-3.3.2-manual-xlsx'],
            ['profile', 'unknown'], ['sourceVersion', '3.4.0'], ['sourceVersion', '3.3.1']] as [$key, $value]) {
            $bundle = self::bundle();
            $bundle[$key] = $value;
            $this->expectCode('akaunting_export_rejected', fn() => $this->converter->convert($bundle, self::evidence()));
        }
        $bundle = self::bundle();
        $bundle['format'] = 'csv';
        $this->expectCode('akaunting_export_rejected', fn() => $this->converter->convert($bundle, self::evidence()));
        $bundle = self::bundle();
        $bundle['instances']['1'] = $bundle['instances'][self::ALPHA];
        $this->expectCode('akaunting_export_rejected', fn() => $this->converter->convert($bundle, self::evidence()));
    }

    public function testSecretAndUnrepresentableFieldsAreRejectedWithoutEchoingValues(): void {
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['api_key'] = 'synthetic-secret-value';
        $this->expectCode('akaunting_secret_like_field', fn() => $this->converter->convert($bundle, self::evidence()),
            'synthetic-secret-value');
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['x_nested'] = ['password' => 'x'];
        $this->expectCode('akaunting_secret_like_field', fn() => $this->converter->convert($bundle, self::evidence()));
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['x_ratio'] = 1.5;
        $this->expectCode('akaunting_field_not_representable', fn() => $this->converter->convert($bundle, self::evidence()));
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['Bad-Key'] = 'x';
        $this->expectCode('akaunting_field_not_representable', fn() => $this->converter->convert($bundle, self::evidence()));
        $bundle = self::bundle();
        for ($i = 0; $i < 65; ++$i) {
            $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['x_extra_' . $i] = 'v';
        }
        $this->expectCode('invalid_interchange_fields', fn() => $this->converter->convert($bundle, self::evidence()));
        $bundle = self::bundle();
        $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['x_long'] = str_repeat('a', 4097);
        $this->expectCode('akaunting_field_not_representable', fn() => $this->converter->convert($bundle, self::evidence()));
    }

    public function testAuthorizedArtifactBytesArePreservedAndVerified(): void {
        $bytes = "Synthetic evidence\n\x00\x01\xff";
        $entry = ['workspaceId' => self::ALPHA, 'record' => 'synthetic-alpha:1:transactions:3', 'role' => 'receipt',
            'mediaType' => 'application/octet-stream', 'bytes' => $bytes, 'sha256' => hash('sha256', $bytes)];
        $converted = $this->converter->convert(self::bundle(), self::evidence(['artifacts' => ['receipt-1' => $entry]]));
        $this->assertSame(['receipt-1' => $bytes], $converted['artifacts']);
        $manifest = json_decode($converted['manifest'], true, 32, JSON_THROW_ON_ERROR);
        $this->assertSame([['id' => 'receipt-1', 'workspaceId' => self::ALPHA, 'bytes' => strlen($bytes),
            'sha256' => hash('sha256', $bytes), 'mediaType' => 'application/octet-stream']], $manifest['artifacts']);
        $this->assertSame([['id' => 'receipt-1', 'role' => 'receipt']],
            self::records($converted, self::ALPHA, 'settlements')[2]['artifacts']);
        $this->assertSame([], self::records($converted, self::BETA, 'settlements')[2]['artifacts']);
        $repacked = $this->converter->repartition($converted, 2);
        $this->assertSame($converted['artifacts'], $repacked['artifacts']);
        // The hash declaration is optional; the digest is always computed from the original bytes.
        unset($entry['sha256']);
        $noDeclared = $this->converter->convert(self::bundle(), self::evidence(['artifacts' => ['receipt-1' => $entry]]));
        $this->assertSame($converted['manifest'], $noDeclared['manifest']);
        // Attachment-only change is a content conflict for the same record.
        $changed = ['bytes' => 'other'] + $entry;
        $other = $this->converter->convert(self::bundle(), self::evidence(['artifacts' => ['receipt-1' => $changed]]));
        $replay = (new BundleValidator())->inspect($other['manifest'], $other['chunks'], $other['artifacts'], null,
            $converted['inspection']);
        $this->assertSame(1, $replay['conflicts']);
    }

    public function testNumericArtifactIdsStayStringsOnTheWire(): void {
        $bytes = 'synthetic numeric id evidence';
        $entry = ['workspaceId' => self::ALPHA, 'record' => 'synthetic-alpha:1:transactions:3', 'role' => 'receipt',
            'mediaType' => 'text/plain', 'bytes' => $bytes];
        $converted = $this->converter->convert(self::bundle(), self::evidence(['artifacts' => ['123' => $entry]]));
        $manifest = json_decode($converted['manifest'], true, 32, JSON_THROW_ON_ERROR);
        $this->assertSame('123', $manifest['artifacts'][0]['id']);
        $this->assertSame([['id' => '123', 'role' => 'receipt']],
            self::records($converted, self::ALPHA, 'settlements')[2]['artifacts']);
        $this->assertSame('complete', $converted['inspection']['status']);
        $this->assertSame($bytes, $converted['artifacts']['123']);
        $repacked = $this->converter->repartition($converted, 1);
        $this->assertSame($bytes, $repacked['artifacts']['123']);
    }

    public function testEmptyUnknownFieldShapeIsRejectedAndNonEmptyShapesArePreserved(): void {
        foreach ([[], ['a' => []], ['nested' => ['k' => []]]] as $value) {
            $bundle = self::bundle();
            $bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0]['x_meta'] = $value;
            $this->expectCode('akaunting_field_shape_ambiguous', fn() => $this->converter->convert($bundle, self::evidence()));
        }
        // Control: non-empty list and object keep their distinct wire shapes.
        $bundle = self::bundle();
        $row = &$bundle['instances'][self::ALPHA]['collections']['contacts']['pages'][0]['data'][0];
        $row['x_list'] = ['a', 'b'];
        $row['x_obj'] = ['k' => 'v'];
        unset($row);
        $converted = $this->converter->convert($bundle, self::evidence());
        $contact = self::records($converted, self::ALPHA, 'contacts')[0];
        $this->assertSame(['a', 'b'], $contact['fields']['unmapped']['fields']['x_list']);
        $this->assertSame(['k' => 'v'], $contact['fields']['unmapped']['fields']['x_obj']);
    }

    public function testDeclaredUnavailableNameCannotCollideWithEmittedResource(): void {
        $bundle = self::bundle();
        $bundle['unavailable'] = ['settlements'];
        $this->expectCode('akaunting_unavailable_name_ambiguous', fn() => $this->converter->convert($bundle, self::evidence()));
        // Control: an unambiguous declaration is still reported as missing_capability.
        $converted = $this->converter->convert(self::bundle(), self::evidence());
        $this->assertSame('missing_capability', $converted['unavailable'][self::ALPHA]['extension.example']);
        $this->assertArrayNotHasKey('settlements', $converted['unavailable'][self::ALPHA]);
    }

    /** Builds four authorized artifacts whose bytes plus the converted chunks total exactly MAX_BYTES - $headroom. */
    private function aggregateEvidence(int $chunkBytes, int $headroom): array {
        $full = 4194304;
        $big = str_repeat('a', $full);
        $last = str_repeat('b', $full - $chunkBytes - $headroom);
        $targets = ['agg-1' => [self::ALPHA, 'synthetic-alpha:1:transactions:1', $big],
            'agg-2' => [self::ALPHA, 'synthetic-alpha:1:transactions:2', $big],
            'agg-3' => [self::ALPHA, 'synthetic-alpha:1:transactions:3', $big],
            'agg-4' => [self::BETA, 'synthetic-beta:1:transactions:1', $last]];
        $artifacts = [];
        foreach ($targets as $id => [$workspace, $record, $bytes]) {
            $artifacts[$id] = ['workspaceId' => $workspace, 'record' => $record, 'role' => 'receipt',
                'mediaType' => 'application/octet-stream', 'bytes' => $bytes];
        }
        return self::evidence(['artifacts' => $artifacts]);
    }

    public function testRepartitioningCanOverflowTheAggregateByteLimitEvenWithUnchangedChunkCount(): void {
        // Pass 1 only measures the chunk bytes; artifact bytes never change chunk content.
        $probe = $this->converter->convert(self::bundle(), $this->aggregateEvidence(0, 4194303));
        $chunkBytes = array_sum(array_map('strlen', $probe['chunks']));
        $chunkCount = count($probe['chunks']);
        // The validator also counts the manifest; measure it with a 7-digit artifact size as in the final bundles.
        $sized = $this->converter->convert(self::bundle(), $this->aggregateEvidence($chunkBytes, 262144));
        $chunkBytes += strlen($sized['manifest']);
        unset($probe, $sized);
        $this->assertLessThan(256, $chunkCount);

        // Exactly at the 16 MiB aggregate limit the converted bundle is still complete ...
        $atLimit = $this->converter->convert(self::bundle(), $this->aggregateEvidence($chunkBytes, 0));
        $this->assertSame('complete', $atLimit['inspection']['status']);
        $this->assertSame(16777216, $chunkBytes + array_sum(array_map('strlen', $atLimit['artifacts'])));
        $this->assertSame(16777216, strlen($atLimit['manifest']) + array_sum(array_map('strlen', $atLimit['chunks']))
            + array_sum(array_map('strlen', $atLimit['artifacts'])));
        // ... but longer repacked IDs push the same 250-record layout over it, below 256 chunks.
        $this->expectCode('interchange_bundle_limit', fn() => $this->converter->repartition($atLimit, 250));
        unset($atLimit);

        // Control: with headroom for the longer IDs the identical layout repartitions losslessly.
        $headroom = $this->converter->convert(self::bundle(), $this->aggregateEvidence($chunkBytes, 4096));
        $repacked = $this->converter->repartition($headroom, 250);
        $this->assertSame($chunkCount, count($repacked['chunks']));
        $after = (new BundleValidator())->inspect($repacked['manifest'], $repacked['chunks'], $repacked['artifacts'],
            null, $headroom['inspection']);
        $this->assertSame($headroom['inspection']['recordIndex'], $after['recordIndex']);
        $this->assertSame(0, $after['conflicts']);
    }

    public function testMissingCorruptAndUnreferencedArtifactsAreRejected(): void {
        $bytes = 'synthetic';
        $entry = ['workspaceId' => self::ALPHA, 'record' => 'synthetic-alpha:1:transactions:3', 'role' => 'receipt',
            'mediaType' => 'text/plain', 'bytes' => $bytes];
        $cases = [
            'akaunting_artifact_missing_content' => [['bytes' => null] + $entry, ['bytes' => ''] + $entry],
            'akaunting_artifact_hash_mismatch' => [['sha256' => hash('sha256', 'tampered')] + $entry],
            'akaunting_artifact_hash_invalid' => [['sha256' => 'ABC'] + $entry],
            'akaunting_artifact_unreferenced' => [['record' => 'synthetic-alpha:1:transactions:99'] + $entry,
                ['record' => 'synthetic-alpha:1:bills:2'] + $entry],
            'akaunting_artifact_media_type_invalid' => [['mediaType' => 'Not A Type'] + $entry],
            'akaunting_artifact_reference_invalid' => [['role' => 'Bad Role'] + $entry,
                array_diff_key($entry, ['bytes' => 1]), ['extra' => 'x'] + $entry],
        ];
        foreach ($cases as $code => $variants) {
            foreach ($variants as $variant) {
                $this->expectCode($code, fn() => $this->converter->convert(self::bundle(),
                    self::evidence(['artifacts' => ['receipt-1' => $variant]])), 'tampered');
            }
        }
        $this->expectCode('akaunting_artifact_reference_invalid', fn() => $this->converter->convert(self::bundle(),
            self::evidence(['artifacts' => ['bad id!' => $entry]])));
    }
}
