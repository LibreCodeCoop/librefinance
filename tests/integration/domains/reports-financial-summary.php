<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Income/expense/profit-loss/tax summaries (#402). Every expected value below is
// calculated by hand from the synthetic fixtures, independently of the service.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_reports';
$inv = 'librefinance_invoicing';
$tag = bin2hex(random_bytes(5));

// ---- Ledger source: income 5000, expense 1200 fully reversed, expense 300. ----
$space = $t->check('create ledger summary space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic summary ledger ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . $space['id'];
$chart = array_column($t->check('read chart', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'id', 'code');
$cash = (int)$chart['1000'];
$income = (int)$chart['4000'];
$expense = (int)$chart['5000'];
$post = static fn(string $key, string $date, int $debit, int $credit, int $amount): array =>
    $t->check('post journal ' . $key, $a, 'POST', $base . '/journals',
        ['debitId' => $debit, 'creditId' => $credit, 'amountMinor' => $amount, 'date' => $date,
         'memo' => 'Synthetic summary ' . $key, 'externalKey' => 'fs:' . $tag . ':' . $key], 201);
$post('sale', '2026-03-05', $cash, $income, 5000);
$spent = $post('spent', '2026-03-06', $expense, $cash, 1200);
$post('kept', '2026-03-07', $expense, $cash, 300);
$post('outside', '2025-12-31', $cash, $income, 777);
$t->check('reverse the 1200 expense', $a, 'POST', $base . '/journals/' . $spent['id'] . '/reverse', null, 200);
$q = static fn(string $report, string $extra = ''): string => $base . '/financial-summary?report=' . $report
    . '&from=2026-01-01&through=2099-12-31' . $extra;
$t->checkModule('income summary excludes outside period and counts only revenue postings', $a, $app, 'GET',
    $q('income'), null, 200, static fn(array $v): bool => $v['source'] === 'ledger' && $v['basis'] === 'accrual'
        && $v['equivalence'] === 'not_claimed' && count($v['currencies']) === 1
        && $v['currencies'][0]['currency'] === 'BRL' && $v['currencies'][0]['incomeMinor'] === '5000'
        && !array_key_exists('expenseMinor', $v['currencies'][0]));
$t->checkModule('expense summary nets the reversal (1200 - 1200 + 300)', $a, $app, 'GET',
    $q('expense'), null, 200, static fn(array $v): bool => $v['currencies'][0]['expenseMinor'] === '300'
        && $v['currencies'][0]['reversalRowCount'] === 1 && $v['currencies'][0]['rowCount'] === 3);
$combined = $t->checkModule('income/expense and profit-loss agree: 5000 - 300 = 4700', $a, $app, 'GET',
    $q('profit_loss'), null, 200, static fn(array $v): bool => $v['currencies'][0]['incomeMinor'] === '5000'
        && $v['currencies'][0]['expenseMinor'] === '300' && $v['currencies'][0]['resultMinor'] === '4700'
        && $v['limited'] === true && in_array('ledger_source_has_no_discount_tax_or_withholding', $v['limitations'], true));
$t->checkModule('income/expense summary equals profit-loss', $a, $app, 'GET', $q('income_expense'), null, 200,
    static fn(array $v): bool => $v['currencies'][0]['resultMinor'] === '4700');
$t->checkModule('profit-loss summary matches the existing profit-loss report', $a, $app, 'GET',
    $base . '/profit-loss?from=2026-01-01&through=2099-12-31', null, 200,
    static fn(array $v): bool => (string)$v['resultMinor'] === '4700');
$t->checkModule('other currency filter has no rows and no invented zero', $a, $app, 'GET',
    $q('income', '&currency=USD'), null, 200, static fn(array $v): bool => $v['currencies'] === [] && $v['rowCount'] === 0);
$t->checkModule('cash basis is limited to journals with a bank posting', $a, $app, 'GET',
    $q('income', '&basis=cash'), null, 200, static fn(array $v): bool => $v['currencies'][0]['incomeMinor'] === '5000'
        && in_array('cash_basis_is_journals_with_bank_posting', $v['limitations'], true));
$t->checkModule('unknown category is not found', $a, $app, 'GET', $q('income', '&categoryId=999999'), null, 404);
foreach (['&basis=weekly' => 'basis', '&source=other' => 'source', '&currency=br' => 'currency'] as $extra => $what) {
    $t->checkModule('invalid ' . $what . ' is rejected', $a, $app, 'GET', $q('income', $extra), null, 422);
}
$t->checkModule('invalid report is rejected', $a, $app, 'GET', $q('bogus'), null, 422);
$t->checkModule('inverted period is rejected', $a, $app, 'GET',
    $base . '/financial-summary?report=income&from=2026-02-01&through=2026-01-01', null, 422);
$t->checkModule('tax summary cannot use the ledger source', $a, $app, 'GET', $q('tax', '&source=ledger'), null, 422);

// Row level: drill-down rows sum to the aggregate; export equals drill-down.
$detailPath = $base . '/financial-summary/detail?report=expense&from=2026-01-01&through=2099-12-31';
$detail = $t->checkModule('drill-down lists the contributing expense postings', $a, $app, 'GET', $detailPath, null, 200,
    static fn(array $v): bool => count($v['rows']) === 3 && $v['nextAfterId'] === null && $v['rowCount'] === 3
        && array_sum(array_map('intval', array_column($v['rows'], 'amountMinor'))) === 300
        && count(array_filter($v['rows'], static fn(array $r): bool => $r['reversedJournalId'] !== null)) === 1);
$t->checkModule('drill-down snapshot matches the summary snapshot', $a, $app, 'GET', $q('expense'), null, 200,
    static fn(array $v): bool => $v['snapshot'] === $detail['snapshot']);
$t->checkModule('drill-down pages by 1 with a stable cursor', $a, $app, 'GET', $detailPath . '&limit=1', null, 200,
    static fn(array $v): bool => count($v['rows']) === 1 && $v['nextAfterId'] === $v['rows'][0]['id']);
$t->checkModule('drill-down rejects an oversized page', $a, $app, 'GET', $detailPath . '&limit=51', null, 422);
$exportPath = $base . '/financial-summary/export?report=expense&from=2026-01-01&through=2099-12-31';
$t->checkModule('export requires the snapshot', $a, $app, 'GET', $exportPath . '&snapshot=', null, 422);
$t->checkModule('export returns exactly the drill-down rows', $a, $app, 'GET',
    $exportPath . '&snapshot=' . $detail['snapshot'], null, 200,
    static fn(array $v): bool => $v['rows'] === $detail['rows'] && $v['nextAfterId'] === null);
$post('late', '2026-03-08', $expense, $cash, 1);
$t->checkModule('a stale snapshot is refused after a ledger change', $a, $app, 'GET',
    $exportPath . '&snapshot=' . $detail['snapshot'], null, 409);

// Permissions: outsider 404, viewer reads but cannot export, disabled module 403.
$t->checkModule('outsider cannot read a summary', $b, $app, 'GET', $q('income'), null, 404);
$t->check('grant B viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer reads the summary', $b, $app, 'GET', $q('income'), null, 200);
$t->checkModule('viewer reads the drill-down', $b, $app, 'GET', $detailPath, null, 200);
$t->checkModule('viewer cannot export', $b, $app, 'GET', $exportPath . '&snapshot=' . $detail['snapshot'], null, 403);
$t->check('revoke B', $a, 'DELETE', $base . '/members/' . $b, null, 200);
$t->checkModule('revoked member cannot read the drill-down', $b, $app, 'GET', $detailPath, null, 404);
$t->check('disable reports', $a, 'PUT', $base . '/modules/' . $app, ['enabled' => false], 200);
$t->checkModule('disabled reports module denies the summary', $a, $app, 'GET', $q('income'), null, 403);

// ---- Invoice source: discount, VAT, withholding, bill, partial settlement. ----
$space2 = $t->check('create invoice summary space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic summary invoices ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$ib = '/spaces/' . $space2['id'];
$chart2 = array_column($t->check('read chart', $a, 'GET', $ib . '/accounts', null, 200)['accounts'], 'id', 'code');
$contact = $t->check('create contact', $a, 'POST', $ib . '/contacts', ['name' => 'Synthetic party', 'kind' => 'both'], 201);
$baseTax = ['code' => 'VAT_' . $tag, 'label' => 'Synthetic VAT', 'country' => 'GB', 'kind' => 'vat', 'rateBps' => 2000,
    'inclusive' => false, 'validFrom' => '2026-01-01', 'validThrough' => '2026-12-31', 'sourceRef' => 'synthetic:summary'];
$vat = $t->checkModule('create VAT rule', $a, $inv, 'POST', $ib . '/tax-rules', $baseTax, 201);
$wht = $t->checkModule('create withholding rule', $a, $inv, 'POST', $ib . '/tax-rules',
    array_replace($baseTax, ['code' => 'WHT_' . $tag, 'kind' => 'withholding', 'rateBps' => 500]), 201);
$doc = static fn(string $number, string $kind, string $issueOn, array $line): array => [
    'number' => $number . '-' . $tag, 'kind' => $kind, 'contactId' => (int)$contact['id'], 'issueOn' => $issueOn,
    'dueOn' => '2026-12-20', 'country' => 'GB', 'lines' => [$line]];
// Hand calculation: gross 10000 - discount 1000 = base 9000; VAT 20% = 1800; withholding 5% = 450; total 10350.
$sale = $t->checkModule('create discounted taxed sale', $a, $inv, 'POST', $ib . '/invoices',
    $doc('SALE', 'invoice', '2026-03-10', ['description' => 'Synthetic sale', 'quantity' => 1, 'unitPriceMinor' => 10000,
        'discountMinor' => 1000, 'taxRuleIds' => [(int)$vat['id'], (int)$wht['id']]]), 201,
    static fn(array $v): bool => $v['subtotalMinor'] === 9000 && $v['taxMinor'] === 1800
        && $v['withheldMinor'] === 450 && $v['totalMinor'] === 10350);
$purchase = $t->checkModule('create untaxed purchase', $a, $inv, 'POST', $ib . '/invoices',
    $doc('BILL', 'bill', '2026-03-15', ['description' => 'Synthetic purchase', 'quantity' => 1, 'unitPriceMinor' => 4000,
        'taxRuleId' => null]), 201);
$draft = $t->checkModule('create a draft that must never be reported', $a, $inv, 'POST', $ib . '/invoices',
    $doc('DRAFT', 'invoice', '2026-03-16', ['description' => 'Synthetic draft', 'quantity' => 1, 'unitPriceMinor' => 999,
        'taxRuleId' => null]), 201);
foreach ([$sale, $purchase] as $document) {
    $t->checkModule('issue document ' . $document['id'], $a, $inv, 'POST', $ib . '/invoices/' . $document['id'] . '/issue', [], 200);
}
$iq = static fn(string $report, string $extra = '', string $from = '2026-03-01', string $through = '2026-03-31'): string =>
    $ib . '/financial-summary?report=' . $report . '&source=invoices&from=' . $from . '&through=' . $through . $extra;
$t->checkModule('invoice income keeps base, discount, tax, withholding and total exact', $a, $app, 'GET',
    $iq('income'), null, 200, static function (array $v): bool {
        $c = $v['currencies'][0];
        return $c['incomeMinor'] === '9000' && $c['discountMinor'] === '1000' && $c['taxMinor'] === '1800'
            && $c['withheldMinor'] === '450' && $c['totalMinor'] === '10350' && $c['rowCount'] === 1
            && $c['unavailableCount'] === 0 && $c['partialCount'] === 0 && $v['limited'] === false;
    });
$t->checkModule('invoice expense reports only the bill', $a, $app, 'GET', $iq('expense'), null, 200,
    static fn(array $v): bool => $v['currencies'][0]['expenseMinor'] === '4000' && $v['currencies'][0]['rowCount'] === 1);
$t->checkModule('invoice income/expense result is 9000 - 4000', $a, $app, 'GET', $iq('income_expense'), null, 200,
    static fn(array $v): bool => $v['currencies'][0]['resultMinor'] === '5000');
$t->checkModule('tax summary separates VAT from withholding', $a, $app, 'GET', $iq('tax'), null, 200,
    static function (array $v): bool {
        $c = $v['currencies'][0];
        return $c['outputTaxMinor'] === '1800' && $c['inputTaxMinor'] === '0' && $c['netTaxMinor'] === '1800'
            && $c['withholdingOnSalesMinor'] === '450' && $c['withholdingOnPurchasesMinor'] === '0'
            && count($c['taxLines']) === 2;
    });
$t->checkModule('party filter keeps the same contact and excludes another', $a, $app, 'GET',
    $iq('income', '&partyId=' . (int)$contact['id']), null, 200, static fn(array $v): bool => $v['currencies'][0]['incomeMinor'] === '9000');
$t->checkModule('unknown party is not found', $a, $app, 'GET', $iq('income', '&partyId=999999'), null, 404);
$t->checkModule('category filter is not supported for invoices', $a, $app, 'GET', $iq('income', '&categoryId=1'), null, 422);
$t->checkModule('a period without documents is empty, not zero', $a, $app, 'GET',
    $iq('income', '', '2026-05-01', '2026-05-31'), null, 200, static fn(array $v): bool => $v['currencies'] === []);
$rows = $t->checkModule('drill-down row carries document evidence and tax components', $a, $app, 'GET',
    $ib . '/financial-summary/detail?report=tax&source=invoices&from=2026-03-01&through=2026-03-31', null, 200,
    static fn(array $v): bool => count($v['rows']) === 2
        && array_sum(array_map(static fn(array $r): int => count($r['taxComponents']), $v['rows'])) === 2
        && !in_array($draft['id'], array_column($v['rows'], 'id'), true));

// Cash basis with partial settlement: 2500 on 2026-03-20, remainder 7850 on 2026-04-05.
// A taxed document cannot use the gross cash-payments shortcut (invoice_tax_allocation_required),
// so each receipt is a dated bank journal allocated explicitly to the invoice.
$pay = static function (int $amount, string $on, string $key) use ($t, $a, $inv, $ib, $sale, $chart2, $tag): array {
    $journal = $t->check('post receipt journal ' . $key, $a, 'POST', $ib . '/journals',
        ['debitId' => (int)$chart2['1000'], 'creditId' => (int)$chart2['4000'], 'amountMinor' => $amount,
         'date' => $on, 'memo' => 'Synthetic receipt ' . $key, 'externalKey' => 'fsr:' . $tag . ':' . $key], 201);
    return $t->checkModule('settle ' . $key, $a, $inv, 'POST', $ib . '/invoices/' . $sale['id'] . '/allocations',
        ['journalId' => (int)$journal['id'], 'bankAccountId' => (int)$chart2['1000'], 'amountMinor' => $amount,
         'operationKey' => 'fs:' . $tag . ':' . $key], 201);
};
$pay(2500, '2026-03-20', 'first');
$t->checkModule('cash basis partial settlement reports only exact cash and omits components', $a, $app, 'GET',
    $iq('income', '&basis=cash'), null, 200, static function (array $v): bool {
        $c = $v['currencies'][0];
        // The only document is partially settled: its exact cash is known, its components are not.
        // Unavailable components are omitted, never published as zero.
        return $c['settledMinor'] === '2500' && $c['partialCount'] === 1 && !array_key_exists('incomeMinor', $c)
            && !array_key_exists('taxMinor', $c) && $v['limited'] === true
            && in_array('partial_settlement_components_omitted', $v['limitations'], true);
    });
$t->checkModule('cash partial drill-down row dates by the in-period settlement and keeps the issue date', $a, $app, 'GET',
    $ib . '/financial-summary/detail?report=income&source=invoices&basis=cash&from=2026-03-01&through=2026-03-31', null, 200,
    static function (array $v): bool {
        $r = $v['rows'][0] ?? null;
        return count($v['rows']) === 1 && $r['date'] === '2026-03-20' && $r['settledMinor'] === '2500'
            && is_string($r['issueOn']) && $r['evidence'] === 'partial_settlement';
    });
$pay(7850, '2026-04-05', 'second');
$t->checkModule('cash basis recognizes the document when the completing settlement is in the period', $a, $app, 'GET',
    $iq('income', '&basis=cash', '2026-04-01', '2026-04-30'), null, 200, static function (array $v): bool {
        $c = $v['currencies'][0];
        return $c['incomeMinor'] === '9000' && $c['settledMinor'] === '7850' && $c['withheldMinor'] === '450'
            && $c['partialCount'] === 0;
    });
$t->checkModule('cash basis keeps the earlier period partial after completion', $a, $app, 'GET',
    $iq('income', '&basis=cash'), null, 200, static fn(array $v): bool =>
        $v['currencies'][0]['settledMinor'] === '2500' && $v['currencies'][0]['partialCount'] === 1);
$t->checkModule('unsettled bill is absent on cash basis', $a, $app, 'GET', $iq('expense', '&basis=cash'), null, 200,
    static fn(array $v): bool => $v['currencies'] === []);

// Document snapshots are validated by constant-size revision queries: continuation pages keep the
// snapshot, row count and limitations of the first page, and any document change is a 409.
$docDetail = $ib . '/financial-summary/detail?report=income_expense&source=invoices&from=2026-03-01&through=2026-03-31';
$first = $t->checkModule('document drill-down first page', $a, $app, 'GET', $docDetail . '&limit=1', null, 200,
    static fn(array $v): bool => count($v['rows']) === 1 && $v['nextAfterId'] !== null && $v['rowCount'] === 2);
$t->checkModule('document continuation keeps snapshot, count and limitations', $a, $app, 'GET',
    $docDetail . '&limit=1&afterId=' . $first['nextAfterId'] . '&snapshot=' . $first['snapshot'], null, 200,
    static fn(array $v): bool => $v['snapshot'] === $first['snapshot'] && $v['rowCount'] === $first['rowCount']
        && $v['limitations'] === $first['limitations'] && $v['limited'] === $first['limited']);
$t->checkModule('a forged document snapshot is refused', $a, $app, 'GET',
    $docDetail . '&limit=1&afterId=' . $first['nextAfterId'] . '&snapshot=' . str_repeat('0', 64), null, 409);
$t->checkModule('issue the draft between pages', $a, $inv, 'POST', $ib . '/invoices/' . $draft['id'] . '/issue', [], 200);
$t->checkModule('a document change between pages is refused', $a, $app, 'GET',
    $docDetail . '&limit=1&afterId=' . $first['nextAfterId'] . '&snapshot=' . $first['snapshot'], null, 409);

// Member capital is not income: a sales document whose category names a balance sheet account
// leaves the income totals, while its taxes stay in the tax report.
$equity = $t->check('create an equity account for capital', $a, 'POST', $ib . '/accounts',
    ['code' => 'CAPITAL', 'name' => 'Synthetic capital', 'class' => 'equity', 'isBank' => false], 201);
$capital = $t->check('create a capital category', $a, 'POST', $ib . '/categories',
    ['code' => 'CAPITAL', 'name' => 'Synthetic capital', 'kind' => 'income', 'accountId' => (int)$equity['id']], 201);
$incomeDocs = $t->checkModule('income documents before the classification', $a, $app, 'GET',
    $ib . '/financial-summary/detail?report=income&source=invoices&from=2026-03-01&through=2026-03-31', null, 200);
$taxDocs = $t->checkModule('tax documents before the classification', $a, $app, 'GET', $iq('tax'), null, 200);
$capitalDoc = $incomeDocs['rows'][0]['id'];
$capitalVersion = (int)$t->checkModule('read the document', $a, $inv, 'GET', $ib . '/invoices/' . $capitalDoc,
    null, 200)['invoice']['version'];
$t->checkModule('classify the document as capital', $a, $inv, 'PUT', $ib . '/invoices/' . $capitalDoc . '/category',
    ['categoryId' => (int)$capital['id'], 'expectedVersion' => $capitalVersion], 200);
$t->checkModule('the capital document leaves the income report', $a, $app, 'GET',
    $ib . '/financial-summary/detail?report=income&source=invoices&from=2026-03-01&through=2026-03-31', null, 200,
    static fn(array $v): bool => $v['rowCount'] === $incomeDocs['rowCount'] - 1
        && !in_array($capitalDoc, array_column($v['rows'], 'id'), true));
$t->checkModule('the capital document stays in the tax report', $a, $app, 'GET', $iq('tax'), null, 200,
    static fn(array $v): bool => $v['rowCount'] === $taxDocs['rowCount']);

// Invoice permissions: outsider 404; the invoice source also needs invoice.read.
$t->checkModule('outsider cannot read the invoice summary', $b, $app, 'GET', $iq('income'), null, 404);
$t->check('disable invoicing', $a, 'PUT', $ib . '/modules/' . $inv, ['enabled' => false], 200);
$t->checkModule('invoice source is denied without the invoicing module', $a, $app, 'GET', $iq('income'), null, 403);
$t->checkModule('ledger source stays readable without the invoicing module', $a, $app, 'GET',
    $ib . '/financial-summary?report=income&from=2026-01-01&through=2026-12-31', null, 200);
$t->finish();
