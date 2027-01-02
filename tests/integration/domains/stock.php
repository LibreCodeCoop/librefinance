<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Stock control: off until turned on, exact balances, movements that are only added, and no ledger effect.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = strtoupper(bin2hex(random_bytes(4)));
$day = '2026-12-01';
$error = static fn(string $code): callable => static fn(array $v): bool => $v === ['error' => $code];
$space = static fn(string $label): string => '/spaces/' . (int)$t->check('create space ' . $label, $a, 'POST', '/spaces',
    ['name' => 'Stock ' . $label . ' ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$item = static fn(string $base, string $sku, array $more = [], int $status = 201, ?callable $check = null): array =>
    $t->check('create item ' . $sku . ' -> ' . $status, $a, 'POST', $base . '/items', ['sku' => $sku, 'name' => 'Product ' . $sku,
        'kind' => 'product', 'unitPriceMinor' => 1000, ...$more], $status, $check);
$base = $space('one');
$other = $space('two');

// The barcode belongs to the catalog and works without the module.
$rice = (int)$item($base, 'RICE', ['barcode' => '0078900012345', 'unitLabel' => 'kg'], 201, static fn(array $v): bool => $v['barcode'] === '0078900012345')['id'];
$cup = (int)$item($base, 'CUP', [], 201, static fn(array $v): bool => $v['barcode'] === null)['id'];
$repair = (int)$item($base, 'REPAIR', ['kind' => 'service'])['id'];
$item($base, 'CUP2');
$item($base, 'COPY', ['barcode' => '0078900012345'], 409, $error('barcode_conflict'));
$item($base, 'RICE', ['barcode' => '1'], 409, $error('sku_conflict'));
$item($base, 'BAD', ['barcode' => 'with space'], 422, $error('invalid_barcode'));
$item($base, 'BAD', ['barcode' => 78900012345], 422, $error('invalid_barcode'));
$foreign = (int)$item($other, 'RICE', ['barcode' => '0078900012345'])['id'];
$t->check('an item is found by its barcode, zeros included', $a, 'GET', $base . '/items?search=0078900012345', null, 200,
    static fn(array $v): bool => array_column($v['items'], 'id') === [$rice]);
$t->check('and not without its zeros', $a, 'GET', $base . '/items?search=78900012345', null, 200, static fn(array $v): bool => $v['items'] === []);
$edit = ['sku' => 'RICE', 'name' => 'Rice', 'kind' => 'product', 'unitPriceMinor' => 1000];
$t->check('an edit that does not mention the barcode keeps it', $a, 'PUT', $base . '/items/' . $rice, $edit, 200,
    static fn(array $v): bool => $v['barcode'] === '0078900012345' && $v['unit_label'] === 'kg');
$t->check('null clears it', $a, 'PUT', $base . '/items/' . $rice, [...$edit, 'barcode' => null], 200, static fn(array $v): bool => $v['barcode'] === null);
$t->check('and it can be set again', $a, 'PUT', $base . '/items/' . $rice, [...$edit, 'barcode' => '0078900012345'], 200);

// Off until a manager turns it on.
$module = static fn(string $where, string $user, bool $enabled, int $status = 200): array =>
    $t->check('turn stock ' . ($enabled ? 'on' : 'off') . ' -> ' . $status, $user, 'PUT', $where . '/modules/librefinance_stock', ['enabled' => $enabled], $status);
$t->check('the module starts off', $a, 'GET', $base . '/modules', null, 200, static fn(array $v): bool =>
    array_column($v['modules'], 'enabled', 'id')['librefinance_stock'] === false
    && array_column($v['modules'], 'enabled', 'id')['librefinance_banking'] === true);
$t->check('no stock data while off', $a, 'GET', $base . '/stock', null, 403, $error('module_disabled'));
$module($base, $a, true);
$module($other, $a, true);
$t->check('nothing is tracked by itself', $a, 'GET', $base . '/stock', null, 200,
    static fn(array $v): bool => $v === ['allowNegative' => false, 'valued' => false, 'products' => [], 'nextAfterId' => null]);

$track = static fn(int $id, array $data, int $status = 200, ?callable $check = null, string $user = 'lfmaintestA'): array =>
    $t->check('track ' . json_encode($data) . ' -> ' . $status, $user, 'PUT', $base . '/stock/items/' . $id, $data, $status, $check);
$track($repair, [], 422, $error('stock_product_only'));
$track($foreign, [], 404, $error('item_not_found'));
$track($rice, ['decimals' => 4], 422, $error('invalid_stock_decimals'));
$track($cup, ['minimum' => '1.5'], 422, $error('stock_quantity_too_precise'));
$track($rice, ['decimals' => 3, 'minimum' => '2.5'], 200, static fn(array $v): bool => $v['balance'] === '0' && $v['minimum'] === '2.5' && $v['belowMinimum'] === true && $v['unit'] === 'kg');
$track($cup, ['minimum' => '10']);

$n = 0;
$move = static function (int $id, string $kind, string $quantity, string $reason, int $status = 201, ?callable $check = null, array $more = [],
    string $user = 'lfmaintestA') use ($t, $base, $day, $tag, &$n): array {
    return $t->check($kind . ' ' . $quantity . ' -> ' . $status, $user, 'POST', $base . '/stock/items/' . $id . '/movements',
        ['kind' => $kind, 'quantity' => $quantity, 'date' => $day, 'reason' => $reason, 'requestKey' => 'test:' . $tag . ':' . ++$n, ...$more], $status, $check);
};
$balance = static fn(string $expected): callable => static fn(array $v): bool => $v['product']['balance'] === $expected && $v['replayed'] === false;
$journals = $t->check('journals before', $a, 'GET', $base . '/journals', null, 200);
$move($rice, 'opening', '10.250', 'opening', 201, $balance('10.25'));
$move($rice, 'opening', '1', 'opening', 409, $error('stock_already_open'));
$in = $move($rice, 'in', '0.1', 'purchase', 201, $balance('10.35'));
$move($rice, 'in', '0.2', 'purchase', 201, $balance('10.55'));
$out = $move($rice, 'out', '3.055', 'sale', 201, static fn(array $v): bool => $v['product']['balance'] === '7.495' && $v['movement']['quantity'] === '-3.055');
$move($rice, 'adjustment', '-0.495', 'loss', 201, $balance('7'));
$move($cup, 'in', '3', 'other', 422, $error('invalid_stock_reason'));
$move($cup, 'in', '3', 'other', 201, $balance('3'), ['note' => 'Gift from a supplier']);
$t->check('only the products below their minimum', $a, 'GET', $base . '/stock?belowMinimum=1', null, 200,
    static fn(array $v): bool => array_column($v['products'], 'balance', 'sku') === ['CUP' => '3']);
$t->check('stock is found by barcode', $a, 'GET', $base . '/stock?search=0078900012345', null, 200,
    static fn(array $v): bool => array_column($v['products'], 'itemId') === [$rice]);

// Exact and valid only.
foreach ([['in', '1.5', 'purchase', 'stock_quantity_too_precise'], ['in', '0', 'purchase', 'invalid_stock_quantity'], ['in', '-1', 'purchase', 'invalid_stock_quantity'],
    ['in', '1,5', 'purchase', 'invalid_stock_quantity'], ['in', '1', 'sale', 'invalid_stock_reason'], ['gift', '1', 'other', 'invalid_stock_kind']] as [$kind, $quantity, $reason, $code]) {
    $move($cup, $kind, $quantity, $reason, 422, $error($code));
}
$move($cup, 'in', '1', 'purchase', 422, $error('invalid_stock_date'), ['date' => '2999-01-01']);
$move($cup, 'in', '1', 'purchase', 422, $error('invalid_stock_date'), ['date' => '2026-02-30']);
$move($repair, 'in', '1', 'purchase', 409, $error('stock_not_tracked'));
$track($rice, ['decimals' => 1], 409, $error('stock_decimals_in_use'));

// Retry, reuse and correction.
$same = ['requestKey' => 'test:' . $tag . ':retry'];
$first = $move($cup, 'in', '2', 'purchase', 201, $balance('5'), $same);
$move($cup, 'in', '2', 'purchase', 201, static fn(array $v): bool => $v['replayed'] === true && $v['product']['balance'] === '5'
    && $v['movement']['id'] === $first['movement']['id'], $same);
$move($cup, 'in', '3', 'purchase', 409, $error('idempotency_conflict'), $same);
$correct = static function (int $id, int $status, ?callable $check = null, array $more = [], string $user = 'lfmaintestA', ?string $where = null) use ($t, $base, $day, $tag, &$n): array {
    return $t->check('correct -> ' . $status, $user, 'POST', ($where ?? $base) . '/stock/movements/' . $id . '/correct',
        ['date' => $day, 'note' => 'Typed twice', 'requestKey' => 'test:' . $tag . ':' . ++$n, ...$more], $status, $check);
};
$correct($in['movement']['id'], 422, $error('invalid_stock_reason'), ['note' => ' ']);
$correct($in['movement']['id'], 422, $error('invalid_stock_date'), ['date' => '2026-11-30']);
$fix = $correct($in['movement']['id'], 201, static fn(array $v): bool => $v['movement']['quantity'] === '-0.1' && $v['product']['balance'] === '6.9'
    && $v['movement']['correctsId'] === $in['movement']['id']);
$correct($in['movement']['id'], 409, $error('stock_movement_corrected'));
$correct($fix['movement']['id'], 409, $error('stock_movement_is_correction'));
$history = $t->check('both stay in the history', $a, 'GET', $base . '/stock/items/' . $rice . '/movements', null, 200,
    static fn(array $v): bool => array_column($v['movements'], 'correctedById', 'id')[$in['movement']['id']] === $fix['movement']['id']);
$thousandths = static function (string $text): int {
    [$whole, $fraction] = [...explode('.', ltrim($text, '-'), 2), ''];
    return (str_starts_with($text, '-') ? -1 : 1) * ((int)$whole * 1000 + (int)str_pad($fraction, 3, '0'));
};
$t->record('the balance is the sum of the movements',
    array_sum(array_map($thousandths, array_column($history['movements'], 'quantity'))) === $thousandths($history['product']['balance']), $history['product']['balance']);
foreach (['PUT', 'DELETE'] as $method) {
    $answer = $t->request($a, $method, $base . '/stock/movements/' . $in['movement']['id'], []);
    $t->record('a movement has no ' . $method, in_array($answer['code'], [404, 405], true), 'HTTP ' . $answer['code']);
}

// Negative balances: refused, or recorded and shown.
$move($cup, 'out', '6', 'sale', 409, $error('stock_would_be_negative'));
$t->check('allow negative balances', $a, 'PUT', $base . '/stock/settings', ['allowNegative' => true], 200, static fn(array $v): bool => $v['allowNegative'] === true);
$move($cup, 'out', '6', 'sale', 201, $balance('-1'));
$t->check('refuse them again', $a, 'PUT', $base . '/stock/settings', ['allowNegative' => false], 200);
$move($cup, 'in', '1', 'purchase', 201, $balance('0'));

// Two people take the last units at the same time: one gets them.
$move($cup, 'in', '5', 'purchase', 201, $balance('5'));
$t->check('add an operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$take = static fn(string $user, string $key): array => ['user' => $user, 'method' => 'POST', 'path' => $base . '/stock/items/' . $cup . '/movements',
    'data' => ['kind' => 'out', 'quantity' => '4', 'date' => $day, 'reason' => 'sale', 'requestKey' => 'test:' . $tag . ':' . $key]];
$answers = $t->parallel($take($a, 'race-a'), $take($b, 'race-b'));
$made = count(array_filter($answers, static fn(array $r): bool => $r['code'] === 201));
$t->record('never both', $made <= 1, json_encode(array_column($answers, 'code')));
$t->check('the balance follows what was recorded', $a, 'GET', $base . '/stock?search=CUP', null, 200,
    static fn(array $v): bool => array_column($v['products'], 'balance', 'sku')['CUP'] === ($made === 1 ? '1' : '5'));
$before = $thousandths($t->check('balance before a double click', $a, 'GET', $base . '/stock?search=CUP', null, 200)['products'][0]['balance']);
$t->check('make room for it', $a, 'POST', $base . '/stock/items/' . $cup . '/movements',
    ['kind' => 'in', 'quantity' => '20', 'date' => $day, 'reason' => 'purchase', 'requestKey' => 'test:' . $tag . ':room'], 201);
$t->parallel($take($a, 'double-click'), $take($a, 'double-click'));
$t->check('a repeat finishes it', $a, 'POST', $base . '/stock/items/' . $cup . '/movements', $take($a, 'double-click')['data'], 201);
$t->check('one key takes the units once', $a, 'GET', $base . '/stock?search=CUP', null, 200,
    static fn(array $v): bool => $thousandths($v['products'][0]['balance']) === $before + 20000 - 4000);

// Roles.
$move($rice, 'in', '1', 'purchase', 201, null, [], $b);
$move($rice, 'adjustment', '1', 'count', 403, $error('permission_denied'), [], $b);
$correct($first['movement']['id'], 201, null, [], $b);
$correct($history['movements'][1]['id'], 403, $error('permission_denied'), [], $b);
$t->check('an operator does not change the settings', $b, 'PUT', $base . '/stock/settings', ['allowNegative' => true], 403, $error('permission_denied'));
$track($rice, [], 403, $error('permission_denied'), $b);
$t->check('make it a viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('a viewer reads', $b, 'GET', $base . '/stock', null, 200);
$move($rice, 'in', '1', 'purchase', 403, $error('permission_denied'), [], $b);
$correct($out['movement']['id'], 403, $error('permission_denied'), [], $b);

// Workspaces do not see each other, even for the same person.
$t->check('no movements of a product through another workspace', $a, 'GET', $other . '/stock/items/' . $rice . '/movements', null, 404, $error('stock_product_not_found'));
$t->check('no movement of a product through another workspace', $a, 'POST', $other . '/stock/items/' . $rice . '/movements',
    ['kind' => 'in', 'quantity' => '1', 'date' => $day, 'reason' => 'purchase', 'requestKey' => 'test:' . $tag . ':x-space'], 409, $error('stock_not_tracked'));
$correct($out['movement']['id'], 404, $error('stock_movement_not_found'), [], $a, $other);
foreach ([['GET', '/stock', null], ['PUT', '/stock/settings', ['allowNegative' => true]], ['PUT', '/stock/items/' . $foreign, []],
    ['GET', '/stock/items/' . $foreign . '/movements', null], ['POST', '/stock/items/' . $foreign . '/movements', []], ['POST', '/stock/movements/1/correct', []]] as [$method, $path, $data]) {
    $t->check('outsider: ' . $method . ' ' . preg_replace('/\d+/', 'N', $path), $b, $method, $other . $path, $data, 404, $error('space_not_found'));
}

// The catalog and the module keep each other honest.
$t->check('a tracked product does not become a service', $a, 'PUT', $base . '/items/' . $rice, [...$edit, 'kind' => 'service'], 409, $error('item_tracks_stock'));
$track($rice, ['tracked' => false, 'decimals' => 3], 200, static fn(array $v): bool => $v['tracked'] === false);
$move($rice, 'in', '1', 'purchase', 409, $error('stock_not_tracked'));
$t->check('its history stays', $a, 'GET', $base . '/stock/items/' . $rice . '/movements', null, 200, static fn(array $v): bool => count($v['movements']) === 7);
$t->check('and it leaves the list', $a, 'GET', $base . '/stock', null, 200, static fn(array $v): bool => array_column($v['products'], 'sku') === ['CUP']);
$t->record('stock created no journal', $t->check('journals after', $a, 'GET', $base . '/journals', null, 200) === $journals, 'same journals');
$module($base, $a, false);
$t->check('turning it off hides everything', $a, 'GET', $base . '/stock', null, 403, $error('module_disabled'));
$module($base, $a, true);
$t->check('and keeps the data', $a, 'GET', $base . '/stock', null, 200, static fn(array $v): bool => count($v['products']) === 1);
$t->finish();
