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
 * Additive preservation of imported statement sources. A row stores only
 * identifiers, the SHA-256 of the exact submitted bytes and the evidence link;
 * never a byte, path or name. A correction is a new row (kind=correction) that
 * points at the source it supersedes. lfb_transactions.source_id is nullable
 * and set only for imports done after this change: earlier rows keep NULL and
 * are reported as source_unpreserved, never as verified. Nothing is backfilled
 * and no existing value changes.
 */
final class Version002600Date20261206234005 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $changed = false;
        if (!$schema->hasTable('lfb_statement_sources')) {
            $t = $schema->createTable('lfb_statement_sources');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('bank_account_id', 'integer', ['notnull' => true]);
            $t->addColumn('source_id', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('evidence_id', 'string', ['notnull' => true, 'length' => 96]);
            $t->addColumn('sha256', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('format', 'string', ['notnull' => true, 'length' => 8]);
            $t->addColumn('row_count', 'integer', ['notnull' => true]);
            $t->addColumn('kind', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('supersedes_source_id', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'source_id'], 'lfb_src_key');
            $t->addIndex(['space_id', 'bank_account_id'], 'lfb_src_acc');
            $changed = true;
        }
        if ($schema->hasTable('lfb_transactions')) {
            $tx = $schema->getTable('lfb_transactions');
            if (!$tx->hasColumn('source_id')) {
                $tx->addColumn('source_id', 'string', ['notnull' => false, 'length' => 64]);
                $changed = true;
            }
        }
        return $changed ? $schema : null;
    }
}
