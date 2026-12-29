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

/** Who paid or was paid on a bank statement line, when the bank tells it. Additive and nullable. */
final class Version008200Date20261228210000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $table = $schema->getTable('lfb_transactions');
        if ($table->hasColumn('counterparty')) {
            return null;
        }
        $table->addColumn('counterparty', 'string', ['notnull' => false, 'length' => 160]);
        return $schema;
    }
}
