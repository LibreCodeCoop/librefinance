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
 * Drops the transitional native attributed customer (Version008100Date20261226100000): the customer a
 * document, a document line or a movement belongs to, and a supplier's default one, now live in the
 * module fields of the module that needs them (docs/MODULES.md, "Module fields"). Each index goes before
 * its column, and only what exists is dropped, so a database that never had them is left as it is.
 */
final class Version008400Date20261229180000 extends SimpleMigrationStep {
    /** table => [column, its index or null] */
    private const DROPPED = [
        'lfi_invoices' => ['attributed_contact_id', 'lfi_invoice_attr'],
        'lfi_invoice_lines' => ['attributed_contact_id', 'lfi_line_attr'],
        'lf_journals' => ['attributed_contact_id', 'lf_j_sp_attr'],
        'lf_contacts' => ['default_attributed_contact_id', null],
    ];

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $changed = false;
        foreach (self::DROPPED as $tableName => [$column, $index]) {
            if (!$schema->hasTable($tableName)) {
                continue;
            }
            $table = $schema->getTable($tableName);
            if ($index !== null && $table->hasIndex($index)) {
                $table->dropIndex($index);
                $changed = true;
            }
            if (!$table->hasColumn($column)) {
                continue;
            }
            // Any other index still naming the column (none is created by this app) goes with it.
            foreach ($table->getIndexes() as $other) {
                if (!$other->isPrimary() && in_array($column, array_map('strtolower', $other->getColumns()), true)) {
                    $table->dropIndex($other->getName());
                }
            }
            $table->dropColumn($column);
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
