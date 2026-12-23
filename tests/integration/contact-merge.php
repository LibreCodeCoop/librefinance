<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(6));
$space = $t->check('create isolated contact merge workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic contact merge ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . $space['id'];
$name = 'Synthetic duplicate ' . $tag;
$kept = $t->check('kept contact, a vendor with an e-mail', $a, 'POST', $base . '/contacts',
    ['name' => $name, 'kind' => 'vendor', 'email' => 'kept-' . $tag . '@example.invalid'], 201);
$customerData = ['name' => $name, 'kind' => 'customer', 'email' => 'other-' . $tag . '@example.invalid', 'taxId' => '00000000191'];
$keptData = ['name' => $name, 'kind' => 'vendor', 'email' => 'kept-' . $tag . '@example.invalid'];
$customer = $t->check('duplicate as a customer with a tax id and an address', $a, 'POST', $base . '/contacts',
    [...$customerData,
        'profile' => ['phone' => '+55 21 0000-0000', 'billingAddress' => ['line1' => 'Rua Exemplo, 10', 'city' => 'Niterói']]], 201);
$archived = $t->check('archived duplicate', $a, 'POST', $base . '/contacts', ['name' => $name, 'kind' => 'vendor'], 201);
$keptId = (int)$kept['id'];
$dupIds = [(int)$customer['id'], (int)$archived['id']];

$field = $t->check('a contact custom field', $a, 'POST', $base . '/custom-fields/contact',
    ['key' => 'merge_note', 'label' => 'Note', 'type' => 'text'], 201);
$t->check('only the customer duplicate has a value', $a, 'PUT', $base . '/contacts/' . $customer['id'],
    [...$customerData, 'customFields' => [(string)$field['id'] => 'from duplicate']], 200);
$t->check('both linked to the same account', $a, 'PUT', $base . '/contacts/' . $customer['id'],
    [...$customerData, 'userId' => $b], 200);
$t->check('the kept one too', $a, 'PUT', $base . '/contacts/' . $keptId,
    [...$keptData, 'userId' => $b], 200);

$invoiceApp = 'librefinance_invoicing';
$invoice = $t->checkModule('invoice of the customer duplicate', $a, $invoiceApp, 'POST', $base . '/invoices',
    ['number' => 'MERGE-' . strtoupper($tag), 'kind' => 'invoice', 'contactId' => (int)$customer['id'],
        'issueOn' => '2026-11-20', 'dueOn' => '2026-12-20', 'country' => 'BR',
        'lines' => [['description' => 'Synthetic service', 'quantity' => 1, 'unitPriceMinor' => 10000]]], 201);
$titleApp = 'librefinance_obligations';
$title = $t->checkModule('payable of the archived duplicate', $a, $titleApp, 'POST', $base . '/obligations', [
    'kind' => 'payable', 'description' => 'Synthetic rent ' . $tag, 'amountMinor' => 12345,
    'issuedOn' => '2026-11-20', 'dueOn' => '2026-12-20', 'reference' => 'MERGE-' . $tag,
    'contactId' => (int)$archived['id']], 201);
$t->check('archive that duplicate after its payable', $a, 'PUT', $base . '/contacts/' . $archived['id'],
    ['name' => $name, 'kind' => 'vendor', 'active' => false], 200);

$merge = $base . '/contacts/' . $keptId . '/merge';
$t->check('nothing to merge is refused', $a, 'POST', $merge, ['contactIds' => [$keptId]], 422,
    static fn(array $v): bool => $v['error'] === 'invalid_contact_merge');
$t->check('an unknown contact is refused', $a, 'POST', $merge, ['contactIds' => [$dupIds[0], 999999999]], 404);
$t->check('another workspace cannot merge them', $b, 'POST', $merge, ['contactIds' => $dupIds], 404);

$lonely = $t->check('a contact of another account', $a, 'POST', $base . '/contacts', ['name' => $name, 'kind' => 'vendor'], 201);
$t->check('linked to someone else', $a, 'PUT', $base . '/contacts/' . $lonely['id'],
    ['name' => $name, 'kind' => 'vendor', 'userId' => $a], 200);
$t->check('two people are never merged', $a, 'POST', $merge, ['contactIds' => [(int)$lonely['id']]], 422,
    static fn(array $v): bool => $v['error'] === 'contact_merge_account_conflict');
$t->check('the refused merge changed nothing', $a, 'GET', $base . '/contacts?search=' . rawurlencode($name) . '&status=all', null, 200,
    static fn(array $v): bool => count($v['contacts']) === 4);

$t->check('merge the duplicates', $a, 'POST', $merge, ['contactIds' => $dupIds], 200,
    static fn(array $v): bool => $v['mergedIds'] === $dupIds && $v['contact']['id'] === $keptId
        && $v['contact']['kind'] === 'both' && $v['contact']['active'] === true
        && $v['contact']['email'] === 'kept-' . $tag . '@example.invalid'
        && $v['contact']['tax_id'] === '00000000191' && $v['contact']['profile']['phone'] === '+55 21 0000-0000'
        && $v['contact']['profile']['billingAddress']['city'] === 'Niterói'
        && $v['contact']['custom_fields'] === [(string)$field['id'] => 'from duplicate']);
$t->check('only the kept contact and the other person are left', $a, 'GET',
    $base . '/contacts?search=' . rawurlencode($name) . '&status=all', null, 200,
    static fn(array $v): bool => array_column($v['contacts'], 'id') === [$keptId, (int)$lonely['id']]);
$t->checkModule('the invoice now names the kept contact', $a, $invoiceApp, 'GET', $base . '/invoices/' . $invoice['id'], null, 200,
    static fn(array $v): bool => (int)(($v['invoice'] ?? $v)['contact_id']) === $keptId);
$t->checkModule('the payable too', $a, $titleApp, 'GET', $base . '/obligations/' . $title['id'], null, 200,
    static fn(array $v): bool => (int)(($v['obligation'] ?? $v)['contact_id']) === $keptId);
$t->check('one portal access for the account', $a, 'GET', $base . '/portal-grants', null, 200,
    static fn(array $v): bool => array_values(array_column(array_filter($v['grants'],
        static fn(array $g): bool => $g['uid'] === $b), 'contactId')) === [$keptId]);
$t->check('a merged contact is gone', $a, 'POST', $base . '/contacts/' . $dupIds[0] . '/merge',
    ['contactIds' => [$keptId]], 404);
$t->finish();
