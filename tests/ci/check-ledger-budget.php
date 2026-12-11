<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Only the disposable Nextcloud matrix may mutate the operational budget.
if (getenv('LF_SYNTHETIC_LEDGER_BUDGET') !== 'yes') {
    throw new RuntimeException('Ledger budget test requires a disposable lab opt-in');
}
require_once dirname(__DIR__) . '/integration/TestHarness.php';
require_once '/var/www/html/lib/base.php';
require_once dirname(__DIR__, 2) . '/lib/Domain/Reports/LedgerQueryBudget.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Domain\Reports\LedgerQueryBudget;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IConfig;

$t = new TestHarness();
$db = \OC::$server->get(IDBConnection::class);
$config = \OC::$server->get(IConfig::class);
$budget = new LedgerQueryBudget($db, \OC::$server->get(ITimeFactory::class), $config);
// A separate worker holds the real admission lock until the parent releases
// it or kills the process. No mocked clock or sleeps establish readiness.
if (in_array($argv[1] ?? '', ['--hold', '--sqlite-writer'], true)) {
    $spaceId = filter_var($argv[2] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($spaceId === false) {
        throw new RuntimeException('Invalid synthetic lock workspace');
    }
    $waitForRelease = static function (): array {
        echo "READY\n";
        fflush(STDOUT);
        if (fgets(STDIN) !== "RELEASE\n") {
            throw new RuntimeException('Synthetic lock worker lost its parent');
        }
        return [];
    };
    if ($argv[1] === '--hold') {
        $budget->run($spaceId, $waitForRelease);
    } else {
        if ($db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
            throw new RuntimeException('SQLite writer requires SQLite');
        }
        // A no-op update still obtains the database-wide writer lock.
        $db->beginTransaction();
        try {
            $q = $db->getQueryBuilder();
            $q->update('lf_ledger_budget')->set('starts', 'starts')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->executeStatement();
            $waitForRelease();
        } finally {
            $db->rollBack();
        }
    }
    // Keep this exact process and database session alive after run() returns.
    // The parent checks another report before allowing the child to exit.
    $db->executeQuery('SELECT 1')->fetchOne();
    echo "RELEASED\n";
    fflush(STDOUT);
    if (fgets(STDIN) !== "EXIT\n") {
        throw new RuntimeException('Synthetic lock worker did not receive exit');
    }
    exit(0);
}
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_reports';
$tag = bin2hex(random_bytes(6));
$space = $t->check('create budget test workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic budget ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$other = $t->check('create independent budget workspace', $b, 'POST', '/spaces',
    ['name' => 'Synthetic other budget ' . $tag, 'kind' => 'personal', 'currency' => 'BRL'], 201);
$id = (int)$space['id'];
$otherId = (int)$other['id'];
$chart = $t->check('read budget test chart', $a, 'GET', '/spaces/' . $id . '/accounts', null, 200);
$otherChart = $t->check('read independent budget test chart', $b, 'GET', '/spaces/' . $otherId . '/accounts', null, 200);
$query = '?accountId=' . (int)$chart['accounts'][0]['id'] . '&from=2026-01-01&through=2026-12-31';
$report = '/spaces/' . $id . '/general-ledger' . $query;
$empty = $t->checkModule('initial report obtains and releases a lock', $a, $app, 'GET', $report, null, 200);
$export = '/spaces/' . $id . '/general-ledger/export' . $query . '&snapshot=' . $empty['snapshot'];
$otherReport = '/spaces/' . $otherId . '/general-ledger?accountId=' . (int)$otherChart['accounts'][0]['id']
    . '&from=2026-01-01&through=2026-12-31';
$controls = '/spaces/' . $id . '/ledger-controls?effectiveOn=2026-12-31';
$third = $t->check('create third budget workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic third budget ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$thirdId = (int)$third['id'];
$thirdChart = $t->check('read third budget test chart', $a, 'GET', '/spaces/' . $thirdId . '/accounts', null, 200);
$thirdReport = '/spaces/' . $thirdId . '/general-ledger?accountId=' . (int)$thirdChart['accounts'][0]['id']
    . '&from=2026-01-01&through=2026-12-31';

// Start independent PHP/database sessions to exercise real contention and
// process death. The child signals only after acquiring both admission locks.
function holdBudget(int $spaceId, string $mode = '--hold'): array {
    $process = proc_open([PHP_BINARY, __FILE__, $mode, (string)$spaceId],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start synthetic lock worker');
    }
    stream_set_timeout($pipes[1], 20);
    if (fgets($pipes[1]) !== "READY\n") {
        proc_terminate($process, 9);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($process);
        throw new RuntimeException('Synthetic lock worker failed to acquire');
    }
    return [$process, $pipes];
}

function stopBudget(array $worker, bool $kill = false, ?callable $whileAlive = null): void {
    [$process, $pipes] = $worker;
    $released = false;
    $exit = -1;
    try {
        if ($kill) {
            proc_terminate($process, 9);
        } else {
            fwrite($pipes[0], "RELEASE\n");
            fflush($pipes[0]);
            if (fgets($pipes[1]) !== "RELEASED\n") {
                throw new RuntimeException('Synthetic lock worker failed to release');
            }
            if ($whileAlive !== null) {
                $whileAlive();
            }
            fwrite($pipes[0], "EXIT\n");
            fflush($pipes[0]);
            $released = true;
        }
    } finally {
        if (!$kill && !$released) {
            proc_terminate($process, 9);
        }
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        $exit = proc_close($process);
    }
    if (!$kill && $exit !== 0) {
        throw new RuntimeException('Synthetic lock worker failed to exit');
    }
}

$workers = [];
try {
    $workers[] = holdBudget($id);
    $workers[] = holdBudget($id);
    $t->checkModule('third browse is denied before aggregates', $a, $app, 'GET', $report, null, 429,
        static fn(array $v): bool => $v['error'] === 'ledger_report_busy');
    $t->checkModule('export shares the browse budget', $a, $app, 'GET', $export, null, 429,
        static fn(array $v): bool => $v['error'] === 'ledger_report_busy');
    $t->checkModule('ledger controls share the admission budget and are denied while slots are held', $a, $app, 'GET',
        $controls, null, 429, static fn(array $v): bool => $v['error'] === 'ledger_report_busy');
    $t->checkModule('outsider denied without budget disclosure', $b, $app, 'GET', $report, null, 404);
    $t->checkModule('another workspace retains its own budget', $b, $app, 'GET', $otherReport, null, 200);
    $workers[] = holdBudget($otherId);
    $workers[] = holdBudget($otherId);
    $t->checkModule('global budget denies a fifth report across workspaces', $a, $app, 'GET', $thirdReport, null, 429);
    stopBudget(array_shift($workers), false, static function () use ($t, $a, $app, $export, $empty): void {
        $t->checkModule('normal release permits export while original session is alive',
            $a, $app, 'GET', $export, null, 200, static fn(array $v): bool => $v === $empty);
    });
    $workers[] = holdBudget($id);
    // No cleanup callback runs when the process is forcibly terminated.
    // The connection or OS file lock must release automatically, not wait
    // for a 15-minute expiry. Retry only while the DB detects disconnect.
    stopBudget(array_pop($workers), true);
    $deadline = microtime(true) + 5;
    do {
        $recovered = $t->requestModule($a, $app, 'GET', $export);
        if ($recovered['code'] !== 429) {
            break;
        }
        usleep(50_000);
    } while (microtime(true) < $deadline);
    $t->record('abandoned lock recovers without lease expiry',
        $recovered['code'] === 200 && $recovered['body'] === $empty, 'HTTP ' . $recovered['code']);
} finally {
    foreach ($workers as $worker) {
        stopBudget($worker);
    }
}
$t->checkModule('all slots released after test', $a, $app, 'GET', $report, null, 200);
$t->checkModule('ledger controls are admitted again after release', $a, $app, 'GET', $controls, null, 200);
// The third workspace has never been admitted: its earlier request was
// rejected by the full global pool. Observe the durable counter from a
// different connection BEFORE killing the worker and again after death.
$countStarts = static function (int $spaceId) use ($db): int {
    $q = $db->getQueryBuilder();
    $q->select($q->createFunction('SUM(starts)'))->from('lf_ledger_budget')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
    return (int)$q->executeQuery()->fetchOne();
};
$before = $countStarts($thirdId);
$worker = holdBudget($thirdId);
try {
    $t->record('admission charged before expensive work begins', $countStarts($thirdId) === $before + 1,
        'counter visible from another connection');
} finally {
    stopBudget($worker, true);
}
$t->record('killed worker cannot roll back its admission', $countStarts($thirdId) === $before + 1,
    'durable start counter');

if ($db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE) {
    // Force a real SQLite write-lock error without waiting for the default
    // busy timeout. Restore the connection setting even if the test fails.
    $oldTimeout = (int)$db->executeQuery('PRAGMA busy_timeout')->fetchOne();
    $worker = holdBudget($thirdId, '--sqlite-writer');
    try {
        $db->executeStatement('PRAGMA busy_timeout = 0');
        $busy = false;
        $ran = false;
        try {
            $budget->run($id, static function () use (&$ran): array {
                $ran = true;
                return [];
            });
        } catch (DomainException $e) {
            $busy = $e->getMessage() === 'ledger_report_busy';
        }
        $t->record('SQLite writer contention is a retryable report rejection',
            $busy && !$ran, 'ledger_report_busy before query');
    } finally {
        try {
            $db->executeStatement('PRAGMA busy_timeout = ' . $oldTimeout);
        } finally {
            stopBudget($worker);
        }
    }
    $t->checkModule('SQLite contention releases report slots', $a, $app, 'GET', $report, null, 200);
}

// Use a frozen clock for the fixed-window boundary without sleeping or
// racing the wall-clock minute. These rows belong only to the lab workspace.
$clock = new class implements ITimeFactory {
    public int $timestamp;
    public function __construct() {
        $this->timestamp = (intdiv(time(), 60) + 60) * 60;
    }
    public function getTime(): int { return $this->timestamp; }
    public function now(): DateTimeImmutable { return new DateTimeImmutable('@' . $this->timestamp); }
    public function getDateTime(string $time = 'now', ?DateTimeZone $timezone = null): DateTime {
        return new DateTime($time, $timezone);
    }
    public function withTimeZone(DateTimeZone $timezone): static { return clone $this; }
    public function getTimeZone(?string $timezone = null): DateTimeZone { return new DateTimeZone($timezone ?? 'UTC'); }
};
$fixed = new LedgerQueryBudget($db, $clock, $config);
try {
    for ($i = 0; $i < 120; ++$i) {
        $fixed->run($otherId, static fn(): array => []);
    }
    $limited = false;
    try {
        $fixed->run($otherId, static fn(): array => []);
    } catch (DomainException $e) {
        $limited = $e->getMessage() === 'ledger_report_busy';
    }
    $t->record('121st start in a fixed minute is rejected even when slots are free', $limited, 'rate budget');
    $clock->timestamp += 60;
    $fixed->run($otherId, static fn(): array => []);
    $t->record('the next minute restores the budget', true, 'window rollover');
} finally {
    $q = $db->getQueryBuilder();
    $q->delete('lf_ledger_budget')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($otherId, IQueryBuilder::PARAM_INT)))
        ->executeStatement();
}
$t->finish();
