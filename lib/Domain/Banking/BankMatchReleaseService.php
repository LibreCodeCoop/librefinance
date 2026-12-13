<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserSession;

/**
 * Internal domain service: undo an incorrect bank match. It releases only the
 * journal claim of the selected bank transaction and returns the statement
 * item to pending. Journal, posting and balance tables are never written.
 * Lock order matches claim(): fiscal period, journal, claim, statement item.
 */
final class BankMatchReleaseService {
    private const MODULE = 'librefinance_banking';
    private const MAX_REASON = 500;

    public function __construct(
        private FinanceApi $finance,
        private IDBConnection $db,
        private IUserSession $session,
    ) {}

    /** @return array{id:int,status:string,releasedJournalId:int,claimId:int} */
    public function release(int $spaceId, int $transactionId, string $reason, ?int $expectedJournalId = null): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.reconcile');
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'ledger.post');
        $uid = $this->uid();
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > self::MAX_REASON) {
            throw new DomainException('invalid_release_reason');
        }
        if ($expectedJournalId === null || $expectedJournalId < 1) {
            // The operator must confirm the exact match being undone.
            throw new DomainException('expected_journal_required');
        }
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'status', 'matched_journal_id')->from('lfb_transactions')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($transactionId, IQueryBuilder::PARAM_INT)));
            $transaction = $q->executeQuery()->fetchAssociative();
            if (!$transaction) {
                throw new DomainException('bank_transaction_not_found');
            }
            if ($transaction['status'] !== 'matched' || $transaction['matched_journal_id'] === null) {
                throw new DomainException('not_matched');
            }
            $journalId = (int)$transaction['matched_journal_id'];
            if ($journalId !== $expectedJournalId) {
                // A stale confirmation after a release and rematch must not undo the new match.
                throw new DomainException('not_matched');
            }
            try {
                $claim = $this->finance->releaseJournalClaim($spaceId, self::MODULE, $journalId,
                    'bank:' . $transactionId);
            } catch (DomainException $e) {
                // A concurrent or earlier release already removed the claim.
                if ($e->getMessage() === 'journal_claim_not_found') {
                    throw new DomainException('not_matched', previous: $e);
                }
                throw $e;
            }
            $u = $this->db->getQueryBuilder();
            $count = $u->update('lfb_transactions')
                ->set('status', $u->createNamedParameter('pending'))
                ->set('matched_journal_id', $u->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
                ->where($u->expr()->eq('space_id', $u->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($u->expr()->eq('id', $u->createNamedParameter($transactionId, IQueryBuilder::PARAM_INT)))
                ->andWhere($u->expr()->eq('status', $u->createNamedParameter('matched')))
                ->andWhere($u->expr()->eq('matched_journal_id', $u->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
                ->executeStatement();
            if ($count !== 1) {
                throw new DomainException('not_matched');
            }
            $now = time();
            $this->insert('lfb_match_releases', [
                'space_id' => $spaceId, 'transaction_id' => $transactionId,
                'claim_id' => $claim['id'], 'journal_id' => $journalId,
                'module_id' => $claim['module_id'], 'reference' => $claim['reference'],
                'reason' => $reason, 'actor_uid' => $uid, 'outcome' => 'released',
                'released_at' => $now,
            ]);
            $this->insert('lfb_audit', [
                'space_id' => $spaceId, 'transaction_id' => $transactionId,
                'actor_uid' => $uid, 'action' => 'bank_transaction.match_released',
                'occurred_at' => $now,
            ]);
            $this->db->commit();
            return ['id' => $transactionId, 'status' => 'pending',
                'releasedJournalId' => $journalId, 'claimId' => $claim['id']];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof \OCP\DB\Exception
                && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('not_matched', previous: $e);
            }
            throw $e;
        }
    }

    /** @param array<string,string|int|null> $values */
    private function insert(string $table, array $values): void {
        $q = $this->db->getQueryBuilder();
        $params = [];
        foreach ($values as $name => $value) {
            $params[$name] = $q->createNamedParameter($value,
                is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
        }
        $q->insert($table)->values($params)->executeStatement();
    }

    private function uid(): string {
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null || $uid === '') {
            throw new DomainException('authentication_required');
        }
        return $uid;
    }
}
