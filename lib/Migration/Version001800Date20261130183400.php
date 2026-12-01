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

final class Version001800Date20261130183400 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $table = $schema->getTable('lf_postings');
        // Both account-first reads and journal-first joins use the same
        // scoped index. Its left prefix covers the previous account index.
        if (!$table->hasIndex('lf_p_sp_acc_jrn')) {
            $table->addIndex(['space_id', 'account_id', 'journal_id'], 'lf_p_sp_acc_jrn');
        }
        if ($table->hasIndex('lf_p_sp_acc')) {
            $table->dropIndex('lf_p_sp_acc');
        }
        return $schema;
    }
}
