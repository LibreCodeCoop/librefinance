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
 * Verified source-instance bindings (issue #368). lfm_records stores system and
 * company but no instance, so legacy mappings stay instance-unverified. This
 * step only adds the separate lfm_source_bindings table: one row per
 * (workspace, source system, source company) naming the confirmed instance.
 * lfm_records, its keys and its identifiers are untouched, no row is read,
 * backfilled, rewritten or deleted, and no binding is ever inferred.
 */
final class Version003700Date20261210132823 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('lfm_source_bindings')) {
            return null;
        }
        $table = $schema->createTable('lfm_source_bindings');
        $table->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
        $table->addColumn('space_id', 'integer', ['notnull' => true]);
        $table->addColumn('source_system', 'string', ['notnull' => true, 'length' => 24]);
        $table->addColumn('source_company_id', 'string', ['notnull' => true, 'length' => 64]);
        $table->addColumn('instance_id', 'string', ['notnull' => true, 'length' => 128]);
        $table->addColumn('evidence_digest', 'string', ['notnull' => true, 'length' => 64]);
        $table->addColumn('revision', 'integer', ['notnull' => true, 'default' => 1]);
        $table->addColumn('confirmed_by', 'string', ['notnull' => true, 'length' => 64]);
        $table->addColumn('confirmed_at', 'integer', ['notnull' => true]);
        $table->addColumn('updated_at', 'integer', ['notnull' => true]);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['space_id', 'source_system', 'source_company_id'], 'lfm_source_binding');
        return $schema;
    }
}
