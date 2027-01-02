<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Advances and overpayments: never a result before they are applied, limits, both accounting bases and reversals.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$inv = 'librefinance_invoicing';
$tag = bin2hex(random_bytes(5));
$error = static fn(string $code): \Closure => static fn(array $v): bool => ($v['error'] ?? null) === $code;
$serial = 0;
$key = static function (string $name) use ($tag, &$serial): string {
    return 'advance:' . $tag . ':' . $name . ':' . ++$serial;
};
/** A workspace with its accounts, a customer and helpers bound to it. */
$workspace = static function (string $name) use ($t, $a, $inv, $tag): array {
    $space = $t->check('create workspace ' . $name, $a, 'POST', '/spaces',
        ['name' => 'Synthetic advances ' . $name . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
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
$advance = static fn(string $base, array $data, string $k, int $status = 201, ?\Closure $test = null): array
    => $t->checkModule('advance ' . $k, $a, $inv, 'POST', $base . '/advances', $data + ['receivedOn' => '2026-12-01',
        'description' => 'Synthetic advance', 'operationKey' => $k], $status, $test);
$apply = static fn(string $base, int $credit, int $invoice, int $amount, string $k, int $status = 201, ?\Closure $test = null, int $counter = 0): array
    => $t->checkModule('apply ' . $k, $a, $inv, 'POST', $base . '/credits/' . $credit . '/applications',
        ['invoiceId' => $invoice, 'amountMinor' => $amount, 'usedOn' => '2026-12-12', 'operationKey' => $k, 'counterAccountId' => $counter], $status, $test);
$undo = static fn(string $base, int $credit, int $use, int $status = 200, ?\Closure $test = null): array
    => $t->checkModule('undo use ' . $use, $a, $inv, 'POST', $base . '/credits/' . $credit . '/uses/' . $use . '/reverse',
        ['reason' => 'Synthetic mistake'], $status, $test);
$refund = static fn(string $base, int $credit, int $bank, int $amount, string $k, int $status = 201, ?\Closure $test = null): array
    => $t->checkModule('refund ' . $k, $a, $inv, 'POST', $base . '/credits/' . $credit . '/refunds',
        ['bankAccountId' => $bank, 'amountMinor' => $amount, 'paidOn' => '2026-12-13', 'operationKey' => $k], $status, $test);
$codes = static function (array $pair): array {
    $found = array_column($pair, 'code');
    sort($found);
    return $found;
};

foreach (['cash', 'accrual'] as $basis) {
    [$base, $ids, $contact, $category, $document, $expect, $show, $state, $clean] = $workspace($basis);
    [$bank, $income, $expense] = [$ids['1000'], $ids['4000'], $ids['5000']];
    $account = static fn(string $code, string $class): int => (int)$t->check('create account ' . $code, $a, 'POST',
        $base . '/accounts', ['code' => $code, 'name' => 'Synthetic ' . $code, 'class' => $class], 201)['id'];
    $received = $account('2300', 'liability');
    $prepaid = $account('1300', 'asset');
    $sales = $category('sales', 'income', $income);
    $costs = $category('costs', 'expense', $expense);
    $customer = $contact('customer');
    $stranger = $contact('stranger');
    $accrual = $basis === 'accrual';
    $counter = $accrual ? 0 : $income;
    if ($accrual) {
        $receivable = $account('1200', 'asset');
        $payable = $account('2100', 'liability');
        $t->check('recognize at the issue', $a, 'PUT', $base . '/accruals/settings', ['startOn' => '2026-12-01',
            'receivableAccountId' => $receivable, 'payableAccountId' => $payable, 'expectedVersion' => 0], 200);
    }
    /** The receivable and the revenue of the documents issued so far exist only on the accrual basis. */
    $ledger = static function (string $label, int $atBank, int $held, int $revenue, int $open) use ($expect, $accrual, $bank, $received,
        $income, &$receivable): void {
        $expect($label, [$bank => $atBank, $received => -$held, $income => -$revenue] + ($accrual ? [$receivable => $open] : []));
    };
    $data = ['kind' => 'invoice', 'contactId' => $customer, 'bankAccountId' => $bank, 'holdingAccountId' => $received, 'amountMinor' => 10000];

    $t->checkModule('another user cannot record an advance', $b, $inv, 'POST', $base . '/advances',
        $data + ['receivedOn' => '2026-12-01', 'description' => 'x', 'operationKey' => $key('foreign')], 404);
    $t->checkModule('another user sees no credits', $b, $inv, 'GET', $base . '/credits', null, 404);
    $t->check('grant viewer access', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
    $t->checkModule('a viewer cannot record an advance', $b, $inv, 'POST', $base . '/advances',
        $data + ['receivedOn' => '2026-12-01', 'description' => 'x', 'operationKey' => $key('viewer')], 403);
    $advance($base, ['holdingAccountId' => $income] + $data, $key('revenue'), 422, $error('advance_account_incompatible'));
    $advance($base, ['holdingAccountId' => $prepaid] + $data, $key('asset'), 422, $error('advance_account_incompatible'));
    $advance($base, ['contactId' => 999999999] + $data, $key('contact'), 404, $error('contact_not_found'));
    $advance($base, ['amountMinor' => 0] + $data, $key('zero'), 422, $error('invalid_amount'));

    $k = $key('first');
    $first = $advance($base, $data, $k);
    $advance($base, $data, $k, 201, static fn(array $v): bool => $v['replayed'] === true && $v['id'] === $first['id']);
    $advance($base, ['amountMinor' => 1] + $data, $k, 409, $error('idempotency_conflict'));
    $t->record('all of it is available', $first['availableMinor'] === 10000 && $first['invoiceId'] === null
        && $first['number'] === 'AD-' . $first['id'], 'credit', $first);
    $ledger('the money is a liability, not revenue', 10000, 10000, 0, 0);
    $t->record('nor revenue on the cash basis', $cashOf($base) === [0, 0], 'cash', $cashOf($base));
    $t->check('its journal is not reversed by itself', $a, 'POST', $base . '/journals/' . $first['journalId'] . '/reverse', [], 409, $error('journal_claimed'));

    // One advance settles more than one document.
    $one = $document('one', $customer, $sales, [[3000]]);
    $two = $document('two', $customer, $sales, [[4500]]);
    $foreign = $document('foreign', $stranger, $sales, [[500]]);
    // A document of the same amount, so only the claim of the movement can refuse it.
    $same = $document('same', $customer, $sales, [[10000]]);
    $t->checkModule('the movement cannot pay a document again', $a, $inv, 'POST', $base . '/invoices/' . $same . '/allocations',
        ['bankAccountId' => $bank, 'journalId' => $first['journalId'], 'amountMinor' => 10000], 409, $error('journal_already_claimed'));
    $t->checkModule('cancel that document', $a, $inv, 'POST', $base . '/invoices/' . $same . '/cancel', ['reason' => 'Synthetic',
        'expectedVersion' => $t->checkModule('read that document', $a, $inv, 'GET', $base . '/invoices/' . $same, null, 200)['invoice']['version']], 200);
    $apply($base, $first['id'], $foreign, 500, $key('contact'), 422, $error('credit_document_mismatch'), $counter);
    $apply($base, $first['id'], $one, 3001, $key('open'), 409, $error('credit_exceeds_open_amount'), $counter);
    if (!$accrual) {
        $apply($base, $first['id'], $one, 3000, $key('account'), 404, $error('payment_account_not_found'));
    }
    $used = $apply($base, $first['id'], $one, 3000, $key('one'), 201, null, $counter);
    $apply($base, $first['id'], $two, 1500, $key('two'), 201, null, $counter);
    $apply($base, $first['id'], $two, 1000, $key('two'), 201, static fn(array $v): bool => $v['availableMinor'] === 4500, $counter);
    $state('the first sale is settled', $one, 'paid', 3000, 0);
    $state('the second in part', $two, 'partially_paid', 2500, 2000);
    $ledger('what was applied left the liability', 10000, 4500, $accrual ? 8000 : 5500, 2500);
    $t->record('and is revenue on the cash basis on that day', $cashOf($base) === [5500, 0], 'cash', $cashOf($base));
    $undo($base, $first['id'], $used['uses'][0]['id'], 200, static fn(array $v): bool => $v['availableMinor'] === 7500);
    $undo($base, $first['id'], $used['uses'][0]['id'], 200, static fn(array $v): bool => $v['replayed'] === true && $v['availableMinor'] === 7500);
    $state('the first sale is open again', $one, 'issued', 0, 3000);
    $ledger('the liability is back', 10000, 7500, $accrual ? 8000 : 2500, 5500);
    $t->record('and the revenue is taken back', $cashOf($base) === [2500, 0], 'cash', $cashOf($base));
    $t->checkModule('voiding a used advance', $a, $inv, 'POST', $base . '/credits/' . $first['id'] . '/void', ['reason' => 'x'], 409, $error('credit_in_use'));

    // Two simultaneous applications of 5000 do not fit in 7500.
    $big = $document('big', $customer, $sales, [[20000]]);
    $body = static fn(string $k): array => ['user' => $a, 'method' => 'POST', 'path' => $base . '/credits/' . $first['id'] . '/applications',
        'data' => ['invoiceId' => $big, 'amountMinor' => 5000, 'usedOn' => '2026-12-12', 'operationKey' => $k, 'counterAccountId' => $counter]];
    $both = $codes($t->parallel($body($key('race')), $body($key('race'))));
    $t->record('two simultaneous applications never exceed the credit', $both === [201, 409], 'codes', $both);
    $ledger('only one was posted', 10000, 2500, $accrual ? 28000 : 7500, 20500);
    $refund($base, $first['id'], $bank, 2500, $key('refund'), 201, static fn(array $v): bool => $v['availableMinor'] === 0);
    $ledger('the rest was given back without touching the revenue', 7500, 0, $accrual ? 28000 : 7500, 20500);
    $t->record('nor on the cash basis', $cashOf($base) === [7500, 0], 'cash', $cashOf($base));

    // More money than the document: one bank movement, the document is settled and the rest is credit.
    $over = $document('over', $customer, $sales, [[1000]]);
    $advance($base, ['invoiceId' => $over, 'receivedOn' => '2026-12-01'] + $data, $key('early'), 422, $error('credit_before_document'));
    $extra = $advance($base, ['invoiceId' => $over, 'counterAccountId' => $counter, 'amountMinor' => 1200, 'receivedOn' => '2026-12-05'] + $data, $key('over'));
    $t->record('the rest is available', $extra['availableMinor'] === 200 && $extra['uses'][0]['amountMinor'] === 1000, 'credit', $extra);
    $state('the overpaid sale is settled once', $over, 'paid', 1000, 0);
    $ledger('the bank has all of it', 8700, 200, $accrual ? 29000 : 8500, 20500);
    $advance($base, ['invoiceId' => $over, 'counterAccountId' => $counter, 'receivedOn' => '2026-12-05'] + $data, $key('over'), 409, $error('credit_exceeds_open_amount'));

    // Supplier.
    $paid = $advance($base, ['kind' => 'bill', 'holdingAccountId' => $prepaid, 'amountMinor' => 5000] + $data, $key('bill'));
    $expect('money paid in advance is an asset, not a cost', [$prepaid => 5000, $expense => 0, $bank => 3700]);
    $bill = $document('bill', $customer, $costs, [[4000]], 'bill');
    $apply($base, $paid['id'], $one, 100, $key('direction'), 422, $error('credit_document_mismatch'), $counter);
    $apply($base, $paid['id'], $bill, 4000, $key('bill'), 201, null, $accrual ? 0 : $expense);
    $expect('and becomes a cost with its bill', [$prepaid => 1000, $expense => 4000, $bank => 3700]);
    $t->record('on the cash basis too', $cashOf($base) === [8500, 4000], 'cash', $cashOf($base));
    $mistake = $advance($base, ['amountMinor' => 700] + $data, $key('mistake'));
    $t->checkModule('void an advance recorded by mistake', $a, $inv, 'POST', $base . '/credits/' . $mistake['id'] . '/void', ['reason' => 'Synthetic'], 200,
        static fn(array $v): bool => $v['status'] === 'void' && $v['availableMinor'] === 0);
    $expect('the bank is as before', [$bank => 3700, $received => -200]);

    $list = $t->checkModule('credits of the customer', $a, $inv, 'GET', $base . '/credits?contactId=' . $customer . '&available=1', null, 200);
    $t->record('only what is available', array_column($list['credits'], 'id') === [$paid['id'], $extra['id']] && $list['nextBeforeId'] === null, 'list', $list);
    $t->checkModule('a viewer reads them', $b, $inv, 'GET', $base . '/credits?contactId=' . $stranger, null, 200,
        static fn(array $v): bool => $v['credits'] === []);
    $clean('no finding on the ' . $basis . ' basis');
}
$t->finish();
