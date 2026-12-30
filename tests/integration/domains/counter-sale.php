<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/*
 * Ledger proof of docs/studies/POINT-OF-SALE.md: a counter sale paid by card,
 * its fee and its deposit, using only the public REST API. The card terminal is
 * simulated here: no provider is called and no card data exists.
 */
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_invoicing';
$tag = bin2hex(random_bytes(5));
$day = '2026-12-10';
$space = $t->check('create workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic counter ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . (int)$space['id'];
$chart = array_column($t->check('read the chart', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'id', 'code');
$bank = (int)$chart['1000'];
$revenue = (int)$chart['4000'];
// A settlement account, so the sale is paid while the money is still with the provider.
$cards = (int)$t->check('create the card settlement account', $a, 'POST', $base . '/accounts',
    ['code' => '1050', 'name' => 'Card sales to receive', 'class' => 'asset', 'isBank' => true], 201)['id'];
$fees = (int)$t->check('create the fee account', $a, 'POST', $base . '/accounts',
    ['code' => '5050', 'name' => 'Card fees', 'class' => 'expense', 'isBank' => false], 201)['id'];
$contact = (int)$t->check('create the counter customer', $a, 'POST', $base . '/contacts',
    ['name' => 'Counter sales', 'kind' => 'customer'], 201)['id'];
$balances = static function () use ($t, $a, $base): array {
    $rows = $t->request($a, 'GET', $base . '/accounts')['body']['accounts'] ?? [];
    return array_map(static fn (mixed $v): int => abs((int)$v), array_column($rows, 'balance_minor', 'id'));
};

$sale = static fn (string $number): array => ['number' => $number, 'kind' => 'invoice', 'contactId' => $contact,
    'issueOn' => $day, 'dueOn' => $day, 'country' => 'BR',
    'lines' => [['description' => 'Coffee 500 g', 'quantity' => 2, 'unitPriceMinor' => 3990],
        ['description' => 'Filter', 'quantity' => 1, 'unitPriceMinor' => 2020]]];
$number = 'PDV-' . strtoupper($tag);
$id = (int)$t->checkModule('record the scanned items', $a, $app, 'POST', $base . '/invoices', $sale($number), 201)['id'];
$t->checkModule('a repeated sale is refused', $a, $app, 'POST', $base . '/invoices', $sale($number), 409);
$t->checkModule('confirm the sale', $a, $app, 'POST', $base . '/invoices/' . $id . '/issue', null, 200);
$t->record('nothing is posted before a payment is confirmed',
    array_sum($balances()) === 0, 'no balance');

$pay = $base . '/invoices/' . $id . '/cash-payments';
// The key is the identifier of the terminal order, so an answer read twice is one payment.
$approved = ['bankAccountId' => $cards, 'counterAccountId' => $revenue, 'amountMinor' => 10000, 'paidOn' => $day,
    'operationKey' => 'terminal:order:' . $tag];
$t->checkModule('someone outside the workspace records no payment', $b, $app, 'POST', $pay, $approved, 404);
$t->check('share as viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('a viewer records no payment', $b, $app, 'POST', $pay, $approved, 403);
$first = $t->checkModule('the approved payment settles the sale', $a, $app, 'POST', $pay, $approved, 201,
    static fn (array $v): bool => $v['replayed'] === false);
$t->checkModule('the same answer read again records nothing', $a, $app, 'POST', $pay, $approved, 201,
    static fn (array $v): bool => $v['replayed'] === true && (int)$v['journalId'] === (int)$first['journalId']);
$t->checkModule('the same order with another amount is refused', $a, $app, 'POST', $pay,
    array_replace($approved, ['amountMinor' => 9000]), 409);
$again = $t->requestModule($a, $app, 'POST', $pay, array_replace($approved, ['operationKey' => 'terminal:other:' . $tag]));
$t->record('a second order for a paid sale is refused', in_array($again['code'], [409, 422], true), 'HTTP ' . $again['code']);
$now = $balances();
$t->record('the gross amount waits with the provider', $now[$cards] === 10000 && $now[$revenue] === 10000 && $now[$bank] === 0, '100.00');

$post = static fn (int $debit, int $cents, string $what): array => ['debitId' => $debit, 'creditId' => $cards,
    'amountMinor' => $cents, 'date' => '2026-12-11', 'memo' => 'Synthetic ' . $what, 'externalKey' => 'terminal:' . $what . ':' . $tag];
$t->check('record the fee', $a, 'POST', $base . '/journals', $post($fees, 299, 'fee'), 201);
$t->check('record the net deposit', $a, 'POST', $base . '/journals', $post($bank, 9701, 'deposit'), 201);
$t->check('the deposit read again records nothing', $a, 'POST', $base . '/journals', $post($bank, 9701, 'deposit'), 201,
    static fn (array $v): bool => $v['replayed'] === true);
$end = $balances();
$t->record('gross = fee + net, and nothing is left with the provider',
    $end[$cards] === 0 && $end[$fees] === 299 && $end[$bank] === 9701 && $end[$revenue] === 10000, '100.00 = 2.99 + 97.01');
$t->finish();
