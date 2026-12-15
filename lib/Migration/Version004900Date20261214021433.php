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
 * Additive append-only customer/supplier identity snapshot captured when a
 * document is issued (issue #445). The table is created empty: no row is
 * backfilled from lf_contacts, so documents issued before this migration keep
 * the explicit status "unknown". The unique (space_id, invoice_id) key lets at
 * most one issue transaction record the identity of a document. contact_id is
 * the stable reference and is deliberately not a foreign key, so archiving a
 * contact never alters or removes the snapshot.
 */
final class Version004900Date20261214021433 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('lfi_party_snapshots')) {
            return null;
        }
        $t = $schema->createTable('lfi_party_snapshots');
        $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
        $t->addColumn('space_id', 'integer', ['notnull' => true]);
        $t->addColumn('invoice_id', 'integer', ['notnull' => true]);
        $t->addColumn('contact_id', 'integer', ['notnull' => true]);
        $t->addColumn('snapshot_version', 'integer', ['notnull' => true]);
        $t->addColumn('identity', 'text', ['notnull' => true]);
        $t->addColumn('content_hash', 'string', ['notnull' => true, 'length' => 64]);
        $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
        $t->addColumn('created_at', 'integer', ['notnull' => true]);
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['space_id', 'invoice_id'], 'lfi_ps_invoice');
        $t->addIndex(['space_id', 'contact_id'], 'lfi_ps_contact');
        return $schema;
    }
}
