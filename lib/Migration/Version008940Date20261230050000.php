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

/** Commissions of salespeople (docs/COMMISSIONS.md): rules, who is paid, closed months and their lines. */
final class Version008940Date20261230050000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $changed = false;
        if (!$schema->hasTable('lf_commission_settings')) {
            $t = $schema->createTable('lf_commission_settings');
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            // The invoice field that says who sold.
            $t->addColumn('field_id', 'integer', ['notnull' => true]);
            $t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('updated_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['space_id'], 'lf_comset_pk');
            $changed = true;
        }
        if (!$schema->hasTable('lf_commission_people')) {
            $t = $schema->createTable('lf_commission_people');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            // JSON of the field value, as lf_custom_values keeps it, and its SHA-256 for the index.
            $t->addColumn('value_json', 'text', ['notnull' => true]);
            $t->addColumn('value_hash', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('contact_id', 'integer', ['notnull' => false]);
            $t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('updated_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id'], 'lf_comppl_pk');
            $t->addUniqueIndex(['space_id', 'value_hash'], 'lf_comppl_value');
            $changed = true;
        }
        if (!$schema->hasTable('lf_commission_rules')) {
            $t = $schema->createTable('lf_commission_rules');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('value_json', 'text', ['notnull' => false]);
            $t->addColumn('product', 'string', ['notnull' => false, 'length' => 255]);
            // invoiced or received
            $t->addColumn('basis', 'string', ['notnull' => true, 'length' => 8]);
            // Hundredths of one percent.
            $t->addColumn('rate_bps', 'integer', ['notnull' => true]);
            $t->addColumn('starts_month', 'string', ['notnull' => true, 'length' => 7]);
            $t->addColumn('ends_month', 'string', ['notnull' => false, 'length' => 7]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id'], 'lf_comrule_pk');
            $t->addIndex(['space_id'], 'lf_comrule_space');
            $changed = true;
        }
        if (!$schema->hasTable('lf_commission_closings')) {
            $t = $schema->createTable('lf_commission_closings');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('month', 'string', ['notnull' => true, 'length' => 7]);
            $t->addColumn('value_json', 'text', ['notnull' => true]);
            $t->addColumn('value_hash', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('label', 'string', ['notnull' => true, 'length' => 255]);
            $t->addColumn('contact_id', 'integer', ['notnull' => false]);
            $t->addColumn('carry_in_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('lines_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('obligation_id', 'integer', ['notnull' => false]);
            $t->addColumn('closed_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('closed_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id'], 'lf_comclose_pk');
            $t->addUniqueIndex(['space_id', 'month', 'value_hash'], 'lf_comclose_once');
            $changed = true;
        }
        if (!$schema->hasTable('lf_commission_lines')) {
            $t = $schema->createTable('lf_commission_lines');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('closing_id', 'integer', ['notnull' => true]);
            // sale or adjustment
            $t->addColumn('kind', 'string', ['notnull' => true, 'length' => 10]);
            // inv:<invoice> or pay:<allocation>
            $t->addColumn('source', 'string', ['notnull' => true, 'length' => 24]);
            $t->addColumn('source_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('invoice_id', 'integer', ['notnull' => true]);
            $t->addColumn('invoice_number', 'string', ['notnull' => true, 'length' => 80]);
            $t->addColumn('line_no', 'integer', ['notnull' => true]);
            $t->addColumn('product', 'string', ['notnull' => true, 'length' => 255]);
            $t->addColumn('rule_id', 'integer', ['notnull' => true]);
            $t->addColumn('basis', 'string', ['notnull' => true, 'length' => 8]);
            $t->addColumn('rate_bps', 'integer', ['notnull' => true]);
            $t->addColumn('base_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('commission_minor', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id'], 'lf_comline_pk');
            // A sale is commissioned once, and taken back at most once.
            $t->addUniqueIndex(['space_id', 'source', 'line_no', 'kind'], 'lf_comline_once');
            $t->addIndex(['closing_id'], 'lf_comline_closing');
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
