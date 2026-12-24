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

/** Equity account of the documents that were still open when accrual posting started. Additive. */
final class Version008000Date20261224130000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $t = $schema->getTable('lf_accrual_settings');
        if ($t->hasColumn('opening_account_id')) {
            return null;
        }
        $t->addColumn('opening_account_id', 'bigint', ['notnull' => false, 'unsigned' => true]);
        return $schema;
    }
}
