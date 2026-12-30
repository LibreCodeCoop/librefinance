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

/** Payment terms, holidays, installments and late charges (issue #632). Additive: no existing row is read or rewritten. */
final class Version008530Date20261230300000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfi_terms')) {
            $table = $schema->createTable('lfi_terms');
            $table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('name', 'string', ['length' => 80, 'notnull' => true]);
            $table->addColumn('definition', 'text', ['notnull' => true]);
            $table->addColumn('active', 'boolean', ['notnull' => false]);
            $table->addColumn('version', 'integer', ['notnull' => true]);
            $table->addColumn('updated_by', 'string', ['length' => 64, 'notnull' => true]);
            $table->addColumn('updated_at', 'bigint', ['notnull' => true]);
            $table->addColumn('created_at', 'bigint', ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['space_id', 'name'], 'lfi_term_name');
        }
        if (!$schema->hasTable('lfi_holidays')) {
            $table = $schema->createTable('lfi_holidays');
            $table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('on_date', 'string', ['length' => 10, 'notnull' => true]);
            $table->addColumn('name', 'string', ['length' => 120, 'notnull' => false]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['space_id', 'on_date'], 'lfi_holiday_day');
        }
        if (!$schema->hasTable('lfi_invoice_terms')) {
            $table = $schema->createTable('lfi_invoice_terms');
            $table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('invoice_id', 'bigint', ['notnull' => true]);
            $table->addColumn('term_id', 'bigint', ['notnull' => true]);
            $table->addColumn('name', 'string', ['length' => 80, 'notnull' => true]);
            $table->addColumn('definition', 'text', ['notnull' => true]);
            $table->addColumn('created_by', 'string', ['length' => 64, 'notnull' => true]);
            $table->addColumn('created_at', 'bigint', ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['space_id', 'invoice_id'], 'lfi_invterm_inv');
        }
        if (!$schema->hasTable('lfi_installments')) {
            $table = $schema->createTable('lfi_installments');
            $table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('invoice_id', 'bigint', ['notnull' => true]);
            $table->addColumn('position', 'integer', ['notnull' => true]);
            $table->addColumn('due_on', 'string', ['length' => 10, 'notnull' => true]);
            $table->addColumn('amount_minor', 'bigint', ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['space_id', 'invoice_id', 'position'], 'lfi_instal_pos');
        }
        if (!$schema->hasTable('lfi_late_charges')) {
            $table = $schema->createTable('lfi_late_charges');
            $table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('invoice_id', 'bigint', ['notnull' => true]);
            $table->addColumn('position', 'integer', ['notnull' => true]);
            $table->addColumn('action', 'string', ['length' => 8, 'notnull' => true]);
            $table->addColumn('through_on', 'string', ['length' => 10, 'notnull' => true]);
            $table->addColumn('fine_minor', 'bigint', ['notnull' => true]);
            $table->addColumn('interest_minor', 'bigint', ['notnull' => true]);
            $table->addColumn('reason', 'string', ['length' => 500, 'notnull' => false]);
            $table->addColumn('obligation_id', 'bigint', ['notnull' => false]);
            $table->addColumn('created_by', 'string', ['length' => 64, 'notnull' => true]);
            $table->addColumn('created_at', 'bigint', ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['space_id', 'invoice_id', 'position'], 'lfi_late_pos');
        }
        return $schema;
    }
}
