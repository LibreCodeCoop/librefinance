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

$t = new TestHarness();
$db = \OC::$server->get(IDBConnection::class);
$budget = new LedgerQueryBudget($db, \OC::$server->get(ITimeFactory::class));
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
$empty = $t->checkModule('initial report obtains and releases a lease', $a, $app, 'GET', $report, null, 200);
$export = '/spaces/' . $id . '/general-ledger/export' . $query . '&snapshot=' . $empty['snapshot'];
$otherReport = '/spaces/' . $otherId . '/general-ledger?accountId=' . (int)$otherChart['accounts'][0]['id']
    . '&from=2026-01-01&through=2026-12-31';
$leases = [];
try {
    // Two separate occupied slots simulate in-flight operations from other
    // requests. HTTP accesses the same persistent state in another worker.
    $leases[] = $budget->acquire($id);
    $leases[] = $budget->acquire($id);
    $t->record('two distinct slots occupied', $leases[0]['slot'] !== $leases[1]['slot'], 'distinct slot keys');
    $t->checkModule('third browse is denied before aggregates', $a, $app, 'GET', $report, null, 429,
        static fn(array $v): bool => $v['error'] === 'ledger_report_busy');
    $t->checkModule('export shares the browse budget', $a, $app, 'GET', $export, null, 429,
        static fn(array $v): bool => $v['error'] === 'ledger_report_busy');
    $t->checkModule('outsider denied without budget disclosure', $b, $app, 'GET', $report, null, 404);
    $t->checkModule('another workspace retains its own budget', $b, $app, 'GET', $otherReport, null, 200);
    $old = array_shift($leases);
    $budget->release($id, $old);
    $t->checkModule('released slot permits same snapshot export', $a, $app, 'GET', $export, null, 200,
        static fn(array $v): bool => $v === $empty);
    $replacement = $budget->acquire($id);
    $leases[] = $replacement;
    $budget->release($id, $old);
    $t->checkModule('old token cannot release replacement lease', $a, $app, 'GET', $report, null, 429);
    // Simulate the expiry of exactly this synthetic lease; never alter other
    // workspaces. The old token must not free a recovered lease.
    $q = $db->getQueryBuilder();
    $q->update('lf_ledger_budget')->set('lease_until', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT))
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->eq('slot', $q->createNamedParameter($replacement['slot'], IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->eq('token', $q->createNamedParameter($replacement['token'])))
        ->executeStatement();
    $recovered = $budget->acquire($id);
    $leases[] = $recovered;
    $t->record('expired lease replaced with new token', $recovered['slot'] === $replacement['slot']
        && $recovered['token'] !== $replacement['token'], 'same slot, new token');
    $budget->release($id, $replacement);
    $t->checkModule('expired token cannot release recovered lease', $a, $app, 'GET', $report, null, 429);
} finally {
    foreach ($leases as $lease) {
        $budget->release($id, $lease);
    }
}
$t->checkModule('all slots released after test', $a, $app, 'GET', $report, null, 200);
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
$fixed = new LedgerQueryBudget($db, $clock);
try {
    for ($i = 0; $i < 120; ++$i) {
        $lease = $fixed->acquire($otherId);
        $fixed->release($otherId, $lease);
    }
    $limited = false;
    try {
        $lease = $fixed->acquire($otherId);
        $fixed->release($otherId, $lease);
    } catch (DomainException $e) {
        $limited = $e->getMessage() === 'ledger_report_busy';
    }
    $t->record('121st start in a fixed minute is rejected even when slots are free', $limited, 'rate budget');
    $clock->timestamp += 60;
    $lease = $fixed->acquire($otherId);
    $fixed->release($otherId, $lease);
    $t->record('the next minute restores the budget', true, 'window rollover');
} finally {
    $q = $db->getQueryBuilder();
    $q->delete('lf_ledger_budget')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($otherId, IQueryBuilder::PARAM_INT)))
        ->executeStatement();
}
$t->finish();
