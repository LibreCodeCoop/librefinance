<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use OCA\LibreFinance\Service\AccountReferenceGuard;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * One-off repair for lines a bank provider staged before adoption existed: a
 * provider line that duplicates a line imported another way (same account,
 * date and amount; see ProviderStatementIngestionService) is folded into that
 * line. Only untouched provider lines are folded: pending, never matched, with
 * no received Pix, match release or evidence tied to them. The provider line is
 * removed, its identity adopts the imported line and the imported line gets an
 * audit event; its own import audit event is kept. Dry run unless applied.
 */
final class ProviderDuplicateRepair {
    private const PAGE = 500;
    public function __construct(
        private IDBConnection $db,
        private ProviderStatementIngestionService $ingestion,
        private AccountReferenceGuard $accountGuard,
    ) {}

    /** @return list<array{line:int,date:string,amountMinor:int,adopts:int}> */
    public function run(int $spaceId, int $accountId, bool $apply): array {
        $this->db->beginTransaction();
        try {
            if ($apply) {
                $this->accountGuard->reserve($spaceId, $accountId, true);
            }
            $pairs = [];
            $taken = [];
            $after = 0;
            do {
                $page = $this->candidates($spaceId, $accountId, $after);
                foreach ($page as $row) {
                    $after = (int)$row['id'];
                    if ($this->hasEvidence($spaceId, (int)$row['id'])) {
                        continue;
                    }
                    $line = $this->ingestion->adoptable($spaceId, $accountId, (string)$row['booking_date'],
                        (int)$row['amount_minor'], $taken);
                    if ($line === null) {
                        continue;
                    }
                    $taken[] = $line;
                    $pairs[] = ['line' => (int)$row['id'], 'date' => (string)$row['booking_date'],
                        'amountMinor' => (int)$row['amount_minor'], 'adopts' => $line, 'externalId' => (string)$row['external_id'],
                        'counterparty' => $row['counterparty'] === null ? null : (string)$row['counterparty']];
                }
            } while (count($page) === self::PAGE);
            if ($apply) {
                $now = time();
                foreach ($pairs as $pair) {
                    if ($pair['counterparty'] !== null) {
                        // The kept line learns the name the removed one had.
                        $u = $this->db->getQueryBuilder();
                        $u->update('lfb_transactions')->set('counterparty', $u->createNamedParameter($pair['counterparty']))
                            ->where($u->expr()->eq('id', $u->createNamedParameter($pair['adopts'], IQueryBuilder::PARAM_INT)))
                            ->andWhere($u->expr()->isNull('counterparty'))->executeStatement();
                    }
                    $d = $this->db->getQueryBuilder();
                    $d->delete('lfb_transactions')
                        ->where($d->expr()->eq('id', $d->createNamedParameter($pair['line'], IQueryBuilder::PARAM_INT)))
                        ->andWhere($d->expr()->eq('status', $d->createNamedParameter('pending')))
                        ->andWhere($d->expr()->isNull('matched_journal_id'))
                        ->andWhere($d->createFunction('NOT EXISTS (SELECT 1 FROM *PREFIX*lfb_pix_received px WHERE px.transaction_id = '
                            . $d->createNamedParameter($pair['line'], IQueryBuilder::PARAM_INT) . ')'));
                    if ($d->executeStatement() !== 1) {
                        throw new \DomainException('bank_repair_conflict');
                    }
                    $this->replaceInBatches($spaceId, $accountId, $pair['line'], $pair['adopts']);
                    $this->insert('lfb_provider_adoptions', ['space_id' => $spaceId, 'bank_account_id' => $accountId,
                        'external_id' => $pair['externalId'], 'transaction_id' => $pair['adopts'], 'created_at' => $now]);
                    $this->insert('lfb_audit', ['space_id' => $spaceId, 'transaction_id' => $pair['adopts'],
                        'actor_uid' => ProviderStatementIngestionService::SERVICE_ACTOR,
                        'action' => ProviderStatementIngestionService::ADOPT_ACTION, 'occurred_at' => $now]);
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return array_map(static fn (array $p): array => ['line' => $p['line'], 'date' => $p['date'],
            'amountMinor' => $p['amountMinor'], 'adopts' => $p['adopts']], $pairs);
    }

    /** Replays of the provider's earlier batches resolve to the adopted line. */
    private function replaceInBatches(int $spaceId, int $accountId, int $removed, int $adopted): void {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'transaction_ids')->from('lfb_provider_batches')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('bank_account_id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
        foreach ($q->executeQuery()->fetchAllAssociative() as $batch) {
            $ids = json_decode((string)$batch['transaction_ids'], true, 4, JSON_THROW_ON_ERROR);
            if (!is_array($ids) || !in_array($removed, $ids, true)) {
                continue;
            }
            $ids = array_map(static fn ($id): int => (int)$id === $removed ? $adopted : (int)$id, $ids);
            $u = $this->db->getQueryBuilder();
            $u->update('lfb_provider_batches')
                ->set('transaction_ids', $u->createNamedParameter(json_encode($ids, JSON_THROW_ON_ERROR)))
                ->where($u->expr()->eq('id', $u->createNamedParameter((int)$batch['id'], IQueryBuilder::PARAM_INT)));
            $u->executeStatement();
        }
    }

    /** Evidence attached to the statement line itself (EvidenceService subject "statement:<id>"). */
    private function hasEvidence(int $spaceId, int $lineId): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_evidence')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('subject_id', $q->createNamedParameter(['statement:' . $lineId, (string)$lineId],
                IQueryBuilder::PARAM_STR_ARRAY)))
            ->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    /** @return list<array<string,mixed>> */
    private function candidates(int $spaceId, int $accountId, int $after): array {
        $q = $this->db->getQueryBuilder();
        $q->select('t.id', 't.booking_date', 't.amount_minor', 't.external_id', 't.counterparty')->from('lfb_transactions', 't')
            ->leftJoin('t', 'lfb_pix_received', 'px', 'px.transaction_id = t.id')
            ->leftJoin('t', 'lfb_match_releases', 'mr', 'mr.transaction_id = t.id')
            ->leftJoin('t', 'lfb_provider_adoptions', 'pa', 'pa.transaction_id = t.id')
            ->where($q->expr()->eq('t.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('t.bank_account_id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('t.created_by', $q->createNamedParameter(ProviderStatementIngestionService::SERVICE_ACTOR)))
            ->andWhere($q->expr()->eq('t.status', $q->createNamedParameter('pending')))
            ->andWhere($q->expr()->isNull('t.matched_journal_id'))
            ->andWhere($q->expr()->isNull('px.id'))
            ->andWhere($q->expr()->isNull('mr.id'))
            ->andWhere($q->expr()->isNull('pa.id'))
            ->andWhere($q->expr()->gt('t.id', $q->createNamedParameter($after, IQueryBuilder::PARAM_INT)))
            ->orderBy('t.id', 'ASC')->setMaxResults(self::PAGE);
        return $q->executeQuery()->fetchAllAssociative();
    }

    /** @param array<string,int|string> $values */
    private function insert(string $table, array $values): void {
        $q = $this->db->getQueryBuilder();
        $params = [];
        foreach ($values as $name => $value) {
            $params[$name] = $q->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
        }
        $q->insert($table)->values($params)->executeStatement();
    }
}
