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
 * Asking portal members for their payment details (docs/PORTAL-PAYMENT-DETAILS.md), additive only:
 * - lf_payee_prompts: one row per workspace that set the option (no row = `off`), with the re-confirmation
 *   interval in months (0 = confirmed once is enough);
 * - lf_payee_destinations.user_confirmed_at / user_confirmed_by: when and by which portal account the member
 *   said the destination is still correct. Nullable; existing rows keep NULL (never confirmed by the member),
 *   nothing is read or rewritten.
 */
final class Version008500Date20261229213000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $changed = false;
        if (!$schema->hasTable('lf_payee_prompts')) {
            $t = $schema->createTable('lf_payee_prompts');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('mode', 'string', ['notnull' => true, 'length' => 32, 'default' => 'off']);
            $t->addColumn('interval_months', 'smallint', ['notnull' => true, 'default' => 0]);
            $t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('updated_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id'], 'lf_payprompt_space');
            $changed = true;
        }
        if ($schema->hasTable('lf_payee_destinations')) {
            $t = $schema->getTable('lf_payee_destinations');
            foreach ([
                'user_confirmed_at' => ['bigint', []],
                'user_confirmed_by' => ['string', ['length' => 64]],
            ] as $name => [$type, $extra]) {
                if (!$t->hasColumn($name)) {
                    $t->addColumn($name, $type, ['notnull' => false] + $extra);
                    $changed = true;
                }
            }
        }
        return $changed ? $schema : null;
    }
}
