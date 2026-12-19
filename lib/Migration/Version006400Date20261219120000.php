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
 * Additive table of Pix refund requests (docs/SCHEMA.md): one row per user request, written before
 * the provider is called, keyed by the connection and the caller's request key (a double submit
 * replays the same row) and by the refund id sent to the bank. Rows are never deleted.
 */
final class Version006400Date20261219120000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfb_pix_refunds')) {
            $t = $schema->createTable('lfb_pix_refunds');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('connection_id', 'integer', ['notnull' => true]);
            $t->addColumn('end_to_end_id', 'string', ['notnull' => true, 'length' => 32]);
            $t->addColumn('refund_id', 'string', ['notnull' => true, 'length' => 35]);
            $t->addColumn('request_key', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('amount', 'bigint', ['notnull' => true]);
            $t->addColumn('description', 'string', ['notnull' => true, 'length' => 140]);
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('failure_code', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('return_id', 'string', ['notnull' => false, 'length' => 40]);
            $t->addColumn('requested_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->addColumn('updated_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['connection_id', 'request_key'], 'lfbpr_key');
            $t->addUniqueIndex(['connection_id', 'refund_id'], 'lfbpr_refund');
            $t->addIndex(['space_id', 'connection_id', 'end_to_end_id'], 'lfbpr_pix');
        }
        return $schema;
    }
}
