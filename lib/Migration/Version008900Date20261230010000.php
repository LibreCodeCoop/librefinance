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
 * Customer and supplier contracts (docs/CONTRACTS.md): the contract, one append-only version per
 * change, and the link from a recurring template to its contract. An occurrence can keep the lines
 * it was approved with, so a change of the template never reaches the periods before it.
 * Additive only: a template without a contract and an occurrence without lines work as before.
 */
final class Version008900Date20261230010000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $changed = false;
        if (!$schema->hasTable('lfi_contracts')) {
            $t = $schema->createTable('lfi_contracts');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            // customer or supplier
            $t->addColumn('kind', 'string', ['notnull' => true, 'length' => 12]);
            $t->addColumn('number', 'string', ['notnull' => true, 'length' => 60]);
            $t->addColumn('contact_id', 'integer', ['notnull' => true]);
            $t->addColumn('title', 'string', ['notnull' => true, 'length' => 200]);
            $t->addColumn('notes', 'text', ['notnull' => false]);
            $t->addColumn('responsible', 'string', ['notnull' => false, 'length' => 120]);
            $t->addColumn('starts_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('ends_on', 'string', ['notnull' => false, 'length' => 10]);
            // none, manual or automatic (as written in the contract; the app never renews)
            $t->addColumn('renewal', 'string', ['notnull' => true, 'length' => 12, 'default' => 'none']);
            $t->addColumn('notice_days', 'integer', ['notnull' => true, 'default' => 0]);
            // ends_on minus notice_days: from this day an active contract needs attention.
            $t->addColumn('notice_on', 'string', ['notnull' => false, 'length' => 10]);
            // draft, active, suspended or ended
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 12, 'default' => 'draft']);
            $t->addColumn('suspended_on', 'string', ['notnull' => false, 'length' => 10]);
            // Agreed billing terms (JSON); NULL for a contract without recurring billing.
            $t->addColumn('terms_json', 'text', ['notnull' => false]);
            $t->addColumn('version', 'integer', ['notnull' => true, 'default' => 1]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->addColumn('updated_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'kind', 'number'], 'lfi_ctr_number');
            $t->addIndex(['space_id', 'status', 'notice_on'], 'lfi_ctr_notice');
            $t->addIndex(['space_id', 'contact_id'], 'lfi_ctr_contact');
            $changed = true;
        }
        if (!$schema->hasTable('lfi_contract_versions')) {
            $t = $schema->createTable('lfi_contract_versions');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('contract_id', 'integer', ['notnull' => true]);
            $t->addColumn('version_no', 'integer', ['notnull' => true]);
            // created, edited, activated, amended, suspended, resumed or ended
            $t->addColumn('action', 'string', ['notnull' => true, 'length' => 12]);
            $t->addColumn('effective_on', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('reason', 'string', ['notnull' => false, 'length' => 500]);
            // Price adjustment as entered by the user: the index name and the percentage.
            $t->addColumn('index_name', 'string', ['notnull' => false, 'length' => 60]);
            $t->addColumn('percent', 'string', ['notnull' => false, 'length' => 16]);
            // The whole contract as it became with this version.
            $t->addColumn('snapshot_json', 'text', ['notnull' => true]);
            $t->addColumn('actor_uid', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['contract_id', 'version_no'], 'lfi_ctrv_no');
            $t->addIndex(['space_id', 'contract_id'], 'lfi_ctrv_scope');
            $changed = true;
        }
        if ($schema->hasTable('lfi_rec_templates')) {
            $t = $schema->getTable('lfi_rec_templates');
            if (!$t->hasColumn('contract_id')) {
                $t->addColumn('contract_id', 'integer', ['notnull' => false]);
                $t->addIndex(['space_id', 'contract_id'], 'lfi_rect_contract');
                $changed = true;
            }
        }
        if ($schema->hasTable('lfi_rec_occurrences')) {
            $t = $schema->getTable('lfi_rec_occurrences');
            if (!$t->hasColumn('lines_json')) {
                // Lines of this period when the template changed later; NULL uses the template's.
                $t->addColumn('lines_json', 'text', ['notnull' => false]);
                $changed = true;
            }
        }
        return $changed ? $schema : null;
    }
}
