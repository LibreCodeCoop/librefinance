<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Each user's list columns, sort and filters per workspace.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(6));
$space = $t->check('create isolated list preferences workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic list preferences ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$spaceId = (int)$space['id'];
$columns = [['key' => 'amount', 'visible' => true], ['key' => 'date', 'visible' => false],
    ['key' => 'description', 'visible' => true]];
$t->check('save the columns, sort and filters of a list', $a, 'PUT', '/list-preferences/activity',
    ['columns' => $columns, 'sortKey' => 'amount', 'sortDirection' => 'desc', 'spaceId' => $spaceId,
        'filters' => 'direction=out&search=rent'], 200,
    static fn(array $v): bool => $v['lists']['activity']['columns'] === $columns
        && $v['lists']['activity']['sortKey'] === 'amount' && $v['lists']['activity']['sortDirection'] === 'desc'
        && $v['lists']['activity']['filters'][(string)$spaceId] === 'direction=out&search=rent');
$t->check('the preferences are read back', $a, 'GET', '/list-preferences', null, 200,
    static fn(array $v): bool => $v['lists']['activity']['columns'] === $columns
        && $v['lists']['activity']['filters'][(string)$spaceId] === 'direction=out&search=rent');
$t->check('another user has their own preferences', $b, 'GET', '/list-preferences', null, 200,
    static fn(array $v): bool => !isset($v['lists']['activity']['filters'][(string)$spaceId]));
$t->check('saving without a workspace keeps the saved filters', $a, 'PUT', '/list-preferences/activity',
    ['columns' => $columns, 'sortKey' => 'date', 'sortDirection' => 'asc'], 200,
    static fn(array $v): bool => $v['lists']['activity']['sortKey'] === 'date'
        && $v['lists']['activity']['filters'][(string)$spaceId] === 'direction=out&search=rent');
$t->check('filters of a workspace the user cannot read are refused', $b, 'PUT', '/list-preferences/activity',
    ['columns' => [], 'spaceId' => $spaceId, 'filters' => 'search=x'], 404);
foreach ([
    'unknown list' => ['/list-preferences/journal', ['columns' => []]],
    'repeated column' => ['/list-preferences/activity', ['columns' => [['key' => 'date', 'visible' => true],
        ['key' => 'date', 'visible' => false]]]],
    'column without visibility' => ['/list-preferences/activity', ['columns' => [['key' => 'date']]]],
    'odd column name' => ['/list-preferences/activity', ['columns' => [['key' => 'a b', 'visible' => true]]]],
    'odd sort direction' => ['/list-preferences/activity', ['columns' => [], 'sortKey' => 'date', 'sortDirection' => 'up']],
    'control characters in filters' => ['/list-preferences/activity', ['columns' => [], 'spaceId' => $spaceId,
        'filters' => "search=a\nb"]],
    'overlong filters' => ['/list-preferences/activity', ['columns' => [], 'spaceId' => $spaceId,
        'filters' => str_repeat('a', 2001)]],
] as $label => [$path, $body]) {
    $t->check('refused: ' . $label, $a, 'PUT', $path, $body, 422);
}
// Leave nothing behind: an empty filter forgets the workspace, empty columns restore the defaults.
$t->check('forget the saved filters and columns', $a, 'PUT', '/list-preferences/activity',
    ['columns' => [], 'spaceId' => $spaceId, 'filters' => ''], 200,
    static fn(array $v): bool => $v['lists']['activity']['columns'] === []
        && !isset($v['lists']['activity']['filters'][(string)$spaceId]));
$t->finish();
