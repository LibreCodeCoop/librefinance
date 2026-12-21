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
 * Additive nullable lf_spaces.timezone: the IANA zone a space's business dates
 * are counted in (docs/DATES.md). NULL keeps the default (the owner's Nextcloud
 * time zone, then the instance's), so no existing row is read or rewritten.
 */
final class Version007600Date20261221130000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_spaces')) {
            return null;
        }
        $table = $schema->getTable('lf_spaces');
        if ($table->hasColumn('timezone')) {
            return null;
        }
        $table->addColumn('timezone', 'string', ['notnull' => false, 'length' => 64]);
        return $schema;
    }
}
