<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Moving weighted average. The amounts are the hand-calculated example of docs/STOCK.md.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = strtoupper(bin2hex(random_bytes(4)));
$error = static fn(string $code): callable => static fn(array $v): bool => $v === ['error' => $code];
$setup = static function (string $label) use ($t, $a, $tag): array {
    $base = '/spaces/' . (int)$t->check('create space ' . $label, $a, 'POST', '/spaces',
        ['name' => 'Value ' . $label . ' ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
    $t->check('turn stock on', $a, 'PUT', $base . '/modules/librefinance_stock', ['enabled' => true], 200);
    $accounts = [];
    foreach (['inventoryAccountId' => 'asset', 'purchasesAccountId' => 'expense', 'costAccountId' => 'expense',
        'adjustmentsAccountId' => 'expense', 'openingAccountId' => 'equity'] as $field => $class) {
        $accounts[$field] = (int)$t->check('account ' . $field, $a, 'POST', $base . '/accounts',
            ['code' => '9' . count($accounts) . '01', 'name' => 'Stock ' . $field, 'class' => $class], 201)['id'];
    }
    return [$base, $accounts];
};
[$base, $accounts] = $setup('one');
[$other, $otherAccounts] = $setup('two');
$item = static function (string $sku) use ($t, $a, $base): int {
    $id = (int)$t->check('create ' . $sku, $a, 'POST', $base . '/items', ['sku' => $sku, 'name' => $sku, 'kind' => 'product', 'unitPriceMinor' => 100], 201)['id'];
    $t->check('track ' . $sku, $a, 'PUT', $base . '/stock/items/' . $id, ['decimals' => 0], 200);
    return $id;
};
$n = 0;
$move = static function (int $id, string $kind, string $quantity, string $reason, array $more = [], int $status = 201, ?callable $check = null) use ($t, $a, $base, $tag, &$n): array {
    return $t->check($kind . ' ' . $quantity . ' ' . $reason . ' -> ' . $status, $a, 'POST', $base . '/stock/items/' . $id . '/movements',
        ['kind' => $kind, 'quantity' => $quantity, 'date' => '2026-12-01', 'reason' => $reason, 'requestKey' => 'test:' . $tag . ':' . ++$n, ...$more], $status, $check);
};
$correct = static function (int $movement, int $status = 201, ?callable $check = null) use ($t, $a, $base, $tag, &$n): array {
    return $t->check('correct a movement -> ' . $status, $a, 'POST', $base . '/stock/movements/' . $movement . '/correct',
        ['date' => '2026-12-02', 'note' => 'Wrong', 'requestKey' => 'test:' . $tag . ':' . ++$n], $status, $check);
};
$balances = static function () use ($t, $a, $base, $accounts): array {
    $all = [];
    foreach ($t->check('accounts', $a, 'GET', $base . '/accounts', null, 200)['accounts'] as $account) {
        $all[(int)$account['id']] = (int)($account['balance_minor'] ?? 0);
    }
    return array_map(static fn(int $id): int => $all[$id], $accounts);
};
$report = static fn(string $user = 'lfmaintestA', int $status = 200, ?callable $check = null, ?string $where = null): array =>
    $t->check('stock value report -> ' . $status, $user, 'GET', ($where ?? $base) . '/stock/value?from=2026-12-01&to=2026-12-31', null, $status, $check);
// After every step the value of the product is the expected one and the whole stock equals its account.
$worth = static function (string $sku, ?int $value) use ($t, $report): void {
    $v = $report();
    $t->record($sku . ' is worth ' . json_encode($value), (array_column($v['products'], 'valueMinor', 'sku')[$sku] ?? null) === $value, json_encode($v['products']));
    $t->record('the stock equals its account', $v['totalMinor'] === $v['ledgerMinor'] && $v['differenceMinor'] === 0, $v['totalMinor'] . ' / ' . $v['ledgerMinor']);
};

// Stock that existed before the value was turned on.
$old = $item('OLD');
$move($old, 'opening', '4', 'opening');
$t->check('off at first', $a, 'GET', $base . '/stock/value/settings', null, 200, static fn(array $v): bool => array_filter($v) === [] && count($v) === 5);
$report('lfmaintestA', 409, $error('stock_value_off'));
$move($old, 'in', '1', 'purchase', ['costMinor' => 100], 409, $error('stock_value_off'));
$save = static fn(array $data, int $status = 200, ?callable $check = null, string $user = 'lfmaintestA', ?string $where = null): array =>
    $t->check('save the accounts -> ' . $status, $user, 'PUT', ($where ?? $base) . '/stock/value/settings', $data, $status, $check);
$save([...$accounts, 'costAccountId' => 0], 422, $error('stock_value_account'));
$save([...$accounts, 'costAccountId' => $accounts['purchasesAccountId']], 422, $error('stock_value_account'));
$save([...$accounts, 'inventoryAccountId' => $accounts['costAccountId'], 'costAccountId' => $accounts['inventoryAccountId']], 422, $error('stock_value_account'));
$save($otherAccounts, 422, $error('stock_value_account'));
$t->check('allow negative balances', $a, 'PUT', $base . '/stock/settings', ['allowNegative' => true], 200);
$save($accounts, 409, $error('stock_value_needs_no_negative'));
$t->check('refuse them', $a, 'PUT', $base . '/stock/settings', ['allowNegative' => false], 200);
$save($accounts, 200, static fn(array $v): bool => $v === $accounts);
$t->check('no negative balances with the value on', $a, 'PUT', $base . '/stock/settings', ['allowNegative' => true], 409, $error('stock_value_needs_no_negative'));
$t->record('nothing was posted yet', array_filter($balances()) === [], 'zero');
$move($old, 'out', '1', 'sale', [], 409, $error('stock_value_missing'));
$t->check('the refused movement left nothing', $a, 'GET', $base . '/stock?search=OLD', null, 200, static fn(array $v): bool => $v['products'][0]['balance'] === '4' && $v['valued'] === true);
$value = static fn(int $id, array $data, int $status = 200, ?callable $check = null, string $user = 'lfmaintestA', ?string $where = null): array =>
    $t->check('set a value -> ' . $status, $user, 'PUT', ($where ?? $base) . '/stock/items/' . $id . '/value',
        ['date' => '2026-12-01', 'note' => 'Last purchase', 'currentMinor' => 0, ...$data], $status, $check);
$value($old, ['valueMinor' => -1], 422, $error('invalid_amount'));
$value($old, ['valueMinor' => 4000, 'note' => ' '], 422, $error('invalid_stock_reason'));
$value($old, ['valueMinor' => 4000, 'date' => '2999-01-01'], 422, $error('invalid_stock_date'));
$value($old, ['valueMinor' => 4000]);
$value($old, ['valueMinor' => 5000], 409, $error('concurrent_change'));
$worth('OLD', 4000);
$save($accounts, 409, $error('stock_value_in_use'));
$value($old, ['valueMinor' => 4400, 'currentMinor' => 4000]);
$t->record('the first value is opening, the next an adjustment', $balances() === ['inventoryAccountId' => 4400, 'purchasesAccountId' => 0,
    'costAccountId' => 0, 'adjustmentsAccountId' => -400, 'openingAccountId' => -4000], json_encode($balances()));
$out = $move($old, 'out', '4', 'use');
$worth('OLD', null);

// The example: two purchases at different prices, freight, sale, returns, loss, a late correction and zero stock.
$cup = $item('CUP');
$zero = $balances();
$delta = static function (array $expected) use ($t, $balances, $zero): void {
    $now = $balances();
    $got = array_map(static fn(string $key): int => $now[$key] - $zero[$key], array_keys($zero));
    $t->record('accounts ' . json_encode($expected), $got === $expected, json_encode($got));
};
$move($cup, 'in', '10', 'purchase', [], 422, $error('stock_cost_required'));
$move($cup, 'in', '10', 'purchase', ['costMinor' => -1], 422, $error('invalid_amount'));
$move($cup, 'out', '1', 'sale', [], 409, $error('stock_would_be_negative'));
$move($cup, 'in', '1', 'customer_return', [], 409, $error('stock_cost_unknown'));
$first = $move($cup, 'in', '10', 'purchase', ['costMinor' => 10000]);           // 10 units, 100.00
$worth('CUP', 10000);
$second = $move($cup, 'in', '10', 'purchase', ['costMinor' => 13000]);          // 120.00 and 10.00 of freight: 20 units, 230.00
$delta([23000, -23000, 0, 0, 0]);
$move($cup, 'out', '4', 'sale', ['costMinor' => 1, 'saleMinor' => 8000], 422, $error('stock_cost_not_accepted'));
$sale = $move($cup, 'out', '4', 'sale', ['saleMinor' => 8000]);                 // 4 x 11.50 = 46.00: 16 units, 184.00
$worth('CUP', 18400);
$delta([18400, -23000, 4600, 0, 0]);
$move($cup, 'in', '1', 'customer_return', ['saleMinor' => 2000]);               // 11.50 back: 17 units, 195.50
$worth('CUP', 19550);
$move($cup, 'adjustment', '-1', 'loss');                                        // 11.50 lost: 16 units, 184.00
$move($cup, 'out', '1', 'supplier_return');                                     // 11.50: 15 units, 172.50
$delta([17250, -21850, 3450, 1150, 0]);
$move($cup, 'in', '5', 'other', ['costMinor' => 0, 'note' => 'Free sample']);   // 20 units, 172.50, 8.625 each
$move($cup, 'out', '1', 'sale', ['saleMinor' => 2000]);                         // 8.625 rounded to 8.63: 19 units, 163.87
$worth('CUP', 16387);
$journals = $t->check('journals before the correction', $a, 'GET', $base . '/journals', null, 200)['journals'];
$correct($second['movement']['id']);                                            // 10 x 163.87 / 19 = 86.25 leaves, 130.00 goes back
$worth('CUP', 7762);
$delta([7762, -8850, 4313, 1150 - 4375 + 0, 0]);
$after = $t->check('journals after the correction', $a, 'GET', $base . '/journals', null, 200)['journals'];
$t->record('nothing posted was changed', array_slice($after, 1) === $journals && count($after) === count($journals) + 1, count($after) . ' journals');
$correct($sale['movement']['id']);                                              // the sale returns at its own 46.00: 13 units, 123.62
$worth('CUP', 12362);
$move($cup, 'out', '13', 'sale', ['saleMinor' => 20000]);                       // the last units take everything
$worth('CUP', null);
$delta([0, -8850, 12075, -3225, 0]);
$move($cup, 'adjustment', '2', 'found');                                        // the last cost: 2 x 123.62 / 13 = 19.02
$worth('CUP', 1902);
$report('lfmaintestA', 200, static function (array $v): bool {
    foreach ($v['margins'] as $row) {
        if ($row['sku'] === 'CUP') {
            // Sold 13 and 1, less 1 returned: 200.00 + 20.00 - 20.00 against 123.62 + 8.63 - 11.50.
            return $row['quantity'] === '13' && $row['saleMinor'] === 20000 && $row['costMinor'] === 12075 && $row['marginMinor'] === 7925;
        }
    }
    return false;
});
$move($cup, 'out', '1', 'sale');
$report('lfmaintestA', 200, static fn(array $v): bool => array_column($v['margins'], 'marginMinor', 'sku')['CUP'] === null
    && array_column($v['margins'], 'unpriced', 'sku')['CUP'] === 1);

// The ledger side is undone only through the stock.
$journal = $t->check('the newest journal', $a, 'GET', $base . '/journals', null, 200)['journals'][0];
$t->check('a stock journal is not reversed alone', $a, 'POST', $base . '/journals/' . $journal['id'] . '/reverse', [], 409, $error('journal_claimed'));

// A closed period refuses the whole movement; another day records it.
$year = $t->check('define a fiscal year', $a, 'POST', $base . '/fiscal-years',
    ['key' => 'fy-stock', 'label' => 'Stock 2026', 'startsOn' => '2026-11-01', 'endsOn' => '2026-12-31'], 201)['year'];
foreach ([['nov', '2026-11-01', '2026-11-30'], ['dec', '2026-12-01', '2026-12-31']] as [$key, $starts, $ends]) {
    $year = $t->check('define ' . $key, $a, 'POST', $base . '/fiscal-years/' . $year['id'] . '/periods',
        ['key' => 'fy-stock-' . $key, 'label' => $key, 'startsOn' => $starts, 'endsOn' => $ends, 'expectedRevision' => $year['revision']], 201)['year'];
}
$year = $t->check('prepare the year', $a, 'POST', $base . '/fiscal-years/' . $year['id'] . '/prepare', ['expectedRevision' => $year['revision']], 200)['year'];
$november = array_values(array_filter($year['periods'], static fn(array $p): bool => $p['startsOn'] === '2026-11-01'))[0];
$t->check('close November', $a, 'POST', $base . '/fiscal-periods/' . $november['id'] . '/close',
    ['expectedRevision' => $november['revision'], 'reason' => 'Synthetic close'], 200);
$move($cup, 'in', '1', 'purchase', ['costMinor' => 500, 'date' => '2026-11-15'], 409, $error('fiscal_period_closed'));
$t->check('nothing moved', $a, 'GET', $base . '/stock?search=CUP', null, 200, static fn(array $v): bool => $v['products'][0]['balance'] === '1');
$move($cup, 'in', '1', 'purchase', ['costMinor' => 500, 'note' => 'Received on 15 November']);

// Movements at the same time, of one product and of two.
$pen = $item('PEN');
$move($pen, 'in', '100', 'purchase', ['costMinor' => 3333]);
$sell = static fn(int $id, string $key): array => ['user' => $a, 'method' => 'POST', 'path' => $base . '/stock/items/' . $id . '/movements',
    'data' => ['kind' => 'out', 'quantity' => '1', 'date' => '2026-12-03', 'reason' => 'sale', 'requestKey' => 'test:' . $tag . ':' . $key]];
$codes = [...array_column($t->parallel($sell($pen, 'p1'), $sell($pen, 'p2')), 'code'), ...array_column($t->parallel($sell($pen, 'p3'), $sell($cup, 'p4')), 'code')];
$v = $report();
$t->record('the stock equals its account after simultaneous sales', $v['differenceMinor'] === 0, json_encode($codes));

// A count posts the cost of its differences.
$count = $t->check('start a count', $a, 'POST', $base . '/stock/counts', ['name' => 'Pens'], 201)['count']['id'];
$t->check('count the pens', $a, 'PUT', $base . '/stock/counts/' . $count . '/items/' . $pen, ['quantity' => '50'], 200);
$t->check('finish it', $a, 'POST', $base . '/stock/counts/' . $count . '/finish', [], 200);
$t->check('approve it', $a, 'POST', $base . '/stock/counts/' . $count . '/approve', ['reason' => 'Lost'], 200);
$v = $report();
$t->record('the stock equals its account after a count', $v['differenceMinor'] === 0 && array_column($v['products'], 'quantity', 'sku')['PEN'] === '50', json_encode($v['products']));

// Something else posted to the account is shown, never hidden.
$t->check('a manual journal on the stock account', $a, 'POST', $base . '/journals', ['debitAccountId' => $accounts['inventoryAccountId'],
    'creditAccountId' => $accounts['openingAccountId'], 'amountMinor' => 700, 'date' => '2026-12-04', 'memo' => 'Manual', 'externalKey' => 'manual-stock-' . $tag], 201);
$report('lfmaintestA', 200, static fn(array $r): bool => $r['differenceMinor'] === 700);

// Access.
foreach ([['GET', '/stock/value?from=2026-12-01&to=2026-12-31', null], ['GET', '/stock/value/settings', null], ['PUT', '/stock/value/settings', $accounts],
    ['PUT', '/stock/items/' . $cup . '/value', ['valueMinor' => 1]]] as [$method, $path, $data]) {
    $t->check('outsider: ' . $method . ' ' . preg_replace('/\d+/', 'N', $path), $b, $method, $base . $path, $data, 404, $error('space_not_found'));
}
$save($otherAccounts, 200, null, $a, $other);
$value($cup, ['valueMinor' => 1], 404, $error('stock_product_not_found'), $a, $other);
$report($a, 200, static fn(array $r): bool => $r['products'] === [] && $r['totalMinor'] === 0, $other);
$t->check('add an operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$save($accounts, 403, $error('permission_denied'), $b);
$value($cup, ['valueMinor' => 1], 403, $error('permission_denied'), $b);
$report($b);
$t->finish();
