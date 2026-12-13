<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Import\Interchange\ControlTotalComparator;
use OCP\DB\QueryBuilder\IQueryBuilder;

// Migration control totals (#371). Every expected value is hand calculated
// from the synthetic titles created here; the comparator receives independently
// typed source totals, never values read back from the destination.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_obligations';
$reportApp = 'librefinance_reports';
$token = bin2hex(random_bytes(8));
$dbo = \OC::$server->get(\OCP\IDBConnection::class);
$ts = static fn(string $day): string => $day . 'T00:00:00Z';

$setCurrency = static function (int $id, string $unit) use ($dbo): void {
    $q = $dbo->getQueryBuilder();
    $q->update('lfob_obligations')->set('currency', $q->createNamedParameter($unit))
        ->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
        ->executeStatement();
};
$newBook = static function (string $label) use ($t, $a, $token): array {
    $space = $t->check('create ' . $label . ' space', $a, 'POST', '/spaces',
        ['name' => 'Synthetic ' . $label . ' ' . $token, 'kind' => 'organization', 'currency' => 'BRL'], 201);
    return ['id' => (int)$space['id'], 'base' => '/spaces/' . (int)$space['id']];
};
$title = static function (array $book, string $label, string $kind, int $amount, string $issuedOn,
    string $unit = 'BRL') use ($t, $a, $app, $token, $setCurrency): int {
    $row = $t->checkModule('title ' . $label, $a, $app, 'POST', $book['base'] . '/obligations', [
        'kind' => $kind, 'description' => 'Synthetic ' . $label, 'amountMinor' => $amount,
        'issuedOn' => $issuedOn, 'dueOn' => '2026-12-31', 'reference' => 'CT-' . $label . '-' . $token], 201);
    if ($unit !== 'BRL') {
        $setCurrency((int)$row['id'], $unit);
    }
    return (int)$row['id'];
};
$pay = static function (array $book, string $label, int $id, int $amount, string $paidOn)
    use ($t, $a, $app, $token): void {
    $t->checkModule('settlement ' . $label, $a, $app, 'POST', $book['base'] . '/obligations/' . $id . '/settlements',
        ['amountMinor' => $amount, 'paidOn' => $paidOn, 'operationKey' => 'ct:' . $label . ':' . $token], 201);
};
$path = static fn(array $book, string $day): string => $book['base'] . '/migration-control-totals?cutoff=' . $day . 'T00:00:00Z';
$side = static fn(string $cutoff, array $scopes): array => ['cutoff' => $cutoff, 'scopes' => $scopes];
$row = static fn(string $unit, int $scale, string $receivable, string $payable, string $workspace): array => [
    'workspaceId' => $workspace, 'currency' => $unit, 'scale' => $scale, 'controls' => [
        ['name' => 'payable_outstanding', 'minor' => $payable],
        ['name' => 'receivable_outstanding', 'minor' => $receivable]]];

// Book 1: fully verified native evidence.
$one = $newBook('verified controls');
$title($one, 'open', 'receivable', 10000, '2026-01-01');
$partial = $title($one, 'partial', 'receivable', 20000, '2026-01-01');
$pay($one, 'partial', $partial, 5000, '2026-02-15');
$paid = $title($one, 'paid', 'receivable', 30000, '2026-01-01');
$pay($one, 'paid', $paid, 30000, '2026-03-01');
$title($one, 'late', 'receivable', 999, '2026-04-01');
$title($one, 'payable', 'payable', 7000, '2026-01-01');
$title($one, 'usd', 'receivable', 1234, '2026-01-01', 'USD');
$title($one, 'jpy', 'receivable', 500, '2026-01-01', 'JPY');
$title($one, 'kwd', 'payable', 1500, '2026-01-01', 'KWD');

// Book 2: unverified evidence (isolated from book 1).
$two = $newBook('unverified controls');
$title($two, 'ok', 'receivable', 1000, '2026-01-01');
$cancelled = $title($two, 'cancelled', 'receivable', 800, '2026-01-01');
$t->checkModule('cancel unpaid title', $a, $app, 'POST', $two['base'] . '/obligations/' . $cancelled . '/cancel', null, 200);
// Duplicate of the #371 coverage in domains/obligations.php, which smoke.sh runs.
// The native audit evidence is removed to simulate an imported/legacy cancellation.
$dq = $dbo->getQueryBuilder();
$dq->delete('lfob_audit')
    ->where($dq->expr()->eq('obligation_id', $dq->createNamedParameter($cancelled, IQueryBuilder::PARAM_INT)))
    ->andWhere($dq->expr()->eq('action', $dq->createNamedParameter('obligation.cancelled')))
    ->executeStatement();
$legacy = $title($two, 'legacy', 'receivable', 3000, '2026-01-01');
$uq = $dbo->getQueryBuilder();
// Simulates an imported balance: stored paid amount without dated settlement evidence.
$uq->update('lfob_obligations')->set('paid_minor', $uq->createNamedParameter(300, IQueryBuilder::PARAM_INT))
    ->where($uq->expr()->eq('id', $uq->createNamedParameter($legacy, IQueryBuilder::PARAM_INT)))
    ->executeStatement();
$title($two, 'payable', 'payable', 555, '2026-01-01');

$cutoff = $ts('2026-03-31');
$plan = [];
foreach ([['BRL', 2], ['USD', 2], ['JPY', 0], ['KWD', 3]] as [$unit, $scale]) {
    $plan[] = ['sourceWorkspaceId' => 'src', 'destinationWorkspaceId' => (string)$one['id'],
        'currency' => $unit, 'scale' => $scale, 'requiredControls' => ['receivable_outstanding', 'payable_outstanding']];
}
// BRL receivable at 2026-03-31: 10000 + (20000-5000) + (30000-30000) = 25000; the 999 title
// issued on 2026-04-01 is excluded; payables are never netted against receivables.
$expected = [$row('BRL', 2, '25000', '7000', 'src'), $row('USD', 2, '1234', '0', 'src'),
    $row('JPY', 0, '500', '0', 'src'), $row('KWD', 3, '0', '1500', 'src')];
$comparator = new ControlTotalComparator();
$dest = $t->checkModule('exact controls per currency and scale at 2026-03-31', $a, $reportApp, 'GET',
    $path($one, '2026-03-31'), null, 200,
    static function (array $v) use ($one): bool {
        $rows = [];
        foreach ($v['scopes'] as $s) {
            $rows[$s['currency'] . '/' . $s['scale']] = $s;
        }
        return $v['diagnostics'] === [] && $v['diagnosticsTruncated'] === false && count($rows) === 4
            && $rows['BRL/2']['controls'] === [['name' => 'receivable_outstanding', 'minor' => '25000'],
                ['name' => 'payable_outstanding', 'minor' => '7000']]
            && $rows['USD/2']['controls'][0]['minor'] === '1234'
            && $rows['JPY/0']['workspaceId'] === (string)$one['id']
            && $rows['KWD/3']['controls'][1]['minor'] === '1500';
    });
$t->record('comparator matches independently calculated source totals',
    $comparator->compare($cutoff, $plan, $side($cutoff, $expected), $side($cutoff, $dest['scopes']))
        === ['status' => 'matched', 'diagnostics' => []], 'destination equals the hand-calculated source');
$off = $expected;
$off[0]['controls'][1]['minor'] = '25001';
$different = $comparator->compare($cutoff, $plan, $side($cutoff, $off), $side($cutoff, $dest['scopes']));
$t->record('a one-minor-unit discrepancy is different',
    $different['status'] === 'different' && count($different['diagnostics']) === 1
        && $different['diagnostics'][0]['code'] === 'changed_control',
    'only the changed control is reported');
$t->checkModule('earlier cutoff ignores later settlements', $a, $reportApp, 'GET', $path($one, '2026-02-01'), null, 200,
    static function (array $v): bool {
        foreach ($v['scopes'] as $s) {
            if ($s['currency'] === 'BRL') {
                return $s['controls'] === [['name' => 'receivable_outstanding', 'minor' => '60000'],
                    ['name' => 'payable_outstanding', 'minor' => '7000']];
            }
        }
        return false;
    });
$t->checkModule('later cutoff includes the title issued on 2026-04-01', $a, $reportApp, 'GET',
    $path($one, '2026-04-30'), null, 200,
    static function (array $v): bool {
        foreach ($v['scopes'] as $s) {
            if ($s['currency'] === 'BRL') {
                return $s['controls'][0] === ['name' => 'receivable_outstanding', 'minor' => '25999'];
            }
        }
        return false;
    });

$unverified = $t->checkModule('evidence-only and cancelled titles are unverified, not zero', $a, $reportApp, 'GET',
    $path($two, '2026-03-31'), null, 200,
    static function (array $v) use ($cancelled, $legacy, $two): bool {
        return count($v['scopes']) === 1 && $v['scopes'][0]['currency'] === 'BRL'
            && $v['scopes'][0]['workspaceId'] === (string)$two['id']
            && $v['scopes'][0]['controls'] === [['name' => 'payable_outstanding', 'minor' => '555']]
            && $v['diagnostics'] === [
                ['code' => 'unverified_control', 'control' => 'receivable_outstanding', 'currency' => 'BRL',
                    'scale' => 2, 'reason' => 'cancelled_without_effective_date', 'count' => 1,
                    'obligationIds' => [$cancelled, $legacy]],
                ['code' => 'unverified_control', 'control' => 'receivable_outstanding', 'currency' => 'BRL',
                    'scale' => 2, 'reason' => 'settlement_history_incomplete', 'count' => 1,
                    'obligationIds' => [$cancelled, $legacy]]];
    });
$missingPlan = [['sourceWorkspaceId' => 'src', 'destinationWorkspaceId' => (string)$two['id'], 'currency' => 'BRL',
    'scale' => 2, 'requiredControls' => ['receivable_outstanding', 'payable_outstanding']]];
$missing = $comparator->compare($cutoff, $missingPlan, $side($cutoff, [$row('BRL', 2, '1000', '555', 'src')]),
    $side($cutoff, $unverified['scopes']));
$t->record('missing evidence makes the comparison unverified',
    $missing['status'] === 'unverified' && $missing['diagnostics'][0]['code'] === 'missing_control'
        && $missing['diagnostics'][0]['control'] === 'receivable_outstanding',
    'the omitted control is a missing_control diagnostic');

// Invalid cutoff, isolation and authorization.
$t->checkModule('impossible day is rejected', $a, $reportApp, 'GET', $path($one, '2026-02-30'), null, 422);
$t->checkModule('non-midnight cutoff is rejected', $a, $reportApp, 'GET',
    $one['base'] . '/migration-control-totals?cutoff=2026-03-31T12:00:00Z', null, 422);
$t->checkModule('date-only cutoff is rejected', $a, $reportApp, 'GET',
    $one['base'] . '/migration-control-totals?cutoff=2026-03-31', null, 422);
$t->checkModule('non-member is denied', $b, $reportApp, 'GET', $path($one, '2026-03-31'), null, 404);
$t->check('grant B viewer on book 1', $a, 'POST', $one['base'] . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer reads only the shared book', $b, $reportApp, 'GET', $path($one, '2026-03-31'), null, 200);
$t->checkModule('viewer cannot read the unshared book', $b, $reportApp, 'GET', $path($two, '2026-03-31'), null, 404);
$t->check('revoke B on book 1', $a, 'DELETE', $one['base'] . '/members/' . $b, null, 200);
$t->checkModule('revoked member is denied', $b, $reportApp, 'GET', $path($one, '2026-03-31'), null, 404);

$t->finish();

// Cutover reconciliation (#416) shares these synthetic users and the destination
// controls above; smoke.sh runs this domain file, so it also runs the new suite.
require __DIR__ . '/reports-cutover-reconciliation.php';
