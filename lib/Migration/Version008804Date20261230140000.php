<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Deck cards linked to a record: only their numbers. Additive. */
final class Version008804Date20261230140000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('lfk_cards')) {
            return null;
        }
        $t = $schema->createTable('lfk_cards');
        $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
        $t->addColumn('space_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
        // invoice-<id> or obligation-<id>
        $t->addColumn('record', Types::STRING, ['notnull' => true, 'length' => 32]);
        $t->addColumn('board_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
        $t->addColumn('stack_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
        $t->addColumn('card_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
        $t->addColumn('created_by', Types::STRING, ['notnull' => true, 'length' => 64]);
        $t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
        $t->setPrimaryKey(['id'], 'lfk_card_pk');
        $t->addUniqueIndex(['space_id', 'record', 'card_id'], 'lfk_card_once');
        return $schema;
    }
}
