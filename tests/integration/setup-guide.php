<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/lib/base.php';
require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// First-setup checklist: done from real records, only the steps of the caller's role.
$t = new TestHarness();
[$a, $b] = ['lfmaintestA', 'lfmaintestB'];
$r = $t->check('create an isolated workspace', $a, 'POST', '/spaces',
    ['name' => 'Setup ' . bin2hex(random_bytes(4)), 'kind' => 'organization', 'currency' => 'BRL'], 201);
$space = (int)$r['id'];
$path = "/spaces/{$space}/setup-guide";
$read = static fn(string $uid): array => $t->check('read the checklist', $uid, 'GET', $path, null, 200);
$ids = static fn(array $guide): array => array_column($guide['steps'], 'id');
$done = static fn(array $guide): array => array_keys(array_filter(array_column($guide['steps'], 'done', 'id')));

$t->check('a person outside the workspace cannot read it', $b, 'GET', $path, null, 404);
$t->check('a person outside the workspace cannot save it', $b, 'PUT', $path, ['purpose' => 'personal'], 404);
$guide = $read($a);
$t->record('a new workspace shows every step, none done', $guide['hidden'] === false && $guide['purpose'] === 'organization'
    && $ids($guide) === ['company', 'account', 'opening', 'categories', 'contacts', 'people', 'entry']
    && $done($guide) === [], 'local assertion', $guide);
$r = $t->check('choose a purpose and skip a step', $a, 'PUT', $path,
    ['purpose' => 'business', 'skipped' => ['opening']], 200);
$t->record('the purpose changes the steps', !in_array('people', $ids($r), true)
    && array_column($r['steps'], 'skipped', 'id')['opening'] === true, 'local assertion', $r);
$t->check('an unknown purpose is refused', $a, 'PUT', $path, ['purpose' => 'bank'], 422);
$t->check('an unknown step is refused', $a, 'PUT', $path, ['purpose' => 'business', 'skipped' => ['x']], 422);

$t->check('create a contact', $a, 'POST', "/spaces/{$space}/contacts", ['name' => 'Synthetic contact', 'kind' => 'vendor'], 201);
$accounts = array_column($t->check('list accounts', $a, 'GET', "/spaces/{$space}/accounts", null, 200)['accounts'], 'id', 'code');
$t->check('post an entry', $a, 'POST', "/spaces/{$space}/journals", ['debitId' => (int)$accounts['5000'],
    'creditId' => (int)$accounts['1000'], 'amountMinor' => 500, 'date' => gmdate('Y-m-d'),
    'memo' => 'Synthetic expense', 'externalKey' => 'setup-' . bin2hex(random_bytes(6))], 201);
$guide = $read($a);
$t->record('steps are done from the records and the checklist stays', $done($guide) === ['contacts', 'entry']
    && $guide['hidden'] === false, 'local assertion', $guide);

$t->check('add a viewer', $a, 'POST', "/spaces/{$space}/members", ['uid' => $b, 'role' => 'viewer'], 200);
$guide = $read($b);
$t->record('a viewer gets no steps, and an active workspace starts hidden', $guide['steps'] === [] && $guide['hidden'] === true,
    'local assertion', $guide);
$t->check('make the person an operator', $a, 'POST', "/spaces/{$space}/members", ['uid' => $b, 'role' => 'operator'], 200);
$t->record('an operator gets only the steps of the role', $ids($read($b)) === ['opening', 'entry'], 'local assertion', []);
$t->check('hide it for one person', $b, 'PUT', $path, ['purpose' => 'personal', 'hidden' => true], 200);
$t->record('the other person keeps their own choices', $read($a)['purpose'] === 'business' && $read($a)['hidden'] === false,
    'local assertion', []);
$t->check('remove the person', $a, 'DELETE', "/spaces/{$space}/members/{$b}", null, 200);
$t->check('lost access ends it', $b, 'GET', $path, null, 404);
$t->check('archive the workspace', $a, 'POST', "/spaces/{$space}/archive", null, 200);
$t->finish();
