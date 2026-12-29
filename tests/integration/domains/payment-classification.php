<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// A payment is stored without a category of its own: lists and reports show the category and the contact of
// the document it pays, and lists of money run from the newest date to the oldest. Synthetic data only.
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$tag = bin2hex(random_bytes(5));
$app = 'librefinance_invoicing';
$space = $t->check('create isolated classification workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic payment classification', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . (int)$space['id'];
$chart = array_column($t->check('read default chart', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'id', 'code');
$bank = (int)$chart['1000'];
$income = (int)$chart['4000'];
$category = static fn(string $code): int => (int)$t->check('create category ' . $code, $a, 'POST', $base . '/categories',
    ['code' => $code . '_' . strtoupper($tag), 'name' => 'Synthetic ' . $code, 'kind' => 'income', 'accountId' => $income], 201)['id'];
$consulting = $category('CONSULTING');
$training = $category('TRAINING');
$contact = $t->check('create synthetic customer', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic customer ' . $tag, 'kind' => 'customer'], 201);
$sold = static function (string $number, int $cents, int $categoryId) use ($t, $a, $app, $base, $contact): int {
    $created = $t->checkModule('create sale ' . $number, $a, $app, 'POST', $base . '/invoices',
        ['number' => $number, 'kind' => 'invoice', 'contactId' => (int)$contact['id'], 'issueOn' => '2026-11-10',
            'dueOn' => '2026-11-21', 'country' => 'BR',
            'lines' => [['description' => 'Synthetic service', 'quantity' => 1, 'unitPriceMinor' => $cents, 'taxRuleId' => null]]], 201);
    $id = (int)$created['id'];
    $t->checkModule('classify sale ' . $number, $a, $app, 'PUT', $base . '/invoices/' . $id . '/category',
        ['categoryId' => $categoryId, 'expectedVersion' => (int)$t->checkModule('read sale ' . $number, $a, $app, 'GET',
            $base . '/invoices/' . $id, null, 200)['invoice']['version']], 200);
    $t->checkModule('issue sale ' . $number, $a, $app, 'POST', $base . '/invoices/' . $id . '/issue', [], 200);
    return $id;
};
$paid = static fn(int $invoiceId, int $cents, string $on): int => (int)$t->checkModule('record receipt of ' . $on, $a, $app,
    'POST', $base . '/invoices/' . $invoiceId . '/cash-payments', ['bankAccountId' => $bank, 'counterAccountId' => $income,
        'amountMinor' => $cents, 'paidOn' => $on, 'operationKey' => 'classification:' . $on . ':' . $tag], 201)['journalId'];

$sale = $sold('CLS-A-' . $tag, 10000, $consulting);
$other = $sold('CLS-B-' . $tag, 4000, $training);
// Recorded in an order that is not the order of their dates.
$late = $paid($sale, 6000, '2026-11-25');
$early = $paid($sale, 3000, '2026-11-20');
$training1 = $paid($other, 4000, '2026-11-22');
$own = (int)$t->check('record a movement without document or category', $a, 'POST', $base . '/journals',
    ['debitId' => $bank, 'creditId' => $income, 'amountMinor' => 500, 'date' => '2026-11-23',
        'memo' => 'Synthetic plain receipt', 'externalKey' => 'classification:plain:' . $tag], 201)['id'];

$t->record('the planned line speaks of a sale, not of an invoice number alone', in_array('Venda CLS-A-' . strtoupper($tag), array_column(
    $t->check('read planned items', $a, 'GET', $base . '/activity?state=planned', null, 200)['items'], 'description'), true), 'description');

$journals = $t->check('journals run from the newest date to the oldest', $a, 'GET', $base . '/journals', null, 200,
    static fn(array $v): bool => array_column($v['journals'], 'id') === [$late, $own, $training1, $early]);
$t->check('the next page continues from the date of the last one', $a, 'GET', $base . '/journals?beforeId=' . $own, null, 200,
    static fn(array $v): bool => array_column($v['journals'], 'id') === [$training1, $early]);
$categories = array_column($journals['journals'], 'category_id', 'id');
$t->record('a payment shows the category of its document', $categories[$late] === $consulting
    && $categories[$training1] === $training && $categories[$own] === null, 'categories');

$rows = array_column(array_filter($t->check('read activity', $a, 'GET', $base . '/activity?state=posted', null, 200)['items'],
    static fn(array $r): bool => $r['source'] === 'journal'), null, 'sourceId');
$t->record('a payment points to its document, category and customer', $rows[$late]['invoiceId'] === $sale
    && $rows[$late]['categoryId'] === $consulting && $rows[$late]['counterparty'] === $contact['name'], 'activity');
$ids = static function (string $query) use ($t, $a, $base): array {
    $found = array_column($t->check('activity ' . $query, $a, 'GET', $base . '/activity?state=posted&' . $query, null, 200)['items'], 'sourceId');
    sort($found);
    return $found;
};
$t->record('the category filter finds its payments', $ids('categoryId=' . $consulting) === [$late, $early], 'filter');
$t->record('excluding a category keeps the others and what has none',
    $ids('categoryId=' . $consulting . '&exclude=category') === [$training1, $own], 'exclude');
$t->record('the search finds a payment by its customer', $ids('search=' . rawurlencode($contact['name'])) === [$late, $early, $training1], 'search');

$summary = static fn(string $extra): string => $base . '/financial-summary?report=income&basis=cash&from=2026-01-01&through=2026-12-31' . $extra;
$t->checkModule('the income of a category includes the payments of its documents', $a, $app, 'GET',
    $summary('&categoryId=' . $consulting), null, 200, static fn(array $v): bool => $v['currencies'][0]['incomeMinor'] === '9000');
$t->checkModule('the whole income is counted once', $a, $app, 'GET', $summary(''), null, 200,
    static fn(array $v): bool => $v['currencies'][0]['incomeMinor'] === '13500');

$detail = $t->checkModule('read the paid sale', $a, $app, 'GET', $base . '/invoices/' . $sale, null, 200,
    static fn(array $v): bool => array_column($v['allocations'], 'paid_on') === ['2026-11-25', '2026-11-20']);
$undone = $t->checkModule('reverse the later receipt', $a, $app, 'POST',
    $base . '/invoices/' . $sale . '/allocations/' . (int)$detail['allocations'][0]['id'] . '/reverse',
    ['reason' => 'Synthetic reversal reason', 'operationKey' => 'classification:reverse:' . $tag], 200);
$t->checkModule('a reversed payment leaves the category with what was really received', $a, $app, 'GET',
    str_replace('2026-12-31', '2099-12-31', $summary('&categoryId=' . $consulting)), null, 200,
    static fn(array $v): bool => $v['currencies'][0]['incomeMinor'] === '3000');

// Bank statement lines: newest first as well.
$t->check('import statement lines', $a, 'POST', $base . '/imports', ['bankAccountId' => $bank,
    'csv' => "id,date,amount,description\ncls-1-$tag,2026-11-20,30.00,Older line\ncls-2-$tag,2026-11-25,60.00,Newer line\n"
        . "cls-3-$tag,2026-11-18,10.00,Oldest line\n"], 201);
$lines = $t->checkModule('statement lines run from the newest to the oldest', $a, 'librefinance_banking', 'GET',
    $base . '/transactions', null, 200, static fn(array $v): bool => array_column($v['transactions'], 'description')
        === ['Newer line', 'Older line', 'Oldest line']);
$t->checkModule('the next statement page continues from the last line', $a, 'librefinance_banking', 'GET',
    $base . '/transactions?afterId=' . (int)$lines['transactions'][0]['id'], null, 200,
    static fn(array $v): bool => array_column($v['transactions'], 'description') === ['Older line', 'Oldest line']);
$t->checkModule('a cursor that is not a line of this workspace is refused', $a, 'librefinance_banking', 'GET',
    $base . '/transactions?afterId=999999999', null, 422);

$t->finish();
