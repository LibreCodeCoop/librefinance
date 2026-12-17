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
 * Additive document classification (docs/SCHEMA.md): an optional category of
 * the workspace on an invoice or bill. Income categories classify sales
 * invoices and expense categories classify bills. It is a classification
 * only: it never changes an amount, a status, an obligation or a journal. No
 * existing row is read, rewritten or backfilled and no prior migration is
 * modified.
 */
final class Version005500Date20261217100000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('lfi_invoices')) {
            $table = $schema->getTable('lfi_invoices');
            if (!$table->hasColumn('category_id')) {
                $table->addColumn('category_id', 'integer', ['notnull' => false]);
            }
            if (!$table->hasIndex('lfi_invoice_cat')) {
                $table->addIndex(['space_id', 'category_id'], 'lfi_invoice_cat');
            }
        }
        return $schema;
    }
}
