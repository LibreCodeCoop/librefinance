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
 * Additive typed posting representation (docs/SCHEMA.md, typed posting
 * contract): functional and original amount facts, leg kind and an immutable
 * per-posting rate snapshot. Every new column is nullable and no existing
 * row is read, rewritten or backfilled. NULL means a legacy posting whose
 * functional and original unit and amount equal amount_minor and currency,
 * with no rate. IDs, dates, reversal links and request hashes are untouched.
 */
final class Version002400Date20261203123555 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_postings')) {
            return $schema;
        }
        $table = $schema->getTable('lf_postings');
        $columns = [
            'functional_currency' => ['string', ['notnull' => false, 'length' => 3]],
            'functional_scale' => ['smallint', ['notnull' => false]],
            'original_currency' => ['string', ['notnull' => false, 'length' => 3]],
            'original_scale' => ['smallint', ['notnull' => false]],
            'original_minor' => ['bigint', ['notnull' => false]],
            'leg_kind' => ['string', ['notnull' => false, 'length' => 16]],
            'leg_reason' => ['string', ['notnull' => false, 'length' => 255]],
            'leg_evidence' => ['string', ['notnull' => false, 'length' => 255]],
            'fx_rate_id' => ['integer', ['notnull' => false]],
            'fx_rate' => ['string', ['notnull' => false, 'length' => 25]],
            'fx_source_scale' => ['smallint', ['notnull' => false]],
            'fx_target_scale' => ['smallint', ['notnull' => false]],
            'fx_metadata_version' => ['smallint', ['notnull' => false]],
            'fx_effective_on' => ['string', ['notnull' => false, 'length' => 10]],
            'policy_version' => ['smallint', ['notnull' => false]],
        ];
        foreach ($columns as $name => [$type, $columnOptions]) {
            if (!$table->hasColumn($name)) {
                $table->addColumn($name, $type, $columnOptions);
            }
        }
        if (!$table->hasIndex('lf_p_sp_fx')) {
            $table->addIndex(['space_id', 'fx_rate_id'], 'lf_p_sp_fx');
        }
        return $schema;
    }
}
