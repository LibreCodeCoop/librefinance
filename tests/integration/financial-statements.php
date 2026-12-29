<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(4));
$space = $t->check('create isolated balance sheet ledger', $a, 'POST', '/spaces',
    ['name' => 'Synthetic balance sheet ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$root = '/spaces/' . (int)$space['id'];
$acc = [];
foreach ($t->check('read chart', $a, 'GET', $root . '/accounts', null, 200)['accounts'] as $row) {
    $acc[$row['code']] = (int)$row['id'];
}
$acc['EQCAP'] = (int)$t->check('create capital account', $a, 'POST', $root . '/accounts',
    ['code' => 'EQCAP', 'name' => 'Synthetic share capital', 'class' => 'equity'], 201)['id'];
$acc['MEMA'] = (int)$t->check('create memorandum debit account', $a, 'POST', $root . '/accounts',
    ['code' => 'MEMA', 'name' => 'Synthetic third-party goods', 'class' => 'asset'], 201)['id'];
$acc['MEML'] = (int)$t->check('create memorandum credit account', $a, 'POST', $root . '/accounts',
    ['code' => 'MEML', 'name' => 'Synthetic third-party goods owed', 'class' => 'liability'], 201)['id'];
foreach (['MEMA', 'MEML'] as $code) {
    $t->check('mark ' . $code . ' as memorandum', $a, 'PUT', $root . '/accounts/' . $acc[$code] . '/nature',
        ['nature' => 'memorandum'], 200);
}
$post = static fn (string $key, int $debit, int $credit, int $amount, string $date): array => $t->check(
    'post ' . $key, $a, 'POST', $root . '/journals',
    ['debitId' => $debit, 'creditId' => $credit, 'amountMinor' => $amount, 'date' => $date,
        'memo' => 'Synthetic ' . $key, 'externalKey' => 'bs:' . $tag . ':' . $key], 201);
$post('capital', $acc['1000'], $acc['EQCAP'], 500000, '2026-01-02');
$post('revenue', $acc['1000'], $acc['4000'], 100000, '2026-03-01');
$post('expense', $acc['5000'], $acc['1000'], 30000, '2026-04-01');
$post('memorandum', $acc['MEMA'], $acc['MEML'], 777, '2026-05-01');

$sheet = $root . '/balance-sheet';
$t->check('balance sheet balances with the unclosed result in equity', $a, 'GET', $sheet . '?date=2026-12-31', null, 200,
    static function (array $r) use ($acc): bool {
        $assets = array_column($r['sections']['asset']['accounts'], 'amountMinor', 'id');
        $equity = array_column($r['sections']['equity']['accounts'], 'amountMinor', 'id');
        $memo = array_column($r['sections']['memorandum']['accounts'], 'amountMinor', 'id');
        return $r['date'] === '2026-12-31' && $r['currency'] === 'BRL'
            && $r['sections']['asset']['totalMinor'] === 570000 && ($assets[$acc['1000']] ?? null) === 570000
            && !isset($assets[$acc['MEMA']])
            && $r['sections']['equity']['totalMinor'] === 500000 && ($equity[$acc['EQCAP']] ?? null) === 500000
            && $r['unclosedResultMinor'] === 70000
            && $r['sections']['liability']['totalMinor'] === 0
            && $r['liabilitiesAndEquityMinor'] === 570000 && $r['differenceMinor'] === 0 && $r['balanced'] === true
            && ($memo[$acc['MEMA']] ?? null) === 777 && ($memo[$acc['MEML']] ?? null) === -777
            && $r['sections']['memorandum']['totalMinor'] === 0;
    });
$t->check('balance sheet is as of the date', $a, 'GET', $sheet . '?date=2026-02-01', null, 200,
    static fn (array $r): bool => $r['sections']['asset']['totalMinor'] === 500000
        && $r['unclosedResultMinor'] === 0 && $r['balanced'] === true && $r['sections']['memorandum']['accounts'] === []);
$t->check('balance sheet before any posting is empty and balanced', $a, 'GET', $sheet . '?date=2025-12-31', null, 200,
    static fn (array $r): bool => $r['sections']['asset']['accounts'] === [] && $r['balanced'] === true);
$t->check('invalid date is 422', $a, 'GET', $sheet . '?date=2026-02-30', null, 422,
    static fn (array $r): bool => $r['error'] === 'invalid_date');
$t->check('missing date is 422', $a, 'GET', $sheet, null, 422);
$t->check('outsider cannot read the balance sheet', $b, 'GET', $sheet . '?date=2026-12-31', null, 404);

// --- Income statement, before and after a year-end closing ---------------------------
$income = $root . '/income-statement?from=2026-01-01&to=2026-12-31';
$incomeOk = static function (array $r) use ($acc): bool {
    $revenue = array_column($r['sections']['revenue']['accounts'], 'amountMinor', 'id');
    $expense = array_column($r['sections']['expense']['accounts'], 'amountMinor', 'id');
    return $r['from'] === '2026-01-01' && $r['to'] === '2026-12-31'
        && $r['sections']['revenue']['totalMinor'] === 100000 && ($revenue[$acc['4000']] ?? null) === 100000
        && $r['sections']['expense']['totalMinor'] === 30000 && ($expense[$acc['5000']] ?? null) === 30000
        && $r['netResultMinor'] === 70000;
};
$t->check('income statement of the year', $a, 'GET', $income, null, 200, $incomeOk);
$t->check('income statement of a quarter', $a, 'GET', $root . '/income-statement?from=2026-01-01&to=2026-03-31', null, 200,
    static fn (array $r): bool => $r['sections']['revenue']['totalMinor'] === 100000
        && $r['sections']['expense']['accounts'] === [] && $r['netResultMinor'] === 100000);
$t->check('reversed period is 422', $a, 'GET', $root . '/income-statement?from=2026-12-31&to=2026-01-01', null, 422,
    static fn (array $r): bool => $r['error'] === 'invalid_period');
$t->check('outsider cannot read the income statement', $b, 'GET', $income, null, 404);

// --- Changes in equity, before and after a year-end closing ---------------------------
$changes = $root . '/equity-changes?from=2026-02-01&to=2026-12-31';
$amounts = static fn (array $line): array => [$line['openingMinor'], $line['resultMinor'], $line['transferredMinor'],
    $line['otherMinor'], $line['closingMinor']];
$t->check('the open result is a line of its own in the changes in equity', $a, 'GET', $changes, null, 200,
    static fn (array $r): bool => array_column($r['accounts'], 'id') === [$acc['EQCAP']]
        && $amounts($r['accounts'][0]) === [500000, 0, 0, 0, 500000]
        && $amounts($r['unclosedResult']) === [0, 70000, 0, 0, 70000]
        && $amounts($r['totals']) === [500000, 70000, 0, 0, 570000]);
$t->check('capital paid in the period is another movement', $a, 'GET', $root . '/equity-changes?from=2026-01-01&to=2026-01-31', null, 200,
    static fn (array $r): bool => $amounts($r['totals']) === [0, 0, 0, 500000, 500000]);
$t->check('changes in equity of a reversed period are 422', $a, 'GET', $root . '/equity-changes?from=2026-12-31&to=2026-01-01', null, 422,
    static fn (array $r): bool => $r['error'] === 'invalid_period');
$t->check('changes in equity of an invalid date are 422', $a, 'GET', $root . '/equity-changes?from=2026-02-30&to=2026-12-31', null, 422,
    static fn (array $r): bool => $r['error'] === 'invalid_date');
$t->check('outsider cannot read the changes in equity', $b, 'GET', $changes, null, 404);

// --- Cash flow statement and the activity of the accounts ------------------------------
$cash = $root . '/cash-flow-statement?from=2026-01-01&to=2026-12-31';
$section = static fn (array $r, string $activity): array => array_column($r['sections'][$activity]['lines'], 'amountMinor', 'accountId');
$t->check('every account starts as operating', $a, 'GET', $cash, null, 200,
    static fn (array $r): bool => $r['openingCashMinor'] === 0 && $r['netResultMinor'] === 70000
        && $section($r, 'operating') === [$acc['EQCAP'] => 500000] && $r['sections']['operating']['totalMinor'] === 570000
        && $r['sections']['financing'] === ['totalMinor' => 0, 'lines' => []]
        && $r['changeMinor'] === 570000 && $r['closingCashMinor'] === 570000 && $r['balanced'] === true);
$activity = static fn (int $id): string => $root . '/accounts/' . $id . '/cash-flow-activity';
$t->check('capital becomes a financing activity', $a, 'PUT', $activity($acc['EQCAP']), ['activity' => 'financing'], 200,
    static fn (array $r): bool => $r === ['id' => $acc['EQCAP'], 'cashFlowActivity' => 'financing']);
$t->check('accounts list the activity', $a, 'GET', $root . '/accounts', null, 200,
    static function (array $r) use ($acc): bool {
        $activities = array_column($r['accounts'], 'cash_flow_activity', 'id');
        return $activities[$acc['EQCAP']] === 'financing' && $activities[$acc['4000']] === 'operating';
    });
$cashOk = static fn (array $r): bool => $section($r, 'operating') === [] && $r['sections']['operating']['totalMinor'] === 70000
    && $section($r, 'financing') === [$acc['EQCAP'] => 500000] && $r['closingCashMinor'] === 570000 && $r['balanced'] === true;
$t->check('the statement follows the activity', $a, 'GET', $cash, null, 200, $cashOk);
$t->check('a later period opens with the cash before it', $a, 'GET', $root . '/cash-flow-statement?from=2026-04-01&to=2026-12-31', null, 200,
    static fn (array $r): bool => $r['openingCashMinor'] === 600000 && $r['netResultMinor'] === -30000
        && $r['changeMinor'] === -30000 && $r['closingCashMinor'] === 570000 && $r['balanced'] === true);
$t->check('an unknown activity is 422', $a, 'PUT', $activity($acc['EQCAP']), ['activity' => 'other'], 422,
    static fn (array $r): bool => $r['error'] === 'invalid_cash_flow_activity');
$t->check('a cash account has no activity', $a, 'PUT', $activity($acc['1000']), ['activity' => 'investing'], 422,
    static fn (array $r): bool => $r['error'] === 'account_without_cash_flow_activity');
$t->check('an unknown account is 404', $a, 'PUT', $activity(2147483647), ['activity' => 'investing'], 404);
$t->check('outsider cannot set an activity', $b, 'PUT', $activity($acc['EQCAP']), ['activity' => 'investing'], 404);
$t->check('outsider cannot read the cash flow statement', $b, 'GET', $cash, null, 404);
$t->check('cash flow of a reversed period is 422', $a, 'GET', $root . '/cash-flow-statement?from=2026-12-31&to=2026-01-01', null, 422,
    static fn (array $r): bool => $r['error'] === 'invalid_period');

$year = $t->check('create year 2026', $a, 'POST', $root . '/fiscal-years',
    ['key' => 'y2026', 'label' => '2026', 'startsOn' => '2026-01-01', 'endsOn' => '2026-12-31'], 201)['year'];
$yearRoot = $root . '/fiscal-years/' . (int)$year['id'];
$withPeriod = $t->check('create period', $a, 'POST', $yearRoot . '/periods',
    ['key' => 'y2026-all', 'label' => 'Year', 'startsOn' => '2026-01-01', 'endsOn' => '2026-12-31',
        'expectedRevision' => $year['revision']], 201)['year'];
$t->check('prepare year', $a, 'POST', $yearRoot . '/prepare', ['expectedRevision' => $withPeriod['revision']], 200);
$acc['EQRES'] = (int)$t->check('create retained earnings', $a, 'POST', $root . '/accounts',
    ['code' => 'EQRES', 'name' => 'Synthetic retained earnings', 'class' => 'equity'], 201)['id'];
$closingBody = ['remainderAccountId' => $acc['EQRES'], 'rules' => []];
$preview = $t->check('preview closing', $a, 'POST', $yearRoot . '/closing/preview', $closingBody, 200);
$t->check('close the year', $a, 'POST', $yearRoot . '/closing/confirm',
    $closingBody + ['previewHash' => $preview['previewHash'], 'confirmed' => true], 201);
$t->check('a closed year still shows its income statement', $a, 'GET', $income, null, 200, $incomeOk);
$t->check('after closing the result sits in equity', $a, 'GET', $sheet . '?date=2026-12-31', null, 200,
    static function (array $r) use ($acc): bool {
        $equity = array_column($r['sections']['equity']['accounts'], 'amountMinor', 'id');
        return $r['unclosedResultMinor'] === 0 && ($equity[$acc['EQRES']] ?? null) === 70000
            && $r['sections']['equity']['totalMinor'] === 570000 && $r['balanced'] === true;
    });

$t->check('the closing takes the result to retained earnings', $a, 'GET', $changes, null, 200,
    static function (array $r) use ($acc, $amounts): bool {
        $lines = array_column($r['accounts'], null, 'id');
        return $amounts($lines[$acc['EQCAP']]) === [500000, 0, 0, 0, 500000]
            && $amounts($lines[$acc['EQRES']]) === [0, 0, 70000, 0, 70000]
            && $amounts($r['unclosedResult']) === [0, 70000, -70000, 0, 0]
            && $amounts($r['totals']) === [500000, 70000, 0, 0, 570000];
    });
$t->check('the next year opens with the closed equity', $a, 'GET', $root . '/equity-changes?from=2027-01-01&to=2027-12-31', null, 200,
    static fn (array $r): bool => $amounts($r['unclosedResult']) === [0, 0, 0, 0, 0]
        && $amounts($r['totals']) === [570000, 0, 0, 0, 570000]);

$t->check('a closed year keeps its cash flow statement', $a, 'GET', $cash, null, 200, $cashOk);

// --- Journal book ---------------------------------------------------------------------
$book = $root . '/journal-book?from=2026-01-01&through=2026-12-31';
$first = $t->check('journal book has every entry of the year in order', $a, 'GET', $book, null, 200,
    static function (array $r) use ($acc): bool {
        $closing = $r['journals'][4];
        return $r['journalCount'] === 5 && $r['nextCursor'] === null
            && array_column($r['journals'], 'number') === [1, 2, 3, 4, 5]
            && array_column($r['journals'], 'date') === ['2026-01-02', '2026-03-01', '2026-04-01', '2026-05-01', '2026-12-31']
            && $r['journals'][0]['memo'] === 'Synthetic capital'
            && array_column($r['journals'][0]['postings'], 'debitMinor', 'accountId') === [$acc['1000'] => '500000', $acc['EQCAP'] => '0']
            && array_column($r['journals'][0]['postings'], 'creditMinor', 'accountId') === [$acc['1000'] => '0', $acc['EQCAP'] => '500000']
            && count($closing['postings']) === 3
            && $r['debitMinor'] === '730777' && $r['creditMinor'] === '730777';
    });
$snapshot = '&snapshot=' . $first['snapshot'];
$export = $root . '/journal-book/export?from=2026-01-01&through=2026-12-31';
$t->check('the export has the same entries', $a, 'GET', $export . $snapshot, null, 200,
    static fn (array $r): bool => $r === $first);
$second = $first['journals'][1];
$t->check('a page continues after its cursor, with the next number', $a, 'GET',
    $book . $snapshot . '&afterDate=' . $second['date'] . '&afterId=' . $second['id'], null, 200,
    static fn (array $r): bool => $r['journals'] === array_slice($first['journals'], 2));
$t->check('a cursor outside the book is refused', $a, 'GET', $book . $snapshot . '&afterDate=2026-03-02&afterId=' . $second['id'],
    null, 422, static fn (array $r): bool => $r['error'] === 'invalid_cursor');
$t->check('an export needs the snapshot', $a, 'GET', $export . '&snapshot=', null, 422);
$t->check('an empty period has no entries', $a, 'GET', $root . '/journal-book?from=2025-01-01&through=2025-12-31', null, 200,
    static fn (array $r): bool => $r['journals'] === [] && $r['journalCount'] === 0 && $r['debitMinor'] === '0' && $r['creditMinor'] === '0');
$t->check('a reversed period is 422', $a, 'GET', $root . '/journal-book?from=2026-12-31&through=2026-01-01', null, 422,
    static fn (array $r): bool => $r['error'] === 'invalid_period');
$t->check('outsider cannot read the journal book', $b, 'GET', $book, null, 404);
$t->check('grant viewer access', $a, 'POST', $root . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('a viewer reads the journal book', $b, 'GET', $book, null, 200, static fn (array $r): bool => $r === $first);
$t->check('a viewer reads the cash flow statement', $b, 'GET', $cash, null, 200, $cashOk);
$t->check('a viewer cannot set an activity', $b, 'PUT', $activity($acc['EQCAP']), ['activity' => 'investing'], 403);
$t->check('a viewer cannot export it', $b, 'GET', $export . $snapshot, null, 403);

// More than one page: numbers go on and the backdated entries come first.
for ($i = 1; $i <= 51; $i++) {
    $post('batch-' . $i, $acc['1000'], $acc['4000'], $i, '2025-06-01');
}
$t->check('entries of another period keep the snapshot', $a, 'GET', $export . $snapshot, null, 200);
$long = $root . '/journal-book?from=2025-01-01&through=2026-12-31';
$page = $t->check('the first page has fifty entries', $a, 'GET', $long, null, 200,
    static fn (array $r): bool => $r['journalCount'] === 56 && count($r['journals']) === 50 && $r['nextCursor'] !== null
        && $r['debitMinor'] === (string)(730777 + 51 * 52 / 2));
$t->check('the second page has the others', $a, 'GET', $long . '&snapshot=' . $page['snapshot'] . '&afterDate='
    . $page['nextCursor']['afterDate'] . '&afterId=' . $page['nextCursor']['afterId'], null, 200,
    static fn (array $r): bool => array_column($r['journals'], 'number') === range(51, 56) && $r['nextCursor'] === null);
$post('late', $acc['1000'], $acc['4000'], 5, '2025-07-01');
$t->check('a new entry in the period asks for a new report', $a, 'GET', $long . '&snapshot=' . $page['snapshot'], null, 409,
    static fn (array $r): bool => $r['error'] === 'ledger_report_changed');

$t->finish();
