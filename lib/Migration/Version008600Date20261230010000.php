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
 * Additive tables of credit notes: what was credited of an issued document (lfi_credits) and where each
 * credit went (lfi_credit_uses). Nothing is backfilled and no existing document changes.
 */
final class Version008600Date20261230010000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfi_credits')) {
            $t = $schema->createTable('lfi_credits');
            $t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            // invoice: a sale, the credit belongs to the customer; bill: a purchase, it belongs to the workspace.
            $t->addColumn('kind', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('contact_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('invoice_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
            $t->addColumn('number', 'string', ['notnull' => true, 'length' => 80]);
            $t->addColumn('issue_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('reason', 'string', ['notnull' => true, 'length' => 255]);
            $t->addColumn('currency', 'string', ['notnull' => true, 'length' => 3]);
            $t->addColumn('subtotal_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('tax_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('withheld_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('total_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('used_minor', 'bigint', ['notnull' => true, 'default' => 0]);
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 16]);
            // Null while the document is on the cash basis: its revenue or expense was never posted.
            $t->addColumn('journal_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
            $t->addColumn('holding_account_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
            $t->addColumn('void_journal_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
            $t->addColumn('void_reason', 'string', ['notnull' => false, 'length' => 255]);
            $t->addColumn('voided_by', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('voided_at', 'bigint', ['notnull' => false]);
            $t->addColumn('version', 'integer', ['notnull' => true, 'default' => 0]);
            $t->addColumn('operation_key', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('request_hash', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id'], 'lfi_credit_pk');
            $t->addUniqueIndex(['space_id', 'operation_key'], 'lfi_credit_key_uq');
            $t->addIndex(['space_id', 'invoice_id'], 'lfi_credit_inv_ix');
            $t->addIndex(['space_id', 'contact_id'], 'lfi_credit_contact_ix');
        }
        if (!$schema->hasTable('lfi_credit_uses')) {
            $t = $schema->createTable('lfi_credit_uses');
            $t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('credit_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            // application: settles invoice_id; refund: money back, invoice_id is the credited document.
            $t->addColumn('kind', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('invoice_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
            $t->addColumn('bank_account_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
            $t->addColumn('amount_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('used_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('journal_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
            // Receivable or payable account of the settled document at that time; null on the cash basis.
            $t->addColumn('control_account_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
            $t->addColumn('reversal_journal_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
            $t->addColumn('reversal_reason', 'string', ['notnull' => false, 'length' => 255]);
            $t->addColumn('reversed_by', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('reversed_at', 'bigint', ['notnull' => false]);
            // Null for the part that settles the credited document itself: it has no request of its own.
            $t->addColumn('operation_key', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('request_hash', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id'], 'lfi_creduse_pk');
            $t->addUniqueIndex(['space_id', 'operation_key'], 'lfi_creduse_key_uq');
            $t->addIndex(['space_id', 'credit_id'], 'lfi_creduse_credit_ix');
            $t->addIndex(['space_id', 'invoice_id'], 'lfi_creduse_inv_ix');
            $t->addIndex(['space_id', 'journal_id'], 'lfi_creduse_jrn_ix');
        }
        return $schema;
    }
}
