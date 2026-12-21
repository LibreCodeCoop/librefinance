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
 * Additive, nullable columns of lf_payee_destinations (docs/SCHEMA.md) for payment details a cooperative
 * member sends through the portal (source `portal`): who on the finance team confirmed them and when, who
 * rejected them and why (a rejected destination is archived), and when the member asked to make one preferred
 * (it becomes preferred when it is confirmed). Existing rows keep null in every column: destinations entered
 * by the finance team need no confirmation.
 */
final class Version007200Date20261221100000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_payee_destinations')) {
            return null;
        }
        $t = $schema->getTable('lf_payee_destinations');
        $changed = false;
        foreach ([
            'confirmed_at' => ['bigint', []],
            'confirmed_by' => ['string', ['length' => 64]],
            'rejected_by' => ['string', ['length' => 64]],
            'rejection_reason' => ['string', ['length' => 255]],
            'preference_requested_at' => ['bigint', []],
        ] as $name => [$type, $extra]) {
            if (!$t->hasColumn($name)) {
                $t->addColumn($name, $type, ['notnull' => false] + $extra);
                $changed = true;
            }
        }
        return $changed ? $schema : null;
    }
}
