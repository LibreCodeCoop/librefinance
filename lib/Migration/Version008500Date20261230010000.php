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
 * Due date reminders (docs/SCHEMA.md): what each person chose per workspace,
 * and which titles were already announced to them. Additive only.
 */
final class Version008500Date20261230010000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $changed = false;
        if (!$schema->hasTable('lf_due_reminders')) {
            $t = $schema->createTable('lf_due_reminders');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->addColumn('space_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('notifications', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $t->addColumn('kinds', Types::STRING, ['notnull' => true, 'length' => 16]);
            $t->addColumn('days_before', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $t->addColumn('show_details', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $t->addColumn('calendar_alarms', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            // First day whose titles may be announced as overdue: older ones never flood the person.
            $t->addColumn('start_on', Types::STRING, ['notnull' => false, 'length' => 10]);
            $t->addColumn('checked_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('updated_at', Types::BIGINT, ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['uid', 'space_id'], 'lfdr_uid_space');
            $t->addIndex(['notifications', 'checked_at'], 'lfdr_due');
            $changed = true;
        }
        if (!$schema->hasTable('lf_due_reminder_log')) {
            $t = $schema->createTable('lf_due_reminder_log');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->addColumn('space_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('due_on', Types::STRING, ['notnull' => true, 'length' => 10]);
            $t->addColumn('phase', Types::STRING, ['notnull' => true, 'length' => 8]);
            // 0 = every title of that day at once (days with very many titles).
            $t->addColumn('obligation_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
            $t->addColumn('cleared', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $t->addColumn('sent_at', Types::BIGINT, ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['uid', 'space_id', 'due_on', 'phase', 'obligation_id'], 'lfdl_once');
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
