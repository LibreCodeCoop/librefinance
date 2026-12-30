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

/** Additive table: how the total of an issued document is divided among the values of a dimension. */
final class Version008620Date20261230040000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfi_dim_splits')) {
            $t = $schema->createTable('lfi_dim_splits');
            $t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('invoice_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('definition_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('value_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            // The amounts of one document and dimension always add up to the total of the document.
            $t->addColumn('amount_minor', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id'], 'lfi_dimsplit_pk');
            $t->addUniqueIndex(['invoice_id', 'value_id'], 'lfi_dimsplit_uq');
            $t->addIndex(['space_id', 'definition_id', 'invoice_id'], 'lfi_dimsplit_def_ix');
        }
        return $schema;
    }
}
