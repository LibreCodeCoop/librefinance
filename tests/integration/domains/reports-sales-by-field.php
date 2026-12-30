<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Sales by the value of an invoice field, such as the salesperson (#613). Expected values are
 * calculated by hand from the synthetic invoices and payments created here.
 */
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_invoicing';
$reports = 'librefinance_reports';
$tag = bin2hex(random_bytes(4));
$error = static fn(string $code): callable => static fn(array $v): bool => ($v['error'] ?? null) === $code;

$base = '/spaces/' . (int)$t->check('create workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic sales by field ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$otherBase = '/spaces/' . (int)$t->check('create another workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic other ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$chart = [];
foreach ($t->check('read the chart', $a, 'GET', $base . '/accounts', null, 200)['accounts'] as $row) {
    $chart[$row['code']] = (int)$row['id'];
}
$contact = (int)$t->check('create a customer', $a, 'POST', $base . '/contacts', ['name' => 'Synthetic customer', 'kind' => 'both'], 201)['id'];
$field = static fn(string $where, string $kind, string $key, string $type, array $options = []): int => (int)$t->check('create field ' . $key, $a, 'POST',
    $where . '/custom-fields/' . $kind, ['key' => $key, 'label' => 'Vendedor ' . $key, 'type' => $type, 'options' => $options], 201)['id'];
$seller = $field($base, 'invoice', 'seller', 'select', ['Ana', 'Bia']);
$bySeller = $field($base, 'bill', 'buyer', 'select', ['Ana', 'Bia']);
$number = $field($base, 'invoice', 'score', 'integer');
$foreign = $field($otherBase, 'invoice', 'seller', 'select', ['Ana']);

$invoice = static function (string $name, string $issueOn, int $minor, ?string $who) use ($t, $a, $app, $base, $contact, $seller, $tag): int {
    $id = (int)$t->checkModule('create ' . $name, $a, $app, 'POST', $base . '/invoices', ['number' => $name . '-' . $tag, 'kind' => 'invoice',
        'contactId' => $contact, 'issueOn' => $issueOn, 'dueOn' => '2026-12-10', 'country' => 'BR',
        'lines' => [['description' => 'Synthetic', 'quantity' => 1, 'unitPriceMinor' => $minor, 'taxRuleId' => null]],
        'customFields' => $who === null ? [] : [(string)$seller => $who]], 201)['id'];
    $t->checkModule('issue ' . $name, $a, $app, 'POST', $base . '/invoices/' . $id . '/issue', [], 200);
    return $id;
};
$pay = static fn(string $name, int $id, int $minor, string $date): array => $t->checkModule('pay ' . $name, $a, $app, 'POST',
    $base . '/invoices/' . $id . '/cash-payments', ['bankAccountId' => $chart['1000'], 'counterAccountId' => $chart['4000'],
        'amountMinor' => $minor, 'paidOn' => $date, 'operationKey' => 'by-field:' . $name . ':' . $tag], 201);

$ana1 = $invoice('A1', '2026-11-03', 100001, 'Ana');
$ana2 = $invoice('A2', '2026-11-20', 50000, 'Ana');
$bia = $invoice('B1', '2026-11-10', 30000, 'Bia');
$old = $invoice('B0', '2026-10-15', 7000, 'Bia');
$none = $invoice('N1', '2026-11-12', 900, null);
$gone = $invoice('C1', '2026-11-13', 4000, 'Ana');
$t->checkModule('cancel C1', $a, $app, 'POST', $base . '/invoices/' . $gone . '/cancel', ['reason' => 'Synthetic', 'expectedVersion' => (int)$t->request($a, 'GET', $base . '/invoices/' . $gone)['body']['invoice']['version']], 200);
$draft = (int)$t->checkModule('a draft', $a, $app, 'POST', $base . '/invoices', ['number' => 'D1-' . $tag, 'kind' => 'invoice', 'contactId' => $contact,
    'issueOn' => '2026-11-05', 'dueOn' => '2026-12-10', 'country' => 'BR', 'customFields' => [(string)$seller => 'Ana'],
    'lines' => [['description' => 'Synthetic', 'quantity' => 1, 'unitPriceMinor' => 77, 'taxRuleId' => null]]], 201)['id'];
$pay('part', $ana1, 40000, '2026-11-25');
$pay('next', $ana1, 60001, '2026-12-02');
$pay('old', $old, 7000, '2026-11-05');
$wrong = $pay('wrong', $bia, 30000, '2026-11-15');
$allocations = $t->request($a, 'GET', $base . '/invoices/' . $bia)['body']['allocations'];

$url = static fn(string $from, string $through, int $id = 0, string $extra = '', string $where = ''): string =>
    ($where ?: $base) . '/sales-by-field' . $extra . (str_contains($extra, '?') ? '&' : '?') . 'fieldId=' . ($id ?: $seller) . '&from=' . $from . '&through=' . $through;
$group = static function (array $v, ?string $value): ?array {
    foreach ($v['groups'] as $row) {
        if ($row['value'] === $value) {
            return [$row['invoiceCount'], $row['invoicedMinor'], $row['cancelledMinor'], $row['receivedMinor'], $row['openMinor']];
        }
    }
    return null;
};
$november = $t->checkModule('November by salesperson', $a, $reports, 'GET', $url('2026-11-01', '2026-11-30'), null, 200, static fn(array $v): bool =>
    $group($v, 'Ana') === [2, 150001, 4000, 40000, 50000] && $group($v, 'Bia') === [1, 30000, 0, 37000, 0] && $group($v, null) === [1, 900, 0, 0, 900]
    && count($v['groups']) === 3 && end($v['groups'])['value'] === null);
$t->checkModule('December only received', $a, $reports, 'GET', $url('2026-12-01', '2026-12-31'), null, 200,
    static fn(array $v): bool => $group($v, 'Ana') === [0, 0, 0, 60001, 0] && count($v['groups']) === 1);

// Everything together equals the invoices and their payments.
$all = $t->request($a, 'GET', $url('2026-01-01', '2026-12-31'), null)['body'];
$paid = 0;
$total = 0;
foreach ([$ana1, $ana2, $bia, $old, $none] as $id) {
    $row = $t->request($a, 'GET', $base . '/invoices/' . $id)['body']['invoice'];
    $paid += (int)$row['paid_minor'];
    $total += (int)$row['total_minor'];
}
$t->record('the year matches invoices and payments', array_sum(array_column($all['groups'], 'receivedMinor')) === $paid
    && array_sum(array_column($all['groups'], 'invoicedMinor')) === $total && $paid === 137001, json_encode($all));

// Detail and export add up to the totals.
$sum = static fn(array $rows, string $column): int => array_sum(array_column($rows, $column));
$t->checkModule('the invoices of one salesperson', $a, $reports, 'GET', $url('2026-11-01', '2026-11-30', 0, '/detail?value=' . rawurlencode('"Ana"')), null, 200,
    static fn(array $v): bool => array_column($v['items'], 'invoiceId') === [$ana1, $ana2, $gone] && $sum($v['items'], 'invoicedMinor') === 150001
        && $sum($v['items'], 'receivedMinor') === 40000 && $v['items'][0]['contactName'] === 'Synthetic customer' && $v['nextAfterId'] === null);
$t->checkModule('the invoices without one', $a, $reports, 'GET', $url('2026-11-01', '2026-11-30', 0, '/detail?value=null'), null, 200,
    static fn(array $v): bool => array_column($v['items'], 'invoiceId') === [$none]);
$t->checkModule('the export has them all', $a, $reports, 'GET', $url('2026-11-01', '2026-11-30', 0, '/export'), null, 200,
    static fn(array $v): bool => $sum($v['items'], 'invoicedMinor') === $sum($november['groups'], 'invoicedMinor')
        && $sum($v['items'], 'receivedMinor') === $sum($november['groups'], 'receivedMinor') && !in_array($draft, array_column($v['items'], 'invoiceId'), true));

// A reversed payment comes back on the day of the reversal; the closed month keeps its value.
$t->checkModule('reverse the wrong payment', $a, $app, 'POST', $base . '/invoices/' . $bia . '/allocations/' . (int)$allocations[0]['id'] . '/reverse',
    ['reason' => 'Synthetic mistake', 'operationKey' => 'by-field:reverse:' . $tag], 200);
$t->checkModule('November keeps what was received in it', $a, $reports, 'GET', $url('2026-11-01', '2026-11-30'), null, 200,
    static fn(array $v): bool => $group($v, 'Bia') === [1, 30000, 0, 37000, 30000]);
$today = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
$t->checkModule('and the reversal is on its own day', $a, $reports, 'GET', $url('2026-12-03', $today), null, 200,
    static fn(array $v): bool => $group($v, 'Bia') === [0, 0, 0, -30000, 0]);

// Refusals.
$t->checkModule('a number is not a group', $a, $reports, 'GET', $url('2026-11-01', '2026-11-30', $number), null, 404, $error('custom_field_not_found'));
$t->checkModule('nor a field of purchases', $a, $reports, 'GET', $url('2026-11-01', '2026-11-30', $bySeller), null, 404, $error('custom_field_not_found'));
$t->checkModule('nor a field of another workspace', $a, $reports, 'GET', $url('2026-11-01', '2026-11-30', $foreign), null, 404, $error('custom_field_not_found'));
$t->checkModule('an inverted period', $a, $reports, 'GET', $url('2026-11-30', '2026-11-01'), null, 422, $error('invalid_period'));
$t->checkModule('an invalid date', $a, $reports, 'GET', $url('2026-11-31', '2026-12-01'), null, 422, $error('invalid_date'));
foreach (['', '/detail', '/export'] as $extra) {
    $t->checkModule('an outsider gets nothing' . $extra, $b, $reports, 'GET', $url('2026-11-01', '2026-11-30', 0, $extra), null, 404, $error('space_not_found'));
}
$t->check('grant viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('a viewer reads it', $b, $reports, 'GET', $url('2026-11-01', '2026-11-30'), null, 200);
$t->checkModule('but does not export', $b, $reports, 'GET', $url('2026-11-01', '2026-11-30', 0, '/export'), null, 403, $error('permission_denied'));
$t->finish();
