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
 * Customer-ready PDF of sales invoices (issue #606). Additive: no existing row is read or rewritten.
 * Invoices issued before this migration have no issuer snapshot; it is captured with their first PDF.
 */
final class Version008510Date20261230100000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $changed = false;
        if ($schema->hasTable('lf_contacts') && !$schema->getTable('lf_contacts')->hasColumn('document_language')) {
            $schema->getTable('lf_contacts')->addColumn('document_language', 'string', ['notnull' => false, 'length' => 5]);
            $changed = true;
        }
        if (!$schema->hasTable('lfi_pdf_settings')) {
            $table = $schema->createTable('lfi_pdf_settings');
            $table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('settings', 'text', ['notnull' => true]);
            $table->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
            $table->addColumn('updated_at', 'bigint', ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['space_id'], 'lfi_pdfset_space');
            $changed = true;
        }
        if (!$schema->hasTable('lfi_issuer_snapshots')) {
            $table = $schema->createTable('lfi_issuer_snapshots');
            $table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('invoice_id', 'bigint', ['notnull' => true]);
            $table->addColumn('identity', 'text', ['notnull' => true]);
            // issue: captured when the invoice was issued; first_pdf: with the first PDF of an older invoice.
            $table->addColumn('captured_with', 'string', ['notnull' => true, 'length' => 16]);
            $table->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $table->addColumn('created_at', 'bigint', ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['space_id', 'invoice_id'], 'lfi_issuer_inv');
            $changed = true;
        }
        if (!$schema->hasTable('lfi_invoice_pdfs')) {
            $table = $schema->createTable('lfi_invoice_pdfs');
            $table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('invoice_id', 'bigint', ['notnull' => true]);
            $table->addColumn('version', 'integer', ['notnull' => true]);
            $table->addColumn('language', 'string', ['notnull' => true, 'length' => 5]);
            $table->addColumn('document_status', 'string', ['notnull' => true, 'length' => 20]);
            $table->addColumn('paid_minor', 'bigint', ['notnull' => true]);
            // SHA-256 of the printed data (same data, same version) and of the stored bytes.
            $table->addColumn('model_hash', 'string', ['notnull' => true, 'length' => 64]);
            $table->addColumn('content_hash', 'string', ['notnull' => true, 'length' => 64]);
            $table->addColumn('byte_size', 'integer', ['notnull' => true]);
            $table->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $table->addColumn('created_at', 'bigint', ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['space_id', 'invoice_id', 'version'], 'lfi_pdf_version');
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
