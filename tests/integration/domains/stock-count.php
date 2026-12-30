<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Stock counts: compared with the balance of the moment of counting, applied only when approved.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = strtoupper(bin2hex(random_bytes(4)));
$error = static fn(string $code): callable => static fn(array $v): bool => $v === ['error' => $code];
$space = static fn(string $label): string => '/spaces/' . (int)$t->check('create space ' . $label, $a, 'POST', '/spaces',
    ['name' => 'Count ' . $label . ' ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = $space('one');
$other = $space('two');
$t->check('counts need the module', $a, 'GET', $base . '/stock/counts', null, 403, $error('module_disabled'));
foreach ([$base, $other] as $where) {
    $t->check('turn stock on', $a, 'PUT', $where . '/modules/librefinance_stock', ['enabled' => true], 200);
}
$n = 0;
$move = static function (int $id, string $kind, string $quantity, string $reason) use ($t, $a, $base, $tag, &$n): void {
    $t->check($kind . ' ' . $quantity, $a, 'POST', $base . '/stock/items/' . $id . '/movements',
        ['kind' => $kind, 'quantity' => $quantity, 'date' => '2026-12-01', 'reason' => $reason, 'requestKey' => 'test:' . $tag . ':' . ++$n], 201);
};
$ids = [];
foreach (['BEANS' => 3, 'CUP' => 0, 'PEN' => 0] as $sku => $decimals) {
    $ids[$sku] = (int)$t->check('create ' . $sku, $a, 'POST', $base . '/items', ['sku' => $sku, 'name' => ucfirst(strtolower($sku)), 'kind' => 'product', 'unitPriceMinor' => 100], 201)['id'];
    $t->check('track ' . $sku, $a, 'PUT', $base . '/stock/items/' . $ids[$sku], ['decimals' => $decimals], 200);
    $move($ids[$sku], 'opening', '10', 'opening');
}
$untracked = (int)$t->check('create an untracked product', $a, 'POST', $base . '/items', ['sku' => 'FREE', 'name' => 'Free', 'kind' => 'product', 'unitPriceMinor' => 100], 201)['id'];
$balances = static fn(array $expected): array => $t->check('balances ' . json_encode($expected), $a, 'GET', $base . '/stock', null, 200,
    static fn(array $v): bool => array_column($v['products'], 'balance', 'sku') == $expected);
$start = static fn(array $data, int $status = 201, ?callable $check = null, string $user = 'lfmaintestA'): array =>
    $t->check('start a count -> ' . $status, $user, 'POST', $base . '/stock/counts', ['name' => 'Shelf ' . $tag, ...$data], $status, $check);
$enter = static fn(int $count, int $item, ?string $quantity, int $status = 200, ?callable $check = null, string $user = 'lfmaintestA', ?string $where = null): array =>
    $t->check('enter ' . ($quantity ?? 'null') . ' -> ' . $status, $user, 'PUT', ($where ?? $base) . '/stock/counts/' . $count . '/items/' . $item, ['quantity' => $quantity], $status, $check);
$do = static fn(int $count, string $action, array $data = [], int $status = 200, ?callable $check = null, string $user = 'lfmaintestA', ?string $where = null): array =>
    $t->check($action . ' -> ' . $status, $user, 'POST', ($where ?? $base) . '/stock/counts/' . $count . '/' . $action, $data, $status, $check);
$line = static function (array $v, int $item): array {
    foreach ($v['lines'] as $row) {
        if ($row['itemId'] === $item) {
            return $row;
        }
    }
    return [];
};

// A partial count, with stock moving between the counting and the approval.
$start(['name' => ' '], 422, $error('invalid_name'));
$partial = $start([], 201, static fn(array $v): bool => $v['count']['status'] === 'open' && $v['lines'] === [] && $v['missingTotal'] === 3)['count']['id'];
$do($partial, 'finish', [], 409, $error('stock_count_empty'));
$enter($partial, $untracked, '1', 409, $error('stock_not_tracked'));
$enter($partial, $ids['CUP'], '1.5', 422, $error('stock_quantity_too_precise'));
$enter($partial, $ids['CUP'], '-1', 422, $error('invalid_stock_quantity'));
$enter($partial, $ids['BEANS'], '9.750', 200, static fn(array $v): bool => $line($v, $ids['BEANS'])['difference'] === '-0.25' && $v['missingTotal'] === 2);
$enter($partial, $ids['PEN'], '0');
$enter($partial, $ids['PEN'], null, 200, static fn(array $v): bool => $line($v, $ids['PEN']) === []);
$enter($partial, $ids['CUP'], '7');
$enter($partial, $ids['CUP'], '8', 200, static fn(array $v): bool => count($v['lines']) === 2 && $line($v, $ids['CUP'])['difference'] === '-2');
$move($ids['CUP'], 'out', '3', 'sale');
$balances(['BEANS' => '10', 'CUP' => '7', 'PEN' => '10']);
$t->check('an interrupted count continues where it stopped', $a, 'GET', $base . '/stock/counts/' . $partial, null, 200,
    static fn(array $v): bool => $v['count']['status'] === 'open' && count($v['lines']) === 2);
$do($partial, 'approve', ['reason' => 'Loss'], 409, $error('stock_count_closed'));
$do($partial, 'finish', [], 200, static fn(array $v): bool => $v['count']['status'] === 'review' && $line($v, $ids['CUP'])['movedSince'] === 1
    && $line($v, $ids['BEANS'])['movedSince'] === 0);
$balances(['BEANS' => '10', 'CUP' => '7', 'PEN' => '10']);
$enter($partial, $ids['CUP'], '1', 409, $error('stock_count_closed'));
$do($partial, 'approve', ['reason' => ' '], 422, $error('invalid_stock_reason'));
$journals = $t->check('journals before', $a, 'GET', $base . '/journals', null, 200);
$do($partial, 'approve', ['reason' => 'Broken on the shelf'], 200, static fn(array $v): bool => $v['count']['status'] === 'approved'
    && $line($v, $ids['CUP'])['movementId'] !== null && $line($v, $ids['CUP'])['movedSince'] === 1);
// 10 counted as 8, then 3 sold: 5. The sale is not undone and PEN, not counted, stays.
$balances(['BEANS' => '9.75', 'CUP' => '5', 'PEN' => '10']);
$t->check('the adjustment tells why', $a, 'GET', $base . '/stock/items/' . $ids['CUP'] . '/movements', null, 200, static fn(array $v): bool =>
    $v['movements'][0]['kind'] === 'adjustment' && $v['movements'][0]['reason'] === 'count' && $v['movements'][0]['quantity'] === '-2'
    && str_contains($v['movements'][0]['note'], 'Broken on the shelf'));
$do($partial, 'approve', ['reason' => 'Again'], 409, $error('stock_count_closed'));
$do($partial, 'cancel', [], 409, $error('stock_count_closed'));
$do($partial, 'reopen', [], 409, $error('stock_count_closed'));

// A whole, blind count with a second round.
$whole = $start(['whole' => true, 'blind' => true, 'twice' => true])['count']['id'];
$enter($whole, $ids['BEANS'], '9.75', 200, static fn(array $v): bool => $line($v, $ids['BEANS'])['expected'] === null && $line($v, $ids['BEANS'])['difference'] === null);
$enter($whole, $ids['CUP'], '4');
$do($whole, 'finish', [], 200, static fn(array $v): bool => $v['count']['round'] === 2 && $v['count']['status'] === 'open'
    && $line($v, $ids['CUP'])['countAgain'] === true && $line($v, $ids['BEANS'])['countAgain'] === false && $line($v, $ids['CUP'])['expected'] === null);
$do($whole, 'finish', [], 409, $error('stock_second_count_missing'));
$enter($whole, $ids['BEANS'], '1', 409, $error('stock_second_count_only'));
$enter($whole, $ids['CUP'], '6');
$do($whole, 'finish', [], 200, static fn(array $v): bool => $v['count']['status'] === 'review' && $line($v, $ids['CUP'])['firstCount'] === '4'
    && $line($v, $ids['CUP'])['difference'] === '1' && $v['missing'][0]['sku'] === 'PEN');
$do($whole, 'approve', ['reason' => 'Year end'], 409, $error('stock_count_incomplete'));
$balances(['BEANS' => '9.75', 'CUP' => '5', 'PEN' => '10']);
$do($whole, 'approve', ['reason' => 'Year end', 'acceptMissing' => true]);
$balances(['BEANS' => '9.75', 'CUP' => '6', 'PEN' => '10']);

// All or nothing: one adjustment that would leave a negative balance stops them all.
$third = $start([])['count']['id'];
$enter($third, $ids['BEANS'], '10');
$enter($third, $ids['CUP'], '1');
$move($ids['CUP'], 'out', '4', 'sale');
$do($third, 'finish');
$do($third, 'approve', ['reason' => 'Loss'], 409, $error('stock_would_be_negative'));
$balances(['BEANS' => '9.75', 'CUP' => '2', 'PEN' => '10']);
$do($third, 'reopen', [], 200, static fn(array $v): bool => $v['count']['status'] === 'open');
$enter($third, $ids['CUP'], '2');
$do($third, 'finish');
$approve = ['user' => $a, 'method' => 'POST', 'path' => $base . '/stock/counts/' . $third . '/approve', 'data' => ['reason' => 'Loss']];
$codes = array_column($t->parallel($approve, $approve), 'code');
$t->record('two approvals at once adjust at most once', count(array_filter($codes, static fn(int $code): bool => $code === 200)) <= 1, json_encode($codes));
if (!in_array(200, $codes, true)) {
    $do($third, 'approve', ['reason' => 'Loss']);
}
$balances(['BEANS' => '10', 'CUP' => '2', 'PEN' => '10']);
$t->record('counts create no journal', $t->check('journals after', $a, 'GET', $base . '/journals', null, 200) === $journals, 'same journals');

// Roles and other workspaces.
$fourth = $start([])['count']['id'];
$outside = static function (string $user, string $where, int $count) use ($t, $error, $ids): void {
    $code = $user === 'lfmaintestB' ? 'space_not_found' : 'stock_count_not_found';
    foreach ([['GET', '', null], ['PUT', '/items/' . $ids['CUP'], ['quantity' => '1']], ['POST', '/finish', []], ['POST', '/reopen', []],
        ['POST', '/approve', ['reason' => 'x']], ['POST', '/cancel', []]] as [$method, $path, $data]) {
        $t->check('outside: ' . $method . ' ' . preg_replace('/\d+/', 'N', $path), $user, $method, $where . '/stock/counts/' . $count . $path, $data, 404, $error($code));
    }
};
$outside($a, $other, $fourth);
$outside($b, $base, $fourth);
$t->check('an outsider lists nothing', $b, 'GET', $base . '/stock/counts', null, 404, $error('space_not_found'));
$t->check('add an operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 201);
$enter($fourth, $ids['CUP'], '1', 200, null, $b);
$do($fourth, 'finish', [], 200, null, $b);
foreach (['approve', 'reopen', 'cancel'] as $action) {
    $do($fourth, $action, ['reason' => 'Mine'], 403, $error('permission_denied'), $b);
}
$do($fourth, 'cancel', [], 200, static fn(array $v): bool => $v['count']['status'] === 'cancelled');
$balances(['BEANS' => '10', 'CUP' => '2', 'PEN' => '10']);
$t->check('make it a viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('a viewer reads the counts', $b, 'GET', $base . '/stock/counts', null, 200, static fn(array $v): bool => count($v['counts']) === 4);
$start([], 403, $error('permission_denied'), $b);
$enter($fourth, $ids['CUP'], '1', 403, $error('permission_denied'), $b);
$do($fourth, 'finish', [], 403, $error('permission_denied'), $b);
$t->finish();
