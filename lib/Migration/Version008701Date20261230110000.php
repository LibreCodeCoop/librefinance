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

/** Marks of the sheet rows already turned into a contact or an item. Only a hash of the row is kept. */
final class Version008701Date20261230110000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if ($schema->hasTable('lf_import_rows')) {
            return null;
        }
        $t = $schema->createTable('lf_import_rows');
        $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
        $t->addColumn('space_id', 'integer', ['notnull' => true]);
        $t->addColumn('kind', 'string', ['notnull' => true, 'length' => 16]);
        $t->addColumn('row_key', 'string', ['notnull' => true, 'length' => 64]);
        $t->addColumn('entity_id', 'integer', ['notnull' => true, 'default' => 0]);
        $t->addColumn('created_at', 'integer', ['notnull' => true]);
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['space_id', 'row_key'], 'lf_import_row_key');
        return $schema;
    }
}
