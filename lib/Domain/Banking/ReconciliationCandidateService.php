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

/** Read-only advisory search. BankingService::match remains authoritative. */
final class ReconciliationCandidateService {
    private const MODULE = 'librefinance_banking';
    private const PAGE_SIZE = 50;
    private const MAX_WINDOW_DAYS = 30;
    /** Days between the two statements of one transfer between own accounts. */
    public const TRANSFER_WINDOW_DAYS = 5;

    public const MAX_BATCH = 25;
    private const CLAIM_PREFIX = 'bank:';

    public function __construct(private FinanceApi $finance, private IDBConnection $db,
        private BankingService $banking, private IUserSession $session) {}

    /**
     * Confirm explicitly reviewed transaction/journal pairs. Every pair is
     * revalidated (unique classification, scope, account, currency, signed
     * amount, reversal, claim) and then matched by BankingService::match in
     * its own transaction. A failed pair stays unchanged; the others complete.
     * Nothing is posted, paid, matched automatically or released.
     *
     * @param list<array{transactionId:int,journalId:int}> $pairs
     * @return array<string,mixed>
     */
    public function confirmBatch(int $spaceId, array $pairs, int $windowDays = 3): array {
        $this->authorize($spaceId);
        if ($windowDays < 0 || $windowDays > self::MAX_WINDOW_DAYS) {
            throw new DomainException('invalid_reconciliation_window');
        }
        $uid = $this->uid();
        $ordered = $this->normalizePairs($pairs);
        $results = [];
        $connectionBroken = false;
        $summary = ['requested' => count($ordered), 'matched' => 0, 'alreadyMatched' => 0, 'failed' => 0, 'unverified' => 0];
        foreach ($ordered as [$transactionId, $journalId]) {
            if ($connectionBroken) {
                // Never attempted: no clean connection to run it on.
                $outcome = 'not_attempted';
            } else {
                try {
                    $outcome = $this->confirmPair($spaceId, $transactionId, $journalId, $windowDays, $uid);
                } catch (\Throwable) {
                    // A COMMIT/ROLLBACK failure can leave a driver transaction open
                    // while DBAL reports nesting level 0, so the commit result is
                    // unknown (it may already be applied). Do not read state on this
                    // connection and stop processing; the remaining pairs are
                    // reported not_attempted. A retry re-derives state afresh.
                    $connectionBroken = true;
                    $outcome = 'unknown_commit';
                }
            }
            if ($outcome === 'matched') {
                $summary['matched']++;
            } elseif ($outcome === 'already_matched_by_this_request') {
                $summary['alreadyMatched']++;
            } elseif ($outcome === 'unknown_commit' || $outcome === 'not_attempted') {
                $summary['unverified']++;
            } else {
                $summary['failed']++;
            }
            $results[] = ['transactionId' => $transactionId, 'journalId' => $journalId, 'outcome' => $outcome];
        }
        return ['contractVersion' => 1, 'windowDays' => $windowDays, 'results' => $results, 'summary' => $summary];
    }

    /** @return list<array{0:int,1:int}> pairs sorted by transaction, then journal (lock order) */
    private function normalizePairs(array $pairs): array {
        if (!array_is_list($pairs) || $pairs === []) {
            throw new DomainException('invalid_reconciliation_batch');
        }
        if (count($pairs) > self::MAX_BATCH) {
            throw new DomainException('reconciliation_batch_too_large');
        }
        $out = [];
        $transactions = [];
        $journals = [];
        foreach ($pairs as $pair) {
            if (!is_array($pair) || count($pair) !== 2
                || !isset($pair['transactionId'], $pair['journalId'])
                || !is_int($pair['transactionId']) || !is_int($pair['journalId'])
                || $pair['transactionId'] < 1 || $pair['journalId'] < 1) {
                throw new DomainException('invalid_reconciliation_batch');
            }
            if (isset($transactions[$pair['transactionId']]) || isset($journals[$pair['journalId']])) {
                throw new DomainException('duplicate_reconciliation_pair');
            }
            $transactions[$pair['transactionId']] = true;
            $journals[$pair['journalId']] = true;
            $out[] = [$pair['transactionId'], $pair['journalId']];
        }
        usort($out, static fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        return $out;
    }

    private function confirmPair(int $spaceId, int $transactionId, int $journalId, int $windowDays, string $uid): string {
        try {
            $q = $this->db->getQueryBuilder();
            $q->select('bank_account_id', 'amount_minor', 'status', 'matched_journal_id')->from('lfb_transactions')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($transactionId, IQueryBuilder::PARAM_INT)));
            $tx = $q->executeQuery()->fetchAssociative();
            $j = $this->db->getQueryBuilder();
            $j->select('status', 'reversed_journal_id')->from('lf_journals')
                ->where($j->expr()->eq('space_id', $j->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($j->expr()->eq('id', $j->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
            $journal = $j->executeQuery()->fetchAssociative();
            if ($tx === false || $journal === false) {
                return 'foreign_workspace';
            }
            if ($tx['status'] !== 'pending') {
                return $this->settled($spaceId, $transactionId, $journalId, $uid);
            }
            $r = $this->db->getQueryBuilder();
            $r->select('id')->from('lf_journals')
                ->where($r->expr()->eq('space_id', $r->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($r->expr()->eq('reversed_journal_id', $r->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
                ->setMaxResults(1);
            if ($journal['status'] !== 'posted' || $journal['reversed_journal_id'] !== null
                || $r->executeQuery()->fetchOne() !== false) {
                return 'reversed';
            }
            $accountId = (int)$tx['bank_account_id'];
            $amount = (int)$tx['amount_minor'];
            $currency = $this->finance->requireBankAccount($spaceId, self::MODULE, $accountId);
            $p = $this->db->getQueryBuilder();
            $p->select('amount_minor', 'currency')->from('lf_postings')
                ->where($p->expr()->eq('space_id', $p->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($p->expr()->eq('journal_id', $p->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
                ->andWhere($p->expr()->eq('account_id', $p->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
            $postings = $p->executeQuery()->fetchAllAssociative();
            if ($postings === []) {
                return 'wrong_account';
            }
            $sameAmount = array_values(array_filter($postings, static fn(array $row): bool => (int)$row['amount_minor'] === $amount));
            if ($sameAmount === []) {
                return 'wrong_amount';
            }
            if (!array_filter($sameAmount, static fn(array $row): bool => (string)$row['currency'] === $currency)) {
                return 'wrong_currency';
            }
            if ($this->journalClaimed($spaceId, $journalId, $accountId)) {
                return $this->claimOutcome($spaceId, $transactionId, $journalId, $uid);
            }
            $page = $this->candidates($spaceId, $transactionId, $windowDays);
            if ($page['candidateStatus'] === 'no_candidate') {
                // A competing batch may have claimed the journal after the check above;
                // candidates() excludes claimed journals, so recheck before reporting none.
                return $this->journalClaimed($spaceId, $journalId, $accountId)
                    ? $this->claimOutcome($spaceId, $transactionId, $journalId, $uid)
                    : 'no_candidate';
            }
            if ($page['candidateStatus'] === 'ambiguous') {
                return 'ambiguous';
            }
            if ($page['candidateStatus'] !== 'unique' || $page['status'] !== 'unique'
                || count($page['candidates']) !== 1 || $page['candidates'][0]['journalId'] !== $journalId) {
                return 'stale';
            }
            $this->banking->match($spaceId, $transactionId, $journalId);
            return 'matched';
        } catch (DomainException $e) {
            return $this->failure($e->getMessage(), $spaceId, $transactionId, $journalId, $uid);
        }
    }

    /**
     * Match a line the user reviewed, and the line of the other statement when the
     * entry is a transfer between own accounts.
     *
     * @return array{id:int,status:string,journalId:int,otherSideId:?int}
     */
    public function confirm(int $spaceId, int $transactionId, int $journalId): array {
        return $this->banking->match($spaceId, $transactionId, $journalId)
            + ['otherSideId' => $this->matchOtherSide($spaceId, $transactionId, $journalId)];
    }

    /**
     * The other statement line of a transfer whose first line was just reconciled. It is matched only
     * when there is no doubt: one pending line has the amount and a near date, and this entry is the
     * only one that fits it. Otherwise the line stays pending for the user, and nothing is refused.
     *
     * @return ?int The bank transaction matched here
     */
    public function matchOtherSide(int $spaceId, int $transactionId, int $journalId): ?int {
        try {
            $lineId = $this->otherSideLine($spaceId, $transactionId, $journalId);
            if ($lineId === null || $this->releasedFrom($spaceId, $lineId, $journalId)) {
                return null;
            }
            $page = $this->candidates($spaceId, $lineId, self::TRANSFER_WINDOW_DAYS);
            if ($page['status'] !== 'unique' || $page['candidates'][0]['journalId'] !== $journalId) {
                return null;
            }
            $this->banking->match($spaceId, $lineId, $journalId);
            return $lineId;
        } catch (DomainException|\OCP\DB\Exception) {
            // Inactive account, or someone else is reviewing that line. The first line is
            // already stored, so a failure here must not be reported as its failure.
            return null;
        }
    }

    /** Someone undid this exact match before: only a person matches it again. */
    private function releasedFrom(int $spaceId, int $transactionId, int $journalId): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lfb_match_releases')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('transaction_id', $q->createNamedParameter($transactionId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    private function otherSideLine(int $spaceId, int $transactionId, int $journalId): ?int {
        $q = $this->db->getQueryBuilder();
        $q->select('p.account_id', 'p.amount_minor', 'j.effective_on')->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id AND j.space_id = p.space_id')
            ->innerJoin('p', 'lf_accounts', 'a', 'a.id = p.account_id AND a.space_id = p.space_id')
            ->innerJoin('p', 'lfb_transactions', 't', 't.space_id = p.space_id AND t.bank_account_id <> p.account_id')
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('p.journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('t.id', $q->createNamedParameter($transactionId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('a.is_bank', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->setMaxResults(2);
        $sides = $q->executeQuery()->fetchAllAssociative();
        if (count($sides) !== 1) {
            return null;
        }
        $day = new \DateTimeImmutable((string)$sides[0]['effective_on']);
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lfb_transactions')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('bank_account_id', $q->createNamedParameter((int)$sides[0]['account_id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('amount_minor', $q->createNamedParameter((int)$sides[0]['amount_minor'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('pending')))
            ->andWhere($q->expr()->gte('booking_date', $q->createNamedParameter(
                $day->modify('-' . self::TRANSFER_WINDOW_DAYS . ' days')->format('Y-m-d'))))
            ->andWhere($q->expr()->lte('booking_date', $q->createNamedParameter(
                $day->modify('+' . self::TRANSFER_WINDOW_DAYS . ' days')->format('Y-m-d'))))
            ->setMaxResults(2);
        $lines = $q->executeQuery()->fetchAllAssociative();
        return count($lines) === 1 ? (int)$lines[0]['id'] : null;
    }

    private function failure(string $code, int $spaceId, int $transactionId, int $journalId, string $uid): string {
        return match ($code) {
            'bank_transaction_matched' => $this->settled($spaceId, $transactionId, $journalId, $uid),
            'journal_already_matched', 'journal_already_claimed' => $this->claimOutcome($spaceId, $transactionId, $journalId, $uid),
            'fiscal_period_closed' => 'closed_period',
            'journal_not_available' => 'reversed',
            'permission_denied', 'module_disabled', 'authentication_required' => 'denied',
            default => 'stale',
        };
    }

    /**
     * The transaction is no longer pending. Only an existing match to exactly
     * this journal, claimed under this transaction by the same actor, is an
     * exact retry; anything else belongs to a competing match.
     */
    private function settled(int $spaceId, int $transactionId, int $journalId, string $uid): string {
        $q = $this->db->getQueryBuilder();
        $q->select('status', 'matched_journal_id')->from('lfb_transactions')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($transactionId, IQueryBuilder::PARAM_INT)));
        $tx = $q->executeQuery()->fetchAssociative();
        if ($tx === false) {
            return 'foreign_workspace';
        }
        if ($tx['status'] === 'pending') {
            return 'stale';
        }
        if ($tx['matched_journal_id'] === null || (int)$tx['matched_journal_id'] !== $journalId) {
            return 'competing_claim';
        }
        $c = $this->db->getQueryBuilder();
        $c->select('claimed_by')->from('lf_journal_claims')
            ->where($c->expr()->eq('space_id', $c->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($c->expr()->eq('journal_id', $c->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
            ->andWhere($c->expr()->eq('module_id', $c->createNamedParameter(self::MODULE)))
            ->andWhere($c->expr()->eq('reference', $c->createNamedParameter(self::CLAIM_PREFIX . $transactionId)));
        $by = $c->executeQuery()->fetchOne();
        return $by !== false && (string)$by === $uid ? 'already_matched_by_this_request' : 'competing_claim';
    }

    /** A claim exists: an exact replay by this actor is not a competing claim. */
    private function claimOutcome(int $spaceId, int $transactionId, int $journalId, string $uid): string {
        return $this->settled($spaceId, $transactionId, $journalId, $uid) === 'already_matched_by_this_request'
            ? 'already_matched_by_this_request'
            : 'competing_claim';
    }

    /** The posting of this account is already reconciled; the other side of a transfer does not count. */
    private function journalClaimed(int $spaceId, int $journalId, int $accountId): bool {
        $c = $this->db->getQueryBuilder();
        $c->select('id')->from('lf_journal_claims')
            ->where($c->expr()->eq('space_id', $c->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($c->expr()->eq('journal_id', $c->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
            ->andWhere($c->expr()->eq('module_id', $c->createNamedParameter(self::MODULE)))
            ->andWhere($c->expr()->in('account_id', $c->createNamedParameter([0, $accountId], IQueryBuilder::PARAM_INT_ARRAY)))
            ->setMaxResults(1);
        if ($c->executeQuery()->fetchOne() !== false) {
            return true;
        }
        $m = $this->db->getQueryBuilder();
        $m->select('id')->from('lfb_transactions')
            ->where($m->expr()->eq('space_id', $m->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($m->expr()->eq('matched_journal_id', $m->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
            ->andWhere($m->expr()->eq('bank_account_id', $m->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        return $m->executeQuery()->fetchOne() !== false;
    }

    private function uid(): string {
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null || $uid === '') {
            throw new DomainException('authentication_required');
        }
        return $uid;
    }

    /** @return array<string,mixed> */
    public function candidates(int $spaceId, int $transactionId, int $windowDays = 3, int $afterId = 0): array {
        $this->authorize($spaceId);
        if ($windowDays < 0 || $windowDays > self::MAX_WINDOW_DAYS) {
            throw new DomainException('invalid_reconciliation_window');
        }
        if ($afterId < 0) {
            throw new DomainException('invalid_cursor');
        }
        $evidence = $this->pending($spaceId, $transactionId);
        $accountId = (int)$evidence['bank_account_id'];
        $amount = (int)$evidence['amount_minor'];
        $currency = $this->finance->requireBankAccount($spaceId, self::MODULE, $accountId);
        $booking = (string)$evidence['booking_date'];
        if (!preg_match('/\A(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $booking)) {
            throw new DomainException('invalid_date');
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $booking, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $booking) {
            throw new DomainException('invalid_date');
        }
        // Compare DateTime objects: a five-digit year would not sort lexically.
        $through = min(new \DateTimeImmutable('9999-12-31', new \DateTimeZone('UTC')),
            $date->modify('+' . $windowDays . ' days'))->format('Y-m-d');
        $from = max(new \DateTimeImmutable('0001-01-01', new \DateTimeZone('UTC')),
            $date->modify('-' . $windowDays . ' days'))->format('Y-m-d');

        // The classification is about the entire filtered result, even on a
        // final page containing only one row. A bounded two-row probe suffices.
        $probe = $this->eligible($spaceId, $accountId, $amount, $currency, $from, $through);
        $first = $probe->selectDistinct('j.id')->orderBy('j.id', 'ASC')
            ->setMaxResults(2)->executeQuery()->fetchAllAssociative();
        $classification = match (count($first)) {
            0 => 'no_candidate',
            1 => 'unique',
            default => 'ambiguous',
        };

        $q = $this->eligible($spaceId, $accountId, $amount, $currency, $from, $through);
        $raw = $q->selectDistinct('j.id')->addSelect('j.effective_on', 'j.memo')
            ->andWhere($q->expr()->gt('j.id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('j.id', 'ASC')->setMaxResults(self::PAGE_SIZE + 1)
            ->executeQuery()->fetchAllAssociative();
        $more = count($raw) > self::PAGE_SIZE;
        $rows = [];
        foreach (array_slice($raw, 0, self::PAGE_SIZE) as $row) {
            $rows[] = [
                'journalId' => (int)$row['id'],
                'effectiveOn' => (string)$row['effective_on'],
                'description' => (string)$row['memo'],
                'accountId' => $accountId,
                'amountMinor' => $amount,
                'currency' => $currency,
                'reasons' => [
                    'same_account', 'exact_signed_amount',
                    $row['effective_on'] === $booking ? 'same_booking_date' : 'within_date_window',
                ],
            ];
        }

        // Suggestions never reserve or claim anything. Recheck the selected
        // statement and actor after the read; match independently revalidates
        // the journal under its transactional claim and uniqueness rules.
        $this->authorize($spaceId);
        $current = $this->pending($spaceId, $transactionId);
        if ($current !== $evidence
            || $currency !== $this->finance->requireBankAccount($spaceId, self::MODULE, $accountId)) {
            throw new DomainException('reconciliation_evidence_changed');
        }
        // Candidate eligibility can change between the probe and page, e.g.
        // another actor claims a journal. Report an incomplete lookup rather
        // than asserting a false unique/no-candidate classification.
        $consistent = $afterId > 0 || (count($rows) === 0 && $classification === 'no_candidate')
            || (count($rows) === 1 && $classification === 'unique')
            || (count($rows) >= 2 && $classification === 'ambiguous');
        return [
            'contractVersion' => 1,
            'transactionId' => $transactionId,
            'evidence' => [
                'accountId' => $accountId,
                'amountMinor' => $amount,
                'currency' => $currency,
                'bookingDate' => $booking,
                'sourceReference' => (string)$evidence['external_id'],
                // Ledger external_key is an idempotency key, not a bank
                // source reference. Do not equate unrelated namespaces.
                'sourceReferenceComparison' => 'unavailable',
                'windowDays' => $windowDays,
                'from' => $from,
                'through' => $through,
            ],
            'status' => $more || !$consistent ? 'incomplete_lookup' : $classification,
            'candidateStatus' => $consistent ? $classification : 'unconfirmed',
            'candidates' => $rows,
            'nextAfterId' => $more ? $rows[count($rows) - 1]['journalId'] : null,
        ];
    }

    private function authorize(int $spaceId): void {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.reconcile');
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'ledger.read');
        // A candidate must be visible to an actor allowed to claim it.
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'ledger.post');
    }

    private function pending(int $spaceId, int $transactionId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('bank_account_id', 'external_id', 'booking_date', 'amount_minor', 'status')
            ->from('lfb_transactions')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($transactionId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new DomainException('bank_transaction_not_found');
        }
        if ($row['status'] !== 'pending') {
            throw new DomainException('bank_transaction_matched');
        }
        return $row;
    }

    /** Mirrors the scoped posting and journal-claim predicates without locks or mutations. */
    private function eligible(int $spaceId, int $accountId, int $amount, string $currency,
        string $from, string $through): IQueryBuilder {
        $q = $this->db->getQueryBuilder();
        $module = $q->createNamedParameter(self::MODULE);
        return $q->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id AND j.space_id = p.space_id')
            ->leftJoin('j', 'lf_journals', 'r', 'r.reversed_journal_id = j.id AND r.space_id = j.space_id')
            ->leftJoin('j', 'lf_journal_claims', 'c',
                'c.journal_id = j.id AND c.space_id = j.space_id AND c.module_id = ' . $module
                . ' AND (c.account_id = 0 OR c.account_id = p.account_id)')
            ->leftJoin('p', 'lfb_transactions', 'm',
                'm.matched_journal_id = p.journal_id AND m.space_id = p.space_id AND m.bank_account_id = p.account_id')
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('p.account_id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('p.amount_minor', $q->createNamedParameter($amount, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('p.currency', $q->createNamedParameter($currency)))
            ->andWhere($q->expr()->eq('j.status', $q->createNamedParameter('posted')))
            ->andWhere($q->expr()->isNull('j.reversed_journal_id'))
            ->andWhere($q->expr()->isNull('r.id'))
            ->andWhere($q->expr()->isNull('c.id'))
            ->andWhere($q->expr()->isNull('m.id'))
            ->andWhere($q->expr()->gte('j.effective_on', $q->createNamedParameter($from)))
            ->andWhere($q->expr()->lte('j.effective_on', $q->createNamedParameter($through)));
    }
}
