<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\SimpleMigrationStep;
use OCP\Migration\IOutput;

/**
 * Additive table of bank charges (Pix or boleto) issued for sales invoices (docs/SCHEMA.md): one
 * row per request, written before the provider is called, keyed by the connection and the caller's
 * request key (a double submit replays the same row) and by the bank-side charge id. Rows are never
 * deleted; no existing row of any table is read or rewritten.
 */
final class Version006700Date20261219170000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfb_charges')) {
            $t = $schema->createTable('lfb_charges');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('connection_id', 'integer', ['notnull' => true]);
            $t->addColumn('invoice_id', 'integer', ['notnull' => true]);
            $t->addColumn('method', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('charge_id', 'string', ['notnull' => true, 'length' => 35]);
            $t->addColumn('reference', 'string', ['notnull' => true, 'length' => 18]);
            $t->addColumn('request_key', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('amount', 'bigint', ['notnull' => true]);
            $t->addColumn('issued_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('due_on', 'string', ['notnull' => false, 'length' => 10]);
            $t->addColumn('expires_in', 'integer', ['notnull' => true]);
            $t->addColumn('counter_account_id', 'integer', ['notnull' => true]);
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('failure_code', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('provider_ref', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('pix_copy_paste', 'string', ['notnull' => false, 'length' => 512]);
            $t->addColumn('boleto_line', 'string', ['notnull' => false, 'length' => 48]);
            $t->addColumn('barcode', 'string', ['notnull' => false, 'length' => 44]);
            $t->addColumn('paid_amount', 'bigint', ['notnull' => false]);
            $t->addColumn('paid_at', 'bigint', ['notnull' => false]);
            $t->addColumn('payment_ref', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('settlement', 'string', ['notnull' => true, 'length' => 16, 'default' => 'none']);
            $t->addColumn('settlement_code', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('journal_id', 'integer', ['notnull' => false]);
            $t->addColumn('requested_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->addColumn('updated_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['connection_id', 'request_key'], 'lfbch_key');
            $t->addUniqueIndex(['connection_id', 'charge_id'], 'lfbch_charge');
            $t->addIndex(['space_id', 'invoice_id'], 'lfbch_invoice');
            $t->addIndex(['status', 'connection_id'], 'lfbch_open');
        }
        return $schema;
    }
}
