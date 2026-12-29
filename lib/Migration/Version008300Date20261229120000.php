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
 * a field without an owner app is a workspace field, as before. module_id is the module whose identity
 * reads and writes the values through FinanceApi (NULL: the owner app). An index on lf_custom_values
 * by field serves the custom field filters and the reads of one field.
 */
final class Version008300Date20261229120000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $table = $schema->getTable('lf_custom_fields');
        $columns = ['owner_app' => 64, 'section_label' => 100, 'applies_to' => 16, 'default_from' => 120,
            'module_id' => 64];
        $changed = false;
        foreach ($columns as $name => $length) {
            if (!$table->hasColumn($name)) {
                $table->addColumn($name, 'string', ['notnull' => false, 'length' => $length]);
                $changed = true;
            }
        }
        // Lists filtered by a field and FinanceApi reads of one field look values up by field.
        $values = $schema->getTable('lf_custom_values');
        if (!$values->hasIndex('lf_cv_field')) {
            $values->addIndex(['space_id', 'entity_kind', 'field_id', 'entity_id'], 'lf_cv_field');
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
