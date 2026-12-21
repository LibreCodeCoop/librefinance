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

/** Additive nullable lf_contacts.logo_version: set while the contact has a logo or photo. */
final class Version007700Date20261221220000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_contacts')) {
            return null;
        }
        $table = $schema->getTable('lf_contacts');
        if ($table->hasColumn('logo_version')) {
            return null;
        }
        $table->addColumn('logo_version', 'integer', ['notnull' => false]);
        return $schema;
    }
}
