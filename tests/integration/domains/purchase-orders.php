<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Purchase orders: approval, partial receipts and bills, and nothing in the ledger until a bill is issued.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = strtoupper(bin2hex(random_bytes(4)));
$error = static fn(string $code): callable => static fn(array $v): bool => $v === ['error' => $code];
$space = static fn(string $label): string => '/spaces/' . (int)$t->check('create space ' . $label, $a, 'POST', '/spaces',
    ['name' => 'Purchases ' . $label . ' ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = $space('one');
$other = $space('two');
$contact = static fn(string $where, string $name): int => (int)$t->check('contact ' . $name, $a, 'POST', $where . '/contacts', ['name' => $name, 'kind' => 'vendor'], 201)['id'];
$supplier = $contact($base, 'Paper supplier');
$second = $contact($base, 'Another supplier');
$foreign = $contact($other, 'Foreign supplier');
$item = static fn(string $where): int => (int)$t->check('create an item', $a, 'POST', $where . '/items', ['sku' => 'PAPER', 'name' => 'Paper', 'kind' => 'product', 'unitPriceMinor' => 100], 201)['id'];
$paper = $item($base);
$foreignItem = $item($other);
$lines = [['itemId' => $paper, 'description' => 'Paper', 'quantity' => 10, 'unitPriceMinor' => 2500], ['description' => 'Delivery', 'quantity' => 1, 'unitPriceMinor' => 3000]];
$orders = $base . '/purchase-orders';
$call = static fn(string $name, string $method, string $path, ?array $data, int $status = 200, ?callable $check = null, string $user = 'lfmaintestA'): array =>
    $t->check($name . ' -> ' . $status, $user, $method, $path, $data, $status, $check);
$status = static fn(string $expected): callable => static fn(array $v): bool => $v['order']['status'] === $expected;
$ledger = static fn(): array => [$call('journals', 'GET', $base . '/journals', null), $call('obligations', 'GET', $base . '/obligations', null)];
$untouched = $ledger();

// Content.
$create = static fn(array $more = [], int $code = 201, ?callable $check = null, string $user = 'lfmaintestA'): array =>
    $call('create an order', 'POST', $orders, ['contactId' => $supplier, 'lines' => $lines, ...$more], $code, $check, $user);
$create(['lines' => []], 422, $error('invalid_purchase_lines'));
$create(['lines' => [['description' => 'x', 'quantity' => 1.5, 'unitPriceMinor' => 1]]], 422, $error('invalid_purchase_lines'));
$create(['contactId' => $foreign], 404, $error('contact_not_found'));
$create(['lines' => [['itemId' => $foreignItem] + $lines[0]]], 404, $error('item_not_found'));
$create(['expectedOn' => '2026-02-30'], 422, $error('invalid_date'));
$order = $create(['expectedOn' => '2027-01-10', 'note' => 'For the office'], 201, static fn(array $v): bool => $v['order']['number'] === 1
    && $v['order']['status'] === 'draft' && $v['order']['totalMinor'] === 28000 && $v['order']['received'] === 'none' && count($v['lines']) === 2);
$id = $order['order']['id'];
$path = $orders . '/' . $id;
$create([], 201, static fn(array $v): bool => $v['order']['number'] === 2);
[$pens, $delivery] = array_column($order['lines'], 'id');
$decide = static function (string $action, int $code = 200, ?callable $check = null, string $user = 'lfmaintestA', ?string $note = null, ?int $version = null, ?string $where = null) use ($call, $a, &$path): array {
    $where ??= $path;
    $version ??= $call('read the version', 'GET', $where, null, 200, null, $a)['order']['version'];
    return $call($action, 'POST', $where . '/decision', ['action' => $action, 'expectedVersion' => $version, 'note' => $note], $code, $check, $user);
};
$receive = static fn(array $more, int $code = 201, ?callable $check = null, string $user = 'lfmaintestA'): array =>
    $call('receive', 'POST', $path . '/receipts', ['receivedOn' => '2026-12-01', 'requestKey' => 'receipt:' . bin2hex(random_bytes(6)), ...$more], $code, $check, $user);
$bill = static fn(string $number, array $more, int $code = 201, ?callable $check = null, string $user = 'lfmaintestA'): array =>
    $call('bill ' . $number, 'POST', $path . '/bills', ['number' => $number . '-' . $tag, 'issueOn' => '2026-12-02', 'dueOn' => '2027-01-02', 'country' => 'BR',
        'requestKey' => 'bill:' . $tag . ':' . $number, ...$more], $code, $check, $user);

// Approval.
$receive(['lines' => [['lineId' => $pens, 'quantity' => 1]]], 409, $error('purchase_order_status'));
$bill('EARLY', ['lines' => [['lineId' => $pens, 'quantity' => 1]]], 409, $error('purchase_order_status'));
$decide('approve', 409, $error('purchase_order_status'));
$decide('fly', 422, $error('invalid_purchase_action'));
$t->check('add an operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$settings = $base . '/purchase-order-settings';
$call('rules at first', 'GET', $settings, null, 200, static fn(array $v): bool => $v === ['otherApprover' => false, 'operatorLimitMinor' => 0, 'managerLimitMinor' => null], $b);
$call('an operator does not change the rules', 'PUT', $settings, ['operatorLimitMinor' => 999999], 403, $error('permission_denied'), $b);
$call('a limit is not negative', 'PUT', $settings, ['operatorLimitMinor' => -1], 422, $error('invalid_amount'));
$decide('request', 200, $status('pending'), $b);
$decide('approve', 403, $error('purchase_approval_limit'), $b);
$call('operators approve up to 279.99, another person', 'PUT', $settings, ['otherApprover' => true, 'operatorLimitMinor' => 27999], 200);
$decide('approve', 403, $error('purchase_approval_limit'), $b);
$call('operators approve up to 280.00', 'PUT', $settings, ['otherApprover' => true, 'operatorLimitMinor' => 28000], 200);
$decide('approve', 403, $error('purchase_other_approver'), $b);
$decide('approve', 403, $error('purchase_other_approver')); // the owner wrote it
$decide('reject', 422, $error('purchase_note_required'), $b);
$decide('reject', 200, $status('draft'), $b, 'I asked too early');
$t->check('make it a manager', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'manager'], 200);
$call('a manager does not raise their own limit', 'PUT', $settings, ['managerLimitMinor' => null], 403, $error('permission_denied'), $b);
$decide('request', 200, $status('pending'));
$decide('approve', 409, $error('concurrent_change'), $b, null, 1);
$approved = $decide('approve', 200, static fn(array $v): bool => $v['order']['status'] === 'approved' && $v['order']['approvedBy'] === $b && $v['order']['requestedBy'] === $a, $b);

// A change needs a new approval, and the history keeps what was approved.
$body = static fn(array $v, array $newLines, array $more = []): array => ['contactId' => $supplier, 'expectedVersion' => $v['order']['version'], 'lines' => $newLines, ...$more];
$kept = [['id' => $pens] + $lines[0], ['id' => $delivery] + $lines[1]];
$call('a stale change', 'PUT', $path, ['expectedVersion' => 1] + $body($approved, $kept), 409, $error('concurrent_change'));
$call('a line of another order', 'PUT', $path, $body($approved, [['id' => 999999] + $lines[0]]), 422, $error('invalid_purchase_lines'));
$changed = $call('change an approved order', 'PUT', $path, $body($approved, [['id' => $pens, 'quantity' => 12] + $lines[0], ['id' => $delivery] + $lines[1]]), 200,
    static fn(array $v): bool => $v['order']['status'] === 'draft' && $v['order']['approvedBy'] === null && $v['order']['totalMinor'] === 33000);
$receive(['lines' => [['lineId' => $pens, 'quantity' => 1]]], 409, $error('purchase_order_status'));
$t->record('the history tells what was approved and what changed', array_column($changed['history'], 'action') === ['created', 'requested', 'rejected', 'requested', 'approved', 'changed']
    && $changed['history'][4]['content']['totalMinor'] === 28000 && $changed['history'][5]['content']['totalMinor'] === 33000
    && $changed['history'][4]['content']['lines'][0]['quantity'] === 10 && $changed['history'][5]['content']['lines'][0]['quantity'] === 12, json_encode(array_column($changed['history'], 'action')));
$decide('request');
$decide('approve', 200, $status('approved'), $b);

// Receipts: partial, repeated, beyond the order and undone.
$receive(['lines' => [['lineId' => $pens, 'quantity' => 0]]], 422, $error('invalid_purchase_lines'));
$receive(['lines' => [['lineId' => $pens, 'quantity' => 1]], 'receivedOn' => '2999-01-01'], 422, $error('invalid_date'));
$receive(['lines' => [['lineId' => $pens, 'quantity' => 1, 'unitPriceMinor' => 1]]], 422, $error('invalid_purchase_lines'));
$same = ['lines' => [['lineId' => $pens, 'quantity' => 5]], 'requestKey' => 'receipt:' . $tag . ':first'];
$first = $receive($same, 201, static fn(array $v): bool => $v['order']['received'] === 'part' && $v['lines'][0]['received'] === 5);
$receive($same, 201, static fn(array $v): bool => $v['lines'][0]['received'] === 5 && count($v['receipts']) === 1);
$receive(['lines' => [['lineId' => $pens, 'quantity' => 6]]] + $same, 409, $error('idempotency_conflict'));
$receive(['lines' => [['lineId' => $pens, 'quantity' => 8]]], 409, $error('purchase_exceeds_order'));
$receive(['lines' => [['lineId' => $pens, 'quantity' => 8]], 'allowExcess' => true], 422, $error('purchase_note_required'));
$t->check('make it an operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$receive(['lines' => [['lineId' => $pens, 'quantity' => 8]], 'allowExcess' => true, 'note' => 'Extra box'], 403, $error('permission_denied'), $b);
$over = $receive(['lines' => [['lineId' => $pens, 'quantity' => 8]], 'allowExcess' => true, 'note' => 'Extra box'], 201,
    static fn(array $v): bool => $v['lines'][0]['received'] === 13 && $v['receipts'][1]['excess'] === true);
$undo = static fn(int $receipt, int $code = 201, ?callable $check = null, string $note = 'Wrong order'): array =>
    $call('undo a receipt', 'POST', $path . '/receipts/' . $receipt . '/undo', ['note' => $note], $code, $check);
$undo($over['receipts'][1]['id'], 422, $error('purchase_note_required'), ' ');
$undone = $undo($over['receipts'][1]['id'], 201, static fn(array $v): bool => $v['lines'][0]['received'] === 5 && count($v['receipts']) === 3 && $v['receipts'][1]['undone'] === true);
$undo($over['receipts'][1]['id'], 409, $error('purchase_receipt_undone'));
$undo($undone['receipts'][2]['id'], 409, $error('purchase_receipt_undone'));
$undo(999999, 404, $error('purchase_receipt_not_found'));
$t->record('orders and receipts create no entry and no payable', $ledger() === $untouched, 'same journals and obligations');

// Bills: partial, once for each key, never beyond the order alone.
$bill('B1', ['lines' => [['lineId' => $pens, 'quantity' => 13]]], 409, $error('purchase_exceeds_order'));
$bill('B1', ['lines' => [['lineId' => $pens, 'quantity' => 5, 'unitPriceMinor' => 2501]]], 409, $error('purchase_exceeds_order'));
$part = ['lines' => [['lineId' => $pens, 'quantity' => 5]]];
$billed = $bill('B1', $part, 201, static fn(array $v): bool => $v['order']['billed'] === 'part' && $v['bills'][0]['status'] === 'draft' && $v['bills'][0]['billedMinor'] === 12500);
$invoice = $billed['bills'][0]['invoiceId'];
$bill('B1', $part, 201, static fn(array $v): bool => count($v['bills']) === 1 && $v['bills'][0]['invoiceId'] === $invoice);
$bill('B1', ['requestKey' => 'bill:' . $tag . ':other-key'] + $part, 409, $error('invoice_number_conflict'));
$call('the bill is an ordinary draft', 'GET', $base . '/invoices/' . $invoice, null, 200, static fn(array $v): bool =>
    ($v['invoice'] ?? $v)['status'] === 'draft' && ($v['invoice'] ?? $v)['kind'] === 'bill' && (int)($v['invoice'] ?? $v)['contact_id'] === $supplier);
$t->record('a draft bill creates no entry and no payable', $ledger() === $untouched, 'same journals and obligations');
$rest = ['lines' => [['lineId' => $pens, 'quantity' => 7], ['lineId' => $delivery, 'quantity' => 1]]];
$request = static fn(string $number): array => ['user' => $a, 'method' => 'POST', 'path' => $path . '/bills', 'data' => ['number' => $number . '-' . $tag, 'issueOn' => '2026-12-02',
    'dueOn' => '2027-01-02', 'country' => 'BR', 'requestKey' => 'bill:' . $tag . ':' . $number, ...$rest]];
$codes = array_column($t->parallel($request('B2'), $request('B3')), 'code');
$t->record('two people bill the rest at once: never both', count(array_filter($codes, static fn(int $code): bool => $code === 201)) <= 1, json_encode($codes));
if (!in_array(201, $codes, true)) {
    $bill('B2', $rest);
}
$now = $call('everything is billed once', 'GET', $path, null, 200, static fn(array $v): bool => $v['order']['billed'] === 'all' && $v['lines'][0]['billed'] === 12 && count($v['bills']) === 2);
$bill('B4', $part, 409, $error('purchase_exceeds_order'));
$lastBill = $now['bills'][1]['invoiceId'];
$version = $call('version of the draft', 'GET', $base . '/invoices/' . $lastBill, null, 200);
$call('remove the draft', 'DELETE', $base . '/invoices/' . $lastBill . '?expectedVersion=' . (int)($version['invoice'] ?? $version)['version'], null, 200);
$call('its units can be billed again', 'GET', $path, null, 200, static fn(array $v): bool => $v['lines'][0]['billed'] === 5 && $v['bills'][1]['status'] === 'removed' && $v['bills'][1]['invoiceId'] === null);

// What arrived or was billed is protected.
$current = $call('read', 'GET', $path, null);
$call('not reduced below it', 'PUT', $path, $body($current, [['id' => $pens, 'quantity' => 4] + $lines[0]]), 409, $error('purchase_line_in_use'));
$call('not removed', 'PUT', $path, $body($current, [$lines[1]]), 409, $error('purchase_line_in_use'));
$call('not moved to another supplier', 'PUT', $path, ['contactId' => $second] + $body($current, $kept), 409, $error('purchase_line_in_use'));
$call('a refused change keeps the approval', 'GET', $path, null, 200, static fn(array $v): bool => $v['order']['status'] === 'approved' && count($v['lines']) === 2);
$decide('cancel', 409, $error('purchase_order_in_use'), $a, 'No more');
$decide('close', 200, $status('closed'));
$receive($part, 409, $error('purchase_order_status'));
$decide('reopen', 200, $status('approved'));

// Merging contacts keeps the orders.
$call('merge the suppliers', 'POST', $base . '/contacts/' . $second . '/merge', ['contactIds' => [$supplier]], 200);
$call('the order follows the contact', 'GET', $path, null, 200, static fn(array $v): bool => $v['order']['contactId'] === $second);

// Lists, roles and other workspaces.
$call('list', 'GET', $orders, null, 200, static fn(array $v): bool => array_column($v['orders'], 'number') === [2, 1] && $v['nextBeforeId'] === null);
$call('by status', 'GET', $orders . '?status=draft', null, 200, static fn(array $v): bool => array_column($v['orders'], 'number') === [2]);
$call('invalid status', 'GET', $orders . '?status=x', null, 422, $error('invalid_status'));
$t->check('make it a viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$call('a viewer reads', 'GET', $path, null, 200, null, $b);
$create([], 403, $error('permission_denied'), $b);
$decide('close', 403, $error('permission_denied'), $b);
$receive($part, 403, $error('permission_denied'), $b);
$bill('B5', $part, 403, $error('permission_denied'), $b);
$t->check('remove the member', $a, 'DELETE', $base . '/members/' . $b, null, 200);
foreach ([[$b, $base, 'space_not_found'], [$a, $other, 'purchase_order_not_found']] as [$user, $where, $code]) {
    foreach ([['GET', '', null], ['PUT', '', ['contactId' => $user === $a ? $foreign : 1, 'expectedVersion' => 1, 'lines' => [$lines[1]]]], ['POST', '/decision', ['action' => 'close', 'expectedVersion' => 1]],
        ['POST', '/receipts', ['receivedOn' => '2026-12-01', 'requestKey' => 'x-space-1', ...$part]], ['POST', '/receipts/1/undo', ['note' => 'x']],
        ['POST', '/bills', ['number' => 'X-1', 'issueOn' => '2026-12-01', 'dueOn' => '2026-12-01', 'country' => 'BR', 'requestKey' => 'x-space-2', ...$part]]] as [$method, $sub, $data]) {
        $call('outside: ' . $method . ' ' . $sub, $method, $where . '/purchase-orders/' . $id . $sub, $data, 404, $error($code), $user);
    }
}
foreach (['/purchase-orders', '/purchase-order-settings'] as $sub) {
    $call('outsider: ' . $sub, 'GET', $base . $sub, null, 404, $error('space_not_found'), $b);
}
$call('turn invoicing off', 'PUT', $base . '/modules/librefinance_invoicing', ['enabled' => false]);
$call('orders go with it', 'GET', $path, null, 403, $error('module_disabled'));
$t->finish();
