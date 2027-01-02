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

/** Quotes, their versions, private links and answers (issue #623). Additive: no existing row is read or rewritten. */
final class Version008540Date20261230400000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfi_quotes')) {
            $table = $schema->createTable('lfi_quotes');
            $table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('is_template', 'boolean', ['notnull' => false]);
            $table->addColumn('number', 'string', ['length' => 80, 'notnull' => true]);
            $table->addColumn('contact_id', 'bigint', ['notnull' => false]);
            $table->addColumn('status', 'string', ['length' => 12, 'notnull' => true]);
            $table->addColumn('version', 'integer', ['notnull' => true]);
            $table->addColumn('revision', 'integer', ['notnull' => true]);
            $table->addColumn('valid_until', 'string', ['length' => 10, 'notnull' => true]);
            $table->addColumn('currency', 'string', ['length' => 3, 'notnull' => true]);
            $table->addColumn('total_minor', 'bigint', ['notnull' => true]);
            $table->addColumn('invoice_id', 'bigint', ['notnull' => false]);
            $table->addColumn('created_by', 'string', ['length' => 64, 'notnull' => true]);
            $table->addColumn('created_at', 'bigint', ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['space_id', 'number'], 'lfi_quote_number');
            $table->addIndex(['space_id', 'status', 'valid_until'], 'lfi_quote_status');
        }
        if (!$schema->hasTable('lfi_quote_versions')) {
            $table = $schema->createTable('lfi_quote_versions');
            $table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('quote_id', 'bigint', ['notnull' => true]);
            $table->addColumn('version', 'integer', ['notnull' => true]);
            $table->addColumn('issue_on', 'string', ['length' => 10, 'notnull' => true]);
            $table->addColumn('valid_until', 'string', ['length' => 10, 'notnull' => true]);
            $table->addColumn('content', 'text', ['notnull' => true]);
            $table->addColumn('sent_at', 'bigint', ['notnull' => false]);
            $table->addColumn('sent_by', 'string', ['length' => 64, 'notnull' => false]);
            $table->addColumn('created_by', 'string', ['length' => 64, 'notnull' => true]);
            $table->addColumn('created_at', 'bigint', ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['space_id', 'quote_id', 'version'], 'lfi_quotev_version');
        }
        if (!$schema->hasTable('lfi_quote_links')) {
            $table = $schema->createTable('lfi_quote_links');
            $table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('quote_id', 'bigint', ['notnull' => true]);
            $table->addColumn('version', 'integer', ['notnull' => true]);
            $table->addColumn('token_hash', 'string', ['length' => 64, 'notnull' => true]);
            $table->addColumn('expires_on', 'string', ['length' => 10, 'notnull' => true]);
            $table->addColumn('revoked_at', 'bigint', ['notnull' => false]);
            $table->addColumn('created_by', 'string', ['length' => 64, 'notnull' => true]);
            $table->addColumn('created_at', 'bigint', ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['token_hash'], 'lfi_quotel_token');
            $table->addIndex(['space_id', 'quote_id'], 'lfi_quotel_quote');
        }
        if (!$schema->hasTable('lfi_quote_answers')) {
            $table = $schema->createTable('lfi_quote_answers');
            $table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('quote_id', 'bigint', ['notnull' => true]);
            $table->addColumn('version', 'integer', ['notnull' => true]);
            $table->addColumn('answer', 'string', ['length' => 8, 'notnull' => true]);
            $table->addColumn('origin', 'string', ['length' => 8, 'notnull' => true]);
            $table->addColumn('link_id', 'bigint', ['notnull' => false]);
            $table->addColumn('actor_uid', 'string', ['length' => 64, 'notnull' => false]);
            $table->addColumn('person', 'string', ['length' => 160, 'notnull' => false]);
            $table->addColumn('note', 'string', ['length' => 500, 'notnull' => false]);
            $table->addColumn('answered_at', 'bigint', ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['space_id', 'quote_id', 'version'], 'lfi_quotea_version');
        }
        return $schema;
    }
}
