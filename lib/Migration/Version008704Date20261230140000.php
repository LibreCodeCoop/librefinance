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

/** Accounts of the stock value and the value of each movement. Additive. */
final class Version008704Date20261230140000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfs_value_settings')) {
            $t = $schema->createTable('lfs_value_settings');
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            foreach (['inventory_id', 'purchases_id', 'cost_id', 'adjustments_id', 'opening_id'] as $column) {
                $t->addColumn($column, 'integer', ['notnull' => true]);
            }
            $t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('updated_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['space_id']);
        }
        if (!$schema->hasTable('lfs_values')) {
            $t = $schema->createTable('lfs_values');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('item_id', 'integer', ['notnull' => true]);
            // NULL when a person set the value of the units on hand, which moves no units.
            $t->addColumn('movement_id', 'integer', ['notnull' => false]);
            $t->addColumn('valued_on', 'string', ['notnull' => true, 'length' => 10]);
            // Minor units of the book currency: what the stock gained, the part of it that went to the cost of goods
            // sold (signed the same way) and the sale typed with it. The stock value is always the sum of value_minor.
            $t->addColumn('value_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('cost_minor', 'bigint', ['notnull' => true, 'default' => 0]);
            $t->addColumn('sale_minor', 'bigint', ['notnull' => false]);
            $t->addColumn('counterpart', 'string', ['notnull' => true, 'length' => 12]);
            $t->addColumn('note', 'string', ['notnull' => false, 'length' => 500]);
            // NULL when there was no amount to post.
            $t->addColumn('journal_id', 'integer', ['notnull' => false]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['movement_id'], 'lfs_value_move');
            $t->addIndex(['space_id', 'item_id', 'id'], 'lfs_value_item');
        }
        return $schema;
    }
}
