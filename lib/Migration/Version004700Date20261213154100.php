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

/** Retain verified historical snapshots and discover them by workspace. */
final class Version004700Date20261213154100 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $runs = $schema->getTable('lfm_stage_runs');
        if ($runs->hasColumn('retained_at')) return null;
        $runs->addColumn('retained_at', 'bigint', ['notnull' => false]);
        $runs->addIndex(['space_id', 'state', 'id'], 'lfm_stage_history');
        return $schema;
    }
}
