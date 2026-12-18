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
 * Additive file layouts (docs/SCHEMA.md): per workspace and file kind, the path template (placeholders;
 * each "/" is a folder, the last segment the file name) and the Nextcloud root folder (file id) where
 * files of that kind are written. A missing row means the built-in default template and no root folder.
 * Nothing existing is rewritten. No foreign key or cascade.
 */
final class Version005900Date20261218200000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_file_layouts')) {
            $t = $schema->createTable('lf_file_layouts');
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('kind', 'string', ['notnull' => true, 'length' => 32]);
            $t->addColumn('template', 'string', ['notnull' => true, 'length' => 255]);
            $t->addColumn('root_file_id', 'bigint', ['notnull' => false]);
            $t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('updated_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['space_id', 'kind']);
        }
        return $schema;
    }
}
