<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/** Credit limit of a customer (#636): off by default, current amounts, checked on issue, recorded exceptions, hidden from others. */
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_invoicing';
$tag = strtoupper(bin2hex(random_bytes(4)));
$code = static fn(string $expected): callable => static fn(array $r): bool => ($r['error'] ?? null) === $expected;
$id = (int)$t->check('create the workspace', $a, 'POST', '/spaces', ['name' => 'Credit ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = '/spaces/' . $id;
$t->check('discover the modules', $a, 'GET', $base . '/modules', null, 200);
$contact = (int)$t->check('a customer', $a, 'POST', $base . '/contacts', ['name' => 'Cliente', 'kind' => 'both'], 201)['id'];
$credit = $base . '/contacts/' . $contact . '/credit';
$draft = static fn(string $n, int $total, string $due = '2099-01-01', string $kind = 'invoice'): int => (int)$t->checkModule('draft ' . $n, $a, $app, 'POST', $base . '/invoices',
    ['number' => $n . '-' . $tag, 'kind' => $kind, 'contactId' => $contact, 'issueOn' => '2026-12-01', 'dueOn' => $due, 'country' => 'BR',
        'lines' => [['description' => 'Venda', 'quantity' => 1, 'unitPriceMinor' => $total, 'taxRuleId' => null]]], 201)['id'];
$issue = static fn(string $label, int $invoice, int $status, ?callable $assert = null): ?array => $t->checkModule($label, $a, $app, 'POST', $base . '/invoices/' . $invoice . '/issue', [],
    $status, $assert);

// --- off by default ---
$issue('without a limit any sale is issued', $draft('A', 60000, '2026-12-02'), 200);
$t->check('it shows what is open and overdue', $a, 'GET', $credit, null, 200, static fn(array $r): bool => $r['openMinor'] === 60000 && $r['overdueMinor'] === 60000
    && $r['limit'] === null && $r['exceeded'] === false && $r['visible']);

// --- warn ---
$t->check('an unknown mode is refused', $a, 'PUT', $credit, ['limitMinor' => 1, 'mode' => 'x'], 422, $code('invalid_credit_limit'));
$t->check('a negative limit is refused', $a, 'PUT', $credit, ['limitMinor' => -1, 'mode' => 'warn'], 422, $code('invalid_credit_limit'));
$t->check('a limit that only warns', $a, 'PUT', $credit, ['limitMinor' => 100000, 'mode' => 'warn'], 200, static fn(array $r): bool => $r['limit'] === ['limitMinor' => 100000, 'mode' => 'warn']);
$over = $draft('B', 50000);
$t->check('the draft is above it', $a, 'GET', $credit . '?invoiceId=' . $over, null, 200, static fn(array $r): bool => $r['exposureMinor'] === 110000 && $r['draftMinor'] === 50000 && $r['exceeded'] === true);
$issue('and is still issued', $over, 200);

// --- approval ---
$t->check('now an approval is required', $a, 'PUT', $credit, ['limitMinor' => 150000, 'mode' => 'approval'], 200);
$issue('owing exactly the limit is allowed', $draft('C', 40000), 200);
$one = $draft('D', 100);
$issue('one cent above is refused', $one, 409, $code('credit_limit_exceeded'));
$approve = ['invoiceId' => $one, 'exposureMinor' => 150100, 'reason' => 'Cliente antigo'];
$t->check('an approval needs a reason', $a, 'POST', $credit . '/approvals', ['reason' => ' '] + $approve, 422, $code('reason_required'));
$t->check('and the current amount', $a, 'POST', $credit . '/approvals', ['exposureMinor' => 150000] + $approve, 409, $code('credit_exposure_changed'));
$t->check('approve it', $a, 'POST', $credit . '/approvals', $approve, 200, static fn(array $r): bool => $r['approvals'][0]['approvedBy'] === 'lfmaintestA'
    && $r['approvals'][0]['reason'] === 'Cliente antigo' && $r['approvals'][0]['limitMinor'] === 150000 && $r['approvals'][0]['approvedAt'] > 0);

// The customer owes more before it is issued: the approval no longer covers it.
$other = $draft('E', 200);
$t->check('approve another sale', $a, 'POST', $credit . '/approvals', ['invoiceId' => $other, 'exposureMinor' => 150200] + $approve, 200);
$issue('issue the other one first', $other, 200);
$issue('the first is checked again and refused', $one, 409, $code('credit_limit_exceeded'));
$t->check('approve the new amount', $a, 'POST', $credit . '/approvals', ['exposureMinor' => 150300] + $approve, 200);
$issue('now it is issued', $one, 200);
$t->check('an issued sale is not approved', $a, 'POST', $credit . '/approvals', $approve, 409, $code('invoice_not_draft'));
$issue('a purchase has no limit', $draft('F', 999999, '2099-01-01', 'bill'), 200);
$small = $draft('G', 1);
$t->check('a high limit', $a, 'PUT', $credit, ['limitMinor' => 9000000, 'mode' => 'approval'], 200);
$t->check('nothing to approve below it', $a, 'POST', $credit . '/approvals', ['invoiceId' => $small] + $approve, 409, $code('credit_not_exceeded'));

// --- who sees it ---
$t->check('an outsider', $b, 'GET', $credit, null, 404, $code('space_not_found'));
$t->check('an operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->check('sees the amounts and no hint of the limit', $b, 'GET', $credit . '?invoiceId=' . $small, null, 200, static fn(array $r): bool => $r['openMinor'] === 150300
    && $r['visible'] === false && $r['limit'] === null && $r['exceeded'] === null && $r['approvals'] === []);
$t->check('does not set it', $b, 'PUT', $credit, ['limitMinor' => null], 403, $code('permission_denied'));
$t->check('nor approves', $b, 'POST', $credit . '/approvals', $approve, 403, $code('permission_denied'));
$foreign = (int)$t->check('another workspace', $a, 'POST', '/spaces', ['name' => 'Other ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$t->check('its modules', $a, 'GET', '/spaces/' . $foreign . '/modules', null, 200);
$t->check('does not know the customer', $a, 'GET', '/spaces/' . $foreign . '/contacts/' . $contact . '/credit', null, 404, $code('contact_not_found'));
$t->check('nor limits it', $a, 'PUT', '/spaces/' . $foreign . '/contacts/' . $contact . '/credit', ['limitMinor' => 1], 404, $code('contact_not_found'));
$t->check('remove the limit', $a, 'PUT', $credit, ['limitMinor' => null], 200, static fn(array $r): bool => $r['limit'] === null && $r['exceeded'] === false);
$t->finish();
