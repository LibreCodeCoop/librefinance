<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Loans: schedule, payables, payments split in principal, interest and fees, early payments, undoing and the ledger balance.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(5));
$error = static fn(string $code): \Closure => static fn(array $v): bool => ($v['error'] ?? null) === $code;
$base = '/spaces/' . $t->check('create workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic loans ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$ids = array_map('intval', array_column($t->check('read accounts', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'id', 'code'));
$bank = $ids['1000'];
$account = static fn(string $code, string $class): int => (int)$t->check('create account ' . $code, $a, 'POST', $base . '/accounts',
    ['code' => $code, 'name' => 'Synthetic ' . $code, 'class' => $class], 201)['id'];
$debt = $account('2200', 'liability');
$interest = $account('5800', 'expense');
$fees = $account('5810', 'expense');
$equity = $account('3900', 'equity');
$category = (int)$t->check('create category', $a, 'POST', $base . '/categories', ['code' => 'interest' . $tag, 'name' => 'Synthetic interest',
    'kind' => 'expense', 'accountId' => $interest], 201)['id'];
$lender = (int)$t->check('create lender', $a, 'POST', $base . '/contacts', ['name' => 'Synthetic lender', 'kind' => 'supplier'], 201)['id'];
$expect = static function (string $label, array $expected) use ($t, $a, $base): void {
    $now = array_intersect_key(array_map('intval', array_column($t->check('read balances', $a, 'GET', $base . '/accounts', null, 200)['accounts'],
        'balance_minor', 'id')), $expected);
    ksort($now);
    ksort($expected);
    $t->record($label, $now === $expected, 'balances', ['expected' => $expected, 'actual' => $now]);
};
$matches = static function (string $label) use ($t, $a, $base): void {
    $v = $t->check('compare with the ledger', $a, 'GET', $base . '/loan-reconciliation', null, 200);
    $t->record($label . ': the balance is the ledger', $v['accounts'] !== [] && array_filter(array_column($v['accounts'], 'differenceMinor')) === [], 'accounts', $v);
};
$payables = static function () use ($t, $a, $base): array {
    $rows = $t->check('read payables', $a, 'GET', $base . '/obligations?status=open&kind=payable', null, 200);
    return array_map(static fn(array $r): array => [$r['due_on'], (int)$r['amount_minor']], $rows['obligations'] ?? $rows['items'] ?? []);
};
$new = static fn(string $name, array $data = [], int $status = 201, ?\Closure $test = null, string $who = 'lfmaintestA'): array => $t->check('record ' . $name, $who, 'POST',
    $base . '/loans', $data + ['name' => 'Synthetic ' . $name, 'method' => 'fixed', 'principalMinor' => 100000, 'monthlyRate' => '3', 'count' => 4,
        'releasedOn' => '2026-01-10', 'firstDueOn' => '2026-02-10', 'loanAccountId' => $debt, 'categoryId' => $category, 'feeMinor' => 500,
        'feeAccountId' => $fees, 'bankAccountId' => $bank, 'upfrontFeeMinor' => 1000, 'contactId' => $lender, 'operationKey' => 'loan-test:' . $tag . ':' . $name], $status, $test);
$serial = 0;
$pay = static function (array $loan, string $on, int $status = 201, ?\Closure $test = null, array $data = [], string $who = 'lfmaintestA') use ($t, $base, $bank, $tag, &$serial): array {
    $open = array_values(array_filter($loan['installments'], static fn(array $i): bool => $i['status'] === 'open'));
    return $t->check('pay on ' . $on, $who, 'POST', $base . '/loans/' . $loan['id'] . '/payments', $data + ['installmentId' => $open[0]['id'] ?? 1, 'bankAccountId' => $bank,
        'paidOn' => $on, 'operationKey' => 'loan-pay:' . $tag . ':' . ++$serial], $status, $test);
};
$early = static function (array $loan, array $data, int $status = 201, ?\Closure $test = null) use ($t, $a, $base, $bank, $tag, &$serial): array {
    return $t->check('pay early ' . json_encode($data), $a, 'POST', $base . '/loans/' . $loan['id'] . '/early-payments', $data + ['reduce' => 'installment',
        'bankAccountId' => $bank, 'operationKey' => 'loan-early:' . $tag . ':' . ++$serial], $status, $test);
};
$undo = static fn(array $loan, int $status = 200, ?\Closure $test = null, int $which = 0): array => $t->check('undo', $a, 'POST', $base . '/loans/' . $loan['id'] . '/events/'
    . array_values(array_filter($loan['events'], static fn(array $e): bool => $e['undoneOn'] === null))[$which]['id'] . '/undo', ['expectedRevision' => $loan['revision']], $status, $test);
$parts = static fn(array $loan, string $status = 'open'): array => array_values(array_map(static fn(array $i): array => [$i['number'], $i['dueOn'], $i['principalMinor'],
    $i['interestMinor'], $i['feeMinor'], $i['balanceMinor']], array_filter($loan['installments'], static fn(array $i): bool => $i['status'] === $status)));

$t->check('another user sees no loans', $b, 'GET', $base . '/loans', null, 404);
$new('foreign', [], 404, null, $b);
$t->check('grant operator access', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$new('rate', ['monthlyRate' => '3,5'], 422, $error('invalid_loan_rate'));
$new('count', ['count' => 0], 422, $error('invalid_loan'));
$new('dates', ['firstDueOn' => '2026-01-09'], 422, $error('invalid_loan'));
$new('account', ['loanAccountId' => $interest], 422, $error('loan_account_incompatible'));
$new('bank', ['bankAccountId' => $debt], 404, $error('bank_account_not_found'));
$plan = $t->check('see the schedule first', $b, 'GET', $base . '/loan-schedule?method=fixed&principalMinor=100000&monthlyRate=3&count=4&firstDueOn=2026-02-10&feeMinor=500', null, 200);
$t->record('four installments of 269.03 plus fees', array_column($plan['installments'], 'totalMinor') === [27403, 27403, 27403, 27402] && $plan['interestMinor'] === 7611, 'plan', $plan);
$loan = $new('fixed');
$t->record('a retry is the same loan', $new('fixed')['id'] === $loan['id'], 'loan', $loan);
$new('fixed', ['count' => 5], 409, $error('idempotency_conflict'));
$t->record('its schedule', $parts($loan) === [[1, '2026-02-10', 23903, 3000, 500, 76097], [2, '2026-03-10', 24620, 2283, 500, 51477],
    [3, '2026-04-10', 25359, 1544, 500, 26118], [4, '2026-05-10', 26118, 784, 500, 0]], 'schedule', $loan);
$expect('the money less the fee', [$bank => 99000, $debt => -100000, $fees => 1000, $interest => 0]);
$matches('after the release');
$open = $payables();
$t->record('one payable for each installment', $open === [['2026-02-10', 27403], ['2026-03-10', 27403], ['2026-04-10', 27403], ['2026-05-10', 27402]], 'payables', $open);
$obligation = $loan['installments'][0]['obligationId'];
$t->check('a payable of a loan is not settled by itself', $a, 'POST', $base . '/obligations/' . $obligation . '/settlements',
    ['amountMinor' => 27403, 'paidOn' => '2026-02-10', 'operationKey' => 'loan-direct:' . $tag], 409, $error('loan_payment_via_loan'));
$t->check('nor cancelled', $a, 'POST', $base . '/obligations/' . $obligation . '/cancel', [], 409, $error('loan_payment_via_loan'));
$t->check('nor created by hand', $a, 'POST', $base . '/obligations', ['kind' => 'payable', 'description' => 'x', 'reference' => 'LF-LOAN-1-1', 'amountMinor' => 1,
    'issuedOn' => '2026-01-01', 'dueOn' => '2026-01-01'], 422, $error('loan_reference_reserved'));

$pay($loan, '2026-03-10', 409, $error('loan_installment_not_next'), ['installmentId' => $loan['installments'][1]['id']]);
$pay($loan, '2026-01-09', 409, $error('loan_payment_out_of_order'));
$key = ['operationKey' => 'loan-pay-once:' . $tag];
$paid = $pay($loan, '2026-02-10', 201, null, $key, $b);
$t->record('a retry is the same payment', $pay($loan, '2026-02-10', 201, null, $key)['revision'] === $paid['revision'], 'revision', $paid['revision']);
$expect('principal, interest and fees apart', [$bank => 99000 - 27403, $debt => -76097, $fees => 1500, $interest => 3000]);
$matches('after a payment');
$journal = $paid['events'][0]['journalId'];
$t->check('its entry is not reversed by itself', $a, 'POST', $base . '/journals/' . $journal . '/reverse', [], 409);
$next = ['path' => $base . '/loans/' . $loan['id'] . '/payments', 'user' => $a, 'method' => 'POST'];
$body = ['installmentId' => $loan['installments'][1]['id'], 'bankAccountId' => $bank, 'paidOn' => '2026-03-10'];
$codes = array_column($t->parallel($next + ['data' => $body + ['operationKey' => 'loan-race-one:' . $tag]], $next + ['data' => $body + ['operationKey' => 'loan-race-two:' . $tag]]), 'code');
sort($codes);
$t->record('two payments at once pay one', $codes === [201, 409], 'codes', $codes);
$show = static fn(int $id): array => $t->check('read loan', $a, 'GET', $base . '/loans/' . $id, null, 200);
$now = $show($loan['id']);
$t->record('two were paid', count($parts($now, 'paid')) === 2 && $now['outstandingMinor'] === 51477, 'loan', $now);

// Early payment: only what is still open changes.
$t->check('an operator does not pay early', $b, 'POST', $base . '/loans/' . $loan['id'] . '/early-payments', ['principalMinor' => 1, 'reduce' => 'term',
    'bankAccountId' => $bank, 'paidOn' => '2026-03-10', 'operationKey' => 'loan-early-b:' . $tag], 403);
$early($now, ['principalMinor' => 51478, 'paidOn' => '2026-03-10'], 409, $error('early_payment_exceeds_balance'));
$early($now, ['principalMinor' => 100, 'paidOn' => '2026-04-11'], 409, $error('loan_installment_overdue'));
$smaller = $early($now, ['principalMinor' => 11477, 'interestMinor' => 100, 'paidOn' => '2026-03-20']);
// 400.00 at 3% in 2 installments: 209.04 (12.00 + 197.04) and 209.05 (6.09 + 202.96).
$t->record('smaller installments on the same dates', $parts($smaller) === [[3, '2026-04-10', 19704, 1200, 500, 20296], [4, '2026-05-10', 20296, 609, 500, 0]], 'schedule', $smaller);
$t->record('the paid ones did not change', $parts($smaller, 'paid') === $parts($now, 'paid'), 'paid', $smaller);
$matches('after an early payment');
$t->record('the payables follow', $payables() === [['2026-04-10', 21404], ['2026-05-10', 21405]], 'payables', $payables());
$undo($smaller, 409, $error('loan_event_not_newest'), 1);
$back = $undo($smaller);
$t->record('undoing brings the schedule back', $parts($back) === $parts($now), 'schedule', $back);
$t->record('and its payables', $payables() === [['2026-04-10', 27403], ['2026-05-10', 27402]], 'payables', $payables());
$matches('after undoing it');
$shorter = $early($back, ['principalMinor' => 30000, 'reduce' => 'term', 'paidOn' => '2026-03-20']);
$t->record('fewer installments', $parts($shorter) === [[3, '2026-04-10', 21477, 644, 500, 0]], 'schedule', $shorter);
$end = $pay($shorter, '2026-04-10');
$t->record('the loan ends', $end['status'] === 'settled' && $end['outstandingMinor'] === 0, 'loan', $end);
$pay($end, '2026-04-11', 409, $error('loan_closed'));
$expect('nothing is owed', [$debt => 0]);
$again = $undo($end);
$t->record('undoing a payment opens the installment', $again['status'] === 'active' && $parts($again) === $parts($shorter), 'loan', $again);
$matches('after undoing a payment');
$whole = $early($pay($again, '2026-04-10'), ['principalMinor' => 1, 'paidOn' => '2026-04-10'], 409, $error('loan_closed'));

// A loan that is already being paid, with constant amortization.
$t->check('its balance is in the ledger', $a, 'POST', $base . '/journals', ['debitId' => $equity, 'creditId' => $debt, 'amountMinor' => 100000, 'date' => '2026-01-31',
    'memo' => 'Synthetic opening', 'externalKey' => 'loan-opening:' . $tag], 201);
$sac = $new('constant', ['method' => 'constant', 'bankAccountId' => 0, 'upfrontFeeMinor' => 0, 'feeMinor' => 0, 'feeAccountId' => 0]);
$t->record('equal parts of the principal', array_column($sac['installments'], 'interestMinor') === [3000, 2250, 1500, 750]
    && array_unique(array_column($sac['installments'], 'principalMinor')) === [25000] && $sac['events'][0]['journalId'] === null, 'schedule', $sac);
$matches('with a loan in progress');
$year = $t->check('define a year', $a, 'POST', $base . '/fiscal-years', ['key' => 'fy-loan', 'label' => 'Synthetic', 'startsOn' => '2026-02-01', 'endsOn' => '2026-02-28'], 201)['year'];
$year = $t->check('define its period', $a, 'POST', $base . '/fiscal-years/' . $year['id'] . '/periods', ['key' => 'fy-loan-p', 'label' => 'Synthetic',
    'startsOn' => '2026-02-01', 'endsOn' => '2026-02-28', 'expectedRevision' => $year['revision']], 201)['year'];
$year = $t->check('prepare it', $a, 'POST', $base . '/fiscal-years/' . $year['id'] . '/prepare', ['expectedRevision' => $year['revision']], 200)['year'];
$t->check('close it', $a, 'POST', $base . '/fiscal-periods/' . $year['periods'][0]['id'] . '/close', ['expectedRevision' => $year['periods'][0]['revision'], 'reason' => 'Synthetic close'], 200);
$pay($sac, '2026-02-10', 409, $error('fiscal_period_closed'));
$t->record('nothing changed', $show($sac['id'])['revision'] === $sac['revision'], 'loan', $sac);
$gone = $undo($sac);
$t->record('a loan without payments can be removed', $gone['status'] === 'removed' && $gone['installments'] === [], 'loan', $gone);
$t->record('with its payables', $payables() === [], 'payables', $payables());
$audit = $t->check('consistency report', $a, 'GET', $base . '/audit-inconsistencies', null, 200);
$t->record('no finding', $audit['findings'] === [], 'findings', $audit['findings']);
$t->check('a category in use is kept', $a, 'DELETE', $base . '/categories/' . $category, null, 409);
$other = $t->check('create another workspace', $a, 'POST', '/spaces', ['name' => 'Synthetic loans b' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$t->check('a loan of another workspace is not found', $a, 'GET', '/spaces/' . $other['id'] . '/loans/' . $loan['id'], null, 404, $error('loan_not_found'));
$t->finish();
