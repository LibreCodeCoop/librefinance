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

/** Sales orders, their deliveries and invoices (issue #634). Additive: no existing row is read or rewritten. */
final class Version008545Date20261230450000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        // An accepted quote becomes an order or an invoice, never both.
        if ($schema->hasTable('lfi_quotes') && !$schema->getTable('lfi_quotes')->hasColumn('order_id')) {
            $schema->getTable('lfi_quotes')->addColumn('order_id', 'bigint', ['notnull' => false]);
        }
        if (!$schema->hasTable('lfi_orders')) {
            $table = $schema->createTable('lfi_orders');
            $table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('number', 'string', ['length' => 80, 'notnull' => true]);
            $table->addColumn('contact_id', 'bigint', ['notnull' => true]);
            $table->addColumn('quote_id', 'bigint', ['notnull' => false]);
            $table->addColumn('status', 'string', ['length' => 12, 'notnull' => true]);
            $table->addColumn('revision', 'integer', ['notnull' => true]);
            $table->addColumn('ordered_on', 'string', ['length' => 10, 'notnull' => true]);
            $table->addColumn('deliver_by', 'string', ['length' => 10, 'notnull' => false]);
            $table->addColumn('country', 'string', ['length' => 2, 'notnull' => true]);
            $table->addColumn('region', 'string', ['length' => 32, 'notnull' => false]);
            $table->addColumn('currency', 'string', ['length' => 3, 'notnull' => true]);
            $table->addColumn('total_minor', 'bigint', ['notnull' => true]);
            $table->addColumn('note', 'string', ['length' => 500, 'notnull' => false]);
            $table->addColumn('close_reason', 'string', ['length' => 500, 'notnull' => false]);
            $table->addColumn('created_by', 'string', ['length' => 64, 'notnull' => true]);
            $table->addColumn('created_at', 'bigint', ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['space_id', 'number'], 'lfi_order_number');
            $table->addUniqueIndex(['space_id', 'quote_id'], 'lfi_order_quote');
            $table->addIndex(['space_id', 'status'], 'lfi_order_status');
        }
        if (!$schema->hasTable('lfi_order_lines')) {
            $table = $schema->createTable('lfi_order_lines');
            $table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('order_id', 'bigint', ['notnull' => true]);
            $table->addColumn('position', 'integer', ['notnull' => true]);
            $table->addColumn('description', 'string', ['length' => 255, 'notnull' => true]);
            $table->addColumn('quantity', 'bigint', ['notnull' => true]);
            $table->addColumn('total_minor', 'bigint', ['notnull' => true]);
            $table->addColumn('content', 'text', ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['space_id', 'order_id', 'position'], 'lfi_orderl_pos');
        }
        if (!$schema->hasTable('lfi_order_events')) {
            $table = $schema->createTable('lfi_order_events');
            $table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('order_id', 'bigint', ['notnull' => true]);
            $table->addColumn('kind', 'string', ['length' => 8, 'notnull' => true]);
            $table->addColumn('request_key', 'string', ['length' => 64, 'notnull' => true]);
            $table->addColumn('request_hash', 'string', ['length' => 64, 'notnull' => true]);
            $table->addColumn('on_date', 'string', ['length' => 10, 'notnull' => true]);
            $table->addColumn('invoice_id', 'bigint', ['notnull' => false]);
            $table->addColumn('note', 'string', ['length' => 500, 'notnull' => false]);
            $table->addColumn('excess_reason', 'string', ['length' => 500, 'notnull' => false]);
            $table->addColumn('excess_by', 'string', ['length' => 64, 'notnull' => false]);
            $table->addColumn('undone_at', 'bigint', ['notnull' => false]);
            $table->addColumn('undone_by', 'string', ['length' => 64, 'notnull' => false]);
            $table->addColumn('created_by', 'string', ['length' => 64, 'notnull' => true]);
            $table->addColumn('created_at', 'bigint', ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['space_id', 'order_id', 'request_key'], 'lfi_ordere_key');
            $table->addIndex(['space_id', 'invoice_id'], 'lfi_ordere_invoice');
        }
        if (!$schema->hasTable('lfi_order_parts')) {
            $table = $schema->createTable('lfi_order_parts');
            $table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('event_id', 'bigint', ['notnull' => true]);
            $table->addColumn('line_id', 'bigint', ['notnull' => true]);
            $table->addColumn('quantity', 'bigint', ['notnull' => true]);
            $table->addColumn('discount_minor', 'bigint', ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['space_id', 'event_id', 'line_id'], 'lfi_orderp_line');
        }
        return $schema;
    }
}
