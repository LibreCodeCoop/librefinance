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
 * Additive table lfb_provider_adoptions (docs/SCHEMA.md): a bank provider entry
 * that matches a statement line imported another way adopts that line instead
 * of inserting a duplicate. One adoption per provider identity and per line.
 */
final class Version007100Date20261220180000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfb_provider_adoptions')) {
            $t = $schema->createTable('lfb_provider_adoptions');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('bank_account_id', 'integer', ['notnull' => true]);
            $t->addColumn('external_id', 'string', ['notnull' => true, 'length' => 128]);
            $t->addColumn('transaction_id', 'integer', ['notnull' => true]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'bank_account_id', 'external_id'], 'lfbpa_ext');
            $t->addUniqueIndex(['transaction_id'], 'lfbpa_tx');
        }
        return $schema;
    }
}
