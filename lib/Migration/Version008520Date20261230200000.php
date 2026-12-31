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

/** E-mail of invoices and payment reminders (issue #610). Additive; nothing is sent until a manager approves the rules. */
final class Version008520Date20261230200000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $changed = false;
        if ($schema->hasTable('lf_contacts') && !$schema->getTable('lf_contacts')->hasColumn('reminders_paused_at')) {
            $schema->getTable('lf_contacts')->addColumn('reminders_paused_at', 'bigint', ['notnull' => false]);
            $changed = true;
        }
        if (!$schema->hasTable('lfi_mail_settings')) {
            $table = $schema->createTable('lfi_mail_settings');
            $table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('settings', 'text', ['notnull' => true]);
            $table->addColumn('version', 'integer', ['notnull' => true, 'default' => 1]);
            // Automatic reminders run only while this equals version: any change needs a new approval.
            $table->addColumn('approved_version', 'integer', ['notnull' => false]);
            $table->addColumn('approved_by', 'string', ['notnull' => false, 'length' => 64]);
            $table->addColumn('approved_at', 'bigint', ['notnull' => false]);
            $table->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
            $table->addColumn('updated_at', 'bigint', ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['space_id'], 'lfi_mailset_space');
            $changed = true;
        }
        if (!$schema->hasTable('lfi_reminder_holds')) {
            $table = $schema->createTable('lfi_reminder_holds');
            $table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('invoice_id', 'bigint', ['notnull' => true]);
            $table->addColumn('reason', 'string', ['notnull' => true, 'length' => 16]);
            $table->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $table->addColumn('created_at', 'bigint', ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['space_id', 'invoice_id'], 'lfi_hold_invoice');
            $changed = true;
        }
        if (!$schema->hasTable('lfi_mails')) {
            $table = $schema->createTable('lfi_mails');
            $table->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('space_id', 'bigint', ['notnull' => true]);
            $table->addColumn('contact_id', 'bigint', ['notnull' => true]);
            $table->addColumn('invoice_id', 'bigint', ['notnull' => false]);
            $table->addColumn('kind', 'string', ['notnull' => true, 'length' => 16]);
            // The unique claim: a reminder or a manual request is written here before anything is sent.
            $table->addColumn('send_key', 'string', ['notnull' => true, 'length' => 100]);
            $table->addColumn('status', 'string', ['notnull' => true, 'length' => 16]);
            $table->addColumn('error', 'string', ['notnull' => false, 'length' => 64]);
            $table->addColumn('recipient', 'string', ['notnull' => false, 'length' => 320]);
            $table->addColumn('language', 'string', ['notnull' => false, 'length' => 5]);
            $table->addColumn('subject', 'string', ['notnull' => false, 'length' => 255]);
            $table->addColumn('body', 'text', ['notnull' => false]);
            $table->addColumn('attachment', 'string', ['notnull' => false, 'length' => 255]);
            $table->addColumn('actor_uid', 'string', ['notnull' => true, 'length' => 64]);
            $table->addColumn('created_at', 'bigint', ['notnull' => true]);
            $table->addColumn('finished_at', 'bigint', ['notnull' => false]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['space_id', 'send_key'], 'lfi_mail_key');
            $table->addIndex(['space_id', 'invoice_id'], 'lfi_mail_invoice');
            $table->addIndex(['space_id', 'contact_id', 'created_at'], 'lfi_mail_contact');
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
