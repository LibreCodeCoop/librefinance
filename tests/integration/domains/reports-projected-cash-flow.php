<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Projected cash flow: open titles and drafts by due date. Every expected
// value is hand calculated from the synthetic data created here.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$reportApp = 'librefinance_reports';
$titleApp = 'librefinance_obligations';
$docApp = 'librefinance_invoicing';
$tag = bin2hex(random_bytes(6));
$space = $t->check('create space for projected cash flow', $a, 'POST', '/spaces',
    ['name' => 'Synthetic projection ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . (int)$space['id'];
// The projection only looks forward from today, so every date is relative to it.
$now = new DateTimeImmutable(gmdate('Y-m-d'), new DateTimeZone('UTC'));
$today = $now->format('Y-m-d');
$m0 = $now->modify('first day of this month');
$m1 = $m0->modify('+1 month');
$m2 = $m0->modify('+2 months');
$day = static fn(DateTimeImmutable $d, int $plus): string => $d->modify('+' . $plus . ' days')->format('Y-m-d');
$path = $base . '/projected-cash-flow?months=3';

$t->checkModule('empty projection is zero and marked as forecast', $a, $reportApp, 'GET', $path, null, 200,
    static fn(array $v): bool => ($v['openingMinor'] ?? null) === 0
        && ($v['closingMinor'] ?? null) === 0 && ($v['overdueItemsTruncated'] ?? true) === false
        && array_column($v['months'] ?? [], 'month') === [$m0->format('Y-m'), $m1->format('Y-m'), $m2->format('Y-m')]
        && ($v['through'] ?? null) === $m2->modify('last day of this month')->format('Y-m-d')
        && ($v['asOf'] ?? null) === $today
        && ($v['items'] ?? null) === []
        && ($v['isForecast'] ?? false) === true);

$chart = [];
foreach ($t->check('read chart', $a, 'GET', $base . '/accounts', null, 200)['accounts'] as $acc) {
    $chart[(string)$acc['code']] = (int)$acc['id'];
}
$t->check('bank receipt today', $a, 'POST', $base . '/journals',
    ['debitId' => $chart['1000'], 'creditId' => $chart['4000'], 'amountMinor' => 10000,
        'date' => $today, 'memo' => 'Synthetic opening', 'externalKey' => 'pcf:' . $tag . ':open'], 201);

$contact = $t->check('create contact', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic client ' . $tag, 'kind' => 'both'], 201);
$cId = (int)$contact['id'];
$title = static function (string $label, string $kind, int $amount, string $due) use ($t, $a, $titleApp, $base, $tag, $cId, $now): int {
    $row = $t->checkModule('title ' . $label, $a, $titleApp, 'POST', $base . '/obligations', [
        'kind' => $kind, 'description' => 'Synthetic ' . $label, 'amountMinor' => $amount,
        'issuedOn' => $now->modify('-30 days')->format('Y-m-d'), 'dueOn' => $due, 'reference' => 'PCF-' . $label . '-' . $tag,
        'contactId' => $cId], 201);
    return (int)$row['id'];
};
$settle = static function (string $label, int $id, int $amount) use ($t, $a, $titleApp, $base, $tag, $today): void {
    $t->checkModule('settle ' . $label, $a, $titleApp, 'POST', $base . '/obligations/' . $id . '/settlements',
        ['amountMinor' => $amount, 'paidOn' => $today, 'operationKey' => 'pcf:' . $label . ':' . $tag], 201);
};
$title('this-month', 'receivable', 10000, $today);
$r2 = $title('next-month-partial', 'receivable', 20000, $day($m1, 14));
$settle('next-month-partial', $r2, 5000);
$r3 = $title('overdue', 'receivable', 3000, $now->modify('-10 days')->format('Y-m-d'));
$title('supplier', 'payable', 7000, $day($m1, 4));
$paid = $title('paid', 'receivable', 4000, $today);
$settle('paid', $paid, 4000);
$cancelled = $title('cancelled', 'receivable', 6000, $today);
$t->checkModule('cancel unpaid title', $a, $titleApp, 'POST', $base . '/obligations/' . $cancelled . '/cancel', null, 200);
$title('beyond-horizon', 'payable', 500, $day($m0->modify('+7 months'), 0));

$doc = static function (string $label, string $kind, int $amount, string $due) use ($t, $a, $docApp, $base, $tag, $cId, $today): int {
    $row = $t->checkModule('draft ' . $label, $a, $docApp, 'POST', $base . '/invoices', [
        'number' => 'PCF-' . $label . '-' . $tag, 'kind' => $kind, 'contactId' => $cId,
        'issueOn' => $today, 'dueOn' => $due, 'country' => 'BR',
        'lines' => [['description' => 'Synthetic ' . $label, 'quantity' => 1,
            'unitPriceMinor' => $amount, 'taxRuleId' => null]]], 201,
        static fn(array $v): bool => ($v['status'] ?? null) === 'draft');
    return (int)$row['id'];
};
$doc('draft-bill', 'bill', 1000, $day($m1, 19));
$doc('draft-sale', 'invoice', 5000, $day($m2, 9));
$issued = $doc('issued-sale', 'invoice', 8000, $day($m2, 0));
$t->checkModule('issue sale becomes a receivable title', $a, $docApp, 'POST',
    $base . '/invoices/' . $issued . '/issue', null, 200,
    static fn(array $v): bool => ($v['status'] ?? null) === 'issued');

$tomorrow = $now->modify('+1 day')->format('Y-m-d');
$realized = $t->checkModule('realized bank balance through today', $a, $reportApp, 'GET',
    $base . '/cash-flow?from=' . $tomorrow . '&through=' . $tomorrow, null, 200);
$opening = (int)($realized['openingMinor'] ?? -1);
$t->record('settling titles posts nothing to the bank, so the opening is the receipt', $opening === 10000,
    'opening ' . $opening, $realized);

$month = static fn(array $v, int $i): array => $v['months'][$i] ?? [];
$t->checkModule('projection by due month with drafts apart and overdue outside the balance',
    $a, $reportApp, 'GET', $path, null, 200,
    static function (array $v) use ($opening, $month, $r3): bool {
        $dec = $month($v, 0);
        $jan = $month($v, 1);
        $feb = $month($v, 2);
        $overdueIds = array_column(array_filter($v['items'] ?? [],
            static fn(array $i): bool => $i['period'] === 'overdue'), 'id');
        return ($v['openingMinor'] ?? null) === $opening
            && ($v['draftsAvailable'] ?? false) === true
            && ($v['overdue']['receivableMinor'] ?? null) === 3000
            && ($v['overdue']['count'] ?? null) === 1
            && $overdueIds === [$r3]
            && ($dec['receivableMinor'] ?? null) === 10000 && ($dec['netMinor'] ?? null) === 10000
            && ($dec['balanceMinor'] ?? null) === $opening + 10000
            && ($jan['receivableMinor'] ?? null) === 15000 && ($jan['payableMinor'] ?? null) === 7000
            && ($jan['draftPayableMinor'] ?? null) === 1000 && ($jan['netMinor'] ?? null) === 7000
            && ($feb['receivableMinor'] ?? null) === 8000 && ($feb['draftReceivableMinor'] ?? null) === 5000
            && ($feb['netMinor'] ?? null) === 13000
            && ($v['inflowMinor'] ?? null) === 38000 && ($v['outflowMinor'] ?? null) === 8000
            && ($v['closingMinor'] ?? null) === $opening + 30000
            && count($v['items'] ?? []) === 7
            && count(array_filter($v['items'], static fn(array $i): bool =>
                $i['source'] === 'title' && $i['contactName'] !== null)) === 5;
    });
$t->checkModule('projection without drafts counts titles only', $a, $reportApp, 'GET',
    $path . '&includeDrafts=false', null, 200,
    static fn(array $v): bool => ($v['includeDrafts'] ?? true) === false
        && ($month($v, 1)['netMinor'] ?? null) === 8000
        && ($month($v, 2)['netMinor'] ?? null) === 8000
        && ($month($v, 2)['draftReceivableMinor'] ?? null) === 0
        && ($v['closingMinor'] ?? null) === $opening + 26000
        && count(array_filter($v['items'] ?? [], static fn(array $i): bool => $i['source'] === 'draft')) === 0);
$t->checkModule('invalid month count rejected', $a, $reportApp, 'GET',
    $base . '/projected-cash-flow?months=0', null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_period');
$t->checkModule('too long horizon rejected', $a, $reportApp, 'GET',
    $base . '/projected-cash-flow?months=25', null, 422);
$t->checkModule('past reference date rejected', $a, $reportApp, 'GET',
    $base . '/projected-cash-flow?asOf=' . $now->modify('-1 day')->format('Y-m-d'), null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_date');
$t->checkModule('invalid reference date rejected', $a, $reportApp, 'GET',
    $base . '/projected-cash-flow?asOf=2026-02-30', null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_date');
$t->checkModule('default reference date is today', $a, $reportApp, 'GET',
    $base . '/projected-cash-flow', null, 200,
    static fn(array $v): bool => ($v['asOf'] ?? null) === $today && count($v['months'] ?? []) === 6);
$t->checkModule('outsider cannot read the projection', $b, $reportApp, 'GET', $path, null, 404);
$t->finish();
