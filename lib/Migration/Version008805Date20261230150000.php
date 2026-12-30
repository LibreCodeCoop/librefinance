<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Signature requests of linked files: only the number in LibreSign. Additive. */
final class Version008805Date20261230150000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('lfk_signatures')) {
            return null;
        }
        $t = $schema->createTable('lfk_signatures');
        $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
        $t->addColumn('space_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
        $t->addColumn('evidence_id', Types::STRING, ['notnull' => true, 'length' => 96]);
        // Empty until LibreSign answers.
        $t->addColumn('request_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
        $t->addColumn('created_by', Types::STRING, ['notnull' => true, 'length' => 64]);
        $t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
        $t->setPrimaryKey(['id'], 'lfk_sig_pk');
        $t->addUniqueIndex(['space_id', 'evidence_id'], 'lfk_sig_once');
        return $schema;
    }
}
