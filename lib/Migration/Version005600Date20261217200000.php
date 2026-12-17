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
 * Additive archived history (docs/SCHEMA.md): the instant at which an
 * imported bill or sales invoice was deleted in the source system. Such a
 * document is archived read-only history: it was never issued here and has no
 * obligation, allocation, journal or bank effect. No existing row is read,
 * rewritten or backfilled and no prior migration is modified.
 */
final class Version005600Date20261217200000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('lfi_bill_origins')) {
            $table = $schema->getTable('lfi_bill_origins');
            if (!$table->hasColumn('source_deleted_at')) {
                $table->addColumn('source_deleted_at', 'string', ['notnull' => false, 'length' => 20]);
            }
        }
        return $schema;
    }
}
