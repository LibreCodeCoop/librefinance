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

/** Public catalog page, the items chosen for it and the image of an item. Additive: no page exists and no item is published. */
final class Version008707Date20261230170000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfcat_pages')) {
            $t = $schema->createTable('lfcat_pages');
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            // Nullable as Nextcloud requires for booleans; the service always writes them.
            $t->addColumn('enabled', 'boolean', ['notnull' => false, 'default' => false]);
            $t->addColumn('token', 'string', ['notnull' => false, 'length' => 32]);
            $t->addColumn('title', 'string', ['notnull' => true, 'length' => 120]);
            $t->addColumn('contact_kind', 'string', ['notnull' => true, 'length' => 8]);
            $t->addColumn('contact_value', 'string', ['notnull' => false, 'length' => 190]);
            $t->addColumn('show_prices', 'boolean', ['notnull' => false, 'default' => false]);
            $t->addColumn('logo_company_id', 'integer', ['notnull' => false]);
            $t->addColumn('published_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('updated_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['space_id']);
            $t->addUniqueIndex(['token'], 'lfcat_page_token');
        }
        if (!$schema->hasTable('lfcat_items')) {
            $t = $schema->createTable('lfcat_items');
            $t->addColumn('item_id', 'integer', ['notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            // Names the image of the item to a visitor, instead of its internal identifier.
            $t->addColumn('public_ref', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('published_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('published_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['item_id']);
            $t->addUniqueIndex(['space_id', 'public_ref'], 'lfcat_item_ref');
        }
        $items = $schema->getTable('lf_items');
        if (!$items->hasColumn('logo_version')) {
            $items->addColumn('logo_version', 'integer', ['notnull' => false]);
        }
        return $schema;
    }
}
