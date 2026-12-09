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
 * Additive per-connection synchronization progress and its append-only history
 * (docs/SCHEMA.md). No existing row is read, rewritten or backfilled and no
 * credential, secret or credential reference column exists. There is no foreign
 * key or cascade: the history survives the revocation of the connection.
 */
final class Version003300Date20261209185318 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfb_sync_checkpoints')) {
            $t = $schema->createTable('lfb_sync_checkpoints');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('connection_id', 'integer', ['notnull' => true]);
            $t->addColumn('window_start', 'bigint', ['notnull' => false]);
            $t->addColumn('window_end', 'bigint', ['notnull' => false]);
            $t->addColumn('revision', 'bigint', ['notnull' => true, 'default' => 0]);
            $t->addColumn('fence', 'bigint', ['notnull' => true, 'default' => 0]);
            $t->addColumn('lease_holder', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('lease_expires_at', 'bigint', ['notnull' => false]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->addColumn('updated_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'connection_id'], 'lfbsc_conn');
        }
        if (!$schema->hasTable('lfb_sync_history')) {
            $t = $schema->createTable('lfb_sync_history');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('connection_id', 'integer', ['notnull' => true]);
            $t->addColumn('event', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('fence', 'bigint', ['notnull' => true]);
            $t->addColumn('revision', 'bigint', ['notnull' => true]);
            $t->addColumn('window_start', 'bigint', ['notnull' => false]);
            $t->addColumn('window_end', 'bigint', ['notnull' => false]);
            $t->addColumn('holder', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('actor_uid', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('occurred_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['space_id', 'connection_id', 'id'], 'lfbsh_conn');
        }
        return $schema;
    }
}
