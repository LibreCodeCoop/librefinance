<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Printed payment receipts (#629): the content comes from the posted payment, a second print is a
 * copy, a reversed payment says so, printing changes no financial record, and access is checked.
 */
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_invoicing';
$tag = bin2hex(random_bytes(4));
$error = static fn(string $code): callable => static fn(array $v): bool => ($v['error'] ?? null) === $code;

$space = $t->check('create receipts workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic receipts ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . (int)$space['id'];
$other = $t->check('create another workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic other receipts ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$otherBase = '/spaces/' . (int)$other['id'];
$chart = [];
foreach ($t->check('read the chart', $a, 'GET', $base . '/accounts', null, 200)['accounts'] as $row) {
    $chart[$row['code']] = (int)$row['id'];
}
$savings = (int)$t->check('create a second own account', $a, 'POST', $base . '/accounts',
    ['code' => '1050', 'name' => 'Synthetic savings', 'class' => 'asset', 'isBank' => true], 201)['id'];
$contact = (int)$t->check('create the customer', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic customer', 'kind' => 'both', 'taxId' => '52998224725'], 201)['id'];
$t->check('create a receivable account', $a, 'POST', $base . '/accounts',
    ['code' => '1110', 'name' => 'Synthetic receivables', 'class' => 'asset', 'isBank' => false], 201);
$invoice = (int)$t->checkModule('create an invoice', $a, $app, 'POST', $base . '/invoices',
    ['number' => 'RCT-' . $tag, 'kind' => 'invoice', 'contactId' => $contact, 'issueOn' => '2026-11-20', 'dueOn' => '2026-12-20',
        'country' => 'BR', 'lines' => [['description' => 'Synthetic service', 'quantity' => 1, 'unitPriceMinor' => 123456, 'taxRuleId' => null]]], 201)['id'];
$t->checkModule('issue it', $a, $app, 'POST', $base . '/invoices/' . $invoice . '/issue', [], 200);
$paid = (int)$t->checkModule('receive a part of it', $a, $app, 'POST', $base . '/invoices/' . $invoice . '/cash-payments',
    ['bankAccountId' => $chart['1000'], 'counterAccountId' => $chart['4000'], 'amountMinor' => 23456, 'paidOn' => '2026-11-21',
        'operationKey' => 'receipt:invoice:' . $tag], 201)['journalId'];
$journal = static fn(string $name, int $debit, int $credit, int $minor): int => (int)$t->check($name, $a, 'POST', $base . '/journals',
    ['debitId' => $debit, 'creditId' => $credit, 'amountMinor' => $minor, 'date' => '2026-11-22', 'memo' => $name,
        'externalKey' => 'receipt:' . $tag . ':' . $minor], 201)['id'];
$expense = $journal('Synthetic expense', $chart['5000'], $chart['1000'], 700);
$transfer = $journal('Synthetic transfer', $savings, $chart['1000'], 300);

$balances = static fn(): string => json_encode([$t->request($a, 'GET', $base . '/accounts')['body']['accounts'],
    $t->request($a, 'GET', $base . '/journals')['body'], $t->request($a, 'GET', $base . '/invoices/' . $invoice)['body']]);
$before = $balances();

$url = $base . '/journals/' . $paid . '/receipt';
$t->check('the receipt repeats the recorded payment', $a, 'GET', $url, null, 200, static fn(array $v): bool =>
    $v['amountMinor'] === 23456 && $v['currency'] === 'BRL' && $v['direction'] === 'received' && $v['paidOn'] === '2026-11-21'
    && $v['partyName'] === 'Synthetic customer' && $v['documentNumber'] === 'RCT-' . strtoupper($tag)
    && $v['reversed'] === false && $v['prints'] === 0 && $v['issuer']['name'] === 'Synthetic receipts ' . $tag);
$t->check('the customer document is hidden by default', $a, 'GET', $url, null, 200, static fn(array $v): bool =>
    $v['partyDocument'] === null && !str_contains(json_encode($v), '52998224725')
    && $v['layout'] === ['paperMm' => 80, 'showLogo' => true, 'customerDocument' => 'hidden', 'footer' => null]);
$t->check('money that leaves is a payment made', $a, 'GET', $base . '/journals/' . $expense . '/receipt', null, 200,
    static fn(array $v): bool => $v['direction'] === 'paid' && $v['amountMinor'] === 700 && $v['partyName'] === null);
$t->check('a transfer between own accounts has no receipt', $a, 'GET', $base . '/journals/' . $transfer . '/receipt', null, 409, $error('receipt_not_payment'));

// Prints: the first is the original.
$t->check('first print', $a, 'POST', $url . '/prints', [], 201, static fn(array $v): bool => $v === ['printNo' => 1, 'copy' => false]);
$t->check('a reprint is a copy', $a, 'POST', $url . '/prints', [], 201, static fn(array $v): bool => $v === ['printNo' => 2, 'copy' => true]);
$race = $t->parallel(['user' => $a, 'method' => 'POST', 'path' => $url . '/prints', 'data' => []],
    ['user' => $a, 'method' => 'POST', 'path' => $url . '/prints', 'data' => []]);
$numbers = array_map(static fn(array $r): mixed => $r['body']['printNo'] ?? null, $race);
sort($numbers);
$t->record('simultaneous prints get different numbers', $numbers === [3, 4], json_encode($race));
$t->check('a transfer is not printed', $a, 'POST', $base . '/journals/' . $transfer . '/receipt/prints', [], 409, $error('receipt_not_payment'));
$t->record('printing changed no account, journal or invoice', $balances() === $before, 'unchanged');

// Reversal.
$t->check('reverse the expense', $a, 'POST', $base . '/journals/' . $expense . '/reverse', null, 200);
$t->check('the receipt of a reversed payment says so', $a, 'GET', $base . '/journals/' . $expense . '/receipt', null, 200,
    static fn(array $v): bool => $v['reversed'] === true && $v['amountMinor'] === 700);
$reversal = (int)$t->check('find the reversal', $a, 'GET', $base . '/journals', null, 200)['journals'][0]['id'];
$t->check('a reversal has no receipt of its own', $a, 'GET', $base . '/journals/' . $reversal . '/receipt', null, 409, $error('receipt_not_payment'));

// Settings.
$settings = ['paperMm' => 58, 'showLogo' => false, 'customerDocument' => 'short', 'footer' => ' Volte sempre '];
$t->check('save the layout', $a, 'PUT', $base . '/receipt-layout', $settings, 200,
    static fn(array $v): bool => $v === ['footer' => 'Volte sempre'] + $settings || $v == array_replace($settings, ['footer' => 'Volte sempre']));
$t->check('the short document shows only its end', $a, 'GET', $url, null, 200, static fn(array $v): bool =>
    $v['partyDocument'] === '***4725' && $v['layout']['paperMm'] === 58 && !str_contains(json_encode($v), '52998224725'));
$t->check('another paper width is refused', $a, 'PUT', $base . '/receipt-layout', ['paperMm' => 76] + $settings, 422, $error('invalid_receipt_layout'));
$t->check('the whole document is refused', $a, 'PUT', $base . '/receipt-layout', ['customerDocument' => 'full'] + $settings, 422, $error('invalid_receipt_layout'));

// Access.
foreach (['GET' => '', 'POST' => '/prints'] as $method => $suffix) {
    $t->check('an outsider gets no receipt (' . $method . ')', $b, $method, $url . $suffix, $method === 'GET' ? null : [], 404, $error('space_not_found'));
    $t->check('another workspace does not know the payment (' . $method . ')', $a, $method,
        $otherBase . '/journals/' . $paid . '/receipt' . $suffix, $method === 'GET' ? null : [], 404, $error('journal_not_found'));
}
$t->check('an outsider does not read the layout', $b, 'GET', $base . '/receipt-layout', null, 404, $error('space_not_found'));
$t->check('grant viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('who sees the payment can print it, as a copy', $b, 'POST', $url . '/prints', [], 201, static fn(array $v): bool => $v['copy'] === true);
$t->check('a viewer does not change the layout', $b, 'PUT', $base . '/receipt-layout', $settings, 403, $error('permission_denied'));
$t->finish();
