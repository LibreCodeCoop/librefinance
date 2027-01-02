<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Which events a workspace publishes to Nextcloud Flow and webhooks, and how far they were read. Additive. */
final class Version008801Date20261230110000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('lfe_settings')) {
            return null;
        }
        $t = $schema->createTable('lfe_settings');
        $t->addColumn('space_id', Types::INTEGER, ['notnull' => true]);
        // {"invoice.issued": <Unix time at which it was turned on>, ...}
        $t->addColumn('events', Types::TEXT, ['notnull' => true]);
        // Last audit row read from each table, and the last due date announced.
        $t->addColumn('cursors', Types::TEXT, ['notnull' => true]);
        $t->addColumn('updated_by', Types::STRING, ['notnull' => true, 'length' => 64]);
        $t->addColumn('updated_at', Types::BIGINT, ['notnull' => true]);
        $t->setPrimaryKey(['space_id'], 'lfe_set_pk');
        return $schema;
    }
}
