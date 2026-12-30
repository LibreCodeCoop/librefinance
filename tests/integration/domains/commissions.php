<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Commissions of salespeople (#647): rules, monthly closing, payable, adjustments and who sees them.
 * Expected amounts are calculated by hand from the synthetic invoices created here.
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
$today = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d');
$ago = static fn(int $months): string => (new DateTimeImmutable('first day of this month', new DateTimeZone('UTC')))->modify('-' . $months . ' months')->format('Y-m');
[$first, $second, $now] = [$ago(3), $ago(2), $ago(0)];
$due = (new DateTimeImmutable($today))->modify('+20 days')->format('Y-m-d');

$base = '/spaces/' . (int)$t->check('create workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic commissions ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$other = '/spaces/' . (int)$t->check('create another workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic other ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$chart = [];
foreach ($t->check('read the chart', $a, 'GET', $base . '/accounts', null, 200)['accounts'] as $row) {
    $chart[$row['code']] = (int)$row['id'];
}
$contact = static fn(string $where, string $name): int => (int)$t->check('create contact ' . $name, $a, 'POST', $where . '/contacts', ['name' => $name, 'kind' => 'both'], 201)['id'];
$customer = $contact($base, 'Synthetic customer');
$anaContact = $contact($base, 'Ana Synthetic');
$biaContact = $contact($base, 'Bia Synthetic');
$foreignContact = $contact($other, 'Foreign');
$seller = (int)$t->check('create the salesperson field', $a, 'POST', $base . '/custom-fields/invoice',
    ['key' => 'seller', 'label' => 'Vendedor', 'type' => 'select', 'options' => ['Ana', 'Bia']], 201)['id'];
$note = (int)$t->check('create a text field', $a, 'POST', $base . '/custom-fields/invoice', ['key' => 'note', 'label' => 'Nota', 'type' => 'text'], 201)['id'];
$foreignField = (int)$t->check('create a foreign field', $a, 'POST', $other . '/custom-fields/invoice',
    ['key' => 'seller', 'label' => 'Vendedor', 'type' => 'select', 'options' => ['Ana']], 201)['id'];

// The plan.
$plan = $base . '/commission-plan';
$t->checkModule('a rule needs the field first', $a, $app, 'POST', $plan . '/rules', ['basis' => 'received', 'rateBps' => 100, 'startsMonth' => $first], 422, $error('commission_field_required'));
$t->checkModule('a text field does not name a salesperson', $a, $app, 'PUT', $plan, ['fieldId' => $note], 404, $error('custom_field_not_found'));
$t->checkModule('nor a field of another workspace', $a, $app, 'PUT', $plan, ['fieldId' => $foreignField], 404, $error('custom_field_not_found'));
$t->checkModule('choose the field', $a, $app, 'PUT', $plan, ['fieldId' => $seller], 200, static fn(array $v): bool => $v['fieldId'] === $seller && $v['options'] === ['Ana', 'Bia']);
$rule = static fn(string $name, array $values, int $status = 201, ?callable $check = null): array => $t->checkModule($name, $a, $app, 'POST', $plan . '/rules',
    $values + ['basis' => 'received', 'startsMonth' => $first], $status, $check);
$rule('5% of what Ana receives', ['value' => '"Ana"', 'rateBps' => 500]);
$rule('10% of courses, when invoiced', ['value' => '"Ana"', 'product' => 'Curso', 'basis' => 'invoiced', 'rateBps' => 1000]);
$rules = $rule('2% for everyone, when invoiced', ['rateBps' => 200, 'basis' => 'invoiced'])['rules'];
$rule('a rate above 100%', ['rateBps' => 10001], 422, $error('invalid_commission_rate'));
$rule('an unknown basis', ['rateBps' => 100, 'basis' => 'profit'], 422, $error('invalid_commission_rule'));
$rule('an invalid month', ['rateBps' => 100, 'startsMonth' => '2026-13'], 422, $error('invalid_month'));
$rule('a number is not a salesperson of a list', ['rateBps' => 100, 'value' => '7'], 422, $error('invalid_commission_person'));
$person = static fn(string $name, string $value, ?int $id, int $status = 200, ?callable $check = null): array => $t->checkModule($name, $a, $app, 'PUT', $plan . '/people',
    ['value' => $value, 'contactId' => $id], $status, $check);
$person('a contact of another workspace is refused', '"Ana"', $foreignContact, 404, $error('contact_not_found'));

// Sales of the first month.
$invoice = static function (string $name, string $issueOn, string $who, array $lines) use ($t, $a, $app, $base, $customer, $seller, $tag): int {
    $id = (int)$t->checkModule('create ' . $name, $a, $app, 'POST', $base . '/invoices', ['number' => $name . '-' . $tag, 'kind' => 'invoice', 'contactId' => $customer,
        'issueOn' => $issueOn, 'dueOn' => $issueOn, 'country' => 'BR', 'customFields' => [(string)$seller => $who], 'lines' => array_map(static fn(array $l): array =>
            ['description' => $l[0], 'quantity' => 1, 'unitPriceMinor' => $l[1], 'taxRuleId' => null], $lines)], 201)['id'];
    $t->checkModule('issue ' . $name, $a, $app, 'POST', $base . '/invoices/' . $id . '/issue', [], 200);
    return $id;
};
$pay = static fn(string $name, int $id, int $minor, string $date): array => $t->checkModule('pay ' . $name, $a, $app, 'POST',
    $base . '/invoices/' . $id . '/cash-payments', ['bankAccountId' => $chart['1000'], 'counterAccountId' => $chart['4000'],
        'amountMinor' => $minor, 'paidOn' => $date, 'operationKey' => 'commission:' . $name . ':' . $tag], 201);
$mixed = $invoice('M', $first . '-05', 'Ana', [['Hora', 100001], ['curso', 50000]]); // total 1500.01
$pay('half', $mixed, 75000, $first . '-20');
$bia = $invoice('B', $first . '-06', 'Bia', [['Hora', 30000]]);
$biaGone = $invoice('BC', $first . '-07', 'Bia', [['Hora', 40000]]);
$draft = $t->checkModule('a draft does not count', $a, $app, 'POST', $base . '/invoices', ['number' => 'D-' . $tag, 'kind' => 'invoice', 'contactId' => $customer,
    'issueOn' => $first . '-08', 'dueOn' => $first . '-08', 'country' => 'BR', 'customFields' => [(string)$seller => 'Bia'],
    'lines' => [['description' => 'Hora', 'quantity' => 1, 'unitPriceMinor' => 99, 'taxRuleId' => null]]], 201);

$of = static function (array $v, string $who): ?array {
    foreach ($v['people'] as $row) {
        if ($row['value'] === $who) {
            return $row;
        }
    }
    return null;
};
$url = static fn(string $month): string => $base . '/commissions?month=' . $month;
// Hours: 100001 × 75000 ÷ 150001 = 50000.17 -> 50000 × 5% = 2500. Course: 50000 × 10% = 5000.
$open = $t->checkModule('the open month shows sales and rules', $a, $app, 'GET', $url($first), null, 200, static function (array $v) use ($of, $rules, $first): bool {
    $lines = $of($v, 'Ana')['lines'];
    return $v['canClose'] === true && count($lines) === 2 && $of($v, 'Ana')['linesMinor'] === 7500 && $of($v, 'Ana')['status'] === 'open'
        && [$lines[0]['product'], $lines[0]['baseMinor'], $lines[0]['rateBps'], $lines[0]['ruleId'], $lines[0]['commissionMinor']] === ['curso', 50000, 1000, $rules[1]['id'], 5000]
        && [$lines[1]['basis'], $lines[1]['sourceOn'], $lines[1]['baseMinor'], $lines[1]['ruleId'], $lines[1]['commissionMinor']] === ['received', $first . '-20', 50000, $rules[0]['id'], 2500]
        && $of($v, 'Bia')['linesMinor'] === 1400;
});
$t->checkModule('nothing was sold before', $a, $app, 'GET', $url($ago(4)), null, 200, static fn(array $v): bool => $v['people'] === []);

// Closing.
$closeUrl = $base . '/commissions/closings';
$close = static fn(string $name, string $month, string $who, string $hash, int $status = 201, ?callable $check = null): array => $t->checkModule($name, $a, $app, 'POST', $closeUrl,
    ['month' => $month, 'value' => json_encode($who), 'previewHash' => $hash, 'dueOn' => $due], $status, $check);
$close('a payable needs a contact', $first, 'Ana', $of($open, 'Ana')['previewHash'], 422, $error('commission_person_required'));
$t->checkModule('and nothing was closed', $a, $app, 'GET', $url($first), null, 200, static fn(array $v): bool => $of($v, 'Ana')['status'] === 'open');
$person('Ana is paid', '"Ana"', $anaContact);
$person('Bia is paid', '"Bia"', $biaContact);
$close('the amounts must be the ones reviewed', $first, 'Ana', $of($open, 'Ana')['previewHash'], 409, $error('commission_preview_changed'));
$open = $t->request($a, 'GET', $url($first))['body'];
$close('the current month stays open', $now, 'Ana', 'x', 422, $error('commission_month_open'));
$closed = $close('close Ana', $first, 'Ana', $of($open, 'Ana')['previewHash'], 201,
    static fn(array $v): bool => $of($v, 'Ana')['status'] === 'closed' && $of($v, 'Ana')['obligationId'] > 0 && $of($v, 'Ana')['payableMinor'] === 7500);
$close('close Bia', $first, 'Bia', $of($open, 'Bia')['previewHash']);
$close('a month closes once', $first, 'Ana', $of($open, 'Ana')['previewHash'], 409, $error('commission_month_closed'));
$payable = static fn(int $id): ?array => array_column($t->request($a, 'GET', $base . '/obligations')['body']['obligations'] ?? [], null, 'id')[$id] ?? null;
$created = $payable($of($closed, 'Ana')['obligationId']);
$t->record('the payable has the amount and the contact', $created !== null && (int)$created['amount_minor'] === 7500 && $created['kind'] === 'payable'
    && (int)$created['contact_id'] === $anaContact && !str_contains((string)$created['description'], 'Ana'), json_encode($created));

// Later changes never reach the closed month.
$frozen = $t->request($a, 'GET', $url($first))['body']['people'];
$rule('no rule inside a closed month', ['rateBps' => 9000], 409, $error('commission_month_closed'));
$t->checkModule('no rule ends inside a closed month', $a, $app, 'POST', $plan . '/rules/' . $rules[0]['id'] . '/end', ['endsMonth' => $ago(4)], 409, $error('commission_month_closed'));
$t->checkModule('the field stays', $a, $app, 'PUT', $plan, ['fieldId' => $note], 409, $error('commission_field_in_use'));
$rule('a new rate from the next month', ['value' => '"Ana"', 'rateBps' => 2000, 'startsMonth' => $second]);
$t->checkModule('end the course rule', $a, $app, 'POST', $plan . '/rules/' . $rules[1]['id'] . '/end', ['endsMonth' => $second], 200);
$t->checkModule('it ends once', $a, $app, 'POST', $plan . '/rules/' . $rules[1]['id'] . '/end', ['endsMonth' => $second], 409, $error('commission_rule_ended'));
$allocation = (int)$t->request($a, 'GET', $base . '/invoices/' . $mixed)['body']['allocations'][0]['id'];
$t->checkModule('refund the payment', $a, $app, 'POST', $base . '/invoices/' . $mixed . '/allocations/' . $allocation . '/reverse',
    ['reason' => 'Synthetic refund', 'operationKey' => 'commission:refund:' . $tag], 200);
$t->checkModule('cancel a sale of Bia', $a, $app, 'POST', $base . '/invoices/' . $biaGone . '/cancel', ['reason' => 'Synthetic', 'expectedVersion' => (int)$t->request($a, 'GET', $base . '/invoices/' . $biaGone)['body']['invoice']['version']], 200);
$t->record('the closed month is the same', $t->request($a, 'GET', $url($first))['body']['people'] === $frozen, '');

// Second month: Ana sells 100.00 at 20% and is paid, minus the refund of 25.00. Bia only has the cancellation.
$next = $invoice('N', $second . '-03', 'Ana', [['Hora', 10000]]);
$pay('next', $next, 10000, $second . '-04');
$later = $t->checkModule('the next month shows the adjustments', $a, $app, 'GET', $url($second), null, 200, static function (array $v) use ($of): bool {
    $lines = $of($v, 'Ana')['lines'];
    return array_column($lines, 'commissionMinor') === [-2500, 2000] && $lines[0]['kind'] === 'adjustment' && $lines[0]['baseMinor'] === -50000 && $lines[0]['rateBps'] === 500
        && $of($v, 'Ana')['payableMinor'] === 0 && $of($v, 'Ana')['carryOutMinor'] === -500 && array_column($of($v, 'Bia')['lines'], 'commissionMinor') === [-800];
});
$close('a negative month closes without a payable', $second, 'Ana', $of($later, 'Ana')['previewHash'], 201,
    static fn(array $v): bool => $of($v, 'Ana')['obligationId'] === null && $of($v, 'Ana')['linesMinor'] === -500);
$rest = $invoice('R', $ago(1) . '-02', 'Ana', [['Hora', 10000]]);
$pay('rest', $rest, 10000, $ago(1) . '-02');
$t->checkModule('its balance is deducted once, later', $a, $app, 'GET', $url($ago(1)), null, 200, static fn(array $v): bool =>
    $of($v, 'Ana')['carryInMinor'] === -500 && $of($v, 'Ana')['linesMinor'] === 2000 && $of($v, 'Ana')['payableMinor'] === 1500 && count($of($v, 'Ana')['lines']) === 1);

// Who sees them.
$portal = static fn(int $id): string => '/portal' . $base . '/contacts/' . $id . '/commissions?month=' . $first;
$t->checkModule('an outsider sees nothing', $b, $app, 'GET', $url($first), null, 404, $error('space_not_found'));
$t->check('nor in the portal', $b, 'GET', $portal($anaContact), null, 404, $error('portal_grant_not_found'));
$t->check('give Ana the portal', $a, 'POST', $base . '/portal-grants', ['uid' => $b, 'contactId' => $anaContact], 201);
$t->check('Ana sees only her commissions', $b, 'GET', $portal($anaContact), null, 200,
    static fn(array $v): bool => count($v['people']) === 1 && $v['people'][0]['value'] === 'Ana' && $v['people'][0]['linesMinor'] === 7500 && $v['canClose'] === false);
$t->check('and not the ones of Bia', $b, 'GET', $portal($biaContact), null, 404, $error('portal_grant_not_found'));
$t->checkModule('nor the workspace', $b, $app, 'GET', $url($first), null, 404, $error('space_not_found'));
foreach (['viewer', 'operator'] as $role) {
    $t->check('make a ' . $role, $a, 'POST', $base . '/members', ['uid' => $b, 'role' => $role], 200);
    $t->checkModule('a ' . $role . ' does not read commissions', $b, $app, 'GET', $url($first), null, 403, $error('permission_denied'));
    $t->checkModule('nor the plan', $b, $app, 'GET', $plan, null, 403, $error('permission_denied'));
}
$t->check('make an auditor', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'auditor'], 200);
$t->checkModule('an auditor reads', $b, $app, 'GET', $url($first), null, 200, static fn(array $v): bool => count($v['people']) === 2 && $v['canClose'] === false);
$t->checkModule('but does not close', $b, $app, 'POST', $closeUrl, ['month' => $second, 'value' => '"Bia"', 'previewHash' => 'x', 'dueOn' => $due], 403, $error('permission_denied'));
$t->checkModule('nor change rules', $b, $app, 'POST', $plan . '/rules', ['basis' => 'received', 'rateBps' => 100, 'startsMonth' => $now], 403, $error('permission_denied'));
$t->finish();
