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
        array $staged = [], int $limit = 100, int $offset = 0, string $instance = 'inst-1',
        array $owners = [self::W => 'inst-1'], array $refIndex = []): array {
        $service = (new ReflectionClass(HistoricalRelationshipPreviewService::class))->newInstanceWithoutConstructor();
        return $service->plan(['source' => ['system' => 'akaunting', 'instanceId' => $instance],
            'snapshotId' => 'snap-1', 'cutoff' => '2024-12-31T00:00:00Z',
            'status' => $unknown === [] ? 'complete' : 'incomplete',
            'collections' => self::collections($unknown), 'records' => $records,
            'referenceIndex' => $refIndex],
            $mappings, $staged, $limit, $offset, $owners);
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

    private function transferWithBillParent(bool $withParent): array {
        return [...self::accounts(), self::bill('b1', '10000'),
            self::movement('x', 'expense-transfer', '100', 'a1', [],
                $withParent ? [self::ref('bills', 'b1', 'bill', 'parent')] : []),
            self::movement('y', 'income-transfer', '100', 'a2'),
            self::rec('transfers', 'tr1', ['money' => self::money('100'), 'references' => [
                self::ref('accounts', 'a1', 'from_account'), self::ref('accounts', 'a2', 'to_account'),
                self::ref('settlements', 'x', 'from_transaction'), self::ref('settlements', 'y', 'to_transaction')],
                'fields' => ['observed' => ['paid_at' => '2024-02-02', 'status' => 'done']]])];
    }

    public function testTransferOwnedLegWithBillParentIsADisputedAllocationMember(): void {
        $items = self::byId($this->plan($this->transferWithBillParent(true)));
        $alloc = $items['bills/b1']['allocation'];
        self::assertSame('conflict', $alloc['state']);
        self::assertSame(['x'], $alloc['settlementIds']);
        self::assertSame('0', $alloc['allocatedMinor']);
        self::assertContains('conflicting_allocation', $items['bills/b1']['evidence']);
        self::assertContains('conflicting_allocation', $items['settlements/x']['evidence']);
        self::assertSame('transfer_leg', $items['settlements/x']['classification']);
        self::assertFalse($items['settlements/x']['counted']);

        $control = self::byId($this->plan($this->transferWithBillParent(false)));
        self::assertSame('unallocated', $control['bills/b1']['allocation']['state']);
        self::assertSame([], $control['bills/b1']['allocation']['settlementIds']);
        self::assertNotContains('conflicting_allocation', $control['settlements/x']['evidence']);
    }

    public function testUndeclaredPaymentsScopeIsUnknownWhateverTheSourceSystemClaims(): void {
        $records = [...self::accounts(), self::bill('b1', '100'),
            self::movement('s1', 'expense', '40', 'a1', [], [self::ref('bills', 'b1', 'bill', 'parent')])];
        $collections = array_values(array_filter(self::collections([]),
            static fn (array $c): bool => $c['resource'] !== 'payments'));
        $run = function (string $system) use ($records, $collections): array {
            $service = (new ReflectionClass(HistoricalRelationshipPreviewService::class))->newInstanceWithoutConstructor();
            return self::byId($service->plan(['source' => ['system' => $system, 'instanceId' => 'inst-1'],
                'snapshotId' => 'snap-1', 'cutoff' => '2024-12-31T00:00:00Z', 'status' => 'complete',
                'collections' => $collections, 'records' => $records], [], [], 100, 0));
        };
        $akaunting = $run('akaunting');
        self::assertSame('unknown', $akaunting['bills/b1']['allocation']['state']);
        self::assertNull($akaunting['bills/b1']['allocation']['remainingMinor']);
        self::assertContains('settlement_collection_unknown', $akaunting['bills/b1']['evidence']);
        // Control: a declared (here empty) payments scope makes the exact remainder known.
        $declared = self::byId((new ReflectionClass(HistoricalRelationshipPreviewService::class))
            ->newInstanceWithoutConstructor()->plan(['source' => ['system' => 'akaunting', 'instanceId' => 'inst-1'],
                'snapshotId' => 'snap-1', 'cutoff' => '2024-12-31T00:00:00Z', 'status' => 'complete',
                'collections' => self::collections(['payments' => 'empty']), 'records' => $records], [], [], 100, 0));
        self::assertSame('partial', $declared['bills/b1']['allocation']['state']);
        self::assertSame('60', $declared['bills/b1']['allocation']['remainingMinor']);
        $other = $run('generic');
        self::assertSame('unknown', $other['bills/b1']['allocation']['state']);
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
        self::assertNotContains('document_target_unresolved', $items['settlements/l1']['evidence']);
        self::assertNotContains('document_target_unresolved', $items['settlements/l2']['evidence']);
        self::assertSame(['900', '0', '900'], [$plan['controlTotals'][1]['inflowMinor'],
            $plan['controlTotals'][1]['outflowMinor'], $plan['controlTotals'][1]['netMinor']]);
    }

    public function testWithheldBankingMappingsLeaveTheCollectionUnknownNotUnmapped(): void {
        $records = [...self::accounts(), self::movement('s1', 'income', '10', 'a1')];
        $denied = self::byId($this->plan($records, [], [], ['transaction' => null]));
        self::assertSame('mapped_state_unknown', $denied['settlements/s1']['destination']['state']);
        self::assertNull($denied['settlements/s1']['destination']['targetId']);
        self::assertContains('destination_state_unknown', $denied['settlements/s1']['evidence']);
        $allowed = self::byId($this->plan($records, [], [], ['transaction' => []]));
        self::assertSame('unmapped', $allowed['settlements/s1']['destination']['state']);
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

    public function testMappedAccountWithUnverifiedInstanceIsNotReportedUnmapped(): void {
        $records = [...self::accounts(), self::movement('s1', 'income', '10', 'a1'),
            self::rec('transfers', 'tr1', ['money' => self::money('900'), 'references' => [
                self::ref('accounts', 'a1', 'from_account'), self::ref('accounts', 'a2', 'to_account')],
                'fields' => ['observed' => ['paid_at' => '2024-02-02', 'status' => 'done']]])];
        $mappings = ['account' => [self::W => ['a1' => ['targetId' => 77, 'payloadHash' => 'h']]]];
        $unverified = self::byId($this->plan($records, [], $mappings, [], 100, 0, 'inst-1', []));
        foreach (['settlements/s1', 'transfers/tr1'] as $key) {
            self::assertContains('destination_account_instance_unverified', $unverified[$key]['evidence']);
            self::assertNull($unverified[$key]['destinationAccountId']);
        }
        self::assertNotContains('destination_account_unmapped', $unverified['settlements/s1']['evidence']);
        self::assertContains('destination_account_unmapped', $unverified['transfers/tr1']['evidence'],
            'a2 is absent from the mappings (control)');
        $verified = self::byId($this->plan($records, [], $mappings));
        self::assertNotContains('destination_account_instance_unverified', $verified['settlements/s1']['evidence']);
        self::assertNotContains('destination_account_unmapped', $verified['settlements/s1']['evidence']);
        self::assertSame(77, $verified['settlements/s1']['destinationAccountId']);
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

    public function testMappingFromAnotherSourceInstanceIsNotConfirmed(): void {
        $records = [...self::accounts(), self::movement('s1', 'income', '10', 'a1')];
        $mappings = ['account' => [self::W => ['a1' => ['targetId' => 77, 'payloadHash' => 'h']]],
            'transaction' => [self::W => ['s1' => ['targetId' => 5, 'payloadHash' => 'h']]]];
        $staged = ['transaction' => [5 => 'pending']];
        $other = self::byId($this->plan($records, [], $mappings, $staged, 100, 0, 'inst-B'));
        self::assertSame('mapped_instance_unverified', $other['settlements/s1']['destination']['state']);
        self::assertNull($other['settlements/s1']['destination']['targetId']);
        self::assertContains('destination_instance_unverified', $other['settlements/s1']['evidence']);
        $unowned = self::byId($this->plan($records, [], $mappings, $staged, 100, 0, 'inst-1', []));
        self::assertSame('mapped_instance_unverified', $unowned['settlements/s1']['destination']['state']);
        $same = self::byId($this->plan($records, [], $mappings, $staged));
        self::assertSame('mapped_present', $same['settlements/s1']['destination']['state']);
        self::assertSame(5, $same['settlements/s1']['destination']['targetId']);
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

    public function testSharedReferenceWithDifferentSplitIdsLeavesLegsUnpaired(): void {
        $legs = static fn(string $s1, string $s2): array => [...self::accounts(),
            self::movement('t1', 'expense-transfer', '700', 'a1', ['reference' => 'R', 'split_id' => $s1]),
            self::movement('t2', 'income-transfer', '700', 'a2', ['reference' => 'R', 'split_id' => $s2])];
        $plan = $this->plan($legs('s1', 's2'));
        $items = self::byId($plan);
        foreach (['settlements/t1', 'settlements/t2'] as $k) {
            self::assertContains('transfer_leg_unpaired', $items[$k]['evidence']);
            self::assertNotContains('paired_transfer', $items[$k]['evidence']);
            self::assertTrue($items[$k]['counted']);
        }
        $paired = self::byId($this->plan($legs('s1', 's1')));
        self::assertContains('paired_transfer', $paired['settlements/t1']['evidence']);
        self::assertFalse($paired['settlements/t2']['counted']);
    }

    public function testDeletedLegNeverPairsAndActiveLegStaysCounted(): void {
        $plan = $this->plan([...self::accounts(),
            self::movement('t1', 'expense-transfer', '700', 'a1', ['reference' => 'R']),
            self::movement('t2', 'income-transfer', '700', 'a2', ['reference' => 'R'], [], ['state' => 'deleted'])]);
        $items = self::byId($plan);
        self::assertTrue($items['settlements/t1']['counted']);
        self::assertContains('transfer_leg_unpaired', $items['settlements/t1']['evidence']);
        self::assertNotContains('paired_transfer', $items['settlements/t1']['evidence']);
        self::assertContains('source_deleted', $items['settlements/t2']['evidence']);
        self::assertFalse($items['settlements/t2']['counted']);
        self::assertSame('700', $plan['controlTotals'][0]['outflowMinor']);
    }

    public function testDuplicateKeyIncludesParentDocumentAndIsDelimiterSafe(): void {
        $parent = static fn(string $b): array => [self::ref('bills', $b, 'bill', 'parent')];
        $plan = $this->plan([...self::accounts(), self::bill('b1', '100'), self::bill('b2', '100'),
            self::bill('b3', '100'),
            self::movement('s1', 'expense', '100', 'a1', ['reference' => 'X'], $parent('b1')),
            self::movement('s2', 'expense', '100', 'a1', ['reference' => 'X'], $parent('b2')),
            self::movement('s3', 'expense', '100', 'a1', ['reference' => 'Y'], $parent('b3')),
            self::movement('s4', 'expense', '100', 'a1', ['reference' => 'Y'], $parent('b3')),
            self::movement('s5', 'income', '5', 'a1', ['reference' => 'R|income']),
            self::movement('s6', 'income|income', '5', 'a1', ['reference' => 'R'])]);
        $items = self::byId($plan);
        self::assertTrue($items['settlements/s1']['counted']);
        self::assertTrue($items['settlements/s2']['counted']);
        self::assertNotContains('duplicate_origin', $items['settlements/s2']['evidence']);
        self::assertSame('settled', $items['bills/b1']['allocation']['state']);
        self::assertSame('settled', $items['bills/b2']['allocation']['state']);
        self::assertFalse($items['settlements/s4']['counted']);
        self::assertContains('duplicate_origin', $items['settlements/s4']['evidence']);
        self::assertTrue($items['settlements/s5']['counted']);
        self::assertTrue($items['settlements/s6']['counted']);
        self::assertNotContains('duplicate_origin', $items['settlements/s6']['evidence']);
    }

    public function testSettlementAndPaymentWithOneIdHaveAmbiguousDestination(): void {
        $records = [...self::accounts(), self::movement('42', 'income', '10', 'a1'),
            self::movement('42', 'income', '20', 'a1', [], [], ['resource' => 'payments'])];
        $mappings = ['transaction' => [self::W => ['42' => ['targetId' => 5, 'payloadHash' => 'h']]]];
        $items = self::byId($this->plan($records, [], $mappings, ['transaction' => [5 => 'pending']]));
        foreach (['settlements/42', 'payments/42'] as $k) {
            self::assertSame('ambiguous', $items[$k]['destination']['state']);
            self::assertNull($items[$k]['destination']['targetId']);
            self::assertContains('destination_ambiguous', $items[$k]['evidence']);
            self::assertNotContains('duplicate_origin', $items[$k]['evidence']);
        }
        $single = self::byId($this->plan([...self::accounts(), self::movement('42', 'income', '10', 'a1')],
            [], $mappings, ['transaction' => [5 => 'pending']]));
        self::assertSame('mapped_present', $single['settlements/42']['destination']['state']);
    }

    public function testSettlementWithTwoParentsIsAmbiguousAndNeverSplit(): void {
        $plan = $this->plan([...self::accounts(), self::bill('A', '100'), self::bill('B', '100'),
            self::movement('s1', 'expense', '100', 'a1', [], [
                self::ref('bills', 'A', 'bill', 'parent'), self::ref('bills', 'B', 'bill', 'parent')])]);
        $items = self::byId($plan);
        foreach (['bills/A', 'bills/B'] as $k) {
            self::assertSame('ambiguous', $items[$k]['allocation']['state']);
            self::assertNull($items[$k]['allocation']['remainingMinor']);
        }
        self::assertContains('ambiguous_allocation', $items['settlements/s1']['evidence']);
        self::assertSame('100', $plan['controlTotals'][0]['outflowMinor']);
        $single = self::byId($this->plan([...self::accounts(), self::bill('A', '100'),
            self::movement('s1', 'expense', '100', 'a1', [], [self::ref('bills', 'A', 'bill', 'parent')])]));
        self::assertSame('settled', $single['bills/A']['allocation']['state']);
    }

    public function testNegativeLinkedSettlementIsConflictNotKnownBalance(): void {
        $items = self::byId($this->plan([...self::accounts(), self::bill('b1', '100'),
            self::movement('s1', 'expense', '-50', 'a1', [], [self::ref('bills', 'b1', 'bill', 'parent')])]));
        self::assertSame('conflict', $items['bills/b1']['allocation']['state']);
        self::assertNull($items['bills/b1']['allocation']['remainingMinor']);
        self::assertContains('conflicting_allocation', $items['settlements/s1']['evidence']);
        self::assertContains('conflicting_allocation', $items['bills/b1']['evidence']);
        $ok = self::byId($this->plan([...self::accounts(), self::bill('b1', '100'),
            self::movement('s1', 'expense', '40', 'a1', [], [self::ref('bills', 'b1', 'bill', 'parent')])]));
        self::assertSame('partial', $ok['bills/b1']['allocation']['state']);
        self::assertSame('60', $ok['bills/b1']['allocation']['remainingMinor']);
    }

    public function testReconciliationsAreCountedAsDistinctRecords(): void {
        $base = [...self::accounts(), self::movement('m1', 'income', '10', 'a1')];
        $one = self::byId($this->plan([...$base, self::rec('reconciliations', 'rc1', ['kind' => 'bank_evidence',
            'references' => [self::ref('settlements', 'm1', 'first'), self::ref('settlements', 'm1', 'second')]])]));
        self::assertNotContains('multiple_reconciliations', $one['settlements/m1']['evidence']);
        self::assertNotContains('multiple_reconciliations', $one['reconciliations/rc1']['evidence']);
        $two = self::byId($this->plan([...$base,
            self::rec('reconciliations', 'rc1', ['kind' => 'bank_evidence', 'references' => [self::ref('settlements', 'm1', 'a')]]),
            self::rec('reconciliations', 'rc2', ['kind' => 'bank_evidence', 'references' => [self::ref('settlements', 'm1', 'a')]])]));
        foreach (['settlements/m1', 'reconciliations/rc1', 'reconciliations/rc2'] as $k) {
            self::assertContains('multiple_reconciliations', $two[$k]['evidence']);
        }
    }

    public function testTwoActiveTransfersClaimingOneLegAreCountedOnce(): void {
        $transfer = static fn(string $id, array $over = []): array => self::rec('transfers', $id, [...[
            'money' => self::money('900'), 'references' => [
                self::ref('accounts', 'a1', 'from_account'), self::ref('accounts', 'a2', 'to_account'),
                self::ref('settlements', 'm1', 'from_transaction'), self::ref('settlements', 'm2', 'to_transaction')],
            'fields' => ['observed' => ['paid_at' => '2024-02-02']]], ...$over]);
        $records = fn(array $second = []): array => [...self::accounts(),
            self::movement('m1', 'expense-transfer', '900', 'a1'), self::movement('m2', 'income-transfer', '900', 'a2'),
            $transfer('tr1'), $transfer('tr2', $second)];
        $plan = $this->plan($records());
        $items = self::byId($plan);
        foreach (['settlements/m1', 'transfers/tr1', 'transfers/tr2'] as $k) {
            self::assertContains('transfer_leg_multiple_owners', $items[$k]['evidence']);
        }
        self::assertTrue($items['transfers/tr1']['counted']);
        self::assertFalse($items['transfers/tr2']['counted']);
        self::assertSame(1, $plan['counts']['economicEvents']);
        self::assertSame('900', $plan['controlTotals'][1]['inflowMinor']);
        self::assertSame('unverified', $plan['controlTotalCheck']['status']);
        self::assertSame($plan['planHash'], $this->plan($records())['planHash']);
        $deleted = self::byId($this->plan($records(['state' => 'deleted'])));
        self::assertNotContains('transfer_leg_multiple_owners', $deleted['settlements/m1']['evidence']);
    }

    public function testTransferWithBothRolesOnOneMovementIsMissingALeg(): void {
        $transfer = static fn(string $to): array => self::rec('transfers', 'tr1', [
            'money' => self::money('700'), 'references' => [
                self::ref('accounts', 'a1', 'from_account'), self::ref('accounts', 'a2', 'to_account'),
                self::ref('settlements', 'm1', 'from_transaction'), self::ref('settlements', $to, 'to_transaction')],
            'fields' => ['observed' => ['paid_at' => '2024-02-02']]]);
        $same = self::byId($this->plan([...self::accounts(),
            self::movement('m1', 'expense-transfer', '700', 'a1'), $transfer('m1')]));
        self::assertContains('transfer_leg_missing', $same['transfers/tr1']['evidence']);
        $two = self::byId($this->plan([...self::accounts(),
            self::movement('m1', 'expense-transfer', '700', 'a1'),
            self::movement('m2', 'income-transfer', '700', 'a2'), $transfer('m2')]));
        self::assertNotContains('transfer_leg_missing', $two['transfers/tr1']['evidence']);
    }

    public function testTransferWithTwoLegsInOneRoleIsAmbiguousAndKeepsLegsCounted(): void {
        $transfer = self::rec('transfers', 'tr1', [
            'money' => self::money('700'), 'references' => [
                self::ref('accounts', 'a1', 'from_account'), self::ref('accounts', 'a2', 'to_account'),
                self::ref('settlements', 'm1', 'from_transaction'), self::ref('settlements', 'm2', 'from_transaction'),
                self::ref('settlements', 'm3', 'to_transaction')],
            'fields' => ['observed' => ['paid_at' => '2024-02-02']]]);
        $plan = $this->plan([...self::accounts(),
            self::movement('m1', 'expense-transfer', '700', 'a1'),
            self::movement('m2', 'expense-transfer', '700', 'a1'),
            self::movement('m3', 'income-transfer', '700', 'a2'), $transfer]);
        $items = self::byId($plan);
        self::assertContains('transfer_leg_ambiguous', $items['transfers/tr1']['evidence']);
        self::assertFalse($items['transfers/tr1']['counted']);
        foreach (['settlements/m1', 'settlements/m2', 'settlements/m3'] as $k) {
            self::assertTrue($items[$k]['counted']);
        }
        self::assertSame('unverified', $plan['controlTotalCheck']['status']);
        $normal = self::byId($this->plan([...self::accounts(),
            self::movement('m1', 'expense-transfer', '700', 'a1'),
            self::movement('m3', 'income-transfer', '700', 'a2'),
            self::rec('transfers', 'tr1', ['money' => self::money('700'), 'references' => [
                self::ref('accounts', 'a1', 'from_account'), self::ref('accounts', 'a2', 'to_account'),
                self::ref('settlements', 'm1', 'from_transaction'), self::ref('settlements', 'm3', 'to_transaction')],
                'fields' => ['observed' => ['paid_at' => '2024-02-02']]])]));
        self::assertNotContains('transfer_leg_ambiguous', $normal['transfers/tr1']['evidence']);
        self::assertTrue($normal['transfers/tr1']['counted']);
        self::assertFalse($normal['settlements/m1']['counted']);
    }

    public function testTransferWithoutAccountReferencesKeepsPerAccountTotalsFromLegs(): void {
        $build = fn(array $accountRefs): array => $this->plan([...self::accounts(),
            self::movement('m1', 'expense-transfer', '700', 'a1'),
            self::movement('m2', 'income-transfer', '700', 'a2'),
            self::rec('transfers', 'tr1', ['money' => self::money('700'), 'references' => [
                ...$accountRefs,
                self::ref('settlements', 'm1', 'from_transaction'), self::ref('settlements', 'm2', 'to_transaction')],
                'fields' => ['observed' => ['paid_at' => '2024-02-02']]])]);
        $totals = static function (array $plan): array {
            $out = [];
            foreach ($plan['controlTotals'] as $t) {
                $out[(string)$t['accountSourceId']] = [$t['inflowMinor'], $t['outflowMinor']];
            }
            return $out;
        };
        $with = $build([self::ref('accounts', 'a1', 'from_account'), self::ref('accounts', 'a2', 'to_account')]);
        $without = $build([]);
        self::assertSame('700', $totals($with)['a1'][1]);
        self::assertSame('700', $totals($with)['a2'][0]);
        self::assertSame('700', $totals($without)['a1'][1]);
        self::assertSame('700', $totals($without)['a2'][0]);
        self::assertArrayNotHasKey('', $totals($without));
        self::assertContains('transfer_account_missing', self::byId($without)['transfers/tr1']['evidence']);
        self::assertSame(1, $without['counts']['economicEvents']);
    }

    public function testSettlementWithUnknownDirectionNeverSatisfiesADocument(): void {
        $plan = $this->plan([...self::accounts(), self::bill('b1', '100'),
            self::movement('s1', 'adjustment', '100', 'a1', [], [self::ref('bills', 'b1', 'bill', 'parent')])]);
        $items = self::byId($plan);
        self::assertSame('conflict', $items['bills/b1']['allocation']['state']);
        self::assertNull($items['bills/b1']['allocation']['remainingMinor']);
        self::assertContains('conflicting_allocation', $items['settlements/s1']['evidence']);
        $ok = self::byId($this->plan([...self::accounts(), self::bill('b1', '100'),
            self::movement('s1', 'expense', '100', 'a1', [], [self::ref('bills', 'b1', 'bill', 'parent')])]));
        self::assertSame('settled', $ok['bills/b1']['allocation']['state']);
    }

    public function testPairedTransferKeepsBothAccountsWhateverTheKeyOrder(): void {
        $items = self::byId($this->plan([...self::accounts(),
            self::movement('a_in', 'income-transfer', '700', 'a2', ['reference' => 'R']),
            self::movement('z_out', 'expense-transfer', '700', 'a1', ['reference' => 'R'])]));
        self::assertSame('a1', $items['settlements/a_in']['accountSourceId']);
        self::assertSame('a2', $items['settlements/a_in']['counterAccountSourceId']);
        $items = self::byId($this->plan([...self::accounts(),
            self::movement('a_out', 'expense-transfer', '700', 'a1', ['reference' => 'R']),
            self::movement('z_in', 'income-transfer', '700', 'a2', ['reference' => 'R'])]));
        self::assertSame('a1', $items['settlements/a_out']['accountSourceId']);
        self::assertSame('a2', $items['settlements/a_out']['counterAccountSourceId']);
    }

    public function testDeletedTransferNeverRemovesActiveLegsFromCounting(): void {
        $plan = $this->plan([...self::accounts(),
            self::movement('m1', 'expense-transfer', '700', 'a1', ['reference' => 'R']),
            self::movement('m2', 'income-transfer', '700', 'a2', ['reference' => 'R']),
            self::rec('transfers', 'tr1', ['state' => 'deleted', 'money' => self::money('700'), 'references' => [
                self::ref('accounts', 'a1', 'from_account'), self::ref('accounts', 'a2', 'to_account'),
                self::ref('settlements', 'm1', 'from_transaction'), self::ref('settlements', 'm2', 'to_transaction')],
                'fields' => ['observed' => ['paid_at' => '2024-02-02']]])]);
        $items = self::byId($plan);
        self::assertContains('paired_transfer', $items['settlements/m1']['evidence']);
        self::assertContains('source_deleted', $items['transfers/tr1']['evidence']);
        self::assertSame(1, $plan['counts']['economicEvents']);
    }

    public function testIntegerSplitIdPairsLikeTheStringForm(): void {
        foreach ([7, '7'] as $split) {
            $items = self::byId($this->plan([...self::accounts(),
                self::movement('t1', 'expense-transfer', '700', 'a1', ['split_id' => $split]),
                self::movement('t2', 'income-transfer', '700', 'a2', ['split_id' => $split])]));
            self::assertContains('paired_transfer', $items['settlements/t1']['evidence']);
            self::assertFalse($items['settlements/t2']['counted']);
        }
    }

    public function testBillMappingIsNeverReadForAnInvoiceWithTheSameSourceId(): void {
        $invoice = self::rec('invoices', '42', ['kind' => 'commercial_document', 'money' => self::money('500'),
            'fields' => ['observed' => ['issued_at' => '2024-03-01', 'status' => 'open']]]);
        $records = [...self::accounts(), self::bill('42', '500'), $invoice];
        $mappings = ['document' => [self::W => ['42' => ['targetId' => 9, 'payloadHash' => 'h']]]];
        foreach ([['inst-1'], ['other']] as [$owner]) {
            $items = self::byId($this->plan($records, [], $mappings, [], 100, 0, 'inst-1', [self::W => $owner]));
            self::assertSame('unmapped', $items['invoices/42']['destination']['state']);
            self::assertNotContains('destination_instance_unverified', $items['invoices/42']['evidence']);
            self::assertNotContains('destination_state_unknown', $items['invoices/42']['evidence']);
            self::assertNotSame('unmapped', $items['bills/42']['destination']['state']);
        }
        $billOnly = self::byId($this->plan([...self::accounts(), self::bill('42', '500')], [], $mappings));
        self::assertSame('mapped_state_unknown', $billOnly['bills/42']['destination']['state']);
    }

    public function testTransferLegAmountConflictDowngradesControlTotalCheck(): void {
        $refs = fn(): array => [self::ref('accounts', 'a1', 'from_account'), self::ref('accounts', 'a2', 'to_account'),
            self::ref('settlements', 'l1', 'from_transaction'), self::ref('settlements', 'l2', 'to_transaction')];
        $run = function (string $legMinor) use ($refs): array {
            return $this->plan([...self::accounts(),
                self::movement('l1', 'expense-transfer', $legMinor, 'a1'),
                self::movement('l2', 'income-transfer', '100', 'a2'),
                self::rec('transfers', 'tr1', ['money' => self::money('100'), 'references' => $refs(),
                    'fields' => ['observed' => ['paid_at' => '2024-02-02', 'status' => 'done']]])]);
        };
        $conflict = $run('90');
        self::assertContains('transfer_leg_conflict', self::byId($conflict)['transfers/tr1']['evidence']);
        self::assertSame('unverified', $conflict['controlTotalCheck']['status']);
        $equal = $run('100');
        self::assertSame('matched', $equal['controlTotalCheck']['status']);
    }

    public function testTransferLegDirectionAndAccountConflictsDowngradeControlTotalCheck(): void {
        $refs = fn(): array => [self::ref('accounts', 'a1', 'from_account'), self::ref('accounts', 'a2', 'to_account'),
            self::ref('settlements', 'l1', 'from_transaction'), self::ref('settlements', 'l2', 'to_transaction')];
        $run = function (string $fromType, string $fromAccount, string $toType, string $toAccount) use ($refs): array {
            return $this->plan([...self::accounts(), self::rec('accounts', 'c1', ['kind' => 'master_data']),
                self::movement('l1', $fromType, '100', $fromAccount),
                self::movement('l2', $toType, '100', $toAccount),
                self::rec('transfers', 'tr1', ['money' => self::money('100'), 'references' => $refs(),
                    'fields' => ['observed' => ['paid_at' => '2024-02-02', 'status' => 'done']]])]);
        };
        $wrongAccount = $run('expense-transfer', 'c1', 'income-transfer', 'a2');
        self::assertContains('transfer_leg_conflict', self::byId($wrongAccount)['transfers/tr1']['evidence']);
        self::assertNotSame('matched', $wrongAccount['controlTotalCheck']['status']);
        $swapped = $run('income-transfer', 'a1', 'income-transfer', 'a2');
        self::assertContains('transfer_leg_conflict', self::byId($swapped)['transfers/tr1']['evidence']);
        self::assertNotSame('matched', $swapped['controlTotalCheck']['status']);
        $ok = $run('expense-transfer', 'a1', 'income-transfer', 'a2');
        self::assertNotContains('transfer_leg_conflict', self::byId($ok)['transfers/tr1']['evidence']);
        self::assertSame('matched', $ok['controlTotalCheck']['status']);
    }

    public function testArtifactsAcceptTextVerbatimAndBase64Binary(): void {
        $out = HistoricalRelationshipPreviewService::decodeArtifacts([
            'a1' => 'plain text',
            'a2' => ['encoding' => 'base64', 'data' => base64_encode("\xFF")],
            'a3' => ['data' => base64_encode("\x00\xFE"), 'encoding' => 'base64']]);
        self::assertSame(['a1' => 'plain text', 'a2' => "\xFF", 'a3' => "\x00\xFE"], $out);
    }

    public function testInvalidOrOversizedArtifactEncodingIsRejected(): void {
        $bad = [
            ['encoding' => 'hex', 'data' => 'ff'],
            ['encoding' => 'base64', 'data' => '***'],
            ['encoding' => 'base64', 'data' => 5],
            ['encoding' => 'base64', 'data' => 'AA==', 'extra' => 1],
            ['encoding' => 'base64', 'data' => base64_encode(str_repeat('x', 4194305))],
        ];
        foreach ($bad as $artifact) {
            try {
                HistoricalRelationshipPreviewService::decodeArtifacts(['a' => $artifact]);
                self::fail('Expected invalid_import_bundle');
            } catch (\DomainException $e) {
                self::assertSame('invalid_import_bundle', $e->getMessage());
            }
        }
        $max = HistoricalRelationshipPreviewService::decodeArtifacts(
            ['a' => ['encoding' => 'base64', 'data' => base64_encode(str_repeat('x', 4194304))]]);
        self::assertSame(4194304, strlen($max['a']));
    }

    public function testManyIneligibleTransfersKeepTheirLegsCountedAndEmitEvidence(): void {
        $records = [...self::accounts()];
        for ($i = 1; $i <= 200; $i++) {
            $records[] = self::movement("m$i", 'expense-transfer', '700', 'a1', ['reference' => "R$i"]);
            $records[] = self::movement("n$i", 'income-transfer', '700', 'a2', ['reference' => "R$i"]);
            $records[] = self::rec('transfers', "tr$i", ['references' => [
                self::ref('accounts', 'a1', 'from_account'), self::ref('accounts', 'a2', 'to_account'),
                self::ref('settlements', "m$i", 'from_transaction'), self::ref('settlements', "n$i", 'to_transaction')],
                'fields' => ['observed' => ['paid_at' => '2024-02-02']],
                'money' => $i % 2 === 0 ? [] : self::money('700')]);
        }
        $plan = $this->plan($records, [], [], [], 100);
        self::assertSame($plan, $this->plan($records, [], [], [], 100));
        $all = [];
        for ($offset = 0; $offset < 600; $offset += 100) {
            $all += self::byId($this->plan($records, [], [], [], 100, $offset));
        }
        self::assertTrue($all['transfers/tr1']['counted']);
        self::assertFalse($all['transfers/tr2']['counted']);
        self::assertContains('transfer_amount_unusable', $all['transfers/tr2']['evidence']);
        self::assertTrue($all['settlements/m2']['counted']);
        self::assertFalse($all['settlements/m1']['counted']);
    }

    private static function transferOf(array $refs, array $over = []): array {
        return self::rec('transfers', 'tr1', [...[
            'references' => $refs, 'fields' => ['observed' => ['paid_at' => '2024-02-02']]], ...$over]);
    }

    public function testTransferWithoutUsableAmountNeverSuppressesItsLegs(): void {
        $refs = [self::ref('accounts', 'a1', 'from_account'), self::ref('accounts', 'a2', 'to_account'),
            self::ref('settlements', 'm1', 'from_transaction'), self::ref('settlements', 'm2', 'to_transaction')];
        $legs = [self::movement('m1', 'expense-transfer', '700', 'a1', ['reference' => 'R']),
            self::movement('m2', 'income-transfer', '700', 'a2', ['reference' => 'R'])];
        foreach ([[], ['money' => self::money('-5')]] as $over) {
            $plan = $this->plan([...self::accounts(), ...$legs, self::transferOf($refs, $over)]);
            $items = self::byId($plan);
            self::assertTrue($items['settlements/m1']['counted']);
            self::assertContains('transfer_amount_unusable', $items['settlements/m1']['evidence']);
            self::assertContains('transfer_amount_unusable', $items['transfers/tr1']['evidence']);
            self::assertNotSame([], $plan['controlTotals']);
            // The ineligible transfer is evidence only: the paired legs are the one cash event.
            self::assertFalse($items['transfers/tr1']['counted']);
            self::assertSame(1, $plan['counts']['economicEvents']);
        }
        $ok = self::byId($this->plan([...self::accounts(), ...$legs,
            self::transferOf($refs, ['money' => self::money('700')])]));
        self::assertNotContains('transfer_amount_unusable', $ok['settlements/m1']['evidence']);
        self::assertTrue($ok['transfers/tr1']['counted']);
    }

    public function testSplitIdAndReferenceNamespacesNeverPair(): void {
        $items = self::byId($this->plan([...self::accounts(),
            self::movement('t1', 'expense-transfer', '700', 'a1', ['split_id' => '7']),
            self::movement('t2', 'income-transfer', '700', 'a2', ['reference' => '7'])]));
        foreach (['settlements/t1', 'settlements/t2'] as $k) {
            self::assertContains('transfer_leg_unpaired', $items[$k]['evidence']);
            self::assertNotContains('paired_transfer', $items[$k]['evidence']);
            self::assertTrue($items[$k]['counted']);
        }
        $same = self::byId($this->plan([...self::accounts(),
            self::movement('t1', 'expense-transfer', '700', 'a1', ['reference' => '7']),
            self::movement('t2', 'income-transfer', '700', 'a2', ['reference' => '7'])]));
        self::assertContains('paired_transfer', $same['settlements/t1']['evidence']);
    }

    public function testTransferLegsPointingAtNonMovementRecordsAreMissing(): void {
        $refs = [self::ref('accounts', 'a1', 'from_account'), self::ref('accounts', 'a2', 'to_account'),
            self::ref('accounts', 'a1', 'from_transaction'), self::ref('accounts', 'a2', 'to_transaction')];
        $transfer = self::transferOf($refs, ['money' => self::money('700')]);
        $items = self::byId($this->plan([...self::accounts(), $transfer]));
        self::assertContains('transfer_leg_missing', $items['transfers/tr1']['evidence']);
        $unknown = self::byId($this->plan([...self::accounts(), $transfer], ['settlements' => 'unavailable']));
        self::assertContains('transfer_leg_collection_unknown', $unknown['transfers/tr1']['evidence']);
    }

    public function testDocumentTotalMissingNeverPublishesMixedUnitSum(): void {
        $bill = self::rec('bills', 'b1', ['kind' => 'commercial_document',
            'fields' => ['observed' => ['issued_at' => '2024-03-01']]]);
        $parent = [self::ref('bills', 'b1', 'bill', 'parent')];
        $mixed = self::byId($this->plan([...self::accounts(), $bill,
            self::movement('s1', 'expense', '40', 'a1', [], $parent),
            self::movement('s2', 'expense', '60', 'a1', [], $parent, ['money' => self::money('60', 'USD')])]));
        self::assertNull($mixed['bills/b1']['allocation']['allocatedMinor']);
        self::assertSame(['s1', 's2'], $mixed['bills/b1']['allocation']['settlementIds']);
        $same = self::byId($this->plan([...self::accounts(), $bill,
            self::movement('s1', 'expense', '40', 'a1', [], $parent),
            self::movement('s2', 'expense', '60', 'a1', [], $parent)]));
        // Without a document total no currency/scale is established: the sum stays unpublished.
        self::assertNull($same['bills/b1']['allocation']['allocatedMinor']);
        self::assertSame(['s1', 's2'], $same['bills/b1']['allocation']['settlementIds']);
        $withTotal = self::byId($this->plan([...self::accounts(), self::bill('b1', '100'),
            self::movement('s1', 'expense', '40', 'a1', [], $parent)]));
        self::assertSame('40', $withTotal['bills/b1']['allocation']['allocatedMinor']);
    }

    public function testInvoiceSalesInvoiceMappingIsUnverifiedNotUnmapped(): void {
        $kinds = [];
        [$mappings] = HistoricalRelationshipPreviewService::lookupMappings(
            [['workspaceId' => self::W, 'resource' => 'invoices', 'id' => '42', 'references' => []]],
            function (string $w, string $kind, array $ids) use (&$kinds): array {
                $kinds[] = $kind;
                return $kind === 'salesInvoice' ? ['42' => ['targetId' => 7, 'payloadHash' => 'h']] : [];
            });
        self::assertContains('salesInvoice', $kinds);
        self::assertNotContains('bill', $kinds);
        self::assertSame(7, $mappings['invoice'][self::W]['42']['targetId']);
    }

    public function testPlanKeepsInvoiceMappingUnverifiedUnlessOwnerIsBound(): void {
        $invoice = static fn(string $id): array => self::rec('invoices', $id, ['kind' => 'commercial_document',
            'money' => self::money('100'),
            'fields' => ['observed' => ['issued_at' => '2024-03-01', 'status' => 'open']]]);
        $map = ['invoice' => [self::W => ['42' => ['targetId' => 9, 'payloadHash' => 'h']]]];
        $records = [...self::accounts(), $invoice('42'), $invoice('43')];
        $unbound = self::byId($this->plan($records, [], $map, [], 100, 0, 'inst-1', []));
        self::assertSame('mapped_instance_unverified', $unbound['invoices/42']['destination']['state']);
        self::assertNull($unbound['invoices/42']['destination']['targetId']);
        self::assertContains('destination_instance_unverified', $unbound['invoices/42']['evidence']);
        self::assertSame('unmapped', $unbound['invoices/43']['destination']['state']);
        $bound = self::byId($this->plan($records, [], $map));
        self::assertSame(9, $bound['invoices/42']['destination']['targetId']);
        self::assertNotSame('unmapped', $bound['invoices/42']['destination']['state']);
        self::assertSame('unmapped', $bound['invoices/43']['destination']['state']);
    }

    public function testUnverifiedBillMappingIsNotReportedUnmapped(): void {
        $map = ['document' => [self::W => ['b1' => ['targetId' => 9, 'payloadHash' => 'h']]]];
        $items = self::byId($this->plan([...self::accounts(), self::bill('b1', '100'), self::bill('b2', '100')],
            [], $map, [], 100, 0, 'inst-1', []));
        self::assertSame('mapped_instance_unverified', $items['bills/b1']['destination']['state']);
        self::assertNull($items['bills/b1']['destination']['targetId']);
        self::assertSame('unmapped', $items['bills/b2']['destination']['state']);
    }

    public function testLegOfALosingTransferStaysCounted(): void {
        $legRefs = static fn(string $from, string $to): array => [
            self::ref('accounts', 'a1', 'from_account'), self::ref('accounts', 'a2', 'to_account'),
            self::ref('settlements', $from, 'from_transaction'), self::ref('settlements', $to, 'to_transaction')];
        $records = [...self::accounts(),
            self::movement('x', 'expense-transfer', '700', 'a1'), self::movement('y', 'income-transfer', '700', 'a2'),
            self::movement('z', 'income-transfer', '700', 'a2'),
            self::rec('transfers', 'trA', ['money' => self::money('700'), 'references' => $legRefs('x', 'z'),
                'fields' => ['observed' => ['paid_at' => '2024-02-02']]]),
            self::rec('transfers', 'trB', ['money' => self::money('700'), 'references' => $legRefs('x', 'y'),
                'fields' => ['observed' => ['paid_at' => '2024-02-02']]])];
        $items = self::byId($this->plan($records));
        self::assertFalse($items['transfers/trB']['counted']);
        self::assertTrue($items['settlements/y']['counted']);
        self::assertContains('transfer_leg_owner_lost', $items['settlements/y']['evidence']);
        // Control: a single transfer with two legs still suppresses both.
        $single = self::byId($this->plan([...self::accounts(),
            self::movement('x', 'expense-transfer', '700', 'a1'), self::movement('y', 'income-transfer', '700', 'a2'),
            self::rec('transfers', 'trB', ['money' => self::money('700'), 'references' => $legRefs('x', 'y'),
                'fields' => ['observed' => ['paid_at' => '2024-02-02']]])]));
        self::assertFalse($single['settlements/x']['counted']);
        self::assertFalse($single['settlements/y']['counted']);
        self::assertTrue($single['transfers/trB']['counted']);
    }

    public function testVerifiedBankStatementParentIsNotReportedUnresolved(): void {
        $line = self::rec('bank_statement_lines', 'l1', ['kind' => 'bank_evidence', 'references' => [
            self::ref('bank_statements', 'st1', 'statement', 'parent')]]);
        $ok = self::byId($this->plan([...self::accounts(), $line], [], [], [], 100, 0, 'inst-1',
            [self::W => 'inst-1'], [self::W . '/bank_statements/st1']));
        foreach ($ok['bank_statement_lines/l1']['evidence'] as $code) {
            self::assertStringNotContainsString('reconciliation_target', $code);
        }
        $absent = self::byId($this->plan([...self::accounts(), $line]));
        self::assertContains('reconciliation_target_collection_unknown', $absent['bank_statement_lines/l1']['evidence']);
    }

    public function testBillLookupUsesThePersistedKindAndStaysUnverified(): void {
        $records = [self::rec('accounts', 'a1', ['kind' => 'master_data']),
            self::bill('b1', '100'), self::bill('b2', '100'),
            self::movement('s1', 'expense', '10', 'a1')];
        $kinds = [];
        $lookup = static function (string $workspaceId, string $kind, array $ids) use (&$kinds): array {
            $kinds[] = $kind;
            return $kind === 'bill' ? ['b1' => ['targetId' => 9, 'payloadHash' => 'h']] : [];
        };
        [$mappings, $targets] = HistoricalRelationshipPreviewService::lookupMappings($records, $lookup);
        self::assertContains('bill', $kinds);
        self::assertNotContains('document', $kinds);
        self::assertContains('transaction', $kinds);
        self::assertArrayHasKey('document', $mappings);
        self::assertArrayNotHasKey('bill', $mappings);
        self::assertSame([], $targets['transaction']);
        // Without an instance-bound mapping owner the endpoint exposes no target.
        $items = self::byId($this->plan($records, [], $mappings, [], 100, 0, 'inst-1', []));
        self::assertSame('mapped_instance_unverified', $items['bills/b1']['destination']['state']);
        self::assertNull($items['bills/b1']['destination']['targetId']);
        self::assertSame('unmapped', $items['bills/b2']['destination']['state']);
    }

    public function testTotalsBeyondComparatorRangeAreComparedExactly(): void {
        $nines = '9' . str_repeat('0', 37);
        $plan = $this->plan([...self::accounts(), self::movement('s1', 'income', $nines, 'a1'),
            self::movement('s2', 'income', $nines, 'a1')]);
        self::assertSame('18' . str_repeat('0', 37), $plan['controlTotals'][0]['netMinor']);
        self::assertSame('matched', $plan['controlTotalCheck']['status']);
        self::assertSame(0, $plan['controlTotalCheck']['differences']);

        $service = (new ReflectionClass(HistoricalRelationshipPreviewService::class))->newInstanceWithoutConstructor();
        $compare = new \ReflectionMethod(HistoricalRelationshipPreviewService::class, 'compareTotals');
        $scopes = [self::W . "\x1fBRL\x1f2" => ['workspaceId' => self::W, 'currency' => 'BRL', 'scale' => 2,
            'in' => '18' . str_repeat('0', 37), 'out' => '0']];
        $total = static fn(string $net): array => [['workspaceId' => self::W, 'currency' => 'BRL', 'scale' => 2,
            'netMinor' => $net]];
        $same = $compare->invoke($service, '2024-12-31T00:00:00Z', $scopes, $total('18' . str_repeat('0', 37)));
        self::assertSame(['status' => 'matched', 'scopes' => 1, 'differences' => 0], $same);
        $off = $compare->invoke($service, '2024-12-31T00:00:00Z', $scopes, $total('18' . str_repeat('0', 36) . '1'));
        self::assertSame(['status' => 'different', 'scopes' => 1, 'differences' => 1], $off);
    }
}
