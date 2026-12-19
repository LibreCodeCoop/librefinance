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
 * Additive table of bills created by an extension module through FinanceApi::createModuleBills
 * (docs/SCHEMA.md, docs/MODULES.md): one row per document, keyed by the module, its idempotency key and
 * the bill's sequence number in the request, with the request hash that decides a replay. Never rewritten,
 * backfilled or deleted; no foreign key or cascade. Existing documents get no row.
 */
final class Version006300Date20261219040000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfi_module_docs')) {
            $t = $schema->createTable('lfi_module_docs');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('module_id', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('op_key', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('request_hash', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('seq', 'integer', ['notnull' => true]);
            $t->addColumn('invoice_id', 'integer', ['notnull' => true]);
            $t->addColumn('reference', 'string', ['notnull' => false, 'length' => 80]);
            $t->addColumn('notes', 'text', ['notnull' => false]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'module_id', 'op_key', 'seq'], 'lfimd_key');
            $t->addUniqueIndex(['space_id', 'invoice_id'], 'lfimd_doc');
        }
        return $schema;
    }
}
