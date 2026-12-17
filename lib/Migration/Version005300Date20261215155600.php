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
 * Additive durable link of a natively recorded internal transfer (epic #47).
 *
 * lfb_transfers.journal_id points at the balanced ledger journal posted by the
 * native "record transfer" command; request_hash fingerprints the confirmed
 * request so an exact retry replays and a changed payload conflicts. Both
 * columns are nullable and guarded, so the step is safe to re-run. No existing
 * row is read, rewritten or backfilled: imported pending historical pairs keep
 * a null journal_id and stay pending_source_match.
 */
final class Version005300Date20261215155600 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfb_transfers')) {
            return null;
        }
        $t = $schema->getTable('lfb_transfers');
        $changed = false;
        if (!$t->hasColumn('journal_id')) {
            $t->addColumn('journal_id', 'integer', ['notnull' => false]);
            $changed = true;
        }
        if (!$t->hasColumn('request_hash')) {
            $t->addColumn('request_hash', 'string', ['notnull' => false, 'length' => 64]);
            $changed = true;
        }
        if (!$t->hasIndex('lfbt_space_journal')) {
            $t->addUniqueIndex(['space_id', 'journal_id'], 'lfbt_space_journal');
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
