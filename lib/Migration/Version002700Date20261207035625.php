<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Additive accounting period closure (docs/SCHEMA.md). Existing periods become
 * status 'open' through the column default; no journal, posting, period or
 * year row is read, rewritten or backfilled. The append-only
 * lf_fiscal_period_events table records every close and reopen.
 */
final class Version002700Date20261207035625 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('lf_fiscal_periods')) {
            $table = $schema->getTable('lf_fiscal_periods');
            $columns = [
                'status' => ['string', ['notnull' => true, 'length' => 16, 'default' => 'open']],
                'closed_at' => ['integer', ['notnull' => false]],
                'closed_by' => ['string', ['notnull' => false, 'length' => 64]],
                'close_reason' => ['string', ['notnull' => false, 'length' => 255]],
                'close_revision' => ['integer', ['notnull' => false]],
                'cutoff' => ['string', ['notnull' => false, 'length' => 10]],
            ];
            foreach ($columns as $name => [$type, $columnOptions]) {
                if (!$table->hasColumn($name)) {
                    $table->addColumn($name, $type, $columnOptions);
                }
            }
        }
        if (!$schema->hasTable('lf_fiscal_period_events')) {
            $t = $schema->createTable('lf_fiscal_period_events');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('period_id', 'integer', ['notnull' => true]);
            $t->addColumn('action', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('actor_uid', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('reason', 'string', ['notnull' => true, 'length' => 255]);
            $t->addColumn('revision', 'integer', ['notnull' => true]);
            $t->addColumn('cutoff', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('audit_id', 'integer', ['notnull' => false]);
            $t->addColumn('occurred_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['space_id', 'period_id', 'id'], 'lf_fpe_sp_period');
        }
        return $schema;
    }
}
