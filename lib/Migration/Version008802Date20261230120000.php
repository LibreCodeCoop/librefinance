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

/** Reminders through a messaging app: the person's contact, the workspaces that allow them and what was sent. Additive. */
final class Version008802Date20261230120000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('lfn_contacts')) {
            return null;
        }
        $t = $schema->createTable('lfn_contacts');
        $t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
        $t->addColumn('channel', Types::STRING, ['notnull' => true, 'length' => 32]);
        // Encrypted with the secret of the instance.
        $t->addColumn('address', Types::TEXT, ['notnull' => true]);
        $t->addColumn('code_hash', Types::STRING, ['notnull' => false, 'length' => 255]);
        $t->addColumn('code_until', Types::BIGINT, ['notnull' => true, 'default' => 0]);
        $t->addColumn('code_tries', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
        // 0 until the person confirms the code that arrived at this address.
        $t->addColumn('confirmed_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
        $t->setPrimaryKey(['uid'], 'lfn_contact_pk');

        $t = $schema->createTable('lfn_spaces');
        $t->addColumn('space_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
        $t->addColumn('enabled_by', Types::STRING, ['notnull' => true, 'length' => 64]);
        $t->addColumn('enabled_at', Types::BIGINT, ['notnull' => true]);
        $t->setPrimaryKey(['space_id'], 'lfn_space_pk');

        $t = $schema->createTable('lfn_log');
        $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
        $t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
        $t->addColumn('space_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
        $t->addColumn('day', Types::STRING, ['notnull' => true, 'length' => 10]);
        $t->addColumn('channel', Types::STRING, ['notnull' => true, 'length' => 32]);
        // sending, sent (handed to the service, which is not delivered) or failed.
        $t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16]);
        $t->addColumn('claimed_at', Types::BIGINT, ['notnull' => true]);
        $t->setPrimaryKey(['id'], 'lfn_log_pk');
        $t->addUniqueIndex(['uid', 'space_id', 'day'], 'lfn_log_once');
        return $schema;
    }
}
