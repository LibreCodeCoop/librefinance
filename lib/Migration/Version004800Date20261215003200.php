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
 * Explicit source-instance provenance of origin mappings. lfm_records stores
 * system and source company but no instance, and timestamps cannot prove one.
 * This additive step only adds a NULLABLE source_instance_id column. Every
 * existing row keeps NULL, which means "instance unverified": no row is read,
 * backfilled, rewritten or deleted and no instance is ever inferred from a
 * current binding, a timestamp or an amount. Only a staged write performed
 * under a verified binding records the verified instance.
 *
 * It also adds the persisted, resumable tax-revision overlap sweep of staged
 * captures (key version 3): a sortable per-row period start (native_order,
 * with an explicit sentinel for malformed periods), a computed conflict marker
 * and a keyset index, plus the run cursor. Existing rows and runs keep NULL/0
 * and stay unusable for mapping; they must be recaptured.
 */
final class Version004800Date20261215003200 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $changed = false;
        if ($schema->hasTable('lfm_records')) {
            $table = $schema->getTable('lfm_records');
            if (!$table->hasColumn('source_instance_id')) {
                $table->addColumn('source_instance_id', 'string', ['notnull' => false, 'length' => 128, 'default' => null]);
                $changed = true;
            }
        }
        if ($schema->hasTable('lfm_stage_rows')) {
            $rows = $schema->getTable('lfm_stage_rows');
            if (!$rows->hasColumn('native_order')) {
                $rows->addColumn('native_order', 'string', ['notnull' => false, 'length' => 10]);
                $rows->addColumn('native_conflict', 'smallint', ['notnull' => false]);
                $rows->addIndex(['run_id', 'resource', 'native_key', 'native_order', 'ordinal'], 'lfm_stage_tax_sweep');
                $changed = true;
            }
        }
        if ($schema->hasTable('lfm_stage_runs')) {
            $runs = $schema->getTable('lfm_stage_runs');
            if (!$runs->hasColumn('scan_steps')) {
                // '0' sorts before any 64-hex key and any date: "before the first row".
                $runs->addColumn('scan_key', 'string', ['notnull' => true, 'length' => 64, 'default' => '0']);
                $runs->addColumn('scan_order', 'string', ['notnull' => true, 'length' => 10, 'default' => '0']);
                $runs->addColumn('scan_ordinal', 'bigint', ['notnull' => true, 'default' => 0]);
                $runs->addColumn('scan_max_end', 'string', ['notnull' => true, 'length' => 10, 'default' => '0']);
                $runs->addColumn('scan_rep', 'bigint', ['notnull' => true, 'default' => 0]);
                $runs->addColumn('scan_bad', 'smallint', ['notnull' => true, 'default' => 0]);
                $runs->addColumn('scan_steps', 'bigint', ['notnull' => true, 'default' => 0]);
                $changed = true;
            }
        }
        if ($schema->hasTable('lfm_stage_refs')) {
            $refs = $schema->getTable('lfm_stage_refs');
            if (!$refs->hasIndex('lfm_stage_ref_child')) {
                // Ordered, type-agnostic child paging: no sort beyond the index order.
                $refs->addIndex(['run_id', 'target_key', 'source_resource', 'from_ordinal'], 'lfm_stage_ref_child');
                $changed = true;
            }
        }
        return $changed ? $schema : null;
    }
}
