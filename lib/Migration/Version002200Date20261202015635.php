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
 * Additive authoritative origin identities for native commercial documents.
 * Nothing is backfilled and lfi_invoices is untouched: historical documents
 * simply have no row, which means their origin status is "unknown".
 */
final class Version002200Date20261202015635 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('lfi_origin_identities')) {
            return $schema;
        }
        $t = $schema->createTable('lfi_origin_identities');
        $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
        $t->addColumn('space_id', 'integer', ['notnull' => true]);
        $t->addColumn('source_namespace', 'string', ['notnull' => true, 'length' => 64]);
        $t->addColumn('source_company', 'string', ['notnull' => true, 'length' => 128]);
        $t->addColumn('resource', 'string', ['notnull' => true, 'length' => 32]);
        $t->addColumn('source_record_id', 'string', ['notnull' => true, 'length' => 128]);
        $t->addColumn('invoice_id', 'integer', ['notnull' => true]);
        $t->addColumn('recorded_by', 'string', ['notnull' => true, 'length' => 64]);
        $t->addColumn('created_at', 'integer', ['notnull' => true]);
        $t->setPrimaryKey(['id']);
        // One authoritative mapping per complete source identity in a workspace.
        $t->addUniqueIndex(['space_id', 'source_namespace', 'source_company', 'resource',
            'source_record_id'], 'lfi_origin_key');
        // A native document has at most one identity per source namespace and company.
        $t->addUniqueIndex(['space_id', 'invoice_id', 'source_namespace', 'source_company'],
            'lfi_origin_doc');
        return $schema;
    }
}
