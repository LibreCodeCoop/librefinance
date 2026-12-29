<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Synchronization checkpoints and fenced leases (#352) on the installed app. The service is
// service-only (a worker is not an HTTP client); this suite drives it in-process with an
// advanceable clock against whichever supported database the installation uses.
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Domain\Banking\BankConnectionService;
use OCA\LibreFinance\Domain\Banking\BankSyncCheckpointService;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(4));
$ids = \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT;
$db = \OC::$server->get(\OCP\IDBConnection::class);
$mkSpace = static function (string $name) use ($t, $a): array {
    $space = $t->check('sync create space ' . $name, $a, 'POST', '/spaces',
        ['name' => 'Synthetic sync ' . $name, 'kind' => 'personal', 'currency' => 'BRL'], 201);
    $codes = [];
    foreach ($t->check('sync accounts ' . $name, $a, 'GET', '/spaces/' . (int)$space['id'] . '/accounts', null, 200)['accounts'] as $acc) {
        $codes[$acc['code']] = (int)$acc['id'];
    }
    return [(int)$space['id'], $codes];
};
[$spId, $spCodes] = $mkSpace('main');
[$otherId, $otherCodes] = $mkSpace('other');
$bank = $spCodes['1000'];
$provider = 'lfsyncbank';
$stubApp = 'librefinance_syncbank';
$ref = static fn(int $space, int $account): string => $provider . '/space-' . $space . '/account-' . $account;
$stub = new class($provider, $stubApp) implements \OCA\LibreFinance\Domain\Banking\Providers\BankProviderInterface {
    /** Deterministic synthetic result source; null keeps the original "no bank request" guard. */
    public ?\Closure $handler = null;
    public int $calls = 0;
    public function __construct(private string $id, public string $app) {}
    public function appId(): string { return $this->app; }
    public function id(): string { return $this->id; }
    public function name(): string { return 'Synthetic sync bank'; }
    public function fetch(\OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext $context,
        \DateTimeImmutable $from, \DateTimeImmutable $through): iterable {
        if ($this->handler === null) {
            throw new \LogicException('no remote bank request is allowed');
        }
        ++$this->calls;
        return ($this->handler)($context, $from, $through);
    }
};
\OC::$server->get(\OCP\EventDispatcher\IEventDispatcher::class)->addListener(
    \OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent::class,
    static function (\OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent $event) use ($stub): void {
        $event->register($stub);
    });
$users = \OC::$server->get(\OCP\IUserManager::class);
$session = \OC::$server->get(\OCP\IUserSession::class);
$actAs = static function (string $uid) use ($users, $session): void {
    $session->setUser($users->get($uid));
};
$registry = \OC::$server->get(\OCA\LibreFinance\Domain\Banking\Providers\BankProviderRegistry::class);
$conns = new BankConnectionService(\OC::$server->get(\OCA\LibreFinance\PublicAPI\FinanceApi::class), $db, $session,
    $registry->withEnabledApps([$stubApp]), \OC::$server->get(\OCA\LibreFinance\Service\AccountReferenceGuard::class),
    \OC::$server->get(\OCA\LibreFinance\Service\SaasPolicyRuntimeGate::class),
    \OC::$server->get(\OCA\LibreFinance\Service\GovernanceService::class),
    \OC::$server->get(\OCP\BackgroundJob\IJobList::class), \OC::$server->get(\OCP\IGroupManager::class));
$clock = new class extends \OC\AppFramework\Utility\TimeFactory {
    public int $offset = 0;
    public int $baseTime;
    /** Call-count hook: a no-op unless set. Runs after the time is computed, so the current caller sees it. */
    public ?\Closure $onCall = null;
    public int $calls = 0;
    private bool $inHook = false;
    public function getTime(): int {
        $time = $this->baseTime + $this->offset;
        ++$this->calls;
        if ($this->onCall !== null && !$this->inHook) {
            $this->inHook = true;
            try {
                ($this->onCall)($this->calls);
            } finally {
                $this->inHook = false;
            }
        }
        return $time;
    }
};
// Use a deterministic clock within the current UTC day. Only explicit fixture
// offsets advance it; the wall clock must not change an expected window.
$clock->baseTime = intdiv(time(), 86400) * 86400 + 43200;
$svc = new BankSyncCheckpointService($db, $conns, $clock);
$expect = static function (string $name, callable $operation, string $code) use ($t): void {
    try {
        $operation();
        $t->record($name, false, 'no exception', ['expected' => $code]);
    } catch (\DomainException $e) {
        $t->record($name, $e->getMessage() === $code, 'DomainException ' . $e->getMessage(), ['expected' => $code]);
    }
};
$actAs($a);
$conn = $conns->create($spId, $bank, $provider, 'BRL', $ref($spId, $bank));
$cid = (int)$conn['id'];
$base = 1_800_000_000;

// Additive migration: both tables exist with the unique key, no credential column, and the
// pre-existing connection row is intact after the sync tables are used.
$prefix = (string)\OC::$server->get(\OCP\IConfig::class)->getSystemValueString('dbtableprefix', 'oc_');
$schema = $db->createSchema();
foreach (['lfb_sync_checkpoints', 'lfb_sync_history'] as $table) {
    $present = $schema->hasTable($prefix . $table);
    $leaks = false;
    if ($present) {
        foreach ($schema->getTable($prefix . $table)->getColumns() as $column) {
            $name = strtolower($column->getName());
            if (str_contains($name, 'credential') || str_contains($name, 'secret') || str_contains($name, 'token')) {
                $leaks = true;
            }
        }
    }
    $t->record('additive table ' . $table . ' exists without a credential column', $present && !$leaks, 'schema');
}
$unique = false;
foreach ($schema->getTable($prefix . 'lfb_sync_checkpoints')->getIndexes() as $index) {
    if ($index->isUnique() && !$index->isPrimary()
        && array_map('strtolower', $index->getColumns()) === ['space_id', 'connection_id']) {
        $unique = true;
    }
}
$t->record('one checkpoint row per connection is unique on (space_id, connection_id)', $unique, 'unique index');
$before = $conns->get($spId, $cid)['connection'];
$t->record('a status read before any lease reports revision 0 and no lease',
    $svc->status($spId, $cid) === ['connectionId' => $cid, 'windowStart' => null, 'windowEnd' => null,
        'revision' => 0, 'fence' => 0, 'leased' => false, 'leaseExpiresAt' => null,
        'lastStatus' => null, 'lastFailureCode' => null, 'lastAttemptAt' => null,
        'lastSuccessAt' => null, 'stagedCount' => null], 'empty');

// Concurrent acquisition: exactly one winner, the loser is rejected.
$lease1 = $svc->acquire($spId, $cid, 'worker-1', 60);
$t->record('first acquire takes the lease with fence 1', $lease1['fence'] === 1 && $lease1['revision'] === 0, 'lease', $lease1);
$expect('a second acquirer loses while the lease is held', static fn() => $svc->acquire($spId, $cid, 'worker-2', 60),
    'sync_lease_held');
$expect('the same holder cannot re-acquire an unexpired lease', static fn() => $svc->acquire($spId, $cid, 'worker-1', 60),
    'sync_lease_held');
$rows = $db->getQueryBuilder();
$count = (int)$rows->selectAlias($rows->func()->count('*'), 'c')->from('lfb_sync_checkpoints')
    ->where($rows->expr()->eq('connection_id', $rows->createNamedParameter($cid, $ids)))->executeQuery()->fetchOne();
$t->record('contention never creates a second checkpoint row', $count === 1, 'rows', ['count' => $count]);
// Lost race: a competitor that read the pre-acquire row (fence 0, no holder) and runs the same
// compare-and-swap after worker-1 won must change zero rows, so exactly one winner exists.
$race = $db->getQueryBuilder();
$raceRows = $race->update('lfb_sync_checkpoints')
    ->set('lease_holder', $race->createNamedParameter('worker-race'))
    ->set('fence', $race->createNamedParameter(1, $ids))
    ->where($race->expr()->eq('connection_id', $race->createNamedParameter($cid, $ids)))
    ->andWhere($race->expr()->eq('fence', $race->createNamedParameter(0, $ids)))
    ->andWhere($race->expr()->isNull('lease_holder'))
    ->executeStatement();
$t->record('a competing compare-and-swap built on the stale pre-acquire read changes no row', $raceRows === 0, 'cas', ['rows' => $raceRows]);
$expect('an invalid ttl is rejected', static fn() => $svc->acquire($spId, $cid, 'worker-3', 0), 'sync_ttl_invalid');
$expect('an invalid holder is rejected', static fn() => $svc->acquire($spId, $cid, 'bad holder!', 60), 'sync_holder_invalid');

// Renew only for the matching holder and token.
$renewed = $svc->renew($spId, $cid, 'worker-1', 1, 120);
$t->record('renew extends the expiry for the matching holder and fence', $renewed['expiresAt'] > $lease1['expiresAt'], 'renewed', $renewed);
$expect('renew with a wrong fence is stale', static fn() => $svc->renew($spId, $cid, 'worker-1', 99, 60), 'sync_lease_stale');
$expect('renew by another holder is stale', static fn() => $svc->renew($spId, $cid, 'worker-2', 1, 60), 'sync_lease_stale');

// Completion rules.
$expect('an incomplete window never advances the checkpoint', static fn() => $svc->complete($spId, $cid, 'worker-1', 1,
    $base, $base + 100, false), 'sync_window_incomplete');
$expect('a window with end equal to start is rejected', static fn() => $svc->complete($spId, $cid, 'worker-1', 1,
    $base, $base), 'sync_window_invalid');
$expect('a window with end before start is rejected', static fn() => $svc->complete($spId, $cid, 'worker-1', 1,
    $base + 10, $base), 'sync_window_invalid');
$t->record('rejected windows left revision 0', $svc->status($spId, $cid)['revision'] === 0
    && $svc->status($spId, $cid)['windowEnd'] === null, 'unchanged');
$done = $svc->complete($spId, $cid, 'worker-1', 1, $base, $base + 100);
$t->record('a complete window advances the checkpoint and revision',
    $done['windowStart'] === $base && $done['windowEnd'] === $base + 100 && $done['revision'] === 1, 'completed', $done);
$expect('a backwards checkpoint is rejected', static fn() => $svc->complete($spId, $cid, 'worker-1', 1,
    $base - 50, $base + 50), 'sync_checkpoint_backwards');
$expect('an overlapping window ending before the stored end is rejected', static fn() => $svc->complete($spId, $cid,
    'worker-1', 1, $base + 10, $base + 99), 'sync_checkpoint_backwards');
$next = $svc->complete($spId, $cid, 'worker-1', 1, $base + 100, $base + 200);
$t->record('a following half-open window advances to revision 2', $next['windowEnd'] === $base + 200 && $next['revision'] === 2, 'next', $next);
$expect('a stale token cannot complete', static fn() => $svc->complete($spId, $cid, 'worker-1', 7, $base + 200, $base + 300),
    'sync_lease_stale');
$expect('a foreign holder cannot complete', static fn() => $svc->complete($spId, $cid, 'worker-2', 1, $base + 200, $base + 300),
    'sync_lease_stale');
$status = $svc->status($spId, $cid);
$t->record('status exposes checkpoint, revision and lease state without the holder',
    $status['revision'] === 2 && $status['leased'] === true && !in_array('worker-1', $status, true)
        && !array_key_exists('leaseHolder', $status) && !array_key_exists('credentialReference', $status), 'status', $status);

// Release, then expiry and recovery with a higher fence.
$svc->release($spId, $cid, 'worker-1', 1);
$expect('a released lease cannot be released again', static fn() => $svc->release($spId, $cid, 'worker-1', 1), 'sync_lease_stale');
$lease2 = $svc->acquire($spId, $cid, 'worker-2', 30);
$t->record('acquire after release gets a higher fence', $lease2['fence'] === 2 && $lease2['revision'] === 2, 'lease2', $lease2);
$clock->offset += 31;
$t->record('an expired lease reports no active lease', $svc->status($spId, $cid)['leased'] === false, 'expired');
$expect('an expired holder cannot renew', static fn() => $svc->renew($spId, $cid, 'worker-2', 2, 30), 'sync_lease_stale');
$expect('an expired holder cannot complete', static fn() => $svc->complete($spId, $cid, 'worker-2', 2, $base + 200, $base + 300),
    'sync_lease_stale');
$lease3 = $svc->acquire($spId, $cid, 'worker-3', 60);
$t->record('recovery after expiry lets a new holder acquire with a higher fence',
    $lease3['fence'] === 3 && $lease3['revision'] === 2, 'lease3', $lease3);
$expect('the old holder cannot renew after recovery', static fn() => $svc->renew($spId, $cid, 'worker-2', 2, 30), 'sync_lease_stale');
$expect('the old holder cannot release after recovery', static fn() => $svc->release($spId, $cid, 'worker-2', 2), 'sync_lease_stale');
$expect('the old holder cannot complete after recovery', static fn() => $svc->complete($spId, $cid, 'worker-2', 2,
    $base + 200, $base + 300), 'sync_lease_stale');
$resumed = $svc->complete($spId, $cid, 'worker-3', 3, $base + 200, $base + 300);
$t->record('the recovered holder resumes from the stored checkpoint', $resumed['revision'] === 3
    && $resumed['windowEnd'] === $base + 300, 'resumed', $resumed);

// Authorization, workspace scoping and lifecycle gates.
$expect('a connection id of another workspace is not found', static fn() => $svc->acquire($otherId, $cid, 'worker-9', 60),
    'connection_not_found');
$expect('an unknown connection is not found', static fn() => $svc->acquire($spId, 999999999, 'worker-9', 60),
    'connection_not_found');
$denied = false;
try {
    $actAs($b);
    $svc->status($spId, $cid);
} catch (\Throwable $e) {
    $denied = true;
} finally {
    $actAs($a);
}
$t->record('a non-member cannot read synchronization status', $denied, 'denied');
$paused = $conns->pause($spId, $cid, (int)$conn['version']);
$expect('a paused connection cannot acquire', static fn() => $svc->acquire($spId, $cid, 'worker-4', 60), 'sync_connection_inactive');
$expect('a paused connection cannot complete', static fn() => $svc->complete($spId, $cid, 'worker-3', 3,
    $base + 300, $base + 400), 'sync_connection_inactive');
$revoked = $conns->revoke($spId, $cid, (int)$paused['version']);
$expect('a revoked connection cannot acquire', static fn() => $svc->acquire($spId, $cid, 'worker-4', 60), 'sync_connection_inactive');
$expect('a revoked connection cannot renew', static fn() => $svc->renew($spId, $cid, 'worker-3', 3, 30), 'sync_connection_inactive');
$after = $svc->status($spId, $cid);
$t->record('revocation leaves the checkpoint readable and unchanged',
    $after['revision'] === 3 && $after['windowEnd'] === $base + 300, 'status', $after);
$history = $svc->history($spId, $cid);
$events = array_column($history['history'], 'event');
$t->record('history survives revocation with every lease and window event',
    $events === ['acquired', 'completed', 'completed', 'released', 'acquired', 'acquired', 'completed']
        && $history['nextAfterId'] === null, 'history', $history);
$t->record('history is audited by the reserved core service identity, not the session user',
    array_unique(array_column($history['history'], 'actorUid')) === [BankSyncCheckpointService::SERVICE_ACTOR]
        && BankSyncCheckpointService::SERVICE_ACTOR !== $a, 'actor');
$completedWindows = array_values(array_map(static fn(array $h): array => [$h['windowStart'], $h['windowEnd'], $h['revision']],
    array_filter($history['history'], static fn(array $h): bool => $h['event'] === 'completed')));
$t->record('only completed windows are in history, monotonic and half-open',
    $completedWindows === [[$base, $base + 100, 1], [$base + 100, $base + 200, 2], [$base + 200, $base + 300, 3]],
    'windows', $completedWindows);
$kept = $conns->get($spId, $cid)['connection'];
$t->record('the connection row is only changed by its own lifecycle (no credential copied)',
    $kept['credentialReference'] === $before['credentialReference'] && $kept['status'] === 'revoked'
        && !str_contains(json_encode($history, JSON_THROW_ON_ERROR) . json_encode($after, JSON_THROW_ON_ERROR),
            $ref($spId, $bank)), 'connection');

// ---- Bounded synchronization lifecycle (#361): deterministic synthetic provider only ----
use OCA\LibreFinance\Domain\Banking\BankSynchronizationService;
use OCA\LibreFinance\Domain\Banking\ProviderStatementIngestionService;
use OCA\LibreFinance\Domain\Banking\Providers\BankStatementEntry;

$ingest = new ProviderStatementIngestionService($db, $conns,
    \OC::$server->get(\OCA\LibreFinance\Service\SaasPolicyRuntimeGate::class),
    \OC::$server->get(\OCA\LibreFinance\Domain\Banking\StatementIdentifierEquivalence::class),
    \OC::$server->get(\OCA\LibreFinance\Service\AccountReferenceGuard::class));
$sync = new BankSynchronizationService($conns, $svc, $registry->withEnabledApps([$stubApp]), $ingest, $clock);
$day = BankSynchronizationService::DAY;
$limitNow = static fn(): int => intdiv($clock->getTime(), $day) * $day;
$w1s = $limitNow() - BankSynchronizationService::DEFAULT_HISTORY_DAYS * $day;
$w1e = $w1s + BankSynchronizationService::MAX_WINDOW_DAYS * $day;
$w2e = $w1e + BankSynchronizationService::MAX_WINDOW_DAYS * $day;
$dateAt = static fn(int $ts): string => gmdate('Y-m-d', $ts);
$txCount = static function (int $space) use ($db, $ids): int {
    $q = $db->getQueryBuilder();
    $q->select($q->func()->count('*', 'n'))->from('lfb_transactions')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($space, $ids)));
    return (int)$q->executeQuery()->fetchOne();
};
$histCount = static function (int $connection) use ($db, $ids): int {
    $q = $db->getQueryBuilder();
    $q->select($q->func()->count('*', 'n'))->from('lfb_sync_history')
        ->where($q->expr()->eq('connection_id', $q->createNamedParameter($connection, $ids)));
    return (int)$q->executeQuery()->fetchOne();
};
$entry = static fn(string $id, int $ts, int $amount, string $desc): BankStatementEntry =>
    new BankStatementEntry($id . '-' . $tag, $dateAt($ts), $amount, $desc);
$feed = [];
$stub->handler = static function ($context, $from, $through) use (&$feed): iterable {
    $result = $feed;
    return is_callable($result) ? $result($from, $through) : $result;
};

$conn2 = $conns->create($spId, $bank, $provider, 'BRL', $ref($spId, $bank));
$cid2 = (int)$conn2['id'];
$txBase = $txCount($spId);

// Initial historical window: bounded start, exact amounts, pending evidence only.
$feed = [$entry('s1', $w1s + 2 * $day, 12345, 'Synthetic credit'), $entry('s2', $w1s + 3 * $day, -987, 'Synthetic debit')];
$run1 = $sync->run($spId, $cid2, 'sync-worker-1');
$st1 = $svc->status($spId, $cid2);
$t->record('initial sync stages a bounded historical window and advances the checkpoint',
    $run1['status'] === 'completed' && $run1['windowStart'] === $w1s && $run1['windowEnd'] === $w1e
    && $run1['created'] === 2 && $run1['hasMore'] === true && $st1['windowEnd'] === $w1e
    && $txCount($spId) === $txBase + 2, 'initial', $run1);
$staged = $db->getQueryBuilder();
$staged->select('amount_minor', 'status', 'matched_journal_id')->from('lfb_transactions')
    ->where($staged->expr()->eq('space_id', $staged->createNamedParameter($spId, $ids)))
    ->andWhere($staged->expr()->eq('created_by', $staged->createNamedParameter(ProviderStatementIngestionService::SERVICE_ACTOR)))
    ->orderBy('id', 'DESC')->setMaxResults(2);
$stagedRows = array_reverse($staged->executeQuery()->fetchAllAssociative());
$t->record('synced rows are pending with exact amounts and nothing is posted or matched',
    array_column($stagedRows, 'status') === ['pending', 'pending']
    && array_map('intval', array_column($stagedRows, 'amount_minor')) === [12345, -987]
    && array_filter(array_column($stagedRows, 'matched_journal_id'), static fn($v) => $v !== null) === [], 'pending');
$t->record('status exposes only safe counters and no failure after success',
    $st1['lastStatus'] === 'ok' && $st1['lastFailureCode'] === null && $st1['stagedCount'] === 2
    && $st1['lastSuccessAt'] !== null && $st1['leased'] === false
    && !array_key_exists('leaseHolder', $st1) && !str_contains(json_encode($st1, JSON_THROW_ON_ERROR), 'sync-worker-1'), 'status', $st1);

// Incremental window: starts at the stored checkpoint end.
$feed = [$entry('s3', $w1e + $day, 500, 'Synthetic incremental')];
$run2 = $sync->run($spId, $cid2);
$t->record('incremental sync starts at the stored checkpoint end',
    $run2['windowStart'] === $w1e && $run2['windowEnd'] === $w2e && $run2['created'] === 1
    && $txCount($spId) === $txBase + 3, 'incremental', $run2);

// Restart / duplicate replay: a lost checkpoint write resumes the same window without duplicates.
$rewind = $db->getQueryBuilder();
$rewind->update('lfb_sync_checkpoints')->set('window_end', $rewind->createNamedParameter($w1e, $ids))
    ->where($rewind->expr()->eq('connection_id', $rewind->createNamedParameter($cid2, $ids)))->executeStatement();
$run3 = $sync->run($spId, $cid2);
$t->record('restart replays the window idempotently: no duplicate evidence, checkpoint advances again',
    $run3['windowStart'] === $w1e && $run3['created'] === 0 && $run3['skipped'] === 1
    && $txCount($spId) === $txBase + 3 && $svc->status($spId, $cid2)['windowEnd'] === $w2e, 'replay', $run3);

// Incomplete, over-limit, out-of-window and conflicting results never advance the checkpoint.
$limit = $limitNow();
$expectUnchanged = static function (string $name, string $code) use ($sync, $svc, $spId, $cid2, $txCount, $expect, $t): void {
    $end = $svc->status($spId, $cid2)['windowEnd'];
    $tx = $txCount($spId);
    $expect($name, static fn() => $sync->run($spId, $cid2), $code);
    $after = $svc->status($spId, $cid2);
    $t->record($name . ': checkpoint and evidence unchanged, failure code recorded',
        $after['windowEnd'] === $end && $txCount($spId) === $tx && $after['lastStatus'] === 'failed'
        && $after['lastFailureCode'] === $code && $after['leased'] === false, 'unchanged', $after);
};
$feed = static function () use ($entry, $w2e, $day): iterable {
    yield $entry('i1', $w2e + $day, 100, 'Incomplete first');
    throw new \DomainException('sync_window_incomplete');
};
$expectUnchanged('an incomplete provider result is rejected', 'sync_window_incomplete');
$feed = static function () use ($entry, $w2e, $day): iterable {
    for ($i = 0; $i <= BankSynchronizationService::MAX_WINDOW_ENTRIES; ++$i) {
        yield $entry('big' . $i, $w2e + $day, 100 + $i, 'Over limit');
    }
};
$expectUnchanged('an over-limit provider result is rejected', 'sync_result_too_large');
$feed = [$entry('far', $w2e + 40 * $day, 100, 'Outside window')];
$expectUnchanged('an entry outside the window is rejected', 'sync_result_out_of_window');
$feed = [$entry('s3', $w2e + $day, 999, 'Synthetic incremental')];
$expectUnchanged('an entry that conflicts with stored evidence is rejected', 'sync_evidence_conflict');

// #417: a window above 100 entries is staged in deterministic batches; the checkpoint advances once.
$bigEnd = $svc->status($spId, $cid2)['windowEnd'];
$bigRewind = static function () use ($db, $ids, $cid2, $bigEnd): void {
    $r = $db->getQueryBuilder();
    $r->update('lfb_sync_checkpoints')->set('window_end', $r->createNamedParameter($bigEnd, $ids))
        ->where($r->expr()->eq('connection_id', $r->createNamedParameter($cid2, $ids)))->executeStatement();
};
$bigEntries = static function (int $n, string $prefix) use ($entry, $w2e, $day): array {
    $out = [];
    for ($i = 0; $i < $n; ++$i) {
        $out[] = $entry(sprintf('%s%04d', $prefix, $i), $w2e + $day, 100 + $i, 'Batched');
    }
    return $out;
};
$bigTx = $txCount($spId);
$feed = $bigEntries(250, 'bg');
$bigRun = $sync->run($spId, $cid2);
$t->record('a 250-entry window is staged in three batches and the checkpoint advances once',
    $bigRun['status'] === 'completed' && $bigRun['entries'] === 250 && $bigRun['created'] === 250
    && $bigRun['skipped'] === 0 && $txCount($spId) === $bigTx + 250
    && $svc->status($spId, $cid2)['windowEnd'] !== $bigEnd, 'batched', $bigRun);
$bigPending = $db->getQueryBuilder();
$bigPending->select($bigPending->func()->count('*', 'n'))->from('lfb_transactions')
    ->where($bigPending->expr()->eq('space_id', $bigPending->createNamedParameter($spId, $ids)))
    ->andWhere($bigPending->expr()->eq('status', $bigPending->createNamedParameter('pending')))
    ->andWhere($bigPending->expr()->isNotNull('matched_journal_id'));
$t->record('batched evidence is pending only: nothing is matched or posted',
    (int)$bigPending->executeQuery()->fetchOne() === 0, 'no posting');
// Retry with changed boundaries: a late entry that sorts first shifts every batch; identities are stable.
$bigRewind();
$feed = array_merge($bigEntries(250, 'bg'), [$entry('bg-late', $w2e + $day, 7, 'Late')]);
$lateRun = $sync->run($spId, $cid2);
$t->record('a retry with a late entry and shifted batch boundaries only stages the late entry',
    $lateRun['entries'] === 251 && $lateRun['created'] === 1 && $lateRun['skipped'] === 250
    && $txCount($spId) === $bigTx + 251, 'late', $lateRun);
// Partial failure: the conflicting entry sorts into the last batch; earlier batches stay staged.
$bigRewind();
$partial = $bigEntries(100, 'pf');
$partial[] = $entry('zz-conflict', $w2e + $day, 5, 'Original');
$feed = $partial;
$sync->run($spId, $cid2);
$bigRewind();
$partialTx = $txCount($spId);
$partial[100] = $entry('zz-conflict', $w2e + $day, 6, 'Original');
$feed = $partial;
$expect('a conflict in a later batch rejects the run', static fn() => $sync->run($spId, $cid2), 'sync_evidence_conflict');
$partialStatus = $svc->status($spId, $cid2);
$t->record('a partial failure does not advance the checkpoint and records only the safe code',
    $partialStatus['windowEnd'] === $bigEnd && $partialStatus['lastStatus'] === 'failed'
    && $partialStatus['lastFailureCode'] === 'sync_evidence_conflict' && $txCount($spId) === $partialTx, 'partial');
$partial[100] = $entry('zz-conflict', $w2e + $day, 5, 'Original');
$feed = $partial;
$retryRun = $sync->run($spId, $cid2);
$t->record('the retry after a partial failure replays idempotently and completes',
    $retryRun['status'] === 'completed' && $retryRun['entries'] === 101 && $retryRun['created'] === 0
    && $retryRun['skipped'] === 101, 'retry', $retryRun);
$bigRewind();
$feed = [];
$feed = static function (): iterable {
    throw new \RuntimeException('secret provider text must never be stored');
};
$expectUnchanged('an unexpected provider failure is a generic code', 'sync_provider_failed');
$t->record('the failure status keeps no provider text',
    !str_contains(json_encode($svc->status($spId, $cid2), JSON_THROW_ON_ERROR), 'secret provider text'), 'safe');

// Closed provider failure codes: each is surfaced, never advances the checkpoint, releases the lease,
// maps to a stable HTTP status and the same window then succeeds once the provider recovers.
$controller = new \OCA\LibreFinance\Controller\BankingController('librefinance',
    \OC::$server->get(\OCP\IRequest::class), \OC::$server->get(\OCA\LibreFinance\Domain\Banking\BankingService::class),
    $conns, $registry, \OC::$server->get(\OCA\LibreFinance\PublicAPI\BankTransferApi::class), $svc, $sync,
    \OC::$server->get(\OCA\LibreFinance\Domain\Banking\StatementClosingService::class),
    \OC::$server->get(\OCA\LibreFinance\Domain\Banking\BankBalanceService::class),
    \OC::$server->get(\OCA\LibreFinance\Domain\Banking\ReconciliationCandidateService::class));
$providerStatus = ['sync_rate_limited' => 429, 'sync_access_rejected' => 422, 'sync_provider_unavailable' => 503,
    'sync_binding_mismatch' => 422, 'sync_review_required' => 422, 'sync_reader_unavailable' => 503];
$firstRecovery = true;
foreach ($providerStatus as $providerCode => $httpStatus) {
    $feed = static function () use ($providerCode): iterable {
        throw new \DomainException($providerCode);
    };
    $windowBefore = $svc->status($spId, $cid2)['windowEnd'];
    $expectUnchanged('the provider code ' . $providerCode . ' is surfaced', $providerCode);
    $response = $controller->runSync($spId, $cid2);
    $t->record($providerCode . ' maps to HTTP ' . $httpStatus . ' with only the stable code',
        $response->getStatus() === $httpStatus && $response->getData() === ['error' => $providerCode], 'http', $response->getData());
    // A fixed entry identity: the window (and so the batch key) is the same on every iteration, so
    // the first recovery stages it and later recoveries are idempotent replays of the same batch.
    $feed = [$entry('rec-window', $w2e + $day, 100, 'Recovered window')];
    $recovered = $sync->run($spId, $cid2);
    $after = $svc->status($spId, $cid2);
    $t->record($providerCode . ': the same window succeeds after recovery and is not treated as empty',
        $recovered['status'] === 'completed' && $recovered['windowStart'] === $windowBefore
        && $recovered['entries'] === 1 && $recovered['created'] === ($firstRecovery ? 1 : 0)
        && $recovered['skipped'] === ($firstRecovery ? 0 : 1)
        && $after['lastStatus'] === 'ok' && $after['leased'] === false,
        'recovery', $recovered);
    $firstRecovery = false;
    $rewind = $db->getQueryBuilder();
    $rewind->update('lfb_sync_checkpoints')->set('window_end', $rewind->createNamedParameter($windowBefore, $ids))
        ->where($rewind->expr()->eq('connection_id', $rewind->createNamedParameter($cid2, $ids)))->executeStatement();
}
foreach (['sync_unknown_code', 'space_not_found', 'bank_import_conflict', 'Rate limited at https://bank.example/x?token=secret', str_repeat('sync_a', 30)] as $bad) {
    $feed = static function () use ($bad): iterable {
        throw new \DomainException($bad);
    };
    $expectUnchanged('a non-allowlisted provider code collapses to the generic failure', 'sync_provider_failed');
    $t->record('the unlisted provider text is never stored',
        !str_contains(json_encode($svc->status($spId, $cid2), JSON_THROW_ON_ERROR), 'bank.example'), 'no text');
}
$feed = [];
$stubAfterFailures = $svc->status($spId, $cid2)['revision'];

// Lease contention, expiry and a stale fence.
$held = $svc->acquire($spId, $cid2, 'other-worker', 60);
$callsBefore = $stub->calls;
$expect('an overlapping worker gets sync_lease_held and fetches nothing', static fn() => $sync->run($spId, $cid2), 'sync_lease_held');
$t->record('the contended run did not call the provider or move the checkpoint',
    $stub->calls === $callsBefore && $svc->status($spId, $cid2)['revision'] === $stubAfterFailures, 'contention');
$clock->offset += 61;
$feed = [];
$run4 = $sync->run($spId, $cid2);
$t->record('an expired lease is recovered and the run resumes from the durable checkpoint',
    $run4['status'] === 'completed' && $run4['windowStart'] === $w2e, 'recovered', $run4);
$expect('the previous holder has a stale fence', static fn() => $svc->complete($spId, $cid2, 'other-worker',
    (int)$held['fence'], $w2e, $w2e + $day), 'sync_lease_stale');

// Up to date: nothing to fetch once the checkpoint reaches the last completed day.
$catchUp = 0;
while ($catchUp++ < 5 && ($sync->run($spId, $cid2)['status'] === 'completed')) {
}
$callsDone = $stub->calls;
$upToDate = $sync->run($spId, $cid2);
$t->record('a caught-up checkpoint reports up_to_date without calling the provider',
    $upToDate['status'] === 'up_to_date' && $stub->calls === $callsDone, 'up to date', $upToDate);

// Cross-workspace and cross-account denial.
$expect('a connection id from another workspace is not found', static fn() => $sync->run($otherId, $cid2), 'connection_not_found');
$otherConn = $conns->create($otherId, $otherCodes['1000'], $provider, 'BRL', $ref($otherId, $otherCodes['1000']));
$otherTx = $txCount($otherId);
$expect('a foreign connection cannot be synchronized through this workspace', static fn() => $sync->run($spId, (int)$otherConn['id']),
    'connection_not_found');
$t->record('denied runs wrote nothing for the other workspace', $txCount($otherId) === $otherTx
    && $histCount((int)$otherConn['id']) === 0, 'isolation');
$denied = false;
try {
    $actAs($b);
    $conns->requireSyncTrigger($spId, $cid2);
} catch (\Throwable $e) {
    $denied = true;
} finally {
    $actAs($a);
}
$t->record('a non-member cannot trigger a synchronization', $denied, 'trigger denied');

// Retry after a committed batch whose checkpoint write was lost: provider order is irrelevant.
$rewindTo = static function (int $to) use ($db, $ids, $cid2): void {
    $r = $db->getQueryBuilder();
    $r->update('lfb_sync_checkpoints')->set('window_end', $r->createNamedParameter($to, $ids))
        ->where($r->expr()->eq('connection_id', $r->createNamedParameter($cid2, $ids)))->executeStatement();
};
$ordStart = $limitNow() - $day;
$rewindTo($ordStart);
$entA = $entry('ordA', $ordStart, 1111, 'Order A');
$entB = $entry('ordB', $ordStart, -2222, 'Order B');
$feed = [$entA, $entB];
$ordFirst = $sync->run($spId, $cid2);
$t->record('control: a committed batch [A,B] completes with two created rows',
    $ordFirst['status'] === 'completed' && $ordFirst['created'] === 2, 'order first', $ordFirst);
$rewindTo($ordStart);
$feed = [$entB, $entA];
$ordTx = $txCount($spId);
$ordReplay = $sync->run($spId, $cid2);
$t->record('the same entries in another order are an idempotent replay and the checkpoint advances',
    $ordReplay['status'] === 'completed' && $ordReplay['created'] === 0 && $ordReplay['skipped'] === 2
    && $txCount($spId) === $ordTx && $svc->status($spId, $cid2)['windowEnd'] === $limitNow(), 'order replay', $ordReplay);
$rewindTo($ordStart);
$feed = [$entA, $entry('ordB', $ordStart, -2223, 'Order B')];
$expect('altered content of a known entry still conflicts', static fn() => $sync->run($spId, $cid2), 'sync_evidence_conflict');
$t->record('the conflicting retry kept the checkpoint and evidence',
    $svc->status($spId, $cid2)['windowEnd'] === $ordStart && $txCount($spId) === $ordTx, 'order conflict');
$rewindTo($limitNow());
$feed = [];

// A window above the 100-entry batch size is staged in chunks; the checkpoint advances once, after all chunks.
$multiStart = $limitNow() - $day;
$rewindTo($multiStart);
$multi = [];
for ($i = 0; $i < 250; ++$i) {
    $multi[] = $entry('multi' . sprintf('%04d', $i), $multiStart, 10 + $i, 'Multi batch');
}
$feed = $multi;
$multiTx = $txCount($spId);
$multiRun = $sync->run($spId, $cid2);
$t->record('a 250-entry window is staged in chunks of at most 100 and the checkpoint advances after all of them',
    $multiRun['status'] === 'completed' && $multiRun['entries'] === 250 && $multiRun['created'] === 250
    && $txCount($spId) === $multiTx + 250 && $svc->status($spId, $cid2)['windowEnd'] === $limitNow(), 'multi', $multiRun);
$rewindTo($multiStart);
$feed = array_merge([$entry('multi0000a', $multiStart, 5, 'Late multi')], array_reverse($multi));
$multiRetry = $sync->run($spId, $cid2);
$t->record('a retry with a late entry and shifted batch boundaries keeps identities: only the late entry is created',
    $multiRetry['status'] === 'completed' && $multiRetry['created'] === 1 && $multiRetry['skipped'] === 250
    && $txCount($spId) === $multiTx + 251, 'multi retry', $multiRetry);
// Partial failure: the first chunk is staged, the second hits conflicting evidence; nothing advances.
$rewindTo($multiStart);
$partNew = [];
for ($i = 0; $i < 150; ++$i) {
    $partNew[] = $entry('a-part' . sprintf('%04d', $i), $multiStart, 5 + $i, 'Partial batch');
}
$feed = array_merge($partNew, [$entry('multi0220', $multiStart, 1, 'Multi batch')]);
$partTx = $txCount($spId);
$expect('conflicting evidence in a later chunk fails the run', static fn() => $sync->run($spId, $cid2), 'sync_evidence_conflict');
$partStatus = $svc->status($spId, $cid2);
$t->record('the partial failure kept the staged first chunk and did not advance the checkpoint',
    $txCount($spId) === $partTx + 100 && $partStatus['windowEnd'] === $multiStart
    && $partStatus['lastStatus'] === 'failed' && $partStatus['lastFailureCode'] === 'sync_evidence_conflict'
    && $partStatus['leased'] === false, 'partial', $partStatus);
$feed = array_merge($partNew, [$entry('multi0220', $multiStart, 230, 'Multi batch')]);
$partRetry = $sync->run($spId, $cid2);
$t->record('the retry re-ingests idempotently, stages the remainder and advances the checkpoint once',
    $partRetry['status'] === 'completed' && $partRetry['entries'] === 151 && $partRetry['created'] === 50
    && $partRetry['skipped'] === 101 && $txCount($spId) === $partTx + 150
    && $svc->status($spId, $cid2)['windowEnd'] === $limitNow(), 'partial retry', $partRetry);

// Stale worker: the lease expires and is taken over during the run; the run is rejected and nothing advances.
$rewindTo($multiStart);
$staleTx = $txCount($spId);
$staleTaken = null;
$feed = static function () use (&$staleTaken, $clock, $svc, $spId, $cid2, $entry, $multiStart): iterable {
    $clock->offset += BankSynchronizationService::LEASE_TTL + 1;
    $staleTaken = $svc->acquire($spId, $cid2, 'concurrent-worker', 60);
    yield $entry('stale1', $multiStart, 1, 'Stale worker');
};
$expect('a worker whose lease was taken over is rejected', static fn() => $sync->run($spId, $cid2), 'sync_lease_stale');
$t->record('the stale worker staged nothing and did not advance the checkpoint',
    $txCount($spId) === $staleTx && $svc->status($spId, $cid2)['windowEnd'] === $multiStart, 'stale worker');
if ($staleTaken !== null) {
    $svc->release($spId, $cid2, 'concurrent-worker', (int)$staleTaken['fence']);
}
$rewindTo($limitNow());
$feed = [];

// Mid-batch stale worker (#417): the lease is taken over between chunks of a 250-entry window. The test
// clock hook runs on a getTime() call made by the checkpoint renew (the feed is fully collected before staging).
$midNonPending = static function () use ($db, $ids, $spId): int {
    $q = $db->getQueryBuilder();
    $q->select($q->func()->count('*', 'n'))->from('lfb_transactions')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($spId, $ids)))
        ->andWhere($q->expr()->neq('status', $q->createNamedParameter('pending')));
    return (int)$q->executeQuery()->fetchOne();
};
$midBalances = static fn(): array => $t->check('mid-batch balance snapshot', $a, 'GET', '/spaces/' . $spId . '/accounts', null, 200);
$midEntries = static function (string $prefix) use ($entry, $multiStart): array {
    $out = [];
    for ($i = 0; $i < 250; ++$i) {
        $out[] = $entry($prefix . sprintf('%04d', $i), $multiStart, 10 + $i, 'Mid batch');
    }
    return $out;
};
$rewindTo($multiStart);
$feed = $midEntries('midstale');
$midTx = $txCount($spId);
$midNonPendingBefore = $midNonPending();
$midBalancesBefore = $midBalances();
$midEndBefore = $svc->status($spId, $cid2)['windowEnd'];
$midArmed = false;
$midTaken = null;
$clock->onCall = static function () use (&$midArmed, &$midTaken, $clock, $svc, $spId, $cid2, $txCount, $midTx): void {
    if ($midTaken !== null) {
        return;
    }
    if (!$midArmed) {
        // Armed by the first chunk's post-chunk renew; fires on the next clock read (the following renew).
        $midArmed = $txCount($spId) >= $midTx + 100;
        return;
    }
    $clock->offset += BankSynchronizationService::LEASE_TTL + 1;
    $midTaken = $svc->acquire($spId, $cid2, 'concurrent-worker', 60);
};
try {
    $expect('a worker whose lease is taken over between chunks is rejected', static fn() => $sync->run($spId, $cid2), 'sync_lease_stale');
} finally {
    $clock->onCall = null;
}
$t->record('the mid-batch stale worker kept exactly the first chunk and did not advance the checkpoint',
    $midTaken !== null && $txCount($spId) === $midTx + 100
    && $svc->status($spId, $cid2)['windowEnd'] === $midEndBefore, 'mid-batch stale');
$t->record('the mid-batch stale worker created no accounting entries and left balances unchanged',
    $midNonPending() === $midNonPendingBefore && $midBalances() === $midBalancesBefore, 'mid-batch ledger');
if ($midTaken !== null) {
    $svc->release($spId, $cid2, 'concurrent-worker', (int)$midTaken['fence']);
}

// Long run kept alive: each gap is below LEASE_TTL, the total elapsed time exceeds it; renewals keep the lease.
// Start two minutes before UTC midnight, so the first simulated chunk crosses the
// day boundary. The run must complete the window planned at its start, not a
// different window calculated after the clock has advanced.
$clock->offset += $limitNow() + $day - 120 - $clock->getTime();
$liveStart = $clock->getTime();
$liveWindowEnd = intdiv($liveStart, $day) * $day;
$rewindTo($multiStart);
$feed = $midEntries('midlive');
$liveTx = $txCount($spId);
$liveRevision = $svc->status($spId, $cid2)['revision'];
$liveSeen = 0;
$liveExpiries = [];
$clock->onCall = static function () use (&$liveSeen, &$liveExpiries, $clock, $svc, $spId, $cid2, $txCount, $liveTx): void {
    $chunks = intdiv($txCount($spId) - $liveTx + 99, 100);
    if ($chunks > $liveSeen) {
        $liveSeen = $chunks;
        $liveExpiries[] = $svc->status($spId, $cid2)['leaseExpiresAt'];
        $clock->offset += BankSynchronizationService::LEASE_TTL - 60;
    }
};
try {
    $liveRun = $sync->run($spId, $cid2);
} finally {
    $clock->onCall = null;
}
$liveElapsed = $clock->getTime() - $liveStart;
$increasing = count($liveExpiries) >= 3;
for ($i = 1; $i < count($liveExpiries); ++$i) {
    $increasing = $increasing && $liveExpiries[$i] > $liveExpiries[$i - 1];
}
$t->record('a run longer than the lease TTL completes because the lease is renewed between chunks',
    $liveElapsed > BankSynchronizationService::LEASE_TTL && $increasing
    && $liveRun['status'] === 'completed' && $liveRun['entries'] === 250 && $liveRun['created'] === 250
    && $limitNow() === $liveWindowEnd + $day
    && $liveRun['windowEnd'] === $liveWindowEnd
    && $txCount($spId) === $liveTx + 250 && $svc->status($spId, $cid2)['windowEnd'] === $liveWindowEnd
    && $svc->status($spId, $cid2)['revision'] === $liveRevision + 1, 'mid-batch live',
    $liveRun + ['plannedEnd' => $liveWindowEnd, 'currentDay' => $limitNow(), 'elapsed' => $liveElapsed, 'expiries' => $liveExpiries]);
$rewindTo($limitNow());
$feed = [];

// Disabled and revoked connections are rejected before any write; records are preserved.
$feed = [$entry('late', $limitNow() - $day, 100, 'Late entry')];
$txKept = $txCount($spId);
$histKept = $histCount($cid2);
$statusKept = $svc->status($spId, $cid2);
$callsPaused = $stub->calls;
$pausedConn = $conns->pause($spId, $cid2, (int)$conn2['version']);
$expect('a paused connection cannot synchronize', static fn() => $sync->run($spId, $cid2), 'sync_connection_inactive');
$t->record('a paused connection wrote nothing and called no provider', $txCount($spId) === $txKept
    && $histCount($cid2) === $histKept && $stub->calls === $callsPaused
    && $svc->status($spId, $cid2) === $statusKept, 'paused');
$conns->revoke($spId, $cid2, (int)$pausedConn['version']);
$expect('a revoked connection cannot synchronize', static fn() => $sync->run($spId, $cid2), 'sync_connection_inactive');
$t->record('revocation preserves staged evidence and the checkpoint',
    $txCount($spId) === $txKept && $svc->status($spId, $cid2) === $statusKept, 'revoked');

// ---- Reconnect (#437): revoke and recreate a connection for the same account ----
// Identity is derived from provider, account and external id (never the connection id), so the
// recreated connection dedupes against everything staged before; only its checkpoint starts empty.
$rcW = $limitNow() - BankSynchronizationService::DEFAULT_HISTORY_DAYS * $day;
$rcSpaceIds = static function () use ($db, $ids, $spId): array {
    $q = $db->getQueryBuilder();
    $q->select('id')->from('lfb_transactions')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($spId, $ids)))->orderBy('id', 'ASC');
    return array_map('intval', $q->executeQuery()->fetchFirstColumn());
};
$rcLedger = static fn(): array => [
    $t->check('reconnect reads journals', $a, 'GET', '/spaces/' . $spId . '/journals', null, 200),
    $t->check('reconnect reads accounts', $a, 'GET', '/spaces/' . $spId . '/accounts', null, 200),
];
$rcE1 = $entry('rc1', $rcW + 2 * $day, 4200, 'Reconnect credit');
$rcE2 = $entry('rc2', $rcW + 3 * $day, -1300, 'Reconnect debit');
$rcE3 = $entry('rc3', $rcW + 4 * $day, 777, 'Earlier import');
$rcE4 = $entry('rc4', $rcW + 5 * $day, 55, 'Reconnect new');
// An earlier import left pending evidence under the same identifier space (same lfm: value).
$rcSeed = $db->getQueryBuilder();
$rcSeed->insert('lfb_transactions')->values([
    'space_id' => $rcSeed->createNamedParameter($spId, $ids),
    'bank_account_id' => $rcSeed->createNamedParameter($bank, $ids),
    'external_id' => $rcSeed->createNamedParameter('lfm:' . hash('sha256', json_encode(
        ['bank_provider', $provider, $bank, $rcE3->externalId], JSON_THROW_ON_ERROR))),
    'booking_date' => $rcSeed->createNamedParameter($rcE3->date),
    'amount_minor' => $rcSeed->createNamedParameter($rcE3->amountMinor, $ids),
    'description' => $rcSeed->createNamedParameter($rcE3->description),
    'status' => $rcSeed->createNamedParameter('pending'),
    'matched_journal_id' => $rcSeed->createNamedParameter(null, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_NULL),
    'created_by' => $rcSeed->createNamedParameter($a),
    'created_at' => $rcSeed->createNamedParameter(time(), $ids),
])->executeStatement();
[$rcJournals0, $rcAccounts0] = $rcLedger();
$rcTx0 = $txCount($spId);

$rcA = $conns->create($spId, $bank, $provider, 'BRL', $ref($spId, $bank));
$rcAId = (int)$rcA['id'];
$feed = [$rcE1, $rcE2, $rcE3];
$rcRunA = $sync->run($spId, $rcAId);
$rcAStatus = $svc->status($spId, $rcAId);
$t->record('first connection stages new evidence and dedupes against the earlier import row',
    $rcRunA['status'] === 'completed' && $rcRunA['entries'] === 3 && $rcRunA['created'] === 2
    && $rcRunA['skipped'] === 1 && $txCount($spId) === $rcTx0 + 2, 'first connection', $rcRunA);
$rcIdsA = $rcSpaceIds();
$conns->revoke($spId, $rcAId, (int)$conns->get($spId, $rcAId)['connection']['version']);

$rcB = $conns->create($spId, $bank, $provider, 'BRL', $ref($spId, $bank));
$rcBId = (int)$rcB['id'];
$t->record('the recreated connection is new and starts without a checkpoint',
    $rcBId !== $rcAId && $svc->status($spId, $rcBId)['windowEnd'] === null
    && $svc->status($spId, $rcBId)['revision'] === 0, 'fresh checkpoint', $svc->status($spId, $rcBId));
$feed = [$rcE1, $rcE2, $rcE3, $rcE4];
$rcRunB = $sync->run($spId, $rcBId);
$rcIdsB = $rcSpaceIds();
$t->record('an overlapping window after reconnect stages only the new entry and reuses every earlier row',
    $rcRunB['status'] === 'completed' && $rcRunB['windowStart'] === $rcW && $rcRunB['entries'] === 4
    && $rcRunB['created'] === 1 && $rcRunB['skipped'] === 3 && $txCount($spId) === $rcTx0 + 3
    && array_slice($rcIdsB, 0, count($rcIdsA)) === $rcIdsA && count($rcIdsB) === count($rcIdsA) + 1,
    'overlap', $rcRunB);
$t->record('the new connection checkpoint is independent of the revoked one',
    $svc->status($spId, $rcBId)['windowEnd'] === $rcW + BankSynchronizationService::MAX_WINDOW_DAYS * $day
    && $svc->status($spId, $rcAId) === $rcAStatus, 'checkpoints');
// Replay of the same window (lost checkpoint write): same ids, nothing new.
$rcRewind = static function () use ($db, $ids, $rcBId, $rcW): void {
    $r = $db->getQueryBuilder();
    $r->update('lfb_sync_checkpoints')->set('window_end', $r->createNamedParameter($rcW, $ids))
        ->where($r->expr()->eq('connection_id', $r->createNamedParameter($rcBId, $ids)))->executeStatement();
};
$rcRewind();
$rcReplay = $sync->run($spId, $rcBId);
$t->record('replaying the window after reconnect creates no duplicate and keeps the same ids',
    $rcReplay['created'] === 0 && $rcReplay['skipped'] === 4 && $rcSpaceIds() === $rcIdsB
    && $txCount($spId) === $rcTx0 + 3, 'replay', $rcReplay);
// Conflicting identity: amount, date and description are rejected and the checkpoint stays put.
$rcRewind();
$rcEnd = $svc->status($spId, $rcBId)['windowEnd'];
$feed = [$rcE1, $entry('rc2', $rcW + 3 * $day, -1301, 'Reconnect debit')];
$expect('a conflicting amount after reconnect is rejected', static fn() => $sync->run($spId, $rcBId), 'sync_evidence_conflict');
$rcFailed = $svc->status($spId, $rcBId);
$t->record('the conflict leaves the new checkpoint unadvanced and evidence unchanged',
    $rcFailed['windowEnd'] === $rcEnd && $rcFailed['lastStatus'] === 'failed'
    && $rcFailed['lastFailureCode'] === 'sync_evidence_conflict' && $rcFailed['leased'] === false
    && $rcSpaceIds() === $rcIdsB, 'conflict', $rcFailed);
foreach ([
    'date' => new BankStatementEntry($rcE1->externalId, gmdate('Y-m-d', $rcW + 6 * $day), $rcE1->amountMinor, $rcE1->description),
    'description' => new BankStatementEntry($rcE1->externalId, $rcE1->date, $rcE1->amountMinor, 'Changed description'),
    'amount' => new BankStatementEntry($rcE1->externalId, $rcE1->date, $rcE1->amountMinor + 1, $rcE1->description),
] as $rcWhat => $rcChanged) {
    $expect('a conflicting ' . $rcWhat . ' is rejected by the ingestion after reconnect',
        static fn() => $ingest->accept($spId, $rcBId, 'rc-conflict-' . $rcWhat . '-' . $tag, [$rcChanged], 'BRL'),
        'bank_import_conflict');
}
$t->record('rejected conflicts wrote no evidence', $rcSpaceIds() === $rcIdsB && $txCount($spId) === $rcTx0 + 3, 'no rows');
$t->record('reconnect never changes journals or account balances',
    $rcLedger() === [$rcJournals0, $rcAccounts0], 'ledger');
// Access control: revoked connection, foreign workspace, non-member.
$conns->revoke($spId, $rcBId, (int)$conns->get($spId, $rcBId)['connection']['version']);
$expect('a revoked recreated connection cannot synchronize', static fn() => $sync->run($spId, $rcBId), 'sync_connection_inactive');
$expect('a revoked connection cannot stage a batch', static fn() => $ingest->accept($spId, $rcBId, 'rc-revoked-' . $tag,
    [$rcE1], 'BRL'), 'connection_unavailable');
$expect('a revoked connection cannot complete a lease', static fn() => $svc->complete($spId, $rcBId, 'rc-holder', 1,
    $rcW, $rcW + $day), 'sync_connection_inactive');
$expect('the connection is not found through another workspace', static fn() => $sync->run($otherId, $rcBId), 'connection_not_found');
$rcDenied = false;
try {
    $actAs($b);
    $conns->requireSyncTrigger($spId, $rcBId);
} catch (\Throwable $e) {
    $rcDenied = true;
} finally {
    $actAs($a);
}
$t->record('a non-member cannot trigger a synchronization after reconnect', $rcDenied, 'denied');
$t->record('denied attempts left evidence and ledger unchanged',
    $rcSpaceIds() === $rcIdsB && $rcLedger() === [$rcJournals0, $rcAccounts0], 'unchanged');

// Real CSV import (BankingService) shares the lfb_transactions.external_id identity space: a
// statement row whose id is the provider identifier is the same evidence as the provider entry.
$banking = \OC::$server->get(\OCA\LibreFinance\Domain\Banking\BankingService::class);
$rcProviderId = static fn(BankStatementEntry $e): string => 'lfm:' . hash('sha256', json_encode(
    ['bank_provider', $provider, $bank, $e->externalId], JSON_THROW_ON_ERROR));
$rcAmount = static fn(int $minor): string => ($minor < 0 ? '-' : '') . intdiv(abs($minor), 100) . '.' . sprintf('%02d', abs($minor) % 100);
$rcCsv = static fn(BankStatementEntry $e): string => "id,date,amount,description\n"
    . $rcProviderId($e) . ',' . $e->date . ',' . $rcAmount($e->amountMinor) . ',' . $e->description . "\n";
$rcE5 = $entry('rc5', $rcW + 7 * $day, 500, 'CSV evidence');
$rcCsvFirst = $banking->import($spId, $bank, $rcCsv($rcE5));
$rcIdsCsv = $rcSpaceIds();
$t->record('a CSV import under the provider identifier stages one new row',
    $rcCsvFirst['imported'] === 1 && $rcCsvFirst['skipped'] === 0 && count($rcIdsCsv) === count($rcIdsB) + 1, 'csv first', $rcCsvFirst);
$rcC = $conns->create($spId, $bank, $provider, 'BRL', $ref($spId, $bank));
$rcCId = (int)$rcC['id'];
$feed = [$rcE1, $rcE2, $rcE3, $rcE4, $rcE5];
$rcRunC = $sync->run($spId, $rcCId);
$t->record('a reconnect after a CSV import dedupes the provider entry against the CSV row',
    $rcRunC['status'] === 'completed' && $rcRunC['entries'] === 5 && $rcRunC['created'] === 0
    && $rcRunC['skipped'] === 5 && $rcSpaceIds() === $rcIdsCsv, 'csv dedup', $rcRunC);
$rcCsvAgain = $banking->import($spId, $bank, $rcCsv($rcE5));
$t->record('re-importing the CSV after the provider sync is a replay',
    $rcCsvAgain['imported'] === 0 && $rcCsvAgain['skipped'] === 1 && $rcSpaceIds() === $rcIdsCsv, 'csv replay', $rcCsvAgain);
$expect('a CSV row conflicting with provider evidence is rejected', static fn() => $banking->import($spId, $bank,
    $rcCsv(new BankStatementEntry($rcE5->externalId, $rcE5->date, 501, $rcE5->description))), 'bank_import_conflict');
$rewindC = $db->getQueryBuilder();
$rewindC->update('lfb_sync_checkpoints')->set('window_end', $rewindC->createNamedParameter($rcW, $ids))
    ->where($rewindC->expr()->eq('connection_id', $rewindC->createNamedParameter($rcCId, $ids)))->executeStatement();
$feed = [$rcE1, new BankStatementEntry($rcE5->externalId, $rcE5->date, 501, $rcE5->description)];
$expect('a provider entry conflicting with the CSV row is rejected', static fn() => $sync->run($spId, $rcCId), 'sync_evidence_conflict');
$rcFailedC = $svc->status($spId, $rcCId);
$t->record('the CSV conflict leaves the checkpoint, evidence and ledger unchanged',
    $rcFailedC['windowEnd'] === $rcW && $rcFailedC['lastFailureCode'] === 'sync_evidence_conflict'
    && $rcSpaceIds() === $rcIdsCsv && $rcLedger() === [$rcJournals0, $rcAccounts0], 'csv conflict', $rcFailedC);
$conns->revoke($spId, $rcCId, (int)$conns->get($spId, $rcCId)['connection']['version']);

// An unfinished initial window is fixed once: a retry after UTC midnight covers the same range.
$conn3 = $conns->create($spId, $bank, $provider, 'BRL', $ref($spId, $bank));
$cid3 = (int)$conn3['id'];
$firstStart = $limitNow() - BankSynchronizationService::DEFAULT_HISTORY_DAYS * $day;
$feed = static function (): iterable {
    throw new \DomainException('sync_provider_unavailable');
};
$expect('the first initial fetch fails', static fn() => $sync->run($spId, $cid3), 'sync_provider_unavailable');
$t->record('a failed initial window leaves no completed checkpoint',
    $svc->status($spId, $cid3)['windowEnd'] === null, 'initial failed');
$clock->offset += $day;
$feed = [];
$initRetry = $sync->run($spId, $cid3);
$t->record('the retry after midnight reuses the original initial window start',
    $initRetry['status'] === 'completed' && $initRetry['windowStart'] === $firstStart
    && $firstStart !== $limitNow() - BankSynchronizationService::DEFAULT_HISTORY_DAYS * $day, 'initial retry', $initRetry);

// ---- Scheduled catch-up job (#372): opt-in, bounded, deterministic; synthetic provider only ----
$cfg = \OC::$server->get(\OCP\IConfig::class);
$job = new \OCA\LibreFinance\BackgroundJob\BankSynchronizationJob($clock, $sync, $cfg,
    \OC::$server->get(\Psr\Log\LoggerInterface::class));
$runJob = static function () use ($job, $cfg): void {
    $cfg->setAppValue('librefinance', \OCA\LibreFinance\BackgroundJob\BankSynchronizationJob::CURSOR_KEY, '0');
    (new \ReflectionMethod($job, 'run'))->invoke($job, null);
};
$nonPending = static function (int $space) use ($db, $ids): int {
    $q = $db->getQueryBuilder();
    $q->select($q->func()->count('*', 'n'))->from('lfb_transactions')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($space, $ids)))
        ->andWhere($q->expr()->neq('status', $q->createNamedParameter('pending')));
    return (int)$q->executeQuery()->fetchOne();
};
$feed = static fn($from, $through): iterable => [new BankStatementEntry(
    'job-' . $from->getTimestamp() . '-' . $tag, $dateAt($from->getTimestamp() + $day), 700, 'Synthetic job')];
$clock->offset += 2 * $day;
$jobEnd0 = $svc->status($spId, $cid3)['windowEnd'];
$jobTx0 = $txCount($spId);
$jobNonPending0 = $nonPending($spId);
$jobCalls0 = $stub->calls;

$t->record('auto sync is disabled by default and the scan ignores the connection',
    $conns->get($spId, $cid3)['connection']['autoSync'] === false
    && !in_array($cid3, array_column($conns->scanAutoSync(0, 200)['items'], 'connectionId'), true), 'default off');
$runJob();
$t->record('a disabled connection is not synchronized by the job',
    $svc->status($spId, $cid3)['windowEnd'] === $jobEnd0 && $txCount($spId) === $jobTx0
    && $stub->calls === $jobCalls0, 'job disabled');

$expect('a stale version cannot change the policy',
    static fn() => $conns->setAutoSync($spId, $cid3, true, 99), 'connection_version_conflict');
$enabled = $conns->setAutoSync($spId, $cid3, true, (int)$conn3['version']);
$t->record('the installed app registers the scheduled catch-up job through the migration',
    \OC::$server->get(\OCP\BackgroundJob\IJobList::class)
        ->has(\OCA\LibreFinance\BackgroundJob\BankSynchronizationJob::class, null), 'job registered');
$scan = $conns->scanAutoSync(0, 200);
$optInEvents = $conns->get($spId, $cid3)['events'];
$t->record('opt-in is versioned and audited and makes the connection scannable',
    $enabled['autoSync'] === true && $enabled['version'] === (int)$conn3['version'] + 1
    && in_array($cid3, array_column($scan['items'], 'connectionId'), true)
    && $optInEvents[count($optInEvents) - 1]['action'] === 'auto_sync_on', 'opt-in', $enabled);
$scanOne = $conns->scanAutoSync(0, 1);
$t->record('the scan is bounded and keyset ordered',
    count($scanOne['items']) <= 1 && ($scanOne['nextAfterId'] === null || $scanOne['nextAfterId'] > 0), 'scan');

$runJob();
$jobEnd1 = $svc->status($spId, $cid3)['windowEnd'];
$jobTx1 = $txCount($spId);
$t->record('the job catches up through the existing checkpoint without posting or matching',
    $jobEnd1 > $jobEnd0 && $jobTx1 > $jobTx0 && $nonPending($spId) === $jobNonPending0
    && $stub->calls > $jobCalls0, 'catch-up', ['end' => $jobEnd1, 'tx' => $jobTx1]);
$runJob();
$t->record('a repeated run is idempotent: no duplicate evidence',
    $svc->status($spId, $cid3)['windowEnd'] === $jobEnd1 && $txCount($spId) === $jobTx1, 'repeat');

// Near-real-time refresh: a caught-up connection re-reads the previous and the current UTC
// day, stages a same-day movement as pending evidence and never moves the checkpoint.
$jobFeed = $feed;
$nrtWindows = [];
$nrtFeed = static function (int $amount) use (&$nrtWindows, $entry, $day): \Closure {
    return static function ($from, $through) use (&$nrtWindows, $entry, $day, $amount): iterable {
        $nrtWindows[] = [$from->getTimestamp(), $through->getTimestamp()];
        return [$entry('nrt-today', $through->getTimestamp() - $day, $amount, 'Synthetic same-day movement')];
    };
};
$feed = $nrtFeed(900);
$nrtEnd0 = $svc->status($spId, $cid3)['windowEnd'];
$nrtTx0 = $txCount($spId);
$nrt = $sync->refreshRecent($spId, $cid3);
$t->record('a caught-up connection stages a same-day movement without moving the checkpoint',
    $nrtEnd0 === $limitNow() && $nrt['status'] === 'refreshed' && $nrt['created'] === 1
    && $nrtWindows === [[$limitNow() - $day, $limitNow() + $day]]
    && $svc->status($spId, $cid3)['windowEnd'] === $nrtEnd0 && $txCount($spId) === $nrtTx0 + 1
    && $nonPending($spId) === $jobNonPending0, 'near real time', $nrt);
$nrtAgain = $sync->refreshRecent($spId, $cid3);
$t->record('a repeated near-real-time refresh is an idempotent replay',
    $nrtAgain['status'] === 'refreshed' && $nrtAgain['created'] === 0 && $nrtAgain['skipped'] === 1
    && $txCount($spId) === $nrtTx0 + 1, 'near real time replay', $nrtAgain);
$feed = $nrtFeed(901);
$expect('a changed same-day movement is an evidence conflict',
    static fn() => $sync->refreshRecent($spId, $cid3), 'sync_evidence_conflict');
$t->record('the near-real-time conflict keeps the checkpoint and the staged evidence',
    $svc->status($spId, $cid3)['windowEnd'] === $nrtEnd0 && $txCount($spId) === $nrtTx0 + 1, 'near real time conflict');
$feed = $nrtFeed(900);
$nrtRecovered = $sync->refreshRecent($spId, $cid3);
$nrtStatus = $svc->status($spId, $cid3);
$t->record('a successful refresh clears the previous failure without moving the checkpoint',
    $nrtRecovered['status'] === 'refreshed' && $nrtStatus['lastStatus'] === 'ok'
    && $nrtStatus['lastFailureCode'] === null && $nrtStatus['windowEnd'] === $nrtEnd0, 'near real time recovered', $nrtStatus);
$feed = $jobFeed;
$jobTx1 = $txCount($spId);

// Overlap with a manual run: the held lease is skipped and nothing advances.
$clock->offset += 2 * $day;
$manual = $svc->acquire($spId, $cid3, 'manual-holder', 300);
$runJob();
$t->record('overlap with a manual run skips the connection and never advances the checkpoint',
    $svc->status($spId, $cid3)['windowEnd'] === $jobEnd1 && $txCount($spId) === $jobTx1, 'overlap');
$svc->release($spId, $cid3, 'manual-holder', (int)$manual['fence']);
$runJob();
$t->record('after the lease is released the job resumes from the durable checkpoint',
    $svc->status($spId, $cid3)['windowEnd'] > $jobEnd1 && $txCount($spId) > $jobTx1, 'resume');

// A failing provider is isolated and does not advance the checkpoint.
$clock->offset += 2 * $day;
$jobEnd2 = $svc->status($spId, $cid3)['windowEnd'];
$jobTx2 = $txCount($spId);
$feed = static function (): iterable {
    throw new \DomainException('sync_provider_unavailable');
};
$runJob();
$t->record('a failing window is isolated and the checkpoint stays put',
    $svc->status($spId, $cid3)['windowEnd'] === $jobEnd2 && $txCount($spId) === $jobTx2
    && $svc->status($spId, $cid3)['lastStatus'] === 'failed', 'job failure');

// Paused, then disabled connections are not executed.
$feed = static fn($from, $through): iterable => [];
$jobCalls3 = $stub->calls;
$pausedAuto = $conns->pause($spId, $cid3, $enabled['version']);
$runJob();
$t->record('a paused connection is skipped by the job',
    $svc->status($spId, $cid3)['windowEnd'] === $jobEnd2 && $stub->calls === $jobCalls3, 'job paused');
$resumed = $conns->resume($spId, $cid3, $pausedAuto['version']);

// Lifecycle gate: an archived workspace is neither scanned nor synchronized.
$setArchived = static function (bool $archived) use ($db, $spId): void {
    $q = $db->getQueryBuilder();
    $q->update('lf_spaces')
        ->set('archived', $q->createNamedParameter($archived, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL))
        ->where($q->expr()->eq('id', $q->createNamedParameter($spId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
        ->executeStatement();
};
$setArchived(true);
$archCalls = $stub->calls;
$runJob();
// status() is a user read gate that an archived workspace rightly rejects: read the row directly.
$qa = $db->getQueryBuilder();
$qa->select('window_end', 'last_status')->from('lfb_sync_checkpoints')
    ->where($qa->expr()->eq('space_id', $qa->createNamedParameter($spId, $ids)))
    ->andWhere($qa->expr()->eq('connection_id', $qa->createNamedParameter($cid3, $ids)));
$archRow = $qa->executeQuery()->fetchAssociative();
$t->record('an archived workspace is skipped: no provider call, checkpoint and status unchanged',
    $stub->calls === $archCalls && (int)$archRow['window_end'] === $jobEnd2
    && (string)$archRow['last_status'] === 'failed'
    && !in_array($cid3, array_column($conns->scanAutoSync(0, 200)['items'], 'connectionId'), true),
    'job archived');
$setArchived(false);
$runJob();
$t->record('a restored workspace resumes from the old checkpoint',
    $stub->calls > $archCalls && $svc->status($spId, $cid3)['windowEnd'] > $jobEnd2, 'job restored');
// Module policy: a workspace that turned the banking module off stops scheduled work too.
$modules = \OC::$server->get(\OCA\LibreFinance\Service\ModuleService::class);
$modCalls = $stub->calls;
$modEnd = $svc->status($spId, $cid3)['windowEnd'];
$modTx = $txCount($spId);
$modules->toggle($spId, 'librefinance_banking', false);
$clock->offset += 2 * $day;
$runJob();
$qm = $db->getQueryBuilder();
$qm->select('window_end')->from('lfb_sync_checkpoints')
    ->where($qm->expr()->eq('space_id', $qm->createNamedParameter($spId, $ids)))
    ->andWhere($qm->expr()->eq('connection_id', $qm->createNamedParameter($cid3, $ids)));
$t->record('a disabled banking module is skipped: no provider call, checkpoint and transactions unchanged',
    $stub->calls === $modCalls && (int)$qm->executeQuery()->fetchOne() === $modEnd && $txCount($spId) === $modTx
    && !in_array($cid3, array_column($conns->scanAutoSync(0, 200)['items'], 'connectionId'), true),
    'job module off');
$expect('the manual trigger is still refused while the module is disabled (control)',
    static fn() => $conns->requireSyncTrigger($spId, $cid3), 'module_disabled');
$modules->toggle($spId, 'librefinance_banking', true);
$runJob();
$t->record('re-enabling the module resumes from the old checkpoint',
    $stub->calls > $modCalls && $svc->status($spId, $cid3)['windowEnd'] > $modEnd, 'job module on');
// Legacy governance binding (no SaaS environment): the scheduled gate must mirror the manual
// path, so a bound workspace whose group is gone is skipped, while an existing group still syncs.
$groupManager = \OC::$server->get(\OCP\IGroupManager::class);
$appConfig = \OC::$server->get(\OCP\IConfig::class);
$oldManaged = $appConfig->getAppValue('librefinance', 'managed_spaces', 'no');
$govGid = 'lfsyncgov' . $tag;
$govGroup = $groupManager->createGroup($govGid);
$bindGroup = static function (?string $gid) use ($db, $spId): void {
    $q = $db->getQueryBuilder();
    $q->update('lf_spaces')
        ->set('governance_gid', $q->createNamedParameter($gid))
        ->where($q->expr()->eq('id', $q->createNamedParameter($spId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
        ->executeStatement();
};
$cpRow = static function () use ($db, $spId, $cid3, $ids): array {
    $q = $db->getQueryBuilder();
    $q->select('window_end', 'fence', 'last_status')->from('lfb_sync_checkpoints')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($spId, $ids)))
        ->andWhere($q->expr()->eq('connection_id', $q->createNamedParameter($cid3, $ids)));
    return $q->executeQuery()->fetchAssociative();
};
$appConfig->setAppValue('librefinance', 'managed_spaces', 'yes');
$bindGroup($govGid);
$clock->offset += 2 * $day;
$govRow0 = $cpRow();
$govCalls0 = $stub->calls;
$groupDeleted = $govGroup->delete();
$runJob();
$govRow1 = $cpRow();
$t->record('a legacy-bound workspace whose group was deleted is skipped: no lease, checkpoint or provider call',
    $groupDeleted && $stub->calls === $govCalls0 && $govRow1 === $govRow0
    && !in_array($cid3, array_column($conns->scanAutoSync(0, 200)['items'], 'connectionId'), true),
    'legacy group deleted');
$expect('a legacy-bound workspace with a missing group yields no scheduled execution context',
    static fn() => $conns->requireScheduledExecutionContext($spId, $cid3), 'sync_connection_inactive');
// Control: the manual path keeps its previous eligibility (no scheduled lifecycle gate).
$manualCallsBefore = $stub->calls;
$manualRun = $sync->run($spId, $cid3);
$t->record('manual run is unaffected by the scheduled lifecycle gate (group deleted)',
    $stub->calls > $manualCallsBefore && in_array($manualRun['status'], ['completed', 'up_to_date'], true),
    'manual group deleted');
$postManualRow = $cpRow();
$postManualCalls = $stub->calls;
$clock->offset += 2 * $day;
$groupManager->createGroup($govGid);
$runJob();
$t->record('a legacy-bound workspace with an existing group still syncs by the scheduled run itself (control)',
    $stub->calls > $postManualCalls && (int)$cpRow()['window_end'] > (int)$postManualRow['window_end'],
    'legacy group present');
$bindGroup(null);
$appConfig->setAppValue('librefinance', 'managed_spaces', $oldManaged);
$groupManager->get($govGid)?->delete();
$clock->offset += 2 * $day;
$unboundCalls = $stub->calls;
$runJob();
$t->record('an unbound workspace is unaffected by the legacy group gate',
    $stub->calls > $unboundCalls, 'unbound');
// Managed mode on with no group binding: the manual gate refuses it, so the job must too.
$appConfig->setAppValue('librefinance', 'managed_spaces', 'yes');
$clock->offset += 2 * $day;
$mgdRow0 = $cpRow();
$mgdCalls0 = $stub->calls;
$runJob();
$t->record('an unbound workspace under managed mode is skipped: no lease, checkpoint or provider call',
    $stub->calls === $mgdCalls0 && $cpRow() === $mgdRow0
    && !in_array($cid3, array_column($conns->scanAutoSync(0, 200)['items'], 'connectionId'), true),
    'unbound managed');
$expect('an unbound workspace under managed mode yields no scheduled execution context',
    static fn() => $conns->requireScheduledExecutionContext($spId, $cid3), 'sync_connection_inactive');
$manualCallsMgd = $stub->calls;
$manualRunMgd = $sync->run($spId, $cid3);
$t->record('manual run is unaffected by the scheduled lifecycle gate (unbound, managed mode)',
    $stub->calls > $manualCallsMgd && in_array($manualRunMgd['status'], ['completed', 'up_to_date'], true),
    'manual unbound managed');
$postMgdRow = $cpRow();
$postMgdCalls = $stub->calls;
$clock->offset += 2 * $day;
$appConfig->setAppValue('librefinance', 'managed_spaces', $oldManaged);
$runJob();
$t->record('restoring managed mode off resumes syncing for the unbound workspace by the scheduled run itself (control)',
    $stub->calls > $postMgdCalls && (int)$cpRow()['window_end'] > (int)$postMgdRow['window_end'],
    'unbound restored');
$stubCallsBeforeOff = $stub->calls;
$offEnd = $svc->status($spId, $cid3)['windowEnd'];
$off = $conns->setAutoSync($spId, $cid3, false, $resumed['version']);
$runJob();
$t->record('disabling the policy stops the job and every ledger row stays pending',
    $off['autoSync'] === false && $svc->status($spId, $cid3)['windowEnd'] === $offEnd
    && $stub->calls === $stubCallsBeforeOff && $nonPending($spId) === $jobNonPending0, 'job off');
$t->finish();
