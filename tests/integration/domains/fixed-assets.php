<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Fixed assets: exact depreciation approved once, closed periods, transfer, sale, write-off and undoing.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(5));
$error = static fn(string $code): \Closure => static fn(array $v): bool => ($v['error'] ?? null) === $code;
$base = '/spaces/' . $t->check('create workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic assets ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$ids = array_map('intval', array_column($t->check('read accounts', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'id', 'code'));
$bank = $ids['1000'];
$account = static fn(string $code, string $class): int => (int)$t->check('create account ' . $code, $a, 'POST', $base . '/accounts',
    ['code' => $code, 'name' => 'Synthetic ' . $code, 'class' => $class], 201)['id'];
$cost = $account('1500', 'asset');
$accumulated = $account('1590', 'asset');
$equity = $account('3900', 'equity');
$depreciation = $account('5900', 'expense');
$loss = $account('5910', 'expense');
$gain = $account('4900', 'revenue');
$category = static fn(string $code, string $kind, int $accountId): int => (int)$t->check('create category ' . $code, $a, 'POST',
    $base . '/categories', ['code' => $code . $tag, 'name' => 'Synthetic ' . $code, 'kind' => $kind, 'accountId' => $accountId], 201)['id'];
$wear = $category('wear', 'expense', $depreciation);
$losses = $category('losses', 'expense', $loss);
$gains = $category('gains', 'income', $gain);
$expect = static function (string $label, array $expected) use ($t, $a, $base): void {
    $now = array_intersect_key(array_map('intval', array_column($t->check('read balances', $a, 'GET', $base . '/accounts', null, 200)['accounts'],
        'balance_minor', 'id')), $expected);
    ksort($now);
    ksort($expected);
    $t->record($label, $now === $expected, 'balances', ['expected' => $expected, 'actual' => $now]);
};
$matches = static function (string $label) use ($t, $a, $base): void {
    $v = $t->check('compare with the ledger', $a, 'GET', $base . '/asset-reconciliation', null, 200);
    $t->record($label . ': the register is the ledger', array_filter(array_column($v['accounts'], 'differenceMinor')) === [] && $v['accounts'] !== [], 'accounts', $v);
};
$new = static function (string $name, array $data, int $status = 201, ?\Closure $test = null, string $who = 'lfmaintestA') use ($t, $base, $cost, $accumulated, $wear, $bank, $tag): array {
    return $t->check('register ' . $name, $who, 'POST', $base . '/assets', $data + ['name' => 'Synthetic ' . $name, 'costMinor' => 100000, 'lifeMonths' => 7,
        'acquiredOn' => '2026-01-10', 'inServiceOn' => '2026-01-10', 'assetAccountId' => $cost, 'accumulatedAccountId' => $accumulated,
        'categoryId' => $wear, 'fundingAccountId' => $bank, 'operationKey' => 'asset-test:' . $tag . ':' . str_replace(' ', '-', $name)], $status, $test);
};
$preview = static fn(string $through, int $status = 200, ?\Closure $test = null, string $who = 'lfmaintestA'): array => $t->check('preview ' . $through, $who, 'GET',
    $base . '/asset-depreciation?through=' . $through, null, $status, $test);
$approve = static fn(string $through, string $hash, int $status = 200, ?\Closure $test = null, string $who = 'lfmaintestA'): array => $t->check('approve ' . $through, $who, 'POST',
    $base . '/asset-depreciation', ['through' => $through, 'previewHash' => $hash], $status, $test);
$undoMonth = static fn(string $month, int $status = 200, ?\Closure $test = null): array => $t->check('undo ' . $month, $a, 'POST',
    $base . '/asset-depreciation/undo', ['month' => $month], $status, $test);
$show = static fn(int $id): array => $t->check('read asset', $a, 'GET', $base . '/assets/' . $id, null, 200);
$end = static fn(int $id, array $data, int $status = 200, ?\Closure $test = null): array => $t->check('end asset ' . json_encode($data), $a, 'POST',
    $base . '/assets/' . $id . '/disposal', $data + ['expectedRevision' => $show($id)['revision']], $status, $test);

$t->check('another user sees no assets', $b, 'GET', $base . '/assets', null, 404);
$new('foreign', [], 404, null, $b);
$t->check('grant operator access', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$new('no cost', ['costMinor' => 0], 422, $error('invalid_asset'));
$new('residual above cost', ['residualMinor' => 100001], 422, $error('invalid_asset'));
$new('used without months', ['openingMinor' => 1], 422, $error('invalid_asset'));
$new('service before purchase', ['inServiceOn' => '2026-01-09'], 422, $error('invalid_asset'));
$new('bank as asset', ['assetAccountId' => $bank, 'fundingAccountId' => 0], 422, $error('asset_account_incompatible'));
$new('same account', ['accumulatedAccountId' => $cost], 422, $error('asset_account_incompatible'));
$new('income category', ['categoryId' => $gains], 422, $error('asset_category_incompatible'));
$new('unknown account', ['assetAccountId' => 999999999], 404);
$machine = $new('machine', ['location' => 'Room 1', 'responsible' => 'Ana', 'reference' => 'T-1']);
$t->record('a retry is the same asset', $new('machine', ['location' => 'Room 1', 'responsible' => 'Ana', 'reference' => 'T-1'])['id'] === $machine['id'], 'asset', $machine);
$new('machine', ['costMinor' => 5], 409, $error('idempotency_conflict'));
$expect('the purchase is posted once', [$cost => 100000, $bank => -100000, $accumulated => 0]);
// 1.000,00, 200,00 residual, 24 months, 10 already used with 333,33: 466,67 over 14 months.
$car = $new('car', ['costMinor' => 100000, 'residualMinor' => 20000, 'lifeMonths' => 24, 'openingMinor' => 33333, 'openingMonths' => 10,
    'acquiredOn' => '2025-04-01', 'inServiceOn' => '2025-04-01', 'fundingAccountId' => $equity, 'postOn' => '2026-01-31']);
$expect('an older asset enters with its depreciation', [$cost => 200000, $accumulated => -33333, $equity => -66667]);
$matches('after registering');

$t->check('an operator cannot approve', $b, 'POST', $base . '/asset-depreciation', ['through' => '2026-01', 'previewHash' => str_repeat('0', 64)], 403);
$preview('2099-01', 422, $error('asset_month_in_future'));
$preview('2026-13', 422, $error('invalid_month'));
$plan = $preview('2026-02', 200, null, $b);
$t->record('two months to post', array_column($plan['entries'], 'amountMinor', 'month') === ['2026-02' => 14285 + 3334] || count($plan['entries']) === 2, 'plan', $plan);
$expect('a preview posts nothing', [$accumulated => -33333, $depreciation => 0]);
$approve('2026-02', str_repeat('0', 64), 409, $error('asset_preview_changed'));
$approve('2026-02', $plan['previewHash']);
$approve('2026-02', $plan['previewHash'], 409);
$expect('two months are posted once', [$accumulated => -33333 - $plan['totalMinor'], $depreciation => $plan['totalMinor']]);
$matches('after two months');
$journal = $show($machine['id'])['movements'][0]['journalId'];
$t->check('its entry is not reversed by itself', $a, 'POST', $base . '/journals/' . $journal . '/reverse', [], 409);
$plan = $preview('2026-03');
$both = $t->parallel(['user' => $a, 'method' => 'POST', 'path' => $base . '/asset-depreciation', 'data' => ['through' => '2026-03', 'previewHash' => $plan['previewHash']]],
    ['user' => $a, 'method' => 'POST', 'path' => $base . '/asset-depreciation', 'data' => ['through' => '2026-03', 'previewHash' => $plan['previewHash']]]);
$codes = array_column($both, 'code');
sort($codes);
$t->record('two approvals at once post one', $codes === [200, 409], 'codes', $both);
$matches('after the race');
$undoMonth('2026-02', 409, $error('asset_not_newest_month'));
$undoMonth('2026-03');
$matches('after undoing');
$again = $preview('2026-03');
$t->record('the month returns to the preview', $again['totalMinor'] === $plan['totalMinor'], 'plan', $again);
$approve('2026-08', $preview('2026-08')['previewHash']);
$machineNow = $show($machine['id']);
$t->record('seven months are exactly the cost', [$machineNow['accumulatedMinor'], $machineNow['bookMinor'], $machineNow['nextMinor'], $machineNow['depreciatedMonths']]
    === [100000, 0, 0, 7], 'machine', $machineNow);

// A closed period refuses the whole approval.
$year = $t->check('define a year', $a, 'POST', $base . '/fiscal-years', ['key' => 'fy-asset', 'label' => 'Synthetic', 'startsOn' => '2026-10-01', 'endsOn' => '2026-10-31'], 201)['year'];
$year = $t->check('define its period', $a, 'POST', $base . '/fiscal-years/' . $year['id'] . '/periods', ['key' => 'fy-asset-p', 'label' => 'Synthetic',
    'startsOn' => '2026-10-01', 'endsOn' => '2026-10-31', 'expectedRevision' => $year['revision']], 201)['year'];
$year = $t->check('prepare it', $a, 'POST', $base . '/fiscal-years/' . $year['id'] . '/prepare', ['expectedRevision' => $year['revision']], 200)['year'];
$closed = $t->check('close it', $a, 'POST', $base . '/fiscal-periods/' . $year['periods'][0]['id'] . '/close',
    ['expectedRevision' => $year['periods'][0]['revision'], 'reason' => 'Synthetic close'], 200);
$plan = $preview('2026-10');
$approve('2026-10', $plan['previewHash'], 409, $error('fiscal_period_closed'));
$t->record('nothing of it was posted', $preview('2026-10')['totalMinor'] === $plan['totalMinor'], 'plan', $plan);

// Transfer, with its history.
$move = static fn(int $id, array $data, int $status = 200, ?\Closure $test = null): array => $t->check('move asset', $a, 'PUT', $base . '/assets/' . $id,
    $data + ['expectedRevision' => $show($id)['revision'], 'name' => 'Synthetic machine', 'movedOn' => '2026-09-01'], $status, $test);
$moved = $move($machine['id'], ['location' => 'Room 2', 'responsible' => 'Bia']);
$t->record('the earlier place stays in the history', $moved['location'] === 'Room 2' && $moved['movements'][0]['kind'] === 'transfer'
    && $moved['movements'][0]['changes'] === [['field' => 'reference', 'from' => 'T-1', 'to' => null], ['field' => 'location', 'from' => 'Room 1', 'to' => 'Room 2'],
        ['field' => 'responsible', 'from' => 'Ana', 'to' => 'Bia']], 'history', $moved['movements'][0]);
$move($machine['id'], ['expectedRevision' => 1], 409, $error('concurrent_change'));

// Tag, condition and situation: the physical side, without any entry.
$entries = static fn(): int => count($t->check('count entries', $a, 'GET', $base . '/journals', null, 200)['journals']);
$before = $entries();
$same = ['location' => 'Room 2', 'responsible' => 'Bia'];
$tagged = $move($machine['id'], $same + ['reference' => 'Pat 001', 'condition' => 'good', 'situation' => 'in_use']);
$t->record('tag, condition and situation are kept apart from a transfer', [$tagged['reference'], $tagged['condition'], $tagged['situation'],
    $tagged['movements'][0]['kind'], count($tagged['movements'][0]['changes'])] === ['Pat 001', 'good', 'in_use', 'update', 3], 'asset', $tagged['movements'][0]);
$kept = $move($machine['id'], $same + ['reference' => 'Pat 001', 'situation' => 'maintenance']);
$t->record('what is not sent stays', [$kept['condition'], $kept['situation'], $kept['movements'][0]['changes']]
    === ['good', 'maintenance', [['field' => 'situation', 'from' => 'in_use', 'to' => 'maintenance']]], 'asset', $kept['movements'][0]);
$t->record('no change adds no history', count($move($machine['id'], $same + ['reference' => 'Pat 001'])['movements']) === count($kept['movements']), 'history', []);
$move($machine['id'], $same + ['condition' => 'lent'], 422, $error('invalid_asset_state'));
$move($machine['id'], $same + ['situation' => 'sold'], 422, $error('invalid_asset_state'));
$new('same tag', ['reference' => 'PAT001'], 409, $error('asset_reference_in_use'));
$move($car['id'], ['name' => 'Synthetic car', 'reference' => 'pat 0 01'], 409, $error('asset_reference_in_use'));
$t->record('a custody change posts nothing', $entries() === $before, 'entries', []);
$matches('after custody changes');
$race = static fn(string $n): array => ['user' => $a, 'method' => 'POST', 'path' => $base . '/assets', 'data' => ['name' => 'Synthetic race ' . $n,
    'costMinor' => 100, 'lifeMonths' => 7, 'acquiredOn' => '2026-12-01', 'inServiceOn' => '2026-12-01', 'assetAccountId' => $cost,
    'accumulatedAccountId' => $accumulated, 'categoryId' => $wear, 'fundingAccountId' => $bank, 'reference' => 'Race', 'operationKey' => 'asset-race:' . $tag . ':' . $n]];
$both = $t->parallel($race('one'), $race('two'));
$codes = array_column($both, 'code');
sort($codes);
$t->record('two assets never take one tag at once', $codes === [201, 409], 'codes', $both);
$raced = current(array_filter($t->check('list', $a, 'GET', $base . '/assets', null, 200)['assets'], static fn(array $v): bool => $v['reference'] === 'Race'));
$t->check('remove the one that won', $a, 'DELETE', $base . '/assets/' . $raced['id'] . '?expectedRevision=' . $raced['revision'], null, 200);
$freed = $new('freed tag', ['reference' => 'race', 'condition' => 'new']);
$t->record('a removed asset frees its tag', $freed['condition'] === 'new' && $freed['situation'] === null, 'asset', $freed);
$t->check('and the new one leaves too', $a, 'DELETE', $base . '/assets/' . $freed['id'] . '?expectedRevision=1', null, 200);

// Sale with a gain, then undone; write-off with a loss.
$sale = ['kind' => 'sale', 'endedOn' => '2026-08-15', 'proceedsMinor' => 5000, 'proceedsAccountId' => $bank, 'categoryId' => $gains];
$end($machine['id'], ['categoryId' => $losses] + $sale, 422, $error('asset_category_incompatible'));
$end($machine['id'], ['proceedsMinor' => 0] + $sale, 422, $error('invalid_asset_disposal'));
$end($car['id'], ['kind' => 'write_off', 'endedOn' => '2026-12-20', 'categoryId' => $losses], 409, $error('asset_depreciation_pending'));
$end($car['id'], ['kind' => 'write_off', 'endedOn' => '2026-07-20', 'categoryId' => $losses], 409, $error('asset_depreciation_ahead'));
$sold = $end($machine['id'], $sale);
$expect('a sale takes cost and depreciation out', [$cost => 100000, $gain => -5000, $bank => -95000]);
$matches('after the sale');
$end($machine['id'], $sale, 409, $error('asset_not_active'));
$carNow = $show($car['id']);
$new('tag of a sold asset', ['reference' => 'PAT 001'], 409, $error('asset_reference_in_use'));
$off = $end($car['id'], ['kind' => 'write_off', 'endedOn' => '2026-09-20', 'categoryId' => $losses, 'note' => 'Synthetic loss']);
$expect('a write-off leaves the rest as a loss', [$cost => 0, $accumulated => 0, $loss => $carNow['bookMinor']]);
$undoMonth('2026-08', 409, $error('asset_not_active'));
$t->check('undo the sale', $a, 'POST', $base . '/assets/' . $machine['id'] . '/disposal/undo', ['expectedRevision' => $sold['revision']], 200);
$expect('the sale never happened', [$cost => 100000, $accumulated => -100000, $gain => 0, $bank => -100000]);
$matches('after undoing the sale');
$end($machine['id'], $sale);

// Removing a mistake.
$t->check('an asset with depreciation is not removed', $a, 'DELETE', $base . '/assets/' . $car['id'] . '?expectedRevision=' . $off['revision'], null, 409);
$wrong = $new('mistake', []);
$t->check('remove it', $a, 'DELETE', $base . '/assets/' . $wrong['id'] . '?expectedRevision=1', null, 200);
$t->record('it left the list', !in_array($wrong['id'], array_column($t->check('list', $b, 'GET', $base . '/assets', null, 200)['assets'], 'id'), true), 'list', []);
$expect('and the ledger', [$cost => 0]);
$matches('at the end');
$t->check('a category in use is kept', $a, 'DELETE', $base . '/categories/' . $wear, null, 409, $error('category_in_use'));
$other = $t->check('create another workspace', $a, 'POST', '/spaces', ['name' => 'Synthetic assets b' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$t->check('an asset of another workspace is not found', $a, 'GET', '/spaces/' . $other['id'] . '/assets/' . $car['id'], null, 404, $error('asset_not_found'));
$viewer = $t->check('let B only read there', $a, 'POST', '/spaces/' . $other['id'] . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('a reader does not move an asset', $b, 'PUT', '/spaces/' . $other['id'] . '/assets/' . $car['id'],
    ['expectedRevision' => 1, 'name' => 'Synthetic', 'movedOn' => '2026-09-01'], 403);
$t->finish();
