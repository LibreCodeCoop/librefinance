<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Migration;

use Closure;
use OCA\LibreFinance\Domain\Accounting\ModuleJournalRequest;
use OCA\LibreFinance\Service\ModuleJournalService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Data repair, no schema change: postModuleJournals once attributed `retained_pending` to every line that
 * carried a member, also the non-equity counter leg (for example the liability debited by a retention),
 * so a member's attributions summed to zero. Only the equity leg is the member's capital (as for imported
 * capital positions), so this deletes the `retained_pending` attributions of module journals (evidence
 * `module-journal:mj:...`, also carried to their reversals) whose posting is on a non-equity account.
 * Ledger postings, equity-leg attributions and every other classification are untouched. Idempotent: a
 * second run finds nothing.
 */
final class Version006500Date20261219060000 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {}

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $removed = $this->repair();
        if ($removed > 0) {
            $output->info('Removed ' . $removed . ' module journal member attributions on non-equity legs');
        }
    }

    /** @return int attributions removed */
    public function repair(): int {
        $q = $this->db->getQueryBuilder();
        $q->select('m.id')->from('lf_member_equity', 'm')
            ->innerJoin('m', 'lf_postings', 'p', 'p.id = m.posting_id AND p.space_id = m.space_id')
            ->innerJoin('p', 'lf_accounts', 'a', 'a.id = p.account_id AND a.space_id = p.space_id')
            ->where($q->expr()->eq('m.classification', $q->createNamedParameter(ModuleJournalRequest::CLASSIFICATION)))
            ->andWhere($q->expr()->like('m.evidence_id', $q->createNamedParameter(
                $this->db->escapeLikeParameter(ModuleJournalService::EVIDENCE_PREFIX
                    . ModuleJournalRequest::JOURNAL_KEY_PREFIX) . '%')))
            ->andWhere($q->expr()->neq('a.class', $q->createNamedParameter('equity')))
            ->orderBy('m.id', 'ASC');
        $ids = array_map('intval', $q->executeQuery()->fetchFirstColumn());
        foreach (array_chunk($ids, 500) as $chunk) {
            $d = $this->db->getQueryBuilder();
            $d->delete('lf_member_equity')
                ->where($d->expr()->in('id', $d->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->executeStatement();
        }
        return count($ids);
    }
}
