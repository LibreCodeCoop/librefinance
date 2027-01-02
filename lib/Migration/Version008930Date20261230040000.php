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
 * Daily sales of external systems (docs/DAILY-SALES.md): stores with their account mapping and
 * credentials, closings as they were received, and the deposits each one makes the shop expect.
 */
final class Version008930Date20261230040000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $changed = false;
        if (!$schema->hasTable('lf_sales_stores')) {
            $t = $schema->createTable('lf_sales_stores');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            // The name the external system uses in the closings.
            $t->addColumn('code', 'string', ['notnull' => true, 'length' => 40]);
            $t->addColumn('name', 'string', ['notnull' => true, 'length' => 120]);
            $t->addColumn('active', 'integer', ['notnull' => true, 'default' => 1]);
            $t->addColumn('mapping_json', 'text', ['notnull' => true]);
            $t->addColumn('version', 'integer', ['notnull' => true, 'default' => 1]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->addColumn('updated_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'code'], 'lf_sstore_code');
            $changed = true;
        }
        if (!$schema->hasTable('lf_sales_tokens')) {
            $t = $schema->createTable('lf_sales_tokens');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('store_id', 'integer', ['notnull' => true]);
            $t->addColumn('name', 'string', ['notnull' => true, 'length' => 80]);
            // SHA-256 of a random 256-bit secret; the secret itself is shown once and never stored.
            $t->addColumn('token_hash', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->addColumn('last_used_at', 'integer', ['notnull' => false]);
            $t->addColumn('revoked_at', 'integer', ['notnull' => false]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['token_hash'], 'lf_stoken_hash');
            $t->addIndex(['space_id', 'store_id'], 'lf_stoken_store');
            $changed = true;
        }
        if (!$schema->hasTable('lf_sales_closings')) {
            $t = $schema->createTable('lf_sales_closings');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('store_id', 'integer', ['notnull' => true]);
            $t->addColumn('external_id', 'string', ['notnull' => true, 'length' => 80]);
            $t->addColumn('revision', 'integer', ['notnull' => true]);
            $t->addColumn('business_date', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('payload_json', 'text', ['notnull' => true]);
            $t->addColumn('payload_hash', 'string', ['notnull' => true, 'length' => 64]);
            // received, posted, superseded (by a later revision) or discarded
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 12]);
            // api or file
            $t->addColumn('source', 'string', ['notnull' => true, 'length' => 8]);
            // Posted total per account of the closing with every adjustment so far.
            $t->addColumn('ledger_json', 'text', ['notnull' => false]);
            $t->addColumn('journal_id', 'integer', ['notnull' => false]);
            $t->addColumn('received_by', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('received_at', 'integer', ['notnull' => true]);
            $t->addColumn('decided_by', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('decided_at', 'integer', ['notnull' => false]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['store_id', 'external_id', 'revision'], 'lf_sclose_rev');
            $t->addIndex(['space_id', 'status', 'id'], 'lf_sclose_status');
            $t->addIndex(['space_id', 'business_date'], 'lf_sclose_date');
            $changed = true;
        }
        if (!$schema->hasTable('lf_sales_deposits')) {
            $t = $schema->createTable('lf_sales_deposits');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('store_id', 'integer', ['notnull' => true]);
            $t->addColumn('closing_id', 'integer', ['notnull' => true]);
            $t->addColumn('method', 'string', ['notnull' => true, 'length' => 40]);
            $t->addColumn('account_id', 'integer', ['notnull' => true]);
            $t->addColumn('expected_on', 'string', ['notnull' => false, 'length' => 10]);
            // Net of fees; negative when a refund or a correction takes money back.
            $t->addColumn('amount_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['space_id', 'store_id', 'id'], 'lf_sdep_store');
            $t->addIndex(['closing_id'], 'lf_sdep_closing');
            $changed = true;
        }
        if (!$schema->hasTable('lf_sales_payouts')) {
            // One row per deposit a bank entry paid, in part or in full. A reversed journal stops counting.
            $t = $schema->createTable('lf_sales_payouts');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('deposit_id', 'integer', ['notnull' => true]);
            $t->addColumn('transaction_id', 'integer', ['notnull' => true]);
            $t->addColumn('journal_id', 'integer', ['notnull' => true]);
            $t->addColumn('amount_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['deposit_id', 'journal_id'], 'lf_spay_once');
            $t->addIndex(['space_id', 'transaction_id'], 'lf_spay_tx');
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
