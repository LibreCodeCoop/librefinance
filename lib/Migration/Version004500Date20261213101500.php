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

/** Private staging for a consistent historical capture. No ledger or origin mapping is written here. */
final class Version004500Date20261213101500 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $run = $schema->createTable('lfm_stage_runs');
        $run->addColumn('id', 'string', ['notnull' => true, 'length' => 32]);
        $run->addColumn('space_id', 'integer', ['notnull' => true]);
        $run->addColumn('actor_uid', 'string', ['notnull' => true, 'length' => 64]);
        $run->addColumn('source_system', 'string', ['notnull' => true, 'length' => 24]);
        $run->addColumn('instance_id', 'string', ['notnull' => true, 'length' => 128]);
        $run->addColumn('source_company_id', 'string', ['notnull' => true, 'length' => 64]);
        $run->addColumn('cutoff', 'string', ['notnull' => true, 'length' => 20]);
        $run->addColumn('resources_json', 'text', ['notnull' => true]);
        $run->addColumn('unavailable_json', 'text', ['notnull' => true]);
        $run->addColumn('counts_json', 'text', ['notnull' => false]);
        $run->addColumn('state', 'string', ['notnull' => true, 'length' => 16]);
        $run->addColumn('next_page', 'bigint', ['notnull' => true]);
        $run->addColumn('row_count', 'bigint', ['notnull' => true]);
        $run->addColumn('verified_through', 'bigint', ['notnull' => true]);
        $run->addColumn('chain_sha', 'string', ['notnull' => true, 'length' => 64]);
        $run->addColumn('created_at', 'bigint', ['notnull' => true]);
        $run->setPrimaryKey(['id']);
        $run->addIndex(['space_id', 'actor_uid'], 'lfm_stage_owner');

        $pages = $schema->createTable('lfm_stage_pages');
        $pages->addColumn('run_id', 'string', ['notnull' => true, 'length' => 32]);
        $pages->addColumn('sequence', 'bigint', ['notnull' => true]);
        $pages->addColumn('chunk_key', 'string', ['notnull' => true, 'length' => 64]);
        $pages->addColumn('descriptor_sha', 'string', ['notnull' => true, 'length' => 64]);
        $pages->setPrimaryKey(['run_id', 'sequence']);
        $pages->addUniqueIndex(['run_id', 'chunk_key'], 'lfm_stage_chunk');

        $rows = $schema->createTable('lfm_stage_rows');
        $rows->addColumn('run_id', 'string', ['notnull' => true, 'length' => 32]);
        $rows->addColumn('ordinal', 'bigint', ['notnull' => true]);
        $rows->addColumn('resource', 'string', ['notnull' => true, 'length' => 64]);
        $rows->addColumn('source_id', 'string', ['notnull' => true, 'length' => 128]);
        $rows->addColumn('record_key', 'string', ['notnull' => true, 'length' => 64]);
        $rows->addColumn('body_sha', 'string', ['notnull' => true, 'length' => 64]);
        $rows->addColumn('body_bytes', 'integer', ['notnull' => true]);
        $rows->addColumn('body', 'text', ['notnull' => true, 'length' => 1048576]);
        $rows->setPrimaryKey(['run_id', 'ordinal']);
        $rows->addUniqueIndex(['run_id', 'record_key'], 'lfm_stage_record');
        $rows->addIndex(['run_id', 'resource', 'ordinal'], 'lfm_stage_resource');

        // Index reference evidence as it arrives; the mapper can resolve
        // children on later pages without scanning the captured collection.
        $refs = $schema->createTable('lfm_stage_refs');
        $refs->addColumn('run_id', 'string', ['notnull' => true, 'length' => 32]);
        $refs->addColumn('from_ordinal', 'bigint', ['notnull' => true]);
        $refs->addColumn('ref_index', 'smallint', ['notnull' => true]);
        $refs->addColumn('target_key', 'string', ['notnull' => true, 'length' => 64]);
        $refs->addColumn('source_resource', 'string', ['notnull' => true, 'length' => 64]);
        $refs->addColumn('role', 'string', ['notnull' => true, 'length' => 64]);
        $refs->addColumn('relation_type', 'string', ['notnull' => true, 'length' => 16]);
        $refs->setPrimaryKey(['run_id', 'from_ordinal', 'ref_index']);
        $refs->addIndex(['run_id', 'target_key', 'source_resource', 'relation_type'], 'lfm_stage_ref_target');
        return $schema;
    }
}
