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
    public function __construct(private string $id, public string $app) {}
    public function appId(): string { return $this->app; }
    public function id(): string { return $this->id; }
    public function name(): string { return 'Synthetic sync bank'; }
    public function fetch(\OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext $context,
        \DateTimeImmutable $from, \DateTimeImmutable $through): iterable {
        throw new \LogicException('no remote bank request is allowed');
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
    $registry->withEnabledApps([$stubApp]), \OC::$server->get(\OCA\LibreFinance\Service\AccountReferenceGuard::class));
$clock = new class extends \OC\AppFramework\Utility\TimeFactory {
    public int $offset = 0;
    public function getTime(): int { return parent::getTime() + $this->offset; }
};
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
        'revision' => 0, 'fence' => 0, 'leased' => false, 'leaseExpiresAt' => null], 'empty');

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
$t->finish();
