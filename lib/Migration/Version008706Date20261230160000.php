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

/** Electronic invoices received from suppliers, with the original file. Additive. */
final class Version008706Date20261230160000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfi_received')) {
            $t = $schema->createTable('lfi_received');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('access_key', 'string', ['notnull' => true, 'length' => 44]);
            $t->addColumn('model', 'string', ['notnull' => true, 'length' => 2]);
            $t->addColumn('series', 'integer', ['notnull' => true]);
            $t->addColumn('number', 'integer', ['notnull' => true]);
            $t->addColumn('issued_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('issuer_tax_id', 'string', ['notnull' => true, 'length' => 14]);
            $t->addColumn('issuer_name', 'string', ['notnull' => true, 'length' => 160]);
            $t->addColumn('total_minor', 'bigint', ['notnull' => true]);
            // The files exactly as sent, in base64: an XML may declare any encoding.
            $t->addColumn('original', 'text', ['notnull' => true]);
            $t->addColumn('original_hash', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('cancel_original', 'text', ['notnull' => false]);
            $t->addColumn('cancelled_at', 'integer', ['notnull' => false]);
            $t->addColumn('cancelled_by', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('invoice_id', 'integer', ['notnull' => false]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'access_key'], 'lfi_received_key');
        }
        return $schema;
    }
}
