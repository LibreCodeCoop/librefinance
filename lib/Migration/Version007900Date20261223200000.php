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
 * Additive nullable lf_spaces.contact_recent_years: how many years without use
 * take a contact out of the opening selection lists. NULL keeps the default
 * (ContactUsageService::DEFAULT_YEARS), so no existing row is read or rewritten.
 */
final class Version007900Date20261223200000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_spaces')) {
            return null;
        }
        $table = $schema->getTable('lf_spaces');
        if ($table->hasColumn('contact_recent_years')) {
            return null;
        }
        $table->addColumn('contact_recent_years', 'smallint', ['notnull' => false]);
        return $schema;
    }
}
