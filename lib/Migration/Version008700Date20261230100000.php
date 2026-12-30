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

/** Rules that suggest how to record a bank statement line. Nothing refers to them, so no existing row changes. */
final class Version008700Date20261230100000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if ($schema->hasTable('lfb_rules')) {
            return null;
        }
        $t = $schema->createTable('lfb_rules');
        $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
        $t->addColumn('space_id', 'integer', ['notnull' => true]);
        $t->addColumn('name', 'string', ['notnull' => true, 'length' => 120]);
        // Nullable as Nextcloud requires for booleans; the service always writes it.
        $t->addColumn('active', 'boolean', ['notnull' => false, 'default' => true]);
        $t->addColumn('position', 'integer', ['notnull' => true, 'default' => 0]);
        $t->addColumn('match_text', 'string', ['notnull' => false, 'length' => 160]);
        $t->addColumn('direction', 'string', ['notnull' => true, 'length' => 4]);
        $t->addColumn('bank_account_id', 'integer', ['notnull' => false]);
        $t->addColumn('amount_min', 'bigint', ['notnull' => false]);
        $t->addColumn('amount_max', 'bigint', ['notnull' => false]);
        $t->addColumn('category_id', 'integer', ['notnull' => false]);
        $t->addColumn('contact_id', 'integer', ['notnull' => false]);
        $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
        $t->addColumn('created_at', 'integer', ['notnull' => true]);
        $t->addColumn('updated_at', 'integer', ['notnull' => true]);
        $t->setPrimaryKey(['id']);
        $t->addIndex(['space_id', 'position', 'id'], 'lfb_rule_order');
        return $schema;
    }
}
