<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_reports';
$tag = bin2hex(random_bytes(7));
$space = $t->check('create isolated general-ledger space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic general ledger ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . $space['id'];
$chart = $t->check('read chart', $a, 'GET', $base . '/accounts', null, 200);
$accounts = array_column($chart['accounts'], 'id', 'code');
$cash = (int)$accounts['1000'];
$income = (int)$accounts['4000'];
$expense = (int)$accounts['5000'];
$period = '?accountId=' . $cash . '&from=2026-01-01&through=2099-12-31';
$reportPath = $base . '/general-ledger' . $period;
$exportPath = $base . '/general-ledger/export' . $period;
$empty = $t->checkModule('empty account has exact zero balance and no cursor', $a, $app, 'GET', $reportPath,
    null, 200, static fn(array $v): bool => $v['openingMinor'] === '0' && $v['closingMinor'] === '0'
        && $v['rowCount'] === 0 && $v['rows'] === [] && $v['nextCursor'] === null);
$make = static function(string $suffix, string $date, int $debit, int $credit, int $amount) use ($t, $a, $base, $tag): array {
    return $t->check('post ledger journal ' . $suffix, $a, 'POST', $base . '/journals',
        ['debitId' => $debit, 'creditId' => $credit, 'amountMinor' => $amount,
         'date' => $date, 'memo' => 'Synthetic ledger ' . $suffix,
         'externalKey' => 'gl:' . $tag . ':' . $suffix], 201);
};
$make('opening', '2025-12-31', $cash, $income, 10000);
$make('outside', '2100-01-01', $cash, $income, 777);
$first = $make('debit', '2026-01-01', $cash, $income, 1250);
$second = $make('credit', '2026-01-01', $expense, $cash, 350);
for ($i = 0; $i < 50; ++$i) {
    $make('same-day-' . $i, '2026-01-01', $cash, $income, 1);
}
$reversal = $t->check('reverse original credit without deleting either journal', $a, 'POST',
    $base . '/journals/' . $second['id'] . '/reverse', null, 200);
$make('unrelated', '2026-01-01', $expense, $income, 555);
$t->checkModule('prior empty snapshot is stale after postings', $a, $app, 'GET',
    $reportPath . '&snapshot=' . $empty['snapshot'], null, 409);
$page = $t->checkModule('ledger opening, closing and total independent of 50-row page', $a, $app, 'GET',
    $reportPath, null, 200, static fn(array $v): bool =>
        $v['basis'] === 'posted_debit_positive' && $v['currency'] === 'BRL'
        && $v['openingMinor'] === '10000' && $v['closingMinor'] === '11300'
        && $v['pageOpeningMinor'] === '10000' && $v['rowCount'] === 53
        && count($v['rows']) === 50 && $v['nextCursor'] !== null
        && $v['rows'][0]['journalId'] === $first['id'] && $v['rows'][0]['amountMinor'] === '1250'
        && $v['rows'][0]['debitMinor'] === '1250' && $v['rows'][0]['creditMinor'] === '0'
        && $v['rows'][1]['journalId'] === $second['id'] && $v['rows'][1]['amountMinor'] === '-350'
        && $v['rows'][1]['debitMinor'] === '0' && $v['rows'][1]['creditMinor'] === '350');
$snapshot = '&snapshot=' . $page['snapshot'];
$cursor = '&' . http_build_query($page['nextCursor']);
$next = $t->checkModule('same-day cursor resumes true running balance and preserves reversal', $a, $app,
    'GET', $reportPath . $snapshot . $cursor, null, 200,
    static fn(array $v): bool => $v['rowCount'] === 53 && count($v['rows']) === 3
        && $v['pageOpeningMinor'] === $page['rows'][49]['runningMinor']
        && $v['rows'][2]['journalId'] === $reversal['id']
        && $v['rows'][2]['reversedJournalId'] === $second['id']
        && $v['rows'][2]['amountMinor'] === '350' && $v['rows'][2]['runningMinor'] === '11300'
        && $v['closingMinor'] === '11300' && $v['nextCursor'] === null);
$all = array_merge($page['rows'], $next['rows']);
$t->record('all 53 posting IDs unique and ordered, exact balances reconcile',
    count(array_unique(array_column($all, 'postingId'))) === 53
    && array_reduce($all, static fn(int $sum, array $r): int => $sum + (int)$r['amountMinor'], 10000) === 11300,
    '53 rows, opening plus signed movements equals closing');
$t->checkModule('larger export batch includes the complete browsing snapshot', $a, $app, 'GET',
    $exportPath . $snapshot, null, 200, static fn(array $v): bool =>
        $v === array_replace($page, ['rows' => $all, 'nextCursor' => null]));
$t->checkModule('export includes all remaining rows in the same snapshot', $a, $app, 'GET',
    $exportPath . $snapshot . $cursor, null, 200, static fn(array $v): bool => $v === $next);
$t->checkModule('trial balance agrees with full ledger closing', $a, $app, 'GET',
    $base . '/trial-balance?through=2099-12-31', null, 200,
    static fn(array $v): bool => (int)array_column($v['accounts'], 'balanceMinor', 'id')[$cash] === 11300);
$t->checkModule('one-day inclusive period has 52 original movements', $a, $app, 'GET',
    $base . '/general-ledger?accountId=' . $cash . '&from=2026-01-01&through=2026-01-01', null, 200,
    static fn(array $v): bool => $v['rowCount'] === 52 && $v['openingMinor'] === '10000'
        && $v['closingMinor'] === '10950');
$t->checkModule('revenue credit balance uses same signed accounting basis', $a, $app, 'GET',
    $base . '/general-ledger?accountId=' . $income . '&from=2026-01-01&through=2026-01-01', null, 200,
    static fn(array $v): bool => $v['openingMinor'] === '-10000' && $v['closingMinor'] === '-11855');
$journalPath = $base . '/general-ledger/journals/' . $reversal['id'];
$t->checkModule('journal detail includes actual reversed journal and exact balanced sides', $a, $app, 'GET',
    $journalPath, null, 200, static fn(array $v): bool => $v['reversedJournalId'] === $second['id']
        && count($v['postings']) === 2
        && array_sum(array_column($v['postings'], 'amountMinor')) === 0);
$t->checkModule('invalid cursor without snapshot denied', $a, $app, 'GET', $reportPath . $cursor, null, 422);
$t->checkModule('cursor not pointing at a real scoped posting denied', $a, $app, 'GET',
    $reportPath . $snapshot . '&afterDate=2026-01-01&afterId=999999999', null, 422);
$t->checkModule('snapshot cannot be reused across period', $a, $app, 'GET',
    $base . '/general-ledger?accountId=' . $cash . '&from=2026-02-01&through=2099-12-31' . $snapshot, null, 409);
$t->checkModule('invalid calendar date denied', $a, $app, 'GET',
    $base . '/general-ledger?accountId=' . $cash . '&from=2026-02-30&through=2099-12-31', null, 422);
$t->checkModule('outside user cannot read report', $b, $app, 'GET', $reportPath, null, 404);
$t->checkModule('outside user cannot export report', $b, $app, 'GET', $exportPath . $snapshot, null, 404);
$t->checkModule('outside user cannot inspect journal', $b, $app, 'GET', $journalPath, null, 404);
$other = $t->check('create another workspace', $b, 'POST', '/spaces',
    ['name' => 'Synthetic unrelated ledger', 'kind' => 'personal', 'currency' => 'BRL'], 201);
$otherChart = $t->check('read unrelated chart', $b, 'GET', '/spaces/' . $other['id'] . '/accounts', null, 200);
$foreign = (int)$otherChart['accounts'][0]['id'];
$t->checkModule('foreign account ID does not leak', $a, $app, 'GET',
    $base . '/general-ledger?accountId=' . $foreign . '&from=2026-01-01&through=2099-12-31', null, 404);
$t->checkModule('own workspace cannot read foreign journal ID', $b, $app, 'GET',
    '/spaces/' . $other['id'] . '/general-ledger/journals/' . $reversal['id'], null, 404);
$t->check('grant viewer report access', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer can read but not export', $b, $app, 'GET', $reportPath, null, 200);
$t->checkModule('viewer export capability is denied', $b, $app, 'GET', $exportPath . $snapshot, null, 403);
$t->check('grant auditor export access', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'auditor'], 200);
$t->checkModule('auditor can export the authorized account', $b, $app, 'GET', $exportPath . $snapshot, null, 200);
$t->check('revoke auditor access', $a, 'DELETE', $base . '/members/' . $b, null, 200);
$t->checkModule('revocation denies continuation of previously authorized export', $b, $app, 'GET',
    $exportPath . $snapshot . $cursor, null, 404);
$make('new-backdated', '2025-12-30', $cash, $income, 9);
$t->checkModule('backdated posting invalidates prior page cursor', $a, $app, 'GET',
    $reportPath . $snapshot . $cursor, null, 409);
$t->checkModule('backdated posting invalidates prior export', $a, $app, 'GET',
    $exportPath . $snapshot, null, 409);
$t->checkModule('fresh report includes backdated opening exactly', $a, $app, 'GET',
    $reportPath, null, 200, static fn(array $v): bool => $v['openingMinor'] === '10009'
        && $v['closingMinor'] === '11309' && $v['rowCount'] === 53);
// Exercise the actual export page boundary, not only a 50-row browsing cursor.
for ($i = 0; $i < 198; ++$i) {
    $make('export-batch-' . $i, '2026-01-02', $cash, $income, 1);
}
$largeReport = $t->checkModule('interactive browsing stays bounded at 50 rows', $a, $app, 'GET',
    $reportPath, null, 200, static fn(array $v): bool => $v['rowCount'] === 251
        && count($v['rows']) === 50 && $v['nextCursor'] !== null);
$largeSnapshot = '&snapshot=' . $largeReport['snapshot'];
$exportFirst = $t->checkModule('export uses a bounded 250-row batch', $a, $app, 'GET',
    $exportPath . $largeSnapshot, null, 200, static fn(array $v): bool =>
        $v['rowCount'] === 251 && count($v['rows']) === 250
        && $v['openingMinor'] === '10009' && $v['closingMinor'] === '11507'
        && $v['nextCursor'] !== null);
$exportNext = $t->checkModule('export continuation has exact prefix and final row', $a, $app, 'GET',
    $exportPath . $largeSnapshot . '&' . http_build_query($exportFirst['nextCursor']), null, 200,
    static fn(array $v): bool => count($v['rows']) === 1 && $v['nextCursor'] === null
        && $v['pageOpeningMinor'] === $exportFirst['rows'][249]['runningMinor']
        && $v['rows'][0]['runningMinor'] === '11507' && $v['closingMinor'] === '11507');
$exportRows = array_merge($exportFirst['rows'], $exportNext['rows']);
$t->record('all 251 exported posting IDs are unique and exact balances reconcile',
    count(array_unique(array_column($exportRows, 'postingId'))) === 251
    && array_reduce($exportRows, static fn(int $sum, array $r): int => $sum + (int)$r['amountMinor'], 10009) === 11507,
    '251 rows across two export pages');
// Qualified foreign-unit books post and report in their own exact scale and
// stay financially independent of the BRL book above.
foreach (['JPY' => [0, 5000, 1234], 'KWD' => [3, 12345, 2001]] as $code => [$scale, $amountA, $amountB]) {
    $fb = $t->check('create independent ' . $code . ' ledger', $a, 'POST', '/spaces',
        ['name' => 'Synthetic ' . $code . ' ledger ' . $tag, 'kind' => 'personal', 'currency' => $code], 201);
    $fBase = '/spaces/' . $fb['id'];
    $fChart = $t->check('read ' . $code . ' chart', $a, 'GET', $fBase . '/accounts', null, 200);
    $fAcc = array_column($fChart['accounts'], 'id', 'code');
    $fCash = (int)$fAcc['1000'];
    foreach ([[$amountA, 'a', (int)$fAcc['4000']], [$amountB, 'b', (int)$fAcc['4000']]] as [$amt, $sfx, $cr]) {
        $t->check('post ' . $code . ' journal ' . $sfx, $a, 'POST', $fBase . '/journals',
            ['debitId' => $fCash, 'creditId' => $cr, 'amountMinor' => $amt,
             'date' => '2026-03-01', 'memo' => 'Synthetic ' . $code . ' ' . $sfx,
             'externalKey' => 'gl-' . $code . ':' . $tag . ':' . $sfx], 201);
    }
    $total = $amountA + $amountB;
    $fLedger = $t->checkModule($code . ' general ledger uses book currency, precision and exact totals', $a, $app, 'GET',
        $fBase . '/general-ledger?accountId=' . $fCash . '&from=2026-01-01&through=2099-12-31', null, 200,
        static fn(array $v): bool => $v['currency'] === $code && $v['currencyPrecision'] === $scale
            && $v['openingMinor'] === '0' && $v['closingMinor'] === (string)$total && $v['rowCount'] === 2);
    $t->checkModule($code . ' general-ledger export keeps the book currency and precision', $a, $app, 'GET',
        $fBase . '/general-ledger/export?accountId=' . $fCash . '&from=2026-01-01&through=2099-12-31'
            . '&snapshot=' . $fLedger['snapshot'], null, 200,
        static fn(array $v): bool => $v['currency'] === $code && $v['currencyPrecision'] === $scale
            && $v['closingMinor'] === (string)$total && $v['rowCount'] === 2 && count($v['rows']) === 2);
    $t->checkModule($code . ' trial balance agrees with ledger', $a, $app, 'GET',
        $fBase . '/trial-balance?through=2099-12-31', null, 200,
        static fn(array $v): bool => (int)array_column($v['accounts'], 'balanceMinor', 'id')[$fCash] === $total);
    // Hand calculation: both journals debit cash and credit revenue, so debit
    // and absolute credit totals are each $total at the registered scale.
    $fControls = [['name' => 'ledger_debit_total', 'minor' => (string)$total],
        ['name' => 'ledger_credit_total', 'minor' => (string)$total]];
    $t->checkModule($code . ' ledger controls use the registered scale and exact totals on the cutoff date', $a, $app, 'GET',
        $fBase . '/ledger-controls?effectiveOn=2026-03-01', null, 200,
        static fn(array $v): bool => $v['cutoff'] === '2026-03-01T23:59:59Z' && $v['currency'] === $code
            && $v['currencyPrecision'] === $scale && $v['destination']['cutoff'] === $v['cutoff']
            && $v['destination']['scopes'] === [['workspaceId' => (string)$fb['id'], 'currency' => $code,
                'scale' => $scale, 'controls' => $fControls]]
            && $v['unavailable'] === []
            && array_column($v['accounts'], 'balanceMinor', 'id')[$fCash] === (string)$total);
    $t->checkModule($code . ' ledger controls before the cutoff are an explicit zero', $a, $app, 'GET',
        $fBase . '/ledger-controls?effectiveOn=2026-02-28', null, 200,
        static fn(array $v): bool => array_column($v['destination']['scopes'][0]['controls'], 'minor', 'name')
            === ['ledger_debit_total' => '0', 'ledger_credit_total' => '0']);
    $t->checkModule($code . ' outside user cannot read the foreign-unit ledger', $b, $app, 'GET',
        $fBase . '/general-ledger?accountId=' . $fCash . '&from=2026-01-01&through=2099-12-31', null, 404);
}
$t->checkModule('BRL book is unchanged by foreign-unit books', $a, $app, 'GET', $reportPath, null, 200,
    static fn(array $v): bool => $v['currency'] === 'BRL' && $v['currencyPrecision'] === 2
        && $v['openingMinor'] === '10009' && $v['closingMinor'] === '11507' && $v['rowCount'] === 251);

// Destination ledger controls (#377). Hand calculation: every journal debits one
// account and credits another by the same amount, so debit and absolute credit
// totals are each the sum of the journal amounts on or before the cutoff.
// 2025-12-30: backdated 9. 2025-12-31: + opening 10000 = 10009.
// 2026-01-01: + 1250 + 350 + 50x1 + 555 = 12214 (the reversal is dated later).
// 2099-12-31: + reversal 350 + 198x1 = 12762. 2100-01-01 (on the boundary): + 777 = 13539.
$ctl = static fn(string $date): string => $base . '/ledger-controls?effectiveOn=' . $date;
$totals = static fn(array $v): array => array_column($v['destination']['scopes'][0]['controls'], 'minor', 'name');
foreach (['2025-12-30' => '9', '2025-12-31' => '10009', '2026-01-01' => '12214',
    '2099-12-31' => '12762', '2100-01-01' => '13539'] as $date => $sum) {
    $t->checkModule('ledger controls at ' . $date . ' are exact and independent of conventions', $a, $app, 'GET',
        $ctl($date), null, 200, static fn(array $v): bool => $v['cutoff'] === $date . 'T23:59:59Z'
            && $v['basis'] === 'posted_debit_positive' && $v['currencyPrecision'] === 2
            && $totals($v) === ['ledger_debit_total' => $sum, 'ledger_credit_total' => $sum]
            && $v['destination']['scopes'][0]['workspaceId'] === (string)$space['id']
            && $v['destination']['scopes'][0]['scale'] === 2 && $v['unavailable'] === []);
}
$t->checkModule('ledger controls with the matching explicit cutoff label are accepted', $a, $app, 'GET',
    $ctl('2026-01-01') . '&cutoff=2026-01-01T23%3A59%3A59Z', null, 200);
$t->checkModule('incompatible cutoff is rejected and never adjusted', $a, $app, 'GET',
    $ctl('2026-01-01') . '&cutoff=2026-01-01T00%3A00%3A00Z', null, 422);
$t->checkModule('invalid calendar effective date is rejected', $a, $app, 'GET', $ctl('2026-02-30'), null, 422);
$t->checkModule('malformed continuation is rejected', $a, $app, 'GET', $ctl('2026-01-01') . '&continuation=not-a-token', null, 422);
for ($i = 0; $i < 55; ++$i) {
    $t->check('create zero-posting account ' . $i, $a, 'POST', $base . '/accounts',
        ['code' => 'CTL' . $i . '-' . strtoupper(substr($tag, 0, 6)), 'name' => 'Synthetic zero ' . $i, 'class' => 'asset'], 201);
}
// The harness has no database handle, so zero financial writes is proven through
// the public read APIs. The probe captures whole-ledger state: every account's
// id, code, debit, credit and balance walked through all ledger-controls pages
// (plus totals and fingerprint), the unpaged trial balance, the general-ledger
// snapshot and the general-ledger rowCount of every account. Deep equality
// before and after detects in-place updates and rows beyond the first page.
$probe = static function () use ($t, $a, $app, $base, $ctl, $reportPath): array {
    $failed = [];
    $accounts = [];
    $totalsSeen = null;
    $fingerprint = null;
    $url = $ctl('2099-12-31');
    $pageCount = 0;
    do {
        $read = $t->requestModule($a, $app, 'GET', $url);
        $body = $read['body'] ?? null;
        if ($read['code'] !== 200 || !is_array($body) || !is_array($body['accounts'] ?? null)) {
            $failed[] = 'controls page ' . $pageCount;
            break;
        }
        foreach ($body['accounts'] as $row) {
            $accounts[] = ['id' => $row['id'], 'code' => $row['code'], 'debitMinor' => $row['debitMinor'],
                'creditMinor' => $row['creditMinor'], 'balanceMinor' => $row['balanceMinor']];
        }
        $totalsSeen ??= $body['destination'] ?? null;
        $fingerprint ??= $body['fingerprint'] ?? null;
        $next = $body['nextContinuation'] ?? null;
        $url = $ctl('2099-12-31') . '&continuation=' . $next;
        ++$pageCount;
    } while ($next !== null && $pageCount < 20);
    if ($accounts === [] || $totalsSeen === null || $fingerprint === null) {
        $failed[] = 'controls empty';
    }
    // Only accounts with postings need a general-ledger read: zero-posting accounts
    // are already covered exactly by the controls pages, and this keeps each probe
    // far inside the per-workspace LedgerQueryBudget admission limit.
    $rows = [];
    foreach ($accounts as $account) {
        if ($account['debitMinor'] === '0' && $account['creditMinor'] === '0') {
            continue;
        }
        $read = $t->requestModule($a, $app, 'GET', $base . '/general-ledger?accountId=' . $account['id']
            . '&from=2000-01-01&through=2099-12-31');
        $count = $read['body']['rowCount'] ?? null;
        if ($read['code'] !== 200 || !is_int($count)) {
            $failed[] = 'general-ledger ' . $account['id'];
            $count = null;
        }
        $rows[(string)$account['id']] = $count;
    }
    $trial = $t->requestModule($a, $app, 'GET', $base . '/trial-balance?through=2099-12-31');
    $ledger = $t->requestModule($a, $app, 'GET', $reportPath);
    if ($trial['code'] !== 200 || !is_array($trial['body'] ?? null) || $trial['body'] === []) {
        $failed[] = 'trial-balance';
    }
    $snapshotValue = $ledger['body']['snapshot'] ?? null;
    if ($ledger['code'] !== 200 || !is_string($snapshotValue) || !preg_match('/^[0-9a-f]+$/', $snapshotValue)) {
        $failed[] = 'general-ledger snapshot';
    }
    return ['failed' => $failed, 'pages' => $pageCount, 'accounts' => $accounts, 'destination' => $totalsSeen,
        'fingerprint' => $fingerprint, 'rowCounts' => $rows, 'trial' => $trial['body'] ?? null,
        'snapshot' => $ledger['body']['snapshot'] ?? null];
};
$writesBefore = $probe();
$snapshotBefore = $t->checkModule('general ledger snapshot before controls', $a, $app, 'GET', $reportPath, null, 200)['snapshot'];
$trialBefore = $t->checkModule('trial balance before controls', $a, $app, 'GET',
    $base . '/trial-balance?through=2099-12-31', null, 200);
$first = $t->checkModule('ledger controls first page is bounded to 50 accounts in id order', $a, $app, 'GET',
    $ctl('2099-12-31'), null, 200, static fn(array $v): bool => count($v['accounts']) === 50
        && $v['nextContinuation'] !== null && $totals($v) === ['ledger_debit_total' => '12762', 'ledger_credit_total' => '12762']);
$collected = $first['accounts'];
$pages = 1;
$token = $first['nextContinuation'];
while ($token !== null) {
    $next = $t->checkModule('ledger controls continuation keeps cutoff, fingerprint and totals', $a, $app, 'GET',
        $ctl('2099-12-31') . '&continuation=' . $token, null, 200,
        static fn(array $v): bool => $v['fingerprint'] === $first['fingerprint'] && $v['cutoff'] === $first['cutoff']
            && $v['destination'] === $first['destination']);
    $collected = array_merge($collected, $next['accounts']);
    $token = $next['nextContinuation'];
    ++$pages;
}
$ids = array_column($collected, 'id');
$sorted = $ids;
sort($sorted);
$byId = array_column($collected, null, 'id');
$t->record('ledger control pages cover every account once in id order, including zero-posting accounts',
    $pages > 1 && $ids === $sorted && count(array_unique($ids)) === count($ids)
    && count($ids) >= 55 + count($chart['accounts'])
    && count(array_filter($collected, static fn(array $r): bool => str_starts_with($r['code'], 'CTL')
        && $r['balanceMinor'] === '0' && $r['debitMinor'] === '0' && $r['creditMinor'] === '0')) === 55,
    $pages . ' pages');
$t->record('ledger control account balances are exact, signed debit-positive and sum to the totals',
    $byId[$cash]['balanceMinor'] === '11507' && $byId[$cash]['debitMinor'] === '11857'
    && $byId[$cash]['creditMinor'] === '350' && $byId[$income]['balanceMinor'] === '-12062'
    && $byId[$income]['creditMinor'] === '12062' && $byId[$income]['debitMinor'] === '0'
    && $byId[$expense]['balanceMinor'] === '555' && $byId[$expense]['debitMinor'] === '905'
    && $byId[$expense]['creditMinor'] === '350'
    && array_sum(array_column($collected, 'debitMinor')) === 12762
    && array_sum(array_column($collected, 'creditMinor')) === 12762
    && array_sum(array_column($collected, 'balanceMinor')) === 0,
    'cash 11507, revenue -12062, expense 555');
$t->checkModule('repeated controls reads are identical and wrote nothing', $a, $app, 'GET', $ctl('2099-12-31'), null, 200,
    static fn(array $v): bool => $v === $first);
$t->checkModule('general ledger snapshot is unchanged by controls', $a, $app, 'GET', $reportPath, null, 200,
    static fn(array $v): bool => $v['snapshot'] === $snapshotBefore);
$t->checkModule('trial balance is unchanged by controls', $a, $app, 'GET',
    $base . '/trial-balance?through=2099-12-31', null, 200, static fn(array $v): bool => $v === $trialBefore);
$writesAfter = $probe();
$t->record('controls reads left whole-ledger account, balance, report and fingerprint state unchanged',
    $writesBefore['failed'] === [] && $writesAfter['failed'] === [] && $writesBefore['pages'] > 1
    && count($writesBefore['accounts']) >= 55 + count($chart['accounts'])
    && $writesAfter === $writesBefore,
    'failed before: ' . json_encode($writesBefore['failed']) . ', failed after: ' . json_encode($writesAfter['failed'])
    . ', accounts: ' . count($writesBefore['accounts']));
$t->checkModule('continuation cannot change the cutoff date', $a, $app, 'GET',
    $ctl('2099-12-30') . '&continuation=' . $first['nextContinuation'], null, 422);
$t->checkModule('outside user cannot read ledger controls', $b, $app, 'GET', $ctl('2099-12-31'), null, 404);
$t->checkModule('foreign workspace cannot use a continuation of another workspace', $b, $app, 'GET',
    '/spaces/' . $other['id'] . '/ledger-controls?effectiveOn=2099-12-31&continuation=' . $first['nextContinuation'], null, 422);
$t->checkModule('foreign workspace controls are its own empty ledger', $b, $app, 'GET',
    '/spaces/' . $other['id'] . '/ledger-controls?effectiveOn=2099-12-31', null, 200,
    static fn(array $v): bool => $v['destination']['scopes'][0]['workspaceId'] === (string)$other['id']
        && array_column($v['destination']['scopes'][0]['controls'], 'minor', 'name')
            === ['ledger_debit_total' => '0', 'ledger_credit_total' => '0']);
// A concurrent ledger change after the first page makes the continuation stale.
$make('after-controls-page', '2026-01-02', $cash, $income, 1);
$t->checkModule('stale continuation is rejected after a relevant ledger change', $a, $app, 'GET',
    $ctl('2099-12-31') . '&continuation=' . $first['nextContinuation'], null, 409);
$t->checkModule('fresh controls include the new posting exactly', $a, $app, 'GET', $ctl('2099-12-31'), null, 200,
    static fn(array $v): bool => $totals($v) === ['ledger_debit_total' => '12763', 'ledger_credit_total' => '12763']
        && $v['fingerprint'] !== $first['fingerprint']);
// Migration control totals expose the independent, ledger-backed bank closing balance by default
// (posted bank postings up to the inclusive cutoff day), next to the receivable and payable controls.
$bankControl = static function(array $v): ?string {
    foreach ($v['scopes'] as $s) {
        if ($s['currency'] === 'BRL') {
            foreach ($s['controls'] as $c) {
                if ($c['name'] === 'bank_closing_balance') {
                    return $c['minor'];
                }
            }
        }
    }
    return null;
};
$plainControlsAt = static fn(string $day): string => $base . '/migration-control-totals?cutoff=' . $day . 'T00:00:00Z';
$controlsAt = static fn(string $day): string => $plainControlsAt($day) . '&includeBankClosing=true';
$controlNames = static function(array $v): array {
    $names = [];
    foreach ($v['scopes'] as $s) {
        foreach ($s['controls'] as $c) {
            $names[] = $c['name'];
        }
    }
    return $names;
};
$t->checkModule('the default migration controls stay receivable and payable only despite bank postings',
    $a, $app, 'GET', $plainControlsAt('2099-12-31'), null, 200,
    static fn(array $v): bool => $bankControl($v) === null && !in_array('bank_closing_balance', $controlNames($v), true));
$t->checkModule('an explicit false keeps the default receivable and payable only', $a, $app, 'GET',
    $plainControlsAt('2099-12-31') . '&includeBankClosing=false', null, 200,
    static fn(array $v): bool => $bankControl($v) === null);
$t->checkModule('migration controls carry the posted bank closing balance, equal to the ledger closing',
    $a, $app, 'GET', $controlsAt('2099-12-31'), null, 200,
    static fn(array $v): bool => $bankControl($v) === '11508');
$t->checkModule('the bank closing control stops at the inclusive cutoff day, before later postings',
    $a, $app, 'GET', $controlsAt('2025-12-31'), null, 200,
    static fn(array $v): bool => $bankControl($v) === '10009');
$t->checkModule('a cutoff after the far-future journal includes it exactly', $a, $app, 'GET',
    $controlsAt('2100-01-01'), null, 200, static fn(array $v): bool => $bankControl($v) === '12285');
$t->checkModule('a cutoff before any posting has no ledger evidence and no bank control', $a, $app, 'GET',
    $controlsAt('2020-01-01'), null, 200, static fn(array $v): bool => $bankControl($v) === null);
// No built-in role lacks reports.read, so (as in reports-cash-flow.php) a member
// without a usable capability is a member of a workspace whose reports module is
// disabled: the repository contract is 403 for that member (404 is for outsiders).
$capSpace = $t->check('create workspace for the member without reports.read', $a, 'POST', '/spaces',
    ['name' => 'Synthetic no-capability ledger ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$capBase = '/spaces/' . $capSpace['id'];
$t->check('add a member to the no-capability workspace', $a, 'POST', $capBase . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('member with reports.read can read ledger controls', $b, $app, 'GET',
    $capBase . '/ledger-controls?effectiveOn=2026-12-31', null, 200);
$t->check('disable reports for the no-capability workspace', $a, 'PUT', $capBase . '/modules/' . $app, ['enabled' => false], 200);
$t->checkModule('member without reports.read is denied ledger controls with 403', $b, $app, 'GET',
    $capBase . '/ledger-controls?effectiveOn=2026-12-31', null, 403);
$t->checkModule('member without reports.read is denied a continuation with 403', $b, $app, 'GET',
    $capBase . '/ledger-controls?effectiveOn=2026-12-31&continuation=not-a-token', null, 403);
$t->checkModule('outside user still gets 404 for the foreign workspace controls', $b, $app, 'GET',
    $ctl('2099-12-31'), null, 404);

// Member capital and reserve (#403): installed behavior over the real schema. Attribution rows
// are explicit evidence recorded outside this report; a historical equity posting stays
// unattributed and must be listed as unresolved, never guessed, counted or shown as zero.
$equity = (int)$accounts['3000'];
$make('member-equity-unattributed', '2026-02-10', $cash, $equity, 5000);
$me = static fn(string $query): string => $base . '/member-equity' . $query;
$t->checkModule('member equity lists an unattributed equity posting as unresolved, not as a member total', $a, $app, 'GET',
    $me('?year=2026'), null, 200, static fn(array $v): bool =>
        $v['basis'] === 'explicit_member_attribution' && $v['year'] === 2026 && $v['currency'] === 'BRL'
        && $v['members'] === [] && $v['capitalMinor'] === '0' && $v['reserveMinor'] === '0'
        && $v['unresolvedCount'] === 1 && count($v['unresolved']) === 1
        && $v['unresolved'][0]['amountMinor'] === '5000' && $v['unresolved'][0]['reason'] === 'unattributed'
        && $v['unresolved'][0]['date'] === '2026-02-10' && $v['unresolved'][0]['attributionId'] === null
        && in_array(['control' => 'equity_postings', 'reason' => 'unattributed'], $v['unavailable'], true)
        && count($v['months']) === 12);
$t->checkModule('member equity of another year has no unresolved posting', $a, $app, 'GET', $me('?year=2025'), null, 200,
    static fn(array $v): bool => $v['unresolvedCount'] === 0 && $v['unresolved'] === [] && $v['members'] === []);
$t->checkModule('member equity drill-down is empty without attribution evidence', $a, $app, 'GET',
    $base . '/member-equity/postings?year=2026', null, 200,
    static fn(array $v): bool => $v['items'] === [] && $v['nextAfterId'] === null && $v['year'] === 2026);
$t->checkModule('member equity export page is empty without attribution evidence', $a, $app, 'GET',
    $base . '/member-equity/export?year=2026', null, 200,
    static fn(array $v): bool => $v['items'] === [] && $v['nextAfterId'] === null);
$t->checkModule('member equity rejects an invalid year', $a, $app, 'GET', $me('?year=1999'), null, 422);
$t->checkModule('member equity rejects an invalid classification', $a, $app, 'GET',
    $base . '/member-equity/postings?year=2026&classification=bogus', null, 422);
$t->checkModule('member equity rejects an invalid month', $a, $app, 'GET',
    $base . '/member-equity/postings?year=2026&month=13', null, 422);
$t->checkModule('member equity drill-down rejects an oversized page', $a, $app, 'GET',
    $base . '/member-equity/postings?year=2026&limit=51', null, 422);
$t->checkModule('member equity export rejects an oversized page', $a, $app, 'GET',
    $base . '/member-equity/export?year=2026&limit=251', null, 422);
$t->checkModule('member equity rejects a malformed cursor', $a, $app, 'GET',
    $base . '/member-equity/postings?year=2026&afterId=abc', null, 422);
$t->checkModule('member equity does not reveal a foreign contact', $a, $app, 'GET',
    $me('?year=2026&contactId=999999999'), null, 404);
$t->checkModule('outside user cannot read member equity', $b, $app, 'GET', $me('?year=2026'), null, 404);
$t->checkModule('outside user cannot drill down member equity', $b, $app, 'GET',
    $base . '/member-equity/postings?year=2026', null, 404);
$t->checkModule('outside user cannot export member equity', $b, $app, 'GET',
    $base . '/member-equity/export?year=2026', null, 404);
$t->checkModule('another workspace never sees this workspace equity posting', $b, $app, 'GET',
    '/spaces/' . $other['id'] . '/member-equity?year=2026', null, 200,
    static fn(array $v): bool => $v['unresolvedCount'] === 0 && $v['members'] === []);
$t->checkModule('member without reports.read is denied member equity with 403', $b, $app, 'GET',
    $capBase . '/member-equity?year=2026', null, 403);
$t->checkModule('member without reports.read is denied member equity drill-down with 403', $b, $app, 'GET',
    $capBase . '/member-equity/postings?year=2026', null, 403);
$t->checkModule('member without reports.read is denied member equity export with 403', $b, $app, 'GET',
    $capBase . '/member-equity/export?year=2026', null, 403);

// Populated attribution through the real schema, evidence and HTTP routes (#403).
$evFile = 'lf-member-equity-' . $tag . '.txt';
$put = $t->davPut($a, $evFile, 'synthetic member equity evidence ' . $tag, null, true);
$t->record('member equity evidence file created through native WebDAV', $put['code'] === 201, 'HTTP ' . $put['code']);
$evidence = $t->check('link member equity evidence', $a, 'POST', '/evidence/v1/spaces/' . $space['id'] . '/evidence',
    ['fileId' => $t->davIdentity($a, $evFile)['fileId'], 'subjectType' => 'member.equity', 'subjectId' => 'me-' . $tag], 201);
$evidenceId = (string)$evidence['evidenceId'];
$make('member-equity-annual', '2026-02-20', $cash, $equity, 700);
$make('member-equity-refund', '2026-03-05', $equity, $cash, 1200);
$equityRows = $t->checkModule('equity ledger rows in order', $a, $app, 'GET',
    $base . '/general-ledger?accountId=' . $equity . '&from=2026-01-01&through=2099-12-31', null, 200,
    static fn(array $v): bool => array_column($v['rows'], 'amountMinor') === ['-5000', '-700', '1200'])['rows'];
$cashRows = $t->checkModule('cash ledger rows', $a, $app, 'GET', $reportPath, null, 200);
$member = $t->check('create synthetic member', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic member ' . $tag, 'kind' => 'customer'], 201);
$otherMember = $t->check('create second synthetic member', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic other member ' . $tag, 'kind' => 'customer'], 201);
$attr = static fn(int $posting, int $month, string $class, string $origin, string $ev, ?int $contact = null): array => [
    'postingId' => $posting, 'contactId' => $contact ?? (int)$member['id'], 'year' => 2026, 'month' => $month,
    'classification' => $class, 'origin' => $origin, 'evidenceId' => $ev];
$attrPath = $base . '/member-equity/attributions';
$t->checkModule('attribution rejects an unknown evidence reference', $a, $app, 'POST', $attrPath,
    $attr((int)$equityRows[0]['postingId'], 2, 'capital', 'production', 'ev' . str_repeat('0', 32)), 404);
$t->checkModule('attribution rejects a posting outside equity accounts', $a, $app, 'POST', $attrPath,
    $attr((int)$cashRows['rows'][0]['postingId'], 2, 'capital', 'production', $evidenceId), 404);
$t->checkModule('attribution rejects an invalid classification', $a, $app, 'POST', $attrPath,
    $attr((int)$equityRows[0]['postingId'], 2, 'bogus', 'production', $evidenceId), 422);
$t->checkModule('attribution rejects an invalid month', $a, $app, 'POST', $attrPath,
    $attr((int)$equityRows[0]['postingId'], 13, 'capital', 'production', $evidenceId), 422);
$t->checkModule('outside user cannot attribute', $b, $app, 'POST', $attrPath,
    $attr((int)$equityRows[0]['postingId'], 2, 'capital', 'production', $evidenceId), 404);
$t->checkModule('member without reports.manage cannot attribute', $b, $app, 'POST', $capBase . '/member-equity/attributions',
    $attr((int)$equityRows[0]['postingId'], 2, 'capital', 'production', $evidenceId), 403);
$t->checkModule('attribute the integralization to production capital of February', $a, $app, 'POST', $attrPath,
    $attr((int)$equityRows[0]['postingId'], 2, 'capital', 'production', $evidenceId), 200);
$t->checkModule('attribute an annual supplement for the same member and month', $a, $app, 'POST', $attrPath,
    $attr((int)$equityRows[1]['postingId'], 2, 'capital', 'annual', $evidenceId), 200);
$t->checkModule('attribute the refund to March capital', $a, $app, 'POST', $attrPath,
    $attr((int)$equityRows[2]['postingId'], 3, 'capital', 'production', $evidenceId), 200);
$t->checkModule('a posting cannot be attributed twice', $a, $app, 'POST', $attrPath,
    $attr((int)$equityRows[0]['postingId'], 4, 'reserve', 'production', $evidenceId, (int)$otherMember['id']), 409);
// Hand calculation: Feb production +5000 (annual 700 superseded, difference 4300); Mar refund -1200; capital 3800.
$t->checkModule('member equity totals are exact, signed and free of double counting', $a, $app, 'GET',
    $me('?year=2026'), null, 200, static fn(array $v): bool =>
        $v['capitalMinor'] === '3800' && $v['reserveMinor'] === '0' && count($v['members']) === 1
        && $v['members'][0]['contactId'] === (int)$member['id'] && $v['members'][0]['capitalMinor'] === '3800'
        && $v['months'][1]['capitalMinor'] === '5000' && $v['months'][2]['capitalMinor'] === '-1200'
        && $v['members'][0]['months'][1]['capitalMinor'] === '5000'
        && $v['supersededAnnualCount'] === 1 && $v['overlapDifferenceMinor'] === '4300'
        && $v['unresolvedCount'] === 0 && $v['unresolved'] === [] && $v['unavailable'] === []);
$t->checkModule('another member filter has no totals', $a, $app, 'GET',
    $me('?year=2026&contactId=' . $otherMember['id']), null, 200,
    static fn(array $v): bool => $v['members'] === [] && $v['capitalMinor'] === '0');
$t->checkModule('drill-down shows source postings, evidence and counted flags', $a, $app, 'GET',
    $base . '/member-equity/postings?year=2026', null, 200, static fn(array $v): bool =>
        array_column($v['items'], 'equityMinor') === ['5000', '700', '-1200']
        && array_column($v['items'], 'counted') === [true, false, true]
        && array_column($v['items'], 'evidenceId') === [$evidenceId, $evidenceId, $evidenceId]
        && $v['items'][0]['postingId'] === (int)$equityRows[0]['postingId'] && $v['nextAfterId'] === null);
$meFirst = $t->checkModule('drill-down page and filters are keyset-stable', $a, $app, 'GET',
    $base . '/member-equity/postings?year=2026&limit=2', null, 200,
    static fn(array $v): bool => count($v['items']) === 2 && $v['nextAfterId'] === $v['items'][1]['attributionId']
        && preg_match('/^[0-9a-f]{64}$/D', $v['snapshot']) === 1);
$t->checkModule('continuation with the page fingerprint returns the remaining row', $a, $app, 'GET',
    $base . '/member-equity/postings?year=2026&limit=2&afterId=' . $meFirst['nextAfterId'] . '&snapshot=' . $meFirst['snapshot'],
    null, 200, static fn(array $v): bool => array_column($v['items'], 'equityMinor') === ['-1200']
        && $v['snapshot'] === $meFirst['snapshot']);
$t->checkModule('continuation with a different fingerprint is refused as changed', $a, $app, 'GET',
    $base . '/member-equity/export?year=2026&limit=2&afterId=' . $meFirst['nextAfterId'] . '&snapshot=' . str_repeat('0', 64),
    null, 409);
$t->checkModule('continuation without a fingerprint is refused', $a, $app, 'GET',
    $base . '/member-equity/postings?year=2026&limit=2&afterId=' . $meFirst['nextAfterId'], null, 422);
$t->checkModule('drill-down filters by month', $a, $app, 'GET',
    $base . '/member-equity/postings?year=2026&month=3', null, 200,
    static fn(array $v): bool => array_column($v['items'], 'equityMinor') === ['-1200']);
$t->checkModule('export returns the same rows', $a, $app, 'GET', $base . '/member-equity/export?year=2026', null, 200,
    static fn(array $v): bool => array_column($v['items'], 'equityMinor') === ['5000', '700', '-1200']);
$t->checkModule('another workspace sees none of these attributions', $b, $app, 'GET',
    '/spaces/' . $other['id'] . '/member-equity?year=2026', null, 200,
    static fn(array $v): bool => $v['members'] === [] && $v['capitalMinor'] === '0');

// A viewer holds reports.read but not reports.export: read and drill-down succeed, the export is denied
// with 403 and its body carries no attributed row, evidence reference or amount.
$t->check('grant viewer member equity access', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer can read member equity', $b, $app, 'GET', $me('?year=2026'), null, 200,
    static fn(array $v): bool => $v['capitalMinor'] === '3800' && count($v['members']) === 1);
$t->checkModule('viewer can drill down member equity', $b, $app, 'GET',
    $base . '/member-equity/postings?year=2026', null, 200,
    static fn(array $v): bool => array_column($v['items'], 'equityMinor') === ['5000', '700', '-1200']);
$t->checkModule('viewer without reports.export is denied the member equity export with 403', $b, $app, 'GET',
    $base . '/member-equity/export?year=2026', null, 403,
    static fn(array $v): bool => !array_key_exists('items', $v) && !array_key_exists('nextAfterId', $v)
        && !array_key_exists('members', $v) && !str_contains(json_encode($v) ?: '', $evidenceId));
$t->check('revoke viewer member equity access', $a, 'DELETE', $base . '/members/' . $b, null, 200);

// Unresolved reasons of explicit attributions (#403). Year 2027 keeps these postings apart from the exact
// 2026 totals above. evidence_unavailable is reached through the real evidence revoke route; the
// other three reasons cannot be created through the service's own guards (attribute() only accepts a
// posted posting of an equity account in the workspace currency of an existing contact), so they are
// seeded by direct DB mutation after attribution and restored afterwards.
$ev2File = 'lf-member-equity-2-' . $tag . '.txt';
$put2 = $t->davPut($a, $ev2File, 'synthetic evidence 2 ' . $tag, null, true);
$t->record('second member equity evidence file created', $put2['code'] === 201, 'HTTP ' . $put2['code']);
$evidence2 = $t->check('link second member equity evidence', $a, 'POST', '/evidence/v1/spaces/' . $space['id'] . '/evidence',
    ['fileId' => $t->davIdentity($a, $ev2File)['fileId'], 'subjectType' => 'member.equity', 'subjectId' => 'me2-' . $tag], 201);
$thirdMember = $t->check('create third synthetic member', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic third member ' . $tag, 'kind' => 'customer'], 201);
foreach ([['a', '2027-01-01', 1000], ['b', '2027-01-02', 2000], ['c', '2027-01-03', 3000],
    ['d', '2027-01-04', 4000], ['e', '2027-01-05', 500]] as [$sfx, $date, $amount]) {
    $make('member-equity-2027-' . $sfx, $date, $cash, $equity, $amount);
}
$rows2027 = $t->checkModule('equity ledger rows of 2027', $a, $app, 'GET',
    $base . '/general-ledger?accountId=' . $equity . '&from=2027-01-01&through=2027-12-31', null, 200)['rows'];
$post2027 = array_column($rows2027, 'postingId', 'amountMinor');
$t->record('2027 equity postings are credit-negative and complete', count($post2027) === 5
    && isset($post2027['-1000'], $post2027['-2000'], $post2027['-3000'], $post2027['-4000'], $post2027['-500']),
    'rows ' . count($post2027));
$pa = (int)$post2027['-1000'];
$pb = (int)$post2027['-2000'];
$pc = (int)$post2027['-3000'];
$pd = (int)$post2027['-4000'];
$pe = (int)$post2027['-500'];
$attr27 = static fn(int $posting, string $ev, ?int $contact = null): array => [
    'postingId' => $posting, 'contactId' => $contact ?? (int)$member['id'], 'year' => 2027, 'month' => 1,
    'classification' => 'capital', 'origin' => 'production', 'evidenceId' => $ev];
$t->checkModule('attribute 2027 posting a with revocable evidence', $a, $app, 'POST', $attrPath, $attr27($pa, (string)$evidence2['evidenceId']), 200);
$t->checkModule('attribute 2027 posting b', $a, $app, 'POST', $attrPath, $attr27($pb, $evidenceId), 200);
$t->checkModule('attribute 2027 posting c', $a, $app, 'POST', $attrPath, $attr27($pc, $evidenceId), 200);
$t->checkModule('attribute 2027 posting d to the third member', $a, $app, 'POST', $attrPath, $attr27($pd, $evidenceId, (int)$thirdMember['id']), 200);
$t->checkModule('attribute 2027 posting e', $a, $app, 'POST', $attrPath, $attr27($pe, $evidenceId), 200);
$me27 = $me('?year=2027');
$t->checkModule('2027 totals count every verified attribution before any failure', $a, $app, 'GET', $me27, null, 200,
    static fn(array $v): bool => $v['capitalMinor'] === '10500' && count($v['members']) === 2 && $v['unresolvedCount'] === 0);
$t->check('revoke the evidence after attribution', $a, 'POST',
    '/evidence/v1/spaces/' . $space['id'] . '/evidence/' . $evidence2['evidenceId'] . '/revoke', null, 200);
$t->checkModule('revoked evidence leaves the row unresolved, uncounted and the totals reduced by exactly its amount', $a, $app, 'GET', $me27, null, 200,
    static fn(array $v): bool => $v['capitalMinor'] === '9500' && $v['reserveMinor'] === '0'
        && array_column($v['unresolved'], 'reason') === ['evidence_unavailable']
        && array_column($v['unresolved'], 'amountMinor') === ['1000'] && $v['unresolvedCount'] === 1
        && in_array(['control' => 'attribution', 'reason' => 'evidence_unavailable'], $v['unavailable'], true));

$meDb = \OC::$server->get(\OCP\IDBConnection::class);
$mutate = static function (string $table, int $id, array $set) use ($meDb): void {
    $q = $meDb->getQueryBuilder();
    $q->update($table);
    foreach ($set as $column => $value) {
        $q->set($column, $q->createNamedParameter($value, is_int($value)
            ? \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT : \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR));
    }
    $q->where($q->expr()->eq('id', $q->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
        ->executeStatement();
};
$reasons27 = static fn(array $v): array => array_column($v['unresolved'], 'reason');
$mutate('lf_postings', $pb, ['account_id' => $cash]);
$t->checkModule('a posting moved off equity accounts is unresolved as not_equity_account', $a, $app, 'GET', $me27, null, 200,
    static fn(array $v): bool => $v['capitalMinor'] === '7500'
        && $reasons27($v) === ['evidence_unavailable', 'not_equity_account']);
$mutate('lf_postings', $pc, ['currency' => 'USD']);
$t->checkModule('a posting currency differing from the workspace is unresolved as currency_mismatch', $a, $app, 'GET', $me27, null, 200,
    static fn(array $v): bool => $v['capitalMinor'] === '4500'
        && $reasons27($v) === ['evidence_unavailable', 'not_equity_account', 'currency_mismatch']);
$mutate('lf_contacts', (int)$thirdMember['id'], ['space_id' => (int)$other['id']]);
$t->checkModule('an unavailable contact is unresolved as contact_unavailable, never zero', $a, $app, 'GET', $me27, null, 200,
    static fn(array $v): bool => $v['capitalMinor'] === '500' && $v['reserveMinor'] === '0'
        && count($v['members']) === 1 && $v['members'][0]['contactId'] === (int)$member['id']
        && $v['members'][0]['capitalMinor'] === '500' && $v['unresolvedCount'] === 4
        && $reasons27($v) === ['evidence_unavailable', 'not_equity_account', 'currency_mismatch', 'contact_unavailable']);
$t->checkModule('drill-down reports every unresolved reason and counts only the verified row', $a, $app, 'GET',
    $base . '/member-equity/postings?year=2027', null, 200, static fn(array $v): bool =>
        array_column($v['items'], 'counted') === [false, false, false, false, true]
        && array_column($v['items'], 'problem') === ['evidence_unavailable', 'not_equity_account',
            'currency_mismatch', 'contact_unavailable', null]);
$t->checkModule('export reports the same unresolved rows', $a, $app, 'GET',
    $base . '/member-equity/export?year=2027', null, 200, static fn(array $v): bool =>
        array_column($v['items'], 'counted') === [false, false, false, false, true]);
$mutate('lf_contacts', (int)$thirdMember['id'], ['space_id' => (int)$space['id']]);
$mutate('lf_postings', $pc, ['currency' => 'BRL']);
$mutate('lf_postings', $pb, ['account_id' => $equity]);
$t->checkModule('restoring the mutated rows resolves all but the revoked evidence', $a, $app, 'GET', $me27, null, 200,
    static fn(array $v): bool => $v['capitalMinor'] === '9500' && $reasons27($v) === ['evidence_unavailable']);
// attribute() against a concurrent evidence revoke relies on the evidence row lock taken as the first
// statement of its transaction; a truly concurrent run is not asserted here (needs two processes).
$t->checkModule('revoked evidence can no longer back a new attribution', $a, $app, 'POST', $attrPath,
    $attr27($pe, (string)$evidence2['evidenceId']), 404);
$t->davDelete($a, $ev2File);
$t->davDelete($a, $evFile);

// LedgerQueryBudget exhaustion (429 ledger_report_busy) is not asserted with a
// latency-dependent loop here. The deterministic check, which holds the workspace
// admission slots and requests /ledger-controls, lives in
// tests/ci/check-ledger-budget.php. Kept last on purpose.
$t->checkModule('ledger controls reads of this workspace are still admitted by the budget', $a, $app, 'GET',
    $ctl('2099-12-31'), null, 200);
$t->finish();
