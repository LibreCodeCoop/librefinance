<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
// LF-CI-Shard: finance

/*
 * Proof of concept of docs/studies/CRM.md: a won opportunity of a CRM finds or
 * creates the customer and prepares a draft invoice, using only the public REST
 * API as the signed-in person. The CRM itself is simulated here.
 */
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_invoicing';
$tag = bin2hex(random_bytes(5));
$space = $t->check('create workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic CRM ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . (int)$space['id'];

/** What the CRM keeps: its own id, never a LibreFinance amount or status. */
$won = ['id' => 'OP-' . strtoupper($tag), 'customer' => 'Synthetic Buyer ' . $tag, 'taxId' => '11222333000181',
    'lines' => [['description' => 'Setup', 'quantity' => 1, 'unitPriceMinor' => 150000],
        ['description' => 'Training hour', 'quantity' => 3, 'unitPriceMinor' => 12050]]];

/** Customers with the tax ID, reading every page: the list search only looks at names. */
$customers = static function (string $user) use ($t, $base, $won): array {
    $found = [];
    $after = 0;
    do {
        $page = $t->request($user, 'GET', $base . '/contacts?afterId=' . $after)['body'] ?? [];
        foreach ($page['contacts'] ?? [] as $contact) {
            if (preg_replace('/[^0-9A-Z]/', '', strtoupper((string)$contact['tax_id'])) === $won['taxId']) {
                $found[] = (int)$contact['id'];
            }
        }
        $after = (int)($page['nextAfterId'] ?? 0);
    } while ($after > 0);
    return $found;
};
$draft = static fn (int $contactId): array => ['number' => $won['id'], 'kind' => 'invoice', 'contactId' => $contactId,
    'issueOn' => '2026-12-10', 'dueOn' => '2026-12-30', 'country' => 'BR', 'lines' => $won['lines']];

$t->record('no customer yet', $customers($a) === [], 'none');
$contact = $t->check('the won opportunity creates the customer', $a, 'POST', $base . '/contacts',
    ['name' => $won['customer'], 'kind' => 'customer', 'taxId' => '11.222.333/0001-81'], 201);
$contactId = (int)$contact['id'];
$t->record('a repeated request finds the same customer', $customers($a) === [$contactId], 'one');

$invoice = $t->checkModule('it prepares a draft invoice', $a, $app, 'POST', $base . '/invoices', $draft($contactId), 201);
$invoiceId = (int)$invoice['id'];
$t->checkModule('a repeated request creates no second invoice', $a, $app, 'POST', $base . '/invoices', $draft($contactId), 409);
$isDraft = static fn (array $v): bool => count($v['invoices'] ?? []) === 1
    && (int)$v['invoices'][0]['id'] === $invoiceId && $v['invoices'][0]['status'] === 'draft';
$t->checkModule('one draft with the reference of the opportunity', $a, $app, 'GET', $base . '/invoices', null, 200, $isDraft);
$t->checkModule('the total is exact', $a, $app, 'GET', $base . '/invoices/' . $invoiceId, null, 200,
    static fn (array $v): bool => (int)($v['invoice']['total_minor'] ?? $v['invoice']['totalMinor'] ?? 0) === 186150);
$t->check('a draft posts nothing in the ledger', $a, 'GET', $base . '/journals', null, 200,
    static fn (array $v): bool => ($v['journals'] ?? null) === []);

$t->checkModule('someone outside the workspace prepares nothing', $b, $app, 'POST', $base . '/invoices',
    array_replace($draft($contactId), ['number' => $won['id'] . 'B']), 404);
$t->checkModule('someone outside the workspace sees no financial status', $b, $app, 'GET', $base . '/invoices/' . $invoiceId, null, 404);
$t->check('share as viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('a viewer prepares nothing', $b, $app, 'POST', $base . '/invoices',
    array_replace($draft($contactId), ['number' => $won['id'] . 'V']), 403);
$t->check('share as operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->checkModule('an operator prepares a draft', $b, $app, 'POST', $base . '/invoices',
    array_replace($draft($contactId), ['number' => $won['id'] . 'O']), 201);
$t->check('an operator does not create customers', $b, 'POST', $base . '/contacts',
    ['name' => 'Refused', 'kind' => 'customer'], 403);
$t->checkModule('an operator does not issue the invoice', $b, $app, 'POST', $base . '/invoices/' . $invoiceId . '/issue', null, 403);
$t->checkModule('a manager reviews and issues it', $a, $app, 'POST', $base . '/invoices/' . $invoiceId . '/issue', null, 200,
    static fn (array $v): bool => ($v['status'] ?? null) === 'issued');
$t->checkModule('after the issue a repeated request still creates nothing', $a, $app, 'POST', $base . '/invoices',
    $draft($contactId), 409);
$t->finish();
