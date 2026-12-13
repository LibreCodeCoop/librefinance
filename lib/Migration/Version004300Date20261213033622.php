<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Migration;

use Closure;
use OCA\LibreFinance\BackgroundJob\GenerateRecurringCommercialDocumentsJob;
use OCP\BackgroundJob\IJobList;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Additive approved recurring invoice and bill templates. A template row is
 * created only by an explicit approval and carries the approver, the approval
 * time, the party, currency, lines (including tax inputs) and schedule.
 * Occurrence rows hold the stable occurrence identity (template, index) behind
 * a unique key, so retries and concurrent workers can never create a second
 * draft. No existing invoice, ledger or balance row is read or rewritten.
 */
final class Version004300Date20261213033622 extends SimpleMigrationStep {
    public function __construct(private IJobList $jobs) {}

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $changed = false;
        if (!$schema->hasTable('lfi_rec_templates')) {
            $t = $schema->createTable('lfi_rec_templates');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('request_key', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('kind', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('contact_id', 'integer', ['notnull' => true]);
            $t->addColumn('currency', 'string', ['notnull' => true, 'length' => 8]);
            $t->addColumn('country', 'string', ['notnull' => true, 'length' => 2]);
            $t->addColumn('region', 'string', ['notnull' => false, 'length' => 32]);
            // JSON of the approved lines, including tax inputs, as validated at approval.
            $t->addColumn('lines_json', 'text', ['notnull' => true]);
            $t->addColumn('number_prefix', 'string', ['notnull' => true, 'length' => 16, 'default' => 'REC']);
            $t->addColumn('start_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('occurrence_count', 'smallint', ['notnull' => true]);
            $t->addColumn('step_months', 'smallint', ['notnull' => true]);
            $t->addColumn('end_of_month', 'string', ['notnull' => true, 'length' => 8]);
            $t->addColumn('due_days', 'smallint', ['notnull' => true, 'default' => 0]);
            // active, paused or stopped
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 16, 'default' => 'active']);
            $t->addColumn('approved_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('approved_at', 'integer', ['notnull' => true]);
            $t->addColumn('version', 'integer', ['notnull' => true, 'default' => 0]);
            $t->addColumn('updated_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'request_key'], 'lfi_rect_req');
            $t->addIndex(['space_id', 'status'], 'lfi_rect_scope');
            $changed = true;
        }
        if (!$schema->hasTable('lfi_rec_occurrences')) {
            $o = $schema->createTable('lfi_rec_occurrences');
            $o->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $o->addColumn('space_id', 'integer', ['notnull' => true]);
            $o->addColumn('template_id', 'integer', ['notnull' => true]);
            $o->addColumn('occurrence_index', 'smallint', ['notnull' => true]);
            $o->addColumn('issue_on', 'string', ['notnull' => true, 'length' => 10]);
            $o->addColumn('due_on', 'string', ['notnull' => true, 'length' => 10]);
            // pending, claimed, created, blocked or cancelled
            $o->addColumn('status', 'string', ['notnull' => true, 'length' => 16, 'default' => 'pending']);
            // Exact total approved for this date; a tax change blocks instead of drifting.
            $o->addColumn('expected_total_minor', 'bigint', ['notnull' => true]);
            $o->addColumn('invoice_id', 'integer', ['notnull' => false]);
            $o->addColumn('attempts', 'integer', ['notnull' => true, 'default' => 0]);
            $o->addColumn('blocked_reason', 'string', ['notnull' => false, 'length' => 64]);
            $o->addColumn('created_at', 'integer', ['notnull' => true]);
            $o->addColumn('updated_at', 'integer', ['notnull' => true]);
            $o->setPrimaryKey(['id']);
            $o->addUniqueIndex(['template_id', 'occurrence_index'], 'lfi_reco_key');
            $o->addIndex(['status', 'issue_on'], 'lfi_reco_due');
            $changed = true;
        }
        return $changed ? $schema : null;
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $this->jobs->add(GenerateRecurringCommercialDocumentsJob::class);
    }
}
