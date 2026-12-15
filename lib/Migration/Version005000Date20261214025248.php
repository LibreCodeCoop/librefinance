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
 * Additive original-document evidence for imported bills and sales invoices
 * (issue #435). lfi_bill_origins keeps the original document number, notes and
 * verified order reference next to the native document. Every column is
 * nullable and each is guarded, so the step is safe to re-run. No existing row
 * is read, rewritten or backfilled: legacy rows read as null.
 */
final class Version005000Date20261214025248 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfi_bill_origins')) {
            return null;
        }
        $t = $schema->getTable('lfi_bill_origins');
        $changed = false;
        if (!$t->hasColumn('source_number')) {
            $t->addColumn('source_number', 'string', ['notnull' => false, 'length' => 80]);
            $changed = true;
        }
        if (!$t->hasColumn('source_notes')) {
            $t->addColumn('source_notes', 'text', ['notnull' => false]);
            $changed = true;
        }
        if (!$t->hasColumn('source_order_reference')) {
            $t->addColumn('source_order_reference', 'string', ['notnull' => false, 'length' => 80]);
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
