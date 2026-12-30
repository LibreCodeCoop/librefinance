<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\CashRegister;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\AccrualPlan;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\AccountReferenceGuard;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\FiscalPeriodService;
use OCA\LibreFinance\Service\JournalClaimService;
use OCA\LibreFinance\Service\LedgerService;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Sessions of a cash register: counted when it opens and when it closes, compared with the ledger between.
 *
 * A register is one of the cash and bank accounts of the workspace. Its movements are the entries of that
 * account, whatever screen recorded them; a session only marks where they start and end. Opening, closing
 * and approving lock the account like every posting does, so an entry is always inside or outside.
 *
 * A closed session never changes. Its difference is posted only when somebody with permission approves it.
 * Until then the next session starts from what was counted, not from the ledger.
 */
final class CashSessionService {
    public const OWNER = 'librefinance_cash';
    private const MAX_ENTRIES = 500;

    public function __construct(
        private AccessService $access,
        private LedgerService $ledger,
        private JournalClaimService $claims,
        private FiscalPeriodService $periods,
        private AccountReferenceGuard $accounts,
        private WriteService $write,
        private BusinessClock $clock,
        private IDBConnection $db,
    ) {}

    /** @return array{sessions:list<array<string,mixed>>} the newest first */
    public function list(int $spaceId, int $accountId = 0, int $limit = 50, int $beforeId = 0): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        if ($accountId < 0 || $beforeId < 0 || $limit < 1 || $limit > 100) {
            throw new DomainException('invalid_filter');
        }
        $q = $this->sessions($spaceId);
        if ($accountId > 0) {
            $q->andWhere($q->expr()->eq('s.account_id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
        }
        if ($beforeId > 0) {
            $q->andWhere($q->expr()->lt('s.id', $q->createNamedParameter($beforeId, IQueryBuilder::PARAM_INT)));
        }
        $q->orderBy('s.id', 'DESC')->setMaxResults($limit);
        return ['sessions' => array_map(fn(array $r): array => $this->present($spaceId, $r), $q->executeQuery()->fetchAllAssociative())];
    }

    /** @return array<string,mixed> the session with its entries */
    public function show(int $spaceId, int $sessionId): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        $row = $this->session($spaceId, $sessionId);
        $q = $this->entries($spaceId, $row);
        $q->select('j.id', 'j.effective_on', 'j.memo', 'j.created_by')
            ->selectAlias($q->createFunction('SUM(p.amount_minor)'), 'amount')
            ->groupBy('j.id', 'j.effective_on', 'j.memo', 'j.created_by')->orderBy('j.id', 'DESC')->setMaxResults(self::MAX_ENTRIES + 1);
        $entries = $q->executeQuery()->fetchAllAssociative();
        return $this->present($spaceId, $row) + ['entries' => array_map(static fn(array $r): array => ['journalId' => (int)$r['id'],
            'date' => (string)$r['effective_on'], 'memo' => (string)$r['memo'], 'amountMinor' => (int)$r['amount'],
            'createdBy' => (string)$r['created_by']], array_slice($entries, 0, self::MAX_ENTRIES)), 'moreEntries' => count($entries) > self::MAX_ENTRIES];
    }

    /**
     * What a register should hold now, to compare with the count before it opens.
     *
     * @return array{accountId:int,bookMinor:int,openSessionId:?int}
     */
    public function register(int $spaceId, int $accountId): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        $this->requireRegister($spaceId, $accountId);
        $q = $this->sessions($spaceId);
        $q->andWhere($q->expr()->eq('s.open_account_id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
        $open = $q->executeQuery()->fetchAssociative();
        return ['accountId' => $accountId, 'bookMinor' => $this->book($spaceId, $accountId), 'openSessionId' => $open === false ? null : (int)$open['id']];
    }

    /** @return array<string,mixed> */
    public function open(int $spaceId, int $accountId, int $openingMinor, string $operationKey): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        self::key($operationKey);
        CashCount::counted($openingMinor);
        $hash = hash('sha256', json_encode([$accountId, $openingMinor], JSON_THROW_ON_ERROR));
        return $this->atomic(function () use ($spaceId, $accountId, $openingMinor, $operationKey, $hash): array {
            $this->accounts->reserve($spaceId, $accountId, true);
            $done = $this->recorded($spaceId, $operationKey, $hash);
            if ($done !== null) {
                return $this->show($spaceId, $done);
            }
            $this->requireRegister($spaceId, $accountId);
            if ($this->register($spaceId, $accountId)['openSessionId'] !== null) {
                throw new DomainException('cash_session_already_open');
            }
            $this->write->insert('lfcr_sessions', ['space_id' => $spaceId, 'account_id' => $accountId, 'open_account_id' => $accountId,
                'status' => 'open', 'opened_on' => $this->clock->today($spaceId), 'book_minor' => $this->book($spaceId, $accountId),
                'opening_minor' => $openingMinor, 'first_journal_id' => $this->lastJournal($spaceId, $accountId),
                'operation_key' => $operationKey, 'request_hash' => $hash, 'opened_by' => $this->access->uid(), 'opened_at' => time()]);
            return $this->show($spaceId, (int)$this->recorded($spaceId, $operationKey, $hash));
        });
    }

    /**
     * Put money in the drawer or take it out, against another account such as the safe or the bank.
     *
     * @return array<string,mixed>
     */
    public function move(int $spaceId, int $sessionId, string $direction, int $amountMinor, int $otherAccountId, string $memo, string $operationKey): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        self::key($operationKey);
        if (!in_array($direction, ['in', 'out'], true) || $amountMinor < 1 || $amountMinor > CashCount::MAX_MINOR) {
            throw new DomainException('invalid_cash_amount');
        }
        return $this->atomic(function () use ($spaceId, $sessionId, $direction, $amountMinor, $otherAccountId, $memo, $operationKey): array {
            $session = $this->session($spaceId, $sessionId);
            $account = (int)$session['account_id'];
            $key = 'cash:' . $sessionId . ':' . substr(hash('sha256', $operationKey), 0, 40);
            $earlier = $this->journalDate($spaceId, $key);
            if ($otherAccountId === $account) {
                throw new DomainException('cash_account_incompatible');
            }
            if ($earlier === null) {
                // The same order as the ledger, so two requests never wait for each other in a circle.
                foreach ($account < $otherAccountId ? [$account, $otherAccountId] : [$otherAccountId, $account] as $id) {
                    $this->accounts->reserve($spaceId, $id, $id === $account);
                }
                if ($this->session($spaceId, $sessionId)['status'] !== 'open') {
                    throw new DomainException('cash_session_closed');
                }
                $this->requireAccount($spaceId, $otherAccountId, ['asset', 'liability', 'equity']);
                $this->periods->assertPostingAllowed($spaceId, $this->clock->today($spaceId));
            }
            $signed = $direction === 'in' ? $amountMinor : -$amountMinor;
            // A retry reaches the ledger with the first date, which returns that entry or refuses another request.
            $this->ledger->postJournal($spaceId, $earlier ?? $this->clock->today($spaceId), $memo, $key,
                [AccrualPlan::leg($account, $signed), AccrualPlan::leg($otherAccountId, -$signed)]);
            return $this->show($spaceId, $sessionId);
        });
    }

    /**
     * Close with what was counted. $expectedMinor is the amount the person saw, so an entry that arrived in
     * between is reviewed instead of becoming a difference.
     *
     * @return array<string,mixed>
     */
    public function close(int $spaceId, int $sessionId, int $countedMinor, int $expectedMinor, string $explanation): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        CashCount::counted($countedMinor);
        $explanation = trim($explanation);
        if (mb_strlen($explanation) > 500 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $explanation) === 1) {
            throw new DomainException('invalid_text');
        }
        return $this->atomic(function () use ($spaceId, $sessionId, $countedMinor, $expectedMinor, $explanation): array {
            $account = (int)$this->session($spaceId, $sessionId)['account_id'];
            $this->accounts->reserve($spaceId, $account, true, true);
            $session = $this->session($spaceId, $sessionId);
            [$in, $out] = $this->totals($spaceId, $session);
            $result = CashCount::result((int)$session['book_minor'], (int)$session['opening_minor'], $in, $out, $countedMinor);
            if ($session['status'] !== 'open') {
                if ((int)$session['counted_minor'] === $countedMinor && (string)$session['explanation'] === $explanation && $result['expectedMinor'] === $expectedMinor) {
                    return $this->show($spaceId, $sessionId);
                }
                throw new DomainException('cash_session_closed');
            }
            if ($result['expectedMinor'] !== $expectedMinor) {
                throw new DomainException('cash_session_changed');
            }
            if ($explanation === '' && ($result['openingDifferenceMinor'] !== 0 || $result['countDifferenceMinor'] !== 0)) {
                throw new DomainException('cash_explanation_required');
            }
            $q = $this->db->getQueryBuilder();
            $q->update('lfcr_sessions')->set('open_account_id', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL));
            foreach (['status' => 'closed', 'last_journal_id' => max((int)$session['first_journal_id'], $this->lastJournal($spaceId, $account)),
                'in_minor' => $in, 'out_minor' => $out, 'counted_minor' => $countedMinor, 'difference_minor' => $result['differenceMinor'],
                'explanation' => $explanation, 'closed_on' => $this->clock->today($spaceId), 'closed_by' => $this->access->uid(),
                'closed_at' => time()] as $column => $value) {
                $q->set($column, $q->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
            }
            $q->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($sessionId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter('open')));
            if ($q->executeStatement() !== 1) {
                throw new DomainException('concurrent_change');
            }
            return $this->show($spaceId, $sessionId);
        });
    }

    /**
     * Post the difference of a closed session, so the ledger holds what was counted.
     *
     * @return array<string,mixed>
     */
    public function approve(int $spaceId, int $sessionId, int $accountId, int $differenceMinor, string $postedOn): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.reverse');
        $date = str_contains($postedOn, "\0") ? false : \DateTimeImmutable::createFromFormat('!Y-m-d', $postedOn);
        if ($date === false || $date->format('Y-m-d') !== $postedOn) {
            throw new DomainException('invalid_date');
        }
        return $this->atomic(function () use ($spaceId, $sessionId, $accountId, $differenceMinor, $postedOn): array {
            $session = $this->session($spaceId, $sessionId);
            $register = (int)$session['account_id'];
            foreach ($register < $accountId ? [$register, $accountId] : [$accountId, $register] as $id) {
                $this->accounts->reserve($spaceId, $id, $id === $register);
            }
            $session = $this->session($spaceId, $sessionId);
            if ($session['status'] !== 'closed') {
                throw new DomainException('cash_session_open');
            }
            if ((int)$session['difference_minor'] !== $differenceMinor || $differenceMinor === 0) {
                throw new DomainException('cash_difference_mismatch');
            }
            if ($session['adjustment_id'] !== null) {
                throw new DomainException('cash_difference_already_posted');
            }
            if ($postedOn < $session['closed_on'] || $postedOn > $this->clock->today($spaceId)) {
                throw new DomainException('invalid_date');
            }
            if ($accountId === $register) {
                // Both sides on the register would approve the difference without changing any balance.
                throw new DomainException('cash_account_incompatible');
            }
            $this->requireAccount($spaceId, $accountId, ['revenue', 'expense', 'asset', 'liability']);
            $this->periods->assertPostingAllowed($spaceId, $postedOn);
            $journal = $this->ledger->postJournal($spaceId, $postedOn, mb_substr('Diferença de caixa: ' . $session['explanation'], 0, 255),
                'cash-difference:' . $sessionId . ':' . $this->approvals($spaceId, $sessionId),
                [AccrualPlan::leg($register, $differenceMinor), AccrualPlan::leg($accountId, -$differenceMinor)]);
            if (($journal['replayed'] ?? false) === true) {
                throw new DomainException('idempotency_conflict');
            }
            $this->claims->claim($spaceId, (int)$journal['id'], self::OWNER, 'cash-session:' . $sessionId);
            $this->write->insert('lfcr_adjustments', ['space_id' => $spaceId, 'session_id' => $sessionId, 'active_session_id' => $sessionId,
                'account_id' => $accountId, 'amount_minor' => $differenceMinor, 'journal_id' => (int)$journal['id'],
                'approved_by' => $this->access->uid(), 'approved_at' => time()]);
            return $this->show($spaceId, $sessionId);
        });
    }

    /**
     * Reverse an approved difference; the session is not changed and waits for approval again.
     *
     * @return array<string,mixed>
     */
    public function undoApproval(int $spaceId, int $sessionId, int $journalId): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.reverse');
        return $this->atomic(function () use ($spaceId, $sessionId, $journalId): array {
            $session = $this->session($spaceId, $sessionId);
            $this->accounts->reserve($spaceId, (int)$session['account_id'], true, true);
            $session = $this->session($spaceId, $sessionId);
            if ($session['adjustment_id'] === null || (int)$session['adjustment_journal_id'] !== $journalId) {
                throw new DomainException('cash_difference_not_posted');
            }
            $reversal = (int)$this->ledger->reverse($spaceId, $journalId, [self::OWNER])['id'];
            $q = $this->db->getQueryBuilder();
            $q->update('lfcr_adjustments')->set('active_session_id', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
                ->set('reversal_journal_id', $q->createNamedParameter($reversal, IQueryBuilder::PARAM_INT))
                ->set('undone_by', $q->createNamedParameter($this->access->uid()))
                ->set('undone_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('id', $q->createNamedParameter((int)$session['adjustment_id'], IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->isNotNull('active_session_id'));
            if ($q->executeStatement() !== 1) {
                throw new DomainException('concurrent_change');
            }
            return $this->show($spaceId, $sessionId);
        });
    }

    /** @return array<string,mixed> */
    private function present(int $spaceId, array $row): array {
        [$in, $out] = $row['status'] === 'open' ? $this->totals($spaceId, $row) : [(int)$row['in_minor'], (int)$row['out_minor']];
        $counted = $row['counted_minor'] === null ? null : (int)$row['counted_minor'];
        $result = CashCount::result((int)$row['book_minor'], (int)$row['opening_minor'], $in, $out, $counted);
        return ['id' => (int)$row['id'], 'accountId' => (int)$row['account_id'], 'accountName' => (string)$row['account_name'],
            'currency' => (string)$row['currency'], 'status' => (string)$row['status'], 'openedOn' => (string)$row['opened_on'],
            'openedBy' => (string)$row['opened_by'], 'closedOn' => $row['closed_on'] === null ? null : (string)$row['closed_on'],
            'closedBy' => $row['closed_by'] === null ? null : (string)$row['closed_by'], 'bookMinor' => (int)$row['book_minor'],
            'openingMinor' => (int)$row['opening_minor'], 'inMinor' => $in, 'outMinor' => $out, 'countedMinor' => $counted] + $result
            + ['explanation' => (string)$row['explanation'],
                'approval' => $counted === null || $result['differenceMinor'] === 0 ? 'none' : ($row['adjustment_id'] === null ? 'pending' : 'posted'),
                'adjustmentJournalId' => $row['adjustment_id'] === null ? null : (int)$row['adjustment_journal_id'],
                'approvedBy' => $row['adjustment_id'] === null ? null : (string)$row['adjustment_by']];
    }

    private function sessions(int $spaceId): IQueryBuilder {
        $q = $this->db->getQueryBuilder();
        $q->select('s.*')->selectAlias('a.name', 'account_name')->selectAlias('w.currency', 'currency')->selectAlias('d.id', 'adjustment_id')
            ->selectAlias('d.journal_id', 'adjustment_journal_id')->selectAlias('d.approved_by', 'adjustment_by')
            ->from('lfcr_sessions', 's')
            ->innerJoin('s', 'lf_spaces', 'w', 'w.id = s.space_id')
            ->innerJoin('s', 'lf_accounts', 'a', 'a.id = s.account_id AND a.space_id = s.space_id')
            ->leftJoin('s', 'lfcr_adjustments', 'd', 'd.active_session_id = s.id AND d.space_id = s.space_id')
            ->where($q->expr()->eq('s.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return $q;
    }

    /** @return array<string,mixed> */
    private function session(int $spaceId, int $sessionId): array {
        $q = $this->sessions($spaceId);
        $q->andWhere($q->expr()->eq('s.id', $q->createNamedParameter($sessionId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: throw new DomainException('cash_session_not_found');
    }

    /** Entries of the register in the session; approved differences and their reversals belong to no session. */
    private function entries(int $spaceId, array $session): IQueryBuilder {
        $q = $this->db->getQueryBuilder();
        $q->from('lf_postings', 'p')->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id AND j.space_id = p.space_id')
            ->leftJoin('j', 'lfcr_adjustments', 'd', 'd.space_id = j.space_id AND (d.journal_id = j.id OR d.reversal_journal_id = j.id)')
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('p.account_id', $q->createNamedParameter((int)$session['account_id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNull('d.id'))
            ->andWhere($q->expr()->gt('j.id', $q->createNamedParameter((int)$session['first_journal_id'], IQueryBuilder::PARAM_INT)));
        if ($session['last_journal_id'] !== null) {
            $q->andWhere($q->expr()->lte('j.id', $q->createNamedParameter((int)$session['last_journal_id'], IQueryBuilder::PARAM_INT)));
        }
        return $q;
    }

    /** @return array{int,int} money in and money out, both positive */
    private function totals(int $spaceId, array $session): array {
        $q = $this->entries($spaceId, $session);
        $q->selectAlias($q->createFunction('COALESCE(SUM(CASE WHEN p.amount_minor > 0 THEN p.amount_minor ELSE 0 END), 0)'), 'money_in')
            ->selectAlias($q->createFunction('COALESCE(SUM(CASE WHEN p.amount_minor < 0 THEN -p.amount_minor ELSE 0 END), 0)'), 'money_out');
        $row = $q->executeQuery()->fetchAssociative();
        return [(int)$row['money_in'], (int)$row['money_out']];
    }

    /** What the drawer should hold: the ledger and the differences that were counted but not posted yet. */
    private function book(int $spaceId, int $accountId): int {
        $q = $this->db->getQueryBuilder();
        $q->select($q->createFunction('COALESCE(SUM(amount_minor), 0)'))->from('lf_postings')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('account_id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
        $ledger = (int)$q->executeQuery()->fetchOne();
        $q = $this->db->getQueryBuilder();
        $q->select($q->createFunction('COALESCE(SUM(s.difference_minor), 0)'))->from('lfcr_sessions', 's')
            ->leftJoin('s', 'lfcr_adjustments', 'd', 'd.active_session_id = s.id AND d.space_id = s.space_id')
            ->where($q->expr()->eq('s.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('s.account_id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNull('d.id'));
        return $ledger + (int)$q->executeQuery()->fetchOne();
    }

    private function lastJournal(int $spaceId, int $accountId): int {
        $q = $this->db->getQueryBuilder();
        $q->select($q->createFunction('COALESCE(MAX(journal_id), 0)'))->from('lf_postings')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('account_id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
        return (int)$q->executeQuery()->fetchOne();
    }

    private function approvals(int $spaceId, int $sessionId): int {
        $q = $this->db->getQueryBuilder();
        $q->select($q->createFunction('COUNT(*)'))->from('lfcr_adjustments')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('session_id', $q->createNamedParameter($sessionId, IQueryBuilder::PARAM_INT)));
        return (int)$q->executeQuery()->fetchOne();
    }

    private function journalDate(int $spaceId, string $key): ?string {
        $q = $this->db->getQueryBuilder();
        $q->select('effective_on')->from('lf_journals')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('external_key', $q->createNamedParameter($key)));
        $date = $q->executeQuery()->fetchOne();
        return $date === false ? null : (string)$date;
    }

    /** The session an earlier request with this key opened, if it was the same request. */
    private function recorded(int $spaceId, string $key, string $hash): ?int {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'request_hash')->from('lfcr_sessions')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('operation_key', $q->createNamedParameter($key)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            return null;
        }
        return hash_equals((string)$row['request_hash'], $hash) ? (int)$row['id'] : throw new DomainException('idempotency_conflict');
    }

    private function requireRegister(int $spaceId, int $accountId): void {
        $row = $this->account($spaceId, $accountId);
        if (!(bool)$row['is_bank'] || $row['class'] !== 'asset' || $row['kind'] !== 'leaf') {
            throw new DomainException('cash_account_incompatible');
        }
    }

    /** @param list<string> $classes */
    private function requireAccount(int $spaceId, int $accountId, array $classes): void {
        $row = $this->account($spaceId, $accountId);
        if (!in_array($row['class'], $classes, true) || $row['kind'] !== 'leaf') {
            throw new DomainException('cash_account_incompatible');
        }
    }

    /** @return array<string,mixed> */
    private function account(int $spaceId, int $accountId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('class', 'kind', 'is_bank')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: throw new DomainException('account_not_found');
    }

    private static function key(string $operationKey): void {
        if (preg_match('/^[A-Za-z0-9_.:-]{12,64}$/D', $operationKey) !== 1) {
            throw new DomainException('invalid_idempotency_key');
        }
    }

    /**
     * One transaction, repeated while the database only asks to try again.
     *
     * @param \Closure():array<string,mixed> $work
     * @return array<string,mixed>
     */
    private function atomic(\Closure $work): array {
        for ($attempt = 0; ; ++$attempt) {
            $this->db->beginTransaction();
            try {
                $result = $work();
                $this->db->commit();
                return $result;
            } catch (\Throwable $e) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                $busy = AccountReferenceGuard::isRetryableLockFailure($e)
                    || ($e instanceof DomainException && FiscalPeriodService::isRetryableBusy($e));
                if ($busy && $attempt < 19) {
                    usleep(30000);
                    continue;
                }
                throw $busy && !($e instanceof DomainException) ? new DomainException('account_reference_busy', previous: $e) : $e;
            }
        }
    }
}
