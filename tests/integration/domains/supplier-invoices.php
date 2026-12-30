<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Invoices from suppliers: imported once, original kept, cancellation flagged, and only a person creates the draft.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = strtoupper(bin2hex(random_bytes(4)));
$error = static fn(string $code): callable => static fn(array $v): bool => $v === ['error' => $code];
$space = static fn(string $label, string $currency = 'BRL'): string => '/spaces/' . (int)$t->check('create space ' . $label, $a, 'POST', '/spaces',
    ['name' => 'Received ' . $label . ' ' . $tag, 'kind' => 'organization', 'currency' => $currency], 201)['id'];
$base = $space('one');
$other = $space('two');
$dollars = $space('dollars', 'USD');
$call = static fn(string $name, string $method, string $path, ?array $data, int $status = 200, ?callable $check = null, string $user = 'lfmaintestA'): array =>
    $t->check($name . ' -> ' . $status, $user, $method, $path, $data, $status, $check);
$fixture = static fn(string $name): string => (string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/supplier-invoices/' . $name . '.xml');
$invoice = $fixture('invoice');
$cancellation = $fixture('cancellation');
$upload = static function (string $name, string $bytes, int $status, ?callable $check = null, string $user = 'lfmaintestA', ?string $where = null) use ($t, $base): array {
    $boundary = 'lf' . bin2hex(random_bytes(8));
    $answer = $t->requestWithContentType($user, 'POST', ($where ?? $base) . '/supplier-invoices',
        "--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"x.xml\"\r\nContent-Type: text/xml\r\n\r\n$bytes\r\n--$boundary--\r\n", 'multipart/form-data; boundary=' . $boundary);
    $data = $answer['body'];
    $t->record($name . ' -> ' . $status, $answer['code'] === $status && ($check === null || $check($data)), 'HTTP ' . $answer['code'] . ' ' . substr((string)json_encode($data), 0, 300));
    return $data;
};
$ledger = static fn(): array => [$call('journals', 'GET', $base . '/journals', null), $call('obligations', 'GET', $base . '/obligations', null)];
$untouched = $ledger();

// Untrusted files.
$upload('not XML', 'hello', 422, $error('supplier_invoice_format'));
$upload('an external entity', str_replace('<nfeProc', '<!DOCTYPE nfeProc [<!ENTITY x SYSTEM "file:///etc/passwd">]><nfeProc', $invoice), 422, $error('supplier_invoice_format'));
$upload('too large', $invoice . str_repeat(' ', 2097152), 422, $error('supplier_invoice_too_large'));
$upload('denied', str_replace('<cStat>100<', '<cStat>302<', $invoice), 422, $error('supplier_invoice_not_authorized'));
$call('without a file', 'POST', $base . '/supplier-invoices', [], 422, $error('file_required'));
$upload('a workspace in dollars', $invoice, 422, $error('supplier_invoice_currency'), $a, $dollars);
$upload('cancellation of an unknown invoice', $cancellation, 404, $error('supplier_invoice_not_found'));

// Imported once.
$first = $upload('import', $invoice, 200, static fn(array $v): bool => $v['result'] === 'imported' && $v['supplierInvoice']['totalMinor'] === 29050 && $v['supplierInvoice']['number'] === 123
    && $v['supplierInvoice']['contactId'] === null && $v['supplierInvoice']['forThisWorkspace'] === null && $v['supplierInvoice']['invoiceId'] === null && count($v['supplierInvoice']['lines']) === 4);
$id = $first['supplierInvoice']['id'];
$path = $base . '/supplier-invoices/' . $id;
$upload('import again', $invoice, 200, static fn(array $v): bool => $v['result'] === 'existing' && $v['supplierInvoice']['id'] === $id);
$upload('import a changed copy', str_replace('Synthetic cable', 'Another cable', $invoice), 200, static fn(array $v): bool => $v['result'] === 'existing' && $v['supplierInvoice']['items'][1]['description'] === 'Synthetic cable');
$list = static fn(int $count): callable => static fn(array $v): bool => count($v['supplierInvoices']) === $count && $v['nextBeforeId'] === null;
$call('one invoice', 'GET', $base . '/supplier-invoices', null, 200, $list(1));
$raw = $t->requestImage($a, $path . '/original');
$t->record('the original is kept byte by byte', $raw['code'] === 200 && $raw['body'] === $invoice, 'HTTP ' . $raw['code'] . ', ' . strlen($raw['body']) . ' bytes');
$t->record('importing creates no entry and no payable', $ledger() === $untouched, 'same journals and obligations');
$call('and no bill', 'GET', $base . '/invoices', null, 200, static fn(array $v): bool => $v['invoices'] === []);

// The supplier and the buyer are recognized.
$supplier = (int)$call('create the supplier', 'POST', $base . '/contacts', ['name' => 'Paper supplier', 'kind' => 'vendor', 'taxId' => '98.765.432/0001-98'], 201)['id'];
$call('the supplier is suggested', 'GET', $path, null, 200, static fn(array $v): bool => $v['contactId'] === $supplier);
$call('a company of the workspace', 'POST', $base . '/companies', ['legalName' => 'Synthetic company', 'country' => 'BR', 'taxId' => '99999999000191'], 201);
$call('the buyer is recognized', 'GET', $path, null, 200, static fn(array $v): bool => $v['forThisWorkspace'] === true);
$foreign = (int)$call('contact elsewhere', 'POST', $other . '/contacts', ['name' => 'Elsewhere', 'kind' => 'vendor'], 201)['id'];

// Only a person creates the draft, once.
$ask = ['contactId' => $supplier, 'number' => 'NF-123-' . $tag, 'dueOn' => '2027-01-10'];
$bill = static fn(string $name, array $more, int $status = 201, ?callable $check = null, string $user = 'lfmaintestA'): array => $call($name, 'POST', $path . '/bill', $more + $ask, $status, $check, $user);
$bill('without a supplier', ['contactId' => 0], 404, $error('contact_not_found'));
$bill('a supplier of another workspace', ['contactId' => $foreign], 404, $error('contact_not_found'));
$bill('an impossible day', ['dueOn' => '2027-02-30'], 422);
$request = static fn(string $number): array => ['user' => $a, 'method' => 'POST', 'path' => $path . '/bill', 'data' => ['number' => $number] + $ask];
$codes = array_column($t->parallel($request('P1-' . $tag), $request('P2-' . $tag)), 'code');
$t->record('two people ask at once: one draft at most', count(array_filter($codes, static fn(int $code): bool => $code === 201)) <= 1, (string)json_encode($codes));
if (!in_array(201, $codes, true)) {
    $bill('ask again', []);
}
$billed = $call('it has a draft', 'GET', $path, null, 200, static fn(array $v): bool => $v['invoiceStatus'] === 'draft');
$draft = $call('the draft holds the whole total', 'GET', $base . '/invoices/' . $billed['invoiceId'], null, 200, static fn(array $v): bool =>
    (int)($v['invoice'] ?? $v)['total_minor'] === 29050 && ($v['invoice'] ?? $v)['kind'] === 'bill' && ($v['invoice'] ?? $v)['issue_on'] === '2026-12-10');
$call('one bill', 'GET', $base . '/invoices', null, 200, static fn(array $v): bool => count($v['invoices']) === 1);
$bill('a second draft', ['number' => 'AGAIN-' . $tag], 409, $error('supplier_invoice_billed'));
$t->record('a draft creates no entry and no payable', $ledger() === $untouched, 'same journals and obligations');
$call('remove the draft', 'DELETE', $base . '/invoices/' . $billed['invoiceId'] . '?expectedVersion=' . (int)($draft['invoice'] ?? $draft)['version'], null);
$bill('then another is possible', ['number' => 'AGAIN-' . $tag], 201, static fn(array $v): bool => $v['invoiceNumber'] === 'AGAIN-' . $tag);

// Cancelled by the supplier.
$upload('cancellation', $cancellation, 200, static fn(array $v): bool => $v['result'] === 'cancelled' && $v['supplierInvoice']['cancelled'] === true && $v['supplierInvoice']['invoiceStatus'] === 'draft');
$upload('cancellation again', $cancellation, 200, static fn(array $v): bool => $v['supplierInvoice']['cancelled'] === true);
$upload('importing it again does not hide the cancellation', $invoice, 200, static fn(array $v): bool => $v['result'] === 'existing' && $v['supplierInvoice']['cancelled'] === true);
$call('the list flags it', 'GET', $base . '/supplier-invoices', null, 200, static fn(array $v): bool => $v['supplierInvoices'][0]['cancelled'] === true);
$bill('no bill from a cancelled invoice', [], 409, $error('supplier_invoice_cancelled'));

// Roles and other workspaces.
$t->check('add a viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$call('a viewer reads', 'GET', $path, null, 200, null, $b);
$upload('a viewer does not import', $invoice, 403, $error('permission_denied'), $b);
$bill('a viewer does not bill', [], 403, $error('permission_denied'), $b);
$t->check('remove the viewer', $a, 'DELETE', $base . '/members/' . $b, null, 200);
foreach ([[$b, $base, 'space_not_found'], [$a, $other, 'supplier_invoice_not_found']] as [$user, $where, $code]) {
    foreach (['', '/original'] as $sub) {
        $call('outside: read ' . $sub, 'GET', $where . '/supplier-invoices/' . $id . $sub, null, 404, $error($code), $user);
    }
    $call('outside: bill', 'POST', $where . '/supplier-invoices/' . $id . '/bill', $ask, 404, $error($code), $user);
}
$call('outsider: list', 'GET', $base . '/supplier-invoices', null, 404, $error('space_not_found'), $b);
$upload('outsider: import', $invoice, 404, $error('space_not_found'), $b);
$call('another workspace lists none', 'GET', $other . '/supplier-invoices', null, 200, $list(0));
$upload('another workspace imports its own copy', $invoice, 200, static fn(array $v): bool => $v['result'] === 'imported' && $v['supplierInvoice']['cancelled'] === false, $a, $other);
$call('turn invoicing off', 'PUT', $base . '/modules/librefinance_invoicing', ['enabled' => false]);
$call('received invoices go with it', 'GET', $path, null, 403, $error('module_disabled'));
$t->finish();
