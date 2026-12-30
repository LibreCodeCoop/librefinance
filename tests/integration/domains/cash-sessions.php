<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Cash register: one open session, expected amount from the ledger, approved differences and closed sessions that never change.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(5));
$error = static fn(string $code): \Closure => static fn(array $v): bool => ($v['error'] ?? null) === $code;
$base = '/spaces/' . $t->check('create workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic register ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$ids = array_map('intval', array_column($t->check('read accounts', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'id', 'code'));
$safe = $ids['1000'];
$account = static fn(string $code, string $class, array $data = []): int => (int)$t->check('create account ' . $code, $a, 'POST', $base . '/accounts',
    $data + ['code' => $code, 'name' => 'Synthetic ' . $code, 'class' => $class], 201)['id'];
$register = $account('1090', 'asset', ['isBank' => true]);
$losses = $account('5900', 'expense');
$sales = $account('4900', 'revenue');
$balance = static fn(): int => (int)array_column($t->check('read balances', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'balance_minor', 'id')[$register];
$serial = 0;
$sale = static function (int $amount) use ($t, $a, $base, $register, $sales, $tag, &$serial): int {
    return (int)$t->check('sell for ' . $amount, $a, 'POST', $base . '/journals', ['debitId' => $register, 'creditId' => $sales, 'amountMinor' => $amount,
        'date' => gmdate('Y-m-d'), 'memo' => 'Synthetic sale', 'externalKey' => 'cash-sale:' . $tag . ':' . ++$serial], 201)['id'];
};
$book = static fn(): array => $t->check('read register', $a, 'GET', $base . '/cash-registers/' . $register, null, 200);
$open = static function (int $minor, int $status = 201, ?\Closure $test = null, array $data = [], string $who = 'lfmaintestA') use ($t, $base, $register, $tag, &$serial): array {
    return $t->check('open with ' . $minor, $who, 'POST', $base . '/cash-sessions', $data + ['accountId' => $register, 'openingMinor' => $minor,
        'operationKey' => 'cash-open:' . $tag . ':' . ++$serial], $status, $test);
};
$move = static function (array $session, string $direction, int $minor, int $status = 201, ?\Closure $test = null, array $data = []) use ($t, $a, $base, $safe, $tag, &$serial): array {
    return $t->check('move ' . $direction . ' ' . $minor, $a, 'POST', $base . '/cash-sessions/' . $session['id'] . '/movements', $data + ['direction' => $direction,
        'amountMinor' => $minor, 'otherAccountId' => $safe, 'memo' => 'Synthetic ' . $direction, 'operationKey' => 'cash-move:' . $tag . ':' . ++$serial], $status, $test);
};
$close = static fn(array $session, int $counted, int $expected, string $why = '', int $status = 200, ?\Closure $test = null): array => $t->check('close with ' . $counted, $a, 'POST',
    $base . '/cash-sessions/' . $session['id'] . '/close', ['countedMinor' => $counted, 'expectedMinor' => $expected, 'explanation' => $why], $status, $test);
$approve = static fn(array $session, int $difference, int $status = 201, ?\Closure $test = null, array $data = [], string $who = 'lfmaintestA'): array => $t->check('approve ' . $difference, $who, 'POST',
    $base . '/cash-sessions/' . $session['id'] . '/approval', $data + ['accountId' => $losses, 'differenceMinor' => $difference, 'postedOn' => $session['closedOn'] ?? gmdate('Y-m-d')], $status, $test);
$show = static fn(array $session, string $who = 'lfmaintestA', int $status = 200): array => $t->check('read session', $who, 'GET', $base . '/cash-sessions/' . $session['id'], null, $status);

$open(0, 404, null, [], $b);
$t->check('another user sees no session', $b, 'GET', $base . '/cash-sessions', null, 404);
$t->check('another user sees no register', $b, 'GET', $base . '/cash-registers/' . $register, null, 404);
$t->check('grant viewer access', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$open(0, 403, null, [], $b);
$open(-1, 422, $error('invalid_cash_amount'));
$open(0, 404, $error('bank_account_not_found'), ['accountId' => $losses]);
$open(0, 422, $error('invalid_idempotency_key'), ['operationKey' => 'short']);

$key = ['operationKey' => 'cash-first:' . $tag];
$one = $open(0, 201, null, $key);
$t->record('a retry is the same session', $open(0, 201, null, $key)['id'] === $one['id'], 'id', $one);
$open(1, 409, $error('idempotency_conflict'), $key);
$open(0, 409, $error('cash_session_already_open'));
$t->record('the register knows it is open', $book() === ['accountId' => $register, 'bookMinor' => 0, 'openSessionId' => $one['id']], 'register', $book());
$once = ['operationKey' => 'cash-move-once:' . $tag];
$move($one, 'in', 10000, 201, null, $once);
$one = $move($one, 'in', 10000, 201, null, $once);
$t->record('a retry adds once', $one['inMinor'] === 10000 && count($one['entries']) === 1, 'session', $one);
$move($one, 'in', 9999, 409, $error('idempotency_conflict'), $once);
$move($one, 'in', 1, 422, $error('cash_account_incompatible'), ['otherAccountId' => $register]);
$move($one, 'in', 1, 422, $error('cash_account_incompatible'), ['otherAccountId' => $sales]);
$move($one, 'in', 0, 422, $error('invalid_cash_amount'));
$sale(2550);
$wrong = $sale(700);
$t->check('reverse a sale', $a, 'POST', $base . '/journals/' . $wrong . '/reverse', null, 200);
$one = $move($one, 'out', 4000);
$t->record('every entry counts, whatever screen made it', $one['inMinor'] === 13250 && $one['outMinor'] === 4700 && $one['expectedMinor'] === 8550
    && $one['differenceMinor'] === null && array_sum(array_column($one['entries'], 'amountMinor')) === 8550, 'session', $one);
$approve($one, 1, 409, $error('cash_session_open'));
$close($one, 8500, 8550, '', 422, $error('cash_explanation_required'));
$sale(100);
$close($one, 8650, 8550, '', 409, $error('cash_session_changed'));
$t->check('a viewer does not close', $b, 'POST', $base . '/cash-sessions/' . $one['id'] . '/close', ['countedMinor' => 8650, 'expectedMinor' => 8650], 403);
$one = $close($one, 8600, 8650, 'Synthetic change error');
$t->record('fifty cents are missing and nothing was posted', $one['status'] === 'closed' && $one['countDifferenceMinor'] === -50 && $one['differenceMinor'] === -50
    && $one['approval'] === 'pending' && $balance() === 8650, 'session', $one);
$t->record('a retry of the closing is the same', $close($one, 8600, 8650, 'Synthetic change error') === $one, 'session', $one);
$close($one, 8650, 8650, '', 409, $error('cash_session_closed'));
$move($one, 'in', 1, 409, $error('cash_session_closed'));
$t->record('a movement of a closed session can still be retried', $move($one, 'in', 10000, 201, null, $once) === $one, 'session', $one);

// The next session starts from the count while the difference waits.
$t->record('the drawer should hold what was counted', $book()['bookMinor'] === 8600, 'register', $book());
$two = $open(8600);
$t->record('without a difference at opening', $two['openingDifferenceMinor'] === 0 && $two['expectedMinor'] === 8600, 'session', $two);
$sale(400);
$approve($one, -49, 422, $error('cash_difference_mismatch'));
$approve($one, -50, 422, $error('cash_account_incompatible'), ['accountId' => $register]);
$approve($one, -50, 422, $error('invalid_date'), ['postedOn' => '2020-01-01']);
$approve($one, -50, 403, null, [], $b);
$codes = array_column($t->parallel(
    ['path' => $base . '/cash-sessions/' . $one['id'] . '/approval', 'user' => $a, 'method' => 'POST', 'data' => ['accountId' => $losses, 'differenceMinor' => -50, 'postedOn' => $one['closedOn']]],
    ['path' => $base . '/cash-sessions/' . $one['id'] . '/approval', 'user' => $a, 'method' => 'POST', 'data' => ['accountId' => $losses, 'differenceMinor' => -50, 'postedOn' => $one['closedOn']]]), 'code');
sort($codes);
$t->record('two approvals at once post one', $codes === [201, 409], 'codes', $codes);
$posted = $show($one);
$t->record('the ledger holds the count and the session did not change', $posted['approval'] === 'posted' && $balance() === 9000
    && $posted['countedMinor'] === 8600 && $posted['expectedMinor'] === 8650 && $posted['entries'] === $one['entries'], 'session', $posted);
$t->record('an approval is not a movement of the open session', $show($two)['expectedMinor'] === 9000 && count($show($two)['entries']) === 1, 'session', $show($two));
$t->check('its entry is not reversed by itself', $a, 'POST', $base . '/journals/' . $posted['adjustmentJournalId'] . '/reverse', [], 409);
$undo = ['journalId' => $posted['adjustmentJournalId']];
$again = $t->check('undo the approval', $a, 'POST', $base . '/cash-sessions/' . $one['id'] . '/approval/undo', $undo, 200);
$t->check('only once', $a, 'POST', $base . '/cash-sessions/' . $one['id'] . '/approval/undo', $undo, 409, $error('cash_difference_not_posted'));
$t->record('it waits again', $again['approval'] === 'pending' && $balance() === 9050 && $show($two)['expectedMinor'] === 9000 && $book()['bookMinor'] === 9000, 'session', $again);
$approve($one, -50);
$t->record('and is posted again', $balance() === 9000, 'balance', [$balance()]);

// Money that appears between sessions is a difference of the next opening.
$two = $close($two, 9000, 9000);
$t->record('nothing to approve', $two['approval'] === 'none' && $two['differenceMinor'] === 0, 'session', $two);
$approve($two, 0, 422, $error('cash_difference_mismatch'));
$codes = array_map(static fn(int $i): array => ['path' => $base . '/cash-sessions', 'user' => $a, 'method' => 'POST',
    'data' => ['accountId' => $register, 'openingMinor' => 9010, 'operationKey' => 'cash-race:' . $tag . ':' . $i]], [1, 2]);
$codes = array_column($t->parallel(...$codes), 'code');
sort($codes);
$t->record('two openings at once open one', $codes === [201, 409], 'codes', $codes);
$three = $t->check('read sessions', $b, 'GET', $base . '/cash-sessions?accountId=' . $register, null, 200)['sessions'];
$t->record('three sessions, the newest first', count($three) === 3 && $three[0]['status'] === 'open' && $three[0]['openingDifferenceMinor'] === 10, 'sessions', $three);
$close($three[0], 9010, 9010, '', 422, $error('cash_explanation_required'));
$three = $close($three[0], 9010, 9010, 'Synthetic coin found');
$approve($three, 10, 201, null, ['accountId' => $sales]);
$t->record('the ledger holds the count again', $balance() === 9010 && $book()['bookMinor'] === 9010, 'balance', [$balance()]);

// A closed period.
$four = $open(9010);
$four = $close($four, 9000, 9010, 'Synthetic loss');
$day = $four['closedOn'];
$year = $t->check('define a year', $a, 'POST', $base . '/fiscal-years', ['key' => 'fy-cash', 'label' => 'Synthetic', 'startsOn' => $day, 'endsOn' => $day], 201)['year'];
$year = $t->check('define its period', $a, 'POST', $base . '/fiscal-years/' . $year['id'] . '/periods', ['key' => 'fy-cash-p', 'label' => 'Synthetic',
    'startsOn' => $day, 'endsOn' => $day, 'expectedRevision' => $year['revision']], 201)['year'];
$year = $t->check('prepare it', $a, 'POST', $base . '/fiscal-years/' . $year['id'] . '/prepare', ['expectedRevision' => $year['revision']], 200)['year'];
$t->check('close it', $a, 'POST', $base . '/fiscal-periods/' . $year['periods'][0]['id'] . '/close', ['expectedRevision' => $year['periods'][0]['revision'], 'reason' => 'Synthetic close'], 200);
$approve($four, -10, 409, $error('fiscal_period_closed'));
$five = $open(9000);
$move($five, 'out', 1, 409, $error('fiscal_period_closed'));
$t->record('nothing was posted', $balance() === 9010, 'balance', [$balance()]);
$t->check('an account in use is kept', $a, 'DELETE', $base . '/accounts/' . $losses, null, 409);
$audit = $t->check('consistency report', $a, 'GET', $base . '/audit-inconsistencies', null, 200);
$t->record('no finding', $audit['findings'] === [], 'findings', $audit['findings']);
$other = $t->check('create another workspace', $a, 'POST', '/spaces', ['name' => 'Synthetic register b' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$t->check('a session of another workspace is not found', $a, 'GET', '/spaces/' . $other['id'] . '/cash-sessions/' . $one['id'], null, 404, $error('cash_session_not_found'));
$t->finish();
