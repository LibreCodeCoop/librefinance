<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Repetition rules for recurring titles and documents (docs/SCHEMA.md): frequency, interval,
 * end by count, date or never, lead days and, for documents, optional automatic issue.
 * Additive only: existing templates keep monthly-by-count semantics through the column
 * defaults (rec_interval NULL means step_months), and existing occurrences get their
 * generation date equal to their issue date.
 */
final class Version007300Date20261221040000 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {}

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $changed = false;
        foreach (['lfob_rec_templates', 'lfi_rec_templates'] as $name) {
            if (!$schema->hasTable($name)) {
                continue;
            }
            $t = $schema->getTable($name);
            $columns = [
                'frequency' => ['string', ['notnull' => true, 'length' => 8, 'default' => 'monthly']],
                'rec_interval' => ['integer', ['notnull' => false]],
                'limit_by' => ['string', ['notnull' => true, 'length' => 8, 'default' => 'count']],
                'until_on' => ['string', ['notnull' => false, 'length' => 10]],
                'lead_days' => ['integer', ['notnull' => true, 'default' => 0]],
                // First occurrence index not stored yet; 0 = every occurrence is stored.
                'next_index' => ['integer', ['notnull' => true, 'default' => 0]],
                'materialized_through' => ['string', ['notnull' => false, 'length' => 10]],
                // Why the window could not be extended; set until a resume or revision retries it.
                'extend_error' => ['string', ['notnull' => false, 'length' => 64]],
            ];
            if ($name === 'lfi_rec_templates') {
                $columns['auto_issue'] = ['smallint', ['notnull' => true, 'default' => 0]];
            }
            foreach ($columns as $column => [$type, $opts]) {
                if (!$t->hasColumn($column)) {
                    $t->addColumn($column, $type, $opts);
                    $changed = true;
                }
            }
            if (!$t->hasIndex($name === 'lfob_rec_templates' ? 'lfrt_extend' : 'lfi_rect_extend')) {
                $t->addIndex(['status', 'next_index'], $name === 'lfob_rec_templates' ? 'lfrt_extend' : 'lfi_rect_extend');
                $changed = true;
            }
        }
        foreach (['lfob_rec_occurrences' => 'lfro_gen', 'lfi_rec_occurrences' => 'lfi_reco_gen'] as $name => $index) {
            if (!$schema->hasTable($name)) {
                continue;
            }
            $t = $schema->getTable($name);
            if (!$t->hasColumn('generate_on')) {
                $t->addColumn('generate_on', 'string', ['notnull' => false, 'length' => 10]);
                $changed = true;
            }
            if ($name === 'lfi_rec_occurrences') {
                if (!$t->hasColumn('auto_issue_state')) {
                    // NULL: not requested; pending, issued or failed otherwise.
                    $t->addColumn('auto_issue_state', 'string', ['notnull' => false, 'length' => 12]);
                    $changed = true;
                }
                if (!$t->hasColumn('issue_error')) {
                    $t->addColumn('issue_error', 'string', ['notnull' => false, 'length' => 64]);
                    $changed = true;
                }
                if (!$t->hasColumn('draft_version')) {
                    // Version of the generated draft: automatic issue refuses a draft changed since.
                    $t->addColumn('draft_version', 'integer', ['notnull' => false]);
                    $changed = true;
                }
            }
            if (!$t->hasIndex($index)) {
                $t->addIndex(['status', 'generate_on'], $index);
                $changed = true;
            }
        }
        return $changed ? $schema : null;
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        foreach (['lfob_rec_occurrences' => 'issued_on', 'lfi_rec_occurrences' => 'issue_on'] as $table => $source) {
            $q = $this->db->getQueryBuilder();
            $q->update($table)
                ->set('generate_on', $source)
                ->where($q->expr()->isNull('generate_on'))
                ->executeStatement();
        }
    }
}
