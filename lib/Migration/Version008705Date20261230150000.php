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

/** Purchase orders, their history, receipts and links to supplier bills. Additive. */
final class Version008705Date20261230150000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfp_settings')) {
            $t = $schema->createTable('lfp_settings');
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            // Nullable as Nextcloud requires for booleans; the service always writes it.
            $t->addColumn('other_approver', 'boolean', ['notnull' => false, 'default' => false]);
            $t->addColumn('operator_limit', 'bigint', ['notnull' => true, 'default' => 0]);
            $t->addColumn('manager_limit', 'bigint', ['notnull' => false]);
            $t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('updated_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['space_id']);
        }
        if (!$schema->hasTable('lfp_orders')) {
            $t = $schema->createTable('lfp_orders');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('number', 'integer', ['notnull' => true]);
            $t->addColumn('contact_id', 'integer', ['notnull' => true]);
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 12]);
            $t->addColumn('expected_on', 'string', ['notnull' => false, 'length' => 10]);
            $t->addColumn('note', 'string', ['notnull' => false, 'length' => 1000]);
            $t->addColumn('total_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('currency', 'string', ['notnull' => true, 'length' => 8]);
            $t->addColumn('version', 'integer', ['notnull' => true, 'default' => 1]);
            $t->addColumn('requested_by', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('approved_by', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('changed_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'number'], 'lfp_order_number');
            $t->addIndex(['space_id', 'contact_id'], 'lfp_order_contact');
        }
        if (!$schema->hasTable('lfp_lines')) {
            $t = $schema->createTable('lfp_lines');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('order_id', 'integer', ['notnull' => true]);
            $t->addColumn('line_no', 'integer', ['notnull' => true]);
            $t->addColumn('item_id', 'integer', ['notnull' => false]);
            $t->addColumn('description', 'string', ['notnull' => true, 'length' => 255]);
            $t->addColumn('quantity', 'integer', ['notnull' => true]);
            $t->addColumn('unit_price_minor', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['order_id', 'line_no'], 'lfp_line_order');
        }
        if (!$schema->hasTable('lfp_events')) {
            $t = $schema->createTable('lfp_events');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('order_id', 'integer', ['notnull' => true]);
            $t->addColumn('action', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('note', 'string', ['notnull' => false, 'length' => 500]);
            // The order as it was after this action, for the actions that write or decide its content.
            $t->addColumn('content', 'text', ['notnull' => false]);
            $t->addColumn('version', 'integer', ['notnull' => true]);
            $t->addColumn('actor_uid', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('occurred_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['order_id', 'id'], 'lfp_event_order');
        }
        // A receipt or a bill of an order: what it took from each line. Both are kept forever.
        if (!$schema->hasTable('lfp_takes')) {
            $t = $schema->createTable('lfp_takes');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('order_id', 'integer', ['notnull' => true]);
            $t->addColumn('kind', 'string', ['notnull' => true, 'length' => 8]);
            $t->addColumn('taken_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('invoice_id', 'integer', ['notnull' => false]);
            $t->addColumn('undoes_id', 'integer', ['notnull' => false]);
            $t->addColumn('note', 'string', ['notnull' => false, 'length' => 500]);
            $t->addColumn('excess', 'boolean', ['notnull' => false, 'default' => false]);
            $t->addColumn('request_key', 'string', ['notnull' => true, 'length' => 80]);
            $t->addColumn('payload_hash', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'request_key'], 'lfp_take_request');
            $t->addUniqueIndex(['invoice_id'], 'lfp_take_invoice');
            $t->addUniqueIndex(['undoes_id'], 'lfp_take_undoes');
            $t->addIndex(['order_id', 'id'], 'lfp_take_order');
        }
        if (!$schema->hasTable('lfp_take_lines')) {
            $t = $schema->createTable('lfp_take_lines');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('take_id', 'integer', ['notnull' => true]);
            $t->addColumn('line_id', 'integer', ['notnull' => true]);
            $t->addColumn('quantity', 'integer', ['notnull' => true]);
            $t->addColumn('unit_price_minor', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['take_id', 'line_id'], 'lfp_take_line');
        }
        return $schema;
    }
}
