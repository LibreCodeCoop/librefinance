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
 * Custom-field import identities (issue #442). The existing lfm_records origin
 * mapping stores the kinds `customField` and `customValue`; the unique (space,
 * system, source company, kind, source id) identity and the target index are
 * unchanged. This step only guarantees that the kind column of a historical
 * schema can hold those values: a shorter column is widened to 16 characters. A
 * column that is already wide enough is left untouched (the step is idempotent),
 * nothing is ever narrowed, and no row is read, rewritten, backfilled or
 * deleted, so existing mappings, custom fields and financial history are
 * preserved.
 */
final class Version005100Date20261214025251 extends SimpleMigrationStep {
    private const KIND_LENGTH = 16;

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfm_records')) {
            return null;
        }
        $table = $schema->getTable('lfm_records');
        if (!$table->hasColumn('record_kind')) {
            return null;
        }
        $column = $table->getColumn('record_kind');
        if (($column->getLength() ?? 0) >= self::KIND_LENGTH) {
            return null;
        }
        $column->setLength(self::KIND_LENGTH);
        return $schema;
    }
}
