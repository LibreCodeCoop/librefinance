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
 * Account reporting nature and external code mappings (docs/SCHEMA.md).
 *
 * lf_accounts.nature is a nullable override: NULL keeps the nature derived from
 * the class, so existing accounts change meaning nowhere and no row is rewritten.
 * lf_account_mappings links an account to a code of a registered scheme for a
 * validity range; mappings never alter balances or postings.
 */
final class Version007500Date20261221040000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $changed = false;
        if ($schema->hasTable('lf_accounts')) {
            $accounts = $schema->getTable('lf_accounts');
            if (!$accounts->hasColumn('nature')) {
                $accounts->addColumn('nature', 'string', ['notnull' => false, 'length' => 16]);
                $changed = true;
            }
        }
        if (!$schema->hasTable('lf_account_mappings')) {
            $t = $schema->createTable('lf_account_mappings');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('account_id', 'integer', ['notnull' => true]);
            $t->addColumn('scheme', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('code', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('valid_from', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('valid_through', 'string', ['notnull' => false, 'length' => 10]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'account_id', 'scheme', 'valid_from'], 'lfam_acc_from');
            $t->addIndex(['space_id', 'scheme'], 'lfam_scheme');
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
