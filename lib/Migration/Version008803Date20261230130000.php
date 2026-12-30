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

/** Talk conversations started from a record. Additive. */
final class Version008803Date20261230130000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('lfk_conversations')) {
            return null;
        }
        $t = $schema->createTable('lfk_conversations');
        $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
        $t->addColumn('space_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
        // invoice-<id> or obligation-<id>
        $t->addColumn('record', Types::STRING, ['notnull' => true, 'length' => 32]);
        $t->addColumn('token', Types::STRING, ['notnull' => true, 'length' => 64]);
        $t->addColumn('url', Types::STRING, ['notnull' => true, 'length' => 1024]);
        // User ids chosen when it started: only they see the link.
        $t->addColumn('people', Types::TEXT, ['notnull' => true]);
        $t->addColumn('created_by', Types::STRING, ['notnull' => true, 'length' => 64]);
        $t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
        $t->setPrimaryKey(['id'], 'lfk_conv_pk');
        $t->addIndex(['space_id', 'record'], 'lfk_conv_record');
        return $schema;
    }
}
