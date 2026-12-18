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
 * Additive read-only history of source bank reconciliation closings (statement checkpoints) per
 * account (docs/SCHEMA.md): the covered period, the closing balance and whether the source marked it
 * reconciled. Imported only; nothing is posted, matched, rewritten or backfilled. A closing deleted at
 * the source keeps source_deleted_at (archived history). No foreign key or cascade.
 */
final class Version005700Date20261218030000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfb_statement_closings')) {
            $t = $schema->createTable('lfb_statement_closings');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('account_id', 'integer', ['notnull' => true]);
            $t->addColumn('origin_key', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('period_from', 'string', ['notnull' => false, 'length' => 10]);
            $t->addColumn('period_through', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('closing_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('currency', 'string', ['notnull' => true, 'length' => 3]);
            $t->addColumn('reconciled', 'smallint', ['notnull' => true, 'default' => 0]);
            $t->addColumn('source_deleted_at', 'string', ['notnull' => false, 'length' => 20]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'origin_key'], 'lfbstc_origin');
            $t->addIndex(['space_id', 'account_id', 'period_through'], 'lfbstc_account');
        }
        return $schema;
    }
}
