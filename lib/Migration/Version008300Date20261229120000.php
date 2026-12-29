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
 * Custom fields that a module app owns (RegisterModuleFieldsEvent): the owner app, the heading of the
 * module's fields, where the field applies and where its default comes from. Additive and nullable:
 * a field without an owner app is a workspace field, as before.
 */
final class Version008300Date20261229120000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $table = $schema->getTable('lf_custom_fields');
        if ($table->hasColumn('owner_app')) {
            return null;
        }
        $table->addColumn('owner_app', 'string', ['notnull' => false, 'length' => 64]);
        $table->addColumn('section_label', 'string', ['notnull' => false, 'length' => 100]);
        $table->addColumn('applies_to', 'string', ['notnull' => false, 'length' => 16]);
        $table->addColumn('default_from', 'string', ['notnull' => false, 'length' => 120]);
        return $schema;
    }
}
