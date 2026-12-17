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
 * Additive, durable source-payment history of an imported document
 * (docs/SCHEMA.md). One row per verified source payment transaction keeps its
 * booking date, direction, exact amount and account next to the origin-bound
 * document, independent of any retained capture. It is read-only history: it
 * is never an allocation, settlement or journal and never changes paid_minor,
 * the outstanding amount or a ledger balance. No existing row is read,
 * rewritten or backfilled and no prior migration is modified.
 */
final class Version005400Date20261215170000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfi_hist_payments')) {
            $t = $schema->createTable('lfi_hist_payments');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('invoice_id', 'integer', ['notnull' => true]);
            $t->addColumn('source_tx_id', 'string', ['notnull' => true, 'length' => 80]);
            $t->addColumn('booking_date', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('direction', 'string', ['notnull' => true, 'length' => 3]);
            $t->addColumn('amount_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('currency', 'string', ['notnull' => true, 'length' => 8]);
            $t->addColumn('scale', 'smallint', ['notnull' => true]);
            $t->addColumn('account_id', 'integer', ['notnull' => true]);
            // Verified source namespace evidence of the claim; never inferred.
            $t->addColumn('source_system', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('source_company_id', 'string', ['notnull' => true, 'length' => 128]);
            $t->addColumn('source_instance_id', 'string', ['notnull' => true, 'length' => 128]);
            $t->addColumn('claim_hash', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            // One source transaction of one verified namespace (system, company,
            // instance) is claimed by exactly one document per space; equal
            // transaction IDs of different instances never collide.
            $t->addUniqueIndex(['space_id', 'claim_hash'], 'lfihp_sp_claim');
            $t->addIndex(['space_id', 'source_tx_id'], 'lfihp_sp_tx');
            $t->addIndex(['space_id', 'invoice_id'], 'lfihp_sp_inv');
        }
        return $schema;
    }
}
