<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/*
 * The monthly rows of the financial summary are the reporting dataset of ADR 0007.
 * Every value below is calculated by hand from the synthetic entries.
 */
require_once dirname(__DIR__) . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_reports';
$tag = bin2hex(random_bytes(5));

$open = static function (string $name) use ($t, $a, $tag): array {
    $space = $t->check('create ' . $name, $a, 'POST', '/spaces',
        ['name' => 'Synthetic ' . $name . ' ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
    $base = '/spaces/' . (int)$space['id'];
    $chart = array_column($t->check('read its chart', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'id', 'code');
    return [$base, (int)$chart['1000'], (int)$chart['4000'], (int)$chart['5000']];
};
[$base, $cash, $income, $expense] = $open('dataset');
[$other, $otherCash, $otherIncome] = $open('neighbour');
$category = static fn (string $code, string $kind, int $account): int => (int)$t->check('create category ' . $code, $a, 'POST',
    $base . '/categories', ['code' => $code . strtoupper($tag), 'name' => 'Synthetic ' . $code, 'kind' => $kind, 'accountId' => $account], 201)['id'];
$sales = $category('SALES', 'income', $income);
$rent = $category('RENT', 'expense', $expense);
$post = static fn (string $root, string $key, string $date, int $debit, int $credit, int $cents, ?int $category = null): array => $t->check(
    'post ' . $key, $a, 'POST', $root . '/journals', ['debitId' => $debit, 'creditId' => $credit, 'amountMinor' => $cents, 'date' => $date,
        'memo' => 'Synthetic ' . $key, 'externalKey' => 'ds:' . $tag . ':' . str_replace(' ', '-', $key)] + ($category === null ? [] : ['categoryId' => $category]), 201);
$post($base, 'last year', '2025-02-10', $cash, $income, 40000, $sales);
$post($base, 'january sale', '2026-01-10', $cash, $income, 10000, $sales);
$post($base, 'january rent', '2026-01-31', $expense, $cash, 2500, $rent);
$post($base, 'february sale', '2026-02-01', $cash, $income, 5001, $sales);
$post($base, 'february other', '2026-02-28', $cash, $income, 99);
$post($other, 'neighbour sale', '2026-01-10', $otherCash, $otherIncome, 777777);

$dataset = static fn (string $from, string $through, string $extra = ''): string => $base . '/financial-summary?report=income_expense&from='
    . $from . '&through=' . $through . $extra;
$rows = static fn (array $v): array => array_map(static fn (array $r): array => [$r['month'], $r['categoryId'], $r['incomeMinor'], $r['expenseMinor']],
    $v['breakdown']);
$expected = [['2026-01', $sales, '10000', '0'], ['2026-01', $rent, '0', '2500'], ['2026-02', 0, '99', '0'], ['2026-02', $sales, '5001', '0']];
$matches = static fn (array $v): bool => $rows($v) === $expected && $v['currencies'][0]['currency'] === 'BRL'
    && (int)$v['currencies'][0]['incomeMinor'] === array_sum(array_map('intval', array_column($v['breakdown'], 'incomeMinor')))
    && (int)$v['currencies'][0]['expenseMinor'] === array_sum(array_map('intval', array_column($v['breakdown'], 'expenseMinor')));
$t->checkModule('one row per month and category, and the rows add up to the totals', $a, $app, 'GET', $dataset('2026-01-01', '2026-12-31'), null, 200, $matches);
$t->checkModule('cash basis gives the same rows when everything was paid at once', $a, $app, 'GET',
    $dataset('2026-01-01', '2026-12-31', '&basis=cash'), null, 200, $matches);
$t->checkModule('the same period of last year is another reading', $a, $app, 'GET', $dataset('2025-01-01', '2025-12-31'), null, 200,
    static fn (array $v): bool => $rows($v) === [['2025-02', $sales, '40000', '0']]);
$t->checkModule('a month leads to its entries', $a, $app, 'GET',
    $base . '/financial-summary/detail?report=income_expense&from=2026-01-01&through=2026-01-31&categoryId=' . $sales, null, 200,
    static fn (array $v): bool => count($v['rows']) === 1 && $v['rows'][0]['amountMinor'] === '10000' && $v['rows'][0]['date'] === '2026-01-10');
$statement = static fn (array $r): bool => $r['sections']['revenue']['totalMinor'] === 15100 && $r['sections']['expense']['totalMinor'] === 2500;
$t->check('the income statement has the same totals', $a, 'GET', $base . '/income-statement?from=2026-01-01&to=2026-12-31', null, 200, $statement);

$t->checkModule('someone outside the workspace reads nothing', $b, $app, 'GET', $dataset('2026-01-01', '2026-12-31'), null, 404);
$t->check('share as viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('a viewer reads the rows of the shared workspace', $b, $app, 'GET', $dataset('2026-01-01', '2026-12-31'), null, 200, $matches);
$t->checkModule('and nothing of the neighbour', $b, $app, 'GET',
    str_replace($base, $other, $dataset('2026-01-01', '2026-12-31')), null, 404);
$snapshot = (string)$t->requestModule($b, $app, 'GET', $dataset('2026-01-01', '2026-12-31'))['body']['snapshot'];
$t->checkModule('a viewer does not export', $b, $app, 'GET', str_replace('/financial-summary?', '/financial-summary/export?',
    $dataset('2026-01-01', '2026-12-31', '&snapshot=' . $snapshot)), null, 403);

// Closing the year moves the result to equity. The months of a closed year keep what happened in them.
// The earlier year is closed first: its result cannot stay open behind a closed one.
$equity = (int)$t->check('create retained earnings', $a, 'POST', $base . '/accounts',
    ['code' => 'EQRES', 'name' => 'Synthetic retained earnings', 'class' => 'equity'], 201)['id'];
$closing = ['remainderAccountId' => $equity, 'rules' => []];
$closed = [];
foreach (['2025', '2026'] as $name) {
    $year = $t->check('create the year ' . $name, $a, 'POST', $base . '/fiscal-years',
        ['key' => 'y' . $name, 'label' => $name, 'startsOn' => $name . '-01-01', 'endsOn' => $name . '-12-31'], 201)['year'];
    $yearRoot = $base . '/fiscal-years/' . (int)$year['id'];
    $year = $t->check('create its period', $a, 'POST', $yearRoot . '/periods', ['key' => 'y' . $name . '-all', 'label' => 'Year',
        'startsOn' => $name . '-01-01', 'endsOn' => $name . '-12-31', 'expectedRevision' => $year['revision']], 201)['year'];
    $t->check('prepare the year ' . $name, $a, 'POST', $yearRoot . '/prepare', ['expectedRevision' => $year['revision']], 200);
    $preview = $t->check('preview the closing', $a, 'POST', $yearRoot . '/closing/preview', $closing, 200);
    $closed = $t->check('close the year ' . $name, $a, 'POST', $yearRoot . '/closing/confirm',
        $closing + ['previewHash' => $preview['previewHash'], 'confirmed' => true], 201);
}
$t->checkModule('a closed year keeps its months', $a, $app, 'GET', $dataset('2026-01-01', '2026-12-31'), null, 200, $matches);
$t->checkModule('and lists only its own entries', $a, $app, 'GET', $base
    . '/financial-summary/detail?report=income_expense&from=2026-01-01&through=2026-12-31', null, 200,
    static fn (array $v): bool => $v['rowCount'] === 4 && count($v['rows']) === 4);
$t->check('reverse the closing', $a, 'POST', $base . '/journals/' . (int)$closed['journalId'] . '/reverse', null, 200);
$t->checkModule('a reversed closing changes nothing either', $a, $app, 'GET', $dataset('2026-01-01', '2026-12-31'), null, 200, $matches);
$t->check('as the income statement does', $a, 'GET', $base . '/income-statement?from=2026-01-01&to=2026-12-31', null, 200, $statement);
$t->finish();
