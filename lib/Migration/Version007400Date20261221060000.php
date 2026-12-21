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

/**
 * Copies of a workspace's financial dates into a person's own calendar
 * (docs/SCHEMA.md): one row per person and workspace, naming the target
 * calendar and the result of the last sync. Additive only.
 */
final class Version007400Date20261221060000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('lf_calendar_syncs')) {
            return null;
        }
        $t = $schema->createTable('lf_calendar_syncs');
        $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
        $t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
        $t->addColumn('space_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
        $t->addColumn('calendar_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
        $t->addColumn('last_sync_at', Types::BIGINT, ['notnull' => false]);
        $t->addColumn('last_error', Types::STRING, ['notnull' => false, 'length' => 64]);
        $t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
        $t->addColumn('updated_at', Types::BIGINT, ['notnull' => true]);
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['uid', 'space_id'], 'lfcs_uid_space');
        $t->addIndex(['last_sync_at'], 'lfcs_due');
        return $schema;
    }
}
