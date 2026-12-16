<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// The HTTP race checks need no Nextcloud internals. The direct service checks run only
// inside the bootstrapped basic suite, where the harness and the local database are the
// same instance; a standalone run stays HTTP-only (with a notice) because LF_BASE_URL may
// point to a different instance than any local server tree.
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
$direct = class_exists('OC');
if (!$direct) {
    fwrite(STDERR, "account-deletion-race: direct service checks not run (no server bootstrap)\n");
}
$sid = (int)$space['id'];
if ($direct) {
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

// Commit-time contention can surface as a raw driver exception. Only recognized lock
// failures are classified as retryable; unrelated failures and other types are not.
$retryable = static fn(\Throwable $e): bool => \OCA\LibreFinance\Service\AccountReferenceGuard::isRetryableLockFailure($e);
$t->record('race: raw driver commit contention is classified as retryable',
    $retryable(new \PDOException('SQLSTATE[HY000]: General error: 5 database is locked'))
    && $retryable(new \PDOException('SQLSTATE[55P03]: Lock not available'))
    && $retryable(new \PDOException('SQLSTATE[40001]: Serialization failure'))
    && $retryable(new \PDOException('outer', 0, new \PDOException('SQLSTATE[40001]: Serialization failure'))),
    'classified');
$t->record('race: unrelated commit failures are not classified as retryable',
    !$retryable(new \PDOException('SQLSTATE[23000]: Integrity constraint violation'))
    && !$retryable(new \PDOException('SQLSTATE[42S02]: Base table or view not found'))
    && !$retryable(new \RuntimeException('SQLSTATE[HY000]: General error: 5 database is locked')),
    'not classified');

// reverse() fails fast on PostgreSQL lock_timeout (55P03) wherever it sits in the cause chain;
// 40001 and unrelated messages must not be treated as lock_timeout (they keep their retries).
$pgLock = new \ReflectionMethod(\OCA\LibreFinance\Service\LedgerService::class, 'hasPgLockTimeout');
$pgLock->setAccessible(true);
$t->record('race: reverse detects 55P03 in the outer message and in a wrapped cause only',
    $pgLock->invoke(null, new \PDOException('SQLSTATE[55P03]: Lock not available')) === true
    && $pgLock->invoke(null, new \PDOException('commit failed', 0, new \PDOException('SQLSTATE[55P03]: Lock not available'))) === true
    && $pgLock->invoke(null, new \PDOException('commit failed', 0, new \PDOException('SQLSTATE[40001]: Serialization failure'))) === false
    && $pgLock->invoke(null, new \PDOException('SQLSTATE[HY000]: General error: 5 database is locked')) === false,
    'chain walked');

// Deterministic reserve() error mapping against the real OCP types. The connection and
// query builder are doubles generated from the real interfaces by reflection; the lock
// timeout is a real OCP\DB\Exception reporting REASON_LOCK_WAIT_TIMEOUT. This proves the
// error mapping only, NOT a real concurrent database interleaving (covered by the HTTP races).
$double = static function (string $iface, array $handlers): object {
    $methods = '';
    foreach ((new \ReflectionClass($iface))->getMethods() as $m) {
        $params = [];
        foreach ($m->getParameters() as $p) {
            $s = ($p->hasType() ? str_replace('self', $iface, (string)$p->getType()) . ' ' : '')
                . ($p->isPassedByReference() ? '&' : '') . ($p->isVariadic() ? '...' : '') . '$' . $p->getName();
            if ($p->isDefaultValueAvailable() && !$p->isVariadic()) {
                $s .= ' = ' . var_export($p->getDefaultValue(), true);
            }
            $params[] = $s;
        }
        $rt = $m->hasReturnType() ? str_replace('self', $iface, (string)$m->getReturnType()) : null;
        $call = '$this->__lfCall(__FUNCTION__, func_get_args())';
        $body = $rt === 'void' ? $call . '; return;' : ($rt === 'never' ? $call . '; throw new \LogicException("never");' : 'return ' . $call . ';');
        $methods .= 'public function ' . $m->getName() . '(' . implode(', ', $params) . ')'
            . ($rt !== null ? ': ' . $rt : '') . ' { ' . $body . ' } ';
    }
    return eval('return new class($handlers) implements \\' . $iface . ' { public function __construct(private array $h) {} '
        . 'private function __lfCall(string $n, array $a): mixed { $f = $this->h[$n] ?? $this->h["*"] ?? null; '
        . 'if ($f === null) { throw new \LogicException("unexpected call " . $n); } return $f($this, $a); } ' . $methods . '};');
};
// Use the installed OCP interface and existing fault-injection double to exercise
// the catalog retry boundary. DBAL can lose its nesting level on failed COMMIT;
// the driver may still hold a writer lock. A retry requires successful cleanup.
// These checks prove the service's recovery decisions, not a new DB race.
$catalogType = new \ReflectionClass(\OCA\LibreFinance\Service\CatalogService::class);
$catalogDb = $catalogType->getProperty('db');
$catalogRun = $catalogType->getMethod('inRootTransaction');
$catalogDb->setAccessible(true);
$catalogRun->setAccessible(true);
foreach (['root-reset', 'nested', 'close-fails'] as $mode) {
    $events = [];
    $attempt = 0;
    $dirty = false;
    $busy = new \PDOException('SQLSTATE[HY000]: General error: 5 database is locked');
    $fake = $double(\OCP\IDBConnection::class, [
        'inTransaction' => static fn(): bool => $mode === 'nested',
        'beginTransaction' => static function () use (&$attempt, &$events, &$dirty): void {
            $events[] = 'begin';
            if ($dirty) throw new \LogicException('retry on failed driver transaction');
            ++$attempt;
        },
        'commit' => static function () use (&$attempt, &$events, &$dirty, $busy): void {
            $events[] = 'commit';
            if ($attempt === 1) {
                $dirty = true;
                throw $busy;
            }
        },
        'rollBack' => static function () use (&$events): void {
            $events[] = 'rollback';
            throw new \RuntimeException('DBAL has no active transaction');
        },
        'close' => static function () use (&$events, &$dirty, $mode): void {
            $events[] = 'close';
            if ($mode === 'close-fails') throw new \RuntimeException('connection reset failed');
            $dirty = false;
        },
    ]);
    $catalog = $catalogType->newInstanceWithoutConstructor();
    $catalogDb->setValue($catalog, $fake);
    $caught = null;
    $result = null;
    try {
        $result = $catalogRun->invoke($catalog, static function () use (&$events): int {
            $events[] = 'write';
            return 42;
        });
    } catch (\Throwable $e) {
        $caught = $e;
    }
    $expected = ['begin', 'write', 'commit', 'rollback'];
    if ($mode === 'root-reset') {
        $expected = [...$expected, 'close', 'begin', 'write', 'commit'];
        $ok = $caught === null && $result === 42 && !$dirty && $attempt === 2;
    } elseif ($mode === 'close-fails') {
        $expected[] = 'close';
        $ok = $caught === $busy && $attempt === 1;
    } else {
        $ok = $caught === $busy && $attempt === 1;
    }
    $t->record('catalog COMMIT recovery ' . $mode, $ok && $events === $expected,
        implode(',', $events));
}

$builder = static function (callable $exec, ?callable $query = null, ?callable $forUpdate = null) use ($double): object {
    $expr = $double(\OCP\DB\QueryBuilder\IExpressionBuilder::class, ['*' => static fn(): string => '']);
    $h = ['expr' => static fn(): object => $expr, 'createNamedParameter' => static fn(): string => ':p',
        'executeStatement' => $exec];
    foreach (['update', 'set', 'where', 'andWhere', 'select', 'from', 'forUpdate'] as $n) {
        $h[$n] = $n === 'forUpdate' && $forUpdate !== null ? $forUpdate : static fn(object $self): object => $self;
    }
    if ($query !== null) {
        $h['executeQuery'] = $query;
    }
    return $double(\OCP\DB\QueryBuilder\IQueryBuilder::class, $h);
};
$guardFor = static function (object $update, object $select, string $provider) use ($double): \OCA\LibreFinance\Service\AccountReferenceGuard {
    $queue = [$update, $select];
    return new \OCA\LibreFinance\Service\AccountReferenceGuard($double(\OCP\IDBConnection::class, [
        'inTransaction' => static fn(): bool => true,
        'getDatabaseProvider' => static fn(): string => $provider,
        'getQueryBuilder' => static function () use (&$queue): object {
            return array_shift($queue);
        },
    ]));
};
$resultOf = static fn(array $row): callable => static fn(): object => $double(\OCP\DB\IResult::class,
    ['fetchAssociative' => static fn(): array => $row]);
$pg = \OCP\IDBConnection::PLATFORM_POSTGRES;
$updated = static fn(): int => 1;

// Normal path: the locking read succeeds and returns the account currency.
$forUpdateCalls = 0;
$normal = $guardFor($builder($updated), $builder($updated, $resultOf(['currency' => 'BRL', 'active' => true, 'is_bank' => false]),
    static function (object $self) use (&$forUpdateCalls): object {
        ++$forUpdateCalls;
        return $self;
    }), $pg);
$t->record('race: reserve returns the currency through a locking read when nothing contends',
    $normal->reserve(1, 10) === 'BRL' && $forUpdateCalls === 1, 'forUpdate=' . $forUpdateCalls);

// Lock timeout raised by the locking read becomes the retryable busy error.
$timeout = new class('lock wait timeout') extends \OCP\DB\Exception {
    public function getReason(): ?int {
        return self::REASON_LOCK_WAIT_TIMEOUT;
    }
};
$timedOut = $guardFor($builder($updated), $builder($updated, static function () use ($timeout): never {
    throw $timeout;
}), $pg);
try {
    $timedOut->reserve(1, 10, false, true);
    $mapped = false;
} catch (\DomainException $e) {
    $mapped = $e->getMessage() === 'account_reference_busy' && $e->getPrevious() === $timeout;
}
$t->record('race: locking-read lock timeout maps to retryable account_reference_busy', $mapped,
    $mapped ? 'account_reference_busy' : 'not mapped');

// Unrelated database errors from the locking read are rethrown unchanged, never retried.
$unrelated = new \OCP\DB\Exception('syntax error near FROM');
$broken = $guardFor($builder($updated), $builder($updated, static function () use ($unrelated): never {
    throw $unrelated;
}), $pg);
try {
    $broken->reserve(1, 10);
    $rethrown = false;
} catch (\Throwable $e) {
    $rethrown = $e === $unrelated;
}
$t->record('race: unrelated locking-read error is rethrown unchanged', $rethrown, $rethrown ? 'rethrown' : 'altered');

// An inactive account row is not reservable for a posting reference.
$inactive = $guardFor($builder($updated), $builder($updated, $resultOf(['currency' => 'BRL', 'active' => false, 'is_bank' => false])), $pg);
try {
    $inactive->reserve(1, 10);
    $notFound = false;
} catch (\DomainException $e) {
    $notFound = $e->getMessage() === 'account_not_found';
}
$t->record('race: inactive account is not reservable', $notFound, $notFound ? 'account_not_found' : 'reserved');
}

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

// Combined edit (name + parentId in one PUT) lock order. The edit plans its account
// locks in ascending id order, as a posting does. Two opposite combined edits of two
// groups must never both create a cycle (deadlock/500/cycle are failures), and a combined
// edit running together with a posting on the edited leaf must leave history unchanged.
// As above the requests are only started together: the interleaving is not proven to be
// contested on every run, so the asserted invariants hold for every valid ordering.
$isBusy = static fn(array $r): bool => $r['code'] === 409
    && ($r['body']['error'] ?? null) === 'account_reference_busy';
for ($i = 1; $i <= 3; ++$i) {
    $ga = $t->check('race: combined-edit group A #' . $i, $user, 'POST', $base . '/accounts',
        ['code' => 'CA_' . strtoupper($tag) . '_' . $i, 'name' => 'Combined A ' . $i,
            'class' => 'expense', 'kind' => 'group'], 201);
    $gb = $t->check('race: combined-edit group B #' . $i, $user, 'POST', $base . '/accounts',
        ['code' => 'CB_' . strtoupper($tag) . '_' . $i, 'name' => 'Combined B ' . $i,
            'class' => 'expense', 'kind' => 'group'], 201);
    $aid = (int)$ga['id'];
    $bid = (int)$gb['id'];
    [$editA, $editB] = $t->parallel(
        ['user' => $user, 'method' => 'PUT', 'path' => $base . '/accounts/' . $aid,
            'data' => ['name' => 'Combined A moved ' . $i, 'parentId' => $bid]],
        ['user' => $user, 'method' => 'PUT', 'path' => $base . '/accounts/' . $bid,
            'data' => ['name' => 'Combined B moved ' . $i, 'parentId' => $aid]]);
    // A busy edit stored nothing and is retryable; the retry sees the final tree.
    if ($isBusy($editA)) {
        $editA = $t->request($user, 'PUT', $base . '/accounts/' . $aid,
            ['name' => 'Combined A moved ' . $i, 'parentId' => $bid]);
    }
    if ($isBusy($editB)) {
        $editB = $t->request($user, 'PUT', $base . '/accounts/' . $bid,
            ['name' => 'Combined B moved ' . $i, 'parentId' => $aid]);
    }
    $okCount = ($editA['code'] === 200 ? 1 : 0) + ($editB['code'] === 200 ? 1 : 0);
    $cycleRejected = static fn(array $r): bool => $r['code'] === 422
        && ($r['body']['error'] ?? null) === 'hierarchy_cycle';
    $t->record('race: opposite combined edits never both succeed #' . $i,
        $okCount === 1 && ($cycleRejected($editA) || $cycleRejected($editB)),
        'a=' . $editA['code'] . ' b=' . $editB['code'],
        ['a' => $editA, 'b' => $editB]);
    $tree = $t->check('race: read combined-edit tree #' . $i, $user, 'GET', $base . '/accounts', null, 200);
    $parents = [];
    foreach ($tree['accounts'] as $item) {
        $parents[(int)$item['id']] = $item['parentId'] ?? $item['parent_id'] ?? null;
    }
    $cyclic = false;
    foreach ([$aid, $bid] as $start) {
        $seen = [];
        for ($cursor = $start; $cursor !== null; $cursor = isset($parents[$cursor]) ? (int)$parents[$cursor] : null) {
            if (isset($seen[$cursor])) {
                $cyclic = true;
                break;
            }
            $seen[$cursor] = true;
        }
    }
    $t->record('race: stored hierarchy stays acyclic after opposite edits #' . $i, !$cyclic,
        $cyclic ? 'cycle' : 'acyclic');
    // The responses identify the winner: it must hold its requested name and parent, and the
    // rejected edit must leave its group completely untouched (not even the rename persists).
    $byAccount = [];
    foreach ($tree['accounts'] as $item) {
        $byAccount[(int)$item['id']] = $item;
    }
    $parentOf = static fn(array $row): ?int => ($row['parent_id'] ?? $row['parentId'] ?? null) === null
        ? null : (int)($row['parent_id'] ?? $row['parentId']);
    $expected = [
        $aid => ['won' => $editA['code'] === 200, 'name' => 'Combined A', 'parent' => $bid],
        $bid => ['won' => $editB['code'] === 200, 'name' => 'Combined B', 'parent' => $aid],
    ];
    $statesMatch = true;
    foreach ($expected as $groupId => $want) {
        $row = $byAccount[$groupId] ?? null;
        $statesMatch = $statesMatch && $row !== null && ($want['won']
            ? $row['name'] === $want['name'] . ' moved ' . $i && $parentOf($row) === $want['parent']
            : $row['name'] === $want['name'] . ' ' . $i && $parentOf($row) === null);
    }
    $t->record('race: opposite edits leave the winner applied and the rejected group untouched #' . $i,
        $statesMatch, 'a=' . $editA['code'] . ' b=' . $editB['code']);

    // Combined edit versus a posting on the edited leaf: ordering must not matter.
    $target = $t->check('race: combined-edit target group #' . $i, $user, 'POST', $base . '/accounts',
        ['code' => 'CT_' . strtoupper($tag) . '_' . $i, 'name' => 'Combined target ' . $i,
            'class' => 'expense', 'kind' => 'group'], 201);
    $leaf = $t->check('race: combined-edit posting leaf #' . $i, $user, 'POST', $base . '/accounts',
        ['code' => 'CL_' . strtoupper($tag) . '_' . $i, 'name' => 'Combined leaf ' . $i,
            'class' => 'expense'], 201);
    $cash = $t->check('race: combined-edit counter account #' . $i, $user, 'POST', $base . '/accounts',
        ['code' => 'CC_' . strtoupper($tag) . '_' . $i, 'name' => 'Combined cash ' . $i,
            'class' => 'asset'], 201);
    $posting = ['debitId' => (int)$leaf['id'], 'creditId' => (int)$cash['id'], 'amountMinor' => 1234,
        'date' => '2026-11-21', 'memo' => 'Combined edit race ' . $tag . ' ' . $i, 'externalKey' => 'combined:' . $tag . ':' . $i];
    $edit = ['name' => 'Combined leaf edited ' . $i, 'parentId' => (int)$target['id']];
    [$postResult, $editResult] = $t->parallel(
        ['user' => $user, 'method' => 'POST', 'path' => $base . '/journals', 'data' => $posting],
        ['user' => $user, 'method' => 'PUT', 'path' => $base . '/accounts/' . (int)$leaf['id'], 'data' => $edit]);
    if ($isBusy($postResult)) {
        $postResult = $t->request($user, 'POST', $base . '/journals', $posting);
    }
    if ($isBusy($editResult)) {
        $editResult = $t->request($user, 'PUT', $base . '/accounts/' . (int)$leaf['id'], $edit);
    }
    $t->record('race: combined edit and posting on the edited leaf both complete #' . $i,
        $postResult['code'] === 201 && $editResult['code'] === 200,
        'post=' . $postResult['code'] . ' edit=' . $editResult['code'],
        ['post' => $postResult, 'edit' => $editResult]);
    // A 200 must not hide a lost move: read the leaf after both requests and any retries.
    $afterEdit = $t->check('race: read the edited leaf after the posting race #' . $i,
        $user, 'GET', $base . '/accounts', null, 200);
    $storedLeaf = null;
    foreach ($afterEdit['accounts'] as $item) {
        if ((int)$item['id'] === (int)$leaf['id']) {
            $storedLeaf = $item;
        }
    }
    $t->record('race: combined edit persisted both the name and the parent #' . $i,
        $storedLeaf !== null && $storedLeaf['name'] === $edit['name']
        && (int)($storedLeaf['parent_id'] ?? $storedLeaf['parentId'] ?? 0) === (int)$target['id'],
        $storedLeaf === null ? 'missing' : 'name=' . $storedLeaf['name']
            . ' parent=' . json_encode($storedLeaf['parent_id'] ?? $storedLeaf['parentId'] ?? null));
    $journals = $t->check('race: exactly one posting persisted after combined edit #' . $i,
        $user, 'GET', $base . '/journals', null, 200);
    $matching = array_values(array_filter($journals['journals'] ?? [],
        static fn(array $j): bool => ($j['memo'] ?? null) === $posting['memo']));
    // The listing carries the amount on each leg, never on the journal row.
    $legs = $matching === [] ? [] : $matching[0]['postings'];
    $legAmount = static function (array $legs, int $accountId): ?int {
        foreach ($legs as $leg) {
            if ((int)$leg['accountId'] === $accountId) {
                return (int)$leg['amountMinor'];
            }
        }
        return null;
    };
    $leafAmount = $legAmount($legs, (int)$leaf['id']);
    $cashAmount = $legAmount($legs, (int)$cash['id']);
    $t->record('race: combined edit leaves the historical posting unchanged #' . $i,
        count($matching) === 1 && count($legs) === 2
        && $leafAmount !== null && $cashAmount !== null
        && $leafAmount === 1234 && $cashAmount === -1234,
        'journals=' . count($matching) . ' legs=' . count($legs));
}

// Combined edits that depend on the absence of references (deactivation needs a zero
// balance, a group conversion needs no postings) race a posting on the same leaf. The
// requests are only started together, so the interleaving is not proven contested on every
// run; whatever the order, a deactivated or group-converted leaf must hold no posting.
foreach (['deactivate' => ['active' => false], 'group' => ['kind' => 'group']] as $mode => $change) {
    for ($i = 1; $i <= 2; ++$i) {
        $rtarget = $t->check('race: ' . $mode . ' edit target group #' . $i, $user, 'POST', $base . '/accounts',
            ['code' => 'RT' . strtoupper(substr($mode, 0, 1)) . '_' . strtoupper($tag) . '_' . $i,
                'name' => 'Reference target ' . $mode . $i, 'class' => 'expense', 'kind' => 'group'], 201);
        $rleaf = $t->check('race: ' . $mode . ' edit leaf #' . $i, $user, 'POST', $base . '/accounts',
            ['code' => 'RL' . strtoupper(substr($mode, 0, 1)) . '_' . strtoupper($tag) . '_' . $i,
                'name' => 'Reference leaf ' . $mode . $i, 'class' => 'expense'], 201);
        $rcash = $t->check('race: ' . $mode . ' edit counter account #' . $i, $user, 'POST', $base . '/accounts',
            ['code' => 'RK' . strtoupper(substr($mode, 0, 1)) . '_' . strtoupper($tag) . '_' . $i,
                'name' => 'Reference cash ' . $mode . $i, 'class' => 'asset'], 201);
        $rmemo = 'Reference race ' . $mode . ' ' . $tag . ' ' . $i;
        $rpost = ['debitId' => (int)$rleaf['id'], 'creditId' => (int)$rcash['id'], 'amountMinor' => 1234,
            'date' => '2026-11-21', 'memo' => $rmemo, 'externalKey' => 'refrace:' . $mode . ':' . $tag . ':' . $i];
        $redit = $change + ['name' => 'Reference edited ' . $mode . $i, 'parentId' => (int)$rtarget['id']];
        [$rpostResult, $reditResult] = $t->parallel(
            ['user' => $user, 'method' => 'POST', 'path' => $base . '/journals', 'data' => $rpost],
            ['user' => $user, 'method' => 'PUT', 'path' => $base . '/accounts/' . (int)$rleaf['id'], 'data' => $redit]);
        if ($isBusy($reditResult)) {
            $reditResult = $t->request($user, 'PUT', $base . '/accounts/' . (int)$rleaf['id'], $redit);
        }
        // A busy posting stored nothing: when the edit won, the retry must fail because the
        // account is now inactive or a group, never succeed and never be an unrelated error.
        if ($isBusy($rpostResult) && $reditResult['code'] === 200) {
            $rpostResult = $t->request($user, 'POST', $base . '/journals', $rpost);
        }
        $rlist = $t->check('race: read ' . $mode . ' outcome #' . $i, $user, 'GET', $base . '/accounts', null, 200);
        $rstored = null;
        foreach ($rlist['accounts'] as $item) {
            if ((int)$item['id'] === (int)$rleaf['id']) {
                $rstored = $item;
            }
        }
        $rjournals = $t->check('race: read ' . $mode . ' journals #' . $i, $user, 'GET', $base . '/journals', null, 200);
        $posted = count(array_filter($rjournals['journals'] ?? [],
            static fn(array $j): bool => ($j['memo'] ?? null) === $rmemo));
        $changed = $rstored !== null && ($mode === 'deactivate'
            ? ($rstored['active'] ?? true) === false : ($rstored['kind'] ?? 'leaf') === 'group');
        // Either the change won (no posting, balance zero) or the posting won (the edit was
        // rejected and the account is unchanged, still an active postable leaf).
        $consistent = $rstored !== null && ($changed
            ? $posted === 0 && ($rstored['balance_minor'] ?? null) === 0 && $reditResult['code'] === 200
                // The winning combined edit applied every requested field, not only the status or kind.
                && ($rstored['name'] ?? null) === $redit['name']
                && (int)($rstored['parent_id'] ?? 0) === (int)$rtarget['id']
                // The omitted field kept its original value: a group conversion does not
                // deactivate, and a deactivation does not convert the leaf to a group.
                && ($mode === 'group'
                    ? ($rstored['kind'] ?? '') === 'group' && ($rstored['active'] ?? false) === true
                    : ($rstored['active'] ?? true) === false && ($rstored['kind'] ?? '') === 'leaf')
                // The posting was refused for the business reason of this mode, not by a server error.
                && in_array($rpostResult['code'], [404, 422], true)
                && in_array($rpostResult['body']['error'] ?? null,
                    $mode === 'deactivate' ? ['account_not_found', 'account_inactive'] : ['account_not_postable'], true)
            : $posted === 1 && ($rstored['balance_minor'] ?? null) === 1234 && $rpostResult['code'] === 201
                && $reditResult['code'] === 409
                && ($reditResult['body']['error'] ?? null) === ($mode === 'deactivate' ? 'account_has_balance' : 'account_in_use')
                && ($rstored['active'] ?? false) === true && ($rstored['kind'] ?? '') === 'leaf'
                && ($rstored['parent_id'] ?? null) === null
                // A rejected combined edit is atomic: not even the rename persists.
                && ($rstored['name'] ?? null) === 'Reference leaf ' . $mode . $i);
        $t->record('race: ' . $mode . ' combined edit never leaves a posting on the changed account #' . $i,
            $consistent, 'post=' . $rpostResult['code'] . ' edit=' . $reditResult['code'] . ' posted=' . $posted,
            ['post' => $rpostResult, 'edit' => $reditResult]);
    }
}

// Child create with a token: a committed first attempt is replayed from the token record
// before any workspace-lock acquisition, so a retry returns the stored account. Controls:
// a changed payload for the same token is a conflict, and a fresh token creates a new account.
// NOT proven here: a replay while another session holds the workspace lock (needs a second
// database session); this block asserts only the sequential replay outcome.
$tokenGroup = $t->check('race: token child group', $user, 'POST', $base . '/accounts',
    ['code' => 'TG_' . strtoupper($tag), 'name' => 'Token group', 'class' => 'expense', 'kind' => 'group'], 201);
$tokenBody = ['code' => 'TC_' . strtoupper($tag), 'name' => 'Token child', 'class' => 'expense',
    'parentId' => (int)$tokenGroup['id'], 'clientRequestId' => 'child-' . $tag];
$tokenFirst = $t->check('race: child create with a token', $user, 'POST', $base . '/accounts', $tokenBody, 201);
$t->check('race: child token retry returns the stored account', $user, 'POST', $base . '/accounts', $tokenBody, 201,
    static fn(array $v): bool => $v['id'] === $tokenFirst['id'] && ($v['parent_id'] ?? null) === (int)$tokenGroup['id']);
$t->check('race: child token with a changed payload conflicts', $user, 'POST', $base . '/accounts',
    ['name' => 'Token child changed'] + $tokenBody, 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'idempotency_conflict');
$tokenSecond = $t->check('race: child create with a fresh token creates a new account', $user, 'POST', $base . '/accounts',
    ['code' => 'TD_' . strtoupper($tag), 'clientRequestId' => 'child2-' . $tag] + $tokenBody, 201);
$t->record('race: exactly one account per token', $tokenSecond['id'] !== $tokenFirst['id'], 'distinct');

// An activation-only edit reserves the stored parent group in the ordered plan. NOT proven here:
// the interleaving with a concurrent posting; this block asserts the sequential outcomes only.
$reGroup = $t->check('race: reactivation group', $user, 'POST', $base . '/accounts',
    ['code' => 'RG2_' . strtoupper($tag), 'name' => 'Reactivation group', 'class' => 'expense', 'kind' => 'group'], 201);
$reChild = $t->check('race: reactivation child', $user, 'POST', $base . '/accounts',
    ['code' => 'RC2_' . strtoupper($tag), 'name' => 'Reactivation child', 'class' => 'expense',
        'parentId' => (int)$reGroup['id']], 201);
$rePath = $base . '/accounts/' . (int)$reChild['id'];
$t->check('race: deactivate the child', $user, 'PUT', $rePath, ['active' => false], 200,
    static fn(array $v): bool => $v['active'] === false);
$t->check('race: activation-only edit under an active parent succeeds and keeps the parent', $user, 'PUT', $rePath,
    ['active' => true], 200,
    static fn(array $v): bool => $v['active'] === true && $v['parent_id'] === (int)$reGroup['id'] && $v['kind'] === 'leaf');
$t->check('race: deactivate the child again', $user, 'PUT', $rePath, ['active' => false], 200);
$t->check('race: deactivate the parent group', $user, 'PUT', $base . '/accounts/' . (int)$reGroup['id'],
    ['active' => false], 200, static fn(array $v): bool => $v['active'] === false);
$t->check('race: activation-only edit under an inactive parent is rejected', $user, 'PUT', $rePath,
    ['active' => true], 422, static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_parent');
$t->check('race: the rejected activation left the child inactive', $user, 'GET', $base . '/accounts', null, 200,
    static function (array $v) use ($reChild): bool {
        foreach ($v['accounts'] as $x) {
            if ($x['id'] === (int)$reChild['id']) {
                return $x['active'] === false;
            }
        }
        return false;
    });

// PostgreSQL strict isolation: an uncontended hierarchy write must succeed at
// REPEATABLE READ and SERIALIZABLE (the workspace-row no-op UPDATE and the account
// reservations are version-changing writes, so only a real competing writer yields
// SQLSTATE 40001, mapped to retryable account_reference_busy). This process holds the
// only session of this disposable database; the session default is restored afterwards.
// NOT proven here: a deterministic two-session 40001 interleaving.
$conn = $direct ? \OC::$server->get(\OCP\IDBConnection::class) : null;
if ($conn !== null && $conn->getDatabaseProvider() === \OCP\IDBConnection::PLATFORM_POSTGRES) {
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
                $moved['parent_id'] === (int)$pgGroup['id'] && $edited['parent_id'] === null
                && $edited['name'] === 'Isolation edited' && $off['active'] === false,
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
