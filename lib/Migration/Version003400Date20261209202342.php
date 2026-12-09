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
 * Additive historical-status evidence for purchase bills applied by the
 * neutral importer (docs/SCHEMA.md). One row per imported bill keeps the
 * ORIGINAL source status and exact source amounts next to the native bill. It
 * is evidence only: it never records a payment, a settlement or a journal.
 * No existing row is read, rewritten or backfilled.
 */
final class Version003400Date20261209202342 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfi_bill_origins')) {
            $t = $schema->createTable('lfi_bill_origins');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('invoice_id', 'integer', ['notnull' => true]);
            $t->addColumn('obligation_id', 'integer', ['notnull' => false]);
            $t->addColumn('source_status', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('source_reference', 'string', ['notnull' => false, 'length' => 80]);
            $t->addColumn('source_total_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('source_paid_minor', 'bigint', ['notnull' => true, 'default' => 0]);
            $t->addColumn('outstanding_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'invoice_id'], 'lfibo_sp_inv');
        }
        return $schema;
    }
}
