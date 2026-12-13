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
 * Additive append-only audit of released bank matches (issue #419). One row
 * records one released journal claim. No existing row is read, rewritten or
 * backfilled, so historical matches stay matched until an operator releases
 * them. The unique claim key makes retries and concurrent releases safe: a
 * claim can be released and recorded at most once.
 */
final class Version004300Date20261213043717 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('lfb_match_releases')) {
            return null;
        }
        $t = $schema->createTable('lfb_match_releases');
        $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
        $t->addColumn('space_id', 'integer', ['notnull' => true]);
        $t->addColumn('transaction_id', 'integer', ['notnull' => true]);
        // The released lf_journal_claims.id; ids are never reused for a new claim.
        $t->addColumn('claim_id', 'integer', ['notnull' => true]);
        $t->addColumn('journal_id', 'integer', ['notnull' => true]);
        $t->addColumn('module_id', 'string', ['notnull' => true, 'length' => 64]);
        $t->addColumn('reference', 'string', ['notnull' => true, 'length' => 64]);
        $t->addColumn('reason', 'string', ['notnull' => true, 'length' => 500]);
        $t->addColumn('actor_uid', 'string', ['notnull' => true, 'length' => 64]);
        $t->addColumn('outcome', 'string', ['notnull' => true, 'length' => 16, 'default' => 'released']);
        $t->addColumn('released_at', 'integer', ['notnull' => true]);
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['space_id', 'claim_id'], 'lfb_mr_claim');
        $t->addIndex(['space_id', 'transaction_id'], 'lfb_mr_tx');
        return $schema;
    }
}
