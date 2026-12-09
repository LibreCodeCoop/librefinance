<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use OCA\LibreFinance\Service\HistoricalRelationshipPreviewService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** Pure classification of synthetic historical relationship graphs; no I/O. */
final class HistoricalRelationshipPreviewServiceTest extends TestCase {
    private const W = 'co-1';

    private static function rec(string $resource, string $id, array $over = []): array {
        return [...[
            'workspaceId' => self::W, 'resource' => $resource, 'id' => $id,
            'kind' => 'settlement', 'state' => 'active', 'money' => [], 'references' => [],
            'fields' => ['observed' => []],
        ], ...$over];
    }

    private static function money(string $minor, string $currency = 'BRL', int $scale = 2): array {
        return [['role' => 'amount', 'minor' => $minor, 'currency' => $currency, 'scale' => $scale]];
    }

    private static function ref(string $resource, string $id, string $role, string $type = 'reference'): array {
        return ['workspaceId' => self::W, 'resource' => $resource, 'id' => $id, 'role' => $role, 'type' => $type];
    }

    private static function movement(string $id, string $type, string $minor, string $account,
        array $observed = [], array $refs = [], array $over = []): array {
        return self::rec('settlements', $id, [...[
            'money' => self::money($minor),
            'references' => [...[self::ref('accounts', $account, 'account')], ...$refs],
            'fields' => ['observed' => [...['type' => $type, 'paid_at' => '2024-03-05 10:00:00',
                'status' => 'paid-' . $id], ...$observed]],
        ], ...$over]);
    }

    private static function bill(string $id, string $minor): array {
        return self::rec('bills', $id, ['kind' => 'commercial_document', 'money' => self::money($minor),
            'fields' => ['observed' => ['issued_at' => '2024-03-01', 'status' => 'open']]]);
    }

    private static function accounts(): array {
        return [self::rec('accounts', 'a1', ['kind' => 'master_data']),
            self::rec('accounts', 'a2', ['kind' => 'master_data'])];
    }

    private static function collections(array $unknown = []): array {
        $out = [];
        foreach (['accounts', 'settlements', 'payments', 'transfers', 'reconciliations',
            'bank_statement_lines', 'bills', 'invoices'] as $resource) {
            $status = $unknown[$resource] ?? 'complete';
            $out[] = ['workspaceId' => self::W, 'resource' => $resource, 'status' => $status,
                'known' => in_array($status, ['complete', 'empty'], true)];
        }
        return $out;
    }

    private function plan(array $records, array $unknown = [], array $mappings = [],
        array $staged = [], int $limit = 100, int $offset = 0): array {
        $service = (new ReflectionClass(HistoricalRelationshipPreviewService::class))->newInstanceWithoutConstructor();
        return $service->plan(['source' => ['system' => 'akaunting', 'instanceId' => 'inst-1'],
            'snapshotId' => 'snap-1', 'cutoff' => '2024-12-31T00:00:00Z',
            'status' => $unknown === [] ? 'complete' : 'incomplete',
            'collections' => self::collections($unknown), 'records' => $records],
            $mappings, $staged, $limit, $offset);
    }

    /** @return array<string,array<string,mixed>> */
    private static function byId(array $plan): array {
        $out = [];
        foreach ($plan['items'] as $item) {
            $out[$item['resource'] . '/' . $item['id']] = $item;
        }
        return $out;
    }

    private function completeGraph(): array {
        return [...self::accounts(), self::bill('b1', '10000'),
            self::movement('s1', 'expense', '4000', 'a1', ['reference' => 'R1'],
                [self::ref('bills', 'b1', 'bill', 'parent')]),
            self::movement('s2', 'income', '2500', 'a1', ['reference' => 'R2']),
            self::movement('t1', 'expense-transfer', '700', 'a1', ['reference' => 'TR']),
            self::movement('t2', 'income-transfer', '700', 'a2', ['reference' => 'TR']),
            self::rec('reconciliations', 'rc1', ['kind' => 'bank_evidence',
                'references' => [self::ref('settlements', 's2', 'settlement')]])];
    }

    public function testCompleteGraphClassifiesEachEconomicEventOnce(): void {
        $plan = $this->plan($this->completeGraph());
        $items = self::byId($plan);
        self::assertSame('document_settlement', $items['settlements/s1']['classification']);
        self::assertSame('standalone_movement', $items['settlements/s2']['classification']);
        self::assertSame('transfer_leg', $items['settlements/t1']['classification']);
        self::assertTrue($items['settlements/t1']['counted']);
        self::assertFalse($items['settlements/t2']['counted'], 'second paired leg is the same economic event');
        self::assertSame($items['settlements/t1']['eventKey'], $items['settlements/t2']['eventKey']);
        self::assertContains('paired_transfer', $items['settlements/t1']['evidence']);
        self::assertSame('reconciliation', $items['reconciliations/rc1']['classification']);
        self::assertFalse($items['reconciliations/rc1']['counted']);
        self::assertSame(3, $plan['counts']['economicEvents']);
        self::assertSame('2024-03-05', $items['settlements/s1']['date']);
        self::assertSame('paid-s1', $items['settlements/s1']['status']);
        self::assertTrue($plan['complete']);
        self::assertSame('matched', $plan['controlTotalCheck']['status']);
        $totals = [];
        foreach ($plan['controlTotals'] as $t) {
            $totals[$t['accountSourceId']] = [$t['inflowMinor'], $t['outflowMinor'], $t['netMinor']];
        }
        self::assertSame(['2500', '4700', '-2200'], $totals['a1']);
        self::assertSame(['700', '0', '700'], $totals['a2']);
        self::assertTrue($plan['readOnly']);
        self::assertFalse($plan['postingCreated']);
        self::assertFalse($plan['paymentCreated']);
        self::assertFalse($plan['reconciliationCreated']);
        self::assertFalse($plan['sourceActivated']);
    }

    public function testPartialPaymentAndDocumentAllocation(): void {
        $items = self::byId($this->plan($this->completeGraph()));
        self::assertSame('partial', $items['bills/b1']['allocation']['state']);
        self::assertSame('4000', $items['bills/b1']['allocation']['allocatedMinor']);
        self::assertSame('6000', $items['bills/b1']['allocation']['remainingMinor']);
        self::assertContains('partial_payment', $items['settlements/s1']['evidence']);
    }

    public function testConflictingAllocationExceedsTheDocumentTotal(): void {
        $records = [...self::accounts(), self::bill('b1', '1000'),
            self::movement('s1', 'expense', '700', 'a1', [], [self::ref('bills', 'b1', 'bill', 'parent')]),
            self::movement('s2', 'expense', '700', 'a1', [], [self::ref('bills', 'b1', 'bill', 'parent')])];
        $items = self::byId($this->plan($records));
        self::assertSame('conflict', $items['bills/b1']['allocation']['state']);
        self::assertNull($items['bills/b1']['allocation']['remainingMinor']);
        self::assertContains('conflicting_allocation', $items['settlements/s1']['evidence']);
        self::assertContains('conflicting_allocation', $items['settlements/s2']['evidence']);
    }

    public function testCurrencyMismatchAgainstDocumentIsConflict(): void {
        $records = [...self::accounts(), self::bill('b1', '1000'),
            self::movement('s1', 'expense', '1000', 'a1', [], [self::ref('bills', 'b1', 'bill', 'parent')],
                ['money' => self::money('1000', 'USD')])];
        $items = self::byId($this->plan($records));
        self::assertSame('conflict', $items['bills/b1']['allocation']['state']);
    }

    public function testSharedReferenceIsEvidenceButIdenticalOriginIsCountedOnce(): void {
        $records = [...self::accounts(),
            self::movement('s1', 'income', '100', 'a1', ['reference' => 'SHARED']),
            self::movement('s2', 'income', '250', 'a1', ['reference' => 'SHARED']),
            self::movement('s3', 'income', '100', 'a1', ['reference' => 'SHARED'])];
        $plan = $this->plan($records);
        $items = self::byId($plan);
        self::assertContains('shared_transaction_reference', $items['settlements/s1']['evidence']);
        self::assertContains('shared_transaction_reference', $items['settlements/s2']['evidence']);
        self::assertTrue($items['settlements/s2']['counted']);
        self::assertFalse($items['settlements/s3']['counted']);
        self::assertContains('duplicate_origin', $items['settlements/s3']['evidence']);
        self::assertSame('co-1/settlements/s1', $items['settlements/s3']['eventKey']);
        self::assertSame(2, $plan['counts']['economicEvents']);
        self::assertSame('350', $plan['controlTotals'][0]['inflowMinor']);
    }

    public function testUnpairedAndMismatchedTransferLegsAreReported(): void {
        $records = [...self::accounts(),
            self::movement('t1', 'expense-transfer', '700', 'a1', ['reference' => 'ONE']),
            self::movement('t2', 'income-transfer', '701', 'a2', ['reference' => 'TWO']),
            self::movement('t3', 'income-transfer', '5', 'a2', ['reference' => 'PAIR']),
            self::movement('t4', 'expense-transfer', '6', 'a1', ['reference' => 'PAIR'])];
        $items = self::byId($this->plan($records));
        self::assertContains('transfer_leg_unpaired', $items['settlements/t1']['evidence']);
        self::assertContains('transfer_leg_unpaired', $items['settlements/t2']['evidence']);
        self::assertContains('transfer_pair_conflict', $items['settlements/t3']['evidence']);
        self::assertContains('transfer_pair_conflict', $items['settlements/t4']['evidence']);
    }

    public function testExplicitTransferCountsOnceAndItsLegsOnlyAsEvidence(): void {
        $records = [...self::accounts(),
            self::movement('l1', 'expense-transfer', '900', 'a1'),
            self::movement('l2', 'income-transfer', '900', 'a2'),
            self::rec('transfers', 'tr1', ['money' => self::money('900'), 'references' => [
                self::ref('accounts', 'a1', 'from_account'), self::ref('accounts', 'a2', 'to_account'),
                self::ref('settlements', 'l1', 'from_transaction'), self::ref('settlements', 'l2', 'to_transaction')],
                'fields' => ['observed' => ['paid_at' => '2024-02-02', 'status' => 'done']]])];
        $plan = $this->plan($records);
        $items = self::byId($plan);
        self::assertTrue($items['transfers/tr1']['counted']);
        self::assertFalse($items['settlements/l1']['counted']);
        self::assertFalse($items['settlements/l2']['counted']);
        self::assertSame(1, $plan['counts']['economicEvents']);
        self::assertNotContains('transfer_leg_missing', $items['transfers/tr1']['evidence']);
        self::assertSame(['900', '0', '900'], [$plan['controlTotals'][1]['inflowMinor'],
            $plan['controlTotals'][1]['outflowMinor'], $plan['controlTotals'][1]['netMinor']]);
    }

    public function testInaccessibleCollectionsAreUnknownNotEmpty(): void {
        $records = [...self::accounts(), self::bill('b1', '1000'),
            self::rec('reconciliations', 'rc1', ['kind' => 'bank_evidence',
                'references' => [self::ref('settlements', 'gone', 'settlement')]])];
        $plan = $this->plan($records, ['settlements' => 'access_denied', 'payments' => 'missing_capability']);
        $items = self::byId($plan);
        self::assertSame('unknown', $items['bills/b1']['allocation']['state']);
        self::assertContains('settlement_collection_unknown', $items['bills/b1']['evidence']);
        self::assertContains('reconciliation_target_collection_unknown', $items['reconciliations/rc1']['evidence']);
        self::assertNotContains('reconciliation_target_unresolved', $items['reconciliations/rc1']['evidence']);
        self::assertFalse($plan['complete']);
        $known = [];
        foreach ($plan['collections'] as $c) {
            $known[$c['resource']] = [$c['status'], $c['known']];
        }
        self::assertSame(['access_denied', false], $known['settlements']);
    }

    public function testIncompleteGraphReportsUnresolvedTargets(): void {
        $records = [...self::accounts(),
            self::movement('s1', 'income', '10', 'a9', [], [self::ref('bills', 'nope', 'bill', 'parent')]),
            self::rec('reconciliations', 'rc1', ['kind' => 'bank_evidence',
                'references' => [self::ref('settlements', 'nope', 'settlement')]])];
        $items = self::byId($this->plan($records));
        self::assertContains('document_target_unresolved', $items['settlements/s1']['evidence']);
        self::assertContains('account_target_unresolved', $items['settlements/s1']['evidence']);
        self::assertContains('destination_account_unmapped', $items['settlements/s1']['evidence']);
        self::assertContains('reconciliation_target_unresolved', $items['reconciliations/rc1']['evidence']);
        self::assertContains('reconciliation_without_movement', $items['reconciliations/rc1']['evidence']);
    }

    public function testDestinationRelationshipsUseMappingAndStagingIdentities(): void {
        $records = [...self::accounts(), self::movement('s1', 'income', '10', 'a1'),
            self::movement('s2', 'income', '20', 'a1'), self::movement('s3', 'income', '30', 'a1')];
        $mappings = ['account' => [self::W => ['a1' => ['targetId' => 77, 'payloadHash' => 'h']]],
            'transaction' => [self::W => [
                's1' => ['targetId' => 5, 'payloadHash' => 'h'],
                's2' => ['targetId' => 5, 'payloadHash' => 'h'],
                's3' => ['targetId' => 6, 'payloadHash' => 'h']]]];
        $items = self::byId($this->plan($records, [], $mappings, ['transaction' => [5 => 'pending']]));
        self::assertSame('mapped_present', $items['settlements/s1']['destination']['state']);
        self::assertSame('pending', $items['settlements/s1']['destination']['targetStatus']);
        self::assertSame('mapped_target_missing', $items['settlements/s3']['destination']['state']);
        self::assertStringStartsWith('lfm:', $items['settlements/s1']['destination']['stagingExternalId']);
        self::assertContains('duplicate_origin', $items['settlements/s1']['evidence']);
        self::assertContains('duplicate_origin', $items['settlements/s2']['evidence']);
        self::assertSame(77, $items['settlements/s1']['destinationAccountId']);
        $unknown = self::byId($this->plan($records, [], $mappings, ['transaction' => null]));
        self::assertSame('mapped_state_unknown', $unknown['settlements/s1']['destination']['state']);
    }

    public function testExactMinorUnitsAtThirtyEightDigitsAndDeterministicReplay(): void {
        $big = str_repeat('9', 37) . '8';
        $records = [...self::accounts(), self::movement('s1', 'income', $big, 'a1'),
            self::movement('s2', 'income', '1', 'a1'), self::movement('s3', 'expense', '1', 'a2')];
        $first = $this->plan($records);
        $replay = $this->plan(array_reverse($records));
        self::assertSame(str_repeat('9', 38), $first['controlTotals'][0]['netMinor']);
        self::assertSame('-1', $first['controlTotals'][1]['netMinor']);
        self::assertSame($first, $replay);
        self::assertSame($first['planHash'], $replay['planHash']);
    }

    public function testPagingIsBoundedAndOrdered(): void {
        $records = [...self::accounts(), self::movement('s1', 'income', '1', 'a1'),
            self::movement('s2', 'income', '2', 'a1'), self::movement('s3', 'income', '3', 'a1')];
        $page = $this->plan($records, [], [], [], 2, 0);
        self::assertSame(['s1', 's2'], array_column($page['items'], 'id'));
        self::assertSame(2, $page['nextOffset']);
        $last = $this->plan($records, [], [], [], 2, 2);
        self::assertSame(['s3'], array_column($last['items'], 'id'));
        self::assertNull($last['nextOffset']);
        self::assertSame($page['planHash'], $last['planHash']);
    }
}
