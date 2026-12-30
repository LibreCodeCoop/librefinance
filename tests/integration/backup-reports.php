<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/lib/base.php';
require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Command\BackupReport;
use OCA\LibreFinance\Service\BackupReportService;
use OCA\LibreFinance\SetupCheck\BackupReports;
use Symfony\Component\Console\Tester\CommandTester;

// Reports of external backup tools: the command that stores them, the administrator's
// warning and who may read them.
$t = new TestHarness();
$a = 'lfmaintestA';
$config = \OC::$server->get(\OCP\IAppConfig::class);
$service = \OC::$server->get(BackupReportService::class);
$check = \OC::$server->get(BackupReports::class);
$keys = ['backup_report_backup', 'backup_report_restore_test'];
$original = array_combine($keys, array_map(static fn(string $k): array => $config->getValueArray('librefinance', $k), $keys));
$paid = $service->paidServices();
foreach ($keys as $k) {
    $config->deleteKey('librefinance', $k);
}
$command = new CommandTester(\OC::$server->get(BackupReport::class));
$report = static function (string $kind, string $result, array $options = []) use ($command): array {
    $code = $command->execute($options + ['kind' => $kind, 'result' => $result, '--tool' => 'synthetic 1.0']);
    return [$code, trim($command->getDisplay())];
};
$states = static fn(): array => array_column($service->status()['kinds'], 'state', 'kind');

$t->check('a user cannot read the reports', $a, 'GET', '/backup-status', null, 403);
$t->check('a user cannot hide paid services', $a, 'PUT', '/backup-status/paid-services', ['visible' => false], 403);
$t->record('nothing reported is a warning', $states() === ['backup' => 'missing', 'restore-test' => 'missing']
    && $check->run()->getSeverity() === 'warning', 'local assertion', $states());
$t->record('a successful backup is stored', $report('backup', 'success')[0] === 0 && $states()['backup'] === 'reported', 'local assertion', []);
$t->record('without a restore test the warning stays', $check->run()->getSeverity() === 'warning', 'local assertion', []);
$t->record('a restore test ends the warning', $report('restore-test', 'success')[0] === 0
    && $check->run()->getSeverity() === 'success', 'local assertion', $states());
$t->record('the success text does not promise anything', !str_contains(strtolower((string)$check->run()->getDescription()), 'protected'),
    'local assertion', []);
$success = $service->status()['kinds'][0]['lastSuccessAt'];
$t->record('a failed backup is an error and keeps the last success', $report('backup', 'failed')[0] === 0
    && $states()['backup'] === 'failed' && $check->run()->getSeverity() === 'error'
    && $service->status()['kinds'][0]['lastSuccessAt'] === $success, 'local assertion', $states());
$t->record('a partial backup is a warning of its own', $report('backup', 'partial')[0] === 0
    && $states()['backup'] === 'partial' && $check->run()->getSeverity() === 'warning', 'local assertion', $states());
[$code, $text] = $report('backup', 'success', ['--at' => (string)(time() - 30 * 86400)]);
$t->record('an older report never replaces a newer one', $code === 1 && $text === 'backup_report_outdated', $text, []);
$config->deleteKey('librefinance', 'backup_report_backup');
$t->record('an old success is a warning', $report('backup', 'success', ['--at' => (string)(time() - 8 * 86400)])[0] === 0
    && $states()['backup'] === 'old' && $check->run()->getSeverity() === 'warning', 'local assertion', $states());
foreach (['/srv/backup/repo', 'sftp:user@host', ''] as $tool) {
    [$code, $text] = $report('backup', 'success', ['--tool' => $tool]);
    $t->record('a path, an address or an empty name is refused', $code === 1 && $text === 'invalid_backup_report_tool', $text, []);
}
$t->record('unknown words and times are refused', $report('snapshot', 'success')[0] === 1 && $report('backup', 'ok')[0] === 1
    && $report('backup', 'success', ['--at' => 'yesterday'])[0] === 1, 'local assertion', []);
$service->showPaidServices(false);
$t->record('links to paid services can be hidden', $service->paidServices() === false
    && \OC::$server->get(BackupReportService::class)->status()['paidServices'] === false, 'local assertion', []);

$service->showPaidServices($paid);
foreach ($original as $k => $value) {
    $value === [] ? $config->deleteKey('librefinance', $k) : $config->setValueArray('librefinance', $k, $value);
}
$t->finish();
