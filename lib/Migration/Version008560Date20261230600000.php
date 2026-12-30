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

/** Optional credit limit of a customer and the approved exceptions (issue #636). Additive: no existing row is read or rewritten. */
final class Version008560Date20261230600000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfi_credit_limits')) {
            $table = $schema->createTable('lfi_credit_limits');
            $table->addColumn('id', 'bigint', ['notnull' => true, 'autoincrement' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('contact_id', 'bigint', ['notnull' => true]);
            $table->addColumn('limit_minor', 'bigint', ['notnull' => true]);
            $table->addColumn('mode', 'string', ['notnull' => true, 'length' => 8]);
            $table->addColumn('checks', 'bigint', ['notnull' => true]);
            $table->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
            $table->addColumn('updated_at', 'bigint', ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addIndex(['space_id', 'contact_id'], 'lfi_creditl_contact');
        }
        if (!$schema->hasTable('lfi_credit_approvals')) {
            $table = $schema->createTable('lfi_credit_approvals');
            $table->addColumn('id', 'bigint', ['notnull' => true, 'autoincrement' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('invoice_id', 'bigint', ['notnull' => true]);
            $table->addColumn('exposure_minor', 'bigint', ['notnull' => true]);
            $table->addColumn('limit_minor', 'bigint', ['notnull' => true]);
            $table->addColumn('reason', 'string', ['notnull' => true, 'length' => 500]);
            $table->addColumn('approved_by', 'string', ['notnull' => true, 'length' => 64]);
            $table->addColumn('approved_at', 'bigint', ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addIndex(['space_id', 'invoice_id'], 'lfi_credita_invoice');
        }
        return $schema;
    }
}
