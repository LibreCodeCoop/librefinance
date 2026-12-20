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
 * Additive table of payment destinations of a contact (docs/SCHEMA.md): where money for a contact goes,
 * a Pix key or a bank account, in the shape of the provider contract's PaymentDestination. Rows are archived,
 * never deleted, so a past payment can always name the destination it used. At most one active destination
 * per contact is preferred; the service enforces it inside a transaction (no partial unique index is portable).
 */
final class Version006900Date20261220000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_payee_destinations')) {
            $t = $schema->createTable('lf_payee_destinations');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('contact_id', 'integer', ['notnull' => true]);
            $t->addColumn('method', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('key_type', 'string', ['notnull' => false, 'length' => 8]);
            $t->addColumn('pix_key', 'string', ['notnull' => false, 'length' => 80]);
            $t->addColumn('ispb', 'string', ['notnull' => false, 'length' => 8]);
            $t->addColumn('bank_code', 'string', ['notnull' => false, 'length' => 3]);
            $t->addColumn('branch', 'string', ['notnull' => false, 'length' => 4]);
            $t->addColumn('account', 'string', ['notnull' => false, 'length' => 20]);
            $t->addColumn('account_digit', 'string', ['notnull' => false, 'length' => 2]);
            $t->addColumn('account_type', 'string', ['notnull' => false, 'length' => 16]);
            $t->addColumn('holder_name', 'string', ['notnull' => false, 'length' => 140]);
            $t->addColumn('holder_tax_id', 'string', ['notnull' => false, 'length' => 14]);
            $t->addColumn('is_preferred', 'boolean', ['notnull' => false, 'default' => false]);
            $t->addColumn('verified_at', 'bigint', ['notnull' => false]);
            $t->addColumn('verified_holder_name', 'string', ['notnull' => false, 'length' => 140]);
            $t->addColumn('verified_by_provider', 'string', ['notnull' => false, 'length' => 41]);
            $t->addColumn('verified_tax_id_match', 'boolean', ['notnull' => false]);
            $t->addColumn('source', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->addColumn('updated_at', 'bigint', ['notnull' => true]);
            $t->addColumn('archived_at', 'bigint', ['notnull' => false]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['space_id', 'contact_id'], 'lfpd_sp_contact');
        }
        return $schema;
    }
}
