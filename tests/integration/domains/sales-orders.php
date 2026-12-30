<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/** Sales orders (#634): no ledger effect, exact quantities, one invoice per request, isolation and roles. */
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_invoicing';
$tag = strtoupper(bin2hex(random_bytes(4)));
$code = static fn(string $expected): callable => static fn(array $r): bool => ($r['error'] ?? null) === $expected;
$id = (int)$t->check('create the workspace', $a, 'POST', '/spaces', ['name' => 'Orders ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = '/spaces/' . $id;
$t->check('discover the modules', $a, 'GET', $base . '/modules', null, 200);
$contact = (int)$t->check('a customer', $a, 'POST', $base . '/contacts', ['name' => 'Cliente', 'kind' => 'customer'], 201)['id'];
$input = ['contactId' => $contact, 'orderedOn' => '2026-12-01', 'deliverBy' => '2026-12-20', 'country' => 'BR', 'lines' => [
    ['description' => 'Cadeira', 'quantity' => 3, 'unitPriceMinor' => 10000, 'taxRuleIds' => [], 'discountMinor' => 100],
    ['description' => 'Montagem', 'quantity' => 1, 'unitPriceMinor' => 5000]]];
$count = static fn(string $path, string $key): int => count($t->check('count ' . $key, $a, 'GET', $base . $path, null, 200)[$key]);
$before = [$count('/journals', 'journals'), $count('/obligations', 'obligations')];
$key = static fn(string $name): string => $name . '-' . $tag . '-000';

$order = $t->check('create an order without any stock', $a, 'POST', $base . '/sales-orders', ['order' => $input], 201, static fn(array $r): bool => $r['number'] === 'PED-0001'
    && $r['totalMinor'] === 34900 && $r['toDeliver'] === 4 && $r['toInvoice'] === 4 && $r['events'] === []);
$o = $base . '/sales-orders/' . $order['id'];
[$chair, $service] = array_column($order['lines'], 'id');
$t->check('a number is unique', $a, 'POST', $base . '/sales-orders', ['order' => $input, 'number' => 'ped-0001'], 409, $code('order_number_conflict'));
$t->check('it cannot be delivered before it is ordered', $a, 'POST', $base . '/sales-orders', ['order' => ['deliverBy' => '2026-11-30'] + $input], 422, $code('invalid_order_date'));
$t->check('change it', $a, 'PUT', $o, ['expectedRevision' => 1, 'order' => ['note' => 'Portão'] + $input], 200, static fn(array $r): bool => $r['note'] === 'Portão' && $r['revision'] === 2);
$t->check('a stale change is refused', $a, 'PUT', $o, ['expectedRevision' => 1, 'order' => $input], 409, $code('order_concurrent_change'));
[$chair, $service] = array_column($t->check('read it', $a, 'GET', $o, null, 200)['lines'], 'id');

// --- deliveries ---
$deliver = ['expectedRevision' => 2, 'requestKey' => $key('deliver'), 'on' => '2026-12-05', 'parts' => [['lineId' => $chair, 'quantity' => 2]]];
$made = $t->check('deliver a part', $a, 'POST', $o . '/deliveries', $deliver, 200, static fn(array $r): bool => $r['toDeliver'] === 2 && $r['lines'][0]['delivered'] === 2);
$t->check('the same request again records nothing', $a, 'POST', $o . '/deliveries', $deliver, 200, static fn(array $r): bool => $r['toDeliver'] === 2 && count($r['events']) === 1);
$t->check('the same key with other data is refused', $a, 'POST', $o . '/deliveries', ['on' => '2026-12-06'] + $deliver, 409, $code('idempotency_conflict'));
$t->check('more than what is left is refused', $a, 'POST', $o . '/deliveries', ['expectedRevision' => 3, 'requestKey' => $key('too-much')] + $deliver, 409, $code('order_quantity_exceeded'));
$t->check('undo it', $a, 'POST', $o . '/deliveries/' . $made['events'][0]['id'] . '/undo', ['expectedRevision' => 3], 200, static fn(array $r): bool => $r['toDeliver'] === 4
    && $r['events'][0]['counts'] === false);
$t->check('twice is refused', $a, 'POST', $o . '/deliveries/' . $made['events'][0]['id'] . '/undo', ['expectedRevision' => 4], 404, $code('order_event_not_found'));
$t->check('an order with events does not change', $a, 'PUT', $o, ['expectedRevision' => 4, 'order' => $input], 409, $code('order_has_events'));

// --- invoices ---
$bill = ['expectedRevision' => 4, 'requestKey' => $key('invoice1'), 'number' => 'A-' . $tag, 'issueOn' => '2026-12-06', 'dueOn' => '2027-01-06',
    'parts' => [['lineId' => $chair, 'quantity' => 1], ['lineId' => $service, 'quantity' => 1]]];
$first = $t->check('invoice a part', $a, 'POST', $o . '/invoices', $bill, 200, static fn(array $r): bool => $r['created'] && $r['order']['toInvoice'] === 2);
$t->check('the same request gives the same invoice', $a, 'POST', $o . '/invoices', $bill, 200, static fn(array $r): bool => !$r['created'] && $r['invoiceId'] === $first['invoiceId']
    && $r['order']['toInvoice'] === 2);
$t->check('a second person with the old state is refused', $a, 'POST', $o . '/invoices', ['requestKey' => $key('invoice2'), 'number' => 'B-' . $tag] + $bill, 409, $code('order_concurrent_change'));
$draft = $t->checkModule('it is a draft with its part of the discount', $a, $app, 'GET', $base . '/invoices/' . $first['invoiceId'], null, 200,
    static fn(array $r): bool => $r['invoice']['status'] === 'draft' && $r['invoice']['total_minor'] === 10000 - 33 + 5000);
$three = ['expectedRevision' => 5, 'requestKey' => $key('invoice3'), 'number' => 'C-' . $tag, 'parts' => [['lineId' => $chair, 'quantity' => 3]]] + $bill;
$t->check('more than the order is refused', $a, 'POST', $o . '/invoices', $three, 409, $code('order_quantity_exceeded'));
$t->record('and nothing was left behind', $t->check('read again', $a, 'GET', $o, null, 200)['revision'] === 5, '');
$rest = $t->check('invoice the rest', $a, 'POST', $o . '/invoices', ['parts' => [['lineId' => $chair, 'quantity' => 2]]] + $three, 200, static fn(array $r): bool => $r['order']['toInvoice'] === 0);
$t->checkModule('the discounts add up to the one of the order', $a, $app, 'GET', $base . '/invoices/' . $rest['invoiceId'], null, 200,
    static fn(array $r): bool => $r['invoice']['total_minor'] === 20000 - 67);

// An edited draft is checked again when it is issued.
$edit = ['number' => 'A-' . $tag, 'kind' => 'invoice', 'contactId' => $contact, 'issueOn' => '2026-12-06', 'dueOn' => '2027-01-06', 'country' => 'BR',
    'expectedVersion' => $draft['invoice']['version'], 'lines' => [['description' => 'Cadeira', 'quantity' => 2, 'unitPriceMinor' => 10000, 'taxRuleId' => null]]];
$t->checkModule('someone raises the quantity in the draft', $a, $app, 'PUT', $base . '/invoices/' . $first['invoiceId'], $edit, 200);
$t->checkModule('issuing it is refused', $a, $app, 'POST', $base . '/invoices/' . $first['invoiceId'] . '/issue', [], 409, $code('order_quantity_exceeded'));
$t->check('accepting needs a reason', $a, 'POST', $o . '/invoices/' . $first['invoiceId'] . '/excess', ['reason' => ' '], 422, $code('reason_required'));
$t->check('accept it', $a, 'POST', $o . '/invoices/' . $first['invoiceId'] . '/excess', ['reason' => 'Combinado'], 200, static fn(array $r): bool => $r['events'][1]['excessReason'] === 'Combinado'
    && $r['events'][1]['excessBy'] === 'lfmaintestA');
$t->checkModule('now it is issued', $a, $app, 'POST', $base . '/invoices/' . $first['invoiceId'] . '/issue', [], 200);

// A removed draft gives its quantities back.
$version = (int)$t->checkModule('the other draft', $a, $app, 'GET', $base . '/invoices/' . $rest['invoiceId'], null, 200)['invoice']['version'];
$t->checkModule('remove it', $a, $app, 'DELETE', $base . '/invoices/' . $rest['invoiceId'], ['expectedVersion' => $version], 200);
$t->check('its quantities are back', $a, 'GET', $o, null, 200, static fn(array $r): bool => $r['toInvoice'] === 2 && $r['lines'][0]['discountUsed'] === 33);
$t->check('it is in the pending list', $a, 'GET', $base . '/sales-orders', null, 200, static fn(array $r): bool => array_column($r['orders'], 'toInvoice') === [2]);

// --- access ---
foreach ([['GET', '', null], ['POST', '/deliveries', $deliver], ['POST', '/invoices', $bill], ['POST', '/finish', ['expectedRevision' => 6, 'status' => 'closed', 'reason' => 'x']]] as [$verb, $suffix, $body]) {
    $t->check('an outsider: ' . $verb . ' ' . $suffix, $b, $verb, $o . $suffix, $body, 404, $code('space_not_found'));
}
$foreign = (int)$t->check('another workspace', $a, 'POST', '/spaces', ['name' => 'Other ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$t->check('its modules', $a, 'GET', '/spaces/' . $foreign . '/modules', null, 200);
$t->check('does not know the order', $a, 'GET', '/spaces/' . $foreign . '/sales-orders/' . $order['id'], null, 404, $code('order_not_found'));
$t->check('an operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->check('cannot decide to invoice more', $b, 'POST', $o . '/invoices', ['expectedRevision' => 6, 'excessReason' => 'quero'] + $three, 403, $code('permission_denied'));
$t->check('a viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('reads', $b, 'GET', $o, null, 200);
$t->check('does not create', $b, 'POST', $base . '/sales-orders', ['order' => $input], 403, $code('permission_denied'));

// --- the end of an order ---
$t->check('an order with invoices is not cancelled', $a, 'POST', $o . '/finish', ['expectedRevision' => 6, 'status' => 'cancelled', 'reason' => 'x'], 409, $code('order_has_events'));
$t->check('it is closed with a reason', $a, 'POST', $o . '/finish', ['expectedRevision' => 6, 'status' => 'closed', 'reason' => 'Resto cancelado'], 200, static fn(array $r): bool => $r['status'] === 'closed'
    && $r['toInvoice'] === 0);
$t->check('and nothing more happens to it', $a, 'POST', $o . '/deliveries', ['expectedRevision' => 7, 'requestKey' => $key('late')] + $deliver, 409, $code('order_not_open'));

// --- from a quote ---
$quote = $t->check('a quote', $a, 'POST', $base . '/quotes', ['quote' => ['contactId' => $contact, 'issueOn' => '2026-12-01', 'validUntil' => '2099-01-31', 'country' => 'BR',
    'lines' => $input['lines']]], 201);
$q = $base . '/quotes/' . $quote['id'];
$t->check('a draft quote is no order', $a, 'POST', $q . '/order', [], 409, $code('quote_state_conflict'));
$t->check('send it', $a, 'POST', $q . '/send', ['expectedRevision' => 1], 200);
$t->check('accept it', $a, 'POST', $q . '/answer', ['expectedRevision' => 2, 'answer' => 'accepted'], 200);
$from = $t->check('order it', $a, 'POST', $q . '/order', [], 201, static fn(array $r): bool => $r['quoteId'] === $quote['id'] && $r['totalMinor'] === $quote['totalMinor']);
$t->check('twice gives the same order', $a, 'POST', $q . '/order', [], 201, static fn(array $r): bool => $r['id'] === $from['id']);
$t->check('the quote cannot also become an invoice', $a, 'POST', $q . '/invoice', ['number' => 'Q-' . $tag, 'issueOn' => '2026-12-02', 'dueOn' => '2026-12-02'], 409, $code('quote_converted'));

$t->record('only the issued invoice made a title', [$count('/journals', 'journals'), $count('/obligations', 'obligations')] === [$before[0], $before[1] + 1], '');
$t->finish();
