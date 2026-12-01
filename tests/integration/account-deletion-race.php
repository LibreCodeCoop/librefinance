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
$user = 'lfmaintestA';
$tag = bin2hex(random_bytes(5));
$space = $t->check('race: create isolated financial space', $user, 'POST', '/spaces',
    ['name' => 'Concurrent account references ' . $tag,
        'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . (int)$space['id'];
$t->check('race: enable banking module', $user, 'PUT',
    $base . '/modules/librefinance_banking', ['enabled' => true], 200);

for ($i = 1; $i <= 6; ++$i) {
    $account = $t->check('race: create disposable bank account #' . $i,
        $user, 'POST', $base . '/accounts',
        ['code' => 'RACE_' . strtoupper($tag) . '_' . $i,
            'name' => 'Bank race ' . $i, 'class' => 'asset', 'isBank' => true], 201);
    $accountId = (int)$account['id'];
    $externalId = 'guard:' . $tag . ':' . $i;
    $csv = "id,date,amount,description\n"
        . $externalId . ",2026-11-21,12.34,Concurrent import\n";
    $import = ['user' => $user, 'method' => 'POST', 'module' => 'librefinance_banking',
        'path' => $base . '/imports',
        'data' => ['bankAccountId' => $accountId, 'csv' => $csv]];
    $delete = ['user' => $user, 'method' => 'DELETE',
        'path' => $base . '/accounts/' . $accountId, 'data' => null];

    [$importResult, $deleteResult] = $t->parallel($import, $delete);
    $posted = $importResult['code'] === 201 && $deleteResult['code'] === 409;
    $removed = in_array($importResult['code'], [404, 409], true)
        && $deleteResult['code'] === 200
        && ($importResult['code'] !== 409
            || ($importResult['body']['error'] ?? null) === 'account_reference_busy');
    $t->record('race: import and delete cannot both succeed #' . $i,
        $posted || $removed,
        'import=' . $importResult['code'] . ' delete=' . $deleteResult['code'],
        ['import' => $importResult, 'delete' => $deleteResult]);

    $accounts = $t->check('race: read actual account outcome #' . $i,
        $user, 'GET', $base . '/accounts', null, 200);
    $present = count(array_filter($accounts['accounts'],
        static fn(array $item): bool => (int)$item['id'] === $accountId)) === 1;
    $t->record('race: account survives only when new banking reference is recorded #' . $i,
        $present === $posted, $present ? 'retained' : 'removed');

    $movements = $t->checkModule('race: examine persisted bank references #' . $i,
        $user, 'librefinance_banking', 'GET',
        $base . '/transactions?bankAccountId=' . $accountId, null, 200);
    $count = count($movements['transactions'] ?? []);
    $t->record('race: no orphaned banking movement #' . $i,
        $count === ($posted ? 1 : 0),
        'bank rows=' . $count);
}

// Hierarchy references use the same transaction/reference guard as bank imports.
\OC_App::loadApp('librefinance');
$users = \OC::$server->get(\OCP\IUserManager::class);
\OC::$server->get(\OCP\IUserSession::class)->setUser($users->get($user));
$ledger = \OC::$server->get(\OCA\LibreFinance\Service\LedgerService::class);
$sid = (int)$space['id'];
$group = $ledger->createAccount($sid, 'RG_' . strtoupper($tag), 'Race group', 'expense', false, true, [], 'group');
$child = $ledger->createAccount($sid, 'RC_' . strtoupper($tag), 'Race child', 'expense', false, true, [], 'leaf', (int)$group['id']);
$t->check('race: group with child cannot be deleted', $user, 'DELETE',
    $base . '/accounts/' . (int)$group['id'], null, 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'account_in_use');
$t->check('race: unused child can be deleted', $user, 'DELETE',
    $base . '/accounts/' . (int)$child['id'], null, 200);
$t->check('race: emptied group can be deleted', $user, 'DELETE',
    $base . '/accounts/' . (int)$group['id'], null, 200);
try {
    $ledger->createAccount($sid, 'RX_' . strtoupper($tag), 'Orphan', 'expense', false, true, [], 'leaf', (int)$group['id']);
    $rejected = false;
} catch (\DomainException $e) {
    $rejected = $e->getMessage() === 'invalid_parent';
}
$t->record('race: deleted group cannot receive a child', $rejected, $rejected ? 'invalid_parent' : 'accepted');

$t->finish();
