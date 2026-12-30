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

/** Stock counts and what was counted in each. Additive. */
final class Version008703Date20261230130000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfs_counts')) {
            $t = $schema->createTable('lfs_counts');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('name', 'string', ['notnull' => true, 'length' => 120]);
            // Nullable as Nextcloud requires for booleans; the service always writes them.
            $t->addColumn('whole', 'boolean', ['notnull' => false, 'default' => false]);
            $t->addColumn('blind', 'boolean', ['notnull' => false, 'default' => false]);
            $t->addColumn('twice', 'boolean', ['notnull' => false, 'default' => false]);
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 12]);
            $t->addColumn('round', 'integer', ['notnull' => true, 'default' => 1]);
            $t->addColumn('reason', 'string', ['notnull' => false, 'length' => 300]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->addColumn('closed_by', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('closed_at', 'integer', ['notnull' => false]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['space_id', 'id'], 'lfs_count_space');
        }
        if (!$schema->hasTable('lfs_count_lines')) {
            $t = $schema->createTable('lfs_count_lines');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('count_id', 'integer', ['notnull' => true]);
            $t->addColumn('item_id', 'integer', ['notnull' => true]);
            $t->addColumn('round', 'integer', ['notnull' => true]);
            // Thousandths of a unit: what was counted, and the balance at that same moment.
            $t->addColumn('counted', 'bigint', ['notnull' => true]);
            $t->addColumn('expected', 'bigint', ['notnull' => true]);
            $t->addColumn('last_movement_id', 'integer', ['notnull' => true, 'default' => 0]);
            $t->addColumn('counted_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('counted_at', 'integer', ['notnull' => true]);
            $t->addColumn('movement_id', 'integer', ['notnull' => false]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['count_id', 'item_id', 'round'], 'lfs_line_item');
        }
        return $schema;
    }
}
