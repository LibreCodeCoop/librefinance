<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(4));
$space = $t->check('create isolated balance sheet ledger', $a, 'POST', '/spaces',
    ['name' => 'Synthetic balance sheet ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$root = '/spaces/' . (int)$space['id'];
$acc = [];
foreach ($t->check('read chart', $a, 'GET', $root . '/accounts', null, 200)['accounts'] as $row) {
    $acc[$row['code']] = (int)$row['id'];
}
$acc['EQCAP'] = (int)$t->check('create capital account', $a, 'POST', $root . '/accounts',
    ['code' => 'EQCAP', 'name' => 'Synthetic share capital', 'class' => 'equity'], 201)['id'];
$acc['MEMA'] = (int)$t->check('create memorandum debit account', $a, 'POST', $root . '/accounts',
    ['code' => 'MEMA', 'name' => 'Synthetic third-party goods', 'class' => 'asset'], 201)['id'];
$acc['MEML'] = (int)$t->check('create memorandum credit account', $a, 'POST', $root . '/accounts',
    ['code' => 'MEML', 'name' => 'Synthetic third-party goods owed', 'class' => 'liability'], 201)['id'];
foreach (['MEMA', 'MEML'] as $code) {
    $t->check('mark ' . $code . ' as memorandum', $a, 'PUT', $root . '/accounts/' . $acc[$code] . '/nature',
        ['nature' => 'memorandum'], 200);
}
$post = static fn (string $key, int $debit, int $credit, int $amount, string $date): array => $t->check(
    'post ' . $key, $a, 'POST', $root . '/journals',
    ['debitId' => $debit, 'creditId' => $credit, 'amountMinor' => $amount, 'date' => $date,
        'memo' => 'Synthetic ' . $key, 'externalKey' => 'bs:' . $tag . ':' . $key], 201);
$post('capital', $acc['1000'], $acc['EQCAP'], 500000, '2026-01-02');
$post('revenue', $acc['1000'], $acc['4000'], 100000, '2026-03-01');
$post('expense', $acc['5000'], $acc['1000'], 30000, '2026-04-01');
$post('memorandum', $acc['MEMA'], $acc['MEML'], 777, '2026-05-01');

$sheet = $root . '/balance-sheet';
$t->check('balance sheet balances with the unclosed result in equity', $a, 'GET', $sheet . '?date=2026-12-31', null, 200,
    static function (array $r) use ($acc): bool {
        $assets = array_column($r['sections']['asset']['accounts'], 'amountMinor', 'id');
        $equity = array_column($r['sections']['equity']['accounts'], 'amountMinor', 'id');
        $memo = array_column($r['sections']['memorandum']['accounts'], 'amountMinor', 'id');
        return $r['date'] === '2026-12-31' && $r['currency'] === 'BRL'
            && $r['sections']['asset']['totalMinor'] === 570000 && ($assets[$acc['1000']] ?? null) === 570000
            && !isset($assets[$acc['MEMA']])
            && $r['sections']['equity']['totalMinor'] === 500000 && ($equity[$acc['EQCAP']] ?? null) === 500000
            && $r['unclosedResultMinor'] === 70000
            && $r['sections']['liability']['totalMinor'] === 0
            && $r['liabilitiesAndEquityMinor'] === 570000 && $r['differenceMinor'] === 0 && $r['balanced'] === true
            && ($memo[$acc['MEMA']] ?? null) === 777 && ($memo[$acc['MEML']] ?? null) === -777
            && $r['sections']['memorandum']['totalMinor'] === 0;
    });
$t->check('balance sheet is as of the date', $a, 'GET', $sheet . '?date=2026-02-01', null, 200,
    static fn (array $r): bool => $r['sections']['asset']['totalMinor'] === 500000
        && $r['unclosedResultMinor'] === 0 && $r['balanced'] === true && $r['sections']['memorandum']['accounts'] === []);
$t->check('balance sheet before any posting is empty and balanced', $a, 'GET', $sheet . '?date=2025-12-31', null, 200,
    static fn (array $r): bool => $r['sections']['asset']['accounts'] === [] && $r['balanced'] === true);
$t->check('invalid date is 422', $a, 'GET', $sheet . '?date=2026-02-30', null, 422,
    static fn (array $r): bool => $r['error'] === 'invalid_date');
$t->check('missing date is 422', $a, 'GET', $sheet, null, 422);
$t->check('outsider cannot read the balance sheet', $b, 'GET', $sheet . '?date=2026-12-31', null, 404);

// --- Income statement, before and after a year-end closing ---------------------------
$income = $root . '/income-statement?from=2026-01-01&to=2026-12-31';
$incomeOk = static function (array $r) use ($acc): bool {
    $revenue = array_column($r['sections']['revenue']['accounts'], 'amountMinor', 'id');
    $expense = array_column($r['sections']['expense']['accounts'], 'amountMinor', 'id');
    return $r['from'] === '2026-01-01' && $r['to'] === '2026-12-31'
        && $r['sections']['revenue']['totalMinor'] === 100000 && ($revenue[$acc['4000']] ?? null) === 100000
        && $r['sections']['expense']['totalMinor'] === 30000 && ($expense[$acc['5000']] ?? null) === 30000
        && $r['netResultMinor'] === 70000;
};
$t->check('income statement of the year', $a, 'GET', $income, null, 200, $incomeOk);
$t->check('income statement of a quarter', $a, 'GET', $root . '/income-statement?from=2026-01-01&to=2026-03-31', null, 200,
    static fn (array $r): bool => $r['sections']['revenue']['totalMinor'] === 100000
        && $r['sections']['expense']['accounts'] === [] && $r['netResultMinor'] === 100000);
$t->check('reversed period is 422', $a, 'GET', $root . '/income-statement?from=2026-12-31&to=2026-01-01', null, 422,
    static fn (array $r): bool => $r['error'] === 'invalid_period');
$t->check('outsider cannot read the income statement', $b, 'GET', $income, null, 404);

$year = $t->check('create year 2026', $a, 'POST', $root . '/fiscal-years',
    ['key' => 'y2026', 'label' => '2026', 'startsOn' => '2026-01-01', 'endsOn' => '2026-12-31'], 201)['year'];
$yearRoot = $root . '/fiscal-years/' . (int)$year['id'];
$withPeriod = $t->check('create period', $a, 'POST', $yearRoot . '/periods',
    ['key' => 'y2026-all', 'label' => 'Year', 'startsOn' => '2026-01-01', 'endsOn' => '2026-12-31',
        'expectedRevision' => $year['revision']], 201)['year'];
$t->check('prepare year', $a, 'POST', $yearRoot . '/prepare', ['expectedRevision' => $withPeriod['revision']], 200);
$acc['EQRES'] = (int)$t->check('create retained earnings', $a, 'POST', $root . '/accounts',
    ['code' => 'EQRES', 'name' => 'Synthetic retained earnings', 'class' => 'equity'], 201)['id'];
$closingBody = ['remainderAccountId' => $acc['EQRES'], 'rules' => []];
$preview = $t->check('preview closing', $a, 'POST', $yearRoot . '/closing/preview', $closingBody, 200);
$t->check('close the year', $a, 'POST', $yearRoot . '/closing/confirm',
    $closingBody + ['previewHash' => $preview['previewHash'], 'confirmed' => true], 201);
$t->check('a closed year still shows its income statement', $a, 'GET', $income, null, 200, $incomeOk);
$t->check('after closing the result sits in equity', $a, 'GET', $sheet . '?date=2026-12-31', null, 200,
    static function (array $r) use ($acc): bool {
        $equity = array_column($r['sections']['equity']['accounts'], 'amountMinor', 'id');
        return $r['unclosedResultMinor'] === 0 && ($equity[$acc['EQRES']] ?? null) === 70000
            && $r['sections']['equity']['totalMinor'] === 570000 && $r['balanced'] === true;
    });

$t->finish();
