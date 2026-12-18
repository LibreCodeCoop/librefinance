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
 * Additive payment receipt numbers (docs/SCHEMA.md): one immutable number per posted cash journal,
 * assigned by the server from a per-workspace series (optionally restarted every year), and the
 * workspace number format. Nothing existing is rewritten or backfilled. No foreign key or cascade.
 */
final class Version005800Date20261218190000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_receipt_formats')) {
            $t = $schema->createTable('lf_receipt_formats');
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('format', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('yearly_reset', 'smallint', ['notnull' => true, 'default' => 1]);
            $t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('updated_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['space_id']);
        }
        if (!$schema->hasTable('lf_receipt_series')) {
            $t = $schema->createTable('lf_receipt_series');
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('period', 'string', ['notnull' => true, 'length' => 4]);
            $t->addColumn('next_seq', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['space_id', 'period']);
        }
        if (!$schema->hasTable('lf_receipt_numbers')) {
            $t = $schema->createTable('lf_receipt_numbers');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('journal_id', 'integer', ['notnull' => true]);
            $t->addColumn('period', 'string', ['notnull' => true, 'length' => 4]);
            $t->addColumn('seq', 'bigint', ['notnull' => true]);
            $t->addColumn('number', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('origin', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'journal_id'], 'lfrcpt_journal');
            $t->addUniqueIndex(['space_id', 'period', 'seq'], 'lfrcpt_seq');
        }
        return $schema;
    }
}
