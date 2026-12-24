<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Documents still open when accrual posting starts enter the opening balance, without revenue or expense.
$t = new TestHarness();
$a = 'lfmaintestA';
$inv = 'librefinance_invoicing';
$tag = bin2hex(random_bytes(6));
$space = $t->check('create synthetic workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic opening ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . $space['id'];
$ids = array_column($t->check('read accounts', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'id', 'code');
[$bank, $income, $expense] = [(int)$ids['1000'], (int)$ids['4000'], (int)$ids['5000']];
$account = static fn(string $code, string $name, string $class): int => (int)$t->check('create account ' . $code, $a, 'POST',
    $base . '/accounts', ['code' => $code, 'name' => $name, 'class' => $class], 201)['id'];
$receivable = $account('1200', 'Synthetic receivables', 'asset');
$payable = $account('2100', 'Synthetic payables', 'liability');
$equity = $account('3900', 'Synthetic opening balances', 'equity');
$services = $account('4100', 'Synthetic services', 'revenue');
$category = static fn(string $code, string $kind, int $accountId): int => (int)$t->check('create category ' . $code, $a, 'POST',
    $base . '/categories', ['code' => $code . $tag, 'name' => 'Synthetic ' . $code, 'kind' => $kind, 'accountId' => $accountId], 201)['id'];
$sales = $category('sales', 'income', $income);
$other = $category('other', 'income', $services);
$costs = $category('costs', 'expense', $expense);
$customer = (int)$t->check('create customer', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic customer', 'kind' => 'both'], 201)['id'];

// The start is in the past, so that reversals, which happen today, come after it.
$start = (new \DateTimeImmutable('first day of last month'))->format('Y-m-d');
$day = static fn(int $days): string => (new \DateTimeImmutable($start))->modify(sprintf('%+d days', $days))->format('Y-m-d');
$document = static function (string $number, string $issueOn, int $minor, int $categoryId, string $kind = 'invoice')
    use ($t, $a, $inv, $base, $customer, $tag): int {
    $id = (int)$t->checkModule('create ' . $number, $a, $inv, 'POST', $base . '/invoices', ['contactId' => $customer,
        'issueOn' => $issueOn, 'dueOn' => $issueOn, 'country' => 'BR', 'number' => $number . '-' . $tag, 'kind' => $kind,
        'lines' => [['description' => 'Synthetic line', 'quantity' => 1, 'unitPriceMinor' => $minor]]], 201)['id'];
    $t->checkModule('classify ' . $number, $a, $inv, 'PUT', $base . '/invoices/' . $id . '/category',
        ['categoryId' => $categoryId, 'expectedVersion' => 0], 200);
    $t->checkModule('issue ' . $number, $a, $inv, 'POST', $base . '/invoices/' . $id . '/issue', [], 200);
    return $id;
};
$show = static fn(int $id): array => $t->checkModule('read document', $a, $inv, 'GET', $base . '/invoices/' . $id, null, 200);
$pay = static fn(int $id, int $minor, string $on, string $key, ?int $counter = null): array => $t->checkModule('pay ' . $key, $a, $inv,
    'POST', $base . '/invoices/' . $id . '/cash-payments', ['bankAccountId' => $bank, 'counterAccountId' => $counter ?? $income,
        'amountMinor' => $minor, 'paidOn' => $on, 'operationKey' => 'open:' . $tag . ':' . $key], 201);
$reverse = static fn(int $id, array $payment, string $key): array => $t->checkModule('reverse ' . $key, $a, $inv, 'POST',
    $base . '/invoices/' . $id . '/allocations/' . $payment['id'] . '/reverse',
    ['reason' => 'Synthetic refund', 'operationKey' => 'open:' . $tag . ':undo-' . $key], 200);
$expect = static function (string $label, array $expected) use ($t, $a, $base): void {
    $now = array_intersect_key(array_map('intval', array_column($t->check('read balances', $a, 'GET',
        $base . '/accounts', null, 200)['accounts'], 'balance_minor', 'id')), $expected);
    ksort($now);
    ksort($expected);
    $t->record($label, $now === $expected, 'balances', ['expected' => $expected, 'actual' => $now]);
};
$through = (new \DateTimeImmutable('now +1 day'))->format('Y-m-d');
$cash = static function () use ($t, $a, $base, $day, $through): array {
    $v = $t->checkModule('cash basis summary', $a, 'librefinance_reports', 'GET', $base
        . '/financial-summary?report=income_expense&source=ledger&basis=cash&from=' . $day(-60) . '&through=' . $through, null, 200);
    return [(int)($v['currencies'][0]['incomeMinor'] ?? 0), (int)($v['currencies'][0]['expenseMinor'] ?? 0)];
};

// Before the start, on the cash basis.
$open = $document('open', $day(-20), 10000, $sales);
$partial = $document('partial', $day(-19), 10000, $sales);
$beforeStart = $pay($partial, 3000, $day(-10), 'before');
$paid = $document('paid', $day(-18), 500, $sales);
$pay($paid, 500, $day(-9), 'paid');
$later = $document('later', $day(-17), 2000, $sales);
$pay($later, 2000, $day(2), 'later');
$bill = $document('bill', $day(-16), 4000, $costs, 'bill');
$undone = $document('undone', $day(-15), 600, $sales);
$reverse($undone, $pay($undone, 600, $day(-8), 'undone'), 'undone');
$expect('cash basis so far', [$income => -5500, $receivable => 0, $payable => 0, $equity => 0, $bank => 5500]);

// Without the opening account they stay there.
$values = ['startOn' => $start, 'receivableAccountId' => $receivable, 'payableAccountId' => $payable, 'expectedVersion' => 0];
$t->check('configure without opening', $a, 'PUT', $base . '/accruals/settings', $values, 200,
    static fn(array $v): bool => $v['pending'] === 0 && $v['openingAccountId'] === null);
$t->check('the opening account is equity', $a, 'PUT', $base . '/accruals/settings', ['openingAccountId' => $receivable, 'expectedVersion' => 1] + $values,
    422, static fn(array $v): bool => ($v['error'] ?? null) === 'accrual_account_incompatible');
$t->check('name the opening account', $a, 'PUT', $base . '/accruals/settings', ['openingAccountId' => $equity, 'expectedVersion' => 1] + $values,
    200, static fn(array $v): bool => $v['pending'] === 4 && $v['openingAccountId'] === $equity);
$t->check('it cannot be deleted', $a, 'DELETE', $base . '/accounts/' . $equity, null, 409);
$waiting = $t->check('what was open waits', $a, 'GET', $base . '/accruals/pending', null, 200);
$t->record('except what was fully paid before, even if reversed since', array_column($waiting['items'], 'invoiceId') === [$open, $partial, $later, $bill],
    'pending', $waiting['items']);
$before = $cash();

$t->check('post the opening', $a, 'POST', $base . '/accruals/post', [], 200,
    static fn(array $v): bool => $v['posted'] === 4 && $v['failed'] === []);
// Open the day before: 10000 + 7000 + 2000; the later payment left the revenue and cleared its document.
$expect('only what was open, against equity', [$income => -3500, $expense => 0, $receivable => 17000, $payable => -4000,
    $equity => -15000, $bank => 5500]);
$t->record('cash basis did not change', $cash() === $before, 'cash', ['before' => $before, 'after' => $cash()]);
$t->check('nothing else waits', $a, 'GET', $base . '/accruals/settings', null, 200, static fn(array $v): bool => $v['pending'] === 0);
$state = $show($open)['accrual'];
$t->record('the document tells it is an opening', $state['opening'] === true && is_int($state['journalId']) && $state['reason'] === null, 'accrual', $state);
$journal = $t->check('read its journal', $a, 'GET', $base . '/journals/' . $state['journalId'], null, 200);
$t->record('dated the day before the start', str_contains(json_encode($journal, JSON_THROW_ON_ERROR), '"' . $day(-1) . '"'), 'date', $journal);

// Payments only settle; the cash basis still has the revenue.
$pay($open, 4000, $day(3), 'open-1');
$pay($bill, 4000, $day(3), 'bill', $expense);
$expect('payments clear the opening', [$income => -3500, $expense => 0, $receivable => 13000, $payable => 0, $equity => -15000]);
$t->record('cash basis has them', $cash() === [$before[0] + 4000, $before[1] + 4000], 'cash', $cash());

// Another category changes no balance: the revenue belongs to a closed year.
$t->checkModule('change the category', $a, $inv, 'PUT', $base . '/invoices/' . $open . '/category',
    ['categoryId' => $other, 'expectedVersion' => $show($open)['invoice']['version']], 200);
$expect('no revenue moves', [$income => -3500, $services => 0, $receivable => 13000, $equity => -15000]);

// A payment from before the start, reversed after it, opens the document again; the cancellation takes all of it out.
$total = $cash()[0];
$reverse($partial, $beforeStart, 'before');
$expect('the receivable is whole again', [$income => -3500, $receivable => 16000, $equity => -15000]);
$t->record('cash basis takes it back', $cash()[0] === $total - 3000, 'cash', $cash());
$t->checkModule('cancel it', $a, $inv, 'POST', $base . '/invoices/' . $partial . '/cancel',
    ['expectedVersion' => $show($partial)['invoice']['version'], 'reason' => 'Synthetic cancellation'], 200);
$expect('nothing of it is left', [$income => -3500, $receivable => 6000, $equity => -5000]);
$t->checkModule('cancel one that stayed on the cash basis', $a, $inv, 'POST', $base . '/invoices/' . $undone . '/cancel',
    ['expectedVersion' => $show($undone)['invoice']['version'], 'reason' => 'Synthetic cancellation'], 200);
$expect('it had no opening', [$receivable => 6000, $equity => -5000]);

$audit = $t->check('consistency report', $a, 'GET', $base . '/audit-inconsistencies', null, 200);
$t->record('no finding about these documents', $audit['findings'] === [], 'no findings', $audit['findings']);
$t->finish();
