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
 * Printed payment receipts (docs/RECEIPTS.md): how each workspace prints them, and one row per
 * print, so a second print says it is a copy. Neither table is a financial record.
 */
final class Version008920Date20261230030000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $changed = false;
        if (!$schema->hasTable('lf_receipt_layouts')) {
            $t = $schema->createTable('lf_receipt_layouts');
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            // 58 or 80 millimetres
            $t->addColumn('paper_mm', 'integer', ['notnull' => true, 'default' => 80]);
            $t->addColumn('show_logo', 'integer', ['notnull' => true, 'default' => 1]);
            // hidden or short: the whole customer document is never printed
            $t->addColumn('customer_document', 'string', ['notnull' => true, 'length' => 8, 'default' => 'hidden']);
            $t->addColumn('footer', 'string', ['notnull' => false, 'length' => 200]);
            $t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('updated_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['space_id']);
            $changed = true;
        }
        if (!$schema->hasTable('lf_receipt_prints')) {
            $t = $schema->createTable('lf_receipt_prints');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('journal_id', 'integer', ['notnull' => true]);
            // 1 is the original, 2 onwards are copies.
            $t->addColumn('print_no', 'integer', ['notnull' => true]);
            $t->addColumn('printed_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('printed_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['journal_id', 'print_no'], 'lf_rprint_no');
            $t->addIndex(['space_id', 'journal_id'], 'lf_rprint_scope');
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
