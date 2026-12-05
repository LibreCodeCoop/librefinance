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
 * Additive financial evidence references. A row binds one workspace, one
 * explicit subject and one Nextcloud file ID to an immutable version
 * identifier and SHA-256. No file path, name or byte is ever stored. Rows are
 * immutable except state and revoked_at. Nothing is backfilled and no existing
 * table is touched, so historical financial records are unaffected.
 */
final class Version002500Date20261205155108 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('lf_evidence')) {
            return $schema;
        }
        $t = $schema->createTable('lf_evidence');
        $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
        $t->addColumn('space_id', 'integer', ['notnull' => true]);
        $t->addColumn('evidence_id', 'string', ['notnull' => true, 'length' => 96]);
        $t->addColumn('subject_type', 'string', ['notnull' => true, 'length' => 96]);
        $t->addColumn('subject_id', 'string', ['notnull' => true, 'length' => 96]);
        $t->addColumn('file_id', 'bigint', ['notnull' => true]);
        $t->addColumn('version_id', 'string', ['notnull' => true, 'length' => 96]);
        $t->addColumn('sha256', 'string', ['notnull' => true, 'length' => 64]);
        $t->addColumn('kind', 'string', ['notnull' => true, 'length' => 16]);
        $t->addColumn('derivative_id', 'string', ['notnull' => false, 'length' => 96]);
        $t->addColumn('state', 'string', ['notnull' => true, 'length' => 16, 'default' => 'active']);
        $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
        $t->addColumn('created_at', 'integer', ['notnull' => true]);
        $t->addColumn('revoked_at', 'integer', ['notnull' => false]);
        $t->setPrimaryKey(['id']);
        // An evidence ID is unique inside its workspace; it never resolves across workspaces.
        $t->addUniqueIndex(['space_id', 'evidence_id'], 'lf_ev_key');
        $t->addIndex(['space_id', 'subject_type', 'subject_id'], 'lf_ev_subject');
        return $schema;
    }
}
