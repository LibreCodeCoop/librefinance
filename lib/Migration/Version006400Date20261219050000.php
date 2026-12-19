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
 * Additive table of journals posted by an extension module through FinanceApi::postModuleJournals
 * (docs/SCHEMA.md, docs/MODULES.md): one row per journal, keyed by the module, its idempotency key and the
 * journal's sequence number in the request, with the request hash that decides a replay and, once voided,
 * the reversal journal. Never deleted or backfilled; no foreign key or cascade. Existing journals get no row.
 */
final class Version006400Date20261219050000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('lf_module_journals')) {
            return null;
        }
        $t = $schema->createTable('lf_module_journals');
        $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
        $t->addColumn('space_id', 'integer', ['notnull' => true]);
        $t->addColumn('module_id', 'string', ['notnull' => true, 'length' => 64]);
        $t->addColumn('op_key', 'string', ['notnull' => true, 'length' => 64]);
        $t->addColumn('request_hash', 'string', ['notnull' => true, 'length' => 64]);
        $t->addColumn('seq', 'integer', ['notnull' => true]);
        $t->addColumn('journal_id', 'integer', ['notnull' => true]);
        $t->addColumn('reference', 'string', ['notnull' => false, 'length' => 80]);
        $t->addColumn('reversal_journal_id', 'integer', ['notnull' => false]);
        $t->addColumn('void_reason', 'string', ['notnull' => false, 'length' => 255]);
        $t->addColumn('voided_by', 'string', ['notnull' => false, 'length' => 64]);
        $t->addColumn('voided_at', 'bigint', ['notnull' => false]);
        $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
        $t->addColumn('created_at', 'bigint', ['notnull' => true]);
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['space_id', 'module_id', 'op_key', 'seq'], 'lfmj_key');
        $t->addUniqueIndex(['space_id', 'journal_id'], 'lfmj_journal');
        return $schema;
    }
}
