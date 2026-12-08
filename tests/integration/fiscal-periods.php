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
$space = $t->check('create isolated period-definition ledger', $a, 'POST', '/spaces',
    ['name' => 'Synthetic periods ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$other = $t->check('create separate ledger', $b, 'POST', '/spaces',
    ['name' => 'Synthetic periods sibling ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$root = '/spaces/' . (int)$space['id'];
$years = $root . '/fiscal-years';
$periods = $root . '/fiscal-periods';
$otherRoot = '/spaces/' . (int)$other['id'];

$chart = $t->check('read initial accounting balances', $a, 'GET', $root . '/accounts', null, 200);
$accounts = [];
foreach ($chart['accounts'] as $row) {
    $accounts[$row['code']] = (int)$row['id'];
}
$journalsBefore = $t->check('read initial journals', $a, 'GET', $root . '/journals', null, 200);

// --- Authorization before any state exists --------------------------------
$t->check('unknown actor cannot list definitions', $b, 'GET', $years, null, 404);
$t->check('unknown actor cannot create a year', $b, 'POST', $years,
    ['key' => 'fy-2028', 'label' => 'FY', 'startsOn' => '2028-01-01', 'endsOn' => '2028-12-31'], 404);
$t->check('unknown actor cannot look up a date', $b, 'GET', $periods . '/lookup?date=2028-02-29', null, 404);
$t->check('new ledger has no definitions', $a, 'GET', $years, null, 200,
    static fn(array $r): bool => $r['years'] === [] && $r['nextAfterId'] === null
        && $r['postingEnforcement'] === 'closed_periods');

// --- Leap-year fiscal year with exact month boundaries --------------------
$fy = ['key' => 'fy-2028', 'label' => 'Synthetic FY 2028', 'startsOn' => '2028-01-01', 'endsOn' => '2028-12-31'];
$created = $t->check('create canonical draft fiscal year', $a, 'POST', $years, $fy, 201,
    static fn(array $r): bool => $r['year']['status'] === 'draft' && $r['year']['revision'] === 1
        && $r['year']['startsOn'] === '2028-01-01' && $r['year']['endsOn'] === '2028-12-31'
        && $r['year']['periods'] === [] && $r['year']['contiguous'] === false);
$yearId = (int)$created['year']['id'];
$yearPath = $years . '/' . $yearId;
$revision = (int)$created['year']['revision'];

$t->check('duplicate key is a conflict', $a, 'POST', $years, array_replace($fy,
    ['startsOn' => '2030-01-01', 'endsOn' => '2030-12-31']), 409,
    static fn(array $r): bool => $r === ['error' => 'fiscal_key_conflict']);
foreach ([
    'overlapping tail' => ['startsOn' => '2028-12-31', 'endsOn' => '2029-12-30'],
    'overlapping head' => ['startsOn' => '2027-06-01', 'endsOn' => '2028-01-01'],
    'enclosing' => ['startsOn' => '2027-01-01', 'endsOn' => '2029-12-31'],
    'enclosed' => ['startsOn' => '2028-05-01', 'endsOn' => '2028-05-31'],
] as $label => $bounds) {
    $t->check('reject year overlap: ' . $label, $a, 'POST', $years,
        array_replace($fy, ['key' => 'ov-' . $tag], $bounds), 409,
        static fn(array $r): bool => $r === ['error' => 'fiscal_year_overlap']);
}
$t->check('adjacent year is not an overlap', $a, 'POST', $years,
    array_replace($fy, ['key' => 'fy-2029', 'label' => 'Synthetic FY 2029',
        'startsOn' => '2029-01-01', 'endsOn' => '2029-12-31']), 201);
foreach ([
    'non-leap 29 February' => ['startsOn' => '2029-02-29', 'endsOn' => '2029-12-31'],
    'month 13' => ['startsOn' => '2031-13-01', 'endsOn' => '2031-12-31'],
    'day 31 in April' => ['startsOn' => '2031-01-01', 'endsOn' => '2031-04-31'],
    'noncanonical date' => ['startsOn' => '2031-1-1', 'endsOn' => '2031-12-31'],
    'timestamp' => ['startsOn' => '2031-01-01T00:00:00', 'endsOn' => '2031-12-31'],
    'end before start' => ['startsOn' => '2031-12-31', 'endsOn' => '2031-01-01'],
    'bad key' => ['key' => 'Bad Key!'],
    'empty label' => ['label' => '   '],
] as $label => $change) {
    $t->check('reject invalid definition: ' . $label, $a, 'POST', $years,
        array_replace($fy, ['key' => 'inv-' . $tag, 'startsOn' => '2031-01-01', 'endsOn' => '2031-12-31'], $change), 422);
}
$t->check('leap day is accepted as a year bound', $a, 'POST', $years,
    ['key' => 'fy-leap-end', 'label' => 'Synthetic leap-end year',
        'startsOn' => '2035-03-01', 'endsOn' => '2036-02-29'], 201);
$t->check('prepare without periods is rejected', $a, 'POST', $yearPath . '/prepare',
    ['expectedRevision' => $revision], 422,
    static fn(array $r): bool => $r === ['error' => 'fiscal_year_not_contiguous']);

// Twelve exact monthly periods; the February boundary is the leap day.
$monthRows = [];
for ($m = 1; $m <= 12; ++$m) {
    $first = new DateTimeImmutable(sprintf('2028-%02d-01', $m));
    $monthRows[] = [
        'key' => sprintf('2028-m%02d', $m), 'label' => $first->format('F Y'),
        'startsOn' => $first->format('Y-m-d'), 'endsOn' => $first->format('Y-m-t'),
    ];
}
$t->record('fixture February ends on the leap day', $monthRows[1]['endsOn'] === '2028-02-29', 'dates');
$t->check('period outside the parent year is rejected', $a, 'POST', $yearPath . '/periods',
    ['key' => 'out-' . $tag, 'label' => 'Outside', 'startsOn' => '2027-12-01', 'endsOn' => '2027-12-31',
        'expectedRevision' => $revision], 422,
    static fn(array $r): bool => $r === ['error' => 'fiscal_period_outside_year']);
foreach ($monthRows as $index => $row) {
    if ($index === 5) {
        // Leave June out first so a gap is observable, fill it afterwards.
        $t->check('prepare with an incomplete year is rejected', $a, 'POST', $yearPath . '/prepare',
            ['expectedRevision' => $revision], 422,
            static fn(array $r): bool => $r === ['error' => 'fiscal_year_not_contiguous']);
        continue;
    }
    $result = $t->check('create period ' . $row['key'], $a, 'POST', $yearPath . '/periods',
        $row + ['expectedRevision' => $revision], 201,
        static fn(array $r): bool => $r['year']['revision'] === $revision + 1);
    $revision = (int)$result['year']['revision'];
}
$t->check('year with a missing month reports contiguous=false', $a, 'GET', $years, null, 200,
    static function (array $r) use ($yearId): bool {
        foreach ($r['years'] as $year) {
            if ($year['id'] === $yearId) {
                return $year['contiguous'] === false && count($year['periods']) === 11;
            }
        }
        return false;
    });
$t->check('overlapping month is rejected', $a, 'POST', $yearPath . '/periods',
    ['key' => 'ov-p-' . $tag, 'label' => 'Overlap', 'startsOn' => '2028-05-31', 'endsOn' => '2028-06-15',
        'expectedRevision' => $revision], 409,
    static fn(array $r): bool => $r === ['error' => 'fiscal_period_overlap']);
$t->check('period with invalid leap date is rejected', $a, 'POST', $yearPath . '/periods',
    ['key' => 'bad-' . $tag, 'label' => 'Bad', 'startsOn' => '2028-06-01', 'endsOn' => '2028-06-31',
        'expectedRevision' => $revision], 422);
$t->check('stale year revision cannot add a period', $a, 'POST', $yearPath . '/periods',
    $monthRows[5] + ['expectedRevision' => $revision - 1], 409,
    static fn(array $r): bool => $r === ['error' => 'revision_conflict']);
$filled = $t->check('fill the gap with the missing month', $a, 'POST', $yearPath . '/periods',
    $monthRows[5] + ['expectedRevision' => $revision], 201,
    static fn(array $r): bool => count($r['year']['periods']) === 12 && $r['year']['contiguous'] === true);
$revision = (int)$filled['year']['revision'];
$periodIds = [];
foreach ($filled['year']['periods'] as $period) {
    $periodIds[$period['key']] = $period;
}

// --- Date lookup contract (inclusive bounds, leap day, absent) ------------
foreach ([
    '2028-01-01' => '2028-m01', '2028-01-31' => '2028-m01', '2028-02-01' => '2028-m02',
    '2028-02-29' => '2028-m02', '2028-03-01' => '2028-m03', '2028-03-31' => '2028-m03',
    '2028-06-30' => '2028-m06', '2028-12-31' => '2028-m12',
] as $date => $key) {
    $t->check('lookup ' . $date . ' resolves ' . $key, $a, 'GET', $periods . '/lookup?date=' . $date, null, 200,
        static fn(array $r): bool => $r['date'] === $date && $r['period']['key'] === $key
            && $r['year']['key'] === 'fy-2028' && $r['postingEnforcement'] === 'closed_periods'
            && $r['period']['status'] === 'open');
}
foreach (['2027-12-31', '2030-01-01'] as $date) {
    $t->check('lookup ' . $date . ' has no definition', $a, 'GET', $periods . '/lookup?date=' . $date, null, 200,
        static fn(array $r): bool => $r['period'] === null && $r['year'] === null);
}
$t->check('lookup rejects an omitted date', $a, 'GET', $periods . '/lookup', null, 422);
foreach (['2029-02-29', '2028-2-29', '', 'not-a-date'] as $date) {
    $t->check('lookup rejects invalid date "' . $date . '"', $a, 'GET',
        $periods . '/lookup?date=' . rawurlencode($date), null, 422);
}

// --- Revisions, edit and lifecycle ----------------------------------------
$t->check('stale year edit conflicts', $a, 'PUT', $yearPath,
    ['label' => 'Stale', 'startsOn' => '2028-01-01', 'endsOn' => '2028-12-31',
        'expectedRevision' => $revision - 1], 409, static fn(array $r): bool => $r === ['error' => 'revision_conflict']);
$t->check('year cannot shrink below its periods', $a, 'PUT', $yearPath,
    ['label' => 'Shrunk', 'startsOn' => '2028-01-01', 'endsOn' => '2028-11-30',
        'expectedRevision' => $revision], 422, static fn(array $r): bool => $r === ['error' => 'fiscal_period_outside_year']);
$t->check('year cannot grow into a neighbour', $a, 'PUT', $yearPath,
    ['label' => 'Grown', 'startsOn' => '2028-01-01', 'endsOn' => '2029-01-01',
        'expectedRevision' => $revision], 409, static fn(array $r): bool => $r === ['error' => 'fiscal_year_overlap']);
$renamed = $t->check('year label can be edited with the current revision', $a, 'PUT', $yearPath,
    ['label' => 'Synthetic FY 2028 renamed', 'startsOn' => '2028-01-01', 'endsOn' => '2028-12-31',
        'expectedRevision' => $revision], 200,
    static fn(array $r): bool => $r['year']['label'] === 'Synthetic FY 2028 renamed'
        && $r['year']['revision'] === $revision + 1 && count($r['year']['periods']) === 12);
$revision = (int)$renamed['year']['revision'];

$feb = $periodIds['2028-m02'];
$jan = $periodIds['2028-m01'];
$t->check('stale period edit conflicts', $a, 'PUT', $periods . '/' . $feb['id'],
    ['label' => 'Stale', 'startsOn' => '2028-02-01', 'endsOn' => '2028-02-29',
        'expectedRevision' => $feb['revision'] + 1], 409, static fn(array $r): bool => $r === ['error' => 'revision_conflict']);
$t->check('period cannot take over the January leap-day neighbour', $a, 'PUT', $periods . '/' . $feb['id'],
    ['label' => 'Feb', 'startsOn' => '2028-01-31', 'endsOn' => '2028-02-29',
        'expectedRevision' => $feb['revision']], 409, static fn(array $r): bool => $r === ['error' => 'fiscal_period_overlap']);
$feb2 = $t->check('period label can be edited', $a, 'PUT', $periods . '/' . $feb['id'],
    ['label' => 'February (leap)', 'startsOn' => '2028-02-01', 'endsOn' => '2028-02-29',
        'expectedRevision' => $feb['revision']], 200,
    static fn(array $r): bool => $r['year']['revision'] === $revision + 1 && $r['year']['contiguous'] === true);
$revision = (int)$feb2['year']['revision'];

$prepared = $t->check('prepare a contiguous year (non-locking marker)', $a, 'POST', $yearPath . '/prepare',
    ['expectedRevision' => $revision], 200,
    static fn(array $r): bool => $r['year']['status'] === 'ready_for_closure' && $r['year']['revision'] === $revision + 1);
$revision = (int)$prepared['year']['revision'];
$t->check('stale prepare conflicts', $a, 'POST', $yearPath . '/prepare', ['expectedRevision' => $revision - 1], 409);
$t->check('prepared year rejects period edits', $a, 'PUT', $periods . '/' . $jan['id'],
    ['label' => 'Jan', 'startsOn' => '2028-01-01', 'endsOn' => '2028-01-31',
        'expectedRevision' => $jan['revision']], 409, static fn(array $r): bool => $r === ['error' => 'fiscal_year_not_draft']);
$t->check('prepared year rejects year edits', $a, 'PUT', $yearPath,
    ['label' => 'No', 'startsOn' => '2028-01-01', 'endsOn' => '2028-12-31',
        'expectedRevision' => $revision], 409, static fn(array $r): bool => $r === ['error' => 'fiscal_year_not_draft']);
$t->check('prepared year rejects deletion', $a, 'DELETE', $yearPath . '?expectedRevision=' . $revision, null, 409);
$t->check('prepared year rejects new periods', $a, 'POST', $yearPath . '/periods',
    ['key' => 'late-' . $tag, 'label' => 'Late', 'startsOn' => '2028-12-31', 'endsOn' => '2028-12-31',
        'expectedRevision' => $revision], 409);

// --- Posting path is unchanged by definitions -----------------------------
$t->check('definitions do not block posting on a prepared leap day', $a, 'POST', $root . '/journals', [
    'debitId' => $accounts['1000'], 'creditId' => $accounts['4000'], 'amountMinor' => 1234,
    'date' => '2028-02-29', 'memo' => 'Synthetic leap-day posting', 'externalKey' => 'fiscal:' . $tag,
], 201);
$t->check('definitions do not block posting outside every definition', $a, 'POST', $root . '/journals', [
    'debitId' => $accounts['1000'], 'creditId' => $accounts['4000'], 'amountMinor' => 99,
    'date' => '2040-06-30', 'memo' => 'Synthetic undefined-period posting', 'externalKey' => 'fiscal-out:' . $tag,
], 201);
$t->check('posted amounts are exact and unaffected by definitions', $a, 'GET', $root . '/accounts', null, 200,
    static function (array $r): bool {
        // 1234 + 99 minor units, both posted despite the prepared year.
        return array_column($r['accounts'], 'balance_minor', 'code')['1000'] === 1333;
    });

// --- Closure, replay, denial, permission loss (issue #166) -----------------
$febNow = static function () use ($t, $a, $years, $yearId): array {
    $r = $t->check('read the current server period state', $a, 'GET', $years, null, 200);
    foreach ($r['years'] as $year) {
        if ($year['id'] === $yearId) {
            foreach ($year['periods'] as $p) {
                if ($p['key'] === '2028-m02') {
                    return $p;
                }
            }
        }
    }
    throw new RuntimeException('fixture period 2028-m02 not found');
};
$balancesNow = static fn(): array => array_column(
    $t->check('read balances', $a, 'GET', $root . '/accounts', null, 200)['accounts'], 'balance_minor', 'code');
$journalCountNow = static fn(): int => count($t->check('read journals', $a, 'GET', $root . '/journals', null, 200)['journals']);
$leapPayload = ['debitId' => $accounts['1000'], 'creditId' => $accounts['4000'], 'amountMinor' => 1234,
    'date' => '2028-02-29', 'memo' => 'Synthetic leap-day posting', 'externalKey' => 'fiscal:' . $tag];
$febState = $febNow();
$t->record('period starts open without closure facts', $febState['status'] === 'open'
    && $febState['closedBy'] === null && $febState['cutoff'] === null && $febState['reason'] === null, 'open');
$balancesBefore = $balancesNow();
$countBefore = $journalCountNow();
$closeUrl = $periods . '/' . $febState['id'] . '/close';
$reopenUrl = $periods . '/' . $febState['id'] . '/reopen';
$t->check('close requires a reason', $a, 'POST', $closeUrl,
    ['expectedRevision' => $febState['revision'], 'reason' => '   '], 422,
    static fn(array $r): bool => $r === ['error' => 'invalid_fiscal_reason']);
$t->check('close without a reason is a domain error', $a, 'POST', $closeUrl,
    ['expectedRevision' => $febState['revision']], 422,
    static fn(array $r): bool => $r === ['error' => 'invalid_fiscal_reason']);
$t->check('close without a revision is a domain error', $a, 'POST', $closeUrl,
    ['reason' => 'Synthetic missing revision'], 422,
    static fn(array $r): bool => $r === ['error' => 'invalid_revision']);
$t->check('stale revision cannot close', $a, 'POST', $closeUrl,
    ['expectedRevision' => $febState['revision'] + 1, 'reason' => 'Synthetic stale close'], 409,
    static fn(array $r): bool => $r === ['error' => 'revision_conflict']);
$closed = $t->check('close records actor, reason, revision and cutoff', $a, 'POST', $closeUrl,
    ['expectedRevision' => $febState['revision'], 'reason' => 'Synthetic month-end close'], 200,
    static fn(array $r): bool => $r['period']['status'] === 'closed' && $r['period']['closedBy'] === 'lfmaintestA'
        && $r['period']['reason'] === 'Synthetic month-end close' && $r['period']['cutoff'] === '2028-02-29'
        && $r['period']['revision'] === $febState['revision'] + 1
        && $r['period']['closeRevision'] === $febState['revision'] + 1 && is_int($r['period']['closedAt']));
$closedRevision = (int)$closed['period']['revision'];
$t->check('closing a closed period conflicts', $a, 'POST', $closeUrl,
    ['expectedRevision' => $closedRevision, 'reason' => 'Synthetic second close'], 409,
    static fn(array $r): bool => $r === ['error' => 'fiscal_period_already_closed']);
$t->check('lookup shows the actual server state', $a, 'GET', $periods . '/lookup?date=2028-02-29', null, 200,
    static fn(array $r): bool => $r['period']['status'] === 'closed' && $r['period']['cutoff'] === '2028-02-29');
$t->check('closed period definitions cannot return to draft', $a, 'POST', $yearPath . '/reopen',
    ['expectedRevision' => $revision], 409, static fn(array $r): bool => $r === ['error' => 'fiscal_year_has_closed_periods']);
foreach (['2028-02-29' => 'last day', '2028-02-01' => 'first day', '2028-02-15' => 'middle'] as $date => $label) {
    $t->check('new posting on the ' . $label . ' of a closed period is denied', $a, 'POST', $root . '/journals',
        ['debitId' => $accounts['1000'], 'creditId' => $accounts['4000'], 'amountMinor' => 77,
            'date' => $date, 'memo' => 'Synthetic denied posting', 'externalKey' => 'fiscal-denied:' . str_replace(' ', '-', $label) . ':' . $tag], 409,
        static fn(array $r): bool => $r === ['error' => 'fiscal_period_closed']);
}
$t->check('exact replay returns the prior result after closure', $a, 'POST', $root . '/journals', $leapPayload, 201,
    static fn(array $r): bool => $r['replayed'] === true);
$t->check('changed content on a used key still conflicts', $a, 'POST', $root . '/journals',
    array_replace($leapPayload, ['amountMinor' => 1235]), 409,
    static fn(array $r): bool => $r === ['error' => 'idempotency_conflict']);
$t->record('denied and replayed operations left balances and journals unchanged',
    $balancesNow() === $balancesBefore && $journalCountNow() === $countBefore, 'balances and journal count');
// Dimension allocations (#168): a closed period rejects an allocated posting and stores nothing.
$allocDef = $t->check('create allocation dimension for closed-period checks', $a, 'POST', $root . '/dimensions',
    ['code' => 'FPDIM' . $tag, 'label' => 'Synthetic closed-period dimension'], 201);
$allocValue = $t->check('create allocation value for closed-period checks', $a, 'POST',
    $root . '/dimensions/' . $allocDef['id'] . '/values', ['code' => 'FPVAL' . $tag, 'label' => 'Synthetic value'], 201);
$allocatedClosed = ['debitId' => $accounts['1000'], 'creditId' => $accounts['4000'], 'amountMinor' => 77,
    'date' => '2028-02-15', 'memo' => 'Synthetic denied allocated posting',
    'externalKey' => 'fiscal-alloc-denied:' . $tag, 'allocations' => [
        ['legIndex' => 0, 'definitionId' => (int)$allocDef['id'], 'valueId' => (int)$allocValue['id'], 'amountMinor' => 77],
        ['legIndex' => 1, 'definitionId' => (int)$allocDef['id'], 'valueId' => (int)$allocValue['id'], 'amountMinor' => -77],
    ]];
$t->check('allocated posting into a closed period is denied', $a, 'POST', $root . '/journals', $allocatedClosed, 409,
    static fn(array $r): bool => $r === ['error' => 'fiscal_period_closed']);
$t->check('denied allocated posting stored no allocation', $a, 'GET',
    $root . '/dimensions/' . $allocDef['id'] . '/values/' . $allocValue['id'] . '/allocations', null, 200,
    static fn(array $r): bool => $r['allocations'] === [] && $r['nextAfterId'] === null);
$t->record('allocated denial left balances and journals unchanged',
    $balancesNow() === $balancesBefore && $journalCountNow() === $countBefore, 'balances and journal count');
$t->check('grant viewer for closure checks', $a, 'POST', $root . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('viewer cannot reopen a closed period', $b, 'POST', $reopenUrl,
    ['expectedRevision' => $closedRevision, 'reason' => 'Synthetic viewer attempt'], 403);
$t->check('grant manager for closure checks', $a, 'POST', $root . '/members', ['uid' => $b, 'role' => 'manager'], 200);
$t->check('reopen requires a reason', $b, 'POST', $reopenUrl,
    ['expectedRevision' => $closedRevision, 'reason' => ''], 422,
    static fn(array $r): bool => $r === ['error' => 'invalid_fiscal_reason']);
$t->check('stale revision cannot reopen', $b, 'POST', $reopenUrl,
    ['expectedRevision' => $closedRevision - 1, 'reason' => 'Synthetic stale reopen'], 409,
    static fn(array $r): bool => $r === ['error' => 'revision_conflict']);
$reopenedPeriod = $t->check('manager reopens explicitly with a reason', $b, 'POST', $reopenUrl,
    ['expectedRevision' => $closedRevision, 'reason' => 'Synthetic correction window'], 200,
    static fn(array $r): bool => $r['period']['status'] === 'open' && $r['period']['closedBy'] === null
        && $r['period']['revision'] === $closedRevision + 1);
$t->check('reopening an open period conflicts', $b, 'POST', $reopenUrl,
    ['expectedRevision' => $closedRevision + 1, 'reason' => 'Synthetic double reopen'], 409,
    static fn(array $r): bool => $r === ['error' => 'fiscal_period_not_closed']);
$closedAgain = $t->check('owner closes again after reopen', $a, 'POST', $closeUrl,
    ['expectedRevision' => $closedRevision + 1, 'reason' => 'Synthetic second close'], 200,
    static fn(array $r): bool => $r['period']['status'] === 'closed' && $r['period']['revision'] === $closedRevision + 2);
$t->check('revoke manager after close', $a, 'DELETE', $root . '/members/' . $b, null, 200);
$t->check('permission loss denies reopen after close', $b, 'POST', $reopenUrl,
    ['expectedRevision' => $closedRevision + 2, 'reason' => 'Synthetic revoked attempt'], 404);
$t->check('permission loss denies close', $b, 'POST', $periods . '/' . $jan['id'] . '/close',
    ['expectedRevision' => $jan['revision'], 'reason' => 'Synthetic revoked attempt'], 404);
$t->record('permission loss left the period closed and balances unchanged',
    $febNow()['status'] === 'closed' && $balancesNow() === $balancesBefore, 'state unchanged');
$t->check('owner reopens to restore the fixture', $a, 'POST', $reopenUrl,
    ['expectedRevision' => $closedRevision + 2, 'reason' => 'Synthetic restore'], 200,
    static fn(array $r): bool => $r['period']['status'] === 'open');
$t->check('year revision is unchanged by period closure', $a, 'GET', $years, null, 200,
    static function (array $r) use ($yearId, $revision): bool {
        foreach ($r['years'] as $year) {
            if ($year['id'] === $yearId) {
                return $year['revision'] === $revision;
            }
        }
        return false;
    });

$reopened = $t->check('reopen returns the year to draft', $a, 'POST', $yearPath . '/reopen',
    ['expectedRevision' => $revision], 200, static fn(array $r): bool => $r['year']['status'] === 'draft');
$revision = (int)$reopened['year']['revision'];
$t->check('draft cannot be reopened again', $a, 'POST', $yearPath . '/reopen', ['expectedRevision' => $revision], 409,
    static fn(array $r): bool => $r === ['error' => 'fiscal_year_not_prepared']);

// --- Gap year, quarters and a second leap boundary ------------------------
$quarterYear = $t->check('create a quarterly year', $a, 'POST', $years,
    ['key' => 'fy-2032', 'label' => 'Synthetic FY 2032', 'startsOn' => '2032-01-01', 'endsOn' => '2032-12-31'], 201);
$qid = (int)$quarterYear['year']['id'];
$qrev = (int)$quarterYear['year']['revision'];
$quarters = [
    ['2032-q1', '2032-01-01', '2032-03-31'], ['2032-q3', '2032-07-01', '2032-09-30'],
];
foreach ($quarters as [$key, $from, $to]) {
    $r = $t->check('create quarter ' . $key, $a, 'POST', $years . '/' . $qid . '/periods',
        ['key' => $key, 'label' => strtoupper($key), 'startsOn' => $from, 'endsOn' => $to,
            'expectedRevision' => $qrev], 201);
    $qrev = (int)$r['year']['revision'];
}
$t->check('quarter set with a gap cannot be prepared', $a, 'POST', $years . '/' . $qid . '/prepare',
    ['expectedRevision' => $qrev], 422, static fn(array $r): bool => $r === ['error' => 'fiscal_year_not_contiguous']);
foreach ([['2032-q2', '2032-04-01', '2032-06-30'], ['2032-q4', '2032-10-01', '2032-12-30']] as [$key, $from, $to]) {
    $r = $t->check('create quarter ' . $key, $a, 'POST', $years . '/' . $qid . '/periods',
        ['key' => $key, 'label' => strtoupper($key), 'startsOn' => $from, 'endsOn' => $to,
            'expectedRevision' => $qrev], 201);
    $qrev = (int)$r['year']['revision'];
}
$t->check('quarter set ending a day early cannot be prepared', $a, 'POST', $years . '/' . $qid . '/prepare',
    ['expectedRevision' => $qrev], 422);
$t->check('quarter boundaries resolve exactly', $a, 'GET', $periods . '/lookup?date=2032-12-31', null, 200,
    static fn(array $r): bool => $r['period'] === null && $r['year']['key'] === 'fy-2032');
$t->check('quarter boundary 2032-03-31 is the end of Q1', $a, 'GET', $periods . '/lookup?date=2032-03-31', null, 200,
    static fn(array $r): bool => $r['period']['key'] === '2032-q1');
$t->check('quarter boundary 2032-04-01 starts Q2', $a, 'GET', $periods . '/lookup?date=2032-04-01', null, 200,
    static fn(array $r): bool => $r['period']['key'] === '2032-q2');

// --- Deletion of unused definitions ---------------------------------------
$q4 = null;
$list = $t->check('list quarter year', $a, 'GET', $years, null, 200);
foreach ($list['years'] as $year) {
    if ($year['id'] === $qid) {
        $q4 = end($year['periods']);
    }
}
$t->record('fixture found the final quarter', is_array($q4) && $q4['key'] === '2032-q4', 'list');
$t->check('stale period delete conflicts', $a, 'DELETE',
    $periods . '/' . $q4['id'] . '?expectedRevision=' . ($q4['revision'] + 1), null, 409);
$t->check('missing revision is rejected', $a, 'DELETE', $periods . '/' . $q4['id'], null, 422,
    static fn(array $r): bool => $r === ['error' => 'invalid_revision']);
$t->check('zero period delete revision is rejected', $a, 'DELETE',
    $periods . '/' . $q4['id'] . '?expectedRevision=0', null, 422,
    static fn(array $r): bool => $r === ['error' => 'invalid_revision']);
$afterDelete = $t->check('period can be deleted with its revision', $a, 'DELETE',
    $periods . '/' . $q4['id'] . '?expectedRevision=' . $q4['revision'], null, 200,
    static fn(array $r): bool => count($r['year']['periods']) === 3 && $r['year']['revision'] === $qrev + 1);
$qrev = (int)$afterDelete['year']['revision'];
$t->check('deleted period no longer resolves', $a, 'GET', $periods . '/lookup?date=2032-11-01', null, 200,
    static fn(array $r): bool => $r['period'] === null);

// --- Cross-workspace isolation --------------------------------------------
$foreign = $t->check('sibling workspace owns its own year', $b, 'POST', $otherRoot . '/fiscal-years',
    ['key' => 'fy-2028', 'label' => 'Sibling FY 2028', 'startsOn' => '2028-01-01', 'endsOn' => '2028-12-31'], 201,
    static fn(array $r): bool => $r['year']['spaceId'] === (int)$other['id']);
$t->check('same key and dates are independent per workspace', $b, 'GET', $otherRoot . '/fiscal-years', null, 200,
    static fn(array $r): bool => count($r['years']) === 1 && $r['years'][0]['periods'] === []);
$t->check('foreign year ID is not found through another workspace', $b, 'PUT',
    $otherRoot . '/fiscal-years/' . $yearId,
    ['label' => 'x', 'startsOn' => '2028-01-01', 'endsOn' => '2028-12-31', 'expectedRevision' => 1], 404,
    static fn(array $r): bool => $r === ['error' => 'fiscal_year_not_found']);
$t->check('period cannot be attached to a foreign year', $b, 'POST',
    $otherRoot . '/fiscal-years/' . $yearId . '/periods',
    ['key' => 'x-' . $tag, 'label' => 'x', 'startsOn' => '2028-01-01', 'endsOn' => '2028-01-31',
        'expectedRevision' => 1], 404, static fn(array $r): bool => $r === ['error' => 'fiscal_year_not_found']);
$t->check('foreign period ID is not found through another workspace', $b, 'PUT',
    $otherRoot . '/fiscal-periods/' . $feb['id'],
    ['label' => 'x', 'startsOn' => '2028-02-01', 'endsOn' => '2028-02-29', 'expectedRevision' => 1], 404,
    static fn(array $r): bool => $r === ['error' => 'fiscal_period_not_found']);
$t->check('foreign period cannot be deleted', $b, 'DELETE',
    $otherRoot . '/fiscal-periods/' . $feb['id'] . '?expectedRevision=1', null, 404);
$t->check('foreign year cannot be prepared or deleted', $b, 'POST',
    $otherRoot . '/fiscal-years/' . $yearId . '/prepare', ['expectedRevision' => 1], 404);
$t->check('sibling lookup does not leak foreign periods', $b, 'GET',
    $otherRoot . '/fiscal-periods/lookup?date=2028-02-29', null, 200,
    static fn(array $r): bool => $r['period'] === null && $r['year']['id'] === $foreign['year']['id']);

// --- Roles ----------------------------------------------------------------
$t->check('grant viewer', $a, 'POST', $root . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('viewer cannot list definitions', $b, 'GET', $years, null, 403);
$t->check('viewer cannot look up a date', $b, 'GET', $periods . '/lookup?date=2028-02-29', null, 403);
$t->check('viewer cannot create a year', $b, 'POST', $years,
    ['key' => 'v-' . $tag, 'label' => 'V', 'startsOn' => '2040-01-01', 'endsOn' => '2040-12-31'], 403);
$t->check('viewer cannot edit a period', $b, 'PUT', $periods . '/' . $jan['id'],
    ['label' => 'V', 'startsOn' => '2028-01-01', 'endsOn' => '2028-01-31', 'expectedRevision' => $jan['revision']], 403);
$t->check('viewer cannot prepare', $b, 'POST', $yearPath . '/prepare', ['expectedRevision' => $revision], 403);
$t->check('viewer cannot delete', $b, 'DELETE', $yearPath . '?expectedRevision=' . $revision, null, 403);
$t->check('grant operator', $a, 'POST', $root . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->check('operator cannot manage definitions', $b, 'POST', $years,
    ['key' => 'o-' . $tag, 'label' => 'O', 'startsOn' => '2040-01-01', 'endsOn' => '2040-12-31'], 403);
$t->check('grant manager', $a, 'POST', $root . '/members', ['uid' => $b, 'role' => 'manager'], 200);
$t->check('manager can list definitions', $b, 'GET', $years, null, 200,
    static fn(array $r): bool => count($r['years']) >= 3);
$t->check('manager can create a year', $b, 'POST', $years,
    ['key' => 'fy-2040', 'label' => 'Manager FY 2040', 'startsOn' => '2040-01-01', 'endsOn' => '2040-12-31'], 201);
$t->check('revoke role', $a, 'DELETE', $root . '/members/' . $b, null, 200);
$t->check('revocation denies the next definition read', $b, 'GET', $years, null, 404);

// --- Concurrency and bounded lists ----------------------------------------
$racePayload = ['key' => 'race-a-' . $tag, 'label' => 'Race', 'startsOn' => '2045-01-01', 'endsOn' => '2045-12-31'];
[$one, $two] = $t->parallel(
    ['user' => $a, 'method' => 'POST', 'path' => $years, 'data' => $racePayload],
    ['user' => $a, 'method' => 'POST', 'path' => $years, 'data' => array_replace($racePayload, ['key' => 'race-b-' . $tag])],
);
$codes = [$one['code'], $two['code']];
sort($codes);
$t->record('parallel overlapping years create exactly one definition', $codes === [201, 409], 'codes ' . implode(',', $codes));

for ($i = 0; $i < 50; ++$i) {
    $y = 1900 + $i;
    $t->check('bounded-list year ' . $y, $a, 'POST', $years,
        ['key' => 'old-' . $y, 'label' => 'Old ' . $y, 'startsOn' => $y . '-01-01', 'endsOn' => $y . '-12-31'], 201);
}
$page = $t->check('list is bounded to 50 definitions with a cursor', $a, 'GET', $years, null, 200,
    static fn(array $r): bool => count($r['years']) === 50 && $r['nextAfterId'] === $r['years'][49]['id']);
$t->check('cursor returns only later definitions', $a, 'GET', $years . '?afterId=' . $page['nextAfterId'], null, 200,
    static fn(array $r): bool => $r['years'] !== [] && $r['years'][0]['id'] > $page['nextAfterId']);
$t->check('negative cursor is rejected', $a, 'GET', $years . '?afterId=-1', null, 422);

$t->check('missing year delete revision is rejected', $a, 'DELETE',
    $years . '/' . $qid, null, 422, static fn(array $r): bool => $r === ['error' => 'invalid_revision']);
$t->check('zero year delete revision is rejected', $a, 'DELETE',
    $years . '/' . $qid . '?expectedRevision=0', null, 422,
    static fn(array $r): bool => $r === ['error' => 'invalid_revision']);
$t->check('stale year delete revision conflicts', $a, 'DELETE',
    $years . '/' . $qid . '?expectedRevision=' . ($qrev + 1), null, 409,
    static fn(array $r): bool => $r === ['error' => 'revision_conflict']);
$t->check('draft year can be deleted with its periods', $a, 'DELETE',
    $years . '/' . $qid . '?expectedRevision=' . $qrev, null, 200);
$t->check('deleted year no longer resolves', $a, 'GET', $periods . '/lookup?date=2032-01-01', null, 200,
    static fn(array $r): bool => $r['year'] === null && $r['period'] === null);
$t->check('deleting twice is not found', $a, 'DELETE', $years . '/' . $qid . '?expectedRevision=' . $qrev, null, 404);

// --- Closure enforcement in an isolated ledger (issue #166) -----------------
$cs = $t->check('create isolated closure ledger', $a, 'POST', '/spaces',
    ['name' => 'Synthetic closure ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$cRoot = '/spaces/' . (int)$cs['id'];
$cAcc = array_column($t->check('closure ledger accounts', $a, 'GET', $cRoot . '/accounts', null, 200)['accounts'], 'id', 'code');
$cBalances = static fn(): array => array_column(
    $t->check('closure balances', $a, 'GET', $cRoot . '/accounts', null, 200)['accounts'], 'balance_minor', 'code');
$cJournals = static fn(): array => $t->check('closure journals', $a, 'GET', $cRoot . '/journals', null, 200)['journals'];
$cPost = static fn(string $key, string $date, int $amount): array => ['debitId' => (int)$cAcc['1000'],
    'creditId' => (int)$cAcc['4000'], 'amountMinor' => $amount, 'date' => $date,
    'memo' => 'Synthetic closure posting', 'externalKey' => 'closure:' . $key . ':' . $tag];
$cYearIds = [];
$mkClosable = static function (string $key, string $from, string $to) use ($t, $a, $cRoot, &$cYearIds): array {
    $y = $t->check('create closure year ' . $key, $a, 'POST', $cRoot . '/fiscal-years',
        ['key' => $key, 'label' => 'Synthetic ' . $key, 'startsOn' => $from, 'endsOn' => $to], 201)['year'];
    $p = $t->check('create closure period ' . $key, $a, 'POST', $cRoot . '/fiscal-years/' . $y['id'] . '/periods',
        ['key' => $key . '-p', 'label' => 'Period ' . $key, 'startsOn' => $from, 'endsOn' => $to,
            'expectedRevision' => $y['revision']], 201)['year'];
    $r = $t->check('prepare closure year ' . $key, $a, 'POST', $cRoot . '/fiscal-years/' . $y['id'] . '/prepare',
        ['expectedRevision' => $p['revision']], 200)['year'];
    $cYearIds[$key] = (int)$r['id'];
    return $r['periods'][0];
};
$p2050 = $mkClosable('fy-2050', '2050-01-01', '2050-12-31');
$c2050 = $cRoot . '/fiscal-periods/' . $p2050['id'];
$first = $t->check('post before closure', $a, 'POST', $cRoot . '/journals', $cPost('first', '2050-03-01', 500), 201,
    static fn(array $r): bool => $r['replayed'] === false);

// Close racing a new posting: exactly one consistent serialization wins.
[$closeRace, $postRace] = $t->parallel(
    ['user' => $a, 'method' => 'POST', 'path' => $c2050 . '/close',
        'data' => ['expectedRevision' => $p2050['revision'], 'reason' => 'Synthetic race close']],
    ['user' => $a, 'method' => 'POST', 'path' => $cRoot . '/journals', 'data' => $cPost('race', '2050-06-01', 100)],
);
if ($closeRace['code'] === 409 && ($closeRace['body']['error'] ?? null) === 'fiscal_period_busy') {
    // Retryable contention (SQLite writer lock): nothing was written, so the
    // same request with the same revision is repeated against fresh state.
    $closeRace = $t->request($a, 'POST', $c2050 . '/close',
        ['expectedRevision' => $p2050['revision'], 'reason' => 'Synthetic race close']);
}
$postWon = $postRace['code'] === 201;
$postDenied = $postRace['code'] === 409 && in_array($postRace['body']['error'] ?? null,
    ['fiscal_period_closed', 'account_reference_busy'], true);
$t->record('close versus post race has one consistent outcome',
    $closeRace['code'] === 200 && ($postWon || $postDenied)
        && (int)$cBalances()['1000'] === ($postWon ? 600 : 500) && count($cJournals()) === ($postWon ? 2 : 1),
    'close ' . $closeRace['code'] . ', post ' . $postRace['code'], ['close' => $closeRace, 'post' => $postRace]);
$t->check('after the race a new posting is always denied', $a, 'POST', $cRoot . '/journals',
    $cPost('after-race', '2050-06-02', 100), 409, static fn(array $r): bool => $r === ['error' => 'fiscal_period_closed']);
$closedState = $t->check('closure ledger period is closed on the server', $a, 'GET',
    $cRoot . '/fiscal-periods/lookup?date=2050-03-01', null, 200,
    static fn(array $r): bool => $r['period']['status'] === 'closed');
$balAfterRace = $cBalances();
$countAfterRace = count($cJournals());
$t->check('replay of a pre-closure posting returns the prior journal', $a, 'POST', $cRoot . '/journals',
    $cPost('first', '2050-03-01', 500), 201, static fn(array $r): bool => $r['replayed'] === true && (int)$r['id'] === (int)$first['id']);
$t->record('replay created no posting', $cBalances() === $balAfterRace && count($cJournals()) === $countAfterRace, 'unchanged');

// Correction by linked reversal dated in an open period; the closed entry is untouched.
$reversal = $t->check('reverse a closed-period journal into the open current period', $a, 'POST',
    $cRoot . '/journals/' . $first['id'] . '/reverse', null, 200, static fn(array $r): bool => $r['replayed'] === false);
$t->check('reversal links to the closed original', $a, 'GET', $cRoot . '/journals', null, 200,
    static function (array $r) use ($reversal, $first): bool {
        $link = null;
        $originalDate = null;
        foreach ($r['journals'] as $j) {
            if ((int)$j['id'] === (int)$reversal['id']) {
                $link = (int)$j['reversed_journal_id'];
            }
            if ((int)$j['id'] === (int)$first['id']) {
                $originalDate = $j['effective_on'];
            }
        }
        return $link === (int)$first['id'] && $originalDate === '2050-03-01';
    });
$t->check('repeating the reversal replays the first', $a, 'POST', $cRoot . '/journals/' . $first['id'] . '/reverse',
    null, 200, static fn(array $r): bool => $r['replayed'] === true && (int)$r['id'] === (int)$reversal['id']);

// Stale concurrent reopen/close: reopen explicitly, then two closes with one revision.
$cur = $t->check('read closure period', $a, 'GET', $cRoot . '/fiscal-years', null, 200)['years'];
$curPeriod = null;
foreach ($cur as $year) {
    foreach ($year['periods'] as $p) {
        if ($p['id'] === $p2050['id']) {
            $curPeriod = $p;
        }
    }
}
$t->record('fixture closure period found closed', is_array($curPeriod) && $curPeriod['status'] === 'closed', 'closed');
$open = $t->check('explicit reopen with a reason', $a, 'POST', $c2050 . '/reopen',
    ['expectedRevision' => $curPeriod['revision'], 'reason' => 'Synthetic late correction'], 200,
    static fn(array $r): bool => $r['period']['status'] === 'open');
$t->check('new posting succeeds after the explicit reopen', $a, 'POST', $cRoot . '/journals',
    $cPost('after-reopen', '2050-06-03', 250), 201, static fn(array $r): bool => $r['replayed'] === false);
$closePayload = ['expectedRevision' => (int)$open['period']['revision'], 'reason' => 'Synthetic duplicate close'];
[$c1, $c2] = $t->parallel(
    ['user' => $a, 'method' => 'POST', 'path' => $c2050 . '/close', 'data' => $closePayload],
    ['user' => $a, 'method' => 'POST', 'path' => $c2050 . '/close', 'data' => $closePayload],
);
$closeCodes = [$c1['code'], $c2['code']];
sort($closeCodes);
$t->record('two closes with one revision: one wins, one is stale', $closeCodes === [200, 409],
    'codes ' . implode(',', $closeCodes), ['one' => $c1, 'two' => $c2]);
$loser = $c1['code'] === 200 ? $c2 : $c1;
if (($loser['body']['error'] ?? null) === 'fiscal_period_busy') {
    // Retryable contention: re-send with the original revision once the winner finished.
    $loser = $t->request($a, 'POST', $c2050 . '/close', $closePayload);
}
$t->record('the losing close reports revision_conflict, not already-closed',
    $loser['code'] === 409 && $loser['body'] === ['error' => 'revision_conflict'],
    'HTTP ' . $loser['code'], $loser['body']);

// The controlled lock interleavings need the installed-Nextcloud process and
// live in journal-reversal.php (basic suite); this standalone script is HTTP only.

// A reversal dated in a closed current period is denied and changes nothing.
$year = (int)date('Y');
$pNow = $mkClosable('fy-' . $year, $year . '-01-01', $year . '-12-31');
$outside = $t->check('post a journal outside every definition', $a, 'POST', $cRoot . '/journals',
    $cPost('outside', '2060-01-01', 40), 201);
$t->check('close the period containing today', $a, 'POST', $cRoot . '/fiscal-periods/' . $pNow['id'] . '/close',
    ['expectedRevision' => $pNow['revision'], 'reason' => 'Synthetic current close'], 200);
$balBeforeDeny = $cBalances();
$countBeforeDeny = count($cJournals());
$t->check('reversal into a closed period is denied', $a, 'POST', $cRoot . '/journals/' . $outside['id'] . '/reverse',
    null, 409, static fn(array $r): bool => $r === ['error' => 'fiscal_period_closed']);
$t->record('denied reversal changed no balance or journal',
    $cBalances() === $balBeforeDeny && count($cJournals()) === $countBeforeDeny, 'unchanged');
$t->check('reopen the current period', $a, 'POST', $cRoot . '/fiscal-periods/' . $pNow['id'] . '/reopen',
    ['expectedRevision' => $pNow['revision'] + 1, 'reason' => 'Synthetic current reopen'], 200);
$t->check('the reversal succeeds once the period is open', $a, 'POST',
    $cRoot . '/journals/' . $outside['id'] . '/reverse', null, 200, static fn(array $r): bool => $r['replayed'] === false);

$t->check('definitions never altered the journal history', $a, 'GET', $root . '/journals', null, 200,
    static fn(array $r): bool => count($r['journals'] ?? $r) === count($journalsBefore['journals'] ?? $journalsBefore) + 2);

// --- Verified opening balances (issue #169) --------------------------------
$os = $t->check('create opening-balance ledger', $a, 'POST', '/spaces',
    ['name' => 'Synthetic opening ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$oRoot = '/spaces/' . (int)$os['id'];
$mkAccount = static fn(string $root, string $code, string $class): int => (int)$t->check('create account ' . $code, $a, 'POST',
    $root . '/accounts', ['code' => $code, 'name' => 'Synthetic ' . $code, 'class' => $class], 201)['id'];
$oBank = $mkAccount($oRoot, 'OB-BANK', 'asset');
$oLoan = $mkAccount($oRoot, 'OB-LOAN', 'liability');
$oCap = $mkAccount($oRoot, 'OB-CAP', 'equity');
$oOver = $mkAccount($oRoot, 'OB-OVER', 'asset');
$oZero = $mkAccount($oRoot, 'OB-ZERO', 'asset');
$oRev = $mkAccount($oRoot, 'OB-REV', 'revenue');
$oEq = $mkAccount($oRoot, 'OB-OPEN', 'equity');
$oEq2 = $mkAccount($oRoot, 'OB-OPEN2', 'equity');
$oBalances = static fn(): array => array_column(
    $t->check('opening balances', $a, 'GET', $oRoot . '/accounts', null, 200)['accounts'], 'balance_minor', 'code');
$oJournals = static fn(): array => $t->check('opening journals', $a, 'GET', $oRoot . '/journals', null, 200)['journals'];
$oLines = [['accountId' => $oBank, 'amountMinor' => 100000], ['accountId' => $oLoan, 'amountMinor' => 40000],
    ['accountId' => $oCap, 'amountMinor' => 50000], ['accountId' => $oOver, 'amountMinor' => -1500],
    ['accountId' => $oZero, 'amountMinor' => 0]];
$oBody = ['date' => '2031-01-01', 'counterpartAccountId' => $oEq, 'balances' => $oLines];
$oPreviewUrl = $oRoot . '/opening-balances/preview';
$oConfirmUrl = $oRoot . '/opening-balances/confirm';

$t->check('unrelated user cannot preview opening balances', $b, 'POST', $oPreviewUrl, $oBody, 404);
$t->check('unrelated user cannot confirm opening balances', $b, 'POST', $oConfirmUrl,
    $oBody + ['previewHash' => str_repeat('a', 64), 'confirmed' => true], 404);
$oPreview = $t->check('preview shows amounts, counterpart and currency', $a, 'POST', $oPreviewUrl, $oBody, 200,
    static fn(array $r): bool => $r['currency'] === 'BRL' && $r['cutoffDate'] === '2031-01-01'
        && $r['counterpartAccountId'] === $oEq && $r['counterpartPostingMinor'] === -8500
        && $r['totalDebitMinor'] === 100000 && $r['totalCreditMinor'] === 100000
        && $r['unresolvedCount'] === 0 && $r['canConfirm'] === true && count($r['lines']) === 5
        && preg_match('/^[0-9a-f]{64}$/', $r['previewHash']) === 1
        && array_column($r['lines'], 'postingMinor', 'accountId')[$oLoan] === -40000
        && array_column($r['lines'], 'status', 'accountId')[$oZero] === 'zero');
$t->record('preview wrote no journal and no balance', $oJournals() === []
    && array_sum($oBalances()) === 0 && max($oBalances()) === 0 && min($oBalances()) === 0, 'unchanged');

$t->check('missing amount stays unresolved', $a, 'POST', $oPreviewUrl,
    ['balances' => [['accountId' => $oBank], ['accountId' => $oCap, 'amountMinor' => 5]]] + $oBody, 200,
    static fn(array $r): bool => $r['unresolvedCount'] === 1 && $r['canConfirm'] === false
        && $r['lines'][0]['status'] === 'unresolved' && $r['lines'][0]['reason'] === 'amount_missing');
$oDup = $t->check('duplicate account is ambiguous and unresolved', $a, 'POST', $oPreviewUrl,
    ['balances' => [['accountId' => $oBank, 'amountMinor' => 1], ['accountId' => $oBank, 'amountMinor' => 2]]] + $oBody, 200,
    static fn(array $r): bool => $r['unresolvedCount'] === 2 && $r['canConfirm'] === false
        && $r['lines'][0]['reason'] === 'duplicate_account');
$t->check('unresolved preview cannot be confirmed', $a, 'POST', $oConfirmUrl,
    ['balances' => [['accountId' => $oBank, 'amountMinor' => 1], ['accountId' => $oBank, 'amountMinor' => 2]],
        'previewHash' => $oDup['previewHash'], 'confirmed' => true] + $oBody, 422,
    static fn(array $r): bool => $r === ['error' => 'opening_unresolved']);
$t->check('an all-zero proposal writes nothing', $a, 'POST', $oConfirmUrl,
    ['balances' => [['accountId' => $oZero, 'amountMinor' => 0]], 'confirmed' => true,
        'previewHash' => $t->check('zero preview', $a, 'POST', $oPreviewUrl,
            ['balances' => [['accountId' => $oZero, 'amountMinor' => 0]]] + $oBody, 200)['previewHash']] + $oBody, 422,
    static fn(array $r): bool => $r === ['error' => 'opening_empty']);
$t->check('revenue accounts have no opening balance', $a, 'POST', $oPreviewUrl,
    ['balances' => [['accountId' => $oRev, 'amountMinor' => 5]]] + $oBody, 422,
    static fn(array $r): bool => $r === ['error' => 'invalid_opening_account']);
$t->check('counterpart must be an equity account', $a, 'POST', $oPreviewUrl,
    ['counterpartAccountId' => $oBank, 'balances' => [['accountId' => $oCap, 'amountMinor' => 5]]] + $oBody, 422,
    static fn(array $r): bool => $r === ['error' => 'invalid_opening_counterpart']);
$t->check('counterpart cannot be one of the balances', $a, 'POST', $oPreviewUrl,
    ['counterpartAccountId' => $oCap] + $oBody, 422,
    static fn(array $r): bool => $r === ['error' => 'invalid_opening_counterpart']);
$t->check('an account of another workspace is not found', $a, 'POST', $oPreviewUrl,
    ['balances' => [['accountId' => (int)$accounts['1000'], 'amountMinor' => 5]]] + $oBody, 404,
    static fn(array $r): bool => $r === ['error' => 'account_not_found']);
$t->check('invalid date is rejected', $a, 'POST', $oPreviewUrl, ['date' => '2031-02-30'] + $oBody, 422,
    static fn(array $r): bool => $r === ['error' => 'invalid_date']);
foreach (['fractional' => $oEq + 0.5, 'non-integer string' => $oEq . 'abc'] as $label => $badId) {
    $t->check('a ' . $label . ' counterpart id is rejected on preview', $a, 'POST', $oPreviewUrl,
        ['counterpartAccountId' => $badId] + $oBody, 422,
        static fn(array $r): bool => $r === ['error' => 'invalid_counterpart']);
    $t->check('a ' . $label . ' counterpart id is rejected on confirm', $a, 'POST', $oConfirmUrl,
        ['counterpartAccountId' => $badId] + $oBody + ['previewHash' => $oPreview['previewHash'], 'confirmed' => true], 422,
        static fn(array $r): bool => $r === ['error' => 'invalid_counterpart']);
}

$t->check('confirmation is required', $a, 'POST', $oConfirmUrl,
    $oBody + ['previewHash' => $oPreview['previewHash'], 'confirmed' => false], 422,
    static fn(array $r): bool => $r === ['error' => 'confirmation_required']);
$t->check('malformed preview hash is rejected', $a, 'POST', $oConfirmUrl,
    $oBody + ['previewHash' => 'nope', 'confirmed' => true], 422,
    static fn(array $r): bool => $r === ['error' => 'invalid_preview_hash']);
foreach (['amount' => ['balances' => [['accountId' => $oBank, 'amountMinor' => 100001]] + $oLines],
    'cut-off' => ['date' => '2031-01-02'], 'counterpart' => ['counterpartAccountId' => $oEq2]] as $label => $change) {
    $t->check('a changed ' . $label . ' conflicts with the previewed hash', $a, 'POST', $oConfirmUrl,
        $change + $oBody + ['previewHash' => $oPreview['previewHash'], 'confirmed' => true], 422,
        static fn(array $r): bool => $r === ['error' => 'preview_stale']);
}
$t->check('a revenue counterpart is rejected as invalid on confirmation', $a, 'POST', $oConfirmUrl,
    ['counterpartAccountId' => $oRev] + $oBody + ['previewHash' => $oPreview['previewHash'], 'confirmed' => true], 422,
    static fn(array $r): bool => $r === ['error' => 'invalid_opening_counterpart']);
$t->check('the original counterpart previews to the same hash', $a, 'POST', $oPreviewUrl, $oBody, 200,
    static fn(array $r): bool => $r['previewHash'] === $oPreview['previewHash']);
$t->record('rejected confirmations wrote nothing', $oJournals() === [] && array_sum($oBalances()) === 0, 'unchanged');
$t->check('grant a viewer on the opening ledger', $a, 'POST', $oRoot . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('viewer cannot preview opening balances', $b, 'POST', $oPreviewUrl, $oBody, 403);
$t->check('viewer cannot confirm opening balances', $b, 'POST', $oConfirmUrl,
    $oBody + ['previewHash' => $oPreview['previewHash'], 'confirmed' => true], 403);

$oConfirmBody = $oBody + ['previewHash' => $oPreview['previewHash'], 'confirmed' => true];
$oDone = $t->check('confirmation posts one balanced opening journal', $a, 'POST', $oConfirmUrl, $oConfirmBody, 201,
    static fn(array $r): bool => $r['replayed'] === false && $r['cutoffDate'] === '2031-01-01'
        && $r['auditAction'] === 'journal.posted' && $r['auditEntityId'] === $r['journalId']);
$oJournalList = $oJournals();
$oPostings = $oJournalList[0]['postings'] ?? [];
$t->record('one journal with a zero functional sum and no zero leg', count($oJournalList) === 1
    && $oJournalList[0]['id'] === $oDone['journalId'] && $oJournalList[0]['effective_on'] === '2031-01-01'
    && count($oPostings) === 5 && array_sum(array_column($oPostings, 'amountMinor')) === 0
    && !in_array(0, array_column($oPostings, 'amountMinor'), true), 'journal ' . $oDone['journalId']);
$oAfter = $oBalances();
$t->record('trial balance and individual account balances match the confirmed preview',
    $oAfter['OB-BANK'] === 100000 && $oAfter['OB-LOAN'] === -40000 && $oAfter['OB-CAP'] === -50000
    && $oAfter['OB-OVER'] === -1500 && $oAfter['OB-ZERO'] === 0 && $oAfter['OB-REV'] === 0
    && $oAfter['OB-OPEN'] === -8500 && array_sum($oAfter) === 0, 'balanced');
// Source/destination comparison fixture for historical migration: a synthetic
// source snapshot (natural balances) against the destination ledger after the
// confirmed opening journal. The counterpart carries the unexplained remainder.
$oSource = ['OB-BANK' => 100000, 'OB-LOAN' => 40000, 'OB-CAP' => 50000, 'OB-OVER' => -1500, 'OB-ZERO' => 0];
$oNatural = static fn(array $b): array => ['OB-BANK' => $b['OB-BANK'], 'OB-LOAN' => -$b['OB-LOAN'],
    'OB-CAP' => -$b['OB-CAP'], 'OB-OVER' => $b['OB-OVER'], 'OB-ZERO' => $b['OB-ZERO']];
$oDestination = $oNatural($oAfter);
$oDifferences = array_filter(array_map(static fn(string $code): int => $oDestination[$code] - $oSource[$code],
    array_keys($oSource)));
$t->record('destination matches every source snapshot balance exactly', $oDifferences === [], 'no difference');
$oChangedSource = array_replace($oSource, ['OB-BANK' => 100001]);
$t->record('a changed source balance is detected as a difference',
    $oDestination['OB-BANK'] - $oChangedSource['OB-BANK'] === -1, '-1 minor');
$t->check('exact replay returns the same journal without writing', $a, 'POST', $oConfirmUrl, $oConfirmBody, 200,
    static fn(array $r): bool => $r['replayed'] === true && $r['journalId'] === $oDone['journalId']);
$t->record('replay created no duplicate journal or balance change', count($oJournals()) === 1 && $oBalances() === $oAfter, 'unchanged');
$t->check('a changed amount cannot reuse the confirmed preview', $a, 'POST', $oConfirmUrl,
    ['balances' => [['accountId' => $oBank, 'amountMinor' => 100001]] + $oLines] + $oConfirmBody, 422,
    static fn(array $r): bool => $r === ['error' => 'preview_stale']);
$t->check('posted history blocks a second opening preview', $a, 'POST', $oPreviewUrl, $oBody, 422,
    static fn(array $r): bool => $r === ['error' => 'opening_history_exists']);
$t->record('no second journal and no changed balance after rejected attempts', count($oJournals()) === 1 && $oBalances() === $oAfter, 'unchanged');
$t->check('correction follows the regular reversal path', $a, 'POST', $oRoot . '/journals/' . $oDone['journalId'] . '/reverse',
    null, 200, static fn(array $r): bool => $r['replayed'] === false);

// A closed fiscal period denies a confirmation that was previewed while it was open.
$lBank = $mkAccount($cRoot, 'OB-BANK', 'asset');
$lEq = $mkAccount($cRoot, 'OB-OPEN', 'equity');
$pLocked = $mkClosable('fy-2062', '2062-01-01', '2062-12-31');
$lBody = ['date' => '2062-06-01', 'counterpartAccountId' => $lEq, 'balances' => [['accountId' => $lBank, 'amountMinor' => 777]]];
$lPreview = $t->check('preview inside a still-open period', $a, 'POST', $cRoot . '/opening-balances/preview', $lBody, 200);
$t->check('close the period after the preview', $a, 'POST', $cRoot . '/fiscal-periods/' . $pLocked['id'] . '/close',
    ['expectedRevision' => $pLocked['revision'], 'reason' => 'Synthetic opening lock'], 200);
$lJournalsBefore = count($cJournals());
$t->check('locked period denies the confirmation', $a, 'POST', $cRoot . '/opening-balances/confirm',
    $lBody + ['previewHash' => $lPreview['previewHash'], 'confirmed' => true], 409,
    static fn(array $r): bool => $r === ['error' => 'fiscal_period_closed']);
$t->check('locked period denies a new preview', $a, 'POST', $cRoot . '/opening-balances/preview', $lBody, 409,
    static fn(array $r): bool => $r === ['error' => 'fiscal_period_closed']);
$t->record('locked period left no journal behind', count($cJournals()) === $lJournalsBefore, 'unchanged');

// 100 non-zero rows plan 101 legs with the counterpart, beyond the posting boundary limit.
$mRows = [];
for ($i = 1; $i <= 100; $i++) {
    $mRows[] = ['accountId' => $mkAccount($cRoot, 'OB-MANY-' . $i, 'asset'), 'amountMinor' => 1];
}
$mBody = ['date' => '2064-01-01', 'counterpartAccountId' => $lEq, 'balances' => $mRows];
$t->check('101 planned legs cannot be confirmed', $a, 'POST', $cRoot . '/opening-balances/preview', $mBody, 200,
    static fn(array $r): bool => $r['canConfirm'] === false);
$t->check('100 planned legs can be confirmed', $a, 'POST', $cRoot . '/opening-balances/preview',
    ['balances' => array_slice($mRows, 0, 99)] + $mBody, 200,
    static fn(array $r): bool => $r['canConfirm'] === true);

// An active required journal custom field cannot be satisfied by the opening confirmation, so the
// preview blocks it up front instead of offering a confirmation that always fails.
$rField = $t->check('define an active required journal custom field', $a, 'POST', $cRoot . '/custom-fields/journal',
    ['key' => 'synthetic_journal_ref', 'label' => 'Synthetic journal ref', 'type' => 'text', 'required' => true], 201);
$rBody = ['balances' => array_slice($mRows, 0, 99)] + $mBody;
$rPreview = $t->check('a required journal field blocks the preview confirmation', $a, 'POST',
    $cRoot . '/opening-balances/preview', $rBody, 200,
    static fn(array $r): bool => $r['canConfirm'] === false && $r['unresolvedCount'] === 0);
$rJournalsBefore = count($cJournals());
$t->check('confirmation is refused with the required field error', $a, 'POST', $cRoot . '/opening-balances/confirm',
    $rBody + ['previewHash' => $rPreview['previewHash'], 'confirmed' => true], 422,
    static fn(array $r): bool => $r === ['error' => 'required_custom_field']);
$t->record('required field refusal left no journal behind', count($cJournals()) === $rJournalsBefore, 'unchanged');

// With the required value supplied, the preview binds it and the confirmation posts the journal.
$rFields = [(string)(int)$rField['id'] => 'SYN-REF-1'];
$rSupplied = $t->check('the supplied required value makes the preview confirmable', $a, 'POST',
    $cRoot . '/opening-balances/preview', $rBody + ['customFields' => $rFields], 200,
    static fn(array $r): bool => $r['canConfirm'] === true && $r['previewHash'] !== $rPreview['previewHash']);
$t->check('a changed custom field value conflicts with the previewed hash', $a, 'POST',
    $cRoot . '/opening-balances/confirm',
    $rBody + ['customFields' => [(string)(int)$rField['id'] => 'SYN-REF-2'],
        'previewHash' => $rSupplied['previewHash'], 'confirmed' => true], 422,
    static fn(array $r): bool => $r === ['error' => 'preview_stale']);
// Keys that resolve to the same field id ("N" and "0N") are ambiguous in either order and are refused.
$rPadded = '0' . (int)$rField['id'];
foreach ([[(string)(int)$rField['id'] => 'A', $rPadded => 'B'], [$rPadded => 'B', (string)(int)$rField['id'] => 'A']] as $rAmbiguous) {
    $t->check('ambiguous custom field keys are refused by the preview', $a, 'POST',
        $cRoot . '/opening-balances/preview', $rBody + ['customFields' => $rAmbiguous], 422,
        static fn(array $r): bool => $r === ['error' => 'invalid_opening_custom_fields']);
    $t->check('ambiguous custom field keys are refused by the confirmation', $a, 'POST',
        $cRoot . '/opening-balances/confirm',
        $rBody + ['customFields' => $rAmbiguous, 'previewHash' => $rSupplied['previewHash'], 'confirmed' => true], 422,
        static fn(array $r): bool => $r === ['error' => 'invalid_opening_custom_fields']);
}
$rConfirm = $rBody + ['customFields' => $rFields, 'previewHash' => $rSupplied['previewHash'], 'confirmed' => true];
$rDone = $t->check('confirmation with the required value posts the opening journal', $a, 'POST',
    $cRoot . '/opening-balances/confirm', $rConfirm, 201,
    static fn(array $r): bool => $r['replayed'] === false);
$t->check('an identical retry replays the same journal', $a, 'POST', $cRoot . '/opening-balances/confirm',
    $rConfirm, 200, static fn(array $r): bool => $r['replayed'] === true && $r['journalId'] === $rDone['journalId']);
$t->record('exactly one journal was added', count($cJournals()) === $rJournalsBefore + 1, 'one journal');
$t->finish();
