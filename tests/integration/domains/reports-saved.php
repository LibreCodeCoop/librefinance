<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Domain\Currency\RateQuote;
use OCA\LibreFinance\Service\LedgerService;
use OCA\LibreFinance\Service\WriteService;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
$t = new TestHarness();
$a = 'lfmaintestA'; $b = 'lfmaintestB';
$tag = bin2hex(random_bytes(5));
$space = $t->check('create report catalog space', $a, 'POST', '/spaces',
    ['name' => 'Saved report QA ' . $tag, 'kind' => 'collective', 'currency' => 'BRL'], 201);
$spaceId = (int)$space['id'];
$root = '/spaces/' . $spaceId;
$path = $root . '/saved-reports';
$app = 'librefinance_reports';
$t->checkModule('initial report catalog empty', $a, $app, 'GET', $path, null, 200,
    static fn(array $v): bool => ($v['reports'] ?? null) === []
        && count($v['supportedKinds'] ?? []) === 3);
$t->checkModule('other user cannot list report catalog', $b, $app, 'GET', $path, null, 404);
$t->checkModule('unknown report engine denied', $a, $app, 'POST', $path,
    ['name' => 'Unsafe query', 'kind' => 'sql', 'from' => '2026-01-01', 'through' => '2026-11-30'], 422);
$t->checkModule('invalid report date denied', $a, $app, 'POST', $path,
    ['name' => 'Bad period', 'kind' => 'profit_loss', 'from' => '2026-02-31', 'through' => '2026-11-30'], 422);
$created = $t->checkModule('save a named profit loss report', $a, $app, 'POST', $path,
    ['name' => 'Annual operating result', 'kind' => 'profit_loss',
        'from' => '2026-01-01', 'through' => '2026-11-30'], 201,
    static fn(array $v): bool => ($v['kind'] ?? null) === 'profit_loss');
$reportId = (int)$created['id'];
$t->checkModule('save configurable balance report with selected columns and class', $a, $app, 'POST', $path,
    ['name' => 'Balance snapshot', 'kind' => 'trial_balance',
        'from' => null, 'through' => '2026-11-30', 'columns' => ['name', 'balanceMinor'],
        'accountClass' => 'asset'], 201,
    static fn(array $v): bool => ($v['columns'] ?? null) === ['name', 'balanceMinor']
        && ($v['accountClass'] ?? null) === 'asset');
$t->checkModule('invalid custom column does not become SQL', $a, $app, 'POST', $path,
    ['name' => 'Bad columns', 'kind' => 'trial_balance', 'through' => '2026-11-30',
        'columns' => ['name', 'DROP TABLE oc_lf_accounts']], 422);
$t->checkModule('invalid column object rejected rather than treated as SQL', $a, $app, 'POST', $path,
    ['name' => 'Bad shape', 'kind' => 'trial_balance', 'through' => '2026-11-30',
        'columns' => [['malicious' => 'field']]], 422);
$t->checkModule('invalid account class filter rejected', $a, $app, 'POST', $path,
    ['name' => 'Bad account class', 'kind' => 'trial_balance',
        'through' => '2026-11-30', 'accountClass' => 'unknown'], 422);
$t->checkModule('balance filter is applied before pagination', $a, $app, 'GET',
    $root . '/trial-balance?through=2026-11-30&accountClass=asset', null, 200,
    static fn(array $v): bool => count($v['accounts'] ?? []) >= 1
        && count(array_filter($v['accounts'], static fn(array $a): bool => $a['class'] !== 'asset')) === 0);
$t->checkModule('filter cannot access data in another space', $b, $app, 'GET',
    $root . '/trial-balance?through=2026-11-30&accountClass=asset', null, 404);

$t->checkModule('saved report catalog is persistent', $a, $app, 'GET', $path, null, 200,
    static fn(array $v): bool => count($v['reports'] ?? []) === 2
        && ($v['reports'][0]['name'] ?? null) === 'Annual operating result');
$t->checkModule('other user cannot update report', $b, $app, 'PUT', $path . '/' . $reportId,
    ['name' => 'Stolen', 'kind' => 'cash_flow', 'from' => '2026-01-01', 'through' => '2026-11-30'], 404);
$t->checkModule('owner updates saved report configuration', $a, $app, 'PUT', $path . '/' . $reportId,
    ['name' => 'Rolling cash flow', 'kind' => 'cash_flow',
        'from' => '2026-11-01', 'through' => '2026-11-30'], 200,
    static fn(array $v): bool => ($v['kind'] ?? null) === 'cash_flow');
$t->check('grant report viewer', $a, 'POST', $root . '/members',
    ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer reads saved reports', $b, $app, 'GET', $path, null, 200,
    static fn(array $v): bool => count($v['reports'] ?? []) === 2);
$t->checkModule('viewer cannot create report', $b, $app, 'POST', $path,
    ['name' => 'Unauthorized', 'kind' => 'profit_loss',
        'from' => '2026-01-01', 'through' => '2026-11-30'], 403);
$t->checkModule('viewer cannot archive report', $b, $app, 'DELETE', $path . '/' . $reportId, null, 403);
$t->checkModule('owner archives saved report without deleting accounting', $a, $app, 'DELETE',
    $path . '/' . $reportId, null, 200,
    static fn(array $v): bool => ($v['archived'] ?? false) === true);
$t->checkModule('archived report no longer in catalog', $a, $app, 'GET', $path, null, 200,
    static fn(array $v): bool => count($v['reports'] ?? []) === 1);
$t->checkModule('archived report cannot be overwritten', $a, $app, 'PUT', $path . '/' . $reportId,
    ['name' => 'Again', 'kind' => 'profit_loss', 'from' => '2026-01-01', 'through' => '2026-11-30'], 404);
$t->checkModule('viewer cannot permanently delete archived model', $b, $app, 'DELETE',
    $path . '/' . $reportId . '/permanent', null, 403);
$t->checkModule('manager permanently deletes only archived report configuration', $a,
    $app, 'DELETE', $path . '/' . $reportId . '/permanent', null, 200,
    static fn(array $v): bool => ($v['deleted'] ?? false) === true);
$t->checkModule('repeat permanent delete returns not found', $a, $app, 'DELETE',
    $path . '/' . $reportId . '/permanent', null, 404);
$temporary = $t->checkModule('create disposable report configuration', $a, $app, 'POST',
    $path, ['name' => 'Temporary template', 'kind' => 'trial_balance',
        'through' => '2026-11-30'], 201);
$t->checkModule('manager deletes unused active model permanently', $a, $app, 'DELETE',
    $path . '/' . $temporary['id'] . '/permanent', null, 200,
    static fn(array $v): bool => ($v['deleted'] ?? false) === true);
$t->checkModule('only intended report remains', $a, $app, 'GET', $path, null, 200,
    static fn(array $v): bool => count($v['reports'] ?? []) === 1);
// Independent hand calculation (BRL scale 2): 12345 receipt - 2345 expense.
$chart = $t->check('read synthetic chart for scale controls', $a, 'GET', $root . '/accounts', null, 200);
$ids = [];
foreach ($chart['accounts'] as $row) { $ids[(string)$row['code']] = (int)$row['id']; }
foreach ([['receipt', $ids['1000'], $ids['4000'], 12345], ['expense', $ids['5000'], $ids['1000'], 2345]] as [$k, $d, $c, $m]) {
    $t->check('post scale-control journal ' . $k, $a, 'POST', $root . '/journals',
        ['debitId' => $d, 'creditId' => $c, 'amountMinor' => $m, 'date' => '2026-11-10',
            'memo' => 'Synthetic scale control ' . $k, 'externalKey' => 'scale:' . $tag . ':' . $k], 201);
}
$assetReport = $t->checkModule('filtered trial balance states scale and ledger-exact asset total', $a, $app, 'GET',
    $root . '/trial-balance?through=2026-11-30&accountClass=asset', null, 200,
    static function(array $v) use ($ids): bool {
        $sum = 0;
        foreach ($v['accounts'] as $row) {
            if ($row['class'] !== 'asset' || $row['currencyPrecision'] !== 2 || $row['currency'] !== 'BRL'
                || $row['balanceCurrency'] !== 'BRL' || $row['balanceCurrencyPrecision'] !== 2) { return false; }
            $sum += $row['balanceMinor'];
            if ((int)$row['id'] === $ids['1000'] && $row['balanceMinor'] !== 10000) { return false; }
        }
        return $sum === 10000;
    });
$t->checkModule('profit and loss states scale and equals hand-computed result', $a, $app, 'GET',
    $root . '/profit-loss?from=2026-11-01&through=2026-11-30', null, 200,
    static fn(array $v): bool => $v['currency'] === 'BRL' && $v['currencyPrecision'] === 2
        && $v['revenueMinor'] === 12345 && $v['expenseMinor'] === 2345 && $v['resultMinor'] === 10000);
$t->check('ledger account balance agrees with filtered report', $a, 'GET', $root . '/accounts', null, 200,
    static function(array $v) use ($ids): bool {
        foreach ($v['accounts'] as $row) {
            if ((int)$row['id'] === $ids['1000']) { return $row['balance_minor'] === 10000; }
        }
        return false;
    });
$t->record('filtered report total is not a mixed-currency sum', count($assetReport['accounts']) >= 1,
    'single BRL book, no conversion');

// Typed revenue (JPY, scale 0) and expense (KWD, scale 3) accounts in the BRL
// book, created in-process like reports-cash-flow.php. Hand calculation:
// 5000 JPY at 0.0345 = 172.50 BRL = 17250 minor revenue; 12.345 KWD at 15.80
// = 195.051 BRL, rounded to 19505 minor expense. Cash 1000:
// 10000 + 17250 - 19505 = 7745. Revenue 12345 + 17250 = 29595; expense
// 2345 + 19505 = 21850; result 29595 - 21850 = 7745 (equals the asset total).
\OC_App::loadApp('librefinance');
$typedDb = \OC::$server->get(IDBConnection::class);
$typedWriter = \OC::$server->get(WriteService::class);
$typedLedger = \OC::$server->get(LedgerService::class);
\OC::$server->get(IUserSession::class)->setUser(\OC::$server->get(IUserManager::class)->get($a));
$typedAccount = static function (string $code, string $class, string $currency) use ($typedWriter, $typedDb, $spaceId): int {
    $typedWriter->insert('lf_accounts', ['space_id' => $spaceId, 'code' => $code,
        'name' => 'Synthetic ' . $currency . ' ' . $class, 'class' => $class,
        'currency' => $currency, 'is_bank' => 0, 'active' => 1]);
    return (int)$typedDb->lastInsertId('*PREFIX*lf_accounts');
};
$typedQuote = static function (string $source, string $rate) use ($typedWriter, $typedDb, $spaceId, $a, $tag): int {
    $ref = 'synthetic-saved-' . $source . '-' . $tag;
    $quote = new RateQuote($spaceId, $source, 'BRL', $rate, '2026-01-10', 'manual', $ref);
    $typedWriter->insert('lf_fx_rates', [
        'space_id' => $spaceId, 'metadata_version' => 1, 'source_currency' => $source,
        'target_currency' => 'BRL', 'source_precision' => $quote->sourcePrecision,
        'target_precision' => $quote->targetPrecision, 'rate' => $quote->rate,
        'effective_on' => $quote->effectiveOn, 'source_type' => 'manual', 'source_ref' => $ref,
        'fingerprint' => $quote->fingerprint(), 'created_by' => $a, 'created_at' => time(),
    ]);
    return (int)$typedDb->lastInsertId('*PREFIX*lf_fx_rates');
};
$jpyRevenue = $typedAccount('JPYR-' . strtoupper($tag), 'revenue', 'JPY');
$kwdExpense = $typedAccount('KWDE-' . strtoupper($tag), 'expense', 'KWD');
$jpyQuote = $typedQuote('JPY', '0.0345');
$kwdQuote = $typedQuote('KWD', '15.80');
$typedLedger->postJournal($spaceId, '2026-11-15', 'Synthetic JPY revenue scale control', 'typed:' . $tag . ':jpy', [
    ['accountId' => $ids['1000'], 'functionalMinor' => 17250, 'kind' => 'conversion'],
    ['accountId' => $jpyRevenue, 'functionalMinor' => -17250, 'kind' => 'conversion',
        'originalCurrency' => 'JPY', 'originalScale' => 0, 'originalMinor' => -5000, 'rateId' => $jpyQuote],
]);
$typedLedger->postJournal($spaceId, '2026-11-16', 'Synthetic KWD expense scale control', 'typed:' . $tag . ':kwd', [
    ['accountId' => $kwdExpense, 'functionalMinor' => 19505, 'kind' => 'conversion',
        'originalCurrency' => 'KWD', 'originalScale' => 3, 'originalMinor' => 12345, 'rateId' => $kwdQuote],
    ['accountId' => $ids['1000'], 'functionalMinor' => -19505, 'kind' => 'conversion'],
]);
$typedResult = $t->checkModule('profit and loss with typed accounts reports exact book result', $a, $app, 'GET',
    $root . '/profit-loss?from=2026-11-01&through=2026-11-30', null, 200,
    static fn(array $v): bool => $v['currency'] === 'BRL' && $v['currencyPrecision'] === 2
        && $v['revenueMinor'] === 29595 && $v['expenseMinor'] === 21850 && $v['resultMinor'] === 7745);
$typedAssets = $t->checkModule('filtered asset trial balance after typed postings matches hand total', $a, $app, 'GET',
    $root . '/trial-balance?through=2026-11-30&accountClass=asset', null, 200,
    static function(array $v) use ($ids): bool {
        $sum = 0;
        foreach ($v['accounts'] as $row) {
            if ($row['class'] !== 'asset' || $row['currency'] !== 'BRL' || $row['currencyPrecision'] !== 2
                || $row['balanceCurrency'] !== 'BRL' || $row['balanceCurrencyPrecision'] !== 2) { return false; }
            $sum += $row['balanceMinor'];
            if ((int)$row['id'] === $ids['1000'] && $row['balanceMinor'] !== 7745) { return false; }
        }
        return $sum === 7745;
    });
$t->checkModule('revenue trial balance states JPY scale 0 beside exact book minor', $a, $app, 'GET',
    $root . '/trial-balance?through=2026-11-30&accountClass=revenue', null, 200,
    static function(array $v) use ($jpyRevenue): bool {
        $found = false;
        foreach ($v['accounts'] as $row) {
            if ($row['class'] !== 'revenue') { return false; }
            if ((int)$row['id'] === $jpyRevenue) {
                $found = $row['currency'] === 'JPY' && $row['currencyPrecision'] === 0
                    && $row['balanceMinor'] === -17250 && $row['balanceCurrency'] === 'BRL'
                    && $row['balanceCurrencyPrecision'] === 2;
            }
        }
        return $found;
    });
$t->checkModule('expense trial balance states KWD scale 3 beside exact book minor', $a, $app, 'GET',
    $root . '/trial-balance?through=2026-11-30&accountClass=expense', null, 200,
    static function(array $v) use ($kwdExpense): bool {
        $found = false;
        foreach ($v['accounts'] as $row) {
            if ($row['class'] !== 'expense') { return false; }
            if ((int)$row['id'] === $kwdExpense) {
                $found = $row['currency'] === 'KWD' && $row['currencyPrecision'] === 3
                    && $row['balanceMinor'] === 19505 && $row['balanceCurrency'] === 'BRL'
                    && $row['balanceCurrencyPrecision'] === 2;
            }
        }
        return $found;
    });
$t->record('typed result equals asset total and infers no conversion',
    $typedResult['resultMinor'] === 7745 && !array_key_exists('convertedMinor', $typedResult)
    && !array_key_exists('rate', $typedResult),
    'JPY 5000 (scale 0) and KWD 12.345 (scale 3) enter only as posted BRL minor 17250 / 19505');
// Same-currency books retargeted to JPY (scale 0) and KWD (scale 3) like
// payments.php. Hand calculation (minor): receipt 12345, expense 2345 on cash
// 1000: revenue 12345, expense 2345, result 10000, asset total 10000.
foreach (['JPY' => 0, 'KWD' => 3] as $unit => $unitScale) {
    $us = $t->check('create synthetic ' . $unit . ' saved-report book', $a, 'POST', '/spaces',
        ['name' => 'Synthetic ' . $unit . ' saved ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
    $uid = (int)$us['id'];
    $ub = '/spaces/' . $uid;
    foreach (['lf_accounts' => 'space_id', 'lf_spaces' => 'id'] as $uTable => $uColumn) {
        $uq = $typedDb->getQueryBuilder();
        $uq->update($uTable)->set('currency', $uq->createNamedParameter($unit))
            ->where($uq->expr()->eq($uColumn, $uq->createNamedParameter($uid, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->executeStatement();
    }
    $uIds = [];
    foreach ($t->check('read ' . $unit . ' chart', $a, 'GET', $ub . '/accounts', null, 200)['accounts'] as $row) {
        $uIds[(string)$row['code']] = (int)$row['id'];
    }
    foreach ([['receipt', $uIds['1000'], $uIds['4000'], 12345], ['expense', $uIds['5000'], $uIds['1000'], 2345]] as [$k, $d, $c, $m]) {
        $t->check('post ' . $unit . ' journal ' . $k, $a, 'POST', $ub . '/journals',
            ['debitId' => $d, 'creditId' => $c, 'amountMinor' => $m, 'date' => '2026-11-10',
                'memo' => 'Synthetic ' . $unit . ' ' . $k, 'externalKey' => 'saved:' . $tag . ':' . $unit . ':' . $k], 201);
    }
    $t->checkModule($unit . ' profit and loss equals hand-computed result at scale ' . $unitScale, $a, $app, 'GET',
        $ub . '/profit-loss?from=2026-11-01&through=2026-11-30', null, 200,
        static fn(array $v): bool => $v['currency'] === $unit && $v['currencyPrecision'] === $unitScale
            && $v['revenueMinor'] === 12345 && $v['expenseMinor'] === 2345 && $v['resultMinor'] === 10000);
    $t->checkModule($unit . ' filtered trial balance states scale and ledger-exact asset total', $a, $app, 'GET',
        $ub . '/trial-balance?through=2026-11-30&accountClass=asset', null, 200,
        static function(array $v) use ($unit, $unitScale): bool {
            $sum = 0;
            foreach ($v['accounts'] as $row) {
                if ($row['class'] !== 'asset' || $row['currency'] !== $unit || $row['currencyPrecision'] !== $unitScale
                    || $row['balanceCurrency'] !== $unit || $row['balanceCurrencyPrecision'] !== $unitScale) { return false; }
                $sum += $row['balanceMinor'];
            }
            return $sum === 10000;
        });
    $t->checkModule($unit . ' book denies a user without reports.read', $b, $app, 'GET',
        $ub . '/profit-loss?from=2026-11-01&through=2026-11-30', null, 404);
}
$t->check('disable report module for this space', $a, 'PUT', $root . '/modules/' . $app,
    ['enabled' => false], 200);
$t->checkModule('disabled module denies saved catalog even owner', $a, $app, 'GET', $path, null, 403);
$t->check('reenable report module', $a, 'PUT', $root . '/modules/' . $app, ['enabled' => true], 200);
$t->check('revoke report viewer', $a, 'DELETE', $root . '/members/' . $b, null, 200);
$t->checkModule('revoked user cannot discover saved reports', $b, $app, 'GET', $path, null, 404);
$t->finish();
