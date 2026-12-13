<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_banking';
$tag = bin2hex(random_bytes(6));
$day = new DateTimeImmutable('today');
$date = $day->format('Y-m-d');
$space = $t->check('create synthetic candidate workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic reconciliation ' . $tag, 'kind' => 'personal', 'currency' => 'BRL'], 201);
$base = '/spaces/' . $space['id'];
$chart = $t->check('read bank and counterpart accounts', $a, 'GET', $base . '/accounts', null, 200);
$ids = array_column($chart['accounts'], 'id', 'code');
$bank = (int)$ids['1000'];
$income = (int)$ids['4000'];
$expense = (int)$ids['5000'];
$secondBank = $t->check('create separate bank account', $a, 'POST', $base . '/accounts',
    ['code' => '1100', 'name' => 'Synthetic other bank', 'class' => 'asset', 'isBank' => true], 201);
$make = static function(string $key, string $on, int $debit, int $credit, int $amount)
    use ($t, $a, $base, $tag): array {
    return $t->check('post candidate fixture ' . $key, $a, 'POST', $base . '/journals', [
        'debitId' => $debit, 'creditId' => $credit, 'amountMinor' => $amount,
        'date' => $on, 'memo' => 'Synthetic candidate ' . $key, 'externalKey' => 'rc:' . $tag . ':' . $key,
    ], 201);
};
$csv = "id,date,amount,description\n";
foreach (['target' => '42.00', 'claimed' => '42.00', 'late' => '42.00', 'out' => '-42.00', 'empty' => '19.00'] as $id => $amount) {
    $csv .= "$id-$tag,$date,$amount,Synthetic statement $id\n";
}
$t->checkModule('stage five pending rows without posting', $a, $app, 'POST', $base . '/imports',
    ['bankAccountId' => $bank, 'csv' => $csv], 201,
    static fn(array $v): bool => $v['imported'] === 5);
$statement = $t->checkModule('read pending rows', $a, $app, 'GET', $base . '/transactions', null, 200);
$lines = array_column($statement['transactions'], 'id', 'external_id');
$route = static fn(string $id): string => $base . '/transactions/' . $lines[$id . '-' . $tag] . '/reconciliation-candidates';
$match = static fn(string $id): string => $base . '/transactions/' . $lines[$id . '-' . $tag] . '/match';
$path = $route('target');
$t->checkModule('empty search explicitly reports no candidate', $a, $app, 'GET', $path, null, 200,
    static fn(array $v): bool => $v['status'] === 'no_candidate' && $v['candidates'] === []
        && $v['nextAfterId'] === null && $v['evidence']['sourceReferenceComparison'] === 'unavailable'
        && $v['evidence']['sourceReference'] === 'target-' . $tag);
$make('wrong-account', $date, (int)$secondBank['id'], $income, 4200);
$opposite = $make('opposite-sign', $date, $expense, $bank, 4200);
$make('wrong-amount', $date, $bank, $income, 4201);
$make('outside-window', $day->modify('+4 days')->format('Y-m-d'), $bank, $income, 4200);
$reversed = $make('reversed', $date, $bank, $income, 4200);
$t->check('reverse synthetic candidate', $a, 'POST', $base . '/journals/' . $reversed['id'] . '/reverse', null, 200);
$claimed = $make('already-claimed', $date, $bank, $income, 4200);
$t->checkModule('claim a different statement row', $a, $app, 'POST', $match('claimed'), ['journalId' => $claimed['id']], 200);
$one = $make('unique', $date, $bank, $income, 4200);
$t->checkModule('unique candidate excludes wrong sign, account, date, reversed and claimed records',
    $a, $app, 'GET', $path, null, 200, static fn(array $v): bool =>
        $v['status'] === 'unique' && $v['candidateStatus'] === 'unique' && count($v['candidates']) === 1
        && $v['candidates'][0]['journalId'] === $one['id']
        && $v['candidates'][0]['amountMinor'] === 4200 && $v['candidates'][0]['accountId'] === $bank
        && $v['candidates'][0]['reasons'] === ['same_account', 'exact_signed_amount', 'same_booking_date']
        && $v['evidence']['from'] === $day->modify('-3 days')->format('Y-m-d')
        && $v['evidence']['through'] === $day->modify('+3 days')->format('Y-m-d'));
$t->checkModule('negative evidence only suggests actual negative non-reversal bank leg', $a, $app, 'GET',
    $route('out'), null, 200, static fn(array $v): bool => $v['status'] === 'unique'
        && $v['candidates'][0]['journalId'] === $opposite['id'] && $v['candidates'][0]['amountMinor'] === -4200);
$t->checkModule('already reconciled evidence refuses lookup', $a, $app, 'GET', $route('claimed'), null, 409);
// Release (issue #419): the released journal becomes a candidate again and can be rematched.
$releasePath = $base . '/transactions/' . $lines['claimed-' . $tag] . '/release-match';
$t->checkModule('release without an explicit reason is rejected', $a, $app, 'POST', $releasePath,
    ['reason' => ''], 422, static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_release_reason');
$t->checkModule('reconciled evidence is released with a reason', $a, $app, 'POST', $releasePath,
    ['reason' => 'Matched to the wrong journal', 'expectedJournalId' => $claimed['id']], 200, static fn(array $v): bool => $v['status'] === 'pending'
        && $v['releasedJournalId'] === $claimed['id']);
$t->checkModule('a second release is rejected', $a, $app, 'POST', $releasePath,
    ['reason' => 'Retry', 'expectedJournalId' => $claimed['id']], 409, static fn(array $v): bool => ($v['error'] ?? null) === 'not_matched');
$t->checkModule('released journal is a candidate again', $a, $app, 'GET', $route('claimed'), null, 200,
    static fn(array $v): bool => in_array($claimed['id'], array_column($v['candidates'], 'journalId'), true));
$t->checkModule('released evidence is rematched to the correct journal', $a, $app, 'POST', $match('claimed'),
    ['journalId' => $claimed['id']], 200, static fn(array $v): bool => $v['status'] === 'matched');
$t->checkModule('a stale release confirmation for another journal is rejected after the rematch', $a, $app, 'POST',
    $releasePath, ['reason' => 'Stale retry', 'expectedJournalId' => $one['id']], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'not_matched');
$t->checkModule('the rematched evidence stays reconciled after a stale release', $a, $app, 'GET', $route('claimed'),
    null, 409);
$two = $make('boundary', $day->modify('+3 days')->format('Y-m-d'), $bank, $income, 4200);
$t->checkModule('equal candidates remain ambiguous on inclusive window boundary', $a, $app, 'GET', $path,
    null, 200, static fn(array $v): bool => $v['status'] === 'ambiguous'
        && array_column($v['candidates'], 'journalId') === [$one['id'], $two['id']]
        && $v['candidates'][1]['reasons'][2] === 'within_date_window');
$t->checkModule('explicit zero-day window includes exact booking date only', $a, $app, 'GET',
    $path . '?windowDays=0', null, 200, static fn(array $v): bool => $v['status'] === 'unique'
        && $v['candidates'][0]['journalId'] === $one['id']);
$t->checkModule('wider explicitly requested window includes day four', $a, $app, 'GET',
    $path . '?windowDays=4', null, 200, static fn(array $v): bool => count($v['candidates']) === 3);
$t->checkModule('invalid date window denied', $a, $app, 'GET', $path . '?windowDays=31', null, 422);
$t->checkModule('negative cursor denied', $a, $app, 'GET', $path . '?afterId=-1', null, 422);
for ($i = 0; $i < 49; ++$i) {
    $make('page-' . $i, $date, $bank, $income, 4200);
}
$before = [
    $t->request($a, 'GET', $base . '/accounts'),
    $t->request($a, 'GET', $base . '/journals'),
    $t->requestModule($a, $app, 'GET', $base . '/transactions'),
];
$page = $t->checkModule('bounded first page discloses incomplete lookup, not a unique match', $a, $app,
    'GET', $path, null, 200, static fn(array $v): bool => $v['status'] === 'incomplete_lookup'
        && $v['candidateStatus'] === 'ambiguous' && count($v['candidates']) === 50 && $v['nextAfterId'] !== null);
$next = $t->checkModule('final page preserves global ambiguity even with one remaining candidate', $a, $app,
    'GET', $path . '?afterId=' . $page['nextAfterId'], null, 200,
    static fn(array $v): bool => $v['status'] === 'ambiguous' && $v['candidateStatus'] === 'ambiguous'
        && count($v['candidates']) === 1 && $v['nextAfterId'] === null);
$t->record('all 51 journal IDs are distinct and ordered',
    count(array_unique(array_column(array_merge($page['candidates'], $next['candidates']), 'journalId'))) === 51
        && $next['candidates'][0]['journalId'] > $page['nextAfterId'], 'stable keyset continuation');
$after = [
    $t->request($a, 'GET', $base . '/accounts'),
    $t->request($a, 'GET', $base . '/journals'),
    $t->requestModule($a, $app, 'GET', $base . '/transactions'),
];
$t->record('candidate reads create no journals or matches and do not alter balances', $before === $after, 'identical authorized state');
$t->checkModule('unrelated actor cannot discover candidates', $b, $app, 'GET', $path, null, 404);
$other = $t->check('create unrelated actor workspace', $b, 'POST', '/spaces',
    ['name' => 'Synthetic other reconciliation', 'kind' => 'personal', 'currency' => 'BRL'], 201);
$t->checkModule('foreign transaction ID in own workspace is denied', $b, $app, 'GET',
    '/spaces/' . $other['id'] . '/transactions/' . $lines['target-' . $tag] . '/reconciliation-candidates', null, 404);
$t->check('grant viewer access', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer cannot look up actionable reconciliation candidates', $b, $app, 'GET', $path, null, 403);
$t->check('grant operator access', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->checkModule('authorized operator sees same scoped candidates', $b, $app, 'GET', $path, null, 200);
$t->checkModule('another actor claims one candidate via authoritative match', $b, $app, 'POST', $match('late'),
    ['journalId' => $one['id']], 200);
$t->checkModule('stale suggestion never authorizes a second claim', $a, $app, 'POST', $match('target'),
    ['journalId' => $one['id']], 409);
$t->checkModule('refresh excludes newly claimed candidate', $a, $app, 'GET', $path, null, 200,
    static fn(array $v): bool => !in_array($one['id'], array_column($v['candidates'], 'journalId'), true)
        && count($v['candidates']) === 50 && $v['nextAfterId'] === null);
$t->checkModule('explicit confirmation of remaining candidate uses original matching path', $a, $app, 'POST',
    $match('target'), ['journalId' => $two['id']], 200);
$t->checkModule('matched evidence no longer accepts suggestions', $a, $app, 'GET', $path, null, 409);
$t->check('revoke operator', $a, 'DELETE', $base . '/members/' . $b, null, 200);
$t->checkModule('revoked operator cannot query another pending row', $b, $app, 'GET', $route('empty'), null, 404);

// ---- Issue #375: bounded batch confirmation of reviewed unique pairs ----
$space2 = $t->check('create synthetic batch workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic batch ' . $tag, 'kind' => 'personal', 'currency' => 'BRL'], 201);
$base2 = '/spaces/' . $space2['id'];
$chart2 = $t->check('read batch accounts', $a, 'GET', $base2 . '/accounts', null, 200);
$ids2 = array_column($chart2['accounts'], 'id', 'code');
$bank2 = (int)$ids2['1000'];
$income2 = (int)$ids2['4000'];
$expense2 = (int)$ids2['5000'];
$other2 = $t->check('create separate batch bank account', $a, 'POST', $base2 . '/accounts',
    ['code' => '1100', 'name' => 'Synthetic batch other bank', 'class' => 'asset', 'isBank' => true], 201);
$make2 = static function(string $key, string $on, int $debit, int $credit, int $amount)
    use ($t, $a, $base2, $tag): array {
    return $t->check('post batch fixture ' . $key, $a, 'POST', $base2 . '/journals', [
        'debitId' => $debit, 'creditId' => $credit, 'amountMinor' => $amount,
        'date' => $on, 'memo' => 'Synthetic batch ' . $key, 'externalKey' => 'rb:' . $tag . ':' . $key,
    ], 201);
};
$closedDay = '2020-03-10';
$far = $day->modify('+10 days')->format('Y-m-d');
$rows = ['pos' => '70.00', 'amb' => '71.00', 'none' => '72.00', 'stale' => '73.00', 'wsign' => '74.00',
    'wacct' => '75.00', 'rev' => '76.00', 'comp' => '78.00', 'other' => '78.00', 'extra' => '80.00'];
$csv2 = "id,date,amount,description\n";
foreach ($rows as $id => $amount) {
    $csv2 .= "b-$id-$tag,$date,$amount,Synthetic batch statement $id\n";
}
$csv2 .= "b-closed-$tag,$closedDay,77.00,Synthetic batch statement closed\n";
$t->checkModule('stage batch pending rows without posting', $a, $app, 'POST', $base2 . '/imports',
    ['bankAccountId' => $bank2, 'csv' => $csv2], 201, static fn(array $v): bool => $v['imported'] === 11);
$statement2 = $t->checkModule('read batch pending rows', $a, $app, 'GET', $base2 . '/transactions', null, 200);
$tx = array_column($statement2['transactions'], 'id', 'external_id');
$tid = static fn(string $id): int => (int)$tx['b-' . $id . '-' . $tag];
$jPos = $make2('pos', $date, $bank2, $income2, 7000);
$jAmb1 = $make2('amb1', $date, $bank2, $income2, 7100);
$jAmb2 = $make2('amb2', $date, $bank2, $income2, 7100);
$jNone = $make2('none', $far, $bank2, $income2, 7200);
$jStaleOld = $make2('stale-requested', $far, $bank2, $income2, 7300);
$jStaleNew = $make2('stale-actual', $date, $bank2, $income2, 7300);
$jSign = $make2('wsign', $date, $expense2, $bank2, 7400);
$jAcct = $make2('wacct', $date, (int)$other2['id'], $income2, 7500);
$jRev = $make2('rev', $date, $bank2, $income2, 7600);
$t->check('reverse batch fixture', $a, 'POST', $base2 . '/journals/' . $jRev['id'] . '/reverse', null, 200);
$jClosed = $make2('closed', $closedDay, $bank2, $income2, 7700);
$jComp = $make2('comp', $date, $bank2, $income2, 7800);
$year = $t->check('define closed batch fiscal year', $a, 'POST', $base2 . '/fiscal-years',
    ['key' => 'fy-2020-batch', 'label' => 'Synthetic batch FY 2020', 'startsOn' => '2020-01-01', 'endsOn' => '2020-12-31'], 201)['year'];
$year = $t->check('define closed batch period', $a, 'POST', $base2 . '/fiscal-years/' . $year['id'] . '/periods',
    ['key' => 'fy-2020-batch-p', 'label' => 'Synthetic batch 2020', 'startsOn' => '2020-01-01', 'endsOn' => '2020-12-31',
        'expectedRevision' => $year['revision']], 201)['year'];
$year = $t->check('prepare closed batch year', $a, 'POST', $base2 . '/fiscal-years/' . $year['id'] . '/prepare',
    ['expectedRevision' => $year['revision']], 200)['year'];
$t->check('close the batch period', $a, 'POST', $base2 . '/fiscal-periods/' . $year['periods'][0]['id'] . '/close',
    ['expectedRevision' => $year['periods'][0]['revision'], 'reason' => 'Synthetic batch close'], 200);
$batchUrl = $base2 . '/reconciliation-matches/batch';
$pair = static fn(string $id, array $journal): array => ['transactionId' => $tid($id), 'journalId' => (int)$journal['id']];
$outcomes = static fn(array $v): array => array_column($v['results'] ?? [], 'outcome', 'transactionId');

$t->checkModule('empty batch denied', $a, $app, 'POST', $batchUrl, ['pairs' => []], 422);
$t->checkModule('malformed pair denied', $a, $app, 'POST', $batchUrl,
    ['pairs' => [['transactionId' => '1', 'journalId' => 2]]], 422);
$t->checkModule('duplicate transaction denied', $a, $app, 'POST', $batchUrl,
    ['pairs' => [$pair('pos', $jPos), $pair('pos', $jAmb1)]], 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'duplicate_reconciliation_pair');
$t->checkModule('duplicate journal denied', $a, $app, 'POST', $batchUrl,
    ['pairs' => [$pair('pos', $jPos), $pair('amb', $jPos)]], 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'duplicate_reconciliation_pair');
$oversized = [];
for ($i = 1; $i <= 26; ++$i) {
    $oversized[] = ['transactionId' => $i, 'journalId' => $i];
}
$t->checkModule('oversized batch denied', $a, $app, 'POST', $batchUrl, ['pairs' => $oversized], 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'reconciliation_batch_too_large');
$t->checkModule('invalid window denied', $a, $app, 'POST', $batchUrl,
    ['pairs' => [$pair('pos', $jPos)], 'windowDays' => 31], 422);
$t->check('grant batch viewer access', $a, 'POST', $base2 . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer cannot confirm a batch', $b, $app, 'POST', $batchUrl, ['pairs' => [$pair('pos', $jPos)]], 403);
$t->check('grant batch operator access', $a, 'POST', $base2 . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->checkModule('revoked member cannot address the earlier workspace', $b, $app, 'POST',
    $base . '/reconciliation-matches/batch', ['pairs' => [$pair('pos', $jPos)]], 404);

$snapshot = static fn(): array => [
    $t->request($a, 'GET', $base2 . '/accounts'),
    $t->request($a, 'GET', $base2 . '/journals'),
];
$ledgerBefore = $snapshot();
$failing = [
    $pair('amb', $jAmb1), $pair('none', $jNone), $pair('stale', $jStaleOld), $pair('wsign', $jSign),
    $pair('wacct', $jAcct), $pair('rev', $jRev), $pair('closed', $jClosed),
    ['transactionId' => $tid('extra'), 'journalId' => 999999999],
    ['transactionId' => 999999999, 'journalId' => (int)$jPos['id']],
];
$failed = $t->checkModule('every failing pair reports a stable outcome and changes nothing', $a, $app, 'POST', $batchUrl,
    ['pairs' => array_reverse($failing)], 200, static fn(array $v): bool =>
        $v['summary']['matched'] === 0 && $v['summary']['failed'] === count($failing));
$o = $outcomes($failed);
$t->record('ambiguous, no-candidate and stale are distinguished', $o[$tid('amb')] === 'ambiguous'
    && $o[$tid('none')] === 'no_candidate' && $o[$tid('stale')] === 'stale', json_encode($o));
$t->record('wrong sign/amount, wrong account, reversed and closed period are distinguished',
    $o[$tid('wsign')] === 'wrong_amount' && $o[$tid('wacct')] === 'wrong_account'
    && $o[$tid('rev')] === 'reversed' && $o[$tid('closed')] === 'closed_period', json_encode($o));
$t->record('unknown journal or foreign transaction is foreign_workspace',
    $o[$tid('extra')] === 'foreign_workspace' && $o[999999999] === 'foreign_workspace', json_encode($o));
$ids = array_column($failed['results'], 'transactionId');
$sorted = $ids;
sort($sorted);
$t->record('results follow deterministic ascending lock order', $ids === $sorted, json_encode($ids));
$t->record('failed batch leaves the ledger and statement unchanged', $ledgerBefore === $snapshot(), 'identical state');
$t->checkModule('failed pairs stay pending', $a, $app, 'GET', $base2 . '/transactions?status=pending', null, 200,
    static fn(array $v): bool => count($v['transactions'] ?? []) === 11);

$mixed = ['pairs' => [$pair('amb', $jAmb1), $pair('pos', $jPos), $pair('none', $jNone)]];
$first = $t->checkModule('mixed batch completes the valid pair only', $a, $app, 'POST', $batchUrl, $mixed, 200,
    static fn(array $v): bool => $v['summary']['matched'] === 1 && $v['summary']['failed'] === 2);
$o = $outcomes($first);
$t->record('mixed batch outcomes', $o[$tid('pos')] === 'matched' && $o[$tid('amb')] === 'ambiguous'
    && $o[$tid('none')] === 'no_candidate', json_encode($o));
$afterFirst = $snapshot();
$retry = $t->checkModule('exact retry reports already matched by this request', $a, $app, 'POST', $batchUrl, $mixed, 200,
    static fn(array $v): bool => $v['summary']['matched'] === 0 && $v['summary']['alreadyMatched'] === 1);
$o = $outcomes($retry);
$t->record('retry creates no duplicate claim and keeps failing outcomes', $o[$tid('pos')] === 'already_matched_by_this_request'
    && $o[$tid('amb')] === 'ambiguous' && $afterFirst === $snapshot(), json_encode($o));
$t->checkModule('another operator replaying the pair is not reported as success', $b, $app, 'POST', $batchUrl,
    ['pairs' => [$pair('pos', $jPos)]], 200, static fn(array $v): bool =>
        ($v['results'][0]['outcome'] ?? null) === 'competing_claim' && $v['summary']['matched'] === 0);

$t->checkModule('another operator claims a journal first', $b, $app, 'POST',
    $base2 . '/transactions/' . $tid('other') . '/match', ['journalId' => $jComp['id']], 200);
$comp = $t->checkModule('claimed journal is a competing claim', $a, $app, 'POST', $batchUrl,
    ['pairs' => [$pair('comp', $jComp)]], 200, static fn(array $v): bool =>
        ($v['results'][0]['outcome'] ?? null) === 'competing_claim' && $v['summary']['matched'] === 0);
$t->checkModule('competing claim keeps the other operator match', $a, $app, 'GET',
    $base2 . '/transactions?status=matched', null, 200, static fn(array $v): bool => count($v['transactions'] ?? []) === 2);
$t->checkModule('the single-match path remains available', $a, $app, 'POST',
    $base2 . '/transactions/' . $tid('comp') . '/match', ['journalId' => $make2('comp-alt', $date, $bank2, $income2, 7800)['id']], 200);

// Real transaction and journal IDs that exist only in the first workspace.
$foreign = $t->checkModule('real IDs from another workspace are foreign_workspace', $a, $app, 'POST', $batchUrl,
    ['pairs' => [['transactionId' => $lines['empty-' . $tag], 'journalId' => (int)$one['id']]]], 200,
    static fn(array $v): bool => ($v['results'][0]['outcome'] ?? null) === 'foreign_workspace'
        && $v['summary']['matched'] === 0);
$t->checkModule('foreign IDs claim nothing in the other workspace', $a, $app, 'GET',
    $base . '/transactions?status=pending', null, 200,
    static fn(array $v): bool => in_array($lines['empty-' . $tag], array_column($v['transactions'] ?? [], 'id'), true));

// Exact retry: matched rows and the ledger stay identical (no duplicate claim or audit).
$matchedBefore = $t->requestModule($a, $app, 'GET', $base2 . '/transactions?status=matched');
$ledgerBeforeRetry = $snapshot();
$replay = ['pairs' => [$pair('pos', $jPos)]];
$t->checkModule('second exact retry is still already matched', $a, $app, 'POST', $batchUrl, $replay, 200,
    static fn(array $v): bool => ($v['results'][0]['outcome'] ?? null) === 'already_matched_by_this_request'
        && $v['summary']['matched'] === 0);
$t->record('exact retry leaves matched rows and ledger unchanged',
    $matchedBefore === $t->requestModule($a, $app, 'GET', $base2 . '/transactions?status=matched')
    && $ledgerBeforeRetry === $snapshot(), 'identical state');

// Concurrent claim: two operators confirm different statement rows against the same journal in parallel.
$t->checkModule('stage concurrent claim rows', $a, $app, 'POST', $base2 . '/imports',
    ['bankAccountId' => $bank2, 'csv' => "id,date,amount,description\nrace-a-$tag,$date,91.00,Synthetic race a\nrace-b-$tag,$date,91.00,Synthetic race b\n"],
    201, static fn(array $v): bool => $v['imported'] === 2);
$raceRows = array_column($t->requestModule($a, $app, 'GET', $base2 . '/transactions?status=pending')['body']['transactions'] ?? [],
    'id', 'external_id');
$jRace = $make2('race', $date, $bank2, $income2, 9100);
[$raceA, $raceB] = $t->parallel(
    ['user' => $a, 'method' => 'POST', 'path' => $batchUrl, 'module' => $app,
        'data' => ['pairs' => [['transactionId' => (int)$raceRows['race-a-' . $tag], 'journalId' => (int)$jRace['id']]]]],
    ['user' => $b, 'method' => 'POST', 'path' => $batchUrl, 'module' => $app,
        'data' => ['pairs' => [['transactionId' => (int)$raceRows['race-b-' . $tag], 'journalId' => (int)$jRace['id']]]]],
);
$raceOutcomes = [$raceA['body']['results'][0]['outcome'] ?? null, $raceB['body']['results'][0]['outcome'] ?? null];
sort($raceOutcomes);
// Timing decides how the loser sees the winner: a commit before its revalidation
// removes the journal from the unique candidates (stale); a commit after it hits the
// unique claim constraint (competing_claim). Neither is ever reported as success.
$t->record('concurrent claim: exactly one batch matches and the other is not a success',
    $raceA['code'] === 200 && $raceB['code'] === 200
    && count(array_keys($raceOutcomes, 'matched', true)) === 1
    && in_array(array_values(array_diff($raceOutcomes, ['matched']))[0] ?? null, ['competing_claim', 'stale'], true),
    json_encode($raceOutcomes));
$t->checkModule('concurrent claim leaves one claim on the journal', $a, $app, 'GET',
    $base2 . '/transactions?status=matched', null, 200, static fn(array $v): bool =>
        count(array_filter($v['transactions'] ?? [], static fn(array $r): bool =>
            (int)($r['matched_journal_id'] ?? 0) === (int)$jRace['id'])) === 1);

// Per-pair denied cannot be produced mid-batch over HTTP; the unit test maps
// DomainException(permission_denied) to the row outcome. Revocation between
// requests rejects the whole batch.
$pendingBefore = $t->requestModule($a, $app, 'GET', $base2 . '/transactions?status=pending');
$t->check('revoke batch operator', $a, 'DELETE', $base2 . '/members/' . $b, null, 200);
$t->checkModule('revoked operator batch is refused as a whole', $b, $app, 'POST', $batchUrl,
    ['pairs' => [$pair('extra', $jNone)]], 404);
$t->record('refused batch changes no rows',
    $pendingBefore === $t->requestModule($a, $app, 'GET', $base2 . '/transactions?status=pending'), 'identical pending rows');
// wrong_currency needs a second-currency bank account, which the HTTP fixtures
// cannot create here; it is asserted in ReconciliationCandidateServiceTest.
$t->finish();
