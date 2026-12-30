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

/** Price lists and the discount limit of each role (issue #633). Additive: no existing row is read or rewritten. */
final class Version008550Date20261230500000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfi_price_lists')) {
            $table = $schema->createTable('lfi_price_lists');
            $table->addColumn('id', 'bigint', ['notnull' => true, 'autoincrement' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('name', 'string', ['notnull' => true, 'length' => 120]);
            $table->addColumn('scope', 'string', ['notnull' => true, 'length' => 10]);
            $table->addColumn('status', 'string', ['notnull' => true, 'length' => 6]);
            $table->addColumn('currency', 'string', ['notnull' => true, 'length' => 3]);
            $table->addColumn('valid_from', 'string', ['notnull' => false, 'length' => 10]);
            $table->addColumn('valid_through', 'string', ['notnull' => false, 'length' => 10]);
            $table->addColumn('revision', 'integer', ['notnull' => true]);
            $table->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $table->addColumn('created_at', 'bigint', ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addIndex(['space_id', 'status'], 'lfi_pricel_status');
        }
        if (!$schema->hasTable('lfi_price_rules')) {
            $table = $schema->createTable('lfi_price_rules');
            $table->addColumn('id', 'bigint', ['notnull' => true, 'autoincrement' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('list_id', 'bigint', ['notnull' => true]);
            $table->addColumn('item_id', 'bigint', ['notnull' => true]);
            $table->addColumn('min_quantity', 'bigint', ['notnull' => true]);
            $table->addColumn('mode', 'string', ['notnull' => true, 'length' => 8]);
            $table->addColumn('value', 'bigint', ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['space_id', 'list_id', 'item_id', 'min_quantity'], 'lfi_pricer_key');
            $table->addIndex(['space_id', 'item_id'], 'lfi_pricer_item');
        }
        if (!$schema->hasTable('lfi_price_customers')) {
            $table = $schema->createTable('lfi_price_customers');
            $table->addColumn('id', 'bigint', ['notnull' => true, 'autoincrement' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('list_id', 'bigint', ['notnull' => true]);
            $table->addColumn('contact_id', 'bigint', ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addIndex(['space_id', 'contact_id'], 'lfi_pricec_contact');
            $table->addIndex(['space_id', 'list_id'], 'lfi_pricec_list');
        }
        if (!$schema->hasTable('lfi_discount_limits')) {
            $table = $schema->createTable('lfi_discount_limits');
            $table->addColumn('id', 'bigint', ['notnull' => true, 'autoincrement' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('role', 'string', ['notnull' => true, 'length' => 16]);
            $table->addColumn('max_bps', 'integer', ['notnull' => true]);
            $table->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
            $table->addColumn('updated_at', 'bigint', ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['space_id', 'role'], 'lfi_discl_role');
        }
        return $schema;
    }
}
