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
 * Expense claims and advances of team members (docs/EXPENSES.md). A receipt is a reference to a
 * file of the claimant with the hash it had when it was attached; the file is never copied.
 */
final class Version008910Date20261230020000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $changed = false;
        if (!$schema->hasTable('lf_expense_claims')) {
            $t = $schema->createTable('lf_expense_claims');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            // expense or advance
            $t->addColumn('kind', 'string', ['notnull' => true, 'length' => 12]);
            $t->addColumn('claimant_uid', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('title', 'string', ['notnull' => true, 'length' => 200]);
            $t->addColumn('notes', 'text', ['notnull' => false]);
            $t->addColumn('currency', 'string', ['notnull' => true, 'length' => 3]);
            $t->addColumn('total_minor', 'bigint', ['notnull' => true]);
            // draft, submitted, approved, declined, cancelled or settled (a closed advance)
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 12, 'default' => 'draft']);
            $t->addColumn('version', 'integer', ['notnull' => true, 'default' => 1]);
            // The advance this expense accounts for.
            $t->addColumn('advance_id', 'integer', ['notnull' => false]);
            // Expense: part covered by its advance. Advance: total already accounted for by expenses.
            $t->addColumn('applied_minor', 'bigint', ['notnull' => true, 'default' => 0]);
            // Advance: unspent part to be given back when it is closed.
            $t->addColumn('returned_minor', 'bigint', ['notnull' => true, 'default' => 0]);
            $t->addColumn('obligation_id', 'integer', ['notnull' => false]);
            $t->addColumn('return_obligation_id', 'integer', ['notnull' => false]);
            $t->addColumn('submitted_at', 'integer', ['notnull' => false]);
            $t->addColumn('decided_by', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('decided_at', 'integer', ['notnull' => false]);
            $t->addColumn('decision_note', 'string', ['notnull' => false, 'length' => 500]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->addColumn('updated_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['space_id', 'claimant_uid', 'id'], 'lf_expc_claimant');
            $t->addIndex(['space_id', 'status', 'id'], 'lf_expc_status');
            $t->addIndex(['space_id', 'advance_id'], 'lf_expc_advance');
            $changed = true;
        }
        if (!$schema->hasTable('lf_expense_items')) {
            $t = $schema->createTable('lf_expense_items');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('claim_id', 'integer', ['notnull' => true]);
            $t->addColumn('spent_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('description', 'string', ['notnull' => true, 'length' => 200]);
            $t->addColumn('amount_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('file_id', 'bigint', ['notnull' => false]);
            $t->addColumn('file_name', 'string', ['notnull' => false, 'length' => 250]);
            $t->addColumn('file_size', 'bigint', ['notnull' => false]);
            $t->addColumn('file_sha256', 'string', ['notnull' => false, 'length' => 64]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['claim_id'], 'lf_expi_claim');
            $t->addIndex(['space_id', 'file_sha256'], 'lf_expi_file');
            $t->addIndex(['space_id', 'spent_on', 'amount_minor'], 'lf_expi_same');
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
