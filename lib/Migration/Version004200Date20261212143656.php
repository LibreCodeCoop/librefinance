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
 * Additive explicit member-equity attribution (issue #403). One row binds one
 * existing ledger posting of a workspace to a member contact, a competence
 * year/month, a classification (capital or reserve) and a source evidence
 * reference. Nothing is inferred from a description, a payment date or a
 * ledger category, and no existing row is read, rewritten or backfilled, so
 * every historical posting stays unattributed (reported as unresolved) until
 * explicit evidence is recorded.
 */
final class Version004200Date20261212143656 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('lf_member_equity')) {
            return null;
        }
        $t = $schema->createTable('lf_member_equity');
        $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
        $t->addColumn('space_id', 'integer', ['notnull' => true]);
        $t->addColumn('posting_id', 'integer', ['notnull' => true]);
        $t->addColumn('contact_id', 'integer', ['notnull' => true]);
        $t->addColumn('competence_year', 'smallint', ['notnull' => true]);
        $t->addColumn('competence_month', 'smallint', ['notnull' => true]);
        // capital or reserve
        $t->addColumn('classification', 'string', ['notnull' => true, 'length' => 16]);
        // production or annual: a production source takes priority per member/month
        $t->addColumn('origin', 'string', ['notnull' => true, 'length' => 16, 'default' => 'production']);
        // lf_evidence.evidence_id of the same workspace
        $t->addColumn('evidence_id', 'string', ['notnull' => true, 'length' => 96]);
        $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
        $t->addColumn('created_at', 'integer', ['notnull' => true]);
        $t->setPrimaryKey(['id']);
        // A posting carries at most one attribution inside its workspace.
        $t->addUniqueIndex(['space_id', 'posting_id'], 'lf_me_posting');
        $t->addIndex(['space_id', 'competence_year', 'contact_id'], 'lf_me_scope');
        return $schema;
    }
}
