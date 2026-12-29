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
 * Activity of an account in the cash flow statement (docs/SCHEMA.md).
 *
 * lf_accounts.cash_flow_activity is nullable: NULL is an operating activity,
 * so no existing row is rewritten. It never alters balances or postings.
 */
final class Version008500Date20261229190000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_accounts')) {
            return null;
        }
        $accounts = $schema->getTable('lf_accounts');
        if ($accounts->hasColumn('cash_flow_activity')) {
            return null;
        }
        $accounts->addColumn('cash_flow_activity', 'string', ['notnull' => false, 'length' => 16]);
        return $schema;
    }
}
