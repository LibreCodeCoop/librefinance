<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Loans;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\AccrualPlan;
use OCA\LibreFinance\Domain\Obligations\ObligationService;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\AccountReferenceGuard;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\CategoryService;
use OCA\LibreFinance\Service\FiscalPeriodService;
use OCA\LibreFinance\Service\JournalClaimService;
use OCA\LibreFinance\Service\LedgerService;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Loans taken: what was received, the installments still to pay and what each payment was made of.
 *
 * Every open installment is a payable, so it appears in the financial movements and in the projected cash
 * flow, but only the loan pays or cancels it: the payment entry separates principal, interest and fees.
 * Installments are paid in order. An early payment replaces the open installments by a new schedule and
 * never touches the paid ones. Payments and early payments are undone by reversal, the newest one first.
 *
 * Interest is an expense on the day the installment is paid; nothing is accrued before.
 */
final class LoanService {
    public const OWNER = 'librefinance_loans';
    private const KEPT_CLAIMS = [self::OWNER, 'librefinance_obligations', 'librefinance_banking'];

    public function __construct(
        private AccessService $access,
        private ObligationService $obligations,
        private LedgerService $ledger,
        private CategoryService $categories,
        private JournalClaimService $claims,
        private FiscalPeriodService $periods,
        private AccountReferenceGuard $accounts,
        private WriteService $write,
        private BusinessClock $clock,
        private IDBConnection $db,
    ) {}

    /** @return array{loans:list<array<string,mixed>>} */
    public function list(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        $q = $this->db->getQueryBuilder();
        $q->select('loan_id')->selectAlias($q->createFunction('MIN(due_on)'), 'next_on')->selectAlias($q->func()->count('*'), 'open_count')
            ->selectAlias($q->createFunction('SUM(interest_minor)'), 'interest')->from('lfl_installments')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('open')))->groupBy('loan_id');
        $open = array_column($q->executeQuery()->fetchAllAssociative(), null, 'loan_id');
        return ['loans' => array_map(static fn(array $loan): array => self::present($loan) + [
            'nextDueOn' => isset($open[$loan['id']]) ? (string)$open[$loan['id']]['next_on'] : null,
            'openInstallments' => (int)($open[$loan['id']]['open_count'] ?? 0),
            'futureInterestMinor' => (int)($open[$loan['id']]['interest'] ?? 0)], $this->rows($spaceId))];
    }

    /** @return array<string,mixed> the loan with its schedule and history */
    public function show(int $spaceId, int $loanId): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        $loan = $this->loan($spaceId, $loanId);
        $q = $this->of('lfl_events', $spaceId, $loanId);
        $q->orderBy('id', 'DESC');
        return self::present($loan) + ['installments' => array_map(static fn(array $r): array => ['id' => (int)$r['id'],
            'number' => (int)$r['installment_no'], 'dueOn' => (string)$r['due_on'], 'principalMinor' => (int)$r['principal_minor'],
            'interestMinor' => (int)$r['interest_minor'], 'feeMinor' => (int)$r['fee_minor'],
            'totalMinor' => (int)$r['principal_minor'] + (int)$r['interest_minor'] + (int)$r['fee_minor'],
            'balanceMinor' => (int)$r['balance_minor'], 'status' => (string)$r['status'],
            'obligationId' => self::nullable($r['obligation_id'])], $this->installments($spaceId, $loanId, ['open', 'paid'])),
            'events' => array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'kind' => (string)$r['kind'],
                'effectiveOn' => (string)$r['effective_on'], 'principalMinor' => (int)$r['principal_minor'],
                'interestMinor' => (int)$r['interest_minor'], 'feeMinor' => (int)$r['fee_minor'],
                'journalId' => self::nullable($r['journal_id']), 'undoneOn' => $r['undone_on'] === null ? null : (string)$r['undone_on'],
                'reversalJournalId' => self::nullable($r['reversal_journal_id'])], $q->executeQuery()->fetchAllAssociative())];
    }

    /**
     * The schedule of a loan before it is recorded; writes nothing.
     *
     * @return array{installments:list<array<string,mixed>>,interestMinor:int,feeMinor:int,totalMinor:int}
     */
    public function preview(int $spaceId, string $method, int $principalMinor, string $monthlyRate, int $count, string $firstDueOn, int $feeMinor): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        if ($feeMinor < 0 || $feeMinor > LoanSchedule::MAX_PRINCIPAL) {
            throw new DomainException('invalid_loan');
        }
        $rows = [];
        foreach (LoanSchedule::rows($method, $principalMinor, LoanSchedule::rate($monthlyRate), $count) as $i => $row) {
            $rows[] = ['number' => $i + 1, 'dueOn' => LoanSchedule::dueOn(self::date($firstDueOn), $i)] + $row
                + ['feeMinor' => $feeMinor, 'totalMinor' => $row['principalMinor'] + $row['interestMinor'] + $feeMinor];
        }
        return ['installments' => $rows, 'interestMinor' => array_sum(array_column($rows, 'interestMinor')),
            'feeMinor' => $feeMinor * count($rows), 'totalMinor' => array_sum(array_column($rows, 'totalMinor'))];
    }

    /**
     * Record a loan and create its payables. With a bank account the money received is posted now; without
     * one the balance is already in the ledger, as for a loan that is being paid.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public function record(int $spaceId, array $data, string $operationKey): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        self::key($operationKey);
        $plan = $this->preview($spaceId, $data['method'], $data['principalMinor'], $data['monthlyRate'], $data['count'], $data['firstDueOn'], $data['feeMinor']);
        $name = self::text($data['name'], 160) ?? throw new DomainException('invalid_name');
        $releasedOn = self::date($data['releasedOn']);
        $bank = (int)$data['bankAccountId'];
        $upfront = (int)$data['upfrontFeeMinor'];
        if ($data['firstDueOn'] < $releasedOn || $upfront < 0 || $upfront >= $data['principalMinor'] || $bank < 0 || ($bank === 0 && $upfront > 0)) {
            throw new DomainException('invalid_loan');
        }
        $contact = (int)$data['contactId'];
        $feeAccount = (int)$data['feeAccountId'];
        $hash = self::hash([$name, $releasedOn, $bank, $upfront, $contact, $feeAccount, $data['loanAccountId'], $data['categoryId'], $data['method'],
            $data['principalMinor'], $data['monthlyRate'], $data['count'], $data['firstDueOn'], $data['feeMinor']]);
        return $this->atomic(function () use ($spaceId, $data, $plan, $name, $releasedOn, $bank, $upfront, $contact, $feeAccount, $operationKey, $hash): array {
            $this->requireAccount($spaceId, $data['loanAccountId'], 'liability');
            $category = $this->requireCategory($spaceId, $data['categoryId']);
            if ($feeAccount > 0) {
                $this->requireAccount($spaceId, $feeAccount, 'expense');
            }
            $this->write->insert('lfl_loans', ['space_id' => $spaceId, 'name' => $name, 'contact_id' => $contact ?: null,
                'currency' => $this->currency($spaceId), 'method' => $data['method'], 'principal_minor' => $data['principalMinor'],
                'rate_e8' => LoanSchedule::rate($data['monthlyRate']), 'fee_minor' => $data['feeMinor'], 'released_on' => $releasedOn,
                'loan_account_id' => $data['loanAccountId'], 'fee_account_id' => $feeAccount ?: null, 'category_id' => $data['categoryId'],
                'outstanding_minor' => $data['principalMinor'], 'status' => 'active', 'revision' => 1, 'operation_key' => $operationKey,
                'request_hash' => $hash, 'created_by' => $this->access->uid(), 'created_at' => time()]);
            $loan = $this->loan($spaceId, (int)$this->recorded($spaceId, 'lfl_loans', 'id', $operationKey, $hash));
            $journal = null;
            if ($bank > 0) {
                $this->requireAccount($spaceId, $bank, 'asset', true);
                $journal = $this->post($spaceId, $loan['id'], $releasedOn, 'Empréstimo: ' . $name, 'loan:' . $loan['id'] . ':release',
                    [[$bank, $data['principalMinor'] - $upfront], [$feeAccount ?: $category, $upfront], [$data['loanAccountId'], -$data['principalMinor']]],
                    $upfront > 0 && $feeAccount === 0 ? $data['categoryId'] : null);
            }
            $this->event($spaceId, $loan['id'], 'release', $releasedOn, [$data['principalMinor'], 0, $upfront], null, $journal,
                'loan:' . $loan['id'] . ':release', $hash);
            $this->schedule($spaceId, $loan, $plan['installments'], null);
            return $this->show($spaceId, $loan['id']);
        }, fn(): ?int => $this->recorded($spaceId, 'lfl_loans', 'id', $operationKey, $hash), fn(int $id): array => $this->show($spaceId, $id));
    }

    /**
     * Pay the next open installment in full.
     *
     * @return array<string,mixed>
     */
    public function pay(int $spaceId, int $loanId, int $installmentId, int $bankAccountId, string $paidOn, string $operationKey): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        self::key($operationKey);
        self::date($paidOn);
        $hash = self::hash([$loanId, $installmentId, $bankAccountId, $paidOn]);
        return $this->atomic(function () use ($spaceId, $loanId, $installmentId, $bankAccountId, $paidOn, $operationKey, $hash): array {
            $loan = $this->active($spaceId, $loanId);
            $next = $this->installments($spaceId, $loanId, ['open'])[0] ?? null;
            if ($next === null || (int)$next['id'] !== $installmentId) {
                throw new DomainException('loan_installment_not_next');
            }
            $this->requireDate($spaceId, $loan, $paidOn);
            [$principal, $interest, $fee] = [(int)$next['principal_minor'], (int)$next['interest_minor'], (int)$next['fee_minor']];
            $this->change($spaceId, $loan, ['outstanding_minor' => $loan['outstanding_minor'] - $principal,
                'status' => $loan['outstanding_minor'] === $principal ? 'settled' : 'active']);
            $this->mark($spaceId, [$next], 'paid', 'open');
            $journal = $this->payment($spaceId, $loan, $bankAccountId, $paidOn, $loan['name'] . ', parcela ' . $next['installment_no'],
                [$principal, $interest, $fee], $operationKey);
            $this->obligations->settleWithJournal($spaceId, (int)$next['obligation_id'], $principal + $interest + $fee, $paidOn, $operationKey,
                $journal, $bankAccountId, true);
            $this->event($spaceId, $loanId, 'payment', $paidOn, [$principal, $interest, $fee], $installmentId, $journal, $operationKey, $hash);
            return $this->show($spaceId, $loanId);
        }, fn(): ?int => $this->recorded($spaceId, 'lfl_events', 'loan_id', $operationKey, $hash), fn(int $id): array => $this->show($spaceId, $id));
    }

    /**
     * Pay principal before it is due and recalculate only the open installments: fewer of them (term) or
     * smaller ones (installment). The interest since the last installment is what the lender charged.
     *
     * @return array<string,mixed>
     */
    public function payEarly(int $spaceId, int $loanId, int $principalMinor, int $interestMinor, string $reduce, int $bankAccountId, string $paidOn,
        string $operationKey): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.reverse');
        self::key($operationKey);
        self::date($paidOn);
        if ($principalMinor < 1 || $interestMinor < 0 || $interestMinor > LoanSchedule::MAX_PRINCIPAL || !in_array($reduce, ['term', 'installment'], true)) {
            throw new DomainException('invalid_early_payment');
        }
        $hash = self::hash([$loanId, $principalMinor, $interestMinor, $reduce, $bankAccountId, $paidOn]);
        return $this->atomic(function () use ($spaceId, $loanId, $principalMinor, $interestMinor, $reduce, $bankAccountId, $paidOn, $operationKey, $hash): array {
            $loan = $this->active($spaceId, $loanId);
            $open = $this->installments($spaceId, $loanId, ['open']);
            $this->requireDate($spaceId, $loan, $paidOn);
            if ($open[0]['due_on'] < $paidOn) {
                throw new DomainException('loan_installment_overdue');
            }
            $left = $loan['outstanding_minor'] - $principalMinor;
            if ($left < 0) {
                throw new DomainException('early_payment_exceeds_balance');
            }
            $this->change($spaceId, $loan, ['outstanding_minor' => $left, 'status' => $left === 0 ? 'settled' : 'active']);
            $journal = $this->payment($spaceId, $loan, $bankAccountId, $paidOn, $loan['name'] . ', amortização antecipada',
                [$principalMinor, $interestMinor, 0], $operationKey);
            $event = $this->event($spaceId, $loanId, 'early', $paidOn, [$principalMinor, $interestMinor, 0], null, $journal, $operationKey, $hash);
            $this->mark($spaceId, $open, 'replaced', 'open', $event);
            foreach ($open as $row) {
                $this->obligations->cancel($spaceId, (int)$row['obligation_id'], true);
            }
            if ($left > 0) {
                $keep = $reduce === 'installment' ? null
                    : (int)$open[0]['principal_minor'] + ($loan['method'] === 'fixed' ? (int)$open[0]['interest_minor'] : 0);
                $rows = [];
                foreach (LoanSchedule::rows($loan['method'], $left, $loan['rate_e8'], count($open), $keep) as $i => $row) {
                    $rows[] = $row + ['number' => (int)$open[$i]['installment_no'], 'dueOn' => (string)$open[$i]['due_on'], 'feeMinor' => $loan['fee_minor']];
                }
                $this->schedule($spaceId, $loan, $rows, $event);
            }
            return $this->show($spaceId, $loanId);
        }, fn(): ?int => $this->recorded($spaceId, 'lfl_events', 'loan_id', $operationKey, $hash), fn(int $id): array => $this->show($spaceId, $id));
    }

    /**
     * Undo the newest payment or early payment; without any, remove a loan recorded by mistake.
     *
     * @return array<string,mixed>
     */
    public function undo(int $spaceId, int $loanId, int $eventId, int $expectedRevision): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.reverse');
        return $this->atomic(function () use ($spaceId, $loanId, $eventId, $expectedRevision): array {
            $loan = $this->loan($spaceId, $loanId);
            if ($loan['revision'] !== $expectedRevision) {
                throw new DomainException('concurrent_change');
            }
            $q = $this->of('lfl_events', $spaceId, $loanId);
            $q->andWhere($q->expr()->isNull('undone_on'))->orderBy('id', 'DESC')->setMaxResults(1);
            $event = $q->executeQuery()->fetchAssociative();
            if ($event === false || (int)$event['id'] !== $eventId) {
                throw new DomainException('loan_event_not_newest');
            }
            $journal = self::nullable($event['journal_id']);
            $release = $event['kind'] === 'release';
            $this->change($spaceId, $loan, $release ? ['outstanding_minor' => 0, 'status' => 'removed']
                : ['outstanding_minor' => $loan['outstanding_minor'] + (int)$event['principal_minor'], 'status' => 'active']);
            $reversal = $journal === null ? null : (int)$this->ledger->reverse($spaceId, $journal, self::KEPT_CLAIMS)['id'];
            if ($event['kind'] === 'payment') {
                $paid = array_values(array_filter($this->installments($spaceId, $loanId, ['paid']),
                    static fn(array $r): bool => (int)$r['id'] === (int)$event['installment_id']));
                $this->mark($spaceId, $paid, 'open', 'paid');
                $this->obligations->reopenForLoan($spaceId, (int)$paid[0]['obligation_id'], (int)$journal);
            } else {
                $open = $this->installments($spaceId, $loanId, ['open']);
                $this->mark($spaceId, $open, 'removed', 'open');
                foreach ($open as $row) {
                    $this->obligations->cancel($spaceId, (int)$row['obligation_id'], true);
                }
                $before = array_values(array_filter($this->installments($spaceId, $loanId, ['replaced']),
                    static fn(array $r): bool => (int)$r['replaced_event_id'] === $eventId));
                $this->mark($spaceId, $before, 'open', 'replaced', 0);
                foreach ($before as $row) {
                    $this->payable($spaceId, $loan, $row);
                }
            }
            $u = $this->db->getQueryBuilder();
            $u->update('lfl_events')->set('undone_on', $u->createNamedParameter($this->clock->today($spaceId)))
                ->set('undone_by', $u->createNamedParameter($this->access->uid()))
                ->set('reversal_journal_id', $u->createNamedParameter($reversal, $reversal === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT))
                ->where($u->expr()->eq('id', $u->createNamedParameter($eventId, IQueryBuilder::PARAM_INT)))->executeStatement();
            return $this->show($spaceId, $loanId);
        });
    }

    /**
     * Outstanding principal beside the ledger, by account.
     *
     * @return array{currency:string,accounts:list<array{accountId:int,name:string,loansMinor:int,ledgerMinor:int,differenceMinor:int}>}
     */
    public function reconciliation(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        $loans = [];
        foreach ($this->rows($spaceId) as $loan) {
            $loans[$loan['loan_account_id']] = ($loans[$loan['loan_account_id']] ?? 0) + $loan['outstanding_minor'];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('a.id', 'a.name')->selectAlias($q->createFunction('COALESCE(SUM(p.amount_minor), 0)'), 'total')->from('lf_accounts', 'a')
            ->leftJoin('a', 'lf_postings', 'p', 'p.account_id = a.id AND p.space_id = a.space_id')
            ->where($q->expr()->eq('a.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('a.id', $q->createNamedParameter(array_keys($loans) ?: [0], IQueryBuilder::PARAM_INT_ARRAY)))
            ->groupBy('a.id', 'a.name')->orderBy('a.id', 'ASC');
        return ['currency' => $this->currency($spaceId), 'accounts' => array_map(static fn(array $r): array => ['accountId' => (int)$r['id'],
            'name' => (string)$r['name'], 'loansMinor' => $loans[(int)$r['id']], 'ledgerMinor' => -(int)$r['total'],
            'differenceMinor' => -(int)$r['total'] - $loans[(int)$r['id']]], $q->executeQuery()->fetchAllAssociative())];
    }

    /** @return array<string,mixed> */
    private static function present(array $loan): array {
        return ['id' => $loan['id'], 'name' => $loan['name'], 'contactId' => $loan['contact_id'], 'currency' => $loan['currency'],
            'method' => $loan['method'], 'principalMinor' => $loan['principal_minor'],
            'monthlyRate' => sprintf('%d.%06d', intdiv($loan['rate_e8'], 1000000), $loan['rate_e8'] % 1000000), 'feeMinor' => $loan['fee_minor'],
            'releasedOn' => $loan['released_on'], 'loanAccountId' => $loan['loan_account_id'], 'feeAccountId' => $loan['fee_account_id'],
            'categoryId' => $loan['category_id'], 'outstandingMinor' => $loan['outstanding_minor'], 'status' => $loan['status'],
            'revision' => $loan['revision']];
    }

    /** @param array{int,int,int} $parts principal, interest and fees */
    private function payment(int $spaceId, array $loan, int $bankAccountId, string $paidOn, string $memo, array $parts, string $operationKey): int {
        $this->requireAccount($spaceId, $bankAccountId, 'asset', true);
        [$principal, $interest, $fee] = $parts;
        $category = $this->requireCategory($spaceId, $loan['category_id']);
        return $this->post($spaceId, $loan['id'], $paidOn, $memo, 'loan:' . substr(hash('sha256', $operationKey), 0, 40),
            [[$loan['loan_account_id'], $principal], [$category, $interest], [$loan['fee_account_id'] ?? $category, $fee],
                [$bankAccountId, -$principal - $interest - $fee]],
            $interest > 0 || ($fee > 0 && $loan['fee_account_id'] === null) ? $loan['category_id'] : null);
    }

    /** @param list<array{int,int}> $parts account and signed amount; equal accounts are joined and zeros left out */
    private function post(int $spaceId, int $loanId, string $date, string $memo, string $key, array $parts, ?int $categoryId): int {
        $this->periods->assertPostingAllowed($spaceId, $date);
        $sums = [];
        foreach ($parts as [$account, $amount]) {
            $sums[$account] = ($sums[$account] ?? 0) + $amount;
        }
        $sums = array_filter($sums);
        $journal = $this->ledger->postJournal($spaceId, $date, mb_substr($memo, 0, 255), $key,
            array_map(AccrualPlan::leg(...), array_keys($sums), array_values($sums)), $categoryId);
        if (($journal['replayed'] ?? false) === true) {
            throw new DomainException('idempotency_conflict');
        }
        $this->claims->claim($spaceId, (int)$journal['id'], self::OWNER, 'loan:' . $loanId);
        return (int)$journal['id'];
    }

    /** @param list<array<string,mixed>> $rows */
    private function schedule(int $spaceId, array $loan, array $rows, ?int $eventId): void {
        foreach ($rows as $row) {
            $this->write->insert('lfl_installments', ['space_id' => $spaceId, 'loan_id' => $loan['id'], 'installment_no' => $row['number'],
                'due_on' => $row['dueOn'], 'principal_minor' => $row['principalMinor'], 'interest_minor' => $row['interestMinor'],
                'fee_minor' => $row['feeMinor'], 'balance_minor' => $row['balanceMinor'], 'status' => 'open', 'created_event_id' => $eventId]);
        }
        foreach ($this->installments($spaceId, $loan['id'], ['open']) as $row) {
            $this->payable($spaceId, $loan, $row);
        }
    }

    private function payable(int $spaceId, array $loan, array $row): void {
        $total = (int)$row['principal_minor'] + (int)$row['interest_minor'] + (int)$row['fee_minor'];
        // A payable that was cancelled by an early payment stays cancelled: undoing that creates another one.
        $obligation = $this->obligations->create($spaceId, 'payable', mb_substr($loan['name'], 0, 230) . ' · ' . $row['installment_no'],
            ObligationService::LOAN_REFERENCE . $loan['id'] . '-' . $row['id'] . '-' . $loan['revision'], $total,
            min($loan['released_on'], (string)$row['due_on']), (string)$row['due_on'], $loan['contact_id'], true);
        $q = $this->db->getQueryBuilder();
        $q->update('lfl_installments')->set('obligation_id', $q->createNamedParameter((int)$obligation['id'], IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))->executeStatement();
    }

    /**
     * @param array{int,int,int} $parts principal, interest and fees
     * @return int its id
     */
    private function event(int $spaceId, int $loanId, string $kind, string $on, array $parts, ?int $installmentId, ?int $journalId, string $key,
        string $hash): int {
        $this->write->insert('lfl_events', ['space_id' => $spaceId, 'loan_id' => $loanId, 'kind' => $kind, 'effective_on' => $on,
            'principal_minor' => $parts[0], 'interest_minor' => $parts[1], 'fee_minor' => $parts[2], 'installment_id' => $installmentId,
            'journal_id' => $journalId, 'operation_key' => $key, 'request_hash' => $hash, 'created_by' => $this->access->uid(), 'created_at' => time()]);
        return (int)$this->recorded($spaceId, 'lfl_events', 'id', $key, $hash);
    }

    /** @param list<array<string,mixed>> $rows */
    private function mark(int $spaceId, array $rows, string $status, string $from, ?int $replacedBy = null): void {
        foreach (array_chunk(array_map('intval', array_column($rows, 'id')), 500) as $ids) {
            $q = $this->db->getQueryBuilder();
            $q->update('lfl_installments')->set('status', $q->createNamedParameter($status))
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter($from)))
                ->andWhere($q->expr()->in('id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
            if ($replacedBy !== null) {
                $q->set('replaced_event_id', $q->createNamedParameter($replacedBy ?: null, $replacedBy ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_NULL));
            }
            if ($q->executeStatement() !== count($ids)) {
                throw new DomainException('concurrent_change');
            }
        }
    }

    /** @param array<string,int|string> $values */
    private function change(int $spaceId, array $loan, array $values): void {
        $q = $this->db->getQueryBuilder();
        $q->update('lfl_loans')->set('revision', $q->createNamedParameter($loan['revision'] + 1, IQueryBuilder::PARAM_INT));
        foreach ($values as $column => $value) {
            $q->set($column, $q->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
        }
        $q->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($loan['id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('revision', $q->createNamedParameter($loan['revision'], IQueryBuilder::PARAM_INT)));
        if ($q->executeStatement() !== 1) {
            throw new DomainException('concurrent_change');
        }
    }

    /** @return array<string,mixed> */
    private function active(int $spaceId, int $loanId): array {
        $loan = $this->loan($spaceId, $loanId);
        return $loan['status'] === 'active' ? $loan : throw new DomainException('loan_closed');
    }

    /** Payments follow each other in time, so each one finds the balance the earlier ones left. */
    private function requireDate(int $spaceId, array $loan, string $paidOn): void {
        $q = $this->db->getQueryBuilder();
        $q->select($q->createFunction('MAX(effective_on)'))->from('lfl_events')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('loan_id', $q->createNamedParameter($loan['id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNull('undone_on'));
        if ($paidOn < (string)$q->executeQuery()->fetchOne()) {
            throw new DomainException('loan_payment_out_of_order');
        }
    }

    /** @return list<array<string,mixed>> */
    private function rows(int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfl_loans')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->neq('status', $q->createNamedParameter('removed')))->orderBy('id', 'ASC');
        return array_map(self::typed(...), $q->executeQuery()->fetchAllAssociative());
    }

    /** @return array<string,mixed> */
    private function loan(int $spaceId, int $loanId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfl_loans')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($loanId, IQueryBuilder::PARAM_INT)));
        return self::typed($q->executeQuery()->fetchAssociative() ?: throw new DomainException('loan_not_found'));
    }

    /** @return array<string,mixed> */
    private static function typed(array $row): array {
        foreach (['id', 'principal_minor', 'rate_e8', 'fee_minor', 'loan_account_id', 'category_id', 'outstanding_minor', 'revision'] as $column) {
            $row[$column] = (int)$row[$column];
        }
        foreach (['contact_id', 'fee_account_id'] as $column) {
            $row[$column] = self::nullable($row[$column]);
        }
        return $row;
    }

    private function of(string $table, int $spaceId, int $loanId): IQueryBuilder {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from($table)->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('loan_id', $q->createNamedParameter($loanId, IQueryBuilder::PARAM_INT)));
        return $q;
    }

    /**
     * @param list<string> $statuses
     * @return list<array<string,mixed>> in the order they are paid
     */
    private function installments(int $spaceId, int $loanId, array $statuses): array {
        $q = $this->of('lfl_installments', $spaceId, $loanId);
        $q->andWhere($q->expr()->in('status', $q->createNamedParameter($statuses, IQueryBuilder::PARAM_STR_ARRAY)))
            ->orderBy('installment_no', 'ASC')->addOrderBy('id', 'ASC');
        return $q->executeQuery()->fetchAllAssociative();
    }

    /** What an earlier request with this key made, if it was the same request. */
    private function recorded(int $spaceId, string $table, string $column, string $key, string $hash): ?int {
        $q = $this->db->getQueryBuilder();
        $q->select($column, 'request_hash')->from($table)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('operation_key', $q->createNamedParameter($key)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            return null;
        }
        return hash_equals((string)$row['request_hash'], $hash) ? (int)$row[$column] : throw new DomainException('idempotency_conflict');
    }

    private function requireAccount(int $spaceId, int $accountId, string $class, bool $bank = false): void {
        $this->accounts->reserve($spaceId, $accountId, $bank);
        $q = $this->db->getQueryBuilder();
        $q->select('class', 'kind', 'is_bank')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false || $row['class'] !== $class || $row['kind'] !== 'leaf' || (bool)$row['is_bank'] !== $bank) {
            throw new DomainException('loan_account_incompatible');
        }
    }

    /** @return int the expense account the interest is posted to */
    private function requireCategory(int $spaceId, int $categoryId): int {
        $accountId = $this->categories->resolveForPosting($spaceId, $categoryId);
        try {
            $this->requireAccount($spaceId, $accountId, 'expense');
        } catch (DomainException $e) {
            throw $e->getMessage() === 'loan_account_incompatible' ? new DomainException('loan_category_incompatible') : $e;
        }
        return $accountId;
    }

    private static function hash(array $request): string {
        return hash('sha256', json_encode($request, JSON_THROW_ON_ERROR));
    }

    private static function key(string $operationKey): void {
        if (preg_match('/^[A-Za-z0-9_.:-]{12,64}$/D', $operationKey) !== 1) {
            throw new DomainException('invalid_idempotency_key');
        }
    }

    private function currency(int $spaceId): string {
        $q = $this->db->getQueryBuilder();
        $q->select('currency')->from('lf_spaces')->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return (string)($q->executeQuery()->fetchOne() ?: throw new DomainException('space_not_found'));
    }

    /**
     * One transaction, repeated while the database only asks to try again.
     *
     * @template T of array
     * @param \Closure():T $work
     * @param null|\Closure():?int $replay the loan an earlier equal request created or changed
     * @param null|\Closure(int):T $present
     * @return T
     */
    private function atomic(\Closure $work, ?\Closure $replay = null, ?\Closure $present = null): array {
        for ($attempt = 0; ; ++$attempt) {
            $recorded = $replay === null ? null : $replay();
            if ($recorded !== null && $present !== null) {
                return $present($recorded);
            }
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
                $recorded = $replay === null ? null : $replay();
                if ($recorded !== null && $present !== null) {
                    return $present($recorded);
                }
                throw $busy && !($e instanceof DomainException) ? new DomainException('account_reference_busy', previous: $e) : $e;
            }
        }
    }

    private static function nullable(mixed $id): ?int {
        return $id === null ? null : (int)$id;
    }

    private static function text(string $value, int $max): ?string {
        $value = trim($value);
        if (mb_strlen($value) > $max || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value) === 1) {
            throw new DomainException('invalid_text');
        }
        return $value === '' ? null : $value;
    }

    private static function date(string $value): string {
        $date = str_contains($value, "\0") ? false : \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new DomainException('invalid_date');
        }
        return $value;
    }
}
