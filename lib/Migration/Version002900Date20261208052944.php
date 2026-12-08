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
 * Additive posting dimension allocations (docs/SCHEMA.md). A new append-only
 * table lf_posting_allocations; no existing journal, posting, category or
 * dimension row is read, rewritten or backfilled, so historical postings stay
 * unallocated. Each row carries an immutable snapshot of the dimension
 * value code, label and revision at allocation time.
 */
final class Version002900Date20261208052944 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_posting_allocations')) {
            $t = $schema->createTable('lf_posting_allocations');
            $t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('journal_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('posting_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('definition_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('value_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('amount_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('definition_code', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('value_code', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('value_label', 'string', ['notnull' => true, 'length' => 200]);
            $t->addColumn('value_revision', 'integer', ['notnull' => true]);
            $t->addColumn('reversal_of_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true, 'default' => 0]);
            $t->setPrimaryKey(['id']);
            // One allocation per posting and dimension value: backs idempotent replay.
            $t->addUniqueIndex(['posting_id', 'value_id'], 'lf_palloc_pv_uq');
            // A reversal row opposes exactly one original allocation.
            $t->addUniqueIndex(['reversal_of_id'], 'lf_palloc_rev_uq');
            $t->addIndex(['space_id', 'id'], 'lf_palloc_space_idx');
            $t->addIndex(['space_id', 'posting_id'], 'lf_palloc_post_idx');
            $t->addIndex(['space_id', 'journal_id'], 'lf_palloc_jrnl_idx');
            $t->addIndex(['space_id', 'value_id', 'id'], 'lf_palloc_value_idx');
        }
        return $schema;
    }
}
