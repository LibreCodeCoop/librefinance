<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

// The basic suite supplies the loopback harness and reports completion only
// after these assertions have run.
if (!(($t ?? null) instanceof TestHarness)) {
    // Run directly (qualified per-file suite): delegate to the basic suite,
    // which builds the harness and includes this file with it, so the same
    // assertions run exactly once and the suite reports its own completion.
    if (!defined('LF_JOURNAL_REVERSAL_DELEGATED')) {
        define('LF_JOURNAL_REVERSAL_DELEGATED', true);
        require __DIR__ . '/basic.php';
        exit(0);
    }
    throw new RuntimeException('Journal reversal fixtures must run through the basic integration suite');
}
$owner = 'lfmaintestA';
$manager = 'lfmaintestB';
$today = (new DateTimeImmutable('today'))->format('Y-m-d');
$tag = bin2hex(random_bytes(6));
$workspace = ['kind' => 'organization', 'currency' => 'BRL'];
$spaceName = 'Synthetic journal reversals ' . $tag;
$space = $t->check('create isolated reversal workspace', $owner, 'POST', '/spaces',
    $workspace + ['name' => $spaceName], 201);
$other = $t->check('create second workspace owned by the same user', $owner, 'POST', '/spaces',
    $workspace + ['name' => 'Reversal isolation ' . $tag], 201);
$spaceId = (int)$space['id'];
$base = '/spaces/' . $spaceId;
$accounts = $t->check('read reversal accounts', $owner, 'GET', $base . '/accounts', null, 200);
$byCode = array_column($accounts['accounts'], 'id', 'code');
$expense = (int)$byCode['5000'];
$cash = (int)$byCode['1000'];

// Seed posted history with IDs long enough for the legacy key to pass the
// public 12-character minimum. Leave room below them for PostgreSQL's sequence.
$db = \OC::$server->get(IDBConnection::class);
$writer = \OC::$server->get(WriteService::class);
$q = $db->getQueryBuilder();
$q->select('id')->from('lf_spaces')
    ->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
    ->andWhere($q->expr()->eq('owner_uid', $q->createNamedParameter($owner)))
    ->andWhere($q->expr()->eq('name', $q->createNamedParameter($spaceName)));
$t->record('HTTP and CLI share the newly created synthetic workspace', $q->executeQuery()->fetchOne() !== false,
    'workspace ID, owner and unique name match before seeding');
$q = $db->getQueryBuilder();
$q->selectAlias($q->createFunction('MAX(id)'), 'max_id')->from('lf_journals');
$target = max(100000, (int)$q->executeQuery()->fetchOne() + 10000);
$legacyOriginal = $target + 1;
$legacyReversal = $target + 2;
$collisionKey = 'reverse:' . $target;
$legacyKey = 'reverse:' . $legacyOriginal;
$seedJournal = static function (int $id, string $key, int $amount, ?int $link = null) use (
    $writer, $spaceId, $owner, $today, $expense, $cash,
): void {
    $memo = $link === null ? 'Synthetic historical expense' : 'Estorno: Synthetic historical expense';
    $hash = $link === null
        ? hash('sha256', json_encode([$expense, $cash, $amount, $today, $memo, 'BRL', null], JSON_THROW_ON_ERROR))
        : hash('sha256', $key);
    $writer->insert('lf_journals', [
        'id' => $id, 'space_id' => $spaceId, 'effective_on' => $today, 'memo' => $memo,
        'external_key' => $key, 'request_hash' => $hash, 'status' => 'posted',
        'reversed_journal_id' => $link, 'created_by' => $owner, 'created_at' => time(),
    ]);
    foreach ([$expense => $amount, $cash => -$amount] as $account => $signedAmount) {
        $writer->insert('lf_postings', [
            'space_id' => $spaceId, 'journal_id' => $id, 'account_id' => $account,
            'amount_minor' => $signedAmount, 'currency' => 'BRL',
        ]);
    }
};
$db->beginTransaction();
try {
    $seedJournal($target, 'history:target:' . $tag, 2599);
    $seedJournal($legacyOriginal, 'history:legacy:' . $tag, 730);
    $seedJournal($legacyReversal, $legacyKey, -730, $legacyOriginal);
    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    throw $e;
}

$ordinary = [
    'debitId' => $expense, 'creditId' => $cash, 'amountMinor' => 137,
    'date' => $today, 'memo' => 'Ordinary journal using a legacy reversal key', 'externalKey' => $collisionKey,
];
$collision = $t->check('ordinary journal can own the legacy key', $owner, 'POST', $base . '/journals',
    $ordinary, 201, static fn(array $v): bool => ($v['replayed'] ?? null) === false);
$collisionId = (int)$collision['id'];
$reverse = $base . '/journals/' . $target . '/reverse';
$t->check('nonmember cannot reverse', $manager, 'POST', $reverse, null, 404,
    static fn(array $v): bool => ($v['error'] ?? null) === 'space_not_found');
$t->check('owner cannot reverse a journal ID through another workspace', $owner, 'POST',
    '/spaces/' . $other['id'] . '/journals/' . $target . '/reverse', null, 404,
    static fn(array $v): bool => ($v['error'] ?? null) === 'journal_not_found');
$t->check('grant viewer', $owner, 'POST', $base . '/members', ['uid' => $manager, 'role' => 'viewer'], 200);
$t->check('viewer cannot reverse', $manager, 'POST', $reverse, null, 403,
    static fn(array $v): bool => ($v['error'] ?? null) === 'permission_denied');
$t->check('grant manager for parallel request', $owner, 'POST', $base . '/members',
    ['uid' => $manager, 'role' => 'manager'], 200);

$readJournals = static function (string $label) use ($t, $owner, $base): array {
    $page = $t->check($label, $owner, 'GET', $base . '/journals', null, 200);
    foreach ($page['journals'] as &$row) {
        usort($row['postings'], static fn(array $a, array $b): int => $a['accountId'] <=> $b['accountId']);
    }
    unset($row);
    return array_column($page['journals'], null, 'id');
};
$readJournalKeys = static function () use ($db, $spaceId): array {
    $q = $db->getQueryBuilder();
    $q->select('id', 'external_key', 'request_hash', 'status')->from('lf_journals')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
        ->orderBy('id', 'ASC');
    return array_column($q->executeQuery()->fetchAllAssociative(), null, 'id');
};
$before = $readJournals('read original and historic journals');
$keysBefore = $readJournalKeys();
$request = ['user' => $owner, 'method' => 'POST', 'path' => $reverse, 'data' => null];
$results = $t->parallel($request, array_replace($request, ['user' => $manager]));
$created = array_filter($results, static fn(array $r): bool => $r['code'] === 200 && ($r['body']['replayed'] ?? null) === false);
$replayed = array_filter($results, static fn(array $r): bool => $r['code'] === 200 && ($r['body']['replayed'] ?? null) === true);
$newId = (int)(reset($created)['body']['id'] ?? 0);
$t->record('colliding key still allows one reversal and one parallel replay',
    count($created) === 1 && count($replayed) === 1 && $newId > 0 && $newId !== $collisionId
        && (int)(reset($replayed)['body']['id'] ?? 0) === $newId,
    'one new linked journal ID', $results);
$t->check('later retries replay the same reversal', $owner, 'POST', $reverse, null, 200,
    static fn(array $v): bool => ($v['replayed'] ?? null) === true && (int)($v['id'] ?? 0) === $newId);
$t->check('another workspace cannot replay the reversal', $owner, 'POST',
    '/spaces/' . $other['id'] . '/journals/' . $target . '/reverse', null, 404,
    static fn(array $v): bool => ($v['error'] ?? null) === 'journal_not_found');
$t->check('revoke manager access', $owner, 'DELETE', $base . '/members/' . $manager, null, 200);
$t->check('revoked manager cannot replay the reversal', $manager, 'POST', $reverse, null, 404,
    static fn(array $v): bool => ($v['error'] ?? null) === 'space_not_found');
$t->check('historic linked reversal still replays', $owner, 'POST',
    $base . '/journals/' . $legacyOriginal . '/reverse', null, 200,
    static fn(array $v): bool => ($v['replayed'] ?? null) === true && (int)($v['id'] ?? 0) === $legacyReversal);
$t->check('historic reversal retains its existing key', $owner, 'POST', $base . '/journals',
    array_replace($ordinary, ['externalKey' => $legacyKey]), 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'idempotency_conflict');
$t->check('ordinary journal still replays with its legacy-shaped key', $owner, 'POST', $base . '/journals',
    $ordinary, 201, static fn(array $v): bool => ($v['replayed'] ?? null) === true && (int)($v['id'] ?? 0) === $collisionId);
$t->check('ordinary key still conflicts for changed content', $owner, 'POST', $base . '/journals',
    array_replace($ordinary, ['amountMinor' => 138]), 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'idempotency_conflict');
$t->check('internal fallback key is outside the ordinary key format', $owner, 'POST', $base . '/journals',
    array_replace($ordinary, ['externalKey' => 'reverse/' . $target]), 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_idempotency_key');
$t->check('inverse journal cannot itself be reversed', $owner, 'POST', $base . '/journals/' . $newId . '/reverse',
    null, 404, static fn(array $v): bool => ($v['error'] ?? null) === 'journal_not_found');

$writer->insert('lf_journal_claims', [
    'space_id' => $spaceId, 'journal_id' => $collisionId, 'module_id' => 'librefinance_banking',
    'reference' => 'synthetic:' . $tag, 'claimed_by' => $owner, 'claimed_at' => time(),
]);
$t->check('claimed ordinary journal remains ineligible for reversal', $owner, 'POST',
    $base . '/journals/' . $collisionId . '/reverse', null, 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'journal_claimed');

$after = $readJournals('read journal history after reversals and retries');
$new = $after[$newId] ?? [];
unset($after[$newId]);
$t->record('original, ordinary collision and historic reversal remain unchanged', $after === $before,
    'all previous journal rows and postings match');
$keysAfter = $readJournalKeys();
unset($keysAfter[$newId]);
$t->record('historic journal keys, hashes and statuses remain unchanged', $keysAfter === $keysBefore,
    'the reversal only adds its own journal row');
$postings = array_column($new['postings'] ?? [], 'amountMinor', 'accountId');
$t->record('one exact balanced inverse is linked to the original',
    (int)($new['reversed_journal_id'] ?? 0) === $target && count($new['postings'] ?? []) === 2
        && ($postings[$expense] ?? null) === -2599 && ($postings[$cash] ?? null) === 2599,
    'two opposite integer postings with the original account IDs', $new);
$t->check('only the ordinary expense remains in account balances', $owner, 'GET', $base . '/accounts', null, 200,
    static function (array $v): bool {
        $byCode = array_column($v['accounts'] ?? [], 'balance_minor', 'code');
        return ($byCode['5000'] ?? null) === 137 && ($byCode['1000'] ?? null) === -137;
    });
$q = $db->getQueryBuilder();
$q->selectAlias($q->createFunction('COUNT(*)'), 'total')->from('lf_audit')
    ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
    ->andWhere($q->expr()->eq('action', $q->createNamedParameter('journal.reversed')))
    ->andWhere($q->expr()->eq('entity_id', $q->createNamedParameter($target, IQueryBuilder::PARAM_INT)));
$t->record('parallel retries record one reversal audit entry', (int)$q->executeQuery()->fetchOne() === 1,
    'audit entry references the original');

// Native OpenAPI contract (#184): the journal list exposes created_at as int,
// reversed_journal_id as int for a reversal and null otherwise.
$t->record('journal list scalar types: reversal links as int, unreversed journals as null',
    ($new['reversed_journal_id'] ?? null) === $target && is_int($new['created_at'] ?? null)
        && array_key_exists('reversed_journal_id', $after[$target] ?? [])
        && $after[$target]['reversed_journal_id'] === null && is_int($after[$target]['created_at'] ?? null)
        && $after[$collisionId]['reversed_journal_id'] === null
        && ($after[$legacyReversal]['reversed_journal_id'] ?? null) === $legacyOriginal
        && $after[$legacyOriginal]['reversed_journal_id'] === null,
    'int link for both reversals, null for originals and ordinary journals', $after);
// Negative: another workspace of the same owner never lists these journals,
// and access that was revoked reads as not found, not as an empty page.
$otherPage = $t->check('other workspace lists none of these journals', $owner, 'GET',
    '/spaces/' . $other['id'] . '/journals', null, 200,
    static fn(array $v): bool => ($v['journals'] ?? null) === [] && array_key_exists('nextBeforeId', $v) && $v['nextBeforeId'] === null);
$t->check('revoked manager cannot list journals', $manager, 'GET', $base . '/journals', null, 404,
    static fn(array $v): bool => ($v['error'] ?? null) === 'space_not_found');
$t->check('owner cannot post with accounts of another workspace', $owner, 'POST',
    '/spaces/' . $other['id'] . '/journals',
    array_replace($ordinary, ['externalKey' => 'crossspace:' . $tag . ':post']), 404,
    static fn(array $v): bool => ($v['error'] ?? null) === 'account_not_found');
// Negative: capability 403 for a viewer posting, and a viewer still cannot reverse.
$t->check('regrant viewer for capability check', $owner, 'POST', $base . '/members',
    ['uid' => $manager, 'role' => 'viewer'], 200);
$t->check('viewer cannot post a journal', $manager, 'POST', $base . '/journals',
    array_replace($ordinary, ['externalKey' => 'viewer:' . $tag . ':post']), 403,
    static fn(array $v): bool => ($v['error'] ?? null) === 'permission_denied');
$t->check('viewer cannot reverse a journal', $manager, 'POST', $base . '/journals/' . $collisionId . '/reverse',
    null, 403, static fn(array $v): bool => ($v['error'] ?? null) === 'permission_denied');
$t->check('revoke viewer after capability check', $owner, 'DELETE', $base . '/members/' . $manager, null, 200);

// Reversal of a typed multi-currency journal (synthetic JPY account and quote).
\OC::$server->get(\OCP\IUserSession::class)->setUser(\OC::$server->get(\OCP\IUserManager::class)->get($owner));
$ledger = \OC::$server->get(\OCA\LibreFinance\Service\LedgerService::class);
$writer->insert('lf_accounts', ['space_id' => $spaceId, 'code' => 'JPY-' . strtoupper($tag), 'name' => 'Synthetic JPY account',
    'class' => 'asset', 'currency' => 'JPY', 'is_bank' => 0, 'active' => 1]);
$jpyAccount = (int)$db->lastInsertId('*PREFIX*lf_accounts');
$rev = new \OCA\LibreFinance\Domain\Currency\RateQuote($spaceId, 'JPY', 'BRL', '0.0345', '2026-01-10', 'manual', 'synthetic-rev-' . $tag);
$writer->insert('lf_fx_rates', [
    'space_id' => $spaceId, 'metadata_version' => 1, 'source_currency' => 'JPY', 'target_currency' => 'BRL',
    'source_precision' => 0, 'target_precision' => 2, 'rate' => $rev->rate, 'effective_on' => '2026-01-10',
    'source_type' => 'manual', 'source_ref' => 'synthetic-rev-' . $tag, 'fingerprint' => $rev->fingerprint(),
    'created_by' => $owner, 'created_at' => time(),
]);
$revRate = (int)$db->lastInsertId('*PREFIX*lf_fx_rates');
$multi = $ledger->postJournal($spaceId, $today, 'Synthetic JPY receipt to reverse', 'rev:' . $tag . ':jpy', [
    ['accountId' => $jpyAccount, 'functionalMinor' => 17250, 'kind' => 'conversion', 'originalCurrency' => 'JPY',
        'originalScale' => 0, 'originalMinor' => 5000, 'rateId' => $revRate],
    ['accountId' => $cash, 'functionalMinor' => -17250, 'kind' => 'conversion'],
]);
$postingRows = static function (int $journalId) use ($db): array {
    $q = $db->getQueryBuilder();
    $q->select('*')->from('lf_postings')
        ->where($q->expr()->eq('journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
        ->orderBy('account_id', 'ASC');
    return $q->executeQuery()->fetchAllAssociative();
};
// Baseline captured before the reversal so any mutation of posted facts is detectable.
$baselineRows = $postingRows((int)$multi['id']);
$multiReverse = $base . '/journals/' . $multi['id'] . '/reverse';
$multiReversal = $t->check('reverse the multi-currency journal', $owner, 'POST', $multiReverse, null, 200,
    static fn(array $v): bool => ($v['replayed'] ?? null) === false);
$originalRows = $postingRows((int)$multi['id']);
$t->record('reversal leaves the original postings immutable', $originalRows === $baselineRows
    && count($baselineRows) === 2, 'original postings identical before and after reversal',
    ['before' => $baselineRows, 'after' => $originalRows]);
$inverseRows = $postingRows((int)$multiReversal['id']);
$exact = count($originalRows) === 2 && count($inverseRows) === 2;
foreach ($originalRows as $index => $row) {
    $inverse = $inverseRows[$index] ?? [];
    $exact = $exact && (int)$inverse['account_id'] === (int)$row['account_id']
        && (int)$inverse['amount_minor'] === -(int)$row['amount_minor']
        && ($row['original_minor'] === null ? $inverse['original_minor'] === null
            : (int)$inverse['original_minor'] === -(int)$row['original_minor'])
        && $inverse['original_currency'] === $row['original_currency']
        && $inverse['fx_rate_id'] === $row['fx_rate_id'] && $inverse['fx_rate'] === $row['fx_rate']
        && $inverse['fx_effective_on'] === $row['fx_effective_on']
        && $inverse['fx_source_scale'] === $row['fx_source_scale']
        && $inverse['fx_target_scale'] === $row['fx_target_scale']
        && $inverse['fx_metadata_version'] === $row['fx_metadata_version']
        && $inverse['functional_currency'] === $row['functional_currency']
        && $inverse['functional_scale'] === $row['functional_scale']
        && $inverse['original_scale'] === $row['original_scale']
        && $inverse['leg_kind'] === $row['leg_kind'] && $inverse['policy_version'] === $row['policy_version'];
}
$t->record('reversal negates functional and original amounts and keeps the rate snapshot', $exact
    && (int)$inverseRows[0]['fx_rate_id'] + (int)$inverseRows[1]['fx_rate_id'] === $revRate,
    'exact inverse without a quote lookup', ['original' => $originalRows, 'inverse' => $inverseRows]);
$q = $db->getQueryBuilder();
$q->selectAlias($q->createFunction('SUM(original_minor)'), 'v')->from('lf_postings')
    ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
    ->andWhere($q->expr()->eq('original_currency', $q->createNamedParameter('JPY')));
$jpyNet = $q->executeQuery()->fetchOne();
$jpyStored = [];
foreach ([$originalRows, $inverseRows] as $rows) {
    foreach ($rows as $row) {
        if ($row['original_currency'] === 'JPY') {
            $jpyStored[] = $row['original_minor'] === null ? null : (int)$row['original_minor'];
        }
    }
}
sort($jpyStored);
$t->record('original JPY balance is restored by the reversal', $jpyNet !== null && (int)$jpyNet === 0
    && $jpyStored === [-5000, 5000],
    'JPY 5000 and its inverse net to zero');
$t->check('multi-currency reversal retried replays the same journal', $owner, 'POST', $multiReverse, null, 200,
    static fn(array $v): bool => ($v['replayed'] ?? null) === true && (int)($v['id'] ?? 0) === (int)$multiReversal['id']);
$t->check('multi-currency reversal cannot itself be reversed', $owner, 'POST',
    $base . '/journals/' . $multiReversal['id'] . '/reverse', null, 404,
    static fn(array $v): bool => ($v['error'] ?? null) === 'journal_not_found');
// Period-closure interleavings (#166). This process plays an in-flight posting:
// it opens its own transaction and passes the guard every posting path calls.
// While it holds that transaction a real HTTP request that must conflict with it
// is sent. With the locks in place the request cannot commit (busy, lock timeout
// or client timeout); without them it would commit at once and these fail.
$lockSpace = $t->check('create isolated period-lock workspace', $owner, 'POST', '/spaces',
    $workspace + ['name' => 'Synthetic period locks ' . $tag], 201);
$lockSpaceId = (int)$lockSpace['id'];
$lockBase = '/spaces/' . $lockSpaceId;
$lockYear = $t->check('create period-lock year', $owner, 'POST', $lockBase . '/fiscal-years',
    ['key' => 'lock-2051', 'label' => 'Synthetic lock 2051', 'startsOn' => '2051-01-01', 'endsOn' => '2051-12-31'], 201)['year'];
$lockYear = $t->check('create period-lock period', $owner, 'POST', $lockBase . '/fiscal-years/' . $lockYear['id'] . '/periods',
    ['key' => 'lock-2051-p', 'label' => 'Synthetic lock period', 'startsOn' => '2051-01-01', 'endsOn' => '2051-12-31',
        'expectedRevision' => $lockYear['revision']], 201)['year'];
$lockYear = $t->check('prepare period-lock year', $owner, 'POST', $lockBase . '/fiscal-years/' . $lockYear['id'] . '/prepare',
    ['expectedRevision' => $lockYear['revision']], 200)['year'];
$lockPeriod = $lockYear['periods'][0];
$periodGuard = \OC::$server->get(\OCA\LibreFinance\Service\FiscalPeriodService::class);
$isSqlite = $db->getDatabaseProvider() === \OCP\IDBConnection::PLATFORM_SQLITE;
$isBusy = static fn(array $r): bool => $r['code'] === 409
    && in_array($r['body']['error'] ?? null, ['fiscal_period_busy', 'account_reference_busy'], true);
// The response of a held request once the lock is released. A documented SQLite
// busy 409 (arriving early or after the 4 second window) is re-sent after the
// release; any other response, including transport errors, is returned as is.
$resolveHeld = static function (array $held, string $method, string $path, array $data) use ($t, $owner, $isSqlite, $isBusy): array {
    $response = $held['early'] ?? $held['final'];
    if ($isSqlite && $isBusy($response)) {
        return $t->request($owner, $method, $path, $data);
    }
    return $held['early'] === null ? $held['final'] : $t->request($owner, $method, $path, $data);
};
$prepareCurl = new \ReflectionMethod($t, 'prepareCurl');
$decodeCurl = new \ReflectionMethod($t, 'decode');
// The held transaction is the guarded in-flight operation. The real HTTP request is
// dispatched asynchronously and must still be pending after 4 seconds (blocked on the
// lock; on SQLite it may instead fail as busy). The held transaction is then COMMITTED
// and the same dispatched request is driven to completion: 'final' is its real answer.
$heldRun = static function (callable $guard, string $method, string $path, array $data, callable $observe)
use ($db, $t, $owner, $prepareCurl, $decodeCurl): array {
    $handle = null;
    $multi = null;
    $early = null;
    $db->beginTransaction();
    try {
        $guard();
        $handle = $prepareCurl->invoke($t, $owner, $method, $path, $data);
        $multi = curl_multi_init();
        curl_multi_add_handle($multi, $handle);
        $deadline = microtime(true) + 4;
        do {
            if (curl_multi_exec($multi, $running) !== CURLM_OK) {
                throw new \RuntimeException('curl_multi_exec failed');
            }
            if ($running > 0) {
                curl_multi_select($multi, 0.2);
            }
        } while ($running > 0 && microtime(true) < $deadline);
        if ($running === 0) {
            $early = $decodeCurl->invoke($t, $handle, curl_multi_getcontent($handle));
        }
        // Pending is not proof of contention: on MySQL/MariaDB and PostgreSQL
        // confirm that another session is really waiting on a database lock
        // (the request reached the guarded row) before releasing ours.
        $waiting = null;
        if ($early === null && $db->getDatabaseProvider() !== \OCP\IDBConnection::PLATFORM_SQLITE) {
            $isPg = $db->getDatabaseProvider() === \OCP\IDBConnection::PLATFORM_POSTGRES;
            // MySQL/MariaDB expose other sessions' transactions only with the PROCESS
            // privilege. Without it INNODB_TRX lists just our own transaction; that is
            // detected (fewer than two rows ever visible) and reported as an explicit
            // unobservable state (null) instead of a false negative.
            $sql = $isPg
                ? "SELECT COUNT(*), COUNT(*) FROM pg_stat_activity WHERE wait_event_type = 'Lock' AND datname = current_database()"
                : "SELECT COALESCE(SUM(CASE WHEN trx_state = 'LOCK WAIT' THEN 1 ELSE 0 END), 0), COUNT(*) FROM information_schema.INNODB_TRX";
            $waiting = false;
            $observable = $isPg;
            $probeUntil = microtime(true) + 5;
            do {
                curl_multi_exec($multi, $running);
                if ($isPg) {
                    // pg_stat_activity is snapshotted per transaction: refresh it each poll.
                    $db->executeQuery('SELECT pg_stat_clear_snapshot()')->fetchOne();
                }
                try {
                    $row = $db->executeQuery($sql)->fetchNumeric();
                } catch (\Throwable $probeError) {
                    // Without the PROCESS privilege MariaDB rejects INNODB_TRX
                    // (access denied) instead of listing only our own rows. This
                    // does not abort a MariaDB transaction: report unobservable.
                    if ($isPg) {
                        throw $probeError;
                    }
                    $observable = false;
                    break;
                }
                if ((int)$row[1] >= 2) {
                    $observable = true;
                }
                if ((int)$row[0] > 0) {
                    $waiting = true;
                    break;
                }
                usleep(100000);
            } while ($running > 0 && microtime(true) < $probeUntil);
            if (!$waiting && !$observable) {
                // Lock waits cannot be seen by this database account (no PROCESS
                // privilege): contention is proven only by the request staying
                // pending past the deadline and by the observed row state.
                $waiting = null;
            }
        }
        $observed = $observe(); // read before the lock is released
        $db->commit();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    try {
        $final = $early;
        if ($early === null) {
            do {
                if (curl_multi_exec($multi, $running) !== CURLM_OK) {
                    throw new \RuntimeException('curl_multi_exec failed');
                }
                if ($running > 0) {
                    curl_multi_select($multi, 0.2);
                }
            } while ($running > 0);
            $final = $decodeCurl->invoke($t, $handle, curl_multi_getcontent($handle));
        }
        return ['early' => $early, 'final' => $final, 'observed' => $observed, 'waiting' => $waiting];
    } finally {
        curl_multi_remove_handle($multi, $handle);
        curl_multi_close($multi);
    }
};

$held = $heldRun(
    static fn() => $periodGuard->assertPostingAllowed($lockSpaceId, '2051-04-01'),
    'POST', $lockBase . '/fiscal-periods/' . $lockPeriod['id'] . '/close',
    ['expectedRevision' => $lockPeriod['revision'], 'reason' => 'Synthetic held close'],
    static function () use ($db, $lockPeriod): mixed {
        $q = $db->getQueryBuilder();
        $q->select('status')->from('lf_fiscal_periods')
            ->where($q->expr()->eq('id', $q->createNamedParameter((int)$lockPeriod['id'], IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchOne();
    },
);
$t->record('close cannot commit while an in-flight post holds the period check',
    $held['observed'] === 'open' && $held['waiting'] !== false
        && ($held['early'] === null || ($isSqlite && $isBusy($held['early']))),
    $held['early'] === null ? 'waited for the lock' : 'HTTP ' . $held['early']['code'],
    ['early' => $held['early'], 'status' => $held['observed']]);
$heldCloseFinal = $resolveHeld($held, 'POST', $lockBase . '/fiscal-periods/' . $lockPeriod['id'] . '/close',
    ['expectedRevision' => $lockPeriod['revision'], 'reason' => 'Synthetic held close']);
$t->record('the waiting close succeeds once the in-flight post releases the period',
    $heldCloseFinal['code'] === 200, 'HTTP ' . $heldCloseFinal['code'], ['final' => $heldCloseFinal]);

$held = $heldRun(
    static fn() => $periodGuard->assertPostingAllowed($lockSpaceId, '2056-05-05'),
    'POST', $lockBase . '/fiscal-years',
    ['key' => 'lock-2056', 'label' => 'Synthetic lock 2056', 'startsOn' => '2056-01-01', 'endsOn' => '2056-12-31'],
    static function () use ($db, $lockSpaceId): mixed {
        $q = $db->getQueryBuilder();
        $q->select($q->createFunction('COUNT(*)'))->from('lf_fiscal_years')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($lockSpaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('public_key', $q->createNamedParameter('lock-2056')));
        return (int)$q->executeQuery()->fetchOne();
    },
);
$t->record('a covering period cannot be defined over an in-flight uncovered post',
    $held['observed'] === 0 && $held['waiting'] !== false
        && ($held['early'] === null || ($isSqlite && $isBusy($held['early']))),
    $held['early'] === null ? 'waited for the lock' : 'HTTP ' . $held['early']['code'],
    ['early' => $held['early'], 'definitions' => $held['observed']]);
$heldDefinitionFinal = $resolveHeld($held, 'POST', $lockBase . '/fiscal-years',
    ['key' => 'lock-2056', 'label' => 'Synthetic lock 2056', 'startsOn' => '2056-01-01', 'endsOn' => '2056-12-31']);
$t->record('the waiting definition succeeds once the in-flight post releases the workspace',
    $heldDefinitionFinal['code'] === 201, 'HTTP ' . $heldDefinitionFinal['code'], ['final' => $heldDefinitionFinal]);
$lockAccounts = array_column($t->check('read period-lock accounts', $owner, 'GET', $lockBase . '/accounts', null, 200)['accounts'], 'id', 'code');
$t->check('an uncovered date still accepts a new posting', $owner, 'POST', $lockBase . '/journals',
    ['debitId' => (int)$lockAccounts['5000'], 'creditId' => (int)$lockAccounts['1000'], 'amountMinor' => 10,
        'date' => '2057-01-01', 'memo' => 'Synthetic uncovered posting', 'externalKey' => 'lock:uncovered:' . $tag],
    201, static fn(array $v): bool => ($v['replayed'] ?? null) === false);

// Close-first order (#166): this process plays an in-flight close that holds the
// period row lock and has flipped the status, uncommitted. A real HTTP post into
// that period must not commit while the lock is held (a guard that read the stale
// 'open' status before waiting would commit it). After the close commits the post
// must be rejected with fiscal_period_closed and leave no trace.
$closeYear = $t->check('create close-first year', $owner, 'POST', $lockBase . '/fiscal-years',
    ['key' => 'lock-2058', 'label' => 'Synthetic lock 2058', 'startsOn' => '2058-01-01', 'endsOn' => '2058-12-31'], 201)['year'];
$closeYear = $t->check('create close-first period', $owner, 'POST', $lockBase . '/fiscal-years/' . $closeYear['id'] . '/periods',
    ['key' => 'lock-2058-p', 'label' => 'Synthetic close-first period', 'startsOn' => '2058-01-01', 'endsOn' => '2058-12-31',
        'expectedRevision' => $closeYear['revision']], 201)['year'];
$closeYear = $t->check('prepare close-first year', $owner, 'POST', $lockBase . '/fiscal-years/' . $closeYear['id'] . '/prepare',
    ['expectedRevision' => $closeYear['revision']], 200)['year'];
$closeFirstId = (int)$closeYear['periods'][0]['id'];
$closeFirstKey = 'lock:close-first:' . $tag;
$countJournals = static function () use ($db, $lockSpaceId, $closeFirstKey): array {
    $q = $db->getQueryBuilder();
    $q->select($q->createFunction('COUNT(*)'))->from('lf_journals')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($lockSpaceId, IQueryBuilder::PARAM_INT)));
    $all = (int)$q->executeQuery()->fetchOne();
    $q = $db->getQueryBuilder();
    $q->select($q->createFunction('COUNT(*)'))->from('lf_journals')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($lockSpaceId, IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->eq('external_key', $q->createNamedParameter($closeFirstKey)));
    $q2 = $db->getQueryBuilder();
    $q2->select($q2->createFunction('COUNT(*)'))->from('lf_audit')
        ->where($q2->expr()->eq('space_id', $q2->createNamedParameter($lockSpaceId, IQueryBuilder::PARAM_INT)));
    return ['journals' => $all, 'keyed' => (int)$q->executeQuery()->fetchOne(), 'audit' => (int)$q2->executeQuery()->fetchOne()];
};
$beforeCloseFirst = $countJournals();
$closeFirstPost = ['debitId' => (int)$lockAccounts['5000'], 'creditId' => (int)$lockAccounts['1000'], 'amountMinor' => 10,
    'date' => '2058-06-01', 'memo' => 'Synthetic close-first posting', 'externalKey' => $closeFirstKey];
// The simulated close is COMMITTED while the post waits: the same dispatched
// request must then fail with 409 fiscal_period_closed and leave no trace.
$heldClose = $heldRun(
    static function () use ($periodGuard, $lockSpaceId, $db, $closeFirstId): void {
        $periodGuard->assertPostingAllowed($lockSpaceId, '2058-06-01'); // takes the period lock, like close()
        $u = $db->getQueryBuilder();
        $u->update('lf_fiscal_periods')->set('status', $u->createNamedParameter('closed'))
            ->where($u->expr()->eq('id', $u->createNamedParameter($closeFirstId, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
    },
    'POST', $lockBase . '/journals', $closeFirstPost,
    static fn(): array => $countJournals(), // read while the in-flight close still holds the lock
);
$closeFirstFinal = $resolveHeld($heldClose, 'POST', $lockBase . '/journals', $closeFirstPost); // SQLite: busy while held, re-sent after commit
$closeFirstAfter = $countJournals();
$t->record('a post cannot commit while an in-flight close holds the period lock',
    $heldClose['observed']['keyed'] === 0 && $heldClose['observed']['journals'] === $beforeCloseFirst['journals']
    && ($heldClose['waiting'] ?? null) !== false
    && ($heldClose['early'] === null || ($isSqlite && $isBusy($heldClose['early']))),
    $heldClose['early'] === null ? 'waited for the lock' : 'HTTP ' . $heldClose['early']['code'],
    ['early' => $heldClose['early'], 'observed' => $heldClose['observed']]);
$t->record('the blocked post is rejected with fiscal_period_closed after the close commits',
    $closeFirstFinal['code'] === 409 && ($closeFirstFinal['body']['error'] ?? null) === 'fiscal_period_closed'
    && $closeFirstAfter === $beforeCloseFirst,
    'HTTP ' . $closeFirstFinal['code'] . ' fiscal_period_closed, no journal or audit row',
    ['final' => $closeFirstFinal, 'before' => $beforeCloseFirst, 'after' => $closeFirstAfter]);
// Restore the open state of the synthetic fixture, then commit the key in the open period.
$u = $db->getQueryBuilder();
$u->update('lf_fiscal_periods')->set('status', $u->createNamedParameter('open'))
    ->where($u->expr()->eq('id', $u->createNamedParameter($closeFirstId, IQueryBuilder::PARAM_INT)))
    ->executeStatement();
$t->check('commit the close-first key in the open period', $owner, 'POST', $lockBase . '/journals',
    $closeFirstPost, 201, static fn(array $v): bool => ($v['replayed'] ?? null) === false);
$t->record('exactly one journal exists for the close-first key before closing',
    $countJournals()['keyed'] === 1, 'one keyed journal', ['counts' => $countJournals()]);
// Deterministic closed state through the real service, then the same new post
// must be rejected and leave journals and audit rows unchanged.
$closeFirstPeriod = $closeYear['periods'][0];
$preClosed = $countJournals();
$t->check('close the close-first period', $owner, 'POST', $lockBase . '/fiscal-periods/' . $closeFirstId . '/close',
    ['expectedRevision' => $closeFirstPeriod['revision'], 'reason' => 'Synthetic close-first close'], 200);
$afterClose = $countJournals();
$t->check('a new post after the close commits is rejected', $owner, 'POST', $lockBase . '/journals',
    ['debitId' => (int)$lockAccounts['5000'], 'creditId' => (int)$lockAccounts['1000'], 'amountMinor' => 10,
        'date' => '2058-06-01', 'memo' => 'Synthetic close-first posting', 'externalKey' => $closeFirstKey . ':after'],
    409, static fn(array $v): bool => ($v['error'] ?? null) === 'fiscal_period_closed');
$t->check('an identical retry of the committed key replays after the period closed', $owner, 'POST',
    $lockBase . '/journals',
    ['debitId' => (int)$lockAccounts['5000'], 'creditId' => (int)$lockAccounts['1000'], 'amountMinor' => 10,
        'date' => '2058-06-01', 'memo' => 'Synthetic close-first posting', 'externalKey' => $closeFirstKey],
    201, static fn(array $v): bool => ($v['replayed'] ?? null) === true);
$finalCounts = $countJournals();
$t->record('failed close-first post leaves journals and audit unchanged',
    $finalCounts['journals'] === $afterClose['journals'] && $finalCounts['audit'] === $afterClose['audit']
    && $afterClose['journals'] === $preClosed['journals'] && $afterClose['audit'] === $preClosed['audit'] + 1,
    'journal count and audit count unchanged after denial', ['before' => $preClosed, 'after' => $afterClose, 'final' => $finalCounts]);

// Identical-retry race (#166), deterministic and service-level: the period
// guard is replaced by a double that, at the moment the guard runs (after the
// retry's replay lookup missed), commits the identical journal and closes the
// period, then reports the closure. The retry must resolve to the committed
// journal as a replay; a different hash conflicts; a new key is denied.
$raceYear = $t->check('create replay-race year', $owner, 'POST', $lockBase . '/fiscal-years',
    ['key' => 'lock-2059', 'label' => 'Synthetic lock 2059', 'startsOn' => '2059-01-01', 'endsOn' => '2059-12-31'], 201)['year'];
$raceYear = $t->check('create replay-race period', $owner, 'POST', $lockBase . '/fiscal-years/' . $raceYear['id'] . '/periods',
    ['key' => 'lock-2059-p', 'label' => 'Synthetic replay-race period', 'startsOn' => '2059-01-01', 'endsOn' => '2059-12-31',
        'expectedRevision' => $raceYear['revision']], 201)['year'];
$raceYear = $t->check('prepare replay-race year', $owner, 'POST', $lockBase . '/fiscal-years/' . $raceYear['id'] . '/prepare',
    ['expectedRevision' => $raceYear['revision']], 200)['year'];
$racePeriod = $raceYear['periods'][0];
$raceKey = 'lock:replay-race:' . $tag;
$raceDebit = (int)$lockAccounts['5000'];
$raceCredit = (int)$lockAccounts['1000'];
$realLedger = \OC::$server->get(\OCA\LibreFinance\Service\LedgerService::class);
$raceHook = static function () use ($db, $realLedger, $periodGuard, $lockSpaceId, $racePeriod, $raceDebit, $raceCredit, $raceKey): void {
    $db->commit(); // end the retry's read-only transaction so the other writer can commit
    $realLedger->createJournal($lockSpaceId, $raceDebit, $raceCredit, 10, '2059-03-01', 'Synthetic replay race', $raceKey);
    $periodGuard->close($lockSpaceId, (int)$racePeriod['id'], (int)$racePeriod['revision'], 'Synthetic replay-race close');
    $db->beginTransaction(); // the retry's own rollback closes this one
};
$raceGuard = new class($periodGuard, $raceHook) extends \OCA\LibreFinance\Service\FiscalPeriodService {
    private bool $armed = true;
    public function __construct(private \OCA\LibreFinance\Service\FiscalPeriodService $inner, private \Closure $hook) {}
    public function disarm(): void {
        $this->armed = false;
    }
    public function rearm(\Closure $hook): void {
        $this->hook = $hook;
        $this->armed = true;
    }
    public function assertPostingAllowed(int $spaceId, string $date): void {
        if ($this->armed) {
            $this->armed = false;
            ($this->hook)();
            throw new \DomainException('fiscal_period_closed');
        }
        $this->inner->assertPostingAllowed($spaceId, $date);
    }
};
$raceLedger = new \OCA\LibreFinance\Service\LedgerService($db, $writer,
    \OC::$server->get(\OCA\LibreFinance\Service\AccessService::class),
    \OC::$server->get(\OCA\LibreFinance\Service\JournalClaimService::class),
    \OC::$server->get(\OCA\LibreFinance\Service\CategoryService::class),
    \OC::$server->get(\OCA\LibreFinance\Service\CustomFieldService::class),
    \OC::$server->get(\OCA\LibreFinance\Service\PaymentMethodService::class),
    \OC::$server->get(\OCA\LibreFinance\Service\AccountReferenceGuard::class),
    $raceGuard);
$raceBefore = $countJournals();
$raceReplay = $raceLedger->createJournal($lockSpaceId, $raceDebit, $raceCredit, 10, '2059-03-01', 'Synthetic replay race', $raceKey);
$raceAfter = $countJournals();
$q = $db->getQueryBuilder();
$q->select('id')->from('lf_journals')
    ->where($q->expr()->eq('space_id', $q->createNamedParameter($lockSpaceId, IQueryBuilder::PARAM_INT)))
    ->andWhere($q->expr()->eq('external_key', $q->createNamedParameter($raceKey)));
$raceRows = $q->executeQuery()->fetchAllAssociative();
$t->record('an identical retry that races a commit and a close replays the original journal',
    ($raceReplay['replayed'] ?? null) === true && count($raceRows) === 1
    && (int)$raceReplay['id'] === (int)$raceRows[0]['id']
    && $raceAfter['journals'] === $raceBefore['journals'] + 1 && $raceAfter['audit'] === $raceBefore['audit'] + 2,
    'replayed=true, original id, one journal, no extra audit from the retry',
    ['replay' => $raceReplay, 'rows' => $raceRows, 'before' => $raceBefore, 'after' => $raceAfter]);
$raceConflict = null;
try {
    $raceLedger->createJournal($lockSpaceId, $raceDebit, $raceCredit, 11, '2059-03-01', 'Synthetic replay race', $raceKey);
} catch (\DomainException $e) {
    $raceConflict = $e->getMessage();
}
$t->record('a changed retry of the committed key is an idempotency conflict', $raceConflict === 'idempotency_conflict',
    'idempotency_conflict', ['error' => $raceConflict]);
// Changed-hash retry that MISSES the first lookup: the re-armed double commits the
// winner and closes the period at guard time. The recovery after the rollback must
// compare the request hash and raise idempotency_conflict, never return a replay.
$changedYear = $t->check('create changed-retry year', $owner, 'POST', $lockBase . '/fiscal-years',
    ['key' => 'lock-2060', 'label' => 'Synthetic lock 2060', 'startsOn' => '2060-01-01', 'endsOn' => '2060-12-31'], 201)['year'];
$changedYear = $t->check('create changed-retry period', $owner, 'POST', $lockBase . '/fiscal-years/' . $changedYear['id'] . '/periods',
    ['key' => 'lock-2060-p', 'label' => 'Synthetic changed-retry period', 'startsOn' => '2060-01-01', 'endsOn' => '2060-12-31',
        'expectedRevision' => $changedYear['revision']], 201)['year'];
$changedYear = $t->check('prepare changed-retry year', $owner, 'POST', $lockBase . '/fiscal-years/' . $changedYear['id'] . '/prepare',
    ['expectedRevision' => $changedYear['revision']], 200)['year'];
$changedPeriod = $changedYear['periods'][0];
$changedKey = 'lock:changed-race:' . $tag;
$raceGuard->rearm(static function () use ($db, $realLedger, $periodGuard, $lockSpaceId, $changedPeriod, $raceDebit, $raceCredit, $changedKey): void {
    $db->commit();
    $realLedger->createJournal($lockSpaceId, $raceDebit, $raceCredit, 10, '2060-03-01', 'Synthetic changed race', $changedKey);
    $periodGuard->close($lockSpaceId, (int)$changedPeriod['id'], (int)$changedPeriod['revision'], 'Synthetic changed-retry close');
    $db->beginTransaction();
});
$changedBefore = $countJournals();
$changedError = null;
$changedResult = null;
try {
    $changedResult = $raceLedger->createJournal($lockSpaceId, $raceDebit, $raceCredit, 11, '2060-03-01', 'Synthetic changed race', $changedKey);
} catch (\DomainException $e) {
    $changedError = $e->getMessage();
}
$changedAfter = $countJournals();
$t->record('a changed retry that misses the first lookup is an idempotency conflict, not a replay',
    $changedError === 'idempotency_conflict' && $changedResult === null
    && $changedAfter['journals'] === $changedBefore['journals'] + 1 && $changedAfter['audit'] === $changedBefore['audit'] + 2,
    'idempotency_conflict, only the winner committed',
    ['error' => $changedError, 'result' => $changedResult, 'before' => $changedBefore, 'after' => $changedAfter]);
// The changed-retry scenario above committed its own winner; the denial below is
// measured against the state immediately before the denied operation.
$raceAfter = $countJournals();
$raceDenied = null;
try {
    $raceLedger->createJournal($lockSpaceId, $raceDebit, $raceCredit, 10, '2059-03-01', 'Synthetic replay race', $raceKey . ':new');
} catch (\DomainException $e) {
    $raceDenied = $e->getMessage();
}
$raceFinal = $countJournals();
$t->record('a new key into the closed period is denied and leaves journals and audit unchanged',
    $raceDenied === 'fiscal_period_closed' && $raceFinal['journals'] === $raceAfter['journals']
    && $raceFinal['audit'] === $raceAfter['audit'],
    'fiscal_period_closed, counts unchanged', ['error' => $raceDenied, 'after' => $raceAfter, 'final' => $raceFinal]);

// Reversal replay ordering proof (#166), deterministic and lock-free: a double
// that counts period-lock attempts. A committed reversal must replay without
// touching the lock; a genuinely new reversal must reach it.
$reverseLockProbe = new class($periodGuard) extends \OCA\LibreFinance\Service\FiscalPeriodService {
    public int $locks = 0;
    public function __construct(private \OCA\LibreFinance\Service\FiscalPeriodService $inner) {}
    public function lockPeriodClosed(int $spaceId, string $date): bool {
        ++$this->locks;
        return $this->inner->lockPeriodClosed($spaceId, $date);
    }
};
$probeLedger = new \OCA\LibreFinance\Service\LedgerService($db, $writer,
    \OC::$server->get(\OCA\LibreFinance\Service\AccessService::class),
    \OC::$server->get(\OCA\LibreFinance\Service\JournalClaimService::class),
    \OC::$server->get(\OCA\LibreFinance\Service\CategoryService::class),
    \OC::$server->get(\OCA\LibreFinance\Service\CustomFieldService::class),
    \OC::$server->get(\OCA\LibreFinance\Service\PaymentMethodService::class),
    \OC::$server->get(\OCA\LibreFinance\Service\AccountReferenceGuard::class),
    $reverseLockProbe);
$firstReversal = $realLedger->reverse($lockSpaceId, (int)$raceReplay['id']);
$reverseLockProbe->locks = 0;
$reversalReplay = $probeLedger->reverse($lockSpaceId, (int)$raceReplay['id']);
$t->record('a committed reversal replays without taking the period lock',
    ($reversalReplay['replayed'] ?? null) === true && (int)$reversalReplay['id'] === (int)$firstReversal['id']
    && $reverseLockProbe->locks === 0,
    'replayed=true, original reversal id, zero period lock attempts',
    ['first' => $firstReversal, 'replay' => $reversalReplay, 'locks' => $reverseLockProbe->locks]);
$q = $db->getQueryBuilder();
$q->select('id')->from('lf_journals')
    ->where($q->expr()->eq('space_id', $q->createNamedParameter($lockSpaceId, IQueryBuilder::PARAM_INT)))
    ->andWhere($q->expr()->eq('external_key', $q->createNamedParameter($changedKey)));
$unreversedId = (int)$q->executeQuery()->fetchOne();
$reverseLockProbe->locks = 0;
$newReversal = $probeLedger->reverse($lockSpaceId, $unreversedId);
$t->record('a new reversal still takes the period lock',
    $reverseLockProbe->locks >= 1 && ($newReversal['replayed'] ?? false) !== true && (int)$newReversal['id'] > 0,
    'at least one lock attempt, a fresh reversal', ['result' => $newReversal, 'locks' => $reverseLockProbe->locks]);

// Closed receiving period (#166): a double reports today's period as closed.
// An already reversed journal still replays the first reversal id; a journal
// with no prior reversal is denied with balances, journals and audit unchanged.
$closedToday = new class($periodGuard) extends \OCA\LibreFinance\Service\FiscalPeriodService {
    public function __construct(private \OCA\LibreFinance\Service\FiscalPeriodService $inner) {}
    public function lockPeriodClosed(int $spaceId, string $date): bool {
        return true;
    }
};
$closedLedger = new \OCA\LibreFinance\Service\LedgerService($db, $writer,
    \OC::$server->get(\OCA\LibreFinance\Service\AccessService::class),
    \OC::$server->get(\OCA\LibreFinance\Service\JournalClaimService::class),
    \OC::$server->get(\OCA\LibreFinance\Service\CategoryService::class),
    \OC::$server->get(\OCA\LibreFinance\Service\CustomFieldService::class),
    \OC::$server->get(\OCA\LibreFinance\Service\PaymentMethodService::class),
    \OC::$server->get(\OCA\LibreFinance\Service\AccountReferenceGuard::class),
    $closedToday);
$closedReplay = $closedLedger->reverse($lockSpaceId, (int)$raceReplay['id']);
$t->record('a reversal replay into a now-closed period returns the first reversal',
    ($closedReplay['replayed'] ?? null) === true && (int)$closedReplay['id'] === (int)$firstReversal['id'],
    'replayed=true, first reversal id', ['first' => $firstReversal, 'replay' => $closedReplay]);
$closedFresh = $realLedger->createJournal($lockSpaceId, $raceDebit, $raceCredit, 10, '2057-02-01', 'Synthetic closed reversal control', $raceKey . ':closed-control');
$beforeDenied = $countJournals();
$deniedError = null;
try {
    $closedLedger->reverse($lockSpaceId, (int)$closedFresh['id']);
} catch (\DomainException $e) {
    $deniedError = $e->getMessage();
}
$afterDenied = $countJournals();
$t->record('a reversal with no prior reversal into a closed period is still denied',
    $deniedError === 'fiscal_period_closed' && $afterDenied['journals'] === $beforeDenied['journals']
    && $afterDenied['audit'] === $beforeDenied['audit'],
    'fiscal_period_closed, counts unchanged', ['error' => $deniedError, 'before' => $beforeDenied, 'after' => $afterDenied]);

\OC::$server->get(\OCP\IUserSession::class)->setUser(null);

// ---- Dimension allocations of immutable postings (#168, synthetic data only) ----
$countRows = static function (string $table, int $forSpace) use ($db): int {
    $q = $db->getQueryBuilder();
    $q->select($q->func()->count('*'))->from($table)
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($forSpace, IQueryBuilder::PARAM_INT)));
    return (int)$q->executeQuery()->fetchOne();
};
$mkDefinition = static function (int $forSpace, string $code) use ($t, $owner): string {
    $def = $t->check('create allocation dimension ' . $code, $owner, 'POST', '/spaces/' . $forSpace . '/dimensions',
        ['code' => $code, 'label' => 'Synthetic ' . $code], 201);
    return (string)$def['id'];
};
$mkValue = static function (int $forSpace, string $definition, string $code, string $label, ?int $parent = null)
    use ($t, $owner): array {
    $body = ['code' => $code, 'label' => $label] + ($parent === null ? [] : ['parentId' => $parent]);
    return $t->check('create allocation value ' . $code, $owner, 'POST',
        '/spaces/' . $forSpace . '/dimensions/' . $definition . '/values', $body, 201);
};
$costDef = $mkDefinition($spaceId, 'ACOST' . $tag);
$projDef = $mkDefinition($spaceId, 'APROJ' . $tag);
$valA = $mkValue($spaceId, $costDef, 'A' . $tag, 'Alpha centre');
$valB = $mkValue($spaceId, $costDef, 'B' . $tag, 'Beta centre');
$valC = $mkValue($spaceId, $costDef, 'C' . $tag, 'Gamma centre');
$valAChild = $mkValue($spaceId, $costDef, 'AK' . $tag, 'Alpha child', (int)$valA['id']);
$valP1 = $mkValue($spaceId, $projDef, 'P1' . $tag, 'Project one');
$valP2 = $mkValue($spaceId, $projDef, 'P2' . $tag, 'Project two');
$foreignDef = $mkDefinition((int)$other['id'], 'AFOR' . $tag);
$foreignVal = $mkValue((int)$other['id'], $foreignDef, 'F' . $tag, 'Foreign value');
$alloc = static fn(int $leg, string $def, array $value, int $amount): array => [
    'legIndex' => $leg, 'definitionId' => (int)$def, 'valueId' => (int)$value['id'], 'amountMinor' => $amount];
$postAlloc = static function (string $label, string $key, array $allocations, int $code, ?callable $verify = null,
    int $amount = 10001) use ($t, $owner, $base, $expense, $cash, $today): array {
    return $t->check($label, $owner, 'POST', $base . '/journals', [
        'debitId' => $expense, 'creditId' => $cash, 'amountMinor' => $amount, 'date' => $today,
        'memo' => 'Synthetic allocation fixture', 'externalKey' => $key, 'allocations' => $allocations,
    ], $code, $verify);
};
$errorIs = static fn(string $error): callable => static fn(array $v): bool => ($v['error'] ?? null) === $error;

// Exact uneven 100.01 split in thirds on one dimension plus a second independent dimension.
$splitKey = 'alloc-split-' . $tag;
$split = [
    $alloc(0, $costDef, $valA, 3334), $alloc(0, $costDef, $valB, 3334), $alloc(0, $costDef, $valC, 3333),
    $alloc(0, $projDef, $valP1, 6000), $alloc(0, $projDef, $valP2, 4001),
    $alloc(1, $costDef, $valA, -3334), $alloc(1, $costDef, $valB, -3334), $alloc(1, $costDef, $valC, -3333),
];
$rowsBefore = $countRows('lf_posting_allocations', $spaceId);
$journalsBefore = $countRows('lf_journals', $spaceId);
$rejected = [
    ['gap', [$alloc(0, $costDef, $valA, 3334), $alloc(0, $costDef, $valB, 3334)], 'allocation_gap', 422],
    ['over-allocation', [$alloc(0, $costDef, $valA, 10001), $alloc(0, $costDef, $valB, 1)], 'allocation_over_allocated', 422],
    ['duplicate value', [$alloc(0, $costDef, $valA, 5000), $alloc(0, $costDef, $valA, 5001)], 'allocation_ambiguous', 422],
    ['value with its own ancestor', [$alloc(0, $costDef, $valA, 5000), $alloc(0, $costDef, $valAChild, 5001)],
        'allocation_ambiguous', 422],
    ['wrong sign', [$alloc(0, $costDef, $valA, -10001)], 'allocation_sign_mismatch', 422],
    ['zero amount', [$alloc(0, $costDef, $valA, 0), $alloc(0, $costDef, $valB, 10001)], 'allocation_zero_amount', 422],
    ['unknown leg', [$alloc(5, $costDef, $valA, 10001)], 'invalid_allocation', 422],
    ['malformed row', [['legIndex' => 0, 'valueId' => (int)$valA['id']]], 'invalid_allocation', 422],
    ['string amount', [['legIndex' => 0, 'definitionId' => (int)$costDef, 'valueId' => (int)$valA['id'],
        'amountMinor' => '10001']], 'invalid_allocation', 422],
    ['foreign definition', [$alloc(0, $foreignDef, $foreignVal, 10001)], 'dimension_definition_not_found', 404],
    ['foreign value in own definition', [$alloc(0, $costDef, $foreignVal, 10001)], 'dimension_value_not_found', 404],
    ['value of another definition', [$alloc(0, $costDef, $valP1, 10001)], 'dimension_value_not_found', 404],
];
foreach ($rejected as $i => [$name, $rows, $error, $status]) {
    $postAlloc('allocation rejected: ' . $name, 'alloc-bad-' . $i . '-' . $tag, $rows, $status, $errorIs($error));
}
$t->record('rejected allocations leave no journal, posting or allocation behind',
    $countRows('lf_posting_allocations', $spaceId) === $rowsBefore && $countRows('lf_journals', $spaceId) === $journalsBefore,
    'row counts unchanged', ['rows' => $rowsBefore, 'journals' => $journalsBefore]);

$first = $postAlloc('post journal with exact uneven multi-dimension allocations', $splitKey, $split, 201,
    static fn(array $v): bool => ($v['replayed'] ?? null) === false);
$journalAllocations = $t->check('read journal allocations', $owner, 'GET', $base . '/journals/' . $first['id'] . '/allocations',
    null, 200, static fn(array $v): bool => count($v['allocations']) === 8 && $v['nextAfterId'] === null);
$sums = [];
foreach ($journalAllocations['allocations'] as $row) {
    $sums[$row['postingId'] . ':' . $row['definitionId']] = ($sums[$row['postingId'] . ':' . $row['definitionId']] ?? 0) + $row['amountMinor'];
}
sort($sums);
$t->record('allocations reconcile exactly per posting and dimension with signed amounts',
    $sums === [-10001, 10001, 10001] && array_column(array_filter($journalAllocations['allocations'],
        static fn(array $r): bool => $r['definitionId'] === $costDef && $r['amountMinor'] > 0), 'amountMinor') === [3334, 3334, 3333],
    'debit 10001 on both dimensions, credit -10001 on cost; uneven 3334/3334/3333', $sums);
$firstRow = $journalAllocations['allocations'][0];
$t->check('allocation snapshot carries code, label and revision', $owner, 'GET',
    $base . '/postings/' . $firstRow['postingId'] . '/allocations', null, 200,
    static fn(array $v): bool => $v['allocations'] !== [] && $v['allocations'][0]['valueCode'] === 'A' . $tag
        && $v['allocations'][0]['valueLabel'] === 'Alpha centre' && $v['allocations'][0]['valueRevision'] === 1
        && $v['allocations'][0]['reversalOfId'] === null);
$t->check('allocation keyset cursor returns the remaining rows', $owner, 'GET',
    $base . '/journals/' . $first['id'] . '/allocations?afterId=' . $firstRow['id'], null, 200,
    static fn(array $v): bool => count($v['allocations']) === 7 && $v['nextAfterId'] === null);
$t->check('allocation cursor rejects a negative value', $owner, 'GET',
    $base . '/journals/' . $first['id'] . '/allocations?afterId=-1', null, 422, $errorIs('invalid_cursor'));

// Duplicate request: replay never allocates twice and a changed retry is a conflict.
$t->check('duplicate request replays without allocating twice', $owner, 'POST', $base . '/journals', [
    'debitId' => $expense, 'creditId' => $cash, 'amountMinor' => 10001, 'date' => $today,
    'memo' => 'Synthetic allocation fixture', 'externalKey' => $splitKey, 'allocations' => array_reverse($split),
], 201, static fn(array $v): bool => ($v['replayed'] ?? null) === true && (int)$v['id'] === (int)$first['id']);
$postAlloc('same key with different allocations conflicts', $splitKey,
    [$alloc(0, $costDef, $valA, 10001), $alloc(1, $costDef, $valA, -10001)], 409, $errorIs('idempotency_conflict'));
$postAlloc('same key without allocations conflicts', $splitKey, [], 409, $errorIs('idempotency_conflict'));

// Concurrent identical requests: one journal, one set of allocations.
$concurrentKey = 'alloc-parallel-' . $tag;
$concurrentBody = ['debitId' => $expense, 'creditId' => $cash, 'amountMinor' => 10001, 'date' => $today,
    'memo' => 'Synthetic allocation fixture', 'externalKey' => $concurrentKey, 'allocations' => $split];
$concurrentRequest = ['user' => $owner, 'method' => 'POST', 'path' => $base . '/journals', 'data' => $concurrentBody];
$concurrent = $t->parallel($concurrentRequest, $concurrentRequest);
$concurrentIds = array_unique(array_map(static fn(array $r): int => (int)($r['body']['id'] ?? 0), $concurrent));
$concurrentFresh = array_filter($concurrent, static fn(array $r): bool => ($r['body']['replayed'] ?? null) === false);
$t->record('concurrent identical allocated requests create one journal with one allocation set',
    count($concurrentIds) === 1 && $concurrentIds[0] > 0 && count($concurrentFresh) === 1
        && $countRows('lf_posting_allocations', $spaceId) === $rowsBefore + 16,
    'two successes, one new journal, 8 more allocation rows', $concurrent);
$firstAllocationRow = $db->getQueryBuilder();
$firstAllocationRow->select('posting_id', 'value_id')->from('lf_posting_allocations')
    ->where($firstAllocationRow->expr()->eq('id', $firstAllocationRow->createNamedParameter((int)$firstRow['id'], IQueryBuilder::PARAM_INT)));
$existingRow = $firstAllocationRow->executeQuery()->fetchAssociative();
$duplicateError = null;
try {
    $writer->insert('lf_posting_allocations', [
        'space_id' => $spaceId, 'journal_id' => (int)$first['id'], 'posting_id' => (int)$existingRow['posting_id'],
        'definition_id' => (int)$costDef, 'value_id' => (int)$existingRow['value_id'], 'amount_minor' => 1,
        'definition_code' => 'x', 'value_code' => 'x', 'value_label' => 'x', 'value_revision' => 1, 'created_at' => time(),
    ]);
} catch (\OCP\DB\Exception $e) {
    $duplicateError = $e->getReason();
}
$t->record('the unique key per posting and value backs idempotent replay',
    $duplicateError === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION, 'unique constraint violation');

// Compatibility: unallocated postings and an unrelated plain posting behave as before.
$t->check('historic unallocated journal has no allocations', $owner, 'GET',
    $base . '/journals/' . $collisionId . '/allocations', null, 200,
    static fn(array $v): bool => $v['allocations'] === [] && $v['nextAfterId'] === null);
$plain = $t->check('plain journal without allocations is unchanged', $owner, 'POST', $base . '/journals',
    array_replace($ordinary, ['externalKey' => 'alloc-plain-' . $tag]), 201, static fn(array $v): bool => ($v['replayed'] ?? null) === false);
$t->check('plain journal has no allocations', $owner, 'GET', $base . '/journals/' . $plain['id'] . '/allocations',
    null, 200, static fn(array $v): bool => $v['allocations'] === []);

// Immutable history: relabel and archive never alter the stored snapshot.
$t->check('relabel an allocated value', $owner, 'PUT', $base . '/dimension-values/' . $valA['id'],
    ['label' => 'Alpha renamed', 'expectedRevision' => 1], 200);
$t->check('archive an allocated value', $owner, 'PUT', $base . '/dimension-values/' . $valA['id'] . '/archive',
    ['archived' => true, 'expectedRevision' => 2], 200);
$t->check('historic snapshot is unchanged after relabel and archive', $owner, 'GET',
    $base . '/journals/' . $first['id'] . '/allocations', null, 200,
    static fn(array $v): bool => count(array_filter($v['allocations'], static fn(array $r): bool =>
        $r['valueId'] === (string)$valA['id'] && $r['valueLabel'] === 'Alpha centre' && $r['valueRevision'] === 1
        && $r['valueCode'] === 'A' . $tag)) === 2);
$postAlloc('an archived value cannot receive new allocations', 'alloc-archived-' . $tag,
    [$alloc(0, $costDef, $valA, 10001), $alloc(1, $costDef, $valA, -10001)], 422, $errorIs('dimension_value_archived'));

// Reversal: linked opposite allocations, even though the value is now archived; replay adds none.
$reversal = $t->check('reverse an allocated journal', $owner, 'POST', $base . '/journals/' . $first['id'] . '/reverse',
    null, 200, static fn(array $v): bool => ($v['replayed'] ?? null) === false);
$reversalRows = $t->check('read reversal allocations', $owner, 'GET',
    $base . '/journals/' . $reversal['id'] . '/allocations', null, 200,
    static fn(array $v): bool => count($v['allocations']) === 8);
$originalByKey = [];
foreach ($journalAllocations['allocations'] as $row) {
    $originalByKey[$row['id']] = $row;
}
$linked = 0;
foreach ($reversalRows['allocations'] as $row) {
    $orig = $originalByKey[$row['reversalOfId']] ?? null;
    if ($orig !== null && $row['amountMinor'] === -$orig['amountMinor'] && $row['valueId'] === $orig['valueId']
        && $row['valueLabel'] === $orig['valueLabel'] && $row['postingId'] !== $orig['postingId']) {
        $linked++;
    }
}
$t->record('reversal creates one linked opposite allocation per original allocation', $linked === 8,
    '8 negated rows linked to the originals', $reversalRows);
$t->check('reversal replay does not allocate twice', $owner, 'POST', $base . '/journals/' . $first['id'] . '/reverse',
    null, 200, static fn(array $v): bool => ($v['replayed'] ?? null) === true && (int)$v['id'] === (int)$reversal['id']);
$t->check('value drill-down nets to zero after reversal', $owner, 'GET',
    $base . '/dimensions/' . $costDef . '/values/' . $valB['id'] . '/allocations', null, 200,
    static fn(array $v): bool => count(array_filter($v['allocations'], static fn(array $r): bool =>
            in_array($r['journalId'], [(int)$first['id'], (int)$reversal['id']], true))) === 4
        && array_sum(array_map(static fn(array $r): int => $r['amountMinor'], array_filter($v['allocations'],
            static fn(array $r): bool => $r['journalId'] === (int)$reversal['id']))) === 0
        && array_sum(array_map(static fn(array $r): int => abs($r['amountMinor']), array_filter($v['allocations'],
            static fn(array $r): bool => $r['journalId'] === (int)$reversal['id']))) === 6668);

// Access: no access or balance model derives from dimension membership.
$t->check('non-member cannot read allocations', $manager, 'GET', $base . '/journals/' . $first['id'] . '/allocations',
    null, 404, $errorIs('space_not_found'));
$t->check('other workspace sees no allocations of this journal id', $owner, 'GET',
    '/spaces/' . $other['id'] . '/journals/' . $first['id'] . '/allocations', null, 200,
    static fn(array $v): bool => $v['allocations'] === []);
$t->check('other workspace drill-down of a foreign value is empty', $owner, 'GET',
    '/spaces/' . $other['id'] . '/dimensions/' . $costDef . '/values/' . $valB['id'] . '/allocations', null, 200,
    static fn(array $v): bool => $v['allocations'] === []);
$t->check('grant viewer for allocation access checks', $owner, 'POST', $base . '/members',
    ['uid' => $manager, 'role' => 'viewer'], 200);
$t->check('viewer can read allocations', $manager, 'GET', $base . '/journals/' . $first['id'] . '/allocations',
    null, 200, static fn(array $v): bool => count($v['allocations']) === 8);
$t->check('viewer cannot post allocated journals', $manager, 'POST', $base . '/journals', [
    'debitId' => $expense, 'creditId' => $cash, 'amountMinor' => 10001, 'date' => $today,
    'memo' => 'Synthetic denied allocation', 'externalKey' => 'alloc-denied-' . $tag, 'allocations' => [
        $alloc(0, $projDef, $valP1, 10001), $alloc(1, $projDef, $valP1, -10001)],
], 403, $errorIs('permission_denied'));
$t->check('revoke viewer after allocation access checks', $owner, 'DELETE', $base . '/members/' . $manager, null, 200);
\OC::$server->get(\OCP\IUserSession::class)->setUser(null);

// Native OpenAPI contract (#184): the remaining group suites share this
// harness so their checks count in the single basic-suite completion marker.
require __DIR__ . '/business-dates.php';
require __DIR__ . '/activity-feed.php';
require __DIR__ . '/account-deletion.php';
require __DIR__ . '/account-deletion-race.php';
