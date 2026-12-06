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
        && $r['postingEnforcement'] === 'none');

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
            && $r['year']['key'] === 'fy-2028' && $r['postingEnforcement'] === 'none');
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

$t->check('definitions never altered the journal history', $a, 'GET', $root . '/journals', null, 200,
    static fn(array $r): bool => count($r['journals'] ?? $r) === count($journalsBefore['journals'] ?? $journalsBefore) + 2);
$t->finish();
