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
 * Additive portal grants (docs/SCHEMA.md): a Nextcloud account (guest or regular) that may see, through the
 * portal, only the documents of one contact of one workspace. A grant is not a workspace membership: it
 * opens nothing else. Nothing existing is rewritten. No foreign key or cascade.
 */
final class Version006000Date20261219010000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_portal_grants')) {
            $t = $schema->createTable('lf_portal_grants');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('uid', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('contact_id', 'integer', ['notnull' => true]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'uid', 'contact_id'], 'lf_pg_grant');
            $t->addIndex(['uid'], 'lf_pg_uid');
        }
        return $schema;
    }
}
