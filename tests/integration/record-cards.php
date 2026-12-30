<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Numbers of Deck cards linked to a record. Deck is not needed: LibreFinance never calls it on the server.
$t = new TestHarness();
[$a, $b] = ['lfmaintestA', 'lfmaintestB'];
$tag = bin2hex(random_bytes(5));
$new = static fn(string $name): int => (int)$t->check("create workspace $name", $a, 'POST', '/spaces',
    ['name' => $name . ' ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$space = $new('Cards');
$other = $new('Other cards');
$base = "/spaces/{$space}";
foreach ([$space, $other] as $id) {
    $t->check('enable payables', $a, 'PUT', "/spaces/$id/modules/librefinance_obligations", ['enabled' => true], 200);
}
$payable = static fn(string $reference): int => (int)$t->checkModule("create $reference", $a, 'librefinance_obligations', 'POST', $base . '/obligations',
    ['kind' => 'payable', 'description' => 'Synthetic Secret Rent', 'amountMinor' => 765432, 'issuedOn' => '2026-11-01', 'dueOn' => '2099-01-10',
        'reference' => $reference . $tag], 201)['id'];
$record = 'obligation-' . $payable('CD-');
$path = $base . '/records/' . $record . '/cards';
$card = ['boardId' => 3, 'stackId' => 7, 'cardId' => 70];
$count = static fn(int $n): Closure => static fn(array $v): bool => count($v['cards']) === $n;

$t->check('a record has no card at first', $a, 'GET', $path, null, 200,
    static fn(array $v): bool => $v['cards'] === [] && is_bool($v['available']) && str_ends_with($v['url'], 'record=' . $record));
$t->check('an outsider cannot list cards', $b, 'GET', $path, null, 404);
$t->check('an outsider cannot link a card', $b, 'POST', $path, $card, 404);
$t->check('a card needs numbers', $a, 'POST', $path, ['boardId' => 3, 'stackId' => 7, 'cardId' => 0], 422);
$link = $t->check('link a card', $a, 'POST', $path, $card, 200, $count(1))['cards'][0];
$t->check('linking it again changes nothing', $a, 'POST', $path, $card, 200, $count(1));
$t->check('another record does not have it', $a, 'GET', $base . '/records/obligation-' . $payable('CE-') . '/cards', null, 200, $count(0));
$t->check('nor the same number in another workspace', $a, 'GET', "/spaces/{$other}/records/{$record}/cards", null, 404);
$t->check('an outsider cannot remove the link', $b, 'DELETE', $path . '/' . $link['id'], null, 404);

$t->check('add a viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$seen = $t->check('a viewer gets only numbers', $b, 'GET', $path, null, 200, $count(1));
$t->record('the answer has no text of the card or of the record', !str_contains(json_encode($seen), 'Secret') && !str_contains(json_encode($seen), '765432')
    && array_keys($seen['cards'][0]) === ['id', 'boardId', 'stackId', 'cardId', 'removable'] && $seen['cards'][0]['removable'] === false, json_encode($seen));
$t->check('a viewer cannot remove the link of another person', $b, 'DELETE', $path . '/' . $link['id'], null, 404);
$own = $t->check('a viewer links a card', $b, 'POST', $path, ['cardId' => 71] + $card, 200, $count(2))['cards'][1];
$t->check('and removes their own link', $b, 'DELETE', $path . '/' . $own['id'], null, 200, $count(1));
$again = $t->check('a viewer links it again', $b, 'POST', $path, ['cardId' => 71] + $card, 200, $count(2))['cards'][1];
$t->check('a manager removes the link of anybody', $a, 'DELETE', $path . '/' . $again['id'], null, 200, $count(1));
$t->check('remove the viewer', $a, 'DELETE', $base . '/members/' . $b, null, 200);
$t->check('lost access ends it', $b, 'GET', $path, null, 404);

$before = $t->checkModule('read the payable', $a, 'librefinance_obligations', 'GET', $base . '/obligations/' . substr($record, 11), null, 200);
$t->check('remove the last link', $a, 'DELETE', $path . '/' . $link['id'], null, 200, $count(0));
$t->checkModule('links never change the financial record', $a, 'librefinance_obligations', 'GET', $base . '/obligations/' . substr($record, 11), null, 200,
    static fn(array $v): bool => $v === $before);
$t->finish();
