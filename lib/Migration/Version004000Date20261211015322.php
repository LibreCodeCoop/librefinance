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
 * Idempotent invoice/bill payment allocation (issue #378). Additive only:
 * nullable operation_key and request_hash on lfi_allocations plus a
 * workspace-scoped unique index. Historical allocations keep NULL in both
 * columns (NULLs never collide in a unique index) and are never rewritten.
 */
final class Version004000Date20261211015322 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfi_allocations')) {
            return null;
        }
        $table = $schema->getTable('lfi_allocations');
        $changed = false;
        if (!$table->hasColumn('operation_key')) {
            $table->addColumn('operation_key', 'string', ['notnull' => false, 'length' => 64]);
            $changed = true;
        }
        if (!$table->hasColumn('request_hash')) {
            $table->addColumn('request_hash', 'string', ['notnull' => false, 'length' => 64]);
            $changed = true;
        }
        if (!$table->hasIndex('lfi_alloc_opkey')) {
            $table->addUniqueIndex(['space_id', 'operation_key'], 'lfi_alloc_opkey');
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
