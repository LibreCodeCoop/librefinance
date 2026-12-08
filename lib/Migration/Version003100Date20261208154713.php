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
 * Additive bank provider connections and their audit trail (docs/SCHEMA.md).
 * Only a validated secret REFERENCE is stored, never a credential. No existing
 * row is read, rewritten or backfilled. active_key equals
 * "space:account:provider" while the connection is active or paused and is NULL
 * once revoked, so the unique key allows one live binding per
 * workspace/account/provider on SQLite, MariaDB and PostgreSQL alike.
 */
final class Version003100Date20261208154713 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfb_connections')) {
            $t = $schema->createTable('lfb_connections');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('bank_account_id', 'integer', ['notnull' => true]);
            $t->addColumn('provider_id', 'string', ['notnull' => true, 'length' => 41]);
            $t->addColumn('app_id', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('currency', 'string', ['notnull' => true, 'length' => 3]);
            $t->addColumn('credential_reference', 'string', ['notnull' => true, 'length' => 160]);
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 12, 'default' => 'active']);
            $t->addColumn('active_key', 'string', ['notnull' => false, 'length' => 96]);
            $t->addColumn('version', 'integer', ['notnull' => true, 'default' => 1]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->addColumn('updated_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['active_key'], 'lfbc_active_key');
            $t->addIndex(['space_id', 'id'], 'lfbc_sp_id');
            $t->addIndex(['space_id', 'bank_account_id'], 'lfbc_sp_acct');
        }
        if (!$schema->hasTable('lfb_connection_events')) {
            $t = $schema->createTable('lfb_connection_events');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('connection_id', 'integer', ['notnull' => true]);
            $t->addColumn('action', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('from_status', 'string', ['notnull' => false, 'length' => 12]);
            $t->addColumn('to_status', 'string', ['notnull' => true, 'length' => 12]);
            $t->addColumn('version', 'integer', ['notnull' => true]);
            $t->addColumn('actor_uid', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('occurred_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['space_id', 'connection_id', 'id'], 'lfbce_conn');
        }
        return $schema;
    }
}
