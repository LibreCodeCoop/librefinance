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

/** Index possible destination keys over a complete capture before any page can apply. */
final class Version004600Date20261213123300 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $runs = $schema->getTable('lfm_stage_runs');
        if ($runs->hasColumn('key_version')) return null;
        // Old captures must be recaptured for indexed mapping. A missing index
        // is never evidence of unique destination keys.
        $runs->addColumn('key_version', 'smallint', ['notnull' => true, 'default' => 0]);
        $rows = $schema->getTable('lfm_stage_rows');
        $rows->addColumn('native_key', 'string', ['notnull' => false, 'length' => 64]);
        $rows->addColumn('native_from', 'string', ['notnull' => false, 'length' => 10]);
        $rows->addColumn('native_through', 'string', ['notnull' => false, 'length' => 10]);
        $rows->addIndex(['run_id', 'resource', 'native_key'], 'lfm_stage_native_key');
        return $schema;
    }
}
