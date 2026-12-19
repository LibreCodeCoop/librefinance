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
$path = $base . '/projected-cash-flow?asOf=2026-12-10&months=3';

$t->checkModule('empty projection is zero and marked as forecast', $a, $reportApp, 'GET', $path, null, 200,
    static fn(array $v): bool => ($v['openingMinor'] ?? null) === 0
        && ($v['closingMinor'] ?? null) === 0
        && array_column($v['months'] ?? [], 'month') === ['2026-12', '2027-01', '2027-02']
        && ($v['through'] ?? null) === '2027-02-28'
        && ($v['items'] ?? null) === []
        && ($v['isForecast'] ?? false) === true);

$chart = [];
foreach ($t->check('read chart', $a, 'GET', $base . '/accounts', null, 200)['accounts'] as $acc) {
    $chart[(string)$acc['code']] = (int)$acc['id'];
}
$t->check('bank receipt before the reference date', $a, 'POST', $base . '/journals',
    ['debitId' => $chart['1000'], 'creditId' => $chart['4000'], 'amountMinor' => 10000,
        'date' => '2026-12-01', 'memo' => 'Synthetic opening', 'externalKey' => 'pcf:' . $tag . ':open'], 201);
$t->check('bank receipt after the reference date', $a, 'POST', $base . '/journals',
    ['debitId' => $chart['1000'], 'creditId' => $chart['4000'], 'amountMinor' => 777,
        'date' => '2026-12-15', 'memo' => 'Synthetic later', 'externalKey' => 'pcf:' . $tag . ':later'], 201);

$contact = $t->check('create contact', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic client ' . $tag, 'kind' => 'both'], 201);
$cId = (int)$contact['id'];
$title = static function (string $label, string $kind, int $amount, string $due) use ($t, $a, $titleApp, $base, $tag, $cId): int {
    $row = $t->checkModule('title ' . $label, $a, $titleApp, 'POST', $base . '/obligations', [
        'kind' => $kind, 'description' => 'Synthetic ' . $label, 'amountMinor' => $amount,
        'issuedOn' => '2026-11-01', 'dueOn' => $due, 'reference' => 'PCF-' . $label . '-' . $tag,
        'contactId' => $cId], 201);
    return (int)$row['id'];
};
$settle = static function (string $label, int $id, int $amount) use ($t, $a, $titleApp, $base, $tag): void {
    $t->checkModule('settle ' . $label, $a, $titleApp, 'POST', $base . '/obligations/' . $id . '/settlements',
        ['amountMinor' => $amount, 'paidOn' => '2026-12-05', 'operationKey' => 'pcf:' . $label . ':' . $tag], 201);
};
$r1 = $title('december', 'receivable', 10000, '2026-12-20');
$r2 = $title('january-partial', 'receivable', 20000, '2027-01-15');
$settle('january-partial', $r2, 5000);
$r3 = $title('overdue', 'receivable', 3000, '2026-11-30');
$title('supplier', 'payable', 7000, '2027-01-05');
$paid = $title('paid', 'receivable', 4000, '2026-12-25');
$settle('paid', $paid, 4000);
$cancelled = $title('cancelled', 'receivable', 6000, '2026-12-28');
$t->checkModule('cancel unpaid title', $a, $titleApp, 'POST', $base . '/obligations/' . $cancelled . '/cancel', null, 200);
$title('beyond-horizon', 'payable', 500, '2027-06-01');

$doc = static function (string $label, string $kind, int $amount, string $due) use ($t, $a, $docApp, $base, $tag, $cId): int {
    $row = $t->checkModule('draft ' . $label, $a, $docApp, 'POST', $base . '/invoices', [
        'number' => 'PCF-' . $label . '-' . $tag, 'kind' => $kind, 'contactId' => $cId,
        'issueOn' => '2026-12-01', 'dueOn' => $due, 'country' => 'BR',
        'lines' => [['description' => 'Synthetic ' . $label, 'quantity' => 1,
            'unitPriceMinor' => $amount, 'taxRuleId' => null]]], 201,
        static fn(array $v): bool => ($v['status'] ?? null) === 'draft');
    return (int)$row['id'];
};
$doc('draft-bill', 'bill', 1000, '2027-01-20');
$doc('draft-sale', 'invoice', 5000, '2027-02-10');
$issued = $doc('issued-sale', 'invoice', 8000, '2027-02-01');
$t->checkModule('issue sale becomes a receivable title', $a, $docApp, 'POST',
    $base . '/invoices/' . $issued . '/issue', null, 200,
    static fn(array $v): bool => ($v['status'] ?? null) === 'issued');

$realized = $t->checkModule('realized bank balance through the reference date', $a, $reportApp, 'GET',
    $base . '/cash-flow?from=2026-12-11&through=2026-12-11', null, 200);
$opening = (int)($realized['openingMinor'] ?? -1);
$t->record('reference opening excludes the later bank receipt', $opening >= 10000 && $opening < 10777,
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
$t->checkModule('invalid reference date rejected', $a, $reportApp, 'GET',
    $base . '/projected-cash-flow?asOf=2026-02-30', null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_date');
$t->checkModule('default reference date is today', $a, $reportApp, 'GET',
    $base . '/projected-cash-flow', null, 200,
    static fn(array $v): bool => ($v['asOf'] ?? null) === gmdate('Y-m-d') && count($v['months'] ?? []) === 6);
$t->checkModule('outsider cannot read the projection', $b, $reportApp, 'GET', $path, null, 404);
$t->finish();
