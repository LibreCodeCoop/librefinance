<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Sales invoices in USD and EUR with books in BRL: conversion, issue, partial payments at different rates, fees, gains, losses and reversals.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$inv = 'librefinance_invoicing';
$tag = bin2hex(random_bytes(5));
$error = static fn(string $code): \Closure => static fn(array $v): bool => ($v['error'] ?? null) === $code;
$base = '/spaces/' . $t->check('create workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic exports ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$ids = array_map('intval', array_column($t->check('read accounts', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'id', 'code'));
[$bank, $income] = [$ids['1000'], $ids['4000']];
$account = static fn(string $code, string $class): int => (int)$t->check('create account ' . $code, $a, 'POST', $base . '/accounts',
    ['code' => $code, 'name' => 'Synthetic ' . $code, 'class' => $class], 201)['id'];
$receivable = $account('1200', 'asset');
$payable = $account('2100', 'liability');
$gain = $account('4800', 'revenue');
$loss = $account('5800', 'expense');
$fee = $account('5810', 'expense');
$category = (int)$t->check('create category', $a, 'POST', $base . '/categories', ['code' => 'export' . $tag, 'name' => 'Synthetic exports',
    'kind' => 'income', 'accountId' => $income], 201)['id'];
$customer = (int)$t->check('create customer', $a, 'POST', $base . '/contacts', ['name' => 'Synthetic customer abroad', 'kind' => 'both'], 201)['id'];
$rate = static fn(string $currency, string $value, string $on): int => (int)$t->check('record ' . $currency . ' ' . $value, $a, 'POST', $base . '/exchange-rates',
    ['sourceCurrency' => $currency, 'targetCurrency' => 'BRL', 'rate' => $value, 'effectiveOn' => $on, 'sourceType' => 'manual', 'sourceRef' => 'synthetic-' . $tag], 200)['rate']['id'];
$usd = $rate('USD', '5.25', '2026-03-02');
$late = $rate('USD', '5.60', '2026-03-03');
$eur = $rate('EUR', '5.4321', '2026-03-02');
$expect = static function (string $label, array $expected) use ($t, $a, $base): void {
    $now = array_intersect_key(array_map('intval', array_column($t->check('read balances', $a, 'GET', $base . '/accounts', null, 200)['accounts'],
        'balance_minor', 'id')), $expected);
    ksort($now);
    ksort($expected);
    $t->record($label, $now === $expected, 'balances', ['expected' => $expected, 'actual' => $now]);
};
$line = static fn(int $quantity, int $price): array => ['description' => 'Synthetic service', 'quantity' => $quantity, 'unitPriceMinor' => $price];
$draft = static fn(string $number, array $data = [], int $status = 201, ?\Closure $test = null, string $who = 'lfmaintestA', string $path = '', string $verb = 'POST'): array => $t->checkModule('save ' . $number, $who, $inv,
    $verb, $base . '/foreign-invoices' . $path, $data + ['number' => $number . '-' . $tag, 'contactId' => $customer, 'issueOn' => '2026-03-02', 'dueOn' => '2026-04-02',
        'currency' => 'USD', 'rateId' => $usd, 'lines' => [$line(10, 10000)], 'country' => 'BR'], $status, $test);
$issue = static function (array $invoice, bool $classify = true) use ($t, $a, $inv, $base, $category): void {
    if ($classify) {
        $t->checkModule('classify', $a, $inv, 'PUT', $base . '/invoices/' . $invoice['invoiceId'] . '/category', ['categoryId' => $category, 'expectedVersion' => $invoice['version']], 200);
    }
    $t->checkModule('issue', $a, $inv, 'POST', $base . '/invoices/' . $invoice['invoiceId'] . '/issue', [], 200);
};
$serial = 0;
$pay = static fn(array $invoice, int $foreign, int $received, int $kept, int $status = 201, ?\Closure $test = null, array $data = [], string $who = 'lfmaintestA'): array => $t->checkModule('pay ' . $foreign, $who, $inv,
    'POST', $base . '/foreign-invoices/' . $invoice['invoiceId'] . '/payments', $data + ['foreignMinor' => $foreign, 'receivedMinor' => $received, 'feeMinor' => $kept,
        'bankAccountId' => $bank, 'paidOn' => '2026-03-20', 'operationKey' => 'fx-pay:' . $tag . ':' . ++$serial], $status, $test);
$show = static fn(array $invoice, string $who = 'lfmaintestA', int $status = 200): array => $t->checkModule('read', $who, $inv, 'GET', $base . '/foreign-invoices/' . $invoice['invoiceId'], null, $status);
$detail = static fn(array $invoice): array => $t->checkModule('read the document', $a, $inv, 'GET', $base . '/invoices/' . $invoice['invoiceId'], null, 200);

// Access and validation.
$draft('foreign', [], 404, null, $b);
$t->check('another user sees no settings', $b, 'GET', $base . '/foreign-invoice-settings', null, 404);
$draft('pounds', ['currency' => 'GBP'], 422, $error('foreign_currency_unsupported'));
$draft('norate', ['rateId' => 0], 422, $error('exchange_rate_missing'));
$draft('wrongrate', ['rateId' => $eur], 422, $error('exchange_rate_missing'));
$draft('future', ['rateId' => $late], 422, $error('exchange_rate_after_issue'));
$draft('taxed', ['lines' => [$line(1, 100) + ['taxRuleId' => 1]]], 422, $error('invalid_invoice_lines'));
$draft('empty', ['lines' => []], 422, $error('invalid_invoice_total'));

// Draft: converted once, corrected only through its own form.
$one = $draft('one', ['lines' => [$line(1, 33), $line(1, 33), $line(1, 33)], 'rateId' => $rate('USD', '5.5', '2026-03-01')]);
$t->record('0.99 at 5.5 is 5.45 and the items add up', $one['totalMinor'] === 99 && $one['bookTotalMinor'] === 545
    && array_column($one['lines'], 'bookMinor') === [182, 181, 182], 'invoice', $one);
$t->checkModule('the ordinary form is refused', $a, $inv, 'PUT', $base . '/invoices/' . $one['invoiceId'], ['expectedVersion' => $one['version'], 'contactId' => $customer,
    'issueOn' => '2026-03-02', 'dueOn' => '2026-04-02', 'lines' => [$line(1, 1)], 'country' => 'BR'], 422, $error('invoice_foreign_currency'));
$path = '/' . $one['invoiceId'];
$one = $draft('one', ['expectedVersion' => $one['version']], 200, null, $a, $path, 'PUT');
$t->record('USD 1,000.00 at 5.25 is BRL 5,250.00', $one['totalMinor'] === 100000 && $one['bookTotalMinor'] === 525000 && $one['rate'] === '5.25'
    && $one['rateOn'] === '2026-03-02' && $one['lines'][0]['quantity'] === 10, 'invoice', $one);
$draft('one', ['expectedVersion' => $one['version'] - 1], 409, null, $a, $path, 'PUT');
$draft('one', [], 409, $error('invoice_number_conflict'));
$pay($one, 100, 500, 0, 409, $error('invoice_not_issued'));

// Cash basis: revenue at the payment, at the rate of the issue.
$issue($one, false);
$draft('one', ['expectedVersion' => $one['version'] + 1], 409, null, $a, $path, 'PUT');
$pay($one, 40000, 214000, 1000, 422, $error('category_missing'));
$t->checkModule('classify', $a, $inv, 'PUT', $base . '/invoices/' . $one['invoiceId'] . '/category', ['categoryId' => $category, 'expectedVersion' => $show($one)['version']], 200);
$pay($one, 40000, 214000, 1000, 422, $error('foreign_accounts_missing'));
$settings = ['gainAccountId' => $gain, 'lossAccountId' => $loss, 'feeAccountId' => $fee, 'expectedVersion' => 0];
$t->check('a gain is revenue', $a, 'PUT', $base . '/foreign-invoice-settings', ['gainAccountId' => $loss] + $settings, 422, $error('foreign_account_incompatible'));
$t->check('grant operator access', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->check('an operator does not choose accounts', $b, 'PUT', $base . '/foreign-invoice-settings', $settings, 403);
$t->check('choose the accounts', $a, 'PUT', $base . '/foreign-invoice-settings', $settings, 200, static fn(array $v): bool => $v['version'] === 1 && $v['available'] === true);
$t->check('a stale choice is refused', $a, 'PUT', $base . '/foreign-invoice-settings', $settings, 409, $error('concurrent_change'));
$pay($one, 100001, 1, 0, 409, $error('invoice_overpayment'));
$pay($one, 40000, 0, 5, 422, $error('invalid_payment'));
$key = ['operationKey' => 'fx-once:' . $tag];
$paid = $pay($one, 40000, 214000, 1000, 201, null, $key, $b);
$t->record('a retry is the same payment', $pay($one, 40000, 214000, 1000, 201, null, $key) === $paid, 'invoice', $paid);
$pay($one, 40001, 214000, 1000, 409, $error('idempotency_conflict'), $key);
$t->record('USD 400 settled BRL 2,100.00 with a gain of 50.00', $paid['payments'][0]['settledMinor'] === 210000 && $paid['payments'][0]['differenceMinor'] === 5000
    && $paid['openMinor'] === 60000 && $paid['bookPaidMinor'] === 210000 && $paid['status'] === 'partially_paid', 'invoice', $paid);
$expect('bank, fee, revenue and gain', [$bank => 214000, $fee => 1000, $income => -210000, $gain => -5000, $loss => 0]);
$t->checkModule('an ordinary receipt is refused', $a, $inv, 'POST', $base . '/invoices/' . $one['invoiceId'] . '/cash-payments', ['bankAccountId' => $bank,
    'counterAccountId' => $income, 'amountMinor' => 100, 'paidOn' => '2026-03-20', 'operationKey' => 'fx-direct:' . $tag], 422, $error('foreign_payment_required'));
$request = ['path' => $base . '/foreign-invoices/' . $one['invoiceId'] . '/payments', 'user' => $a, 'method' => 'POST'];
$body = ['foreignMinor' => 60000, 'receivedMinor' => 305000, 'feeMinor' => 1500, 'bankAccountId' => $bank, 'paidOn' => '2026-03-25'];
$codes = array_column($t->parallel($request + ['data' => $body + ['operationKey' => 'fx-race-one:' . $tag]], $request + ['data' => $body + ['operationKey' => 'fx-race-two:' . $tag]]), 'code');
sort($codes);
$t->record('two last payments at once record one', $codes === [201, 409], 'codes', $codes);
$paid = $show($one);
$t->record('USD 600 settled BRL 3,150.00 with a loss of 85.00 and nothing is left', $paid['payments'][1]['settledMinor'] === 315000
    && $paid['payments'][1]['differenceMinor'] === -8500 && $paid['openMinor'] === 0 && $paid['bookPaidMinor'] === 525000 && $paid['status'] === 'paid', 'invoice', $paid);
$expect('the whole invoice', [$bank => 519000, $fee => 2500, $income => -525000, $gain => -5000, $loss => 8500]);

// Reversal of the first payment and another one at a third rate.
$allocation = $paid['payments'][0]['allocationId'];
$t->checkModule('a movement cannot be left behind', $a, $inv, 'POST', $base . '/invoices/' . $one['invoiceId'] . '/allocations/' . $allocation . '/unlink',
    ['operationKey' => 'fx-unlink:' . $tag], 422, $error('payment_unlink_unavailable'));
$t->checkModule('reverse the first payment', $a, $inv, 'POST', $base . '/invoices/' . $one['invoiceId'] . '/allocations/' . $allocation . '/reverse',
    ['reason' => 'Synthetic mistake', 'operationKey' => 'fx-reverse:' . $tag], 200);
$back = $show($one);
$t->record('it is open again for the exact amounts', $back['openMinor'] === 40000 && $back['bookPaidMinor'] === 315000 && count($back['payments']) === 1, 'invoice', $back);
$expect('as if it had not been paid', [$bank => 305000, $fee => 1500, $income => -315000, $gain => 0, $loss => 8500]);
$again = $pay($one, 40000, 210000, 0);
$t->record('without a difference at the same rate', $again['payments'][1]['differenceMinor'] === 0 && $again['openMinor'] === 0 && $again['status'] === 'paid', 'invoice', $again);

// A newer rate changes nothing that was issued.
$rate('USD', '9.99', '2026-03-02');
$t->record('the invoice keeps its rate', $show($one)['rate'] === '5.25' && $show($one)['bookTotalMinor'] === 525000, 'invoice', $show($one));

// Accrual basis, in euros and in three parts: EUR 100.01 at 5.4321 is BRL 543.26.
$t->check('recognize at the issue', $a, 'PUT', $base . '/accruals/settings', ['startOn' => '2026-03-01', 'receivableAccountId' => $receivable,
    'payableAccountId' => $payable, 'expectedVersion' => 0], 200);
$two = $draft('two', ['currency' => 'EUR', 'rateId' => $eur, 'lines' => [$line(1, 10001)]]);
$before = $show($two);
$issue($two);
$expect('recognized in reais', [$receivable => 54326, $income => -579326]);
foreach ([[3333, 18200, 0], [3333, 18000, 5], [3335, 18116, 0]] as [$foreign, $received, $kept]) {
    $two = $pay($two, $foreign, $received, $kept);
}
$t->record('181.05, 181.05 and 181.16', array_column($two['payments'], 'settledMinor') === [18105, 18105, 18116]
    && array_column($two['payments'], 'differenceMinor') === [95, -100, 0] && $two['openMinor'] === 0, 'invoice', $two);
$expect('nothing is left to receive and revenue did not move', [$receivable => 0, $income => -579326, $gain => -95, $loss => 8600, $fee => 1505]);

// Both currencies in the documents; reports add reais only.
$list = $t->checkModule('list', $a, $inv, 'GET', $base . '/invoices', null, 200)['invoices'];
$t->record('the list shows both currencies', array_column(array_column($list, 'foreign'), 'currency') === ['USD', 'EUR']
    && array_unique(array_column($list, 'currency')) === ['BRL'], 'list', $list);
$plain = $t->checkModule('create an ordinary invoice', $a, $inv, 'POST', $base . '/invoices', ['contactId' => $customer, 'issueOn' => '2026-03-02', 'dueOn' => '2026-03-02',
    'country' => 'BR', 'number' => 'plain-' . $tag, 'kind' => 'invoice', 'lines' => [$line(2, 500)]], 201);
$t->record('an ordinary invoice has no other currency', $detail(['invoiceId' => $plain['id']])['invoice']['foreign'] === null, 'invoice', $plain);
$t->checkModule('and is not found as one', $a, $inv, 'GET', $base . '/foreign-invoices/' . $plain['id'], null, 404, $error('foreign_invoice_not_found'));
$summary = $t->checkModule('summary', $a, 'librefinance_reports', 'GET', $base . '/financial-summary?report=income_expense&source=ledger&basis=accrual&from=2026-01-01&through=2026-12-31', null, 200);
$t->record('one currency in the summary', array_column($summary['currencies'], 'currency') === ['BRL'], 'summary', $summary);

// Closed period, and a cancelled invoice.
$three = $draft('three');
$issue($three);
$year = $t->check('define a year', $a, 'POST', $base . '/fiscal-years', ['key' => 'fy-fx', 'label' => 'Synthetic', 'startsOn' => '2026-04-01', 'endsOn' => '2026-04-30'], 201)['year'];
$year = $t->check('define its period', $a, 'POST', $base . '/fiscal-years/' . $year['id'] . '/periods', ['key' => 'fy-fx-p', 'label' => 'Synthetic',
    'startsOn' => '2026-04-01', 'endsOn' => '2026-04-30', 'expectedRevision' => $year['revision']], 201)['year'];
$year = $t->check('prepare it', $a, 'POST', $base . '/fiscal-years/' . $year['id'] . '/prepare', ['expectedRevision' => $year['revision']], 200)['year'];
$t->check('close it', $a, 'POST', $base . '/fiscal-periods/' . $year['periods'][0]['id'] . '/close', ['expectedRevision' => $year['periods'][0]['revision'], 'reason' => 'Synthetic close'], 200);
$pay($three, 100, 500, 0, 409, $error('fiscal_period_closed'), ['paidOn' => '2026-04-10']);
$t->checkModule('cancel it', $a, $inv, 'POST', $base . '/invoices/' . $three['invoiceId'] . '/cancel', ['expectedVersion' => $show($three)['version'], 'reason' => 'Synthetic'], 200);
$pay($three, 100, 500, 0, 409, $error('invoice_not_issued'));
$expect('no trace of it', [$receivable => 0, $income => -579326]);
$t->check('an account in use is kept', $a, 'DELETE', $base . '/accounts/' . $gain, null, 409);
$audit = $t->check('consistency report', $a, 'GET', $base . '/audit-inconsistencies', null, 200);
$t->record('no finding', $audit['findings'] === [], 'findings', $audit['findings']);

$dollars = '/spaces/' . $t->check('create a workspace in dollars', $a, 'POST', '/spaces', ['name' => 'Synthetic dollars ' . $tag, 'kind' => 'organization', 'currency' => 'USD'], 201)['id'];
$t->check('it is not offered', $a, 'GET', $dollars . '/foreign-invoice-settings', null, 200, static fn(array $v): bool => $v['available'] === false);
$t->check('nor accepted', $a, 'PUT', $dollars . '/foreign-invoice-settings', ['expectedVersion' => 0], 422, $error('foreign_invoice_unavailable'));
$t->finish();
