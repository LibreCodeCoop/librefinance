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
 * Additive history of reversed invoice payments (estorno de pagamento, docs/SCHEMA.md). A reversal
 * removes the live allocation and its obligation settlement and posts the inverse journal; this row
 * keeps what was undone, by whom, why and under which request key. One row per allocation at most.
 * No existing row is read or rewritten.
 */
final class Version007100Date20261220230000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('lfi_allocation_reversals')) {
            return null;
        }
        $t = $schema->createTable('lfi_allocation_reversals');
        $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
        $t->addColumn('space_id', 'integer', ['notnull' => true]);
        $t->addColumn('invoice_id', 'integer', ['notnull' => true]);
        $t->addColumn('allocation_id', 'integer', ['notnull' => true]);
        $t->addColumn('bank_account_id', 'integer', ['notnull' => true]);
        $t->addColumn('journal_id', 'integer', ['notnull' => true]);
        $t->addColumn('reversal_journal_id', 'integer', ['notnull' => true]);
        $t->addColumn('amount_minor', 'bigint', ['notnull' => true]);
        $t->addColumn('allocated_at', 'bigint', ['notnull' => true]);
        // The removed allocation's own request key: it stays spent after the reversal.
        $t->addColumn('allocation_key', 'string', ['notnull' => false, 'length' => 64]);
        $t->addColumn('allocation_hash', 'string', ['notnull' => false, 'length' => 64]);
        $t->addColumn('reason', 'string', ['notnull' => true, 'length' => 255]);
        $t->addColumn('operation_key', 'string', ['notnull' => true, 'length' => 64]);
        $t->addColumn('request_hash', 'string', ['notnull' => true, 'length' => 64]);
        $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
        $t->addColumn('created_at', 'bigint', ['notnull' => true]);
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['space_id', 'allocation_id'], 'lfiar_allocation');
        $t->addUniqueIndex(['space_id', 'operation_key'], 'lfiar_key');
        $t->addIndex(['space_id', 'invoice_id'], 'lfiar_invoice');
        $t->addIndex(['space_id', 'allocation_key'], 'lfiar_alloc_key');
        return $schema;
    }
}
