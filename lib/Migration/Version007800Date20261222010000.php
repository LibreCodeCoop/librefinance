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

/** Additive nullable lf_contacts.user_id: the contact's own Nextcloud account, whose photo represents it. */
final class Version007800Date20261222010000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_contacts')) {
            return null;
        }
        $table = $schema->getTable('lf_contacts');
        if ($table->hasColumn('user_id')) {
            return null;
        }
        $table->addColumn('user_id', 'string', ['notnull' => false, 'length' => 64]);
        return $schema;
    }
}
