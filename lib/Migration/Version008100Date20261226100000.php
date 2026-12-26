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
 * Attributed customer: the customer contact a bill's cost, a sales invoice's revenue or a movement
 * belongs to when it is not the document's own contact (a hosting bill demanded by one customer).
 * A document line may name another one (null inherits the document's), and a supplier may carry the
 * default for its new bills. Additive and nullable: no existing row is read or rewritten here.
 */
final class Version008100Date20261226100000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $changed = false;
        if ($schema->hasTable('lfi_invoices')) {
            $table = $schema->getTable('lfi_invoices');
            if (!$table->hasColumn('attributed_contact_id')) {
                $table->addColumn('attributed_contact_id', 'integer', ['notnull' => false]);
                $changed = true;
            }
            if (!$table->hasIndex('lfi_invoice_attr')) {
                $table->addIndex(['space_id', 'attributed_contact_id'], 'lfi_invoice_attr');
                $changed = true;
            }
        }
        if ($schema->hasTable('lfi_invoice_lines')) {
            $table = $schema->getTable('lfi_invoice_lines');
            if (!$table->hasColumn('attributed_contact_id')) {
                $table->addColumn('attributed_contact_id', 'integer', ['notnull' => false]);
                $changed = true;
            }
            if (!$table->hasIndex('lfi_line_attr')) {
                $table->addIndex(['space_id', 'attributed_contact_id'], 'lfi_line_attr');
                $changed = true;
            }
        }
        if ($schema->hasTable('lf_journals')) {
            $table = $schema->getTable('lf_journals');
            if (!$table->hasColumn('attributed_contact_id')) {
                $table->addColumn('attributed_contact_id', 'integer', ['notnull' => false]);
                $changed = true;
            }
            if (!$table->hasIndex('lf_j_sp_attr')) {
                $table->addIndex(['space_id', 'attributed_contact_id'], 'lf_j_sp_attr');
                $changed = true;
            }
        }
        if ($schema->hasTable('lf_contacts')) {
            $table = $schema->getTable('lf_contacts');
            if (!$table->hasColumn('default_attributed_contact_id')) {
                $table->addColumn('default_attributed_contact_id', 'integer', ['notnull' => false]);
                $changed = true;
            }
        }
        return $changed ? $schema : null;
    }
}
