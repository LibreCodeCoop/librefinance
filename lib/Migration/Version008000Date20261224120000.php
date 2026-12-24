<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * lf_journal_claims.account_id: the posting a claim covers, so each bank statement of one
 * transfer between own accounts can be reconciled with the same journal. 0 keeps the
 * meaning of the existing claims, the whole journal. Bank claims always covered one
 * posting; they get the account of their statement line.
 */
final class Version008000Date20261224120000 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {}

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_journal_claims')) {
            return null;
        }
        $table = $schema->getTable('lf_journal_claims');
        if ($table->hasColumn('account_id')) {
            return null;
        }
        $table->addColumn('account_id', 'integer', ['notnull' => true, 'default' => 0]);
        $table->dropIndex('lf_claim_unique');
        $table->addUniqueIndex(['space_id', 'journal_id', 'module_id', 'account_id'], 'lf_claim_posting');
        return $schema;
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lf_journal_claims') || !$schema->hasTable('lfb_transactions')) {
            return;
        }
        $q = $this->db->getQueryBuilder();
        $q->select('c.id', 'c.reference', 't.bank_account_id')->selectAlias('t.id', 'transaction_id')
            ->from('lf_journal_claims', 'c')
            ->innerJoin('c', 'lfb_transactions', 't', 't.matched_journal_id = c.journal_id AND t.space_id = c.space_id')
            ->where($q->expr()->eq('c.module_id', $q->createNamedParameter('librefinance_banking')))
            ->andWhere($q->expr()->eq('c.account_id', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
        $rows = $q->executeQuery()->fetchAllAssociative();
        foreach ($rows as $row) {
            if ((string)$row['reference'] !== 'bank:' . (int)$row['transaction_id']) {
                continue;
            }
            $u = $this->db->getQueryBuilder();
            $u->update('lf_journal_claims')
                ->set('account_id', $u->createNamedParameter((int)$row['bank_account_id'], IQueryBuilder::PARAM_INT))
                ->where($u->expr()->eq('id', $u->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
                ->executeStatement();
        }
    }
}
