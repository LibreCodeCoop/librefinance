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
            'quantity' => 1, 'tax_evidence' => 'none'], ...$over], [self::brl('unit_price', $unit), self::brl('discount', '0')],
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
    private function build(string $manifestText, array $chunks, string $ws, ?array $bound = null,
        array $artifacts = []): array {
        $report = (new BundleValidator())->inspectVerified($manifestText, $chunks, $artifacts);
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

    /** Recording connection exposing only the transaction calls of the IDBConnection API. */
    private static function recorder(bool $open = true): object {
        return new class($open) {
            /** @var list<string> */
            public array $calls = [];
            public function __construct(private bool $open) {}
            public function beginTransaction(): void { $this->calls[] = 'begin'; }
            public function commit(): void { $this->calls[] = 'commit'; }
            public function rollBack(): void { $this->calls[] = 'rollback'; }
            public function inTransaction(): bool { return $this->open; }
        };
    }

    private function atomically(object $db, callable $work): array {
        $service = (new ReflectionClass(NeutralBundleImportService::class))->newInstanceWithoutConstructor();
        return (new ReflectionMethod(NeutralBundleImportService::class, 'atomically'))->invoke($service, $work, $db);
    }

    public function testFailedEffectsRunRollsBackExplicitlyAndRethrowsTheOriginalError(): void {
        $db = self::recorder();
        try {
            $this->atomically($db, static function (): array {
                throw new DomainException('journal_posting_not_found');
            });
            self::fail('failure swallowed');
        } catch (DomainException $e) {
            self::assertSame('journal_posting_not_found', $e->getMessage());
        }
        self::assertSame(['begin', 'rollback'], $db->calls);
    }

    public function testFailedCommitReleasesTheDriverTransactionAndKeepsTheOriginalError(): void {
        $db = new class {
            /** @var list<string> */
            public array $calls = [];
            public function beginTransaction(): void { $this->calls[] = 'begin'; }
            public function commit(): void { throw new DomainException('import_concurrent_change'); }
            public function rollBack(): void { $this->calls[] = 'rollback'; throw new \LogicException('no active transaction'); }
            public function inTransaction(): bool { return false; }
            public function executeStatement(string $sql): int { $this->calls[] = $sql; return 0; }
        };
        try {
            $this->atomically($db, static fn (): array => ['ok' => true]);
            self::fail('commit failure swallowed');
        } catch (DomainException $e) {
            self::assertSame('import_concurrent_change', $e->getMessage());
        }
        self::assertSame(['begin', 'rollback', 'ROLLBACK'], $db->calls);
    }

    public function testSuccessfulEffectsRunCommitsWithoutRollback(): void {
        $db = self::recorder();
        self::assertSame(['ok' => true], $this->atomically($db, static fn (): array => ['ok' => true]));
        self::assertSame(['begin', 'commit'], $db->calls);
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
        self::assertSame([['control' => 'bills_total', 'currency' => 'BRL', 'scale' => 2, 'minor' => '31050'],
            ['control' => 'accounts_current_balance', 'currency' => 'BRL', 'scale' => 2, 'minor' => '-250']], $mapped['controls']);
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

    /** @return array<string,mixed> */
    private static function lrec(string $id, string $kind, string $layout, array $fields, array $money = [],
        array $refs = []): array {
        return ['id' => $id, 'version' => 'v1', 'kind' => $kind, 'state' => 'active', 'createdAt' => null,
            'updatedAt' => null, 'money' => $money, 'references' => $refs, 'artifacts' => [],
            'fields' => ['layout' => $layout] + $fields];
    }

    /**
     * Hand-calculated: bill b1 total 11000, paid 4000, so 7000 is outstanding; payment p1 (posted
     * journal 5) of 7000 settles it exactly; transfer of 1500 moves cash to bank2.
     *
     * @return array<string,list<array<string,mixed>>>
     */
    private static function effectCompany(string $ws): array {
        $acct = static fn(string $id, string $code): array => self::lrec($id, 'master_data',
            'librefinance.neutral.account.v1', ['code' => $code, 'name' => 'Synthetic ' . $id,
                'account_kind' => 'bank', 'enabled' => true, 'balance_as_of' => '2026-01-31'],
            [self::brl('opening_balance', '0'), self::brl('current_balance', '0')]);
        $account = static fn(string $id): array => self::ref($ws, 'accounts', $id, 'account');
        $leg = static fn(string $id, string $acc, string $other, string $dir): array => self::lrec($id,
            'bank_evidence', 'librefinance.neutral.transfer_leg.v1', ['origin_id' => $id, 'date' => '2026-01-10',
                'direction' => $dir, 'description' => 'Synthetic transfer'], [self::brl('amount', '1500')],
            [$account($acc), self::ref($ws, 'transfer_legs', $other, 'counterpart')]);
        return [
            'accounts' => [$acct('cash', 'CX'), $acct('bank2', 'B2')],
            'contacts' => [self::lrec('vendor-1', 'master_data', 'librefinance.neutral.contact.v1',
                ['name' => 'Synthetic vendor', 'contact_kind' => 'vendor'])],
            'bills' => [self::lrec('b1', 'commercial_document', 'librefinance.neutral.bill.v1',
                ['number' => 'B-1', 'issue_on' => '2026-01-05', 'due_on' => '2026-02-05', 'status' => 'partial',
                    'country' => 'BR'], [self::brl('total', '11000'), self::brl('subtotal', '11000'),
                    self::brl('tax', '0'), self::brl('paid', '4000')],
                [self::ref($ws, 'contacts', 'vendor-1', 'supplier')])],
            'bill_lines' => [self::lrec('l1', 'commercial_document', 'librefinance.neutral.bill_line.v1',
                ['description' => 'Synthetic line', 'quantity' => '1', 'tax_evidence' => 'none'],
                [self::brl('unit_price', '11000'), self::brl('discount', '0')],
                [self::ref($ws, 'bills', 'b1', 'bill', 'parent')])],
            'movements' => [self::lrec('mv1', 'bank_evidence', 'librefinance.neutral.movement.v1',
                ['origin_id' => 'mv1', 'date' => '2026-01-12', 'direction' => 'out', 'description' => 'Synthetic payment'],
                [self::brl('amount', '7000')], [$account('cash')])],
            'transfer_legs' => [$leg('tl-out', 'cash', 'tl-in', 'out'), $leg('tl-in', 'bank2', 'tl-out', 'in')],
            'payments' => [
                self::lrec('p1', 'settlement', 'librefinance.neutral.payment.v1', ['origin_id' => 'p1',
                    'date' => '2026-01-12', 'counteraccount' => 'AP-1', 'posted_journal_id' => 5],
                    [self::brl('amount', '7000')], [$account('cash')]),
                self::lrec('p2', 'settlement', 'librefinance.neutral.payment.v1', ['origin_id' => 'p2',
                    'date' => '2026-01-13', 'counteraccount' => 'AP-1', 'posted_journal_id' => 6],
                    [self::brl('amount', '100')], [$account('cash')]),
            ],
            'settlements' => [self::lrec('s1', 'settlement', 'librefinance.neutral.settlement.v1',
                ['origin_id' => 's1', 'date' => '2026-01-12'], [self::brl('amount', '7000')],
                [self::ref($ws, 'bills', 'b1', 'document'), self::ref($ws, 'payments', 'p1', 'payment')])],
            'reconciliations' => [self::lrec('r1', 'bank_evidence', 'librefinance.neutral.reconciliation.v1',
                ['origin_id' => 'r1', 'date' => '2026-01-12', 'posted_journal_id' => 5, 'evidence' => 'Statement line 1'],
                [self::brl('amount', '7000')], [self::ref($ws, 'movements', 'mv1', 'movement'),
                    self::ref($ws, 'payments', 'p1', 'payment')])],
        ];
    }

    public function testMapsFinancialEffectLayoutsWithExplicitOriginsAndLeavesUnreferencedPaymentsUnresolved(): void {
        [$manifest, $chunks] = self::bundle(['co-a' => self::effectCompany('co-a')]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        $fx = $mapped['effects'];
        self::assertSame([['sourceId' => 'mv1', 'accountSourceId' => 'cash', 'type' => 'expense',
            'bookingDate' => '2026-01-12', 'amountMinor' => 7000, 'currency' => 'BRL',
            'description' => 'Synthetic payment']], $fx['movements']);
        self::assertSame([['sourceId' => 'tl-out', 'fromAccountSourceId' => 'cash', 'toAccountSourceId' => 'bank2',
            'bookingDate' => '2026-01-10', 'amountMinor' => 1500, 'currency' => 'BRL',
            'description' => 'Synthetic transfer']], $fx['transfers']);
        self::assertSame([['sourceId' => 's1', 'documentSourceId' => 'b1', 'paymentSourceId' => 'p1',
            'accountSourceId' => 'cash', 'journalId' => 5, 'counteraccount' => 'AP-1', 'bookingDate' => '2026-01-12',
            'paymentDate' => '2026-01-12', 'amountMinor' => 7000, 'currency' => 'BRL', 'scale' => 2]], $fx['settlements']);
        self::assertSame([['sourceId' => 'r1', 'movementSourceId' => 'mv1', 'journalId' => 5,
            'evidence' => 'Statement line 1', 'bookingDate' => '2026-01-12', 'amountMinor' => 7000,
            'currency' => 'BRL']], $fx['reconciliations']);
        self::assertSame([['resource' => 'payments', 'recordId' => 'p2', 'reasons' => ['payment_unreferenced']]],
            $fx['unresolved']);
        self::assertContains(['control' => 'settlement_net', 'currency' => 'BRL', 'scale' => 2, 'minor' => '-7000'],
            $mapped['controls']);
        // A bill settlement is an outflow: the signed net subtracts it, allocate() stays positive.
        self::assertSame(7000, $fx['settlements'][0]['amountMinor']);
        self::assertSame(['payments/p2/-'], self::codes($mapped, 'layout_unqualified'));
        // The settled document is importable: b1 is in the normalized bill batch (not withheld),
        // so the 7000 settlement targets a bill that exists with 11000 - 4000 outstanding.
        $bills = json_decode($mapped['batches'][1]['json'], true)['bills'];
        self::assertSame(['b1'], array_column($bills, 'sourceId'));
        self::assertSame($bills[0]['sourceId'], $fx['settlements'][0]['documentSourceId']);
        // Replay of the same bundle yields the same mapping hash (idempotent binding).
        self::assertSame($mapped['mappingHash'], $this->build($manifest, $chunks, 'co-a')['mappingHash']);
    }

    public function testDeliveredRecordsOfAnIncompleteEffectCollectionStayUnresolvedAndUnapplied(): void {
        $full = self::effectCompany('co-a');
        $mv2 = self::lrec('mv2', 'bank_evidence', 'librefinance.neutral.movement.v1',
            ['origin_id' => 'mv2', 'date' => '2026-01-13', 'direction' => 'in', 'description' => 'Synthetic receipt'],
            [self::brl('amount', '300')], [self::ref('co-a', 'accounts', 'cash', 'account')]);
        $resources = ['accounts' => $full['accounts'], 'movements' => [$full['movements'][0], $mv2]];
        [$manifest, $chunks] = self::bundle(['co-a' => $resources], 1);
        foreach (json_decode($manifest, true)['chunks'] as $d) {
            if ($d['resource'] === 'movements' && $d['count'] === 1) {
                $last = $d['id'];
            }
        }
        unset($chunks[$last]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        $fx = $mapped['effects'];
        self::assertNotSame([], $fx, 'delivered records of an incomplete collection are never dropped silently');
        self::assertSame([], $fx['movements']);
        self::assertSame([['resource' => 'movements', 'recordId' => 'mv1', 'reasons' => ['collection_incomplete']]],
            $fx['unresolved']);
    }

    public function testSettlementBeyondTheOutstandingDocumentIsNeverMapped(): void {
        $resources = self::effectCompany('co-a');
        $resources['payments'][0]['money'] = [self::brl('amount', '7001')];
        $resources['settlements'][0]['money'] = [self::brl('amount', '7001')];
        [$manifest, $chunks] = self::bundle(['co-a' => $resources]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertSame([], $mapped['effects']['settlements']);
        self::assertContains('settlements/s1/-', self::codes($mapped, 'layout_unqualified'));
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
        // Invoices are mapped since issue #400; legacy taxes remain an unsupported resource.
        $resources['taxes'] = [self::rec('inv-1', 'commercial_document', ['number' => 'S1'])];
        [$manifest, $chunks] = self::bundle(['co-a' => $resources],
            250, ['co-a' => ['settlements' => 'access_denied', 'payments' => 'unavailable']]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertSame(['payments/-/-', 'settlements/-/-'], self::codes($mapped, 'unavailable_collection'));
        self::assertSame(['taxes/-/-'], self::codes($mapped, 'unsupported_resource'));
        $states = array_column($mapped['coverage'], 'state', 'resource');
        self::assertSame('unsupported', $states['taxes']);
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
        // Absent paid evidence is never zero; the bill is withheld individually so it cannot
        // make the native planner mark the whole batch not ready. The explicit-zero bill stays.
        self::assertSame(['b1'], array_column($bills, 'sourceId'));
        self::assertSame(0, $bills[0]['paidMinor']);
        self::assertContains('bills/b2/status', self::codes($mapped, 'bill_payment_review_required'));
        $incompatible = self::codes($mapped, 'incompatible_bill_layout');
        self::assertContains('bills/b3/bill_lines', $incompatible, 'a bill without lines');
        self::assertContains('bills/b4/bill_lines', $incompatible, 'a bill with a mismatched line');
        self::assertContains('bill_lines/l4/unit_price', self::codes($mapped, 'currency_mismatch'));
    }

    /** @param array<string,array<string,list<array<string,mixed>>>> $workspaces @return array<string,mixed> */
    private function buildCompany(array $workspaces): array {
        [$manifest, $chunks] = self::bundle($workspaces);
        return $this->build($manifest, $chunks, 'co-a');
    }

    public function testBillSourceEvidenceIsCarriedExactlyAndLegacyRowsKeepTheirShape(): void {
        $resources = self::company('co-a');
        $legacy = $this->buildCompany(['co-a' => $resources]);
        $legacyBills = json_decode($legacy['batches'][1]['json'], true)['bills'];
        foreach (['sourceNumber', 'notes', 'orderReference'] as $key) {
            self::assertArrayNotHasKey($key, $legacyBills[0], 'a legacy payload keeps the exact previous row shape');
        }
        $markup = '<script>alert(1)</script> & "quoted"';
        $resources['bills'][0] = self::bill('co-a', 'b1', 'nb-1', '30000', 'vendor-1', [
            'source_number' => ' Original-Nº 0042/a ', 'notes' => $markup,
            'order_reference' => 'po-9001', 'order_reference_verified' => true]);
        $mapped = $this->buildCompany(['co-a' => $resources]);
        $bill = json_decode($mapped['batches'][1]['json'], true)['bills'][0];
        self::assertSame('NB-1', $bill['number'], 'the native number is never rewritten from the evidence');
        self::assertSame(' Original-Nº 0042/a ', $bill['sourceNumber'], 'no trimming or case-folding');
        self::assertSame($markup, $bill['notes']);
        self::assertSame('po-9001', $bill['orderReference']);
        // Notes over several lines and longer than the former 1000 characters are kept exactly.
        $notes = "Cooperado: A, CPF: 1, Valor: R$ 1,00\n\t" . str_repeat('y', 3000);
        $resources['bills'][0] = self::bill('co-a', 'b1', 'nb-1', '30000', 'vendor-1', ['notes' => $notes]);
        $bill = json_decode($this->buildCompany(['co-a' => $resources])['batches'][1]['json'], true)['bills'][0];
        self::assertSame($notes, $bill['notes']);
    }

    public function testRoundingAdjustmentBecomesOneSourcelessLineAndInvalidOnesWithholdTheBill(): void {
        $resources = self::company('co-a');
        $base = json_decode($this->buildCompany(['co-a' => $resources])['batches'][1]['json'], true)['bills'][0];
        $label = 'Ajuste de arredondamento (Akaunting)';
        foreach ([1, -1] as $adjust) {
            $resources['bills'][0] = self::bill('co-a', 'b1', 'nb-1', (string)(30000 + $adjust), 'vendor-1', [
                'rounding_adjustment_minor' => $adjust, 'rounding_adjustment_description' => $label]);
            $mapped = $this->buildCompany(['co-a' => $resources]);
            self::assertSame(['verified' => 3, 'mapped' => 3, 'withheld' => 0], $mapped['records']['bill_lines'],
                'the generated line is not a source record');
            $bill = json_decode($mapped['batches'][1]['json'], true)['bills'][0];
            self::assertSame('b1', $bill['sourceId']);
            self::assertSame(30000 + $adjust, $bill['totalMinor']);
            self::assertSame($base['lines'], array_slice($bill['lines'], 0, count($base['lines'])),
                'source lines are unchanged');
            self::assertSame(['sourceId' => null, 'description' => $label, 'quantity' => $adjust,
                'unitPriceMinor' => 1, 'discountMinor' => 0, 'taxRuleSourceIds' => []], end($bill['lines']));
        }
        foreach ([[2, $label], [1, null], [0, $label], [1, '']] as [$adjust, $text]) {
            $resources['bills'][0] = self::bill('co-a', 'b1', 'nb-1', '30001', 'vendor-1', array_filter([
                'rounding_adjustment_minor' => $adjust, 'rounding_adjustment_description' => $text],
                static fn($v): bool => $v !== null));
            $mapped = $this->buildCompany(['co-a' => $resources]);
            $bills = json_decode($mapped['batches'][1]['json'] ?? '{"bills":[]}', true)['bills'] ?? [];
            self::assertNotContains('b1', array_column($bills, 'sourceId'), json_encode([$adjust, $text]));
        }
    }

    public function testArchivedDocumentKeepsItsDeletionInstantAndOtherwiseMapsLikeTheLiveRow(): void {
        $resources = self::company('co-a');
        $resources['bills'][0] = self::bill('co-a', 'b1', 'nb-1', '30000', 'vendor-1');
        $live = json_decode($this->buildCompany(['co-a' => $resources])['batches'][1]['json'], true)['bills'][0];
        self::assertArrayNotHasKey('sourceDeletedAt', $live, 'a live row keeps its exact previous shape');
        $archive = static function (array $resources, array $observed, string $state = 'archived',
            string $lineState = 'archived'): array {
            $resources['bills'][0] = ['state' => $state] + self::bill('co-a', 'b1', 'nb-1', '30000', 'vendor-1', $observed);
            foreach ($resources['bill_lines'] as $k => $line) {
                if (in_array('b1', array_column($line['references'], 'id'), true)) {
                    $resources['bill_lines'][$k] = ['state' => $lineState] + $line;
                }
            }
            return $resources;
        };
        $mapped = $this->buildCompany(['co-a' => $archive($resources, ['source_deleted_at' => '2025-12-01T10:20:30Z'])]);
        $bill = json_decode($mapped['batches'][1]['json'], true)['bills'][0];
        self::assertSame($live + ['sourceDeletedAt' => '2025-12-01T10:20:30Z'], $bill);
        $withheld = [
            'archived without its deletion instant' => [[], 'archived', 'archived', 'archived_without_deletion_instant'],
            'archived with an impossible instant' => [['source_deleted_at' => '2025-02-30T10:20:30Z'], 'archived', 'archived',
                'archived_without_deletion_instant'],
            'archived document with live lines' => [['source_deleted_at' => '2025-12-01T10:20:30Z'], 'archived', 'active',
                'line_state_mismatch'],
            'live document with archived lines' => [[], 'active', 'archived', 'line_state_mismatch'],
            'live document with a deletion instant' => [['source_deleted_at' => '2025-12-01T10:20:30Z'], 'active', 'active',
                'live_document_with_deletion_instant'],
            'deleted state is never imported' => [['source_deleted_at' => '2025-12-01T10:20:30Z'], 'deleted', 'deleted',
                'deleted'],
        ];
        foreach ($withheld as $case => [$observed, $state, $lineState, $detail]) {
            $mapped = $this->buildCompany(['co-a' => $archive($resources, $observed, $state, $lineState)]);
            $bills = json_decode($mapped['batches'][1]['json'] ?? '{"bills":[]}', true)['bills'] ?? [];
            self::assertNotContains('b1', array_column($bills, 'sourceId'), $case);
            self::assertContains($detail, array_column(array_filter($mapped['diagnostics'],
                static fn(array $x): bool => $x['resource'] === 'bills' && $x['recordId'] === 'b1'), 'detail'), $case);
        }
    }

    public function testUnverifiedOrderReferenceIsNotStoredAndInvalidEvidenceWithholdsTheBill(): void {
        $resources = self::company('co-a');
        $resources['bills'][0] = self::bill('co-a', 'b1', 'nb-1', '30000', 'vendor-1', [
            'order_reference' => 'PO-1']);
        $mapped = $this->buildCompany(['co-a' => $resources]);
        $bill = json_decode($mapped['batches'][1]['json'], true)['bills'][0];
        self::assertArrayNotHasKey('orderReference', $bill);
        $resources['bills'][0] = self::bill('co-a', 'b1', 'nb-1', '30000', 'vendor-1', [
            'source_number' => "bad\x00number"]);
        $mapped = $this->buildCompany(['co-a' => $resources]);
        self::assertContains('bills/b1/source_number', self::codes($mapped, 'unqualified_field'));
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

    public function testLongCategoryChainIsOrderedParentFirstAndBrokenChainsAreWithheld(): void {
        $depth = 3000;
        $id = static fn(int $k): string => sprintf('c%05d', 9000 - $k);
        $cats = [];
        for ($k = 0; $k < $depth; $k++) {
            $cats[] = self::rec($id($k), 'master_data', ['code' => 'C' . $k, 'name' => 'Cat ' . $k, 'kind' => 'expense'], [],
                $k === 0 ? [] : [self::ref('co-a', 'categories', $id($k - 1), 'parent_category')]);
        }
        // Control: a two-node cycle.
        // (a reference to an absent record is already rejected by BundleValidator)
        $cats[] = self::rec('y-1', 'master_data', ['code' => 'Y1', 'name' => 'Y1', 'kind' => 'expense'], [],
            [self::ref('co-a', 'categories', 'y-2', 'parent_category')]);
        $cats[] = self::rec('y-2', 'master_data', ['code' => 'Y2', 'name' => 'Y2', 'kind' => 'expense'], [],
            [self::ref('co-a', 'categories', 'y-1', 'parent_category')]);
        $outputs = [];
        foreach ([250, 20] as $per) {
            [$manifest, $chunks] = self::bundle(['co-a' => ['categories' => $cats]], $per);
            $mapped = $this->build($manifest, $chunks, 'co-a');
            $sourceIds = [];
            foreach ($mapped['batches'] as $batch) {
                foreach (json_decode($batch['json'], true)['categories'] ?? [] as $row) {
                    $sourceIds[] = $row['sourceId'];
                }
            }
            $expected = [];
            // Native chain limit: 47 ancestors without an account code, so 48 levels map.
            for ($k = 0; $k < 48; $k++) {
                $expected[] = $id($k);
            }
            self::assertSame($expected, $sourceIds, 'every level follows its parent up to the native limit');
            $over = self::codes($mapped, 'unresolved_reference');
            self::assertContains('categories/' . $id(48) . '/parent_category', $over);
            self::assertContains('categories/' . $id($depth - 1) . '/parent_category', $over);
            self::assertNotContains('categories/' . $id(47) . '/parent_category', $over);
            $unresolved = self::codes($mapped, 'unresolved_reference');
            self::assertContains('categories/y-1/parent_category', $unresolved);
            self::assertContains('categories/y-2/parent_category', $unresolved);
            $outputs[] = [array_column($mapped['batches'], 'sha256'), $mapped['mappingHash']];
        }
        self::assertSame($outputs[0], $outputs[1], 'same output after repartition');
    }

    public function testEveryUnqualifiedContactStaysIndividuallyVisibleBeyondOnePage(): void {
        $contacts = [];
        for ($i = 0; $i < 2001; $i++) {
            $contacts[] = self::contact(sprintf('v%05d', $i), ['kind' => null]);
        }
        [$manifest, $chunks] = self::bundle(['co-a' => ['contacts' => $contacts]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        // The review pages these 2001 diagnostics (2000 per page, diagnosticOffset).
        self::assertCount(2001, array_unique(self::codes($mapped, 'unqualified_field')));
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

    public function testDueBeforeIssueAndLineTotalMismatchAreWithheldPerBillWhilePeersMap(): void {
        $resources = self::company('co-a');
        $resources['bills'][] = self::bill('co-a', 'b3', 'nb-3', '500', 'vendor-1',
            ['issue_on' => '2026-01-05', 'due_on' => '2026-01-04']);
        $resources['bills'][] = self::bill('co-a', 'b4', 'nb-4', '101', 'vendor-1');
        $resources['bills'][] = self::bill('co-a', 'b5', 'nb-5', '700', 'vendor-1',
            ['issue_on' => '2026-01-05', 'due_on' => '2026-01-05']);
        $resources['bill_lines'][] = self::line('co-a', 'l4', 'b3', '500');
        $resources['bill_lines'][] = self::line('co-a', 'l5', 'b4', '100');
        $resources['bill_lines'][] = self::line('co-a', 'l6', 'b5', '700');
        [$manifest, $chunks] = self::bundle(['co-a' => $resources]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertContains('bills/b3/due_on', self::codes($mapped, 'unqualified_field'));
        self::assertContains('bills/b4/total', self::codes($mapped, 'incompatible_bill_layout'));
        self::assertSame(['b1', 'b2', 'b5'], self::sourceIds($mapped, 'bills'));
        // Same output after repartition.
        [$manifest2, $chunks2] = self::bundle(['co-a' => $resources], 1);
        self::assertSame($mapped['mappingHash'], $this->build($manifest2, $chunks2, 'co-a')['mappingHash']);
    }

    public function testDeliveredRecordsOfAnUnavailableCollectionStayCountedAsWithheld(): void {
        $resources = self::company('co-a');
        $resources['contacts'] = [self::contact('vendor-1'), self::contact('vendor-2')];
        [$manifest, $chunks] = self::bundle(['co-a' => $resources], 1);
        foreach (json_decode($manifest, true)['chunks'] as $d) {
            if ($d['resource'] === 'contacts' && $d['count'] === 1) {
                unset($chunks[$d['id']]);
                break;
            }
        }
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertSame(['verified' => 1, 'mapped' => 0, 'withheld' => 1], $mapped['records']['contacts']);
        // Control: complete bundle keeps verified equal to mapped.
        [$manifest, $chunks] = self::bundle(['co-a' => self::company('co-a')]);
        $ok = $this->build($manifest, $chunks, 'co-a');
        self::assertSame(['verified' => 1, 'mapped' => 1, 'withheld' => 0], $ok['records']['contacts']);
    }

    public function testIncompatibleParentKindIsWithheldWithDescendantsWhileValidCategoriesStay(): void {
        $cat = static fn(string $id, string $kind, ?string $parent): array => self::rec($id, 'master_data',
            ['code' => strtoupper($id), 'name' => $id, 'kind' => $kind], [],
            $parent === null ? [] : [self::ref('co-a', 'categories', $parent, 'parent_category')]);
        [$manifest, $chunks] = self::bundle(['co-a' => ['categories' => [
            $cat('inc-root', 'income', null), $cat('exp-child', 'expense', 'inc-root'),
            $cat('exp-grand', 'expense', 'exp-child'), $cat('other', 'expense', null),
            $cat('same-parent', 'expense', 'other'),
        ]]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertSame(['inc-root', 'other', 'same-parent'], self::sourceIds($mapped, 'categories'));
        $unresolved = self::codes($mapped, 'unresolved_reference');
        self::assertContains('categories/exp-child/parent_category', $unresolved);
        self::assertContains('categories/exp-grand/parent_category', $unresolved);
    }

    public function testChildOfUnmappedParentKeepsParentIdentityReasonAndNeverRewritesSourceCodeOrKind(): void {
        $cat = static fn(string $id, array $o, ?string $parent): array => self::rec($id, 'master_data', $o, [],
            $parent === null ? [] : [self::ref('co-a', 'categories', $parent, 'parent_category')]);
        [$manifest, $chunks] = self::bundle(['co-a' => ['categories' => [
            // Child sorts before its (valid) parent: ordering must still be parent first.
            $cat('a-ok-child', ['code' => 'OKCHILD', 'name' => 'Ok child', 'kind' => 'expense'], 'z-ok-parent'),
            $cat('z-ok-parent', ['code' => 'OKPARENT', 'name' => 'Ok parent', 'kind' => 'expense'], null),
            // Parent present in the source but with a code that is not a native key.
            $cat('bad-code-parent', ['code' => 'x', 'name' => 'Bad code', 'kind' => 'expense'], null),
            $cat('child-of-bad-code', ['code' => 'KID1', 'name' => 'Kid 1', 'kind' => 'expense'], 'bad-code-parent'),
            // Parent whose kind is neither income nor expense: never implicitly classified.
            $cat('other-parent', ['code' => 'OTHERP', 'name' => 'Other', 'kind' => 'other'], null),
            $cat('child-of-other', ['code' => 'KID2', 'name' => 'Kid 2', 'kind' => 'expense'], 'other-parent'),
        ]]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertSame(['z-ok-parent', 'a-ok-child'], self::sourceIds($mapped, 'categories'));
        $details = [];
        foreach ($mapped['diagnostics'] as $d) {
            if ($d['resource'] === 'categories') {
                $details[$d['code'] . '/' . $d['recordId'] . '/' . ($d['field'] ?? '-')] = $d['detail'];
            }
        }
        self::assertSame('source_code_not_native_key', $details['unqualified_field/bad-code-parent/code']);
        self::assertSame('category_kind_requires_nonfinancial_contract', $details['unqualified_field/other-parent/kind']);
        self::assertSame('parent_present_but_not_mapped',
            $details['unresolved_reference/child-of-bad-code/parent_category']);
        self::assertSame('parent_present_but_not_mapped',
            $details['unresolved_reference/child-of-other/parent_category']);
    }

    public function testDiscountAboveLineGrossAndQuantityAboveNativeLimitWithholdOnlyThatBill(): void {
        $resources = self::company('co-a');
        $resources['bills'][] = self::bill('co-a', 'b6', 'nb-6', '500', 'vendor-1');
        $resources['bills'][] = self::bill('co-a', 'b7', 'nb-7', '500', 'vendor-1');
        $resources['bills'][] = self::bill('co-a', 'b8', 'nb-8', '0', 'vendor-1');
        $resources['bill_lines'][] = self::line('co-a', 'l7a', 'b6', '1000', ['quantity' => '0001']);
        $resources['bill_lines'][] = self::line('co-a', 'l7b', 'b6', '500', ['quantity' => '0001']);
        $resources['bill_lines'][0 + count($resources['bill_lines']) - 1]['money'] = [
            self::brl('unit_price', '500'), self::brl('discount', '1000')];
        $resources['bill_lines'][] = self::line('co-a', 'l8', 'b7', '500');
        $resources['bill_lines'][] = self::line('co-a', 'l9', 'b8', '0');
        [$manifest, $chunks] = self::bundle(['co-a' => $resources]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertContains('bill_lines/l7b/discount', self::codes($mapped, 'incompatible_bill_layout'));
        self::assertNotContains('b6', self::sourceIds($mapped, 'bills'));
        self::assertContains('b1', self::sourceIds($mapped, 'bills'));
        self::assertContains('b7', self::sourceIds($mapped, 'bills'));
        // A full-gross discount (net zero) would fail native apply (paid >= total): withheld alone.
        self::assertNotContains('b8', self::sourceIds($mapped, 'bills'));
        self::assertContains('bills/b8/status', self::codes($mapped, 'bill_payment_review_required'));
    }

    public function testLineGrossAboveNativeLimitWithholdsOnlyThatBill(): void {
        $resources = self::company('co-a');
        $resources['bills'][] = self::bill('co-a', 'b6', 'nb-6', '9000000000000', 'vendor-1');
        $resources['bills'][] = self::bill('co-a', 'b7', 'nb-7', '500', 'vendor-1');
        $resources['bills'][] = self::bill('co-a', 'b8', 'nb-8', '9000000000000', 'vendor-1');
        $resources['bill_lines'][] = self::line('co-a', 'l6', 'b6', '9000000000000', ['quantity' => '2']);
        $resources['bill_lines'][count($resources['bill_lines']) - 1]['money'] = [
            self::brl('unit_price', '9000000000000'), self::brl('discount', '9000000000000')];
        $resources['bill_lines'][] = self::line('co-a', 'l7', 'b7', '500');
        // Control: quantity 1, unit 9e12, discount 0 still maps.
        $resources['bill_lines'][] = self::line('co-a', 'l8', 'b8', '9000000000000');
        [$manifest, $chunks] = self::bundle(['co-a' => $resources]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertContains('bill_lines/l6/unit_price', self::codes($mapped, 'incompatible_bill_layout'));
        self::assertNotContains('b6', self::sourceIds($mapped, 'bills'));
        self::assertContains('b7', self::sourceIds($mapped, 'bills'));
        self::assertContains('b8', self::sourceIds($mapped, 'bills'));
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

    public function testEffectsHashBindsManifestWorkspaceMappingSpaceAndEveryEffectSoAStalePlanIsRejected(): void {
        $service = (new ReflectionClass(NeutralBundleImportService::class))->newInstanceWithoutConstructor();
        $hash = new ReflectionMethod(NeutralBundleImportService::class, 'effectsHash');
        $effects = ['movements' => [['sourceId' => 'mv1', 'amountMinor' => 7000]], 'transfers' => [],
            'settlements' => [], 'reconciliations' => [], 'unresolved' => [], 'controls' => []];
        $base = ['manifestSha256' => str_repeat('a', 64), 'system' => 'generic', 'instanceId' => 'inst-1',
            'workspaceId' => 'co-a', 'mappingHash' => str_repeat('b', 64), 'effects' => $effects];
        $reference = $hash->invoke($service, 1, $base);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $reference);
        self::assertSame($reference, $hash->invoke($service, 1, $base), 'a replay keeps the same hash');
        $changedAmount = $effects;
        $changedAmount['movements'][0]['amountMinor'] = 7001;
        foreach ([[2, $base],
            [1, [...$base, 'manifestSha256' => str_repeat('e', 64)]],
            [1, [...$base, 'workspaceId' => 'co-b']],
            [1, [...$base, 'mappingHash' => str_repeat('f', 64)]],
            [1, [...$base, 'instanceId' => 'inst-2']],
            [1, [...$base, 'effects' => $changedAmount]],
        ] as [$space, $mapping]) {
            self::assertNotSame($reference, $hash->invoke($service, $space, $mapping));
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

    /** @return list<string> Origin IDs of one normalized section across all batches. */
    private static function sourceIds(array $mapped, string $section): array {
        $ids = [];
        foreach ($mapped['batches'] as $batch) {
            foreach (json_decode($batch['json'], true)[$section] ?? [] as $row) {
                $ids[] = $row['sourceId'];
            }
        }
        return $ids;
    }

    public function testDocumentCategoryIsCarriedForAnImportedCategoryOfTheDocumentKind(): void {
        $resources = self::company('co-a');
        $resources['categories'][] = self::rec('income-1', 'master_data',
            ['code' => 'INCOME', 'name' => 'Income', 'kind' => 'income']);
        $classified = [
            'b1' => 'a-child',   // expense leaf: carried
            'b2' => 'z-parent',  // parent of a-child: a historical document keeps it as the source had it
        ];
        foreach ($resources['bills'] as $i => $bill) {
            $resources['bills'][$i]['references'][] = self::ref('co-a', 'categories', $classified[$bill['id']], 'category');
        }
        $resources['bills'][] = self::bill('co-a', 'b3', 'nb-3', '500', 'vendor-1');
        $resources['bills'][2]['references'][] = self::ref('co-a', 'categories', 'income-1', 'category');
        $resources['bills'][] = self::bill('co-a', 'b4', 'nb-4', '700', 'vendor-1');
        // A delivered but withheld category (its code is not a native key) never classifies a bill.
        $resources['categories'][] = self::rec('withheld-1', 'master_data',
            ['code' => 'x', 'name' => 'Withheld', 'kind' => 'expense']);
        $resources['bills'][3]['references'][] = self::ref('co-a', 'categories', 'withheld-1', 'category');
        $resources['bills'][] = self::bill('co-a', 'b5', 'nb-5', '900', 'vendor-1');
        $resources['bill_lines'][] = self::line('co-a', 'l4', 'b3', '500');
        $resources['bill_lines'][] = self::line('co-a', 'l5', 'b4', '700');
        $resources['bill_lines'][] = self::line('co-a', 'l6', 'b5', '900');
        [$manifest, $chunks] = self::bundle(['co-a' => $resources]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        $bills = [];
        foreach ($mapped['batches'] as $batch) {
            foreach (json_decode($batch['json'], true)['bills'] ?? [] as $row) {
                $bills[$row['sourceId']] = $row;
            }
        }
        // Every bill keeps its financial evidence; an importable category of the right kind, leaf or parent,
        // classifies it.
        self::assertSame(['b1', 'b2', 'b3', 'b4', 'b5'], (static function (array $k): array { sort($k); return $k; })(array_keys($bills)));
        self::assertSame('a-child', $bills['b1']['categorySourceId'] ?? null);
        self::assertSame('z-parent', $bills['b2']['categorySourceId'] ?? null);
        foreach (['b3', 'b4', 'b5'] as $id) {
            self::assertArrayNotHasKey('categorySourceId', $bills[$id], $id);
        }
        $reasons = [];
        foreach ($mapped['diagnostics'] as $d) {
            if (($d['field'] ?? null) === 'category') {
                $reasons[$d['recordId']] = $d['detail'] ?? null;
            }
        }
        ksort($reasons);
        self::assertSame(['b3' => 'category_kind_mismatch',
            'b4' => 'target_unavailable_or_withheld'], $reasons);
    }

    public function testSeveralSupplierOrParentReferencesAreWithheldNeverPicked(): void {
        $resources = self::company('co-a');
        $resources['contacts'][] = self::contact('vendor-2');
        $resources['bills'][0]['references'][] = self::ref('co-a', 'contacts', 'vendor-2', 'contact');
        $resources['categories'][] = self::rec('m-other', 'master_data',
            ['code' => 'OTHER', 'name' => 'Other', 'kind' => 'expense']);
        $resources['categories'][0]['references'][] = self::ref('co-a', 'categories', 'm-other', 'parent_category');
        [$manifest, $chunks] = self::bundle(['co-a' => $resources]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        $ambiguous = self::codes($mapped, 'ambiguous_reference');
        self::assertContains('bills/b1/contact', $ambiguous);
        self::assertContains('categories/a-child/parent_category', $ambiguous);
        // Control: the bill with exactly one supplier reference is unchanged.
        self::assertSame(['b2'], self::sourceIds($mapped, 'bills'));
        self::assertSame(['m-other', 'z-parent'], self::sourceIds($mapped, 'categories'));
    }

    public function testALineWithSeveralBillParentsWithholdsEveryCandidateBill(): void {
        $resources = self::company('co-a');
        $resources['bill_lines'][2]['references'][] = self::ref('co-a', 'bills', 'b1', 'bill', 'parent');
        [$manifest, $chunks] = self::bundle(['co-a' => $resources]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertContains('bill_lines/l3/bill', self::codes($mapped, 'ambiguous_reference'));
        $incompatible = self::codes($mapped, 'incompatible_bill_layout');
        self::assertContains('bills/b1/bill_lines', $incompatible);
        self::assertContains('bills/b2/bill_lines', $incompatible);
        self::assertSame([], self::sourceIds($mapped, 'bills'));
    }

    public function testDraftAndCancelledBillsKeepTheirLifecycleStatus(): void {
        foreach (['draft', 'cancelled'] as $status) {
            $resources = self::company('co-a');
            $resources['bills'][0] = self::bill('co-a', 'b1', 'nb-1', '30000', 'vendor-1', ['status' => $status]);
            [$manifest, $chunks] = self::bundle(['co-a' => $resources]);
            $mapped = $this->build($manifest, $chunks, 'co-a');
            self::assertNotContains('bills/b1/status', self::codes($mapped, 'unqualified_field'), $status);
            self::assertSame(['b1', 'b2'], self::sourceIds($mapped, 'bills'), $status);
            $bills = json_decode($mapped['batches'][1]['json'], true)['bills'];
            self::assertSame([$status, 'open'], array_column($bills, 'status'), $status);
        }
    }

    public function testUnrecognizedBillStatusIsWithheldWhileOpenStillMaps(): void {
        $resources = self::company('co-a');
        $resources['bills'][0] = self::bill('co-a', 'b1', 'nb-1', '30000', 'vendor-1', ['status' => 'void']);
        [$manifest, $chunks] = self::bundle(['co-a' => $resources]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertContains('bills/b1/status', self::codes($mapped, 'unqualified_field'));
        self::assertSame(['b2'], self::sourceIds($mapped, 'bills'));
        $bills = json_decode($mapped['batches'][1]['json'], true)['bills'];
        self::assertSame('open', $bills[0]['status']);
    }

    public function testScaleAboveEightIsWithheldAndControlsNeverMixScales(): void {
        $nine = ['role' => 'unit_price', 'minor' => '100', 'currency' => 'BRL', 'scale' => 9];
        $items = [
            self::rec('i-bad', 'master_data', ['sku' => 'bad', 'name' => 'Bad', 'kind' => 'product', 'enabled' => true], [$nine]),
            self::rec('i-ok', 'master_data', ['sku' => 'ok', 'name' => 'Ok', 'kind' => 'product', 'enabled' => true],
                [self::brl('unit_price', '100')]),
        ];
        [$manifest, $chunks] = self::bundle(['co-a' => ['items' => $items]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertContains('items/i-bad/unit_price', self::codes($mapped, 'currency_scale_unsupported'));
        self::assertSame(['i-ok'], self::sourceIds($mapped, 'items'));

        // Scales must equal the registered currency precision (BRL 2, KWD 3); a BRL scale 3
        // record is withheld individually instead of blocking its batch in the native plan.
        $money = static fn(string $role, string $minor, int $scale, string $currency): array =>
            ['role' => $role, 'minor' => $minor, 'currency' => $currency, 'scale' => $scale];
        $resources = ['contacts' => [self::contact('vendor-1')], 'bills' => [], 'bill_lines' => []];
        foreach ([['s2', 2, 'BRL'], ['s3', 3, 'KWD'], ['bad3', 3, 'BRL']] as [$id, $scale, $currency]) {
            $resources['bills'][] = self::rec($id, 'commercial_document', ['number' => 'nb-' . $id,
                'issue_on' => '2026-01-05', 'due_on' => '2026-02-05', 'status' => 'open', 'country' => 'BR'],
                [$money('total', '100', $scale, $currency), $money('paid', '0', $scale, $currency)],
                [self::ref('co-a', 'contacts', 'vendor-1', 'contact')]);
            $resources['bill_lines'][] = self::rec('l-' . $id, 'commercial_document',
                ['description' => 'Line', 'quantity' => 1, 'tax_evidence' => 'none'],
                [$money('unit_price', '100', $scale, $currency), $money('discount', '0', $scale, $currency)],
                [self::ref('co-a', 'bills', $id, 'bill', 'parent')]);
        }
        [$manifest, $chunks] = self::bundle(['co-a' => $resources]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertContains('bills/bad3/currency', self::codes($mapped, 'currency_scale_mismatch'));
        self::assertSame(['s2', 's3'], self::sourceIds($mapped, 'bills'));
        self::assertSame([
            ['control' => 'bills_total', 'currency' => 'BRL', 'scale' => 2, 'minor' => '100'],
            ['control' => 'bills_total', 'currency' => 'KWD', 'scale' => 3, 'minor' => '100'],
        ], $mapped['controls'], 'never 200: different scales are separate controls');
    }

    public function testAbsentDiscountIsNeverAnInferredZeroAndExplicitZeroImports(): void {
        $resources = self::company('co-a');
        $resources['bill_lines'][0]['money'] = [self::brl('unit_price', '10000')];
        [$manifest, $chunks] = self::bundle(['co-a' => $resources]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertContains('bill_lines/l1/discount', self::codes($mapped, 'unqualified_field'));
        self::assertContains('bills/b1/bill_lines', self::codes($mapped, 'incompatible_bill_layout'));
        // Control: explicit zero discounts (every other line) still import.
        self::assertSame(['b2'], self::sourceIds($mapped, 'bills'));
        $bills = json_decode($mapped['batches'][1]['json'], true)['bills'];
        self::assertSame(0, $bills[0]['lines'][0]['discountMinor']);
    }

    public function testWholeDecimalQuantityBecomesIntegerAndFractionOrZeroIsWithheld(): void {
        $resources = self::company('co-a');
        $resources['bill_lines'][0]['fields']['observed']['quantity'] = '1.0';
        [$manifest, $chunks] = self::bundle(['co-a' => $resources]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertSame(['b1', 'b2'], self::sourceIds($mapped, 'bills'));
        $found = false;
        foreach ($mapped['batches'] as $batch) {
            foreach (json_decode($batch['json'], true)['bills'] ?? [] as $bill) {
                foreach ($bill['lines'] as $line) {
                    if ($line['sourceId'] === 'l1') {
                        self::assertSame(1, $line['quantity']);
                        $found = true;
                    }
                }
            }
        }
        self::assertTrue($found);
        foreach (['2.5', '0', '0.0'] as $bad) {
            $resources['bill_lines'][0]['fields']['observed']['quantity'] = $bad;
            [$manifest, $chunks] = self::bundle(['co-a' => $resources]);
            $mapped = $this->build($manifest, $chunks, 'co-a');
            self::assertContains('bill_lines/l1/quantity', self::codes($mapped, 'unqualified_field'));
            self::assertSame(['b2'], self::sourceIds($mapped, 'bills'), 'peer bill stays importable for ' . $bad);
        }
    }

    public function testLeadingZeroQuantityMapsLikeTheCanonicalFormAndZeroOrFractionStaysWithheld(): void {
        $jsons = [];
        foreach (['1.00', '0001.00', '0001'] as $form) {
            $resources = self::company('co-a');
            $resources['bill_lines'][0]['fields']['observed']['quantity'] = $form;
            [$manifest, $chunks] = self::bundle(['co-a' => $resources]);
            $mapped = $this->build($manifest, $chunks, 'co-a');
            self::assertSame(['b1', 'b2'], self::sourceIds($mapped, 'bills'), $form);
            $jsons[$form] = array_column($mapped['batches'], 'json');
        }
        self::assertSame($jsons['1.00'], $jsons['0001.00']);
        self::assertSame($jsons['1.00'], $jsons['0001']);
        foreach (['0000.00', '1.50', '0000'] as $bad) {
            $resources = self::company('co-a');
            $resources['bill_lines'][0]['fields']['observed']['quantity'] = $bad;
            [$manifest, $chunks] = self::bundle(['co-a' => $resources]);
            $mapped = $this->build($manifest, $chunks, 'co-a');
            self::assertContains('bill_lines/l1/quantity', self::codes($mapped, 'unqualified_field'), $bad);
        }
    }

    public function testMissingOrUnrecognizedTaxEvidenceIsWithheldNeverZeroTax(): void {
        foreach ([null, 'maybe'] as $bad) {
            $resources = self::company('co-a');
            if ($bad === null) {
                unset($resources['bill_lines'][0]['fields']['observed']['tax_evidence']);
            } else {
                $resources['bill_lines'][0]['fields']['observed']['tax_evidence'] = $bad;
            }
            [$manifest, $chunks] = self::bundle(['co-a' => $resources]);
            $mapped = $this->build($manifest, $chunks, 'co-a');
            self::assertContains('bill_lines/l1/tax_evidence', self::codes($mapped, 'unqualified_field'));
            self::assertSame(['b2'], self::sourceIds($mapped, 'bills'), 'control: peer with tax_evidence none stays');
        }
    }

    public function testSourceOnlyBillIsWithheldWhileCommercialDocumentStays(): void {
        $resources = self::company('co-a');
        $resources['bills'][0]['kind'] = 'source_only';
        [$manifest, $chunks] = self::bundle(['co-a' => $resources]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertSame(['bills/b1/kind'], self::codes($mapped, 'record_kind_unsupported'));
        self::assertSame(['b2'], self::sourceIds($mapped, 'bills'));
    }

    public function testATaxRuleTheBridgeCannotCarryWithholdsTheBill(): void {
        $resources = self::company('co-a');
        $resources['tax_rules'] = [self::rec('iss', 'master_data', ['code' => 'ISS'])];
        $resources['bill_lines'][0]['references'][] = self::ref('co-a', 'tax_rules', 'iss', 'tax_rule');
        [$manifest, $chunks] = self::bundle(['co-a' => $resources]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertContains('bill_lines/l1/tax_rule', self::codes($mapped, 'tax_rule_not_carried'));
        self::assertSame(['b2'], self::sourceIds($mapped, 'bills'));
    }

    public function testLayoutQualifiedRecordsMapAndUnqualifiedOnesAreWithheldPerReason(): void {
        $layout = static fn(string $id, array $fields): array => ['id' => $id, 'version' => 'v1',
            'kind' => 'master_data', 'state' => 'active', 'createdAt' => null, 'updatedAt' => null,
            'money' => [], 'references' => [], 'artifacts' => [],
            'fields' => ['layout' => 'librefinance.neutral.contact.v1'] + $fields];
        $contacts = [
            $layout('lc', ['name' => 'Layout vendor', 'contact_kind' => 'vendor']),
            $layout('lbad', ['contact_kind' => 'vendor']),
            self::contact('vendor-1'),
        ];
        [$manifest, $chunks] = self::bundle(['co-a' => ['contacts' => $contacts]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        // Layout-qualified without fields.observed maps; the observed compatibility path is unchanged.
        self::assertSame(['lc', 'vendor-1'], self::sourceIds($mapped, 'contacts'));
        $rows = json_decode($mapped['batches'][0]['json'], true)['contacts'];
        self::assertSame('Layout vendor', $rows[0]['name']);
        self::assertSame('vendor', $rows[0]['kind']);
        self::assertContains('contacts/lbad/field_missing:name', self::codes($mapped, 'layout_unqualified'));
    }

    public function testContactProfileIsMappedThroughContactProfileAndAbsentFieldsStayAbsent(): void {
        $layout = static fn(string $id, array $fields): array => ['id' => $id, 'version' => 'v1',
            'kind' => 'master_data', 'state' => 'active', 'createdAt' => null, 'updatedAt' => null,
            'money' => [], 'references' => [], 'artifacts' => [],
            'fields' => ['layout' => 'librefinance.neutral.contact.v1', 'name' => 'Vendor ' . $id,
                'contact_kind' => 'vendor'] + $fields];
        [$manifest, $chunks] = self::bundle(['co-a' => ['contacts' => [
            $layout('full', ['contact_person' => 'Pessoa Sintética', 'phone' => '+55 21 0000-0000',
                'website' => 'https://example.invalid', 'billing_line1' => 'Rua Exemplo',
                'billing_postal_code' => '00123-000', 'billing_country' => 'BR',
                'shipping_city' => 'Lisboa', 'shipping_country' => 'PT']),
            $layout('plain', []),
            self::contact('observed', ['phone' => '123', 'billing_city' => 'Rio']),
            self::contact('bad-url', ['website' => 'ftp://example.invalid']),
            self::contact('bad-country', ['shipping_country' => 'ZZ']),
        ]]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertSame(['full', 'observed', 'plain'], self::sourceIds($mapped, 'contacts'));
        $rows = array_column(json_decode($mapped['batches'][0]['json'], true)['contacts'], null, 'sourceId');
        self::assertSame('Pessoa Sintética', $rows['full']['contactPerson']);
        self::assertSame(['line1' => 'Rua Exemplo', 'postalCode' => '00123-000', 'country' => 'BR'],
            $rows['full']['billingAddress']);
        self::assertSame(['city' => 'Lisboa', 'country' => 'PT'], $rows['full']['shippingAddress']);
        self::assertSame('123', $rows['observed']['phone']);
        self::assertNull($rows['observed']['shippingAddress']);
        self::assertNull($rows['observed']['billingAddress']['country'] ?? null);
        foreach (['contactPerson', 'phone', 'website', 'billingAddress', 'shippingAddress'] as $key) {
            self::assertArrayNotHasKey($key, $rows['plain']);
        }
        $fields = self::codes($mapped, 'unqualified_field');
        self::assertContains('contacts/bad-url/website', $fields);
        self::assertContains('contacts/bad-country/shipping_country', $fields);
    }

    public function testFullBillingAddressOnlyAddsTheAddressToTheContactRow(): void {
        $layout = static fn(string $id, array $fields): array => ['id' => $id, 'version' => 'v1',
            'kind' => 'master_data', 'state' => 'active', 'createdAt' => null, 'updatedAt' => null,
            'money' => [], 'references' => [], 'artifacts' => [],
            'fields' => ['layout' => 'librefinance.neutral.contact.v1', 'name' => 'Customer sintético',
                'contact_kind' => 'customer', 'tax_id' => '00.000.000/0001-91'] + $fields];
        $address = ['billing_line1' => 'Rua Sintética, 100, Sala 2', 'billing_line2' => 'Bloco B',
            'billing_city' => 'Cidade Exemplo', 'billing_region' => 'SP',
            'billing_postal_code' => '00000-000', 'billing_country' => 'BR'];
        $rows = [];
        foreach (['without' => [], 'with' => $address] as $case => $fields) {
            [$manifest, $chunks] = self::bundle(['co-a' => ['contacts' => [$layout('c1', $fields)]]]);
            $mapped = $this->build($manifest, $chunks, 'co-a');
            $rows[$case] = json_decode($mapped['batches'][0]['json'], true)['contacts'][0];
        }
        self::assertSame(['line1' => 'Rua Sintética, 100, Sala 2', 'line2' => 'Bloco B',
            'city' => 'Cidade Exemplo', 'region' => 'SP', 'postalCode' => '00000-000', 'country' => 'BR'],
            $rows['with']['billingAddress']);
        // Identity fields are the same: only the address (and its empty profile siblings) is added.
        foreach (['sourceId', 'name', 'kind', 'email', 'taxId'] as $key) {
            self::assertSame($rows['without'][$key], $rows['with'][$key], $key);
        }
        self::assertArrayNotHasKey('billingAddress', $rows['without']);
        self::assertNull($rows['with']['shippingAddress']);
    }

    public function testDiscardedObservedFieldsOfLayoutRecordsStayVisibleByNameOnly(): void {
        $layout = static fn(string $id, array $fields): array => ['id' => $id, 'version' => 'v1',
            'kind' => 'master_data', 'state' => 'active', 'createdAt' => null, 'updatedAt' => null,
            'money' => [], 'references' => [], 'artifacts' => [],
            'fields' => ['layout' => 'librefinance.neutral.contact.v1', 'name' => 'Vendor ' . $id,
                'contact_kind' => 'vendor'] + $fields];
        [$manifest, $chunks] = self::bundle(['co-a' => ['contacts' => [
            $layout('with-extra', ['observed' => ['legacy_region' => 'SECRET-X']]),
            $layout('plain', []),
        ]]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertSame(['plain', 'with-extra'], self::sourceIds($mapped, 'contacts'));
        self::assertSame(['contacts/with-extra/legacy_region'], self::codes($mapped, 'unmapped_field'));
        foreach ($mapped['batches'] as $batch) {
            self::assertStringNotContainsString('SECRET-X', $batch['json']);
        }
        self::assertStringNotContainsString('SECRET-X', json_encode($mapped['diagnostics']));
    }

    public function testArchivedContactIsMappedInactiveAndDeletedStaysWithheld(): void {
        $archived = ['state' => 'archived'] + self::contact('arch', ['kind' => 'both']);
        $deleted = ['state' => 'deleted'] + self::contact('gone');
        [$manifest, $chunks] = self::bundle(['co-a' => ['contacts' => [
            $archived, $deleted, self::contact('live'),
        ]]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertSame(['arch', 'live'], self::sourceIds($mapped, 'contacts'));
        $rows = array_column(json_decode($mapped['batches'][0]['json'], true)['contacts'], null, 'sourceId');
        // True inactive state is explicit; the active default stays absent (legacy replay hash).
        self::assertFalse($rows['arch']['active']);
        self::assertSame('both', $rows['arch']['kind']);
        self::assertArrayNotHasKey('active', $rows['live']);
        // Deleted is preserved evidence only: never mapped, never guessed archived.
        self::assertContains('contacts/gone/state', self::codes($mapped, 'record_state_unsupported'));
        // An archived category is history too: imported inactive (its layout has no enabled flag), with an
        // active child kept under it as the source had it. A deleted category stays withheld.
        [$manifest2, $chunks2] = self::bundle(['co-a' => ['categories' => [
            ['state' => 'archived'] + self::rec('cat', 'master_data',
                ['code' => 'CAT-A', 'name' => 'Cat', 'kind' => 'income']),
            ['references' => [self::ref('co-a', 'categories', 'cat', 'parent_category')]]
                + self::rec('cat-child', 'master_data', ['code' => 'CAT-B', 'name' => 'Child', 'kind' => 'income']),
            ['state' => 'deleted'] + self::rec('cat-gone', 'master_data',
                ['code' => 'CAT-C', 'name' => 'Gone', 'kind' => 'income']),
        ]]]);
        $mapped2 = $this->build($manifest2, $chunks2, 'co-a');
        $categories = array_column(json_decode($mapped2['batches'][0]['json'], true)['categories'], null, 'sourceId');
        self::assertSame(['cat', 'cat-child'], (static function (array $k): array { sort($k); return $k; })(array_keys($categories)));
        self::assertFalse($categories['cat']['active']);
        self::assertArrayNotHasKey('active', $categories['cat-child']);
        self::assertSame('cat', $categories['cat-child']['parentSourceId']);
        self::assertContains('categories/cat-gone/state', self::codes($mapped2, 'record_state_unsupported'));
    }

    public function testLayoutAccountsAndItemsCarryTheExplicitEnabledAndNeverInferIt(): void {
        $acct = static fn(string $id, array $extra): array => ['id' => $id, 'version' => 'v1',
            'kind' => 'master_data', 'state' => 'active', 'createdAt' => null, 'updatedAt' => null,
            'money' => [self::brl('opening_balance', '100'), self::brl('current_balance', '-5')],
            'references' => [], 'artifacts' => [],
            'fields' => ['layout' => 'librefinance.neutral.account.v1', 'code' => strtoupper($id),
                'name' => 'Acct ' . $id, 'account_kind' => 'cash', 'balance_as_of' => '2026-01-31'] + $extra];
        $item = static fn(string $id, array $extra): array => ['id' => $id, 'version' => 'v1',
            'kind' => 'master_data', 'state' => 'active', 'createdAt' => null, 'updatedAt' => null,
            'money' => [self::brl('unit_price', '1050')], 'references' => [], 'artifacts' => [],
            'fields' => ['layout' => 'librefinance.neutral.item.v1', 'sku' => strtoupper($id),
                'name' => 'Item ' . $id, 'item_kind' => 'product'] + $extra];
        [$manifest, $chunks] = self::bundle(['co-a' => [
            'accounts' => [$acct('on', ['enabled' => true]), $acct('off', ['enabled' => false]), $acct('none', [])],
            'items' => [$item('ion', ['enabled' => true]), $item('ioff', ['enabled' => false]), $item('inone', [])],
        ]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertSame(['off', 'on'], self::sourceIds($mapped, 'accounts'));
        self::assertSame(['ioff', 'ion'], self::sourceIds($mapped, 'items'));
        $enabled = [];
        foreach ($mapped['batches'] as $batch) {
            $json = json_decode($batch['json'], true);
            foreach (['accounts', 'items'] as $key) {
                foreach ($json[$key] ?? [] as $row) {
                    $enabled[$row['sourceId']] = $row['enabled'];
                }
            }
        }
        self::assertSame(['off' => false, 'on' => true, 'ioff' => false, 'ion' => true], $enabled);
        $codes = self::codes($mapped, 'unqualified_field');
        // The canonical layouts now require an explicit enabled boolean: never inferred from state.
        $unqualified = [];
        foreach ($mapped['diagnostics'] as $diagnostic) {
            if ($diagnostic['code'] === 'layout_unqualified') {
                $unqualified[] = $diagnostic['resource'] . '/' . $diagnostic['recordId'];
            }
        }
        self::assertContains('accounts/none', $unqualified);
        self::assertContains('items/inone', $unqualified);
    }

    public function testArchivedAccountsAndItemsAreMappedInactiveAndNeverReactivated(): void {
        $acct = static fn(string $id, string $state, array $extra): array => ['id' => $id, 'version' => 'v1',
            'kind' => 'master_data', 'state' => $state, 'createdAt' => null, 'updatedAt' => null,
            'money' => [self::brl('opening_balance', '100'), self::brl('current_balance', '-5')],
            'references' => [], 'artifacts' => [],
            'fields' => ['layout' => 'librefinance.neutral.account.v1', 'code' => strtoupper($id),
                'name' => 'Acct ' . $id, 'account_kind' => 'bank', 'balance_as_of' => '2026-01-31'] + $extra];
        $item = static fn(string $id, string $state, array $extra): array => ['id' => $id, 'version' => 'v1',
            'kind' => 'master_data', 'state' => $state, 'createdAt' => null, 'updatedAt' => null,
            'money' => [self::brl('unit_price', '1050')], 'references' => [], 'artifacts' => [],
            'fields' => ['layout' => 'librefinance.neutral.item.v1', 'sku' => strtoupper($id),
                'name' => 'Item ' . $id, 'item_kind' => 'product'] + $extra];
        [$manifest, $chunks] = self::bundle(['co-a' => [
            'accounts' => [$acct('arch', 'archived', ['enabled' => false]),
                $acct('contra', 'archived', ['enabled' => true]),
                $acct('gone', 'deleted', ['enabled' => false])],
            'items' => [$item('iarch', 'archived', ['enabled' => false]),
                $item('icontra', 'archived', ['enabled' => true])],
        ]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertSame(['arch'], self::sourceIds($mapped, 'accounts'));
        self::assertSame(['iarch'], self::sourceIds($mapped, 'items'));
        $enabled = [];
        foreach ($mapped['batches'] as $batch) {
            $json = json_decode($batch['json'], true);
            foreach (['accounts', 'items'] as $key) {
                foreach ($json[$key] ?? [] as $row) {
                    $enabled[$row['sourceId']] = $row['enabled'];
                }
            }
        }
        self::assertSame(['arch' => false, 'iarch' => false], $enabled);
        // An archived record that claims to be enabled contradicts its state and stays withheld.
        $unqualified = self::codes($mapped, 'unqualified_field');
        self::assertContains('accounts/contra/enabled', $unqualified);
        self::assertContains('items/icontra/enabled', $unqualified);
        // The deleted account stays withheld (asserted by the mapped source IDs above).
    }

    public function testMoneyOnContactsAndCategoriesIsReportedNeverDropped(): void {
        [$manifest, $chunks] = self::bundle(['co-a' => [
            'contacts' => [
                self::rec('with-money', 'master_data', ['name' => 'A', 'kind' => 'vendor'], [self::brl('opening_balance', '10000')]),
                self::contact('no-money'),
            ],
            'categories' => [
                self::rec('cat-money', 'master_data', ['code' => 'CAT', 'name' => 'Cat', 'kind' => 'expense'], [self::brl('budget', '500')]),
            ],
        ]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        $codes = self::codes($mapped, 'unmapped_money');
        self::assertContains('contacts/with-money/opening_balance', $codes);
        self::assertContains('categories/cat-money/budget', $codes);
        self::assertCount(2, $codes);
        self::assertSame(['verified' => 2, 'mapped' => 2, 'withheld' => 0], $mapped['records']['contacts']);
    }

    public function testVerifiedAttachmentIsReportedWithIdOnlyAndControlHasNone(): void {
        $withArtifact = self::bill('co-a', 'b-att', 'n-att', '100', 'vendor-1');
        $withArtifact['artifacts'] = [['id' => 'art-1', 'role' => 'attachment']];
        $bytes = 'synthetic-scan';
        [$manifest, $chunks] = self::bundle(['co-a' => ['contacts' => [self::contact('vendor-1')],
            'bills' => [$withArtifact, self::bill('co-a', 'b-plain', 'n-plain', '50', 'vendor-1')],
            'bill_lines' => [self::line('co-a', 'l-att', 'b-att', '100'), self::line('co-a', 'l-plain', 'b-plain', '50')]]]);
        $decoded = json_decode($manifest, true);
        $decoded['artifacts'] = [['id' => 'art-1', 'workspaceId' => 'co-a', 'bytes' => strlen($bytes),
            'sha256' => hash('sha256', $bytes), 'mediaType' => 'application/pdf']];
        $mapped = $this->build(self::enc($decoded), $chunks, 'co-a', null, ['art-1' => $bytes]);
        self::assertSame(['bills/b-att/art-1'], self::artifactRows($mapped));
        self::assertSame(['verified' => 2, 'mapped' => 2, 'withheld' => 0], $mapped['records']['bills']);
    }

    /** @return list<string> */
    private static function artifactRows(array $mapped): array {
        $out = [];
        foreach ($mapped['diagnostics'] as $d) {
            if ($d['code'] === 'artifact_not_carried') {
                $out[] = $d['resource'] . '/' . $d['recordId'] . '/' . $d['detail'];
            }
        }
        return $out;
    }

    public function testQuantityBoundaryIsConsistentAcrossEquivalentForms(): void {
        // Native calculator limit: 100000.
        $quantities = ['int' => 100000, 'text' => '000100000', 'decimal' => '100000.0',
            'over' => '000100001', 'overDecimal' => '100001.0', 'overInt' => 100001, 'zero' => '0', 'below' => '99999'];
        $lines = [];
        $bills = [];
        foreach ($quantities as $key => $quantity) {
            $bills[] = self::bill('co-a', 'b-' . $key, 'n-' . $key, '100', 'vendor-1');
            $lines[] = self::line('co-a', 'l-' . $key, 'b-' . $key, '100', ['quantity' => $quantity]);
        }
        [$manifest, $chunks] = self::bundle(['co-a' => ['contacts' => [self::contact('vendor-1')],
            'bills' => $bills, 'bill_lines' => $lines]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        $rejected = self::codes($mapped, 'unqualified_field');
        foreach (['over', 'overDecimal', 'overInt', 'zero'] as $key) {
            self::assertContains('bill_lines/l-' . $key . '/quantity', $rejected);
        }
        foreach (['int', 'text', 'decimal', 'below'] as $key) {
            self::assertNotContains('bill_lines/l-' . $key . '/quantity', $rejected);
        }
    }

    /** @return array<string,mixed> */
    private static function taxRule(string $id, array $over = []): array {
        return self::rec($id, 'master_data', [...['code' => strtoupper($id), 'label' => 'Synthetic ' . $id,
            'country' => 'BR', 'kind' => 'vat', 'rate_bps' => 1000, 'inclusive' => false,
            'valid_from' => '2026-01-01', 'source_ref' => 'synthetic-ref-' . $id], ...$over]);
    }

    /**
     * One taxed bill: the expected amounts below are computed by hand, independently of the
     * calculator (rate 10 percent = 1000 bps, half-up per component).
     *
     * @return array<string,list<array<string,mixed>>>
     */
    private static function taxed(string $total, array $rules, array $lineOver = [], array $money = [],
        ?array $ruleRecords = null, array $billObserved = []): array {
        $refs = array_map(static fn(string $r): array => self::ref('co-a', 'tax_rules', $r, 'tax_rule'), $rules);
        $line = self::line('co-a', 'tl', 'tb', '10000', [...['quantity' => 2, 'tax_evidence' => 'rules'], ...$lineOver]);
        $line['references'] = [...$line['references'], ...$refs];
        return [
            'contacts' => [self::contact('vendor-1')],
            'tax_rules' => $ruleRecords ?? [self::taxRule('vat10'), self::taxRule('wh5', ['kind' => 'withholding',
                'rate_bps' => 500, 'code' => 'WH5']), self::taxRule('inc10', ['inclusive' => true])],
            'bills' => [self::bill('co-a', 'tb', 'tb-1', $total, 'vendor-1', $billObserved, $money)],
            'bill_lines' => [$line],
        ];
    }

    public function testTaxRulesAndReferencesMapToIndependentExpectedTotals(): void {
        // 2 x 10000 = 20000; 10 percent exclusive = 2000; total 22000.
        [$manifest, $chunks] = self::bundle(['co-a' => self::taxed('22000', ['vat10'], [],
            [self::brl('subtotal', '20000'), self::brl('tax', '2000')])]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertSame([], self::codes($mapped, 'incompatible_bill_layout'));
        self::assertSame(['inc10', 'vat10', 'wh5'], self::sourceIds($mapped, 'taxRules'));
        $first = json_decode($mapped['batches'][0]['json'], true);
        $rule = null;
        foreach ($first['taxRules'] as $row) {
            $rule = $row['sourceId'] === 'vat10' ? $row : $rule;
        }
        self::assertSame(['sourceId' => 'vat10', 'code' => 'VAT10', 'label' => 'Synthetic vat10', 'country' => 'BR',
            'region' => null, 'kind' => 'vat', 'rateBps' => 1000, 'inclusive' => false,
            'validFrom' => '2026-01-01', 'validThrough' => null, 'sourceRef' => 'synthetic-ref-vat10'], $rule);
        $second = json_decode($mapped['batches'][1]['json'], true);
        self::assertSame(['vat10'], $second['bills'][0]['lines'][0]['taxRuleSourceIds']);
        self::assertSame(22000, $second['bills'][0]['totalMinor']);
        self::assertSame(2000, $second['bills'][0]['taxMinor']);
        self::assertSame(['verified' => 3, 'mapped' => 3, 'withheld' => 0], $mapped['records']['tax_rules']);
        self::assertContains(['control' => 'bills_tax_total', 'currency' => 'BRL', 'scale' => 2, 'minor' => '2000'],
            $mapped['controls']);
        self::assertSame(['bills' => 1], $mapped['batches'][1]['counts']);
    }

    public function testWithholdingAndInclusiveRulesMatchIndependentExpectedTotals(): void {
        // Withholding 5 percent of 20000 = 1000 deducted: total 19000, no tax.
        [$manifest, $chunks] = self::bundle(['co-a' => self::taxed('19000', ['wh5'])]);
        self::assertSame(['tb'], self::sourceIds($this->build($manifest, $chunks, 'co-a'), 'bills'));
        // Inclusive 10 percent inside 20000: tax 20000*1000/11000 = 1818.18 -> 1818, base 18182, total 20000.
        [$manifest, $chunks] = self::bundle(['co-a' => self::taxed('20000', ['inc10'], [],
            [self::brl('subtotal', '18182'), self::brl('tax', '1818')])]);
        self::assertSame(['tb'], self::sourceIds($this->build($manifest, $chunks, 'co-a'), 'bills'));
    }

    public function testInconsistentTaxTotalsAreWithheldNeverCorrected(): void {
        foreach ([
            'total' => ['22001', []],
            'tax' => ['22000', [self::brl('tax', '1999')]],
            'subtotal' => ['22000', [self::brl('subtotal', '20001')]],
            'untaxed_total' => ['20000', []],
        ] as $case => [$total, $money]) {
            [$manifest, $chunks] = self::bundle(['co-a' => self::taxed($total, ['vat10'], [], $money)]);
            $mapped = $this->build($manifest, $chunks, 'co-a');
            self::assertSame([], self::sourceIds($mapped, 'bills'), $case);
            self::assertContains('bills/tb/total', self::codes($mapped, 'incompatible_bill_layout'), $case);
        }
    }

    public function testUnresolvedOrUnqualifiedTaxReferencesWithholdTheBill(): void {
        // Reference to an archived rule: never mapped, so the reference cannot resolve.
        $archived = self::taxRule('vat10');
        $archived['state'] = 'archived';
        [$manifest, $chunks] = self::bundle(['co-a' => self::taxed('22000', ['vat10'], [], [], [$archived])]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertContains('bill_lines/tl/tax_rule', self::codes($mapped, 'unresolved_reference'));
        self::assertContains('tax_rules/vat10/state', self::codes($mapped, 'record_state_unsupported'));
        self::assertSame([], self::sourceIds($mapped, 'bills'));
        // Rules evidence without any rule reference is never an inferred zero tax.
        [$manifest, $chunks] = self::bundle(['co-a' => self::taxed('20000', [])]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertContains('bill_lines/tl/tax_evidence', self::codes($mapped, 'unqualified_field'));
        self::assertSame([], self::sourceIds($mapped, 'bills'));
        // A rule that is itself unqualified (no explicit rate) is withheld and so is its reference.
        $bad = self::taxRule('vat10');
        unset($bad['fields']['observed']['rate_bps']);
        [$manifest, $chunks] = self::bundle(['co-a' => self::taxed('22000', ['vat10'], [], [], [$bad])]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertContains('tax_rules/vat10/rate_bps', self::codes($mapped, 'unqualified_field'));
        self::assertContains('bill_lines/tl/tax_rule', self::codes($mapped, 'unresolved_reference'));
        self::assertSame([], self::sourceIds($mapped, 'taxRules'));
        self::assertSame(['verified' => 1, 'mapped' => 0, 'withheld' => 1], $mapped['records']['tax_rules']);
    }

    public function testRuleOutsideJurisdictionOrValidityWithholdsTheBill(): void {
        foreach (['not_effective' => ['valid_from' => '2026-02-01'], 'expired' => ['valid_through' => '2026-01-04'],
            'jurisdiction' => ['country' => 'PT']] as $case => $over) {
            [$manifest, $chunks] = self::bundle(['co-a' => self::taxed('22000', ['vat10'], [], [],
                [self::taxRule('vat10', $over)])]);
            $mapped = $this->build($manifest, $chunks, 'co-a');
            self::assertSame([], self::sourceIds($mapped, 'bills'), $case);
            self::assertContains('bills/tb/tax_rule', self::codes($mapped, 'incompatible_bill_layout'), $case);
        }
    }

    public function testInvalidOrAmbiguousTaxRulesAreWithheld(): void {
        $rules = [
            self::taxRule('wh-incl', ['kind' => 'withholding', 'inclusive' => true]),
            self::taxRule('no-from', ['valid_from' => null]),
            self::taxRule('str-rate', ['rate_bps' => '1000']),
            self::taxRule('no-incl', ['inclusive' => null]),
            self::taxRule('rev-a', ['code' => 'REV', 'valid_through' => '2026-06-30']),
            self::taxRule('rev-b', ['code' => 'REV', 'valid_from' => '2026-06-30']),
            self::taxRule('rev-c', ['code' => 'REV2', 'valid_from' => '2026-07-01']),
            self::taxRule('rev-d', ['code' => 'REV2', 'valid_from' => '2025-01-01', 'valid_through' => '2026-06-30']),
        ];
        [$manifest, $chunks] = self::bundle(['co-a' => ['tax_rules' => $rules]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertSame(['rev-c', 'rev-d'], self::sourceIds($mapped, 'taxRules'),
            'adjacent revisions stay; only the overlapping revisions are withheld');
        $unqualified = self::codes($mapped, 'unqualified_field');
        foreach (['wh-incl/inclusive', 'no-from/valid_from', 'str-rate/rate_bps', 'no-incl/inclusive'] as $key) {
            self::assertContains('tax_rules/' . $key, $unqualified);
        }
        self::assertSame(['tax_rules/rev-a/code', 'tax_rules/rev-b/code'], self::codes($mapped, 'duplicate_destination_key'));
    }

    public function testUntaxedBundleKeepsItsBatchesAndControls(): void {
        [$manifest, $chunks] = self::bundle(['co-a' => self::company('co-a')]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertSame(['verified' => 0, 'mapped' => 0, 'withheld' => 0], $mapped['records']['tax_rules']);
        self::assertSame(['bills_total', 'accounts_current_balance'], array_column($mapped['controls'], 'control'));
        self::assertStringNotContainsString('taxRules', $mapped['batches'][0]['json']);
    }

    public function testSameCodeRevisionsWithNumericLookingIdsStillOverlap(): void {
        [$manifest, $chunks] = self::bundle(['co-a' => ['tax_rules' => [
            self::taxRule('1', ['code' => 'SAME']), self::taxRule('01', ['code' => 'SAME'])]]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertSame([], self::sourceIds($mapped, 'taxRules'));
        self::assertEqualsCanonicalizing(['tax_rules/1/code', 'tax_rules/01/code'],
            self::codes($mapped, 'duplicate_destination_key'));
        // Control: non-overlapping revisions with the same ids both stay mapped.
        [$manifest, $chunks] = self::bundle(['co-a' => ['tax_rules' => [
            self::taxRule('1', ['code' => 'SAME', 'valid_through' => '2026-12-31']),
            self::taxRule('01', ['code' => 'SAME', 'valid_from' => '2027-01-01'])]]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        $kept = self::sourceIds($mapped, 'taxRules');
        sort($kept, SORT_STRING);
        self::assertSame(['01', '1'], $kept);
        self::assertEqualsCanonicalizing([], self::codes($mapped, 'duplicate_destination_key'));
    }

    public function testThreeWayOverlapAndDistinctCodesAtScale(): void {
        $rules = [
            self::taxRule('a', ['code' => 'TRI', 'valid_through' => '2026-12-31']),
            self::taxRule('b', ['code' => 'TRI', 'valid_from' => '2026-06-01', 'valid_through' => '2026-08-31']),
            self::taxRule('c', ['code' => 'TRI', 'valid_from' => '2026-07-01']),
            self::taxRule('d', ['code' => 'ADJ', 'valid_through' => '2026-06-30']),
            self::taxRule('e', ['code' => 'ADJ', 'valid_from' => '2026-07-01']),
        ];
        for ($i = 0; $i < 300; ++$i) {
            $rules[] = self::taxRule(sprintf('u-%04d', $i), ['code' => sprintf('U%04d', $i)]);
        }
        [$manifest, $chunks] = self::bundle(['co-a' => ['tax_rules' => $rules]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertEqualsCanonicalizing(['tax_rules/a/code', 'tax_rules/b/code', 'tax_rules/c/code'],
            self::codes($mapped, 'duplicate_destination_key'));
        $ids = self::sourceIds($mapped, 'taxRules');
        self::assertContains('d', $ids);
        self::assertContains('e', $ids);
        self::assertNotContains('a', $ids);
        self::assertCount(302, $ids);
    }

    public function testAccumulatedTaxComponentAboveNativeLimitWithholdsOnlyThatBill(): void {
        $rule = self::taxRule('wh50', ['kind' => 'withholding', 'rate_bps' => 5000, 'code' => 'WH50']);
        $build = function (int $lines): array {
            $rows = [];
            $refs = [self::ref('co-a', 'tax_rules', 'wh50', 'tax_rule')];
            for ($i = 1; $i <= $lines; ++$i) {
                $line = self::line('co-a', 'tl' . $i, 'tb', '6000000000000', ['quantity' => 1, 'tax_evidence' => 'rules']);
                $line['references'] = [...$line['references'], ...$refs];
                $rows[] = $line;
            }
            return $rows;
        };
        // Two lines: base 12e12 exceeds the native limit although the total (6e12) does not.
        [$manifest, $chunks] = self::bundle(['co-a' => [
            'contacts' => [self::contact('vendor-1')], 'tax_rules' => [$rule],
            'bills' => [self::bill('co-a', 'tb', 'tb-1', '6000000000000', 'vendor-1')],
            'bill_lines' => $build(2)]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertSame([], self::sourceIds($mapped, 'bills'));
        self::assertContains('bills/tb/total', self::codes($mapped, 'incompatible_bill_layout'));
        // Control: one line with the same price and rule stays valid (total 3e12).
        [$manifest, $chunks] = self::bundle(['co-a' => [
            'contacts' => [self::contact('vendor-1')], 'tax_rules' => [$rule],
            'bills' => [self::bill('co-a', 'tb', 'tb-1', '3000000000000', 'vendor-1')],
            'bill_lines' => $build(1)]]);
        self::assertSame(['tb'], self::sourceIds($this->build($manifest, $chunks, 'co-a'), 'bills'));
    }

    public function testHistoricalAggregateBaseAndBoundsAreCheckedAfterAllLines(): void {
        foreach ([['negative', '150', '50', false], ['control', '50', '150', true]] as [$id, $adjustment, $total, $valid]) {
            $resources = self::taxed($total, ['vat100'], ['quantity' => 1], [],
                [self::taxRule('vat100', ['rate_bps' => 10000])]);
            $resources['bill_lines'][0]['money'] = [self::brl('unit_price', '100'), self::brl('discount', '0')];
            $resources['bill_lines'][] = self::line('co-a', 'tl-adjust', 'tb', $adjustment, ['quantity' => '-1']);
            [$manifest, $chunks] = self::bundle(['co-a' => $resources]);
            $mapped = $this->build($manifest, $chunks, 'co-a');
            self::assertSame($valid ? ['tb'] : [], self::sourceIds($mapped, 'bills'), $id);
            if (!$valid) self::assertContains('bills/tb/total', self::codes($mapped, 'incompatible_bill_layout'));
        }
    }

    public function testStagedHistoricalMapperAcceptsBothSignedLineOrdersAtFinalBound(): void {
        $max = (string)\OCA\LibreFinance\Domain\Invoicing\TaxCalculator::MAX_MINOR;
        $party = self::lrec('v', 'master_data', 'librefinance.neutral.contact.v1', ['name' => 'Vendor', 'contact_kind' => 'vendor']);
        $tax = self::lrec('zero', 'master_data', 'librefinance.neutral.tax_rule.v1', ['code' => 'ZERO', 'label' => 'Zero', 'country' => 'BR', 'tax_kind' => 'vat', 'rate_bps' => 0, 'inclusive' => false, 'valid_from' => '2026-01-01', 'source_ref' => 'synthetic']);
        $bill = self::lrec('b', 'commercial_document', 'librefinance.neutral.bill.v1', ['number' => 'BOUND', 'issue_on' => '2026-01-05', 'due_on' => '2026-02-05', 'status' => 'open', 'country' => 'BR'], [self::brl('total', $max), self::brl('subtotal', $max), self::brl('tax', '0'), self::brl('paid', '0')], [self::ref('co-a', 'contacts', 'v', 'supplier')]);
        $mapper = (new ReflectionClass(NeutralBundleImportService::class))->newInstanceWithoutConstructor();
        $entry = static function (array $record): array { $bytes = self::enc($record); return ['record' => json_decode($bytes), 'sha256' => hash('sha256', $bytes)]; };
        foreach ([['b-plus', 'c-minus'], ['c-plus', 'b-minus']] as [$plus, $minus]) {
            $lines = [];
            foreach ([['a-big', '1', $max, 'rules'], [$plus, '1', '1', 'none'], [$minus, '-1', '1', 'none']] as [$id, $qty, $price, $kind]) {
                $refs = [self::ref('co-a', 'bills', 'b', 'bill', 'parent')];
                if ($kind === 'rules') $refs[] = self::ref('co-a', 'tax_rules', 'zero', 'tax_rule');
                $lines[] = self::lrec($id, 'commercial_document', 'librefinance.neutral.bill_line.v1', ['description' => 'Line', 'quantity' => $qty, 'tax_evidence' => $kind], [self::brl('unit_price', $price), self::brl('discount', '0')], $refs);
            }
            $mapped = $mapper->mapStagedPage(['contacts' => [$entry($party)], 'tax_rules' => [$entry($tax)], 'bills' => [$entry($bill)], 'bill_lines' => array_map($entry, $lines)], 'bills', ['b'], [], 'akaunting', 'co-a');
            self::assertSame(1, $mapped['mapped'], json_encode($mapped['diagnostics']));
            self::assertSame((int)$max, json_decode($mapped['batch']['json'], true)['bills'][0]['totalMinor']);
        }
    }

    public function testPayeeContactMapsWithPurchaseAndReplaysIdentically(): void {
        $entry = static function (array $record): array { $bytes = self::enc($record); return ['record' => json_decode($bytes), 'sha256' => hash('sha256', $bytes)]; };
        $party = self::lrec('p', 'master_data', 'librefinance.neutral.contact.v1', ['name' => 'Synthetic payee', 'contact_kind' => 'payee']);
        $bill = self::lrec('b', 'commercial_document', 'librefinance.neutral.bill.v1', ['number' => 'PAYEE-1', 'issue_on' => '2026-01-05', 'due_on' => '2026-02-05', 'status' => 'open', 'country' => 'BR'], [self::brl('total', '1000'), self::brl('subtotal', '1000'), self::brl('tax', '0'), self::brl('paid', '0')], [self::ref('co-a', 'contacts', 'p', 'supplier')]);
        $line = self::lrec('l', 'commercial_document', 'librefinance.neutral.bill_line.v1', ['description' => 'Line', 'quantity' => '1', 'tax_evidence' => 'none'], [self::brl('unit_price', '1000'), self::brl('discount', '0')], [self::ref('co-a', 'bills', 'b', 'bill', 'parent')]);
        $mapper = (new ReflectionClass(NeutralBundleImportService::class))->newInstanceWithoutConstructor();
        $page = ['contacts' => [$entry($party)], 'bills' => [$entry($bill)], 'bill_lines' => [$entry($line)]];
        $first = $mapper->mapStagedPage($page, 'bills', ['b'], [], 'akaunting', 'co-a');
        $second = $mapper->mapStagedPage($page, 'bills', ['b'], [], 'akaunting', 'co-a');
        self::assertSame(1, $first['mapped'], json_encode($first['diagnostics']));
        self::assertSame($first['batch']['json'], $second['batch']['json']);
        // The purchase batch carries only the bill; the payee stays referenced by its origin identity.
        $batch = json_decode($first['batch']['json'], true);
        self::assertSame('p', $batch['bills'][0]['supplierSourceId'] ?? null);
        self::assertSame(1000, $batch['bills'][0]['totalMinor']);
        // The contact's own page keeps the payee role, never relabelled as vendor, and replays identically.
        $c1 = $mapper->mapStagedPage(['contacts' => [$entry($party)]], 'contacts', ['p'], [], 'akaunting', 'co-a');
        $c2 = $mapper->mapStagedPage(['contacts' => [$entry($party)]], 'contacts', ['p'], [], 'akaunting', 'co-a');
        self::assertSame(1, $c1['mapped'], json_encode($c1['diagnostics']));
        self::assertSame($c1['batch']['json'], $c2['batch']['json']);
        self::assertSame('payee', json_decode($c1['batch']['json'], true)['contacts'][0]['kind'] ?? null);
        // Sales never accept a payee as customer.
        $invoice = self::lrec('i', 'commercial_document', 'librefinance.neutral.invoice.v1', ['number' => 'PAYEE-S', 'issue_on' => '2026-01-05', 'due_on' => '2026-02-05', 'status' => 'open', 'country' => 'BR'], [self::brl('total', '1000'), self::brl('subtotal', '1000'), self::brl('tax', '0'), self::brl('paid', '0')], [self::ref('co-a', 'contacts', 'p', 'customer')]);
        $iline = self::lrec('il', 'commercial_document', 'librefinance.neutral.invoice_line.v1', ['description' => 'Line', 'quantity' => '1', 'tax_evidence' => 'none'], [self::brl('unit_price', '1000'), self::brl('discount', '0')], [self::ref('co-a', 'invoices', 'i', 'invoice', 'parent')]);
        $sales = $mapper->mapStagedPage(['contacts' => [$entry($party)], 'invoices' => [$entry($invoice)], 'invoice_lines' => [$entry($iline)]], 'invoices', ['i'], [], 'akaunting', 'co-a');
        self::assertSame(0, $sales['mapped']);
        self::assertContains('contact_not_customer', array_column($sales['diagnostics'], 'detail'));
    }

    public function testOversizedSingleStagedDocumentIsWithheldWithoutOfferingPartialBatch(): void {
        $entry = static function (array $record): array { $bytes = self::enc($record); return ['record' => json_decode($bytes), 'sha256' => hash('sha256', $bytes)]; };
        $party = self::lrec('v', 'master_data', 'librefinance.neutral.contact.v1', ['name' => 'Vendor', 'contact_kind' => 'vendor']);
        $bill = self::lrec('b', 'commercial_document', 'librefinance.neutral.bill.v1', ['number' => 'LARGE', 'issue_on' => '2026-01-05', 'due_on' => '2026-02-05', 'status' => 'open', 'country' => 'BR'], [self::brl('total', '19800'), self::brl('subtotal', '20000'), self::brl('tax', '0'), self::brl('paid', '0'), self::brl('withheld', '200')], [self::ref('co-a', 'contacts', 'v', 'supplier')]);
        $lines = [];
        for ($i = 0; $i < 20; ++$i) {
            $parts = [];
            for ($j = 0; $j < 10; ++$j) {
                $parts[] = ['source_id' => str_pad($i . '-' . $j, 80, 'x'), 'tax_id' => str_repeat('t', 80), 'label' => str_repeat('\\', 255), 'rate_bps' => 1, 'amount_minor' => 1];
            }
            $lines[] = self::lrec('l-' . $i, 'commercial_document', 'librefinance.neutral.bill_line.v1', ['description' => 'Line', 'quantity' => '1', 'tax_evidence' => 'recorded_withholding', 'recorded_withholdings' => $parts], [self::brl('unit_price', '1000'), self::brl('discount', '0')], [self::ref('co-a', 'bills', 'b', 'bill', 'parent')]);
        }
        $mapper = (new ReflectionClass(NeutralBundleImportService::class))->newInstanceWithoutConstructor();
        $mapped = $mapper->mapStagedPage(['contacts' => [$entry($party)], 'bills' => [$entry($bill)], 'bill_lines' => array_map($entry, $lines)], 'bills', ['b'], [], 'akaunting', 'co-a');
        self::assertSame(0, $mapped['mapped']);
        self::assertNull($mapped['batch']);
        self::assertContains('bills/b/-', self::codes($mapped, 'record_too_large'));
        // Control: exact same recorded components on a one-line document fit.
        $bill['money'] = [self::brl('total', '990'), self::brl('subtotal', '1000'), self::brl('tax', '0'), self::brl('paid', '0'), self::brl('withheld', '10')];
        $control = $mapper->mapStagedPage(['contacts' => [$entry($party)], 'bills' => [$entry($bill)], 'bill_lines' => [$entry($lines[0])]], 'bills', ['b'], [], 'akaunting', 'co-a');
        self::assertSame(1, $control['mapped'], json_encode($control['diagnostics']));
    }

    public function testUntaxedBundleNearTheByteLimitKeepsTheLegacyBudget(): void {
        // Pad the last record so the batch is exactly MAX_BYTES - 1: it fits the legacy budget
        // only if the empty taxRules key is not reserved.
        $make = static function (int $full, int $last): array {
            $items = [];
            for ($i = 1; $i <= $full; ++$i) {
                $items[] = self::rec(sprintf('i-%03d', $i), 'master_data', ['sku' => sprintf('S%03d', $i),
                    'name' => 'Item ' . $i, 'kind' => 'product', 'enabled' => true,
                    'description' => str_repeat('D', 4000)], [self::brl('unit_price', '100')]);
            }
            $items[] = self::rec('i-999', 'master_data', ['sku' => 'S999', 'name' => 'Item last',
                'kind' => 'product', 'enabled' => true, 'description' => str_repeat('D', $last)],
                [self::brl('unit_price', '100')]);
            return $items;
        };
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        // The legacy budget: skeleton with the legacy empty sections (no taxRules) plus rows + 1.
        $legacy = static function (array $doc) use ($flags): int {
            $size = strlen(json_encode(['format' => $doc['format'], 'source' => $doc['source'],
                'accounts' => [], 'contacts' => [], 'categories' => [], 'items' => [], 'bills' => []], $flags));
            foreach ($doc['items'] as $row) {
                $size += strlen(json_encode($row, $flags)) + 1;
            }
            return $size;
        };
        for ($full = 25; $full <= 33; ++$full) {
            [$manifest, $chunks] = self::bundle(['co-a' => ['items' => $make($full, 1)]]);
            $probe = $this->build($manifest, $chunks, 'co-a');
            if (count($probe['batches']) !== 1) {
                continue;
            }
            $pad = 131072 - $legacy(json_decode($probe['batches'][0]['json'], true));
            if ($pad < 0 || $pad > 3990) {
                continue;
            }
            [$manifest, $chunks] = self::bundle(['co-a' => ['items' => $make($full, 1 + $pad)]]);
            $mapped = $this->build($manifest, $chunks, 'co-a');
            self::assertSame(131072, $legacy(json_decode($mapped['batches'][0]['json'], true)));
            self::assertSame([], self::codes($mapped, 'record_too_large'));
            self::assertCount(1, $mapped['batches']);
            self::assertCount($full + 1, self::sourceIds($mapped, 'items'));
            return;
        }
        self::fail('no boundary layout found');
    }

    /** @return array<string,mixed> */
    private static function invoice(string $ws, string $id, string $number, string $status, string $total,
        ?string $paid, string $customer = 'cust-1', array $observed = []): array {
        $money = [self::brl('total', $total)];
        if ($paid !== null) {
            $money[] = self::brl('paid', $paid);
        }
        return self::rec($id, 'commercial_document', [...['number' => $number, 'issue_on' => '2026-01-05',
            'due_on' => '2026-02-05', 'status' => $status, 'country' => 'BR'], ...$observed], $money,
            [self::ref($ws, 'contacts', $customer, 'contact')]);
    }

    /** @return array<string,mixed> */
    private static function invoiceLine(string $ws, string $id, string $invoice, string $unit): array {
        return self::rec($id, 'commercial_document', ['description' => 'Synthetic line ' . $id,
            'quantity' => 1, 'tax_evidence' => 'none'], [self::brl('unit_price', $unit), self::brl('discount', '0')],
            [self::ref($ws, 'invoices', $invoice, 'invoice', 'parent')]);
    }

    /** @return array<string,list<array<string,mixed>>> */
    private static function salesCompany(string $ws): array {
        return [
            'contacts' => [self::contact('cust-1', ['kind' => 'customer']), self::contact('vendor-1')],
            'invoices' => [
                self::invoice($ws, 'i1', 'inv-1', 'open', '30000', '0'),
                self::invoice($ws, 'i2', 'inv-2', 'partial', '1000', '400'),
                self::invoice($ws, 'i3', 'inv-3', 'paid', '500', '500'),
            ],
            'invoice_lines' => [
                self::invoiceLine($ws, 'l1', 'i1', '10000'), self::invoiceLine($ws, 'l2', 'i1', '20000'),
                self::invoiceLine($ws, 'l3', 'i2', '1000'), self::invoiceLine($ws, 'l4', 'i3', '500'),
            ],
        ];
    }

    public function testMapsSalesInvoicesWithExactReceivableControlsAndNoSettlement(): void {
        [$manifest, $chunks] = self::bundle(['co-a' => self::salesCompany('co-a')]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertCount(2, $mapped['batches'], 'contacts first, sales invoices in their own later batch');
        $sales = json_decode($mapped['batches'][1]['json'], true);
        self::assertSame(['format', 'salesInvoices', 'source'],
            (static function (array $keys): array { sort($keys); return $keys; })(array_keys($sales)));
        self::assertSame([30000, 1000, 500], array_column($sales['salesInvoices'], 'totalMinor'));
        self::assertSame([0, 400, 500], array_column($sales['salesInvoices'], 'paidMinor'));
        self::assertSame(['open', 'partial', 'paid'], array_column($sales['salesInvoices'], 'status'));
        self::assertSame(['cust-1', 'cust-1', 'cust-1'], array_column($sales['salesInvoices'], 'customerSourceId'));
        self::assertArrayNotHasKey('supplierSourceId', $sales['salesInvoices'][0]);
        self::assertSame([10000, 20000], array_column($sales['salesInvoices'][0]['lines'], 'unitPriceMinor'));
        self::assertSame(['verified' => 3, 'mapped' => 3, 'withheld' => 0], $mapped['records']['invoices']);
        self::assertSame(['verified' => 4, 'mapped' => 4, 'withheld' => 0], $mapped['records']['invoice_lines']);
        // Independent controls: 30000 + 1000 + 500 and (30000 - 0) + (1000 - 400) + (500 - 500).
        self::assertSame([['control' => 'invoices_total', 'currency' => 'BRL', 'scale' => 2, 'minor' => '31500'],
            ['control' => 'invoices_outstanding', 'currency' => 'BRL', 'scale' => 2, 'minor' => '30600']],
            $mapped['controls']);
        $this->assertNoPostingWords($mapped['batches'][1]['json']);
    }

    public function testSalesInvoiceRejectionsAreExplicitAndNeverInferred(): void {
        $resources = self::salesCompany('co-a');
        $resources['invoices'][] = self::invoice('co-a', 'i4', 'inv-4', 'open', '100', '0', 'vendor-1');
        $resources['invoices'][] = self::invoice('co-a', 'i5', 'inv-5', 'paid', '500', '100');
        $resources['invoices'][] = self::invoice('co-a', 'i6', 'inv-6', 'partial', '100', null);
        $resources['invoices'][] = self::invoice('co-a', 'i7', 'inv-7', 'open', '999', '0');
        $resources['invoices'][] = self::invoice('co-a', 'i8', 'inv-8', 'overdue', '100', '0');
        foreach (['i4' => '100', 'i5' => '500', 'i6' => '100', 'i7' => '1000', 'i8' => '100'] as $id => $unit) {
            $resources['invoice_lines'][] = self::invoiceLine('co-a', 'x' . $id, $id, $unit);
        }
        [$manifest, $chunks] = self::bundle(['co-a' => $resources]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertContains('invoices/i4/contact', self::codes($mapped, 'unresolved_reference'));
        self::assertContains('invoices/i5/status', self::codes($mapped, 'bill_payment_review_required'));
        self::assertContains('invoices/i6/status', self::codes($mapped, 'bill_payment_review_required'));
        self::assertContains('invoices/i7/total', self::codes($mapped, 'incompatible_invoice_layout'));
        self::assertContains('invoices/i8/status', self::codes($mapped, 'unqualified_field'));
        self::assertSame([], self::codes($mapped, 'incompatible_bill_layout'));
        $sales = json_decode($mapped['batches'][1]['json'], true);
        self::assertSame(['i1', 'i2', 'i3'], array_column($sales['salesInvoices'], 'sourceId'));
        self::assertSame(['verified' => 8, 'mapped' => 3, 'withheld' => 5], $mapped['records']['invoices']);
    }

    /** @param list<array{0:string,1:string,2:int}> $money role, currency, scale */
    private static function moneyBill(string $id, array $money): array {
        $rows = array_map(static fn(array $m): array => ['role' => $m[0], 'minor' => '100',
            'currency' => $m[1], 'scale' => $m[2]], $money);
        return self::rec($id, 'commercial_document', ['number' => 'N-' . $id, 'issue_on' => '2026-01-05',
            'due_on' => '2026-02-05', 'status' => 'open', 'country' => 'BR'], $rows,
            [self::ref('co-a', 'contacts', 's1', 'contact')]);
    }

    /** @return array<string,mixed> */
    private function inventoryOf(array $bills, int $offset = 0, int $per = 250): array {
        [$manifest, $chunks] = self::bundle(['co-a' => ['contacts' => [self::contact('s1')], 'bills' => $bills]], $per);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        return (new ReflectionMethod(NeutralBundleImportService::class, 'inventory'))
            ->invoke(null, 7, $mapped, $offset);
    }

    /** @return array<string,string> bundle row id => classification */
    private static function bundleClasses(array $inventory): array {
        $out = [];
        foreach ($inventory['rows'] as $row) {
            if ($row['source'] === 'bundle' && $row['resource'] === 'bills') {
                $out[$row['recordId']] = $row['classification'];
            }
        }
        return $out;
    }

    public function testCurrencyInventoryClassifiesMixedCurrenciesIncompatibleScalesAndUnknownCodes(): void {
        $inventory = $this->inventoryOf([
            self::moneyBill('b1', [['total', 'BRL', 2], ['paid', 'BRL', 2]]),
            self::moneyBill('b2', [['total', 'USD', 2]]),
            self::moneyBill('b3', [['total', 'JPY', 2]]),
            self::moneyBill('b4', [['total', 'KWD', 2]]),
            self::moneyBill('b5', [['total', 'XYZ', 2]]),
            self::moneyBill('b6', [['total', 'BRL', 2], ['paid', 'USD', 2]]),
            self::moneyBill('b7', [['total', 'KWD', 3], ['paid', 'KWD', 2]]),
            self::moneyBill('b8', [['total', 'JPY', 0]]),
        ]);
        self::assertSame(['b1' => 'supported_creatable', 'b2' => 'supported_rate_only',
            'b3' => 'inconsistent', 'b4' => 'inconsistent', 'b5' => 'unsupported_currency',
            'b6' => 'inconsistent', 'b7' => 'inconsistent', 'b8' => 'inconsistent'],
            self::bundleClasses($inventory));
        self::assertFalse($inventory['writes']);
        self::assertSame(1, $inventory['registryVersion']);
        self::assertFalse($inventory['truncated']);
        self::assertNull($inventory['nextOffset']);
        self::assertSame($inventory['total'], $inventory['returned']);
        self::assertSame(array_sum($inventory['classes']), $inventory['totals']['entries']);
        $bundle = array_values(array_filter($inventory['counts'], static fn(array $c): bool => $c['source'] === 'bundle'
            && $c['resource'] === 'bills'));
        $byKey = [];
        foreach ($bundle as $c) {
            $byKey[$c['currency'] . '/' . $c['scale'] . '/' . $c['classification']] = $c['entries'];
        }
        self::assertSame(2, $byKey['BRL/2/supported_creatable']);
        self::assertSame(1, $byKey['USD/2/supported_rate_only']);
        self::assertSame(1, $byKey['XYZ/2/unsupported_currency']);
        // JPY is declared at 2 and at 0 inside the same resource: both observations are incompatible.
        self::assertSame(1, $byKey['JPY/0/inconsistent']);
        self::assertSame(1, $byKey['JPY/2/inconsistent']);
        self::assertArrayNotHasKey('JPY/0/supported_creatable', $byKey);
    }

    public function testCurrencyInventoryFlagsAResourceScaleConflictAndAScaleMismatchAlone(): void {
        $inventory = $this->inventoryOf([
            self::moneyBill('a1', [['total', 'JPY', 2]]),
            self::moneyBill('a2', [['total', 'JPY', 2]]),
        ]);
        self::assertSame(['a1' => 'scale_mismatch', 'a2' => 'scale_mismatch'], self::bundleClasses($inventory));
        $conflict = $this->inventoryOf([
            self::moneyBill('a1', [['total', 'JPY', 2]]),
            self::moneyBill('a2', [['total', 'JPY', 0]]),
        ]);
        self::assertSame(['a1' => 'inconsistent', 'a2' => 'inconsistent'], self::bundleClasses($conflict));
    }

    public function testCurrencyInventoryReportsVerifiedScaleNineAndItsResourceConflict(): void {
        $conflict = $this->inventoryOf([
            self::moneyBill('c1', [['total', 'USD', 2]]),
            self::moneyBill('c2', [['total', 'USD', 9]]),
        ]);
        self::assertSame(['c1' => 'inconsistent', 'c2' => 'inconsistent'], self::bundleClasses($conflict));
        $details = [];
        foreach ($conflict['rows'] as $row) {
            if ($row['source'] === 'bundle' && $row['resource'] === 'bills') {
                $details[$row['recordId']] = $row['detail'];
            }
        }
        self::assertSame(['c1' => 'resource_scale_conflict', 'c2' => 'resource_scale_conflict'], $details);
        $byKey = [];
        foreach ($conflict['counts'] as $c) {
            if ($c['source'] === 'bundle' && $c['resource'] === 'bills') {
                $byKey[$c['currency'] . '/' . $c['scale'] . '/' . $c['classification']] = $c['entries'];
            }
        }
        self::assertSame(['USD/2/inconsistent' => 1, 'USD/9/inconsistent' => 1], $byKey);
        $alone = $this->inventoryOf([self::moneyBill('c3', [['total', 'USD', 9]])]);
        self::assertSame(['c3' => 'scale_mismatch'], self::bundleClasses($alone));
        // Control: USD/2 only stays unchanged.
        $control = $this->inventoryOf([self::moneyBill('c4', [['total', 'USD', 2]])]);
        self::assertSame(['c4' => 'supported_rate_only'], self::bundleClasses($control));
    }

    public function testLargeCapturesSpanPagesWithExactTotalsAndNoSilentTruncation(): void {
        $bills = [];
        for ($i = 0; $i < 620; $i++) {
            $bills[] = self::moneyBill(sprintf('b%04d', $i), [['total', 'USD', 2], ['paid', 'USD', 2]]);
        }
        $first = $this->inventoryOf($bills, 0, 100);
        self::assertSame(NeutralBundleImportService::MAX_INVENTORY_ROWS, $first['returned']);
        self::assertTrue($first['truncated']);
        self::assertSame(NeutralBundleImportService::MAX_INVENTORY_ROWS, $first['nextOffset']);
        $seen = $first['rows'];
        $page = $first;
        while ($page['truncated']) {
            $page = $this->inventoryOf($bills, $page['nextOffset'], 100);
            self::assertSame($first['inventoryHash'], $page['inventoryHash']);
            $seen = [...$seen, ...$page['rows']];
        }
        self::assertCount($first['total'], $seen);
        self::assertGreaterThan(NeutralBundleImportService::MAX_INVENTORY_ROWS, $first['total']);
        $bundleEntries = 0;
        foreach ($first['counts'] as $c) {
            if ($c['source'] === 'bundle' && $c['resource'] === 'bills') {
                $bundleEntries += $c['entries'];
                self::assertSame(620, $c['records']);
            }
        }
        self::assertSame(1240, $bundleEntries);
        self::assertSame(array_sum($first['classes']), $first['totals']['entries']);
        $past = $this->inventoryOf($bills, $first['total'] + 10, 100);
        self::assertSame([], $past['rows']);
        self::assertFalse($past['truncated']);
    }

    public function testInventoryExposesUnavailableCoverageForMissingChunkAndKeepsVerifiedDistinct(): void {
        $inventory = static fn(array $mapped): array => (new ReflectionMethod(NeutralBundleImportService::class, 'inventory'))
            ->invoke(null, 7, $mapped, 0);
        $resources = ['contacts' => [self::contact('s1')],
            'bills' => [self::moneyBill('b1', [['total', 'USD', 2]]), self::moneyBill('b2', [['total', 'USD', 2]])]];
        [$manifest, $chunks] = self::bundle(['co-a' => $resources], 1);
        $complete = $inventory($this->build($manifest, $chunks, 'co-a'));
        $states = array_column($complete['coverage'], 'state', 'resource');
        self::assertSame('mapped', $states['bills']);
        self::assertNotContains('bills', $complete['unavailableResources']);

        foreach (json_decode($manifest, true)['chunks'] as $d) {
            if ($d['resource'] === 'bills') {
                unset($chunks[$d['id']]);
            }
        }
        $mapped = $this->build($manifest, $chunks, 'co-a');
        $missing = $inventory($mapped);
        $coverage = array_column($missing['coverage'], null, 'resource');
        self::assertSame('unavailable', $coverage['bills']['state']);
        self::assertSame('chunk_unverified', $coverage['bills']['reason']);
        self::assertSame($mapped['coverage'], $missing['coverage']);
        self::assertContains('bills', $missing['unavailableResources']);
        self::assertFalse($missing['evidenceComplete']);
        self::assertSame([], self::bundleClasses($missing));
        self::assertNotSame($complete['inventoryHash'], $missing['inventoryHash']);
    }

    public function testStagedAccountWithoutDeclaredScaleIsUnresolvedNotOmitted(): void {
        [$manifest, $chunks] = self::bundle(['co-a' => ['accounts' => [self::rec('cash', 'master_data',
            ['code' => 'cx', 'name' => 'Cash', 'kind' => 'cash', 'enabled' => true, 'balance_as_of' => '2026-01-31'],
            [self::brl('opening_balance', '10000'), self::brl('current_balance', '-250')])],
            'contacts' => [self::contact('s1')],
            'bills' => [self::bill('co-a', 'b1', 'nb-1', '10000', 's1')],
            'bill_lines' => [self::line('co-a', 'l1', 'b1', '10000')]]]);
        $inventory = (new ReflectionMethod(NeutralBundleImportService::class, 'inventory'))
            ->invoke(null, 7, $this->build($manifest, $chunks, 'co-a'), 0);
        $staged = array_values(array_filter($inventory['rows'],
            static fn(array $r): bool => $r['source'] === 'staged' && $r['resource'] === 'accounts'));
        self::assertCount(1, $staged);
        self::assertSame('cash', $staged[0]['recordId']);
        self::assertSame('unresolved', $staged[0]['classification']);
        self::assertSame('scale_missing_or_malformed', $staged[0]['detail']);
        $accountCounts = array_values(array_filter($inventory['counts'],
            static fn(array $c): bool => $c['source'] === 'staged' && $c['resource'] === 'accounts'));
        self::assertCount(1, $accountCounts);
        self::assertSame('BRL', $accountCounts[0]['currency']);
        self::assertNull($accountCounts[0]['scale']);
        self::assertSame('unresolved', $accountCounts[0]['classification']);
        self::assertGreaterThan(0, $inventory['classes']['unresolved']);
        self::assertSame($inventory['classes']['unresolved'] + array_sum(array_diff_key($inventory['classes'],
            ['unresolved' => 0])), $inventory['totals']['entries']);
        // Control: the bill maps (it has lines), so staged bill rows exist and stay resolved.
        $bills = array_values(array_filter($inventory['rows'],
            static fn(array $r): bool => $r['source'] === 'staged' && $r['resource'] === 'bills'));
        self::assertNotEmpty($bills, 'the mapped bill must be staged');
        foreach ($bills as $b) {
            self::assertNotSame('unresolved', $b['classification']);
        }
    }

    public function testRepeatedInventoriesAreIdenticalAndWriteNothing(): void {
        $bills = [self::moneyBill('b1', [['total', 'BRL', 2]]), self::moneyBill('b2', [['total', 'EUR', 2]])];
        $one = $this->inventoryOf($bills);
        $two = $this->inventoryOf($bills);
        self::assertSame($one, $two);
        self::assertFalse($one['writes']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $one['inventoryHash']);
    }

    public function testCurrencyInventoryChecksImportsReadBeforeAnyMappingWork(): void {
        $finance = (new ReflectionClass(new class() extends \OCA\LibreFinance\PublicAPI\FinanceApi {
            public function __construct() {}

            public function requireModuleCapability(int $spaceId, string $moduleId, string $capability): void {
                throw new DomainException($capability === 'imports.read' ? 'permission_denied' : 'wrong_capability');
            }
        }))->newInstanceWithoutConstructor();
        $service = (new ReflectionClass(NeutralBundleImportService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(NeutralBundleImportService::class, 'finance'))->setValue($service, $finance);
        try {
            $service->currencyInventory(7, 'not json', 'co-a', 0);
            self::fail('imports.read was not enforced');
        } catch (DomainException $e) {
            self::assertSame('permission_denied', $e->getMessage());
            self::assertSame(403, NeutralBundleImportService::httpStatus($e->getMessage()));
        }
    }

    /** @return array<string,mixed> */
    private static function cfDefinition(string $id, string $key, string $type, string $entity = 'contact',
        array $over = []): array {
        return self::lrec($id, 'master_data', 'librefinance.neutral.custom_field_definition.v1',
            [...['key' => $key, 'label' => 'Synthetic ' . $key, 'field_type' => $type,
                'entity_kind' => $entity, 'required' => false], ...$over]);
    }

    /** @return array<string,mixed> */
    private static function cfValue(string $id, string $entityId, string $key, string $value,
        string $entity = 'contact'): array {
        return self::lrec($id, 'master_data', 'librefinance.neutral.custom_field_value.v1',
            ['entity_kind' => $entity, 'entity_id' => $entityId, 'definition_key' => $key, 'value' => $value]);
    }

    public function testCustomFieldsMapTypedExactValuesInDependencyOrder(): void {
        [$manifest, $chunks] = self::bundle(['co-a' => [
            'contacts' => [self::contact('cust-1', ['kind' => 'customer'])],
            'custom_field_definitions' => [
                self::cfDefinition('d-region', 'region', 'select', 'contact', ['options' => ['north', 'south']]),
                self::cfDefinition('d-score', 'score', 'number'),
                self::cfDefinition('d-flag', 'is_vip', 'boolean'),
            ],
            'custom_field_values' => [
                self::cfValue('v-region', 'cust-1', 'region', 'north'),
                self::cfValue('v-score', 'cust-1', 'score', '10.50'),
                self::cfValue('v-flag', 'cust-1', 'is_vip', 'true'),
            ],
        ]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertCount(3, $mapped['batches'], 'contacts, then definitions, then values');
        self::assertSame(['contacts' => 1], $mapped['batches'][0]['counts']);
        self::assertSame(['customFieldDefinitions' => 3], $mapped['batches'][1]['counts']);
        self::assertSame(['customFieldValues' => 3], $mapped['batches'][2]['counts']);
        $definitions = json_decode($mapped['batches'][1]['json'], true)['customFieldDefinitions'];
        self::assertSame(['d-flag', 'd-region', 'd-score'], array_column($definitions, 'sourceId'));
        self::assertSame(['north', 'south'], $definitions[1]['options']);
        self::assertSame('select', $definitions[1]['type']);
        $values = json_decode($mapped['batches'][2]['json'], true)['customFieldValues'];
        self::assertSame(['v-flag', 'v-region', 'v-score'], array_column($values, 'sourceId'));
        // Exact types: a boolean is a boolean, a decimal stays the same string.
        self::assertTrue($values[0]['value']);
        self::assertSame('north', $values[1]['value']);
        self::assertSame('10.50', $values[2]['value']);
        self::assertSame('d-score', $values[2]['definitionSourceId']);
        self::assertSame('cust-1', $values[2]['entitySourceId']);
        self::assertSame(['verified' => 3, 'mapped' => 3, 'withheld' => 0], $mapped['records']['custom_field_definitions']);
        self::assertSame(['verified' => 3, 'mapped' => 3, 'withheld' => 0], $mapped['records']['custom_field_values']);
        $this->assertNoPostingWords($mapped['batches'][1]['json'] . $mapped['batches'][2]['json']);
        // Deterministic: a second mapping of the same bundle is byte-identical.
        self::assertSame($mapped['mappingHash'], $this->build($manifest, $chunks, 'co-a')['mappingHash']);
    }

    public function testCustomFieldDiagnosticsAreDistinctAndNeverCoerce(): void {
        $definitions = [
            self::cfDefinition('d-ok', 'region', 'text'),
            self::cfDefinition('d-type', 'ratio', 'currency'),
            self::cfDefinition('d-company', 'company_note', 'text', 'company'),
            self::cfDefinition('d-req', 'must_have', 'text', 'contact', ['required' => true]),
            self::cfDefinition('d-num', 'score', 'number'),
            self::cfDefinition('d-flag', 'is_vip', 'boolean'),
        ];
        [$manifest, $chunks] = self::bundle(['co-a' => [
            'contacts' => [self::contact('cust-1', ['kind' => 'customer'])],
            'custom_field_definitions' => $definitions,
            'custom_field_values' => [
                self::cfValue('v-ok', 'cust-1', 'region', 'north'),
                self::cfValue('v-unmapped', 'ghost', 'region', 'north'),
                self::cfValue('v-nodef', 'cust-1', 'nothing', 'x'),
                self::cfValue('v-badnum', 'cust-1', 'score', '1,5'),
                self::cfValue('v-badflag', 'cust-1', 'is_vip', 'yes'),
                self::cfValue('v-company', 'co-1', 'company_note', 'x', 'company'),
            ],
        ]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertSame(['custom_field_definitions/d-type/field_type'],
            self::codes($mapped, 'custom_field_type_unsupported'));
        self::assertEqualsCanonicalizing(['custom_field_definitions/d-company/entity_kind',
            'custom_field_values/v-company/entity_kind'], self::codes($mapped, 'custom_field_entity_unsupported'));
        self::assertSame(['custom_field_definitions/d-req/required'],
            self::codes($mapped, 'custom_field_required_interaction'));
        self::assertSame(['custom_field_values/v-unmapped/entity_id'],
            self::codes($mapped, 'custom_field_entity_unmapped'));
        self::assertSame(['custom_field_values/v-nodef/definition_key'],
            self::codes($mapped, 'custom_field_definition_unmapped'));
        self::assertEqualsCanonicalizing(['custom_field_values/v-badnum/value', 'custom_field_values/v-badflag/value'],
            self::codes($mapped, 'unqualified_field'));
        self::assertSame(['d-flag', 'd-num', 'd-ok'], self::sourceIds($mapped, 'customFieldDefinitions'));
        self::assertSame(['v-ok'], self::sourceIds($mapped, 'customFieldValues'));
        self::assertSame(['verified' => 6, 'mapped' => 3, 'withheld' => 3], $mapped['records']['custom_field_definitions']);
        self::assertSame(['verified' => 6, 'mapped' => 1, 'withheld' => 5], $mapped['records']['custom_field_values']);
    }

    public function testDirectBundleRejectsJournalCustomFieldsPerRecord(): void {
        // A journal value names a source cash transaction whose journal only the staged plan can
        // resolve. A direct bundle rejects the journal kind per record; the rest still maps.
        [$manifest, $chunks] = self::bundle(['co-a' => [
            'contacts' => [self::contact('c-1')],
            'custom_field_definitions' => [self::cfDefinition('d-month', 'transaction_of_month', 'text', 'journal'),
                self::cfDefinition('d-code', 'supplier_code', 'text')],
            'custom_field_values' => [self::cfValue('v-month', 'tx-1', 'transaction_of_month', '2026-03', 'journal'),
                self::cfValue('v-code', 'c-1', 'supplier_code', 'SUP-1')],
        ]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertSame(['d-code'], self::sourceIds($mapped, 'customFieldDefinitions'));
        self::assertSame(['v-code'], self::sourceIds($mapped, 'customFieldValues'));
        self::assertSame(['custom_field_definitions/d-month/entity_kind', 'custom_field_values/v-month/entity_kind'],
            self::codes($mapped, 'custom_field_entity_unsupported'));
    }

    public function testStagedCustomFieldPagesMapDefinitionsAndValuesWithoutTheirEntities(): void {
        $entry = static function (array $record): array {
            $bytes = self::enc($record);
            return ['record' => json_decode($bytes), 'sha256' => hash('sha256', $bytes)];
        };
        $mapper = (new ReflectionClass(NeutralBundleImportService::class))->newInstanceWithoutConstructor();
        $definitions = [
            self::cfDefinition('d-pct', 'discount_percentage', 'number', 'invoice'),
            self::cfDefinition('d-flag', 'archive', 'boolean', 'bill'),
            self::cfDefinition('d-mode', 'production_treatment', 'select', 'invoice',
                ['options' => ['Synthetic automatic', 'Synthetic include', 'Synthetic ignore']]),
            self::cfDefinition('d-month', 'transaction_of_month', 'text', 'journal'),
        ];
        $page = $mapper->mapStagedPage(['custom_field_definitions' => array_map($entry, $definitions)],
            'custom_field_definitions', ['d-flag', 'd-mode', 'd-month', 'd-pct'], [], 'akaunting', 'co-a');
        self::assertSame(4, $page['mapped'], json_encode($page['diagnostics']));
        self::assertSame(['customFieldDefinitions' => 4], $page['batch']['counts']);
        $values = [
            self::cfValue('v-pct', 'inv-1', 'discount_percentage', '30', 'invoice'),
            self::cfValue('v-flag', 'bill-1', 'archive', 'true', 'bill'),
            self::cfValue('v-mode', 'inv-1', 'production_treatment', 'Synthetic ignore', 'invoice'),
            self::cfValue('v-month', 'tx-1', 'transaction_of_month', '2026-03', 'journal'),
            self::cfValue('v-bad', 'inv-2', 'discount_percentage', '30%', 'invoice'),
            self::cfValue('v-gone', 'inv-3', 'discount_percentage', '10', 'invoice'),
        ];
        $groups = ['custom_field_values' => array_map($entry, $values),
            'custom_field_definitions' => array_map($entry, $definitions)];
        $blocked = ['custom_field_values' => ['v-gone' => 'custom_field_entity_not_imported']];
        $ids = ['v-bad', 'v-flag', 'v-gone', 'v-mode', 'v-month', 'v-pct'];
        $first = $mapper->mapStagedPage($groups, 'custom_field_values', $ids, $blocked, 'akaunting', 'co-a');
        $second = $mapper->mapStagedPage($groups, 'custom_field_values', $ids, $blocked, 'akaunting', 'co-a');
        self::assertSame(4, $first['mapped'], json_encode($first['diagnostics']));
        self::assertSame($first['batch']['json'], $second['batch']['json']);
        $batch = json_decode($first['batch']['json'], true);
        self::assertArrayNotHasKey('customFieldDefinitions', $batch, 'only the page values are applied');
        $byId = array_column($batch['customFieldValues'], null, 'sourceId');
        self::assertSame(['v-flag', 'v-mode', 'v-month', 'v-pct'], array_keys($byId));
        self::assertTrue($byId['v-flag']['value']);
        self::assertSame('30', $byId['v-pct']['value']);
        self::assertSame('d-pct', $byId['v-pct']['definitionSourceId']);
        self::assertSame(['journal', 'tx-1'], [$byId['v-month']['entityKind'], $byId['v-month']['entitySourceId']]);
        $codes = array_map(static fn(array $d): string => $d['code'] . '/' . $d['recordId'], $first['diagnostics']);
        self::assertContains('unqualified_field/v-bad', $codes);
        self::assertContains('capture_mapping_conflict/v-gone', $codes);
    }

    public function testCustomFieldDefinitionLimitAndAmbiguousKeysAreReported(): void {
        $definitions = [];
        for ($i = 1; $i <= 31; $i++) {
            $definitions[] = self::cfDefinition(sprintf('d%02d', $i), sprintf('f%02d', $i), 'text');
        }
        $definitions[] = self::cfDefinition('dup-a', 'twin', 'text', 'item');
        $definitions[] = self::cfDefinition('dup-b', 'twin', 'integer', 'item');
        [$manifest, $chunks] = self::bundle(['co-a' => ['custom_field_definitions' => $definitions]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertSame(['custom_field_definitions/d31/entity_kind'], self::codes($mapped, 'custom_field_limit'));
        self::assertEqualsCanonicalizing(['custom_field_definitions/dup-a/key', 'custom_field_definitions/dup-b/key'],
            self::codes($mapped, 'duplicate_destination_key'));
        self::assertCount(30, self::sourceIds($mapped, 'customFieldDefinitions'));
        self::assertNotContains('d31', self::sourceIds($mapped, 'customFieldDefinitions'));
    }

    public function testCustomFieldRecordsWithoutLayoutAreNeverMapped(): void {
        [$manifest, $chunks] = self::bundle(['co-a' => [
            'contacts' => [self::contact('cust-1', ['kind' => 'customer'])],
            'custom_field_definitions' => [self::rec('d-raw', 'master_data', ['key' => 'region', 'label' => 'R',
                'field_type' => 'text', 'entity_kind' => 'contact', 'required' => false])],
        ]]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertSame([], self::sourceIds($mapped, 'customFieldDefinitions'));
        self::assertSame(['custom_field_definitions/d-raw/layout_missing'], self::codes($mapped, 'layout_unqualified'));
    }

    public function testBundlesWithoutCustomFieldsKeepTheirPreviousShape(): void {
        [$manifest, $chunks] = self::bundle(['co-a' => self::company('co-a')]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertArrayNotHasKey('custom_field_definitions', $mapped['records']);
        self::assertArrayNotHasKey('custom_field_values', $mapped['records']);
        self::assertNotContains('custom_field_definitions', array_column($mapped['coverage'], 'resource'));
        foreach ($mapped['batches'] as $batch) {
            self::assertArrayNotHasKey('customFieldDefinitions', $batch['counts']);
            self::assertArrayNotHasKey('customFieldValues', $batch['counts']);
        }
    }

    public function testBundlesWithoutSalesInvoicesKeepTheirPreviousShape(): void {
        [$manifest, $chunks] = self::bundle(['co-a' => self::company('co-a')]);
        $mapped = $this->build($manifest, $chunks, 'co-a');
        self::assertArrayNotHasKey('invoices', $mapped['records']);
        self::assertArrayNotHasKey('invoice_lines', $mapped['records']);
        self::assertNotContains('invoices', array_column($mapped['coverage'], 'resource'));
        foreach ($mapped['batches'] as $batch) {
            self::assertArrayNotHasKey('salesInvoices', $batch['counts']);
        }
    }

    /** @return array<string,mixed> */
    private static function attachment(string $ws, string $id, array $over = []): array {
        return ['id' => $id, 'version' => 'v1', 'kind' => 'source_only', 'state' => 'active',
            'createdAt' => null, 'updatedAt' => null, 'money' => [],
            'references' => [self::ref($ws, 'bills', 'bill-1', 'subject')], 'artifacts' => [],
            'fields' => $over + ['layout' => 'librefinance.neutral.attachment.v1', 'origin_id' => $id,
                'subject_type' => 'bill', 'role' => 'original', 'size' => 5,
                'sha256' => hash('sha256', 'bytes-' . $id)]];
    }

    /**
     * @param array<string,array<string,mixed>> $records attachment records by ID
     * @param array<int,array<string,mixed>> $live live observation by file ID
     * @param array<string,array{fileId:int,subjectId:string}> $maps
     * @return array{0:array<string,mixed>,1:object}
     */
    private function attachmentPlan(array $records, array $live, array $maps,
        string $revision = 'w000000000000000000000000', string $instance = 'inst-1'): array {
        $workspaces = ['co-a' => ['contacts' => [self::contact('vendor-1')],
            'bills' => [self::bill('co-a', 'bill-1', 'B-1', '1000', 'vendor-1')],
            'attachments' => array_values($records)]];
        [$manifestText, $chunks] = self::bundle($workspaces);
        $report = (new BundleValidator())->inspectVerified($manifestText, $chunks, []);
        $manifest = json_decode($manifestText, true, 32, JSON_THROW_ON_ERROR);
        $fake = new class($live, $revision) {
            /** @var list<int> */
            public array $asked = [];
            public function __construct(private array $live, private string $revision) {}
            public function observeFiles(int $spaceId, array $ids): array {
                $this->asked = $ids;
                $files = [];
                foreach ($ids as $id) {
                    $files[$id] = $this->live[$id] ?? ['status' => 'missing', 'size' => null,
                        'sha256' => null, 'expectedRevision' => null];
                }
                return ['workspaceRevision' => $this->revision, 'files' => $files];
            }
        };
        $service = (new ReflectionClass(NeutralBundleImportService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(NeutralBundleImportService::class, 'evidence'))->setValue($service, $fake);
        $plan = (new ReflectionMethod(NeutralBundleImportService::class, 'attachmentsFrom'))->invoke($service,
            7, $manifestText, $manifest, $report, $manifest['workspaces'][0], 'generic', $instance,
            ['co-a' => 'inst-1'], $maps);
        return [$plan, $fake];
    }

    /** @return array<string,mixed> */
    private static function liveFile(string $id, int $size = 5, ?string $hash = null): array {
        $hash ??= hash('sha256', 'bytes-' . $id);
        return ['status' => 'ok', 'size' => $size, 'sha256' => $hash, 'expectedRevision' => 'v' . $id . ':' . $hash];
    }

    public function testAttachmentPreviewReportsVerifiedMissingMismatchAndUnsupportedFromTheLiveObservation(): void {
        $records = [];
        foreach (['ok', 'size', 'hash', 'gone', 'nomap', 'deriv', 'big', 'toolarge'] as $id) {
            $records[$id] = self::attachment('co-a', $id, match ($id) {
                'deriv' => ['role' => 'derivative'],
                'toolarge' => ['size' => 16777217],
                default => [],
            });
        }
        $live = [11 => self::liveFile('ok'), 12 => self::liveFile('size', 6),
            13 => self::liveFile('hash', 5, hash('sha256', 'other')),
            17 => ['status' => 'too_large', 'size' => null, 'sha256' => null, 'expectedRevision' => null]];
        $maps = ['ok' => ['fileId' => 11, 'subjectId' => 'inv-1'], 'size' => ['fileId' => 12, 'subjectId' => 'inv-1'],
            'hash' => ['fileId' => 13, 'subjectId' => 'inv-1'], 'gone' => ['fileId' => 14, 'subjectId' => 'inv-1'],
            'deriv' => ['fileId' => 16, 'subjectId' => 'inv-1'], 'big' => ['fileId' => 17, 'subjectId' => 'inv-1'],
            'toolarge' => ['fileId' => 18, 'subjectId' => 'inv-1']];
        [$plan, $fake] = $this->attachmentPlan($records, $live, $maps);
        $by = array_column($plan['entries'], null, 'recordId');
        self::assertSame('verified', $by['ok']['status']);
        self::assertSame('vok:' . hash('sha256', 'bytes-ok'), $by['ok']['expectedRevision']);
        self::assertSame(hash('sha256', 'bytes-ok'), $by['ok']['observedSha256']);
        self::assertSame('mismatch', $by['size']['status']);
        self::assertSame(['size_mismatch'], $by['size']['reasons']);
        self::assertSame(6, $by['size']['observedSize']);
        self::assertSame('mismatch', $by['hash']['status']);
        self::assertSame(['sha256_mismatch'], $by['hash']['reasons']);
        self::assertNull($by['hash']['expectedRevision']);
        self::assertSame('missing', $by['gone']['status']);
        self::assertSame('missing', $by['nomap']['status']);
        self::assertSame(['file_mapping_absent'], $by['nomap']['reasons']);
        self::assertSame('unsupported', $by['deriv']['status']);
        self::assertSame(['role_not_mapped'], $by['deriv']['reasons']);
        self::assertSame('unsupported', $by['big']['status']);
        self::assertSame(['file_over_limit'], $by['big']['reasons']);
        self::assertSame('unsupported', $by['toolarge']['status']);
        self::assertContains('field_invalid:size', $by['toolarge']['reasons']);
        self::assertSame(['verified' => 1, 'missing' => 2, 'mismatch' => 2, 'unsupported' => 3], $plan['summary']);
        self::assertFalse($plan['writes']);
        // The durable source identity is a one-way digest of system, instance, workspace and origin ID.
        self::assertSame('o' . hash('sha256', implode("\0", ['generic', 'inst-1', 'co-a', 'ok'])),
            $plan['_origins']['ok']);
        self::assertNotSame($plan['_origins']['ok'], $plan['_origins']['size']);
        // Only qualified original relationships are observed; a derivative or invalid record never is.
        self::assertSame([17, 14, 13, 11, 12], $fake->asked); // record ID order
        // A match is never claimed without a live hash.
        foreach ($plan['entries'] as $entry) {
            if ($entry['status'] === 'verified') {
                self::assertNotNull($entry['observedSha256']);
                self::assertNotNull($entry['expectedRevision']);
            } else {
                self::assertNull($entry['expectedRevision']);
            }
        }
    }

    public function testAttachmentPreviewDigestBindsTheLiveRevisionAndTheWorkspaceRevision(): void {
        $records = ['ok' => self::attachment('co-a', 'ok')];
        $maps = ['ok' => ['fileId' => 11, 'subjectId' => 'inv-1']];
        [$a] = $this->attachmentPlan($records, [11 => self::liveFile('ok')], $maps);
        [$again] = $this->attachmentPlan($records, [11 => self::liveFile('ok')], $maps);
        self::assertSame($a['digest'], $again['digest']);
        $moved = self::liveFile('ok');
        $moved['expectedRevision'] = 'vnew:' . hash('sha256', 'bytes-ok');
        [$b] = $this->attachmentPlan($records, [11 => $moved], $maps);
        self::assertNotSame($a['digest'], $b['digest']);
        [$c] = $this->attachmentPlan($records, [11 => self::liveFile('ok')], $maps, 'w' . str_repeat('1', 24));
        self::assertNotSame($a['digest'], $c['digest']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $a['digest']);
    }

    public function testAttachmentPreviewRefusesAConflictingSourceBindingAndInvalidMappings(): void {
        $records = ['ok' => self::attachment('co-a', 'ok')];
        try {
            $this->attachmentPlan($records, [], [], 'w000000000000000000000000', 'other-instance');
            self::fail('a conflicting source binding must refuse');
        } catch (DomainException $e) {
            self::assertSame('source_binding_conflict', $e->getMessage());
        }
        $mapping = new ReflectionMethod(NeutralBundleImportService::class, 'attachmentMappings');
        foreach ([
            [['recordId' => 'a', 'fileId' => 1, 'subjectId' => 's'], ['recordId' => 'a', 'fileId' => 2, 'subjectId' => 's']],
            [['recordId' => 'a', 'fileId' => 1, 'subjectId' => 's'], ['recordId' => 'b', 'fileId' => 1, 'subjectId' => 's']],
            [['recordId' => 'a', 'fileId' => 0, 'subjectId' => 's']],
            [['recordId' => 'a', 'fileId' => 1, 'subjectId' => '../s']],
            [['recordId' => 'a', 'fileId' => 1, 'subjectId' => 's', 'path' => '/x']],
            'not-a-list',
        ] as $bad) {
            try {
                $mapping->invoke(null, $bad);
                self::fail('invalid mapping accepted');
            } catch (DomainException $e) {
                self::assertSame('invalid_attachment_mapping', $e->getMessage());
            }
        }
        self::assertSame(['a' => ['fileId' => 1, 'subjectId' => 's']],
            $mapping->invoke(null, [['recordId' => 'a', 'fileId' => 1, 'subjectId' => 's']]));
    }
}
