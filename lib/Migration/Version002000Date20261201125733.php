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
 * Accounting period definitions only. This step never touches journals,
 * postings or any other historical financial table, and enforces no lock.
 */
final class Version002000Date20261201125733 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_fiscal_years')) {
            $t = $schema->createTable('lf_fiscal_years');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('public_key', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('label', 'string', ['notnull' => true, 'length' => 120]);
            $t->addColumn('starts_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('ends_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 24, 'default' => 'draft']);
            $t->addColumn('revision', 'integer', ['notnull' => true, 'default' => 1]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('updated_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'public_key'], 'lf_fy_sp_key');
            $t->addIndex(['space_id', 'starts_on'], 'lf_fy_sp_start');
        }
        if (!$schema->hasTable('lf_fiscal_periods')) {
            $t = $schema->createTable('lf_fiscal_periods');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('year_id', 'integer', ['notnull' => true]);
            $t->addColumn('public_key', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('label', 'string', ['notnull' => true, 'length' => 120]);
            $t->addColumn('starts_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('ends_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('revision', 'integer', ['notnull' => true, 'default' => 1]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('updated_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'public_key'], 'lf_fp_sp_key');
            $t->addIndex(['space_id', 'starts_on'], 'lf_fp_sp_start');
            $t->addIndex(['year_id', 'starts_on'], 'lf_fp_year_start');
        }
        return $schema;
    }
}
