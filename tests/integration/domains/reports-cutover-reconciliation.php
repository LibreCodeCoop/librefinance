<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCP\DB\QueryBuilder\IQueryBuilder;

// Cutover reconciliation (#416). Every source total is hand calculated from the
// synthetic records below and typed here; it is never read back from the
// destination. The database-agnostic query builder runs on SQLite, MariaDB and
// PostgreSQL alike.
// Standalone invocation owns a harness; inclusion from reports-ageing retains
// its completed check count. Only finish after every assertion has executed.
if (!isset($t) || !$t instanceof TestHarness) {
    $t = new TestHarness();
}
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_reports';
$obApp = 'librefinance_obligations';
$tag = bin2hex(random_bytes(7));
$dbo = \OC::$server->get(\OCP\IDBConnection::class);

$newBook = static function (string $label, string $unit = 'BRL') use ($t, $a, $tag): array {
    $space = $t->check('create ' . $label . ' space', $a, 'POST', '/spaces',
        ['name' => 'Synthetic ' . $label . ' ' . $tag, 'kind' => 'organization', 'currency' => $unit], 201);
    return ['id' => (int)$space['id'], 'base' => '/spaces/' . (int)$space['id']];
};
$title = static function (array $book, string $label, string $kind, int $amount, string $issuedOn)
    use ($t, $a, $obApp, $tag): int {
    $row = $t->checkModule('title ' . $label, $a, $obApp, 'POST', $book['base'] . '/obligations', [
        'kind' => $kind, 'description' => 'Synthetic ' . $label, 'amountMinor' => $amount,
        'issuedOn' => $issuedOn, 'dueOn' => '2026-12-31', 'reference' => 'CR-' . $label . '-' . $tag], 201);
    return (int)$row['id'];
};
$journal = static function (array $book, string $label, string $date, int $debit, int $credit, int $amount)
    use ($t, $a, $tag): void {
    $t->check('post journal ' . $label, $a, 'POST', $book['base'] . '/journals',
        ['debitId' => $debit, 'creditId' => $credit, 'amountMinor' => $amount, 'date' => $date,
         'memo' => 'Synthetic ' . $label, 'externalKey' => 'cr:' . $tag . ':' . $label . ':' . $book['id']], 201);
};
$accountsOf = static function (array $book) use ($t, $a): array {
    $chart = $t->check('read chart', $a, 'GET', $book['base'] . '/accounts', null, 200);
    return array_map('intval', array_column($chart['accounts'], 'id', 'code'));
};
$request = static function (string $currency = 'BRL', int $scale = 2, string $cutoff = '2026-03-31T00:00:00Z',
    ?array $controls = null): array {
    return ['sourceWorkspaceId' => 'legacy-1', 'currency' => $currency, 'scale' => (string)$scale, 'cutoff' => $cutoff,
        'sourceControls' => $controls ?? [
            ['name' => 'receivable_outstanding', 'minor' => '25000'],
            ['name' => 'payable_outstanding', 'minor' => '7000'],
            ['name' => 'ledger_debit_total', 'minor' => '5500'],
            ['name' => 'ledger_credit_total', 'minor' => '5500']]];
};
$statuses = static fn(array $v): array => array_column($v['controls'], 'status', 'name');
$path = static fn(array $book): string => $book['base'] . '/cutover-reconciliation';

// Financial state probe: row count and a content hash of every financial table
// involved, so a read-only endpoint is proven not to write, update or delete.
$tables = ['lf_journals', 'lf_postings', 'lf_accounts', 'lfob_obligations', 'lfob_settlements', 'lfob_audit'];
$probe = static function () use ($dbo, $tables): array {
    $state = [];
    foreach ($tables as $table) {
        $q = $dbo->getQueryBuilder();
        $q->select('*')->from($table);
        $rows = array_map(static fn(array $r): string => json_encode($r, JSON_THROW_ON_ERROR),
            $q->executeQuery()->fetchAllAssociative());
        sort($rows, SORT_STRING);
        $state[$table] = [count($rows), hash('sha256', implode("\n", $rows))];
    }
    return $state;
};

// Book 1 (BRL): receivable 10000 + 20000 (5000 paid 2026-02-15) = 25000 at 2026-03-31,
// payable 7000, a 999 receivable issued after the cutoff (excluded). Journals: 4000 on
// 2026-01-01 and 1500 on 2026-02-01, so debit and credit are each 5500 at the cutoff.
$one = $newBook('cutover reconciliation');
$cash = $accountsOf($one)['1000'];
$income = $accountsOf($one)['4000'];
$expense = $accountsOf($one)['5000'];
$title($one, 'open', 'receivable', 10000, '2026-01-01');
$partial = $title($one, 'partial', 'receivable', 20000, '2026-01-01');
$t->checkModule('settlement', $a, $obApp, 'POST', $one['base'] . '/obligations/' . $partial . '/settlements',
    ['amountMinor' => 5000, 'paidOn' => '2026-02-15', 'operationKey' => 'cr:partial:' . $tag], 201);
$title($one, 'late', 'receivable', 999, '2026-04-01');
$title($one, 'payable', 'payable', 7000, '2026-01-01');
$journal($one, 'income', '2026-01-01', $cash, $income, 4000);
$journal($one, 'expense', '2026-02-01', $expense, $cash, 1500);

$before = $probe();
$t->checkModule('exact match of all four controls', $a, $app, 'POST', $path($one), $request(), 200,
    static fn(array $v): bool => $v['status'] === 'matched' && $v['cutoff'] === '2026-03-31T00:00:00Z'
        && $v['sourceWorkspaceId'] === 'legacy-1' && $v['destinationWorkspaceId'] === (string)$one['id']
        && $v['currency'] === 'BRL' && $v['scale'] === 2 && $v['diagnostics'] === []
        && array_column($v['controls'], 'status') === ['matched', 'matched', 'matched', 'matched']);
$t->checkModule('a one-minor-unit payable discrepancy is different for that control only', $a, $app, 'POST',
    $path($one), $request('BRL', 2, '2026-03-31T00:00:00Z', [
        ['name' => 'receivable_outstanding', 'minor' => '25000'], ['name' => 'payable_outstanding', 'minor' => '7001'],
        ['name' => 'ledger_debit_total', 'minor' => '5500'], ['name' => 'ledger_credit_total', 'minor' => '5500']]),
    200, static fn(array $v): bool => $v['status'] === 'different'
        && $statuses($v) === ['receivable_outstanding' => 'matched', 'payable_outstanding' => 'different',
            'ledger_debit_total' => 'matched', 'ledger_credit_total' => 'matched']
        && !str_contains(json_encode($v['diagnostics']), '7001'));
$t->checkModule('a ledger discrepancy is different', $a, $app, 'POST', $path($one),
    $request('BRL', 2, '2026-03-31T00:00:00Z', [
        ['name' => 'receivable_outstanding', 'minor' => '25000'], ['name' => 'payable_outstanding', 'minor' => '7000'],
        ['name' => 'ledger_debit_total', 'minor' => '5501'], ['name' => 'ledger_credit_total', 'minor' => '5500']]),
    200, static fn(array $v): bool => $statuses($v)['ledger_debit_total'] === 'different');
$t->checkModule('earlier cutoff uses the same inclusive day for every control', $a, $app, 'POST', $path($one),
    $request('BRL', 2, '2026-01-31T00:00:00Z', [
        ['name' => 'receivable_outstanding', 'minor' => '30000'], ['name' => 'payable_outstanding', 'minor' => '7000'],
        ['name' => 'ledger_debit_total', 'minor' => '4000'], ['name' => 'ledger_credit_total', 'minor' => '4000']]),
    200, static fn(array $v): bool => $v['status'] === 'matched');
$t->checkModule('missing source totals are unverified, never zero', $a, $app, 'POST', $path($one),
    $request('BRL', 2, '2026-03-31T00:00:00Z', [
        ['name' => 'receivable_outstanding', 'minor' => '25000'], ['name' => 'payable_outstanding', 'minor' => '7000']]),
    200, static fn(array $v): bool => $v['status'] === 'unverified'
        && $statuses($v)['ledger_debit_total'] === 'unverified' && $statuses($v)['ledger_credit_total'] === 'unverified'
        && $statuses($v)['receivable_outstanding'] === 'matched'
        && $v['controls'][2]['reason'] === 'source_evidence_missing');
$t->checkModule('empty source evidence leaves all four controls unverified', $a, $app, 'POST', $path($one),
    $request('BRL', 2, '2026-03-31T00:00:00Z', []), 200,
    static fn(array $v): bool => $v['status'] === 'unverified'
        && array_unique(array_column($v['controls'], 'status')) === ['unverified']);
$t->checkModule('an explicit source zero never matches a nonzero destination', $a, $app, 'POST', $path($one),
    $request('BRL', 2, '2026-03-31T00:00:00Z', [
        ['name' => 'receivable_outstanding', 'minor' => '0'], ['name' => 'payable_outstanding', 'minor' => '7000'],
        ['name' => 'ledger_debit_total', 'minor' => '5500'], ['name' => 'ledger_credit_total', 'minor' => '5500']]),
    200, static fn(array $v): bool => $statuses($v)['receivable_outstanding'] === 'different');

// Incompatible currency, precision and cutoff, and malformed input.
$t->checkModule('incompatible currency is rejected', $a, $app, 'POST', $path($one), $request('USD', 2), 422,
    static fn(array $v): bool => $v['error'] === 'incompatible_currency');
$t->checkModule('incompatible precision is rejected', $a, $app, 'POST', $path($one), $request('BRL', 3), 422,
    static fn(array $v): bool => $v['error'] === 'incompatible_scale');
$t->checkModule('non-midnight cutoff is rejected', $a, $app, 'POST', $path($one),
    $request('BRL', 2, '2026-03-31T12:00:00Z'), 422);
$t->checkModule('date-only cutoff is rejected', $a, $app, 'POST', $path($one), $request('BRL', 2, '2026-03-31'), 422);
$t->checkModule('impossible calendar day is rejected', $a, $app, 'POST', $path($one),
    $request('BRL', 2, '2026-02-30T00:00:00Z'), 422);
$t->checkModule('missing workspace pairing, currency and precision are rejected', $a, $app, 'POST', $path($one),
    ['cutoff' => '2026-03-31T00:00:00Z', 'sourceControls' => []], 422);
$t->checkModule('non-canonical minor units are rejected', $a, $app, 'POST', $path($one),
    $request('BRL', 2, '2026-03-31T00:00:00Z', [['name' => 'payable_outstanding', 'minor' => '07000']]), 422);
$t->checkModule('decimal minor units are rejected', $a, $app, 'POST', $path($one),
    $request('BRL', 2, '2026-03-31T00:00:00Z', [['name' => 'payable_outstanding', 'minor' => '70.00']]), 422);
$t->checkModule('unsupported source control is rejected', $a, $app, 'POST', $path($one),
    $request('BRL', 2, '2026-03-31T00:00:00Z', [['name' => 'bank_closing_balance', 'minor' => '1']]), 422);
$t->checkModule('oversized source evidence is rejected', $a, $app, 'POST', $path($one),
    $request('BRL', 2, '2026-03-31T00:00:00Z', array_fill(0, 5, ['name' => 'payable_outstanding', 'minor' => '1'])), 422);
foreach (['non-numeric' => 'abc', 'fractional' => '2.5', 'signed' => '-1', 'padded' => '02'] as $label => $badScale) {
    $t->checkModule($label . ' precision is rejected, never coerced', $a, $app, 'POST', $path($one),
        ['scale' => $badScale] + $request(), 422, static fn(array $v): bool => $v['error'] === 'invalid_scale');
}
$t->checkModule('a valid integer precision still matches', $a, $app, 'POST', $path($one), $request(), 200,
    static fn(array $v): bool => $v['status'] === 'matched' && $v['scale'] === 2);

// Financial records are unchanged by every read above.
$t->record('row counts and hashes of the financial tables are unchanged', $probe() === $before,
    'journals, postings, accounts, obligations, settlements and audit are identical');

// Book 2: unverified destination evidence (imported balance without dated settlements).
$two = $newBook('cutover unverified destination');
$legacy = $title($two, 'legacy', 'receivable', 3000, '2026-01-01');
$uq = $dbo->getQueryBuilder();
$uq->update('lfob_obligations')->set('paid_minor', $uq->createNamedParameter(300, IQueryBuilder::PARAM_INT))
    ->where($uq->expr()->eq('id', $uq->createNamedParameter($legacy, IQueryBuilder::PARAM_INT)))
    ->executeStatement();
$t->checkModule('missing destination evidence is unverified, never zero', $a, $app, 'POST', $path($two),
    $request('BRL', 2, '2026-03-31T00:00:00Z', [
        ['name' => 'receivable_outstanding', 'minor' => '0'], ['name' => 'payable_outstanding', 'minor' => '0'],
        ['name' => 'ledger_debit_total', 'minor' => '0'], ['name' => 'ledger_credit_total', 'minor' => '0']]),
    200, static fn(array $v): bool => $v['status'] === 'unverified'
        && $statuses($v)['receivable_outstanding'] === 'unverified'
        && $statuses($v)['ledger_debit_total'] === 'matched');

// Other functional currency and scale: the destination registered scale decides.
$jpy = $newBook('cutover jpy', 'JPY');
$jChart = $accountsOf($jpy);
$journal($jpy, 'yen', '2026-03-01', $jChart['1000'], $jChart['4000'], 1234);
$t->checkModule('registered zero-scale currency reconciles exactly', $a, $app, 'POST', $path($jpy),
    $request('JPY', 0, '2026-03-31T00:00:00Z', [
        ['name' => 'ledger_debit_total', 'minor' => '1234'], ['name' => 'ledger_credit_total', 'minor' => '1234']]),
    200, static fn(array $v): bool => $statuses($v)['ledger_debit_total'] === 'matched'
        && $statuses($v)['ledger_credit_total'] === 'matched' && $v['status'] === 'unverified');
$t->checkModule('a currency different from the registered one is incompatible', $a, $app, 'POST', $path($jpy),
    $request('BRL', 2), 422);

// Authorization: 404 for an outsider and across workspaces, 403 without capability.
$other = $t->check('create another workspace', $b, 'POST', '/spaces',
    ['name' => 'Synthetic unrelated cutover', 'kind' => 'personal', 'currency' => 'BRL'], 201);
$cap = $newBook('cutover no capability');
$t->check('add a member to the no-capability workspace', $a, 'POST', $cap['base'] . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('disable reports for the no-capability workspace', $a, 'PUT', $cap['base'] . '/modules/' . $app, ['enabled' => false], 200);
$after = $probe();
$t->checkModule('non-member is denied', $b, $app, 'POST', $path($one), $request(), 404);
$t->checkModule('own workspace cannot reconcile a foreign workspace', $b, $app, 'POST', $path($one), $request(), 404);
$t->checkModule('foreign workspace identifier does not leak', $a, $app, 'POST',
    '/spaces/' . $other['id'] . '/cutover-reconciliation', $request(), 404);
$t->check('grant B viewer on book 1', $a, 'POST', $one['base'] . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer reads only the shared book', $b, $app, 'POST', $path($one), $request(), 200);
$t->checkModule('viewer cannot reconcile the unshared book', $b, $app, 'POST', $path($two), $request(), 404);
$t->check('revoke B on book 1', $a, 'DELETE', $one['base'] . '/members/' . $b, null, 200);
$t->checkModule('revoked member is denied', $b, $app, 'POST', $path($one), $request(), 404);
$t->checkModule('member without reports.read is denied with 403', $b, $app, 'POST', $path($cap), $request(), 403);
$t->record('authorization checks left the financial tables unchanged', $probe() === $after,
    'row counts and hashes are identical after the denied requests');

$t->finish();
