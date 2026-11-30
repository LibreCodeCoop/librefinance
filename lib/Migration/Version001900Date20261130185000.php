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

final class Version001900Date20261130185000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_ledger_budget')) {
            $table = $schema->createTable('lf_ledger_budget');
            $table->addColumn('space_id', 'integer', ['notnull' => true]);
            $table->addColumn('slot', 'smallint', ['notnull' => true]);
            $table->addColumn('starts', 'smallint', ['notnull' => true]);
            $table->addColumn('window_start', 'bigint', ['notnull' => true]);
            $table->addColumn('token', 'string', ['notnull' => true, 'length' => 64]);
            $table->addColumn('lease_until', 'bigint', ['notnull' => true]);
            $table->setPrimaryKey(['space_id', 'slot']);
        }
        return $schema;
    }
}
