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
 * Additive, nullable safe synchronization status on lfb_sync_checkpoints
 * (docs/SCHEMA.md). Only an actionable failure code and counters are kept: no
 * credential, no provider payload and no lease holder. Existing checkpoint rows
 * are neither read nor rewritten; their new columns stay NULL.
 */
final class Version003600Date20261210010830 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfb_sync_checkpoints')) {
            return null;
        }
        $t = $schema->getTable('lfb_sync_checkpoints');
        $changed = false;
        $columns = [
            'last_status' => ['string', ['notnull' => false, 'length' => 16]],
            'last_failure_code' => ['string', ['notnull' => false, 'length' => 64]],
            'last_attempt_at' => ['bigint', ['notnull' => false]],
            'last_success_at' => ['bigint', ['notnull' => false]],
            'staged_count' => ['bigint', ['notnull' => false]],
            // Start of an unfinished initial window, fixed once so a retry reuses it.
            'pending_start' => ['bigint', ['notnull' => false]],
        ];
        foreach ($columns as $name => [$type, $options2]) {
            if (!$t->hasColumn($name)) {
                $t->addColumn($name, $type, $options2);
                $changed = true;
            }
        }
        return $changed ? $schema : null;
    }
}
