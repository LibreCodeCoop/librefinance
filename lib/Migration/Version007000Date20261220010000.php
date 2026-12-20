<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Migration;

use Closure;
use OCA\LibreFinance\BackgroundJob\PaymentBatchJob;
use OCP\BackgroundJob\IJobList;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Additive tables of outbound payment batches (lotes de pagamento, docs/SCHEMA.md): the batch, its
 * items (one bank payment each, recorded with its request key before the provider is called), the
 * approvals given to one exact content hash, and the approval rules of a workspace (connection_id 0 =
 * the workspace's global rule, otherwise the override of that bank connection). No existing row is
 * read or rewritten. The timed job is registered here on upgrade; clean installs skip
 * postSchemaChange(), so approving a batch registers it as well.
 */
final class Version007000Date20261220010000 extends SimpleMigrationStep {
    public function __construct(private IJobList $jobs) {}

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_payment_batches')) {
            $t = $schema->createTable('lf_payment_batches');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('connection_id', 'integer', ['notnull' => true]);
            $t->addColumn('bank_account_id', 'integer', ['notnull' => true]);
            $t->addColumn('description', 'string', ['notnull' => true, 'length' => 140]);
            $t->addColumn('source', 'string', ['notnull' => true, 'length' => 80]);
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 24]);
            $t->addColumn('scheduled_at', 'bigint', ['notnull' => true]);
            $t->addColumn('bank_scheduling', 'smallint', ['notnull' => true, 'default' => 0]);
            $t->addColumn('item_count', 'integer', ['notnull' => true, 'default' => 0]);
            $t->addColumn('total_cents', 'bigint', ['notnull' => true, 'default' => 0]);
            $t->addColumn('content_hash', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('submission', 'integer', ['notnull' => true, 'default' => 0]);
            $t->addColumn('prepared_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('submitted_at', 'bigint', ['notnull' => false]);
            $t->addColumn('approved_at', 'bigint', ['notnull' => false]);
            $t->addColumn('started_at', 'bigint', ['notnull' => false]);
            $t->addColumn('completed_at', 'bigint', ['notnull' => false]);
            $t->addColumn('cancelled_by', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('lock_token', 'string', ['notnull' => false, 'length' => 32]);
            $t->addColumn('locked_until', 'bigint', ['notnull' => false]);
            // When a scheduled run last held the batch: runs take the least recently run batches first.
            $t->addColumn('last_run_at', 'bigint', ['notnull' => true, 'default' => 0]);
            $t->addColumn('last_error', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('version', 'integer', ['notnull' => true, 'default' => 1]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->addColumn('updated_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['space_id', 'status', 'id'], 'lfpb_sp_status');
            $t->addIndex(['status', 'scheduled_at'], 'lfpb_due');
        }
        if (!$schema->hasTable('lf_payment_batch_items')) {
            $t = $schema->createTable('lf_payment_batch_items');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('batch_id', 'integer', ['notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('position', 'integer', ['notnull' => true]);
            $t->addColumn('contact_id', 'integer', ['notnull' => false]);
            $t->addColumn('destination_ref', 'integer', ['notnull' => false]);
            $t->addColumn('destination', 'text', ['notnull' => true]);
            $t->addColumn('method', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('payee_tax_id', 'string', ['notnull' => false, 'length' => 14]);
            $t->addColumn('amount_cents', 'bigint', ['notnull' => true]);
            $t->addColumn('description', 'string', ['notnull' => false, 'length' => 140]);
            $t->addColumn('obligation_id', 'integer', ['notnull' => false]);
            $t->addColumn('invoice_id', 'integer', ['notnull' => false]);
            $t->addColumn('counter_account_id', 'integer', ['notnull' => false]);
            $t->addColumn('request_key', 'string', ['notnull' => true, 'length' => 35]);
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 24]);
            $t->addColumn('bank_reference', 'string', ['notnull' => false, 'length' => 40]);
            $t->addColumn('failure_code', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('bank_message', 'string', ['notnull' => false, 'length' => 255]);
            $t->addColumn('paid_at', 'bigint', ['notnull' => false]);
            $t->addColumn('settled_journal_id', 'integer', ['notnull' => false]);
            $t->addColumn('receipt_number', 'string', ['notnull' => false, 'length' => 32]);
            $t->addColumn('settlement_error', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('attempts', 'integer', ['notnull' => true, 'default' => 0]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->addColumn('updated_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['request_key'], 'lfpbi_key');
            $t->addIndex(['batch_id', 'position'], 'lfpbi_batch');
            $t->addIndex(['space_id', 'obligation_id'], 'lfpbi_obligation');
            $t->addIndex(['space_id', 'invoice_id'], 'lfpbi_invoice');
        }
        if (!$schema->hasTable('lf_payment_approvals')) {
            $t = $schema->createTable('lf_payment_approvals');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('batch_id', 'integer', ['notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('submission', 'integer', ['notnull' => true]);
            $t->addColumn('user_id', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('content_hash', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('approved_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['batch_id', 'submission', 'user_id'], 'lfpa_once');
        }
        if (!$schema->hasTable('lf_payment_approval_rules')) {
            $t = $schema->createTable('lf_payment_approval_rules');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('connection_id', 'integer', ['notnull' => true, 'default' => 0]);
            $t->addColumn('required_approvals', 'smallint', ['notnull' => true, 'default' => 1]);
            $t->addColumn('two_approvals_from_cents', 'bigint', ['notnull' => false]);
            $t->addColumn('preparer_may_approve', 'smallint', ['notnull' => true, 'default' => 0]);
            $t->addColumn('exempt_user_ids', 'text', ['notnull' => true]);
            $t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->addColumn('updated_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'connection_id'], 'lfpar_scope');
        }
        return $schema;
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $this->jobs->add(PaymentBatchJob::class);
    }
}
