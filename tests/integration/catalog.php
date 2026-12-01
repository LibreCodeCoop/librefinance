<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/lib/base.php';
require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$token = bin2hex(random_bytes(8));
$space = $t->check('create catalog test space', $a, 'POST', '/spaces',
    ['name' => 'Catalog synthetic ' . $token, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$id = (int)$space['id'];
$base = '/spaces/' . $id;

$t->check('catalog empty contacts', $a, 'GET', $base . '/contacts', null, 200,
    static fn(array $v): bool => ($v['contacts'] ?? null) === []);
$t->check('catalog empty items', $a, 'GET', $base . '/items', null, 200,
    static fn(array $v): bool => ($v['items'] ?? null) === []);
foreach (['contacts', 'items'] as $resource) {
    $t->check('B denied catalog ' . $resource, $b, 'GET', $base . '/' . $resource, null, 404,
        static fn(array $v): bool => ($v['error'] ?? null) === 'space_not_found');
}
$contact = $t->check('create customer', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic client', 'kind' => 'customer',
     'email' => 'customer@example.invalid', 'taxId' => '00.000.000/0000-00'],
    201, static fn(array $v): bool => is_int($v['id'] ?? null) && ($v['kind'] ?? null) === 'customer');
$cid = (int)$contact['id'];
$t->check('customer visible in scoped list', $a, 'GET', $base . '/contacts', null, 200,
    static fn(array $v): bool => count($v['contacts'] ?? []) === 1
        && ($v['contacts'][0]['email'] ?? null) === 'customer@example.invalid');
$t->check('invalid email rejected', $a, 'POST', $base . '/contacts',
    ['name' => 'Bad contact', 'kind' => 'vendor', 'email' => 'not-an-email'], 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_email');
$t->check('update customer without deleting data', $a, 'PUT', $base . '/contacts/' . $cid,
    ['name' => 'Synthetic client updated', 'kind' => 'both',
     'email' => 'client@example.invalid', 'taxId' => '00.000.000/0000-00', 'active' => true], 200,
    static fn(array $v): bool => ($v['name'] ?? null) === 'Synthetic client updated'
        && ($v['tax_id'] ?? null) === '00.000.000/0000-00');
$t->check('reject cross-company contact update', $b, 'PUT', $base . '/contacts/' . $cid,
    ['name' => 'Abuse', 'kind' => 'vendor'], 404);
$t->check('reject nonexistent contact', $a, 'PUT', $base . '/contacts/99999999',
    ['name' => 'Abuse', 'kind' => 'vendor'], 404,
    static fn(array $v): bool => ($v['error'] ?? null) === 'contact_not_found');

$item = $t->check('create product', $a, 'POST', $base . '/items',
    ['sku' => 'ITEM-' . $token, 'name' => 'Synthetic product',
     'kind' => 'product', 'unitPriceMinor' => 1299, 'description' => 'Test only'], 201,
    static fn(array $v): bool => is_int($v['id'] ?? null) && ($v['unit_price_minor'] ?? null) === 1299);
$itemId = (int)$item['id'];
$t->check('duplicate SKU denied with conflict', $a, 'POST', $base . '/items',
    ['sku' => 'ITEM-' . $token, 'name' => 'Duplicate SKU',
     'kind' => 'service', 'unitPriceMinor' => 42], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'sku_conflict');
$t->check('price stays integer in list', $a, 'GET', $base . '/items', null, 200,
    static fn(array $v): bool => count($v['items'] ?? []) === 1
        && $v['items'][0]['unit_price_minor'] === 1299);
$t->check('reject negative catalog price', $a, 'POST', $base . '/items',
    ['sku' => 'NEG' . $token, 'name' => 'Negative price',
     'kind' => 'service', 'unitPriceMinor' => -1], 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_unit_price');
$t->check('update service price', $a, 'PUT', $base . '/items/' . $itemId,
    ['sku' => 'ITEM-' . $token, 'name' => 'Updated item',
     'kind' => 'service', 'unitPriceMinor' => 2500, 'description' => 'Changed', 'active' => true],
    200, static fn(array $v): bool => ($v['unit_price_minor'] ?? null) === 2500);
$t->check('legacy item keeps missing unit and prices as null, not inferred', $a, 'GET', $base . '/items', null, 200,
    static fn(array $v): bool => count($v['items'] ?? []) === 1
        && $v['items'][0]['unit_price_minor'] === 2500
        && array_key_exists('unit_code', $v['items'][0]) && $v['items'][0]['unit_code'] === null
        && array_key_exists('unit_label', $v['items'][0]) && $v['items'][0]['unit_label'] === null
        && array_key_exists('sale_price_minor', $v['items'][0]) && $v['items'][0]['sale_price_minor'] === null
        && array_key_exists('purchase_price_minor', $v['items'][0]) && $v['items'][0]['purchase_price_minor'] === null);
$t->check('reject cross-company item update', $b, 'PUT', $base . '/items/' . $itemId,
    ['sku' => 'ABUSE', 'name' => 'Abuse', 'kind' => 'service', 'unitPriceMinor' => 1], 404);
$t->check('reject nonexistent item', $a, 'PUT', $base . '/items/99999999',
    ['sku' => 'UNKNOWN', 'name' => 'Missing', 'kind' => 'service', 'unitPriceMinor' => 1],
    404, static fn(array $v): bool => ($v['error'] ?? null) === 'item_not_found');
$t->check('viewer can inspect catalog', $a, 'POST', $base . '/members',
    ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('viewer B gets products', $b, 'GET', $base . '/items', null, 200,
    static fn(array $v): bool => count($v['items'] ?? []) === 1);
$t->check('viewer B denied creating customers', $b, 'POST', $base . '/contacts',
    ['name' => 'Forbidden', 'kind' => 'customer'], 403);
$t->check('viewer B denied editing product', $b, 'PUT', $base . '/items/' . $itemId,
    ['sku' => 'NEW', 'name' => 'Forbidden', 'kind' => 'service', 'unitPriceMinor' => 1], 403);
$t->check('viewer B denied writing item pricing over HTTP', $b, 'PUT', $base . '/items/' . $itemId,
    ['sku' => 'NEW', 'name' => 'Forbidden', 'kind' => 'service', 'unitPriceMinor' => 1,
     'salePriceMinor' => 5, 'unitCode' => 'UN'], 403,
    static fn(array $v): bool => ($v['error'] ?? null) === 'permission_denied');
$httpPriced = $t->check('HTTP create stores independent unit and prices', $a, 'POST', $base . '/items',
    ['sku' => 'HTTP-' . $token, 'name' => 'HTTP priced', 'kind' => 'product', 'unitPriceMinor' => 1000,
     'unitCode' => 'kg', 'unitLabel' => 'Kilogram', 'salePriceMinor' => 1500, 'purchasePriceMinor' => 0], 201,
    static fn(array $v): bool => ($v['unit_code'] ?? null) === 'KG' && ($v['sale_price_minor'] ?? null) === 1500
        && ($v['purchase_price_minor'] ?? null) === 0 && ($v['unit_price_minor'] ?? null) === 1000);
$httpId = (int)$httpPriced['id'];
$t->check('HTTP update omitting pricing keys preserves them', $a, 'PUT', $base . '/items/' . $httpId,
    ['sku' => 'HTTP-' . $token, 'name' => 'HTTP priced', 'kind' => 'product', 'unitPriceMinor' => 1200, 'active' => true], 200,
    static fn(array $v): bool => ($v['sale_price_minor'] ?? null) === 1500 && ($v['purchase_price_minor'] ?? null) === 0
        && ($v['unit_price_minor'] ?? null) === 1200);
$t->check('HTTP explicit null clears one price, zero stays free', $a, 'PUT', $base . '/items/' . $httpId,
    ['sku' => 'HTTP-' . $token, 'name' => 'HTTP priced', 'kind' => 'product', 'unitPriceMinor' => 1200,
     'active' => false, 'salePriceMinor' => null], 200,
    static fn(array $v): bool => array_key_exists('sale_price_minor', $v) && $v['sale_price_minor'] === null && ($v['purchase_price_minor'] ?? null) === 0
        && ($v['active'] ?? null) === false);
$t->check('HTTP list exposes read-only pricing mapping metadata', $a, 'GET', $base . '/items', null, 200,
    static fn(array $v): bool => count($v['items'] ?? []) >= 2
        && array_reduce($v['items'], static fn(bool $ok, array $i): bool => $ok
            && ($i['pricing_mapping'] ?? null) === 'catalog-item-pricing.v1', true));
$t->check('HTTP string price is rejected, not coerced', $a, 'POST', $base . '/items',
    ['sku' => 'STR-' . $token, 'name' => 'x', 'kind' => 'product', 'unitPriceMinor' => 1, 'salePriceMinor' => '10'], 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_sale_price');
$t->check('HTTP oversized purchase price is rejected', $a, 'POST', $base . '/items',
    ['sku' => 'BIG-' . $token, 'name' => 'x', 'kind' => 'product', 'unitPriceMinor' => 1,
     'purchasePriceMinor' => 9000000000001], 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_purchase_price');
// Real CatalogService storage assertions (synthetic data, no test-only endpoint).
\OC_App::loadApp('librefinance');
$users = \OC::$server->get(\OCP\IUserManager::class);
$session = \OC::$server->get(\OCP\IUserSession::class);
$catalog = \OC::$server->get(\OCA\LibreFinance\Service\CatalogService::class);
$expectCatalog = static function (string $name, callable $op, string $expected) use ($t): void {
    $got = 'no error';
    try {
        $op();
    } catch (\DomainException $e) {
        $got = $e->getMessage();
    }
    $t->record($name, $got === $expected, $got);
};
$owner = $users->get($a);
$viewer = $users->get($b);
if ($owner === null || $viewer === null) {
    throw new \RuntimeException('Synthetic catalog accounts not found');
}
$session->setUser($owner);
$priced = $catalog->createItem($id, 'PRC-' . $token, 'Priced product', 'product', 1000, null, [],
    ['unit_code' => ' un ', 'unit_label' => 'Unit', 'sale_price_minor' => 1500, 'purchase_price_minor' => 0]);
$t->record('service stores independent unit and prices; zero is not missing',
    $priced['unit_code'] === 'UN' && $priced['unit_label'] === 'Unit'
    && $priced['sale_price_minor'] === 1500 && $priced['purchase_price_minor'] === 0
    && $priced['unit_price_minor'] === 1000, 'created');
$pricedId = (int)$priced['id'];
$bare = $catalog->createItem($id, 'BARE-' . $token, 'Legacy-only', 'service', 700, null);
$t->record('omitted pricing stays missing, never copied from legacy price',
    $bare['sale_price_minor'] === null && $bare['purchase_price_minor'] === null
    && $bare['unit_code'] === null && $bare['unit_price_minor'] === 700, 'null');
$kept = $catalog->updateItem($id, $pricedId, 'PRC-' . $token, 'Priced product', 'product', 1100, null, true, [], []);
$t->record('update without pricing keys preserves stored pricing',
    $kept['sale_price_minor'] === 1500 && $kept['purchase_price_minor'] === 0
    && $kept['unit_code'] === 'UN' && $kept['unit_price_minor'] === 1100, 'preserved');
$cleared = $catalog->updateItem($id, $pricedId, 'PRC-' . $token, 'Priced product', 'product', 1100, null, true,
    [], ['sale_price_minor' => null, 'purchase_price_minor' => 5]);
$t->record('explicit null clears one price without touching the other',
    $cleared['sale_price_minor'] === null && $cleared['purchase_price_minor'] === 5, 'cleared');
$listed = null;
foreach ($catalog->items($id)['items'] as $row) {
    if ((int)$row['id'] === $pricedId) { $listed = $row; }
}
$t->record('items listing returns persisted pricing',
    $listed !== null && $listed['sale_price_minor'] === null && $listed['purchase_price_minor'] === 5
    && $listed['unit_label'] === 'Unit', 'listed');
$expectCatalog('negative sale price rejected', static fn() => $catalog->createItem($id, 'BADA' . $token, 'x',
    'product', 1, null, [], ['sale_price_minor' => -1]), 'invalid_sale_price');
$expectCatalog('oversized purchase price rejected', static fn() => $catalog->createItem($id, 'BADB' . $token, 'x',
    'product', 1, null, [], ['purchase_price_minor' => 9000000000001]), 'invalid_purchase_price');
$expectCatalog('invalid unit code rejected', static fn() => $catalog->createItem($id, 'BADC' . $token, 'x',
    'product', 1, null, [], ['unit_code' => 'bad code!']), 'invalid_unit_code');
// Unit label length counts Unicode code points, not bytes (40 multibyte characters are valid).
$unicode40 = str_repeat("\u{00E7}", 40);
$unicodeItem = $catalog->createItem($id, 'UNI-' . $token, 'Unicode unit', 'product', 0, null, [],
    ['unit_label' => '  ' . $unicode40 . '  ']);
$t->record('40 multibyte code points accepted and trimmed; legacy zero price stored',
    $unicodeItem['unit_label'] === $unicode40 && $unicodeItem['unit_price_minor'] === 0
    && $unicodeItem['sale_price_minor'] === null, 'unicode');
$expectCatalog('41 multibyte code points rejected', static fn() => $catalog->createItem($id, 'UNJ' . $token, 'x',
    'product', 1, null, [], ['unit_label' => $unicode40 . "\u{00E7}"]), 'invalid_unit_label');
$expectCatalog('control character in unit label rejected', static fn() => $catalog->createItem($id, 'UNK' . $token, 'x',
    'product', 1, null, [], ['unit_label' => "a\nb"]), 'invalid_unit_label');
$expectCatalog('unknown pricing key rejected', static fn() => $catalog->createItem($id, 'BADD' . $token, 'x',
    'product', 1, null, [], ['currency' => 'USD']), 'invalid_item_pricing');
$expectCatalog('duplicate SKU rejected through service', static fn() => $catalog->createItem($id,
    'PRC-' . $token, 'dup', 'product', 1, null), 'sku_conflict');
$session->setUser($viewer);
$expectCatalog('viewer denied pricing write through service', static fn() => $catalog->updateItem($id, $pricedId,
    'PRC-' . $token, 'x', 'product', 1, null, true, [], ['sale_price_minor' => 1]), 'permission_denied');
$session->setUser($owner);
$t->check('revoke catalog viewer', $a, 'DELETE', $base . '/members/' . $b, null, 200);
$t->check('viewer B loses catalog access', $b, 'GET', $base . '/items', null, 404);
$t->finish();
