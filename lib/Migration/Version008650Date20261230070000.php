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

/** Additive tables: sessions of a cash register and the approved differences. */
final class Version008650Date20261230070000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $id = ['notnull' => true, 'unsigned' => true];
        $optional = ['notnull' => false, 'unsigned' => true];
        $money = ['notnull' => true, 'default' => 0];
        if (!$schema->hasTable('lfcr_sessions')) {
            $t = $schema->createTable('lfcr_sessions');
            $t->addColumn('id', 'bigint', ['autoincrement' => true] + $id);
            $t->addColumn('space_id', 'bigint', $id);
            $t->addColumn('account_id', 'bigint', $id);
            // The account while the session is open, null afterwards: the unique index allows one open session.
            $t->addColumn('open_account_id', 'bigint', $optional);
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 8]);
            $t->addColumn('opened_on', 'string', ['notnull' => true, 'length' => 10]);
            // What the drawer should have held at opening, and what was counted.
            $t->addColumn('book_minor', 'bigint', $money);
            $t->addColumn('opening_minor', 'bigint', $money);
            // Entries of the session are those after this journal and up to the last one.
            $t->addColumn('first_journal_id', 'bigint', $id);
            $t->addColumn('last_journal_id', 'bigint', $optional);
            $t->addColumn('in_minor', 'bigint', ['notnull' => false]);
            $t->addColumn('out_minor', 'bigint', ['notnull' => false]);
            $t->addColumn('counted_minor', 'bigint', ['notnull' => false]);
            $t->addColumn('difference_minor', 'bigint', ['notnull' => false]);
            $t->addColumn('explanation', 'string', ['notnull' => false, 'length' => 500]);
            $t->addColumn('closed_on', 'string', ['notnull' => false, 'length' => 10]);
            $t->addColumn('operation_key', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('request_hash', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('opened_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('opened_at', 'bigint', ['notnull' => true]);
            $t->addColumn('closed_by', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('closed_at', 'bigint', ['notnull' => false]);
            $t->setPrimaryKey(['id'], 'lfcr_sess_pk');
            $t->addUniqueIndex(['space_id', 'open_account_id'], 'lfcr_sess_open_uq');
            $t->addUniqueIndex(['space_id', 'operation_key'], 'lfcr_sess_key_uq');
            $t->addIndex(['space_id', 'account_id', 'id'], 'lfcr_sess_acc_ix');
        }
        if (!$schema->hasTable('lfcr_adjustments')) {
            $t = $schema->createTable('lfcr_adjustments');
            $t->addColumn('id', 'bigint', ['autoincrement' => true] + $id);
            $t->addColumn('space_id', 'bigint', $id);
            $t->addColumn('session_id', 'bigint', $id);
            // The session while the approval stands, null after it is undone: one approval at a time.
            $t->addColumn('active_session_id', 'bigint', $optional);
            $t->addColumn('account_id', 'bigint', $id);
            $t->addColumn('amount_minor', 'bigint', $money);
            $t->addColumn('journal_id', 'bigint', $id);
            $t->addColumn('reversal_journal_id', 'bigint', $optional);
            $t->addColumn('approved_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('approved_at', 'bigint', ['notnull' => true]);
            $t->addColumn('undone_by', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('undone_at', 'bigint', ['notnull' => false]);
            $t->setPrimaryKey(['id'], 'lfcr_adj_pk');
            $t->addUniqueIndex(['space_id', 'active_session_id'], 'lfcr_adj_active_uq');
            $t->addIndex(['space_id', 'session_id'], 'lfcr_adj_sess_ix');
        }
        return $schema;
    }
}
