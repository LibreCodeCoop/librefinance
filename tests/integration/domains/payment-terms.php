<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/** Payment terms, installments and late charges (#632): exact sums, frozen copies, isolation and roles. */
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_invoicing';
$tag = strtoupper(bin2hex(random_bytes(4)));
$code = static fn(string $expected): callable => static fn(array $r): bool => ($r['error'] ?? null) === $expected;
$id = (int)$t->check('create the workspace', $a, 'POST', '/spaces', ['name' => 'Terms ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = '/spaces/' . $id;
$t->check('discover the modules', $a, 'GET', $base . '/modules', null, 200);
$chart = array_column($t->check('the chart', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'id', 'code');
$contact = (int)$t->check('a customer', $a, 'POST', $base . '/contacts', ['name' => 'Cliente', 'kind' => 'customer'], 201)['id'];
$body = static fn(string $number, string $on, int $minor, ?string $due = null): array => ['number' => $number . '-' . $tag, 'kind' => 'invoice',
    'contactId' => $contact, 'issueOn' => $on, 'dueOn' => $due ?? $on, 'country' => 'BR',
    'lines' => [['description' => 'x', 'quantity' => 1, 'unitPriceMinor' => $minor]]];
$draft = static fn(string $number, string $on, int $minor): int => (int)$t->checkModule('draft ' . $number, $a, $app, 'POST', $base . '/invoices',
    $body($number, $on, $minor), 201)['id'];
$definition = ['installments' => [['days' => 0, 'shareBps' => 3333], ['days' => 30, 'shareBps' => 3333], ['days' => 60, 'shareBps' => 3334]],
    'discount' => ['withinDays' => 5, 'bps' => 150]];

$t->check('no terms yet', $a, 'GET', $base . '/payment-terms', null, 200, static fn(array $r): bool => $r === ['terms' => [], 'holidays' => []]);
$term = $t->check('create a term', $a, 'POST', $base . '/payment-terms', ['name' => 'Entrada + 30/60', 'definition' => $definition], 201,
    static fn(array $r): bool => $r['late'] === null && $r['businessDays'] === 'next' && $r['version'] === 1);
$t->check('the name is unique', $a, 'POST', $base . '/payment-terms', ['name' => 'Entrada + 30/60', 'definition' => $definition], 409, $code('payment_term_name_conflict'));
$t->check('shares must add up', $a, 'POST', $base . '/payment-terms', ['name' => 'x', 'definition' => ['installments' => [['days' => 1, 'shareBps' => 1]]]], 422,
    $code('invalid_payment_term_shares'));
$t->check('holidays', $a, 'PUT', $base . '/holidays', ['holidays' => [['on' => '2027-02-03', 'name' => 'Feriado local']]], 200,
    static fn(array $r): bool => count($r['holidays']) === 1);
$t->check('a holiday cannot repeat', $a, 'PUT', $base . '/holidays', ['holidays' => [['on' => '2027-02-03', 'name' => ''], ['on' => '2027-02-03', 'name' => '']]], 422,
    $code('invalid_holidays'));

// --- a draft follows its term; the 30th day is a holiday, the 60th a Friday ---
$invoice = $draft('TERM', '2027-01-04', 10001);
$path = $base . '/invoices/' . $invoice;
$version = static fn(int $of): int => (int)$t->checkModule('version', $a, $app, 'GET', $base . '/invoices/' . $of, null, 200)['invoice']['version'];
$apply = ['termId' => $term['id'], 'expectedVersion' => $version($invoice)];
$t->check('a stale version is refused', $a, 'PUT', $path . '/terms', ['expectedVersion' => 99] + $apply, 409, $code('invoice_concurrent_change'));
$t->check('an unknown term is refused', $a, 'PUT', $path . '/terms', ['termId' => 999999999] + $apply, 404, $code('payment_term_not_found'));
$t->check('apply the term', $a, 'PUT', $path . '/terms', $apply, 200, static fn(array $r): bool => array_column($r['installments'], 'dueOn')
    === ['2027-01-04', '2027-02-04', '2027-03-05'] && array_column($r['installments'], 'amountMinor') === [3333, 3333, 3335]
    && $r['discount'] === ['until' => '2027-01-09', 'discountMinor' => 150]);
$edit = $body('TERM', '2027-01-05', 20000, '2027-01-05');
unset($edit['number'], $edit['kind']);
$t->checkModule('change the draft', $a, $app, 'PUT', $path, $edit + ['expectedVersion' => $version($invoice)], 200);
$t->checkModule('its due date follows the term', $a, $app, 'GET', $path, null, 200, static fn(array $r): bool => $r['invoice']['due_on'] === '2027-03-08');
$before = $t->check('and so do the installments', $a, 'GET', $path . '/terms', null, 200,
    static fn(array $r): bool => array_sum(array_column($r['installments'], 'amountMinor')) === 20000);
$t->check('issue it', $a, 'POST', $path . '/issue', [], 200);
$t->check('an issued document takes no term', $a, 'PUT', $path . '/terms', ['expectedVersion' => $version($invoice)] + $apply, 409);

// --- changing the term or the holidays never changes the issued document ---
$changed = ['name' => 'Entrada + 30/60', 'definition' => ['installments' => [['days' => 90, 'shareBps' => 10000]]], 'active' => false, 'expectedVersion' => 1];
$t->check('change the term', $a, 'PUT', $base . '/payment-terms/' . $term['id'], $changed, 200, static fn(array $r): bool => $r['version'] === 2 && !$r['active']);
$t->check('a stale term is refused', $a, 'PUT', $base . '/payment-terms/' . $term['id'], $changed, 409, $code('payment_term_changed'));
$t->check('clear the holidays', $a, 'PUT', $base . '/holidays', ['holidays' => []], 200);
$t->check('the document is the same', $a, 'GET', $path . '/terms', null, 200, static fn(array $r): bool => $r['installments'] === $before['installments']
    && $r['discount'] === $before['discount'] && $r['late'] === null);
$t->check('without late charges there is nothing to decide', $a, 'POST', $path . '/late-charges', ['action' => 'waive', 'on' => '2026-01-01', 'expectedMinor' => 1,
    'reason' => 'x'], 409, $code('late_charges_off'));
$other = $draft('OFF', '2027-01-04', 100);
$t->check('an inactive term is not available', $a, 'PUT', $base . '/invoices/' . $other . '/terms', ['expectedVersion' => $version($other)] + $apply, 404,
    $code('payment_term_not_found'));

// --- late charges, counted from today in the workspace's time zone ---
$today = (string)$t->check('today', $a, 'GET', $path . '/terms', null, 200)['on'];
$day = static fn(int $offset): string => gmdate('Y-m-d', strtotime($today . ' UTC') + $offset * 86400);
$late = $t->check('a term with late charges', $a, 'POST', $base . '/payment-terms', ['name' => 'Com encargos', 'definition' => ['businessDays' => 'none',
    'installments' => [['days' => 10, 'shareBps' => 10000]], 'late' => ['graceDays' => 0, 'fineBps' => 200, 'monthlyInterestBps' => 100]]], 201);
$overdue = $draft('LATE', $day(-40), 100000);
$path = $base . '/invoices/' . $overdue;
$t->check('apply it', $a, 'PUT', $path . '/terms', ['termId' => $late['id'], 'expectedVersion' => $version($overdue)], 200);
$t->check('issue it', $a, 'POST', $path . '/issue', [], 200);
$t->checkModule('pay a part 15 days late', $a, $app, 'POST', $path . '/cash-payments', ['bankAccountId' => (int)$chart['1000'], 'counterAccountId' => (int)$chart['4000'],
    'amountMinor' => 60000, 'paidOn' => $day(-15), 'operationKey' => 'terms-late-' . $tag], 201);
$obligations = static fn(): int => count($t->checkModule('titles', $a, 'librefinance_obligations', 'GET', $base . '/obligations', null, 200)['obligations']);
$titles = $obligations();
$t->check('the preview 30 days late', $a, 'GET', $path . '/terms?on=' . $day(0), null, 200, static fn(array $r): bool => $r['late']['pendingFineMinor'] === 2000
    && $r['late']['pendingInterestMinor'] === 700 && $r['late']['decisions'] === [] && $r['installments'][0]['paidMinor'] === 60000 && $r['installments'][0]['overdue']);
$t->record('the preview creates nothing', $obligations() === $titles, '');
$waive = ['action' => 'waive', 'on' => $day(-15), 'expectedMinor' => 2500, 'reason' => 'Acordo com o cliente'];
$t->check('a waiver needs a reason', $a, 'POST', $path . '/late-charges', ['reason' => ' '] + $waive, 422, $code('reason_required'));
$t->check('another amount is refused', $a, 'POST', $path . '/late-charges', ['expectedMinor' => 2501] + $waive, 409, $code('late_charge_changed'));
$t->check('a future day is refused', $a, 'POST', $path . '/late-charges', ['on' => $day(3)] + $waive, 422, $code('late_charge_future'));

// --- access ---
$t->check('an outsider reads no terms', $b, 'GET', $base . '/payment-terms', null, 404, $code('space_not_found'));
$t->check('nor the document', $b, 'GET', $path . '/terms', null, 404, $code('space_not_found'));
$t->check('nor decides', $b, 'POST', $path . '/late-charges', $waive, 404, $code('space_not_found'));
$foreign = (int)$t->check('another workspace', $a, 'POST', '/spaces', ['name' => 'Other ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$t->check('its modules', $a, 'GET', '/spaces/' . $foreign . '/modules', null, 200);
$t->check('does not know the document', $a, 'GET', '/spaces/' . $foreign . '/invoices/' . $overdue . '/terms', null, 404, $code('invoice_not_found'));
$t->check('nor the term', $a, 'PUT', '/spaces/' . $foreign . '/payment-terms/' . $late['id'], ['expectedVersion' => 1] + $changed, 404, $code('payment_term_not_found'));
$t->check('an operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->check('reads', $b, 'GET', $path . '/terms', null, 200);
$t->check('does not define terms', $b, 'POST', $base . '/payment-terms', ['name' => 'x', 'definition' => $definition], 403, $code('permission_denied'));
$t->check('nor holidays', $b, 'PUT', $base . '/holidays', ['holidays' => []], 403, $code('permission_denied'));
$t->check('nor waives', $b, 'POST', $path . '/late-charges', $waive, 403, $code('permission_denied'));

$t->check('waive what accrued until the payment', $a, 'POST', $path . '/late-charges', $waive, 200, static fn(array $r): bool => $r['late']['pendingFineMinor'] === 0
    && $r['late']['pendingInterestMinor'] === 0 && $r['late']['decisions'][0]['reason'] === 'Acordo com o cliente');
$t->check('it is not waived twice', $a, 'POST', $path . '/late-charges', $waive, 409, $code('late_charge_nothing_due'));
$result = $t->check('charge what accrued since', $a, 'POST', $path . '/late-charges', ['action' => 'charge', 'on' => $day(0), 'expectedMinor' => 200], 200,
    static fn(array $r): bool => count($r['late']['decisions']) === 2 && $r['late']['decisions'][1]['obligationId'] > 0);
$t->checkModule('as a separate receivable', $a, 'librefinance_obligations', 'GET', $base . '/obligations/' . $result['late']['decisions'][1]['obligationId'], null, 200,
    static fn(array $r): bool => $r['obligation']['amount_minor'] === 200 && $r['obligation']['kind'] === 'receivable' && $r['obligation']['status'] === 'open');
$t->checkModule('the document did not change', $a, $app, 'GET', $path, null, 200, static fn(array $r): bool => $r['invoice']['total_minor'] === 100000
    && $r['invoice']['paid_minor'] === 60000);
$t->finish();
