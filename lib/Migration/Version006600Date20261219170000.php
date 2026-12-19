<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Migration;

use Closure;
use OCA\LibreFinance\BackgroundJob\PixLiveJob;
use OCP\BackgroundJob\IJobList;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Additive tables for received Pix seen live (docs/SCHEMA.md): lfb_pix_received keeps each Pix the
 * bank's Pix API reported once per connection (never changed afterwards, except for the statement line
 * it is later tied to, at most one Pix per line), lfb_pix_poll the last poll outcome per connection.
 * The timed job is registered on upgrade; enabling auto sync registers it on clean installs.
 */
final class Version006600Date20261219170000 extends SimpleMigrationStep {
    public function __construct(private IJobList $jobs) {}

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfb_pix_received')) {
            $t = $schema->createTable('lfb_pix_received');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('connection_id', 'integer', ['notnull' => true]);
            $t->addColumn('bank_account_id', 'integer', ['notnull' => true]);
            $t->addColumn('end_to_end_id', 'string', ['notnull' => true, 'length' => 32]);
            $t->addColumn('txid', 'string', ['notnull' => false, 'length' => 35]);
            $t->addColumn('amount', 'bigint', ['notnull' => true]);
            $t->addColumn('received_at', 'bigint', ['notnull' => true]);
            $t->addColumn('booking_date', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('payer_name', 'string', ['notnull' => false, 'length' => 200]);
            $t->addColumn('transaction_id', 'integer', ['notnull' => false]);
            $t->addColumn('linked_at', 'bigint', ['notnull' => false]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['connection_id', 'end_to_end_id'], 'lfbpx_e2e');
            $t->addUniqueIndex(['transaction_id'], 'lfbpx_tx');
            $t->addIndex(['space_id', 'bank_account_id', 'received_at'], 'lfbpx_account');
            $t->addIndex(['space_id', 'connection_id', 'received_at'], 'lfbpx_conn');
        }
        if (!$schema->hasTable('lfb_pix_poll')) {
            $t = $schema->createTable('lfb_pix_poll');
            $t->addColumn('connection_id', 'integer', ['notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('last_success_at', 'bigint', ['notnull' => false]);
            $t->addColumn('last_failure_code', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('last_failure_at', 'bigint', ['notnull' => false]);
            $t->addColumn('updated_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['connection_id']);
        }
        return $schema;
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $this->jobs->add(PixLiveJob::class);
    }
}
