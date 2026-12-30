<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Credit notes: limits, both accounting bases, applications, refunds, reversals and simultaneous requests.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$inv = 'librefinance_invoicing';
$tag = bin2hex(random_bytes(5));
$error = static fn(string $code): \Closure => static fn(array $v): bool => ($v['error'] ?? null) === $code;
$serial = 0;
$key = static function (string $name) use ($tag, &$serial): string {
    return 'credit-note:' . $tag . ':' . $name . ':' . ++$serial;
};
/** A workspace with its accounts, a customer and helpers bound to it. */
$workspace = static function (string $name) use ($t, $a, $inv, $tag): array {
    $space = $t->check('create workspace ' . $name, $a, 'POST', '/spaces',
        ['name' => 'Synthetic credits ' . $name . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
    $base = '/spaces/' . $space['id'];
    $ids = array_map('intval', array_column($t->check('read accounts', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'id', 'code'));
    $contact = static fn(string $who): int => (int)$t->check('create contact ' . $who, $a, 'POST', $base . '/contacts',
        ['name' => 'Synthetic ' . $who, 'kind' => 'both'], 201)['id'];
    $category = static fn(string $code, string $kind, int $account): int => (int)$t->check('create category ' . $code, $a, 'POST',
        $base . '/categories', ['code' => $code . $tag, 'name' => 'Synthetic ' . $code, 'kind' => $kind, 'accountId' => $account], 201)['id'];
    $document = static function (string $number, int $contactId, int $categoryId, array $lines, string $kind = 'invoice', string $on = '2026-12-02')
        use ($t, $a, $inv, $base, $tag): int {
        $id = (int)$t->checkModule('create ' . $number, $a, $inv, 'POST', $base . '/invoices', ['contactId' => $contactId,
            'issueOn' => $on, 'dueOn' => $on, 'country' => 'BR', 'number' => $number . '-' . $tag, 'kind' => $kind,
            'lines' => array_map(static fn(array $l): array => ['description' => 'Synthetic line', 'quantity' => 1,
                'unitPriceMinor' => $l[0], 'taxRuleId' => $l[1] ?? null], $lines)], 201)['id'];
        $t->checkModule('classify ' . $number, $a, $inv, 'PUT', $base . '/invoices/' . $id . '/category',
            ['categoryId' => $categoryId, 'expectedVersion' => 0], 200);
        $t->checkModule('issue ' . $number, $a, $inv, 'POST', $base . '/invoices/' . $id . '/issue', [], 200);
        return $id;
    };
    $expect = static function (string $label, array $expected) use ($t, $a, $base): void {
        $now = array_intersect_key(array_map('intval', array_column($t->check('read balances', $a, 'GET',
            $base . '/accounts', null, 200)['accounts'], 'balance_minor', 'id')), $expected);
        ksort($now);
        ksort($expected);
        $t->record($label, $now === $expected, 'balances', ['expected' => $expected, 'actual' => $now]);
    };
    $show = static fn(int $id): array => $t->checkModule('read document', $a, $inv, 'GET', $base . '/invoices/' . $id, null, 200);
    $state = static function (string $label, int $id, string $status, int $paid, int $remaining) use ($t, $show): void {
        $v = $show($id)['invoice'];
        $t->record($label, [$v['status'], $v['paid_minor'], $v['remaining_minor']] === [$status, $paid, $remaining], 'state',
            [$v['status'], $v['paid_minor'], $v['remaining_minor']]);
    };
    $clean = static function (string $label) use ($t, $a, $base): void {
        $audit = $t->check('consistency report', $a, 'GET', $base . '/audit-inconsistencies', null, 200);
        $t->record($label, $audit['findings'] === [], 'no findings', $audit['findings']);
        $ageing = $t->checkModule('ageing', $a, 'librefinance_reports', 'GET', $base . '/ageing-report/detail?direction=receivable&asOf=2027-12-31', null, 200);
        $t->record($label . ' (ageing has its evidence)', !str_contains(json_encode($ageing, JSON_THROW_ON_ERROR), 'settlement_history_incomplete'),
            'ageing', $ageing);
    };
    return [$base, $ids, $contact, $category, $document, $expect, $show, $state, $clean];
};
$cashOf = static function (string $base) use ($t, $a): array {
    $v = $t->checkModule('cash basis summary', $a, 'librefinance_reports', 'GET', $base
        . '/financial-summary?report=income_expense&source=ledger&basis=cash&from=2026-11-01&through=2027-12-31', null, 200);
    return [(int)($v['currencies'][0]['incomeMinor'] ?? 0), (int)($v['currencies'][0]['expenseMinor'] ?? 0)];
};
$note = static fn(string $base, int $invoice, int $amount, string $k, int $status = 201, ?\Closure $test = null, string $on = '2026-12-10'): array
    => $t->checkModule('credit note ' . $k, $a, $inv, 'POST', $base . '/invoices/' . $invoice . '/credit-notes',
        ['amountMinor' => $amount, 'issueOn' => $on, 'reason' => 'Synthetic return', 'operationKey' => $k], $status, $test);
$apply = static fn(string $base, int $credit, int $invoice, int $amount, string $k, int $status = 201, ?\Closure $test = null, int $counter = 0): array
    => $t->checkModule('apply ' . $k, $a, $inv, 'POST', $base . '/credits/' . $credit . '/applications',
        ['invoiceId' => $invoice, 'amountMinor' => $amount, 'usedOn' => '2026-12-12', 'operationKey' => $k, 'counterAccountId' => $counter], $status, $test);
$refund = static fn(string $base, int $credit, int $bank, int $amount, string $k, int $status = 201, ?\Closure $test = null, int $counter = 0): array
    => $t->checkModule('refund ' . $k, $a, $inv, 'POST', $base . '/credits/' . $credit . '/refunds',
        ['bankAccountId' => $bank, 'amountMinor' => $amount, 'paidOn' => '2026-12-13', 'operationKey' => $k, 'counterAccountId' => $counter], $status, $test);
$undo = static fn(string $base, int $credit, int $use, int $status = 200, ?\Closure $test = null): array
    => $t->checkModule('undo use ' . $use, $a, $inv, 'POST', $base . '/credits/' . $credit . '/uses/' . $use . '/reverse',
        ['reason' => 'Synthetic mistake'], $status, $test);
$void = static fn(string $base, int $credit, int $status = 200, ?\Closure $test = null): array
    => $t->checkModule('void ' . $credit, $a, $inv, 'POST', $base . '/credits/' . $credit . '/void', ['reason' => 'Synthetic mistake'], $status, $test);

// ---------------------------------------------------------------- accrual basis
[$base, $ids, $contact, $category, $document, $expect, $show, $state, $clean] = $workspace('accrual');
[$bank, $income, $expense] = [$ids['1000'], $ids['4000'], $ids['5000']];
$account = static fn(string $code, string $class): int => (int)$t->check('create account ' . $code, $a, 'POST',
    $base . '/accounts', ['code' => $code, 'name' => 'Synthetic ' . $code, 'class' => $class], 201)['id'];
$receivable = $account('1200', 'asset');
$withheld = $account('1210', 'asset');
$payable = $account('2100', 'liability');
$taxDebt = $account('2200', 'liability');
$sales = $category('sales', 'income', $income);
$other = $category('other', 'income', $account('4100', 'revenue'));
$costs = $category('costs', 'expense', $expense);
$customer = $contact('customer');
$stranger = $contact('stranger');
$rule = static fn(string $code, string $kind, int $bps): int => (int)$t->check('create rule ' . $code, $a, 'POST', $base . '/tax-rules',
    ['code' => $code . $tag, 'label' => 'Synthetic ' . $code, 'inclusive' => false, 'kind' => $kind, 'rateBps' => $bps,
        'validFrom' => '2026-01-01', 'sourceRef' => 'Synthetic rule', 'country' => 'BR'], 201)['id'];
$vat = $rule('VT', 'vat', 1000);
$wht = $rule('WH', 'withholding', 500);
$t->check('recognize at the issue', $a, 'PUT', $base . '/accruals/settings', ['startOn' => '2026-12-01',
    'receivableAccountId' => $receivable, 'payableAccountId' => $payable, 'salesTaxAccountId' => $taxDebt,
    'withheldAssetAccountId' => $withheld, 'expectedVersion' => 0], 200);
$pay = static fn(string $base, int $bank, int $income, int $id, int $minor): array => $t->checkModule('pay document', $a, $inv, 'POST', $base . '/invoices/' . $id . '/cash-payments',
    ['bankAccountId' => $bank, 'counterAccountId' => $income, 'amountMinor' => $minor, 'paidOn' => '2026-12-05', 'operationKey' => $key('pay')], 201);

// 99.99 + 10% tax + 33.33 with 5% withheld = 99.99 + 10.00 + 33.33 - 1.67 = 141.65
$sale = $document('sale', $customer, $sales, [[9999, $vat], [3333, $wht]]);
$expect('the sale is recognized', [$income => -13332, $receivable => 14165, $withheld => 167, $taxDebt => -1000, $bank => 0]);
$t->checkModule('another user sees no credit notes', $b, $inv, 'GET', $base . '/invoices/' . $sale . '/credit-notes', null, 404);
$t->checkModule('another user cannot credit', $b, $inv, 'POST', $base . '/invoices/' . $sale . '/credit-notes',
    ['amountMinor' => 1, 'issueOn' => '2026-12-10', 'reason' => 'x', 'operationKey' => $key('foreign')], 404);
$t->check('grant operator access', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->checkModule('an operator reads credit notes', $b, $inv, 'GET', $base . '/invoices/' . $sale . '/credit-notes', null, 200,
    static fn(array $v): bool => $v['creditableMinor'] === 14165 && $v['notes'] === []);
$t->checkModule('an operator cannot issue a credit note', $b, $inv, 'POST', $base . '/invoices/' . $sale . '/credit-notes',
    ['amountMinor' => 1, 'issueOn' => '2026-12-10', 'reason' => 'x', 'operationKey' => $key('operator')], 403);
$note($base, $sale, 14166, $key('too-much'), 409, $error('credit_exceeds_invoice'));
$note($base, $sale, 0, $key('zero'), 422, $error('invalid_amount'));
$note($base, $sale, 100, $key('early'), 422, $error('credit_before_document'), '2026-12-01');
$note($base, $sale, 100, 'short', 422, $error('invalid_idempotency_key'));
$note($base, 999999999, 100, $key('unknown'), 404, $error('invoice_not_found'));

// Three partial credits give back exactly the document, tax and withholding included.
$k = $key('third');
$first = $note($base, $sale, 5000, $k);
$t->record('the parts follow the document', $first['subtotalMinor'] + $first['taxMinor'] - $first['withheldMinor'] === 5000
    && $first['taxMinor'] === 353 && $first['withheldMinor'] === 59 && $first['availableMinor'] === 0 && $first['replayed'] === false, 'parts', $first);
$again = $note($base, $sale, 5000, $k);
$t->record('a retry returns the same credit note', $again['id'] === $first['id'] && $again['replayed'] === true, 'replay', $again);
$note($base, $sale, 5001, $k, 409, $error('idempotency_conflict'));
$state('the credit settles what was open', $sale, 'partially_paid', 5000, 9165);
$expect('and undoes its part of the sale', [$income => -13332 + 4706, $receivable => 9165, $withheld => 167 - 59, $taxDebt => -1000 + 353, $bank => 0]);
$t->check('its journal is not reversed by itself', $a, 'POST', $base . '/journals/' . $first['journalId'] . '/reverse', [], 409, $error('journal_claimed'));
$t->checkModule('a credited document keeps its category', $a, $inv, 'PUT', $base . '/invoices/' . $sale . '/category',
    ['categoryId' => $other, 'expectedVersion' => $show($sale)['invoice']['version']], 409, $error('invoice_has_credit_notes'));
$note($base, $sale, 4165, $key('third'));
$last = $note($base, $sale, 5000, $key('third'));
$note($base, $sale, 1, $key('over'), 409, $error('credit_exceeds_invoice'));
$state('credited in full', $sale, 'paid', 14165, 0);
$expect('nothing of the sale is left', [$income => 0, $receivable => 0, $withheld => 0, $taxDebt => 0, $bank => 0]);
$t->record('nothing was received', $cashOf($base) === [0, 0], 'cash', $cashOf($base));
$t->checkModule('an operator cannot void', $b, $inv, 'POST', $base . '/credits/' . $last['id'] . '/void', ['reason' => 'x'], 403);
$void($base, $last['id'], 200, static fn(array $v): bool => $v['status'] === 'void' && $v['replayed'] === false && $v['availableMinor'] === 0);
$void($base, $last['id'], 200, static fn(array $v): bool => $v['replayed'] === true);
$state('voided, that part is open again', $sale, 'partially_paid', 9165, 5000);
$expect('with exact amounts', [$income => -$last['subtotalMinor'], $receivable => 5000, $withheld => $last['withheldMinor'], $taxDebt => -$last['taxMinor']]);
$note($base, $sale, 5000, $key('third'));
$expect('and credited again', [$income => 0, $receivable => 0, $withheld => 0, $taxDebt => 0]);

// A paid sale: the credit is available, for another document of the customer or a refund.
$paid = $document('paid', $customer, $sales, [[10000, $vat]]);
$payment = $pay($base, $bank, $income, $paid, 11000);
$credit = $note($base, $paid, 5500, $key('paid'));
$t->record('all of it is available', $credit['availableMinor'] === 5500 && $credit['uses'] === [], 'available', $credit);
$state('the paid sale stays paid', $paid, 'paid', 11000, 0);
$expect('the customer has credit in the receivable', [$income => -5000, $receivable => -5500, $taxDebt => -500, $bank => 11000]);
$t->checkModule('its payment cannot be reversed under it', $a, $inv, 'POST', $base . '/invoices/' . $paid . '/allocations/' . $payment['id'] . '/reverse',
    ['reason' => 'x', 'operationKey' => $key('undo-pay')], 409, $error('invoice_has_credit_notes'));
$next = $document('next', $customer, $sales, [[3000]]);
$foreign = $document('foreign', $stranger, $sales, [[3000]]);
$bill = $document('bill', $customer, $costs, [[3000]], 'bill');
$apply($base, $credit['id'], $foreign, 100, $key('contact'), 422, $error('credit_document_mismatch'));
$apply($base, $credit['id'], $bill, 100, $key('direction'), 422, $error('credit_document_mismatch'));
$apply($base, $credit['id'], $next, 3001, $key('open'), 409, $error('credit_exceeds_open_amount'));
$apply($base, $credit['id'], $foreign, 5501, $key('available'), 409, $error('credit_exceeds_available'));
$k = $key('apply');
$used = $apply($base, $credit['id'], $next, 3000, $k);
$apply($base, $credit['id'], $next, 3000, $k, 201, static fn(array $v): bool => $v['replayed'] === true && $v['availableMinor'] === 2500);
$t->record('part of the credit is used', $used['availableMinor'] === 2500 && $used['uses'][0]['journalId'] === null, 'used', $used);
$state('the next sale is settled', $next, 'paid', 3000, 0);
$expect('the receivable holds both', [$income => -11000, $receivable => 3000 - 2500, $bank => 11000]);
$k = $key('refund');
$t->checkModule('another workspace member without rights cannot reverse', $b, $inv, 'POST', $base . '/credits/' . $credit['id'] . '/uses/'
    . $used['uses'][0]['id'] . '/reverse', ['reason' => 'x'], 403);
$back = $refund($base, $credit['id'], $bank, 2000, $k);
$refund($base, $credit['id'], $bank, 2000, $k, 201, static fn(array $v): bool => $v['replayed'] === true && $v['availableMinor'] === 500);
$refund($base, $credit['id'], $bank, 501, $key('refund'), 409, $error('credit_exceeds_available'));
$refund($base, $credit['id'], $receivable, 100, $key('refund'), 404);
$expect('the refund leaves the bank', [$income => -11000, $receivable => 3000 - 500, $bank => 9000]);
// 10000 received without tax; 2000 of the 5500 credit gave back round(5000 * 2000 / 5500) of revenue.
$t->record('cash basis takes the refunded revenue back', $cashOf($base) === [10000 - 1818, 0], 'cash', $cashOf($base));
$void($base, $credit['id'], 409, $error('credit_in_use'));
$refundUse = array_values(array_filter($back['uses'], static fn(array $u): bool => $u['kind'] === 'refund'))[0];
$t->check('the refund is not reversed from the journal', $a, 'POST', $base . '/journals/' . $refundUse['journalId'] . '/reverse', [], 409, $error('journal_claimed'));
$undo($base, $credit['id'], $refundUse['id'], 200, static fn(array $v): bool => $v['availableMinor'] === 2500 && $v['replayed'] === false);
$undo($base, $credit['id'], $refundUse['id'], 200, static fn(array $v): bool => $v['replayed'] === true && $v['availableMinor'] === 2500);
$undo($base, $credit['id'], 999999999, 404, $error('credit_not_found'));
$t->record('cash basis as before the refund', $cashOf($base) === [10000, 0], 'cash', $cashOf($base));
$undo($base, $credit['id'], $used['uses'][0]['id']);
$state('the next sale is open again', $next, 'issued', 0, 3000);
$expect('all as before the uses', [$income => -11000, $receivable => 6000 - 5500, $bank => 11000]);
$history = $t->checkModule('the history stays', $a, $inv, 'GET', $base . '/credits/' . $credit['id'], null, 200);
$t->record('both uses are kept as undone', array_column($history['uses'], 'reversed') === [true, true], 'uses', $history['uses']);

// Supplier.
$supplied = $document('supplied', $customer, $costs, [[8000]], 'bill');
$pay($base, $bank, $income, $supplied, 6000);
$owed = $note($base, $supplied, 5000, $key('bill'));
$t->record('what was open is settled first', $owed['availableMinor'] === 3000 && $owed['uses'][0]['amountMinor'] === 2000, 'own', $owed);
$expect('the cost was undone', [$expense => 3000 + 3000, $payable => -3000 + 3000, $bank => 5000]);
$refund($base, $owed['id'], $bank, 3000, $key('bill'));
$expect('the supplier paid it back', [$expense => 6000, $payable => -3000, $bank => 8000]);
$t->record('cash basis has the net cost', $cashOf($base)[1] === 3000, 'cash', $cashOf($base));
$summary = $t->checkModule('documents report', $a, 'librefinance_reports', 'GET', $base
    . '/financial-summary?report=income_expense&source=invoices&basis=accrual&from=2026-11-01&through=2027-12-31', null, 200);
$t->record('the documents report says that credits are not deducted', in_array('credit_notes_not_deducted', $summary['limitations'], true),
    'limitations', $summary['limitations']);
$clean('no finding on the accrual basis');

// Simultaneous requests: the limit of the document and of the credit hold, and one key is one credit.
$race = $document('race', $customer, $sales, [[10000]]);
$credits = $base . '/invoices/' . $race . '/credit-notes';
$body = static fn(string $k): array => ['amountMinor' => 6000, 'issueOn' => '2026-12-10', 'reason' => 'Synthetic race', 'operationKey' => $k];
$codes = static function (array $pair): array {
    $found = array_column($pair, 'code');
    sort($found);
    return $found;
};
$both = $codes($t->parallel(['user' => $a, 'method' => 'POST', 'path' => $credits, 'data' => $body($key('race'))],
    ['user' => $a, 'method' => 'POST', 'path' => $credits, 'data' => $body($key('race'))]));
$t->record('only one of two simultaneous credits fits', $both === [201, 409], 'codes', $both);
$same = $document('same', $customer, $sales, [[10000]]);
$pay($base, $bank, $income, $same, 10000);
$credits = $base . '/invoices/' . $same . '/credit-notes';
$k = $key('same');
$both = $codes($t->parallel(['user' => $a, 'method' => 'POST', 'path' => $credits, 'data' => $body($k)],
    ['user' => $a, 'method' => 'POST', 'path' => $credits, 'data' => $body($k)]));
$notes = $t->checkModule('read them', $a, $inv, 'GET', $credits, null, 200)['notes'];
$t->record('one key is one credit note', $both === [201, 201] && count($notes) === 1, 'codes', $both);
$uses = $base . '/credits/' . $notes[0]['id'] . '/refunds';
$body = static fn(string $k): array => ['bankAccountId' => $bank, 'amountMinor' => 4000, 'paidOn' => '2026-12-13', 'operationKey' => $k];
$both = $codes($t->parallel(['user' => $a, 'method' => 'POST', 'path' => $uses, 'data' => $body($key('spend'))],
    ['user' => $a, 'method' => 'POST', 'path' => $uses, 'data' => $body($key('spend'))]));
$t->record('two simultaneous refunds never exceed the credit', $both === [201, 409], 'codes', $both);
$k = $key('last');
$body = ['amountMinor' => 2000] + $body($k);
$both = $codes($t->parallel(['user' => $a, 'method' => 'POST', 'path' => $uses, 'data' => $body],
    ['user' => $a, 'method' => 'POST', 'path' => $uses, 'data' => $body]));
$now = $t->checkModule('read the credit', $a, $inv, 'GET', $base . '/credits/' . $notes[0]['id'], null, 200);
$t->record('one key is one refund', $both === [201, 201] && $now['availableMinor'] === 0 && count($now['uses']) === 2, 'refund', $now);

// Closed period.
$year = $t->check('define a year', $a, 'POST', $base . '/fiscal-years', ['key' => 'fy-cred', 'label' => 'Synthetic',
    'startsOn' => '2027-01-01', 'endsOn' => '2027-01-31'], 201)['year'];
$year = $t->check('define its period', $a, 'POST', $base . '/fiscal-years/' . $year['id'] . '/periods', ['key' => 'fy-cred-p',
    'label' => 'Synthetic', 'startsOn' => '2027-01-01', 'endsOn' => '2027-01-31', 'expectedRevision' => $year['revision']], 201)['year'];
$year = $t->check('prepare it', $a, 'POST', $base . '/fiscal-years/' . $year['id'] . '/prepare', ['expectedRevision' => $year['revision']], 200)['year'];
$t->check('close it', $a, 'POST', $base . '/fiscal-periods/' . $year['periods'][0]['id'] . '/close',
    ['expectedRevision' => $year['periods'][0]['revision'], 'reason' => 'Synthetic close'], 200);
$note($base, $paid, 100, $key('closed'), 409, $error('fiscal_period_closed'), '2027-01-15');

// ---------------------------------------------------------------- cash basis
[$base, $ids, $contact, $category, $document, $expect, $show, $state, $clean] = $workspace('cash');
[$bank, $income] = [$ids['1000'], $ids['4000']];
$sales = $category('sales', 'income', $income);
$customer = $contact('customer');
$open = $document('open', $customer, $sales, [[10000]]);
$opened = $note($base, $open, 4000, $key('cash'));
$t->record('nothing was posted, so nothing is undone', $opened['journalId'] === null, 'journal', $opened);
$state('the open amount is lower', $open, 'partially_paid', 4000, 6000);
$pay($base, $bank, $income, $open, 6000);
$expect('revenue is what was received', [$income => -6000, $bank => 6000]);
$credit = $note($base, $open, 6000, $key('cash'));
$t->record('the received part is available', $credit['availableMinor'] === 6000, 'available', $credit);
$refund($base, $credit['id'], $bank, 2000, $key('cash'), 404, $error('payment_account_not_found'));
$refund($base, $credit['id'], $bank, 2000, $key('cash'), 422, $error('invalid_payment_counterpart'), $ids['5000']);
$back = $refund($base, $credit['id'], $bank, 2000, $key('cash'), 201, null, $income);
$expect('the refund undoes the revenue', [$income => -4000, $bank => 4000]);
$t->record('on the cash basis too', $cashOf($base) === [4000, 0], 'cash', $cashOf($base));
$next = $document('next', $customer, $sales, [[4000]]);
$apply($base, $credit['id'], $next, 4000, $key('cash'));
$state('settled without money', $next, 'paid', 4000, 0);
$expect('the ledger already had it', [$income => -4000, $bank => 4000]);
$later = $document('later', $customer, $sales, [[3000]], 'invoice', '2026-12-20');
$apply($base, $credit['id'], $later, 100, $key('later'), 409, $error('credit_exceeds_available'));
$undo($base, $credit['id'], $back['uses'][0]['id']);
$apply($base, $credit['id'], $later, 100, $key('later'), 422, $error('credit_before_document'));
$t->checkModule('leave that sale out', $a, $inv, 'POST', $base . '/invoices/' . $later . '/cancel',
    ['expectedVersion' => $show($later)['invoice']['version'], 'reason' => 'Synthetic'], 200);
$expect('the refund was undone exactly', [$income => -6000, $bank => 6000]);
$clean('no finding on the cash basis');

// Turned to accrual later: a document settled by a credit waits instead of being recognized wrong.
$receivable = (int)$t->check('create receivable', $a, 'POST', $base . '/accounts', ['code' => '1200', 'name' => 'Synthetic receivable', 'class' => 'asset'], 201)['id'];
$payable = (int)$t->check('create payable', $a, 'POST', $base . '/accounts', ['code' => '2100', 'name' => 'Synthetic payable', 'class' => 'liability'], 201)['id'];
$late = $document('late', $customer, $sales, [[5000]]);
$opening = (int)$t->check('create opening', $a, 'POST', $base . '/accounts', ['code' => '3900', 'name' => 'Synthetic opening', 'class' => 'equity'], 201)['id'];
$rule = (int)$t->check('create rule', $a, 'POST', $base . '/tax-rules', ['code' => 'OP' . $tag, 'label' => 'Synthetic', 'inclusive' => false,
    'kind' => 'vat', 'rateBps' => 1000, 'validFrom' => '2026-01-01', 'sourceRef' => 'Synthetic rule', 'country' => 'BR'], 201)['id'];
$old = $document('old', $customer, $sales, [[7000, $rule]], 'invoice', '2026-11-10');
$t->check('recognize at the issue from now on', $a, 'PUT', $base . '/accruals/settings', ['startOn' => '2026-12-01',
    'receivableAccountId' => $receivable, 'payableAccountId' => $payable, 'openingAccountId' => $opening,
    'expectedVersion' => 0], 200);
$note($base, $late, 1000, $key('late'), 409, $error('accrual_not_posted'));
$apply($base, $credit['id'], $late, 1000, $key('late'), 409, $error('accrual_not_posted'));
$posted = $t->check('post what waits', $a, 'POST', $base . '/accruals/post', [], 200);
$t->record('credited documents wait with the reason', array_column($posted['failed'], 'reason', 'invoiceId')
    === [$open => 'invoice_has_credit_notes', $next => 'invoice_has_credit_notes'] && $posted['posted'] === 2, 'posted', $posted);
$apply($base, $credit['id'], $late, 2000, $key('bases'), 404, $error('payment_account_not_found'));
$mixed = $apply($base, $credit['id'], $late, 2000, $key('bases'), 201, null, $income);
$expect('a credit of a cash basis sale clears the receivable', [$income => -6000 - 5000 + 2000, $receivable => 3000 + 7700, $bank => 6000]);
$undo($base, $credit['id'], end($mixed['uses'])['id']);
$expect('and is given back', [$income => -11000, $receivable => 5000 + 7700, $bank => 6000]);
// An older document entered the opening balance with its total: its credit note takes it out of there.
$note($base, $old, 3300, $key('old'));
$expect('only the opening balance changes', [$income => -11000, $receivable => 5000 + 7700 - 3300, $opening => -7700 + 3300, $bank => 6000]);
$t->finish();
