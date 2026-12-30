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

/** Additive tables: loans taken, their installments and what happened to them. */
final class Version008640Date20261230060000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $id = ['notnull' => true, 'unsigned' => true];
        $optional = ['notnull' => false, 'unsigned' => true];
        $money = ['notnull' => true, 'default' => 0];
        if (!$schema->hasTable('lfl_loans')) {
            $t = $schema->createTable('lfl_loans');
            $t->addColumn('id', 'bigint', ['autoincrement' => true] + $id);
            $t->addColumn('space_id', 'bigint', $id);
            $t->addColumn('name', 'string', ['notnull' => true, 'length' => 160]);
            $t->addColumn('contact_id', 'bigint', $optional);
            $t->addColumn('currency', 'string', ['notnull' => true, 'length' => 3]);
            // fixed (equal installments) or constant (equal amortization)
            $t->addColumn('method', 'string', ['notnull' => true, 'length' => 8]);
            $t->addColumn('principal_minor', 'bigint', $money);
            // Monthly rate times 100,000,000: 1% is 1,000,000.
            $t->addColumn('rate_e8', 'bigint', $money);
            $t->addColumn('fee_minor', 'bigint', $money);
            $t->addColumn('released_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('loan_account_id', 'bigint', $id);
            $t->addColumn('fee_account_id', 'bigint', $optional);
            $t->addColumn('category_id', 'bigint', $id);
            $t->addColumn('outstanding_minor', 'bigint', $money);
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('revision', 'integer', ['notnull' => true, 'default' => 1]);
            $t->addColumn('operation_key', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('request_hash', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id'], 'lfl_loan_pk');
            $t->addUniqueIndex(['space_id', 'operation_key'], 'lfl_loan_key_uq');
        }
        if (!$schema->hasTable('lfl_installments')) {
            $t = $schema->createTable('lfl_installments');
            $t->addColumn('id', 'bigint', ['autoincrement' => true] + $id);
            $t->addColumn('space_id', 'bigint', $id);
            $t->addColumn('loan_id', 'bigint', $id);
            $t->addColumn('installment_no', 'integer', ['notnull' => true]);
            $t->addColumn('due_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('principal_minor', 'bigint', $money);
            $t->addColumn('interest_minor', 'bigint', $money);
            $t->addColumn('fee_minor', 'bigint', $money);
            $t->addColumn('balance_minor', 'bigint', $money);
            // open, paid, replaced (by an early payment) or removed
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('obligation_id', 'bigint', $optional);
            // The early payment that created these installments and the one that replaced them.
            $t->addColumn('created_event_id', 'bigint', $optional);
            $t->addColumn('replaced_event_id', 'bigint', $optional);
            $t->setPrimaryKey(['id'], 'lfl_inst_pk');
            $t->addIndex(['space_id', 'loan_id', 'status'], 'lfl_inst_loan_ix');
        }
        if (!$schema->hasTable('lfl_events')) {
            $t = $schema->createTable('lfl_events');
            $t->addColumn('id', 'bigint', ['autoincrement' => true] + $id);
            $t->addColumn('space_id', 'bigint', $id);
            $t->addColumn('loan_id', 'bigint', $id);
            // release, payment or early
            $t->addColumn('kind', 'string', ['notnull' => true, 'length' => 8]);
            $t->addColumn('effective_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('principal_minor', 'bigint', $money);
            $t->addColumn('interest_minor', 'bigint', $money);
            $t->addColumn('fee_minor', 'bigint', $money);
            $t->addColumn('installment_id', 'bigint', $optional);
            $t->addColumn('journal_id', 'bigint', $optional);
            $t->addColumn('operation_key', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('request_hash', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('undone_on', 'string', ['notnull' => false, 'length' => 10]);
            $t->addColumn('undone_by', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('reversal_journal_id', 'bigint', $optional);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id'], 'lfl_event_pk');
            $t->addUniqueIndex(['space_id', 'operation_key'], 'lfl_event_key_uq');
            $t->addIndex(['space_id', 'loan_id'], 'lfl_event_loan_ix');
        }
        return $schema;
    }
}
