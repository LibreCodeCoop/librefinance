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

/** Schedules of saved reports, and one row per person and period already handled. Additive. */
final class Version008800Date20261230100000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('lfr_schedules')) {
            return null;
        }
        $t = $schema->createTable('lfr_schedules');
        $t->addColumn('id', Types::INTEGER, ['autoincrement' => true, 'notnull' => true]);
        $t->addColumn('space_id', Types::INTEGER, ['notnull' => true]);
        $t->addColumn('report_id', Types::INTEGER, ['notnull' => true]);
        $t->addColumn('frequency', Types::STRING, ['notnull' => true, 'length' => 16]);
        $t->addColumn('channel', Types::STRING, ['notnull' => true, 'length' => 16]);
        $t->addColumn('recipients', Types::TEXT, ['notnull' => true]);
        $t->addColumn('next_on', Types::STRING, ['notnull' => true, 'length' => 10]);
        // Why it no longer runs; NULL while it does.
        $t->addColumn('stopped_reason', Types::STRING, ['notnull' => false, 'length' => 64]);
        $t->addColumn('created_by', Types::STRING, ['notnull' => true, 'length' => 64]);
        $t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
        $t->setPrimaryKey(['id'], 'lfr_sch_pk');
        $t->addIndex(['next_on'], 'lfr_sch_next');
        $t->addIndex(['space_id', 'report_id'], 'lfr_sch_report');

        $t = $schema->createTable('lfr_deliveries');
        $t->addColumn('id', Types::INTEGER, ['autoincrement' => true, 'notnull' => true]);
        $t->addColumn('schedule_id', Types::INTEGER, ['notnull' => true]);
        $t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
        $t->addColumn('from_on', Types::STRING, ['notnull' => true, 'length' => 10]);
        $t->addColumn('through_on', Types::STRING, ['notnull' => true, 'length' => 10]);
        $t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16]);
        $t->addColumn('error', Types::STRING, ['notnull' => false, 'length' => 64]);
        $t->addColumn('attempts', Types::INTEGER, ['notnull' => true, 'default' => 1]);
        $t->addColumn('updated_at', Types::BIGINT, ['notnull' => true]);
        $t->setPrimaryKey(['id'], 'lfr_del_pk');
        // The row is written before sending: the same period never goes twice to the same person.
        $t->addUniqueIndex(['schedule_id', 'uid', 'through_on'], 'lfr_del_once');
        return $schema;
    }
}
