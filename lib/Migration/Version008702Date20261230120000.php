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
 * Optional barcode of catalog items, and the tables of the optional stock module.
 * Additive: existing items keep NULL and no product tracks stock until someone says so.
 */
final class Version008702Date20261230120000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $items = $schema->getTable('lf_items');
        if (!$items->hasColumn('barcode')) {
            $items->addColumn('barcode', 'string', ['notnull' => false, 'length' => 64]);
            // Items without a barcode are NULL, which a unique index does not compare.
            $items->addUniqueIndex(['space_id', 'barcode'], 'lf_item_barcode');
        }
        if (!$schema->hasTable('lfs_settings')) {
            $t = $schema->createTable('lfs_settings');
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            // Nullable as Nextcloud requires for booleans; the service always writes it.
            $t->addColumn('allow_negative', 'boolean', ['notnull' => false, 'default' => false]);
            $t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('updated_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['space_id']);
        }
        if (!$schema->hasTable('lfs_products')) {
            $t = $schema->createTable('lfs_products');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('item_id', 'integer', ['notnull' => true]);
            $t->addColumn('tracked', 'boolean', ['notnull' => false, 'default' => true]);
            $t->addColumn('decimals', 'integer', ['notnull' => true, 'default' => 0]);
            $t->addColumn('minimum', 'bigint', ['notnull' => false]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'item_id'], 'lfs_product_item');
        }
        if (!$schema->hasTable('lfs_movements')) {
            $t = $schema->createTable('lfs_movements');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('item_id', 'integer', ['notnull' => true]);
            $t->addColumn('kind', 'string', ['notnull' => true, 'length' => 12]);
            // Signed thousandths of a unit. The balance is always their sum and is stored nowhere.
            $t->addColumn('quantity', 'bigint', ['notnull' => true]);
            $t->addColumn('moved_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('reason', 'string', ['notnull' => true, 'length' => 24]);
            $t->addColumn('note', 'string', ['notnull' => false, 'length' => 500]);
            $t->addColumn('corrects_id', 'integer', ['notnull' => false]);
            $t->addColumn('request_key', 'string', ['notnull' => true, 'length' => 80]);
            $t->addColumn('payload_hash', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'request_key'], 'lfs_move_request');
            $t->addUniqueIndex(['space_id', 'corrects_id'], 'lfs_move_corrects');
            $t->addIndex(['space_id', 'item_id', 'id'], 'lfs_move_item');
        }
        return $schema;
    }
}
