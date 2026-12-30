<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/** Price lists and discount limits (#633): one documented price, limits on the server, saved documents untouched, isolation. */
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_invoicing';
$tag = strtoupper(bin2hex(random_bytes(4)));
$code = static fn(string $expected): callable => static fn(array $r): bool => ($r['error'] ?? null) === $expected;
$id = (int)$t->check('create the workspace', $a, 'POST', '/spaces', ['name' => 'Prices ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = '/spaces/' . $id;
$t->check('discover the modules', $a, 'GET', $base . '/modules', null, 200);
$loyal = (int)$t->check('a loyal customer', $a, 'POST', $base . '/contacts', ['name' => 'Fiel', 'kind' => 'customer'], 201)['id'];
$other = (int)$t->check('another customer', $a, 'POST', $base . '/contacts', ['name' => 'Outro', 'kind' => 'customer'], 201)['id'];
$item = (int)$t->check('an item', $a, 'POST', $base . '/items', ['sku' => 'CAD-' . $tag, 'name' => 'Cadeira', 'kind' => 'product', 'unitPriceMinor' => 10000, 'description' => null], 201)['id'];
$list = static fn(array $change): array => ['list' => $change + ['name' => 'Todos', 'scope' => 'everyone', 'active' => true, 'validFrom' => null, 'validThrough' => null,
    'rules' => [['itemId' => $item, 'minQuantity' => 1, 'mode' => 'percent', 'value' => 1000], ['itemId' => $item, 'minQuantity' => 10, 'mode' => 'price', 'value' => 8000]], 'customerIds' => []]];
$price = static function (string $label, int $contact, int $quantity, int $expected, ?string $name, string $on = '2026-12-10') use ($t, $a, $base, $item): void {
    $t->check($label, $a, 'GET', $base . '/item-price?itemId=' . $item . '&contactId=' . $contact . '&quantity=' . $quantity . '&on=' . $on, null, 200,
        static fn(array $r): bool => $r['unitPriceMinor'] === $expected && ($r['rule']['listName'] ?? null) === $name && $r['catalogPriceMinor'] === 10000);
};

// --- one price, and which rule set it ---
$price('the catalogue price without lists', $other, 1, 10000, null);
$t->check('a list for everyone', $a, 'POST', $base . '/price-lists', $list([]), 201, static fn(array $r): bool => count($r['lists'][0]['rules']) === 2);
$price('its percentage', $other, 1, 9000, 'Todos');
$price('its price from ten units', $other, 10, 8000, 'Todos');
$made = $t->check('a list for the loyal customer', $a, 'POST', $base . '/price-lists', $list(['name' => 'Fiel', 'scope' => 'customers', 'customerIds' => [$loyal],
    'rules' => [['itemId' => $item, 'minQuantity' => 1, 'mode' => 'fixed', 'value' => 500]]]), 201)['lists'][1];
$price('the list of the customer wins, even dearer', $loyal, 10, 9500, 'Fiel');
$price('others keep the general list', $other, 10, 8000, 'Todos');
$t->check('a third list only for January', $a, 'POST', $base . '/price-lists', $list(['name' => 'Janeiro', 'validFrom' => '2027-01-01', 'validThrough' => '2027-01-31',
    'rules' => [['itemId' => $item, 'minQuantity' => 1, 'mode' => 'price', 'value' => 7000]]]), 201);
$price('out of its period it does nothing', $other, 1, 9000, 'Todos');
$price('in it, the lowest price applies', $other, 1, 7000, 'Janeiro', '2027-01-31');
$t->check('the same item twice for a quantity is refused', $a, 'POST', $base . '/price-lists', $list(['rules' => [['itemId' => $item, 'minQuantity' => 1, 'mode' => 'price', 'value' => 1],
    ['itemId' => $item, 'minQuantity' => 1, 'mode' => 'price', 'value' => 2]]]), 422, $code('invalid_price_rule'));
$t->check('more than all of it is refused', $a, 'POST', $base . '/price-lists', $list(['rules' => [['itemId' => $item, 'minQuantity' => 1, 'mode' => 'percent', 'value' => 10001]]]), 422);
$t->check('a list for nobody is refused', $a, 'POST', $base . '/price-lists', $list(['scope' => 'customers']), 422, $code('invalid_price_customers'));

// --- limits per role ---
$t->check('an operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$draft = static fn(string $n, int $unit, ?int $discount = null, string $what = 'Cadeira'): array => ['number' => $n . '-' . $tag, 'kind' => 'invoice', 'contactId' => $other,
    'issueOn' => '2026-12-10', 'dueOn' => '2026-12-10', 'country' => 'BR', 'lines' => [['description' => $what, 'quantity' => 1, 'unitPriceMinor' => $unit]
        + ($discount === null ? ['taxRuleId' => null] : ['taxRuleIds' => [], 'discountMinor' => $discount])]];
$t->checkModule('without a limit any price is accepted', $b, $app, 'POST', $base . '/invoices', $draft('A', 1), 201);
$t->check('an operator does not set limits', $b, 'PUT', $base . '/discount-limits', ['limits' => []], 403);
$t->check('the owner sets them', $a, 'PUT', $base . '/discount-limits', ['limits' => [['role' => 'operator', 'maxBps' => 500], ['role' => 'manager', 'maxBps' => null]]], 200,
    static fn(array $r): bool => $r['limits'] === [['role' => 'operator', 'maxBps' => 500]]);
$t->check('an unknown role is refused', $a, 'PUT', $base . '/discount-limits', ['limits' => [['role' => 'owner', 'maxBps' => 500]]], 422, $code('invalid_discount_limit'));
$saved = $t->checkModule('five per cent below the list price', $b, $app, 'POST', $base . '/invoices', $draft('B', 8550), 201);
$t->checkModule('one cent more is refused', $b, $app, 'POST', $base . '/invoices', $draft('C', 8549), 409, $code('discount_limit_exceeded'));
$t->checkModule('a discount counts too', $b, $app, 'POST', $base . '/invoices', $draft('C', 9000, 451), 409, $code('discount_limit_exceeded'));
$t->checkModule('a line outside the catalogue only has its own price', $b, $app, 'POST', $base . '/invoices', $draft('D', 100, 5, 'Frete'), 201);
$t->checkModule('and the same limit', $b, $app, 'POST', $base . '/invoices', $draft('E', 100, 6, 'Frete'), 409, $code('discount_limit_exceeded'));
$t->checkModule('the owner has no limit', $a, $app, 'POST', $base . '/invoices', $draft('C', 1), 201);
$version = (int)$t->checkModule('read the draft', $b, $app, 'GET', $base . '/invoices/' . $saved['id'], null, 200)['invoice']['version'];
$t->checkModule('an edit is limited as well', $b, $app, 'PUT', $base . '/invoices/' . $saved['id'], ['expectedVersion' => $version] + $draft('B', 1), 409, $code('discount_limit_exceeded'));
$t->checkModule('a purchase is not', $b, $app, 'POST', $base . '/invoices', ['kind' => 'bill', 'contactId' => (int)$t->check('a supplier', $a, 'POST', $base . '/contacts',
    ['name' => 'Fornecedor', 'kind' => 'vendor'], 201)['id']] + $draft('F', 1), 201);

// --- documents keep their prices ---
$t->checkModule('issue the draft', $a, $app, 'POST', $base . '/invoices/' . $saved['id'] . '/issue', [], 200);
$first = $t->check('the lists', $a, 'GET', $base . '/price-lists', null, 200)['lists'][0];
$t->check('halve the prices', $a, 'PUT', $base . '/price-lists/' . $first['id'], ['expectedRevision' => 1] + $list(['rules' => [['itemId' => $item, 'minQuantity' => 1, 'mode' => 'percent', 'value' => 5000]]]), 200);
$t->check('a stale change is refused', $a, 'PUT', $base . '/price-lists/' . $first['id'], ['expectedRevision' => 1] + $list([]), 409, $code('concurrent_change'));
$price('new lines take the new price', $other, 1, 5000, 'Todos');
$t->checkModule('the issued invoice did not change', $a, $app, 'GET', $base . '/invoices/' . $saved['id'], null, 200, static fn(array $r): bool => $r['invoice']['total_minor'] === 8550);
$t->check('turn the list off', $a, 'PUT', $base . '/price-lists/' . $first['id'], ['expectedRevision' => 2] + $list(['active' => false]), 200);
$price('it sets no price', $other, 1, 10000, null);

// --- access ---
$t->check('an operator does not change lists', $b, 'POST', $base . '/price-lists', $list([]), 403, $code('permission_denied'));
$foreign = (int)$t->check('another workspace', $a, 'POST', '/spaces', ['name' => 'Other ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$t->check('its modules', $a, 'GET', '/spaces/' . $foreign . '/modules', null, 200);
$t->check('an item of another workspace has no price', $a, 'GET', '/spaces/' . $foreign . '/item-price?itemId=' . $item . '&on=2026-12-10', null, 404, $code('item_not_found'));
$t->check('nor enters its lists', $a, 'POST', '/spaces/' . $foreign . '/price-lists', $list([]), 404, $code('item_not_found'));
$t->check('nor is its list changed there', $a, 'PUT', '/spaces/' . $foreign . '/price-lists/' . $made['id'], ['expectedRevision' => 1] + $list([]), 404);
$t->check('an outsider reads no lists', $b, 'GET', '/spaces/' . $foreign . '/price-lists', null, 404, $code('space_not_found'));
$t->check('nor prices', $b, 'GET', '/spaces/' . $foreign . '/item-price?itemId=' . $item . '&on=2026-12-10', null, 404, $code('space_not_found'));
$t->finish();
