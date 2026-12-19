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
 * Additive portal uploads (docs/SCHEMA.md): a file a portal account sent for one document of its granted
 * contact, waiting for the finance team to accept or reject it. The file itself is ordinary evidence of the
 * document; this row only records who sent it and the review. Nothing existing is rewritten. No foreign key.
 */
final class Version006100Date20261219020000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_portal_uploads')) {
            $t = $schema->createTable('lf_portal_uploads');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('invoice_id', 'integer', ['notnull' => true]);
            $t->addColumn('evidence_id', 'string', ['notnull' => true, 'length' => 96]);
            $t->addColumn('uid', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->addColumn('reviewed_by', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('reviewed_at', 'bigint', ['notnull' => false]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'evidence_id'], 'lf_pu_evidence');
            $t->addIndex(['space_id', 'status'], 'lf_pu_status');
        }
        return $schema;
    }
}
