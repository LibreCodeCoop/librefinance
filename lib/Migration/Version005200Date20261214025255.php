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
 * Additive durable source identity of a neutral attachment relationship (issue #443): a
 * nullable `source_origin` on lf_evidence (a one-way digest of source system, instance,
 * workspace and origin ID, never a path, name or byte) and a unique index scoped by workspace
 * and origin. Every existing row keeps NULL, nothing is backfilled or rewritten, and a unique
 * index over a nullable column admits any number of NULLs on every supported database, so
 * historical evidence is unaffected. Idempotent: an existing column or index is left alone.
 */
final class Version005200Date20261214025255 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_evidence')) {
            return null;
        }
        $t = $schema->getTable('lf_evidence');
        $changed = false;
        if (!$t->hasColumn('source_origin')) {
            $t->addColumn('source_origin', 'string', ['notnull' => false, 'length' => 96]);
            $changed = true;
        }
        if (!$t->hasIndex('lf_ev_origin')) {
            $t->addUniqueIndex(['space_id', 'source_origin'], 'lf_ev_origin');
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
