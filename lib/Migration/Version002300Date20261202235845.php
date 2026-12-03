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
 * Additive financial dimension definitions and values. Distinct from
 * lf_categories and lf_accounts; no existing table is altered and no
 * allocation/posting column is introduced. Values are never deleted by the
 * application: archiving keeps them resolvable for referenced facts.
 */
final class Version002300Date20261202235845 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_dim_defs')) {
            $table = $schema->createTable('lf_dim_defs');
            $table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $table->addColumn('code', 'string', ['notnull' => true, 'length' => 64]);
            $table->addColumn('code_key', 'string', ['notnull' => true, 'length' => 64]);
            $table->addColumn('label', 'string', ['notnull' => true, 'length' => 200]);
            $table->addColumn('status', 'string', ['notnull' => true, 'length' => 16, 'default' => 'active']);
            $table->addColumn('revision', 'integer', ['notnull' => true, 'default' => 1]);
            $table->addColumn('created_at', 'bigint', ['notnull' => true, 'default' => 0]);
            $table->addColumn('updated_at', 'bigint', ['notnull' => true, 'default' => 0]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['space_id', 'code_key'], 'lf_dimdef_code_uq');
            // Keyset page of definitions inside one workspace: seek by (space_id, id), stop after one page.
            $table->addIndex(['space_id', 'id'], 'lf_dimdef_scope_idx');
        }
        if (!$schema->hasTable('lf_dim_values')) {
            $table = $schema->createTable('lf_dim_values');
            $table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $table->addColumn('definition_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $table->addColumn('parent_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
            $table->addColumn('code', 'string', ['notnull' => true, 'length' => 64]);
            $table->addColumn('code_key', 'string', ['notnull' => true, 'length' => 64]);
            $table->addColumn('label', 'string', ['notnull' => true, 'length' => 200]);
            $table->addColumn('status', 'string', ['notnull' => true, 'length' => 16, 'default' => 'active']);
            $table->addColumn('revision', 'integer', ['notnull' => true, 'default' => 1]);
            $table->addColumn('effective_from', 'string', ['notnull' => false, 'length' => 10]);
            $table->addColumn('effective_to', 'string', ['notnull' => false, 'length' => 10]);
            $table->addColumn('created_at', 'bigint', ['notnull' => true, 'default' => 0]);
            $table->addColumn('updated_at', 'bigint', ['notnull' => true, 'default' => 0]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['space_id', 'definition_id', 'code_key'], 'lf_dimval_code_uq');
            $table->addIndex(['space_id', 'definition_id', 'id'], 'lf_dimval_scope_idx');
            $table->addIndex(['space_id', 'parent_id'], 'lf_dimval_parent_idx');
        }
        return $schema;
    }
}
