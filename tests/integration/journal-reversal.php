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
$whileHeld = static function (callable $guard, callable $request, callable $observe) use ($db): array {
    $db->beginTransaction();
    try {
        $guard();
        try {
            $result = $request();
        } catch (\RuntimeException $e) {
            // Only a read timeout after dispatch proves the server request was
            // waiting on the lock. curl_init failures, refused or timed-out
            // connections never reached the server and must fail the test.
            if (preg_match('/^Test network error: Operation timed out after \d+ milliseconds with 0 bytes received$/D',
                $e->getMessage()) !== 1) {
                throw $e;
            }
            $result = null;
        }
        return ['result' => $result, 'observed' => $observe()]; // read before the lock is released
    } finally {
        $db->rollBack();
    }
};

$held = $whileHeld(
    static fn() => $periodGuard->assertPostingAllowed($lockSpaceId, '2051-04-01'),
    static fn(): array => $t->request($owner, 'POST', $lockBase . '/fiscal-periods/' . $lockPeriod['id'] . '/close',
        ['expectedRevision' => $lockPeriod['revision'], 'reason' => 'Synthetic held close']),
    static function () use ($db, $lockPeriod): mixed {
        $q = $db->getQueryBuilder();
        $q->select('status')->from('lf_fiscal_periods')
            ->where($q->expr()->eq('id', $q->createNamedParameter((int)$lockPeriod['id'], IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchOne();
    },
);
$t->record('close cannot commit while an in-flight post holds the period check',
    ($held['result'] === null || $held['result']['code'] !== 200) && $held['observed'] === 'open',
    $held['result'] === null ? 'waited for the lock' : 'HTTP ' . $held['result']['code'],
    ['result' => $held['result'], 'status' => $held['observed']]);

$held = $whileHeld(
    static fn() => $periodGuard->assertPostingAllowed($lockSpaceId, '2056-05-05'),
    static fn(): array => $t->request($owner, 'POST', $lockBase . '/fiscal-years',
        ['key' => 'lock-2056', 'label' => 'Synthetic lock 2056', 'startsOn' => '2056-01-01', 'endsOn' => '2056-12-31']),
    static function () use ($db, $lockSpaceId): mixed {
        $q = $db->getQueryBuilder();
        $q->select($q->createFunction('COUNT(*)'))->from('lf_fiscal_years')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($lockSpaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('public_key', $q->createNamedParameter('lock-2056')));
        return (int)$q->executeQuery()->fetchOne();
    },
);
$t->record('a covering period cannot be defined over an in-flight uncovered post',
    ($held['result'] === null || $held['result']['code'] !== 201) && $held['observed'] === 0,
    $held['result'] === null ? 'waited for the lock' : 'HTTP ' . $held['result']['code'],
    ['result' => $held['result'], 'definitions' => $held['observed']]);
sleep(3); // let any request that was only waiting finish against the released lock
$lockAccounts = array_column($t->check('read period-lock accounts', $owner, 'GET', $lockBase . '/accounts', null, 200)['accounts'], 'id', 'code');
$t->check('an uncovered date still accepts a new posting', $owner, 'POST', $lockBase . '/journals',
    ['debitId' => (int)$lockAccounts['5000'], 'creditId' => (int)$lockAccounts['1000'], 'amountMinor' => 10,
        'date' => '2057-01-01', 'memo' => 'Synthetic uncovered posting', 'externalKey' => 'lock:uncovered:' . $tag],
    201, static fn(array $v): bool => ($v['replayed'] ?? null) === false);

\OC::$server->get(\OCP\IUserSession::class)->setUser(null);

// Native OpenAPI contract (#184): the remaining group suites share this
// harness so their checks count in the single basic-suite completion marker.
require __DIR__ . '/activity-feed.php';
require __DIR__ . '/account-deletion.php';
require __DIR__ . '/account-deletion-race.php';
