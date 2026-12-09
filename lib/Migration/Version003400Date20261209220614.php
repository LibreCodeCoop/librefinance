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
 * Additive provenance and replay ledger for provider statement batches
 * (docs/SCHEMA.md). One row per accepted (workspace, connection, batch key).
 * The unique key makes a replay or a concurrent submission lose deterministically
 * on SQLite, MariaDB and PostgreSQL. No existing row is read, rewritten or
 * backfilled, and no batch is invented for historical bank transactions.
 */
final class Version003400Date20261209220614 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfb_provider_batches')) {
            $t = $schema->createTable('lfb_provider_batches');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('connection_id', 'integer', ['notnull' => true]);
            $t->addColumn('bank_account_id', 'integer', ['notnull' => true]);
            $t->addColumn('provider_id', 'string', ['notnull' => true, 'length' => 41]);
            $t->addColumn('batch_key', 'string', ['notnull' => true, 'length' => 128]);
            $t->addColumn('payload_hash', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('entry_count', 'integer', ['notnull' => true]);
            $t->addColumn('created_count', 'integer', ['notnull' => true]);
            $t->addColumn('transaction_ids', 'text', ['notnull' => true]);
            $t->addColumn('actor_uid', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'connection_id', 'batch_key'], 'lfpb_key');
            $t->addIndex(['space_id', 'id'], 'lfpb_sp_id');
        }
        return $schema;
    }
}
