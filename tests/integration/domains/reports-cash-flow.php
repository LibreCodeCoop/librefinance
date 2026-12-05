<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Domain\Currency\RateQuote;
use OCA\LibreFinance\Service\LedgerService;
use OCA\LibreFinance\Service\WriteService;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;

$t = new TestHarness();
$owner = 'lfmaintestA';
$outsider = 'lfmaintestB';
$tag = bin2hex(random_bytes(7));
$space = $t->check('create space for realized cash-flow report', $owner, 'POST', '/spaces',
    ['name' => 'Synthetic cash movement ' . $tag,
        'kind' => 'organization', 'currency' => 'BRL'], 201);
$spaceId = (int)$space['id'];
$base = '/spaces/' . $spaceId;
$reportApp = 'librefinance_reports';

$accountRows = $t->check('cash-flow opening chart contains base accounts',
    $owner, 'GET', $base . '/accounts', null, 200);
$accounts = [];
foreach ($accountRows['accounts'] as $account) {
    $accounts[(string)$account['code']] = (int)$account['id'];
}
$t->checkModule('empty cash-flow has zero opening, movement and closing',
    $owner, $reportApp, 'GET',
    $base . '/cash-flow?from=2026-11-01&through=2026-12-31', null, 200,
    static fn(array $v): bool =>
        ($v['openingMinor'] ?? null) === 0
        && ($v['netMinor'] ?? null) === 0
        && ($v['closingMinor'] ?? null) === 0
        && ($v['months'] ?? null) === []
        && ($v['isForecast'] ?? true) === false);

$secondBank = $t->check('add second cash account for transfer neutrality',
    $owner, 'POST', $base . '/accounts',
    ['code' => '1100', 'name' => 'Synthetic second bank',
        'class' => 'asset', 'isBank' => true], 201);
$accounts['1100'] = (int)$secondBank['id'];
$make = static function(string $suffix, string $date, int $debit, int $credit,
    int $minor) use ($t, $owner, $base, $tag): array {
    return $t->check('post cash-flow journal ' . $suffix, $owner, 'POST',
        $base . '/journals',
        ['debitId' => $debit, 'creditId' => $credit,
            'amountMinor' => $minor, 'date' => $date,
            'memo' => 'Synthetic cash-flow ' . $suffix,
            'externalKey' => 'cf:' . $tag . ':' . $suffix], 201);
};
$make('opening-receipt', '2026-10-31',
    $accounts['1000'], $accounts['4000'], 10000);
$make('expense', '2026-11-02',
    $accounts['5000'], $accounts['1000'], 2300);
$make('internal-transfer', '2026-11-03',
    $accounts['1100'], $accounts['1000'], 3300);
$make('revenue-november', '2026-11-04',
    $accounts['1000'], $accounts['4000'], 6000);
$make('revenue-december', '2026-12-05',
    $accounts['1100'], $accounts['4000'], 2000);

$report = $t->checkModule(
    'cash-flow aggregates opening and monthly bank movements without transfer inflation',
    $owner, $reportApp, 'GET',
    $base . '/cash-flow?from=2026-11-01&through=2026-12-31', null, 200,
    static fn(array $v): bool =>
        ($v['openingMinor'] ?? null) === 10000
        && ($v['netMinor'] ?? null) === 5700
        && ($v['closingMinor'] ?? null) === 15700
        && ($v['currency'] ?? null) === 'BRL'
        && ($v['basis'] ?? null) === 'realized_bank_postings'
        && ($v['isForecast'] ?? true) === false
        && ($v['months'] ?? null) === [
            ['month' => '2026-11', 'netMinor' => 3700],
            ['month' => '2026-12', 'netMinor' => 2000],
        ]);
$t->record('cash-flow states the stored currency scale beside exact minor units',
    ($report['currencyPrecision'] ?? null) === 2
    && ($report['currencyMetadataVersion'] ?? null) === 1
    && $report['closingMinor'] === 15700,
    'BRL scale 2: 15700 minor = 157.00');
$trial = $t->checkModule('trial balance reports stored scale and ledger-exact balances',
    $owner, $reportApp, 'GET', $base . '/trial-balance?through=2026-12-31', null, 200);
$cashTrial = null;
foreach ($trial['accounts'] ?? [] as $row) {
    if ((int)$row['id'] === $accounts['1000']) { $cashTrial = $row; }
}
$t->record('trial balance account carries currency scale and unchanged BRL amount',
    $cashTrial !== null && $cashTrial['currencyPrecision'] === 2
    && $cashTrial['currency'] === 'BRL' && $cashTrial['balanceMinor'] === 10400,
    '10400 minor in scale-2 BRL');
$t->checkModule('cash-flow period excludes movements after its end',
    $owner, $reportApp, 'GET',
    $base . '/cash-flow?from=2026-11-01&through=2026-11-30', null, 200,
    static fn(array $v): bool =>
        ($v['openingMinor'] ?? null) === 10000
        && ($v['netMinor'] ?? null) === 3700
        && ($v['closingMinor'] ?? null) === 13700
        && ($v['months'] ?? null) === [
            ['month' => '2026-11', 'netMinor' => 3700],
        ]);
$t->checkModule('cash-flow longer period recovers the entire cash balance',
    $owner, $reportApp, 'GET',
    $base . '/cash-flow?from=2026-01-01&through=2026-12-31', null, 200,
    static fn(array $v): bool =>
        ($v['openingMinor'] ?? null) === 0
        && ($v['netMinor'] ?? null) === 15700
        && ($v['closingMinor'] ?? null) === 15700
        && count($v['months'] ?? []) === 3);
$t->check('individual bank accounts sum to total closing cash',
    $owner, 'GET', $base . '/accounts', null, 200,
    static function(array $v): bool {
        $bank = 0;
        foreach ($v['accounts'] as $account) {
            if ($account['is_bank']) {
                $bank += $account['balance_minor'];
            }
        }
        return $bank === 15700;
    });

$cashPath = $base . '/cash-flow?from=2026-11-01&through=2026-12-31';
$firstBankReport = $t->checkModule('cash flow for first bank includes its transfer outflow',
    $owner, $reportApp, 'GET', $cashPath . '&bankAccountId=' . $accounts['1000'], null, 200,
    static fn(array $v): bool => $v['bankAccountId'] === $accounts['1000']
        && $v['openingMinor'] === 10000 && $v['netMinor'] === 400 && $v['closingMinor'] === 10400
        && $v['months'] === [['month' => '2026-11', 'netMinor' => 400]]);
$secondBankReport = $t->checkModule('cash flow for second bank includes its transfer inflow',
    $owner, $reportApp, 'GET', $cashPath . '&bankAccountId=' . $accounts['1100'], null, 200,
    static fn(array $v): bool => $v['bankAccountId'] === $accounts['1100']
        && $v['openingMinor'] === 0 && $v['netMinor'] === 5300 && $v['closingMinor'] === 5300
        && $v['months'] === [
            ['month' => '2026-11', 'netMinor' => 3300],
            ['month' => '2026-12', 'netMinor' => 2000],
        ]);
$t->record('selected account balances reconcile to unfiltered cash flow',
    $report['bankAccountId'] === 0
        && $firstBankReport['closingMinor'] + $secondBankReport['closingMinor'] === $report['closingMinor'],
    '10400 + 5300 = 15700');
$t->checkModule('cash-flow rejects non-bank account', $owner, $reportApp, 'GET',
    $cashPath . '&bankAccountId=' . $accounts['5000'], null, 404,
    static fn(array $v): bool => $v['error'] === 'bank_account_not_found');
$t->checkModule('cash-flow rejects unknown bank account', $owner, $reportApp, 'GET',
    $cashPath . '&bankAccountId=999999999', null, 404);
$t->checkModule('cash-flow rejects negative bank ID', $owner, $reportApp, 'GET',
    $cashPath . '&bankAccountId=-1', null, 422,
    static fn(array $v): bool => $v['error'] === 'invalid_account_id');
$t->checkModule('bank filter cannot grant access to another workspace', $outsider, $reportApp, 'GET',
    $cashPath . '&bankAccountId=' . $accounts['1000'], null, 404);
$t->checkModule('cash-flow denies unrelated company users',
    $outsider, $reportApp, 'GET',
    $base . '/cash-flow?from=2026-11-01&through=2026-12-31', null, 404);
$t->checkModule('invalid cash-flow date is rejected',
    $owner, $reportApp, 'GET',
    $base . '/cash-flow?from=2026-02-30&through=2026-12-31', null, 422);
$t->checkModule('reversed cash-flow period is rejected',
    $owner, $reportApp, 'GET',
    $base . '/cash-flow?from=2026-12-31&through=2026-01-01', null, 422);
$t->check('grant viewer access to accounting reports',
    $owner, 'POST', $base . '/members',
    ['uid' => $outsider, 'role' => 'viewer'], 200);
$t->checkModule('finance viewer reads realized cash-flow but cannot modify it',
    $outsider, $reportApp, 'GET',
    $base . '/cash-flow?from=2026-11-01&through=2026-12-31', null, 200,
    static fn(array $v): bool => ($v['closingMinor'] ?? null) === 15700);
$t->checkModule('report viewer can read selected bank cash flow', $outsider, $reportApp, 'GET',
    $cashPath . '&bankAccountId=' . $accounts['1100'], null, 200,
    static fn(array $v): bool => $v['closingMinor'] === 5300);
// Exported general-ledger totals must equal the ledger, trial balance and
// filtered cash flow. Hand calculation: opening 10000 - 2300 - 3300 + 6000 = 10400.
$glQuery = '?accountId=' . $accounts['1000'] . '&from=2026-11-01&through=2026-12-31';
$glPage = $t->checkModule('general ledger page states scale beside exact bank balances',
    $owner, $reportApp, 'GET', $base . '/general-ledger' . $glQuery, null, 200,
    static fn(array $v): bool => $v['currency'] === 'BRL' && $v['currencyPrecision'] === 2
        && $v['openingMinor'] === '10000' && $v['closingMinor'] === '10400'
        && $v['rowCount'] === 3);
$glExport = $t->checkModule('general-ledger export carries the same snapshot and scale',
    $owner, $reportApp, 'GET',
    $base . '/general-ledger/export' . $glQuery . '&snapshot=' . $glPage['snapshot'], null, 200,
    static fn(array $v): bool => $v['currencyPrecision'] === 2 && $v['nextCursor'] === null
        && count($v['rows']) === 3);
$exportSum = array_reduce($glExport['rows'], static fn(int $sum, array $r): int => $sum + (int)$r['amountMinor'],
    (int)$glExport['openingMinor']);
$t->record('exported ledger total agrees with ledger, trial balance and filtered cash flow',
    (string)$exportSum === $glExport['closingMinor'] && $exportSum === 10400
    && $exportSum === $cashTrial['balanceMinor']
    && $exportSum === $firstBankReport['closingMinor'],
    'export opening 10000 + movements 400 = 10400 in every report');

// Zero- and three-decimal account units inside the BRL book. Typed accounts are
// created in-process exactly like tests/integration/advanced.php; workspace
// creation stays BRL-only. Hand calculation: 5000 JPY at 0.0345 = 172.50 BRL
// (17250 minor); -12.345 KWD at 15.80 = -195.051 BRL, rounded to -19505 minor.
require_once dirname(__DIR__, 5) . '/lib/base.php';
\OC_App::loadApp('librefinance');
$scaleDb = \OC::$server->get(IDBConnection::class);
$scaleWriter = \OC::$server->get(WriteService::class);
$scaleLedger = \OC::$server->get(LedgerService::class);
\OC::$server->get(IUserSession::class)->setUser(\OC::$server->get(IUserManager::class)->get($owner));
$scaleAccount = static function (string $code, string $currency) use ($scaleWriter, $scaleDb, $spaceId): int {
    $scaleWriter->insert('lf_accounts', ['space_id' => $spaceId, 'code' => $code,
        'name' => 'Synthetic ' . $currency . ' account', 'class' => 'asset',
        'currency' => $currency, 'is_bank' => 0, 'active' => 1]);
    return (int)$scaleDb->lastInsertId('*PREFIX*lf_accounts');
};
$scaleQuote = static function (string $source, string $rate) use ($scaleWriter, $scaleDb, $spaceId, $owner, $tag): int {
    $ref = 'synthetic-scale-' . $source . '-' . $tag;
    $quote = new RateQuote($spaceId, $source, 'BRL', $rate, '2026-01-10', 'manual', $ref);
    $scaleWriter->insert('lf_fx_rates', [
        'space_id' => $spaceId, 'metadata_version' => 1, 'source_currency' => $source,
        'target_currency' => 'BRL', 'source_precision' => $quote->sourcePrecision,
        'target_precision' => $quote->targetPrecision, 'rate' => $quote->rate,
        'effective_on' => $quote->effectiveOn, 'source_type' => 'manual', 'source_ref' => $ref,
        'fingerprint' => $quote->fingerprint(), 'created_by' => $owner, 'created_at' => time(),
    ]);
    return (int)$scaleDb->lastInsertId('*PREFIX*lf_fx_rates');
};
$jpyAccount = $scaleAccount('JPY-' . strtoupper($tag), 'JPY');
$kwdAccount = $scaleAccount('KWD-' . strtoupper($tag), 'KWD');
$jpyRate = $scaleQuote('JPY', '0.0345');
$kwdRate = $scaleQuote('KWD', '15.80');
$scaleLedger->postJournal($spaceId, '2026-11-20', 'Synthetic JPY scale control', 'scale:' . $tag . ':jpy', [
    ['accountId' => $jpyAccount, 'functionalMinor' => 17250, 'kind' => 'conversion',
        'originalCurrency' => 'JPY', 'originalScale' => 0, 'originalMinor' => 5000, 'rateId' => $jpyRate],
    ['accountId' => $accounts['4000'], 'functionalMinor' => -17250, 'kind' => 'conversion'],
]);
$scaleLedger->postJournal($spaceId, '2026-11-21', 'Synthetic KWD scale control', 'scale:' . $tag . ':kwd', [
    ['accountId' => $kwdAccount, 'functionalMinor' => -19505, 'kind' => 'conversion',
        'originalCurrency' => 'KWD', 'originalScale' => 3, 'originalMinor' => -12345, 'rateId' => $kwdRate],
    ['accountId' => $accounts['5000'], 'functionalMinor' => 19505, 'kind' => 'conversion'],
]);
$scaleTrial = $t->checkModule('trial balance separates account scale from book-currency balance',
    $owner, $reportApp, 'GET', $base . '/trial-balance?through=2026-12-31&accountClass=asset', null, 200);
$scaleRows = [];
foreach ($scaleTrial['accounts'] ?? [] as $row) { $scaleRows[(int)$row['id']] = $row; }
$t->record('JPY account is scale 0 and KWD account is scale 3 beside exact BRL minor balances',
    ($scaleRows[$jpyAccount]['currency'] ?? null) === 'JPY'
    && ($scaleRows[$jpyAccount]['currencyPrecision'] ?? null) === 0
    && ($scaleRows[$jpyAccount]['balanceMinor'] ?? null) === 17250
    && ($scaleRows[$kwdAccount]['currency'] ?? null) === 'KWD'
    && ($scaleRows[$kwdAccount]['currencyPrecision'] ?? null) === 3
    && ($scaleRows[$kwdAccount]['balanceMinor'] ?? null) === -19505
    && ($scaleRows[$jpyAccount]['balanceCurrency'] ?? null) === 'BRL'
    && ($scaleRows[$jpyAccount]['balanceCurrencyPrecision'] ?? null) === 2
    && ($scaleRows[$kwdAccount]['balanceCurrency'] ?? null) === 'BRL'
    && ($scaleRows[$accounts['1000']]['currencyPrecision'] ?? null) === 2
    && ($scaleRows[$accounts['1000']]['balanceMinor'] ?? null) === 10400,
    'JPY 5000 -> BRL 17250; KWD -12.345 -> BRL -19505; unlike units never summed');
$t->checkModule('typed non-bank accounts leave the realized cash flow unchanged',
    $owner, $reportApp, 'GET', $base . '/cash-flow?from=2026-11-01&through=2026-12-31', null, 200,
    static fn(array $v): bool => $v['closingMinor'] === 15700 && $v['currencyPrecision'] === 2);
$t->check('disable reports in this space',
    $owner, 'PUT', $base . '/modules/' . $reportApp,
    ['enabled' => false], 200);
$t->checkModule('disabled report refuses cash-flow even to an owner',
    $owner, $reportApp, 'GET',
    $base . '/cash-flow?from=2026-11-01&through=2026-12-31', null, 403);
$t->check('reactivate report extension',
    $owner, 'PUT', $base . '/modules/' . $reportApp,
    ['enabled' => true], 200);
$t->check('revoke report viewer',
    $owner, 'DELETE', $base . '/members/' . $outsider, null, 200);
$t->checkModule('revoked viewer cannot read cash-flow',
    $outsider, $reportApp, 'GET',
    $base . '/cash-flow?from=2026-11-01&through=2026-12-31', null, 404);
$t->finish();
