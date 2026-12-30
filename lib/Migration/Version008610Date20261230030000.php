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
 * Additive tables of budgets: one row per version of a yearly budget (lf_budgets) and one per planned month
 * of a category (lf_budget_lines). A month without a row has no budget, which is not a budget of zero.
 */
final class Version008610Date20261230030000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_budgets')) {
            $t = $schema->createTable('lf_budgets');
            $t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            // First of the twelve months, as Y-m.
            $t->addColumn('first_month', 'string', ['notnull' => true, 'length' => 7]);
            // Dimension the lines are divided by; 0 for a budget by category only.
            $t->addColumn('dimension_id', 'bigint', ['notnull' => true, 'unsigned' => true, 'default' => 0]);
            $t->addColumn('version', 'integer', ['notnull' => true]);
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 16]);
            // "draft:..." or "approved:..." with month and dimension: at most one of each. Null once replaced.
            $t->addColumn('state_key', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('label', 'string', ['notnull' => true, 'length' => 120]);
            $t->addColumn('currency', 'string', ['notnull' => true, 'length' => 3]);
            $t->addColumn('warn_percent', 'integer', ['notnull' => true]);
            $t->addColumn('revision', 'integer', ['notnull' => true, 'default' => 1]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->addColumn('approved_by', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('approved_at', 'bigint', ['notnull' => false]);
            $t->setPrimaryKey(['id'], 'lf_budget_pk');
            $t->addUniqueIndex(['space_id', 'first_month', 'dimension_id', 'version'], 'lf_budget_ver_uq');
            $t->addUniqueIndex(['space_id', 'state_key'], 'lf_budget_state_uq');
        }
        if (!$schema->hasTable('lf_budget_lines')) {
            $t = $schema->createTable('lf_budget_lines');
            $t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $t->addColumn('space_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('budget_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('category_id', 'bigint', ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('value_id', 'bigint', ['notnull' => true, 'unsigned' => true, 'default' => 0]);
            $t->addColumn('month', 'string', ['notnull' => true, 'length' => 7]);
            $t->addColumn('amount_minor', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id'], 'lf_budgetline_pk');
            $t->addUniqueIndex(['budget_id', 'category_id', 'value_id', 'month'], 'lf_budgetline_uq');
            $t->addIndex(['space_id', 'category_id'], 'lf_budgetline_cat_ix');
        }
        return $schema;
    }
}
