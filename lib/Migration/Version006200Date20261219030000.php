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
 * Additive table of imported member capital positions (cota parte, docs/SCHEMA.md): what a member subscribed
 * and paid in up to a date, the historical journal that posted it and the evidence id its member equity
 * attributions carry. Imported only, one row per source record; never rewritten or backfilled. No foreign
 * key or cascade.
 */
final class Version006200Date20261219030000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_member_capital_positions')) {
            $t = $schema->createTable('lf_member_capital_positions');
            $t->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('contact_id', 'integer', ['notnull' => true]);
            $t->addColumn('as_of', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('subscribed_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('paid_in_minor', 'bigint', ['notnull' => true]);
            $t->addColumn('currency', 'string', ['notnull' => true, 'length' => 3]);
            $t->addColumn('journal_id', 'integer', ['notnull' => true]);
            $t->addColumn('evidence_id', 'string', ['notnull' => true, 'length' => 96]);
            $t->addColumn('source_system', 'string', ['notnull' => true, 'length' => 24]);
            $t->addColumn('source_company_id', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('source_record_id', 'string', ['notnull' => true, 'length' => 80]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            // evidence_id is "import:" + the journal key, which hashes source system, company and record:
            // it is the source identity (several source companies may be bound to one workspace).
            $t->addUniqueIndex(['space_id', 'evidence_id'], 'lfmcp_evidence');
            $t->addIndex(['space_id', 'contact_id'], 'lfmcp_contact');
        }
        return $schema;
    }
}
