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

/** Additive tables: what a sales invoice in another currency says, and what was received for it. */
final class Version008660Date20261230080000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $id = ['notnull' => true, 'unsigned' => true];
        $optional = ['notnull' => false, 'unsigned' => true];
        $money = ['notnull' => true, 'default' => 0];
        if (!$schema->hasTable('lfi_foreign_settings')) {
            $t = $schema->createTable('lfi_foreign_settings');
            $t->addColumn('space_id', 'bigint', $id);
            $t->addColumn('gain_account_id', 'bigint', $optional);
            $t->addColumn('loss_account_id', 'bigint', $optional);
            $t->addColumn('fee_account_id', 'bigint', $optional);
            $t->addColumn('version', 'integer', ['notnull' => true, 'default' => 1]);
            $t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('updated_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['space_id'], 'lfi_fxset_pk');
        }
        if (!$schema->hasTable('lfi_foreign_invoices')) {
            // One row per invoice. The invoice itself stays in the currency of the workspace.
            $t = $schema->createTable('lfi_foreign_invoices');
            $t->addColumn('id', 'bigint', ['autoincrement' => true] + $id);
            $t->addColumn('space_id', 'bigint', $id);
            $t->addColumn('invoice_id', 'bigint', $id);
            $t->addColumn('currency', 'string', ['notnull' => true, 'length' => 3]);
            $t->addColumn('total_minor', 'bigint', $money);
            // A copy of the recorded rate: what is recorded later never reaches this invoice.
            $t->addColumn('rate_id', 'bigint', $id);
            $t->addColumn('rate', 'string', ['notnull' => true, 'length' => 25]);
            $t->addColumn('rate_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('rate_source_type', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('rate_source_ref', 'string', ['notnull' => true, 'length' => 96]);
            $t->addColumn('source_precision', 'integer', ['notnull' => true]);
            $t->addColumn('target_precision', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id'], 'lfi_fxinv_pk');
            $t->addUniqueIndex(['space_id', 'invoice_id'], 'lfi_fxinv_inv_uq');
        }
        if (!$schema->hasTable('lfi_foreign_lines')) {
            $t = $schema->createTable('lfi_foreign_lines');
            $t->addColumn('id', 'bigint', ['autoincrement' => true] + $id);
            $t->addColumn('space_id', 'bigint', $id);
            $t->addColumn('invoice_id', 'bigint', $id);
            $t->addColumn('line_no', 'integer', ['notnull' => true]);
            $t->addColumn('description', 'string', ['notnull' => true, 'length' => 255]);
            $t->addColumn('quantity', 'bigint', $money);
            $t->addColumn('unit_price_minor', 'bigint', $money);
            $t->addColumn('total_minor', 'bigint', $money);
            $t->setPrimaryKey(['id'], 'lfi_fxline_pk');
            $t->addUniqueIndex(['space_id', 'invoice_id', 'line_no'], 'lfi_fxline_no_uq');
        }
        if (!$schema->hasTable('lfi_foreign_payments')) {
            // In force while its allocation exists: a reversed payment loses the allocation and keeps this row.
            $t = $schema->createTable('lfi_foreign_payments');
            $t->addColumn('id', 'bigint', ['autoincrement' => true] + $id);
            $t->addColumn('space_id', 'bigint', $id);
            $t->addColumn('invoice_id', 'bigint', $id);
            $t->addColumn('allocation_id', 'bigint', $id);
            $t->addColumn('journal_id', 'bigint', $id);
            $t->addColumn('paid_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('foreign_minor', 'bigint', $money);
            $t->addColumn('received_minor', 'bigint', $money);
            $t->addColumn('fee_minor', 'bigint', $money);
            $t->addColumn('settled_minor', 'bigint', $money);
            // received + fee - settled: positive is a gain, negative is a loss
            $t->addColumn('difference_minor', 'bigint', $money);
            $t->addColumn('operation_key', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('request_hash', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id'], 'lfi_fxpay_pk');
            $t->addUniqueIndex(['space_id', 'operation_key'], 'lfi_fxpay_key_uq');
            $t->addUniqueIndex(['space_id', 'allocation_id'], 'lfi_fxpay_alloc_uq');
            $t->addIndex(['space_id', 'invoice_id'], 'lfi_fxpay_inv_ix');
        }
        return $schema;
    }
}
