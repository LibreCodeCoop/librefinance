<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Migration;

use Closure;
use OCA\LibreFinance\BackgroundJob\BankSynchronizationJob;
use OCP\BackgroundJob\IJobList;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Opt-in scheduled bank statement catch-up (issue #372). Adds only the
 * auto_sync flag (default 0 = disabled) and a scan index to lfb_connections;
 * no existing row is read, rewritten or backfilled, so every existing
 * connection stays disabled. The timed job is registered here on upgrade
 * (IJobList::add ignores a registered job). Clean installs skip
 * postSchemaChange(), so opting a connection in registers it as well.
 */
final class Version004100Date20261211044831 extends SimpleMigrationStep {
    public function __construct(private IJobList $jobs) {}

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfb_connections')) {
            return null;
        }
        $table = $schema->getTable('lfb_connections');
        $changed = false;
        if (!$table->hasColumn('auto_sync')) {
            $table->addColumn('auto_sync', 'smallint', ['notnull' => true, 'default' => 0]);
            $changed = true;
        }
        if (!$table->hasIndex('lfbc_auto_scan')) {
            $table->addIndex(['auto_sync', 'status', 'id'], 'lfbc_auto_scan');
            $changed = true;
        }
        return $changed ? $schema : null;
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $this->jobs->add(BankSynchronizationJob::class);
    }
}
