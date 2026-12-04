<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/lib/base.php';
require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Runs inside the basic suite (required by journal-reversal.php) with the
// shared harness, or standalone with its own harness and completion marker.
// The parallel requests use curl_multi in one process: no fork, no exit().
$standalone = !(($t ?? null) instanceof TestHarness);
$harness = $standalone ? new TestHarness() : $t;
(static function (TestHarness $t): void {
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

// Native OpenAPI contract (#184): the race guard is workspace scoped, so an
// account identifier of this workspace is never deletable through another one.
$guarded = $t->check('race: create account for workspace isolation', $user, 'POST',
    $base . '/accounts', ['code' => 'ISO_' . strtoupper($tag), 'name' => 'Isolation',
        'class' => 'asset', 'isBank' => true], 201);
$foreign = $t->check('race: create second workspace', $user, 'POST', '/spaces',
    ['name' => 'Concurrent isolation ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$t->check('race: foreign workspace cannot delete the account', $user, 'DELETE',
    '/spaces/' . (int)$foreign['id'] . '/accounts/' . (int)$guarded['id'], null, 404,
    static fn(array $v): bool => ($v['error'] ?? null) === 'account_not_found');
$t->check('race: account remains after the foreign delete attempt', $user, 'GET',
    $base . '/accounts', null, 200,
    static fn(array $v): bool => count(array_filter($v['accounts'],
        static fn(array $item): bool => (int)$item['id'] === (int)$guarded['id'])) === 1);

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

// Concurrent child creation versus parent deletion. The two requests are only started
// together (no barrier), so the scheduling interleaving is NOT proven to be contested
// on every run; the deterministic sequential cases above cover the fixed orderings.
// This loop asserts the invariant: either (child created, parent kept) or (parent
// deleted, no child referencing it). Both outcomes are valid; an orphan never is.
for ($i = 1; $i <= 4; ++$i) {
    $pg = $t->check('race: create disposable group #' . $i, $user, 'POST', $base . '/accounts',
        ['code' => 'PG_' . strtoupper($tag) . '_' . $i, 'name' => 'Parallel group ' . $i,
            'class' => 'expense', 'kind' => 'group'], 201);
    $pid = (int)$pg['id'];
    $childCode = 'PC_' . strtoupper($tag) . '_' . $i;
    $create = ['user' => $user, 'method' => 'POST', 'path' => $base . '/accounts',
        'data' => ['code' => $childCode, 'name' => 'Parallel child ' . $i,
            'class' => 'expense', 'kind' => 'leaf', 'parentId' => $pid]];
    $remove = ['user' => $user, 'method' => 'DELETE', 'path' => $base . '/accounts/' . $pid, 'data' => null];
    [$createResult, $removeResult] = $t->parallel($create, $remove);
    // A lock-wait timeout on DELETE is retryable; the hierarchy stays consistent.
    for ($retry = 0; $retry < 3 && $removeResult['code'] === 409
        && ($removeResult['body']['error'] ?? null) === 'account_reference_busy'; ++$retry) {
        $removeResult = $t->request($user, 'DELETE', $base . '/accounts/' . $pid, null);
    }

    // A busy create that inserted nothing is retryable once the parent is gone:
    // the retry must then be rejected as invalid_parent, never create an orphan.
    if ($removeResult['code'] === 200 && $createResult['code'] === 409
        && ($createResult['body']['error'] ?? null) === 'account_reference_busy') {
        $createResult = $t->request($user, 'POST', $base . '/accounts', $create['data']);
        $t->record('race: busy child creation retried after parent deletion is rejected #' . $i,
            ($createResult['body']['error'] ?? null) === 'invalid_parent',
            'retry=' . $createResult['code']);
    }

    $kept = $createResult['code'] === 201 && $removeResult['code'] === 409
        && ($removeResult['body']['error'] ?? null) === 'account_in_use';
    $createError = $createResult['body']['error'] ?? null;
    $deleted = $removeResult['code'] === 200
        && $createResult['code'] === 422
        && $createError === 'invalid_parent';
    $t->record('race: child creation and parent deletion are mutually consistent #' . $i,
        $kept || $deleted,
        'create=' . $createResult['code'] . ' delete=' . $removeResult['code'],
        ['create' => $createResult, 'delete' => $removeResult]);

    $listed = $t->check('race: read hierarchy outcome #' . $i, $user, 'GET', $base . '/accounts', null, 200);
    $byId = [];
    foreach ($listed['accounts'] as $item) {
        $byId[(int)$item['id']] = $item;
    }
    $orphans = 0;
    foreach ($byId as $item) {
        $parentRef = $item['parentId'] ?? $item['parent_id'] ?? null;
        if ($parentRef !== null && !isset($byId[(int)$parentRef])) {
            ++$orphans;
        }
    }
    $t->record('race: no account references a missing parent #' . $i, $orphans === 0, 'orphans=' . $orphans);
    $storedChild = null;
    foreach ($byId as $item) {
        if (($item['code'] ?? null) === $childCode) {
            $storedChild = $item;
        }
    }
    $storedParent = $storedChild === null ? null : (int)($storedChild['parentId'] ?? $storedChild['parent_id'] ?? 0);
    $t->record('race: parent survives only with its created child #' . $i,
        isset($byId[$pid]) === $kept
        && ($kept ? $storedParent === $pid : $storedChild === null),
        isset($byId[$pid]) ? 'retained' : 'removed');
    // A rejected delete deactivates the group inside its transaction; the rollback must
    // leave it active with an active child (the deleted branch does not evaluate this).
    if ($kept) {
        $t->record('race: kept parent and child stay active after rejected deletion #' . $i,
            isset($byId[$pid]) && ($byId[$pid]['active'] ?? null) === true
            && $storedChild !== null && ($storedChild['active'] ?? null) === true,
            'group=' . json_encode($byId[$pid]['active'] ?? null) . ' child=' . json_encode($storedChild['active'] ?? null));
    }
}

// PostgreSQL strict isolation: an uncontended hierarchy write must succeed at
// REPEATABLE READ and SERIALIZABLE (the workspace-row no-op UPDATE and the account
// reservations are version-changing writes, so only a real competing writer yields
// SQLSTATE 40001, mapped to retryable account_reference_busy). This process holds the
// only session of this disposable database; the session default is restored afterwards.
// NOT proven here: a deterministic two-session 40001 interleaving.
$conn = \OC::$server->get(\OCP\IDBConnection::class);
if ($conn->getDatabaseProvider() === \OCP\IDBConnection::PLATFORM_POSTGRES) {
    foreach (['REPEATABLE READ', 'SERIALIZABLE'] as $level) {
        $conn->executeStatement('SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL ' . $level);
        try {
            $tagLevel = strtoupper(substr(md5($level), 0, 4));
            $pgGroup = $ledger->createAccount($sid, 'IG' . $tagLevel . strtoupper($tag), 'Isolation group', 'expense', false, true, [], 'group');
            $pgLeaf = $ledger->createAccount($sid, 'IL' . $tagLevel . strtoupper($tag), 'Isolation leaf', 'expense', false);
            $moved = $ledger->moveAccount($sid, (int)$pgLeaf['id'], (int)$pgGroup['id']);
            $edited = $ledger->updateAccount($sid, (int)$pgLeaf['id'], 'Isolation edited', null, [], null, null, true);
            $off = $ledger->updateAccount($sid, (int)$pgLeaf['id'], null, false);
            $t->record('postgres ' . $level . ': uncontended create, move, atomic edit and deactivation succeed',
                $moved['parent_id'] === (int)$pgGroup['id'] && $edited['parent_id'] === null && $off['active'] === false,
                'ok');
        } catch (\Throwable $e) {
            $t->record('postgres ' . $level . ': uncontended create, move, atomic edit and deactivation succeed',
                false, get_class($e) . ': ' . $e->getMessage());
        } finally {
            $conn->executeStatement('SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
    }
}

})($harness);
if ($standalone) {
    $harness->finish();
}
