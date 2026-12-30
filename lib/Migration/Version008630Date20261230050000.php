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

/** Additive tables: fixed asset register and the history of each asset. */
final class Version008630Date20261230050000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $id = ['notnull' => true, 'unsigned' => true];
        if (!$schema->hasTable('lfa_assets')) {
            $t = $schema->createTable('lfa_assets');
            $t->addColumn('id', 'bigint', ['autoincrement' => true] + $id);
            $t->addColumn('space_id', 'bigint', $id);
            $t->addColumn('name', 'string', ['notnull' => true, 'length' => 160]);
            $t->addColumn('reference', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('location', 'string', ['notnull' => false, 'length' => 160]);
            $t->addColumn('responsible', 'string', ['notnull' => false, 'length' => 160]);
            $t->addColumn('currency', 'string', ['notnull' => true, 'length' => 3]);
            $t->addColumn('cost_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('residual_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('life_months', 'integer', ['notnull' => true]);
            $t->addColumn('acquired_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('in_service_on', 'string', ['notnull' => true, 'length' => 10]);
            // Depreciation recorded before the asset entered this register.
            $t->addColumn('opening_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('opening_months', 'integer', ['notnull' => true]);
            $t->addColumn('asset_account_id', 'bigint', $id);
            $t->addColumn('accumulated_account_id', 'bigint', $id);
            $t->addColumn('category_id', 'bigint', $id);
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('ended_on', 'string', ['notnull' => false, 'length' => 10]);
            $t->addColumn('revision', 'integer', ['notnull' => true, 'default' => 1]);
            $t->addColumn('operation_key', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('request_hash', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id'], 'lfa_asset_pk');
            $t->addUniqueIndex(['space_id', 'operation_key'], 'lfa_asset_key_uq');
        }
        if (!$schema->hasTable('lfa_movements')) {
            $t = $schema->createTable('lfa_movements');
            $t->addColumn('id', 'bigint', ['autoincrement' => true] + $id);
            $t->addColumn('space_id', 'bigint', $id);
            $t->addColumn('asset_id', 'bigint', $id);
            // acquisition, depreciation, transfer, write_off or sale
            $t->addColumn('kind', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('effective_on', 'string', ['notnull' => true, 'length' => 10]);
            // Depreciation amount, or what a sale brought.
            $t->addColumn('amount_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('journal_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
            $t->addColumn('note', 'string', ['notnull' => false, 'length' => 1000]);
            // What must exist at most once while it is in force (a month of an asset, its end); null once undone.
            $t->addColumn('active_key', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('undone_on', 'string', ['notnull' => false, 'length' => 10]);
            $t->addColumn('undone_by', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('reversal_journal_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id'], 'lfa_move_pk');
            $t->addUniqueIndex(['active_key'], 'lfa_move_active_uq');
            $t->addIndex(['space_id', 'asset_id', 'kind'], 'lfa_move_asset_ix');
            $t->addIndex(['space_id', 'kind', 'effective_on'], 'lfa_move_month_ix');
        }
        return $schema;
    }
}
