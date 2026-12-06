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
 * Additive account hierarchy. Every existing account becomes a postable leaf
 * without a parent; no row, amount or reference is rewritten.
 */
final class Version002600Date20261206193142 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_accounts')) {
            return null;
        }
        $table = $schema->getTable('lf_accounts');
        $changed = false;
        if (!$table->hasColumn('kind')) {
            $table->addColumn('kind', 'string', ['notnull' => true, 'length' => 8, 'default' => 'leaf']);
            $changed = true;
        }
        if (!$table->hasColumn('parent_id')) {
            $table->addColumn('parent_id', 'integer', ['notnull' => false]);
            $changed = true;
        }
        if (!$table->hasIndex('lf_a_sp_parent')) {
            $table->addIndex(['space_id', 'parent_id'], 'lf_a_sp_parent');
            $changed = true;
        }
        // Optional client idempotency token of an account creation, kept apart from the account
        // row so that deleting the account cannot make a late retry create a second one. The
        // request hash is the SHA-256 fingerprint of the normalized create request.
        if (!$schema->hasTable('lf_acct_requests')) {
            $requests = $schema->createTable('lf_acct_requests');
            $requests->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $requests->addColumn('space_id', 'bigint', ['notnull' => true]);
            $requests->addColumn('client_request_id', 'string', ['notnull' => true, 'length' => 64]);
            $requests->addColumn('request_hash', 'string', ['notnull' => true, 'length' => 64]);
            $requests->addColumn('account_id', 'bigint', ['notnull' => true]);
            $requests->addColumn('created_at', 'bigint', ['notnull' => true]);
            $requests->setPrimaryKey(['id']);
            $requests->addUniqueIndex(['space_id', 'client_request_id'], 'lf_ar_sp_req');
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
