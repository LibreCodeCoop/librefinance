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

/** Models that fill in a journal entry; they post nothing and keep no balance. */
final class Version008960Date20270101230000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfj_templates')) {
            $t = $schema->createTable('lfj_templates');
            $t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('name', 'string', ['notnull' => true, 'length' => 120]);
            $t->addColumn('memo', 'string', ['notnull' => false, 'length' => 255]);
            // List of {accountId, side, amountMinor}; zero is an amount to be typed.
            $t->addColumn('entry_lines', 'text', ['notnull' => true]);
            $t->addColumn('revision', 'integer', ['notnull' => true, 'default' => 1]);
            $t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('updated_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id'], 'lfj_template_pk');
            $t->addIndex(['space_id', 'name'], 'lfj_template_space_ix');
        }
        return $schema;
    }
}
