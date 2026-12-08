<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Migration;

use Closure;
use OCA\LibreFinance\BackgroundJob\GenerateRecurringObligationsJob;
use OCP\BackgroundJob\IJobList;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Additive recurrence templates and occurrences for standalone obligations
 * (docs/SCHEMA.md). No existing row is read, rewritten or backfilled and no
 * payment, external operation key or fiscal authorization is copied. The
 * unique (template, version, index) key is the idempotence guard of the
 * native background job. The job is registered here, so install and upgrade
 * both enable it exactly once (IJobList::add ignores a registered job).
 */
final class Version003000Date20261208065900 extends SimpleMigrationStep {
    public function __construct(private IJobList $jobs) {}

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfob_rec_templates')) {
            $t = $schema->createTable('lfob_rec_templates');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('source_obligation_id', 'integer', ['notnull' => true]);
            // Equals source_obligation_id while the template is not stopped and NULL
            // afterwards, so a unique key allows one live template per source title.
            $t->addColumn('active_source_id', 'integer', ['notnull' => false]);
            $t->addColumn('version', 'integer', ['notnull' => true, 'default' => 1]);
            $t->addColumn('occurrence_count', 'integer', ['notnull' => true]);
            $t->addColumn('step_months', 'integer', ['notnull' => true]);
            $t->addColumn('end_of_month', 'string', ['notnull' => true, 'length' => 8]);
            $t->addColumn('effective_start', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('stop_on', 'string', ['notnull' => false, 'length' => 10]);
            $t->addColumn('paused', 'smallint', ['notnull' => true, 'default' => 0]);
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 12, 'default' => 'active']);
            // Immutable approved snapshot of the source title. Nothing about
            // payments, settlements, journals or fiscal documents is copied.
            $t->addColumn('kind', 'string', ['notnull' => true, 'length' => 12]);
            $t->addColumn('description', 'string', ['notnull' => true, 'length' => 255]);
            $t->addColumn('amount_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('currency', 'string', ['notnull' => true, 'length' => 3]);
            $t->addColumn('contact_id', 'integer', ['notnull' => false]);
            $t->addColumn('base_issued_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('base_due_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('last_run_at', 'integer', ['notnull' => false]);
            $t->addColumn('last_run_created', 'integer', ['notnull' => true, 'default' => 0]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->addColumn('updated_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['space_id', 'id'], 'lfrt_sp_id');
            $t->addUniqueIndex(['active_source_id'], 'lfrt_active_src');
            $t->addIndex(['status', 'paused', 'id'], 'lfrt_run');
        }
        if (!$schema->hasTable('lfob_rec_occurrences')) {
            $t = $schema->createTable('lfob_rec_occurrences');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('template_id', 'integer', ['notnull' => true]);
            $t->addColumn('template_version', 'integer', ['notnull' => true]);
            $t->addColumn('occurrence_index', 'integer', ['notnull' => true]);
            $t->addColumn('issued_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('due_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 12, 'default' => 'pending']);
            $t->addColumn('obligation_id', 'integer', ['notnull' => false]);
            $t->addColumn('blocked_reason', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('attempts', 'integer', ['notnull' => true, 'default' => 0]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->addColumn('updated_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['template_id', 'template_version', 'occurrence_index'], 'lfro_tpl_ver_idx');
            $t->addUniqueIndex(['template_id', 'template_version', 'issued_on'], 'lfro_tpl_ver_day');
            $t->addIndex(['space_id', 'template_id', 'id'], 'lfro_sp_tpl');
            $t->addIndex(['status', 'issued_on'], 'lfro_due');
        }
        return $schema;
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $this->jobs->add(GenerateRecurringObligationsJob::class);
    }
}
