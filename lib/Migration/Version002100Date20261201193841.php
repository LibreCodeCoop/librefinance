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
 * Additive catalog item unit and separate sale/purchase price columns
 * (mapping catalog-item-pricing.v1). Existing rows keep NULL, meaning
 * "missing"; the legacy unit_price_minor is neither modified nor copied.
 */
final class Version002100Date20261201193841 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $table = $schema->getTable('lf_items');
        $columns = [
            'unit_code' => ['string', ['notnull' => false, 'length' => 16]],
            'unit_label' => ['string', ['notnull' => false, 'length' => 40]],
            'sale_price_minor' => ['bigint', ['notnull' => false]],
            'purchase_price_minor' => ['bigint', ['notnull' => false]],
        ];
        foreach ($columns as $name => [$type, $columnOptions]) {
            if (!$table->hasColumn($name)) {
                $table->addColumn($name, $type, $columnOptions);
            }
        }
        return $schema;
    }
}
