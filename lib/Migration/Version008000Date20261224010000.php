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
 * Accrual posting of sales invoices and bills (AccrualPostingService). Additive: three new
 * tables and no change to existing rows. A workspace without a settings row keeps recognizing
 * revenue and expense at the payment.
 */
final class Version008000Date20261224010000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_accrual_settings')) {
            $t = $schema->createTable('lf_accrual_settings');
            $t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('start_on', 'string', ['length' => 10, 'notnull' => true]);
            $t->addColumn('receivable_account_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('payable_account_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            // Only documents with taxes need the three below.
            $t->addColumn('sales_tax_account_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
            $t->addColumn('withheld_asset_account_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
            $t->addColumn('withheld_debt_account_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
            $t->addColumn('version', 'integer', ['notnull' => true, 'default' => 0]);
            $t->addColumn('updated_by', 'string', ['length' => 64, 'notnull' => true]);
            $t->addColumn('updated_at', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $t->setPrimaryKey(['space_id'], 'lf_accrset_pk');
        }
        if (!$schema->hasTable('lf_accruals')) {
            $t = $schema->createTable('lf_accruals');
            $t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('invoice_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            // Null while the document is not in the ledger (waiting, or undone by a cancellation).
            $t->addColumn('journal_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
            $t->addColumn('control_account_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
            $t->addColumn('result_account_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
            $t->addColumn('category_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
            $t->addColumn('result_minor', 'bigint', ['notnull' => true, 'default' => 0]);
            $t->addColumn('revision', 'integer', ['notnull' => true, 'default' => 0]);
            // Why the ledger does not match the document yet; null when it does.
            $t->addColumn('reason', 'string', ['length' => 64, 'notnull' => false]);
            $t->addColumn('updated_at', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $t->setPrimaryKey(['id'], 'lf_accr_pk');
            $t->addUniqueIndex(['space_id', 'invoice_id'], 'lf_accr_invoice_uq');
            $t->addIndex(['space_id', 'reason', 'invoice_id'], 'lf_accr_reason_ix');
        }
        if (!$schema->hasTable('lf_accrual_payments')) {
            $t = $schema->createTable('lf_accrual_payments');
            $t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('invoice_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            // The payment (or its reversal) that clears the receivable or payable.
            $t->addColumn('journal_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            // Set when the payment itself was posted to a result account and this journal moved it.
            $t->addColumn('transfer_journal_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
            // Revenue or expense that this payment realizes, for cash basis reports; signed like a posting.
            $t->addColumn('result_account_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('category_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
            $t->addColumn('realized_minor', 'bigint', ['notnull' => true, 'default' => 0]);
            $t->setPrimaryKey(['id'], 'lf_accrpay_pk');
            $t->addUniqueIndex(['space_id', 'journal_id'], 'lf_accrpay_journal_uq');
            $t->addIndex(['space_id', 'invoice_id'], 'lf_accrpay_invoice_ix');
        }
        return $schema;
    }
}
