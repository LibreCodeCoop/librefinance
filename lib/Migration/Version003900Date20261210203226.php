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
 * Optional provider account binding (issue #387). Adds one nullable, bounded,
 * non-secret `provider_account_ref` column to lfb_connections. Existing
 * connections keep NULL (legacy, no binding); no row is read, rewritten or
 * deleted. Idempotent: a repeated run finds the column and changes nothing.
 */
final class Version003900Date20261210203226 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfb_connections')) {
            return null;
        }
        $table = $schema->getTable('lfb_connections');
        if ($table->hasColumn('provider_account_ref')) {
            return null;
        }
        $table->addColumn('provider_account_ref', 'string', ['notnull' => false, 'length' => 20]);
        return $schema;
    }
}
