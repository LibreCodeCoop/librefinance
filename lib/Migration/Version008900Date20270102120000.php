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
 * Refunds and disputes of bank charges (docs/SCHEMA.md). Additive: one row per refund request,
 * written before the provider is called and never deleted, and on the charge what the provider
 * last reported as returned or disputed. No existing row is rewritten.
 */
final class Version008900Date20270102120000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $charges = $schema->getTable('lfb_charges');
        if (!$charges->hasColumn('refunded_amount')) {
            $charges->addColumn('refunded_amount', 'bigint', ['notnull' => false]);
            $charges->addColumn('dispute', 'string', ['notnull' => false, 'length' => 16]);
            $charges->addColumn('disputed_amount', 'bigint', ['notnull' => false]);
            $charges->addColumn('reversals_checked_at', 'bigint', ['notnull' => true, 'default' => 0]);
            $charges->addIndex(['status', 'reversals_checked_at'], 'lfbch_reversals');
        }
        if (!$schema->hasTable('lfb_charge_refunds')) {
            $t = $schema->createTable('lfb_charge_refunds');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('charge_row_id', 'integer', ['notnull' => true]);
            $t->addColumn('refund_id', 'string', ['notnull' => true, 'length' => 35]);
            $t->addColumn('request_key', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('amount', 'bigint', ['notnull' => true]);
            $t->addColumn('reason', 'string', ['notnull' => true, 'length' => 140]);
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('failure_code', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('provider_ref', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('requested_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->addColumn('updated_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['charge_row_id', 'request_key'], 'lfbcr_key');
            $t->addUniqueIndex(['refund_id'], 'lfbcr_refund');
        }
        return $schema;
    }
}
