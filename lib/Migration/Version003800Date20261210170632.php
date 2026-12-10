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
 * Commercial document cancellation (issue #374). Adds one nullable, bounded
 * `reason` column to lfi_audit so a cancellation can carry its audited reason.
 * Existing audit rows keep NULL; no row is read, rewritten or deleted.
 * Idempotent: a repeated run finds the column and changes nothing.
 */
final class Version003800Date20261210170632 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfi_audit')) {
            return null;
        }
        $table = $schema->getTable('lfi_audit');
        if ($table->hasColumn('reason')) {
            return null;
        }
        $table->addColumn('reason', 'string', ['notnull' => false, 'length' => 500]);
        return $schema;
    }
}
