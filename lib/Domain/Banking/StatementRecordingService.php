<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\AccountReferenceGuard;
use OCA\LibreFinance\Service\CategoryService;
use OCA\LibreFinance\Service\FiscalPeriodService;
use OCA\LibreFinance\Service\LedgerService;
use OCA\LibreFinance\Service\PaymentWorkflowService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Record the money of a pending statement line that is not in the ledger yet and
 * reconcile the line with it, in one transaction: either both happen or neither.
 * Account, date and amount always come from the statement line, never from the
 * request. Of two people recording the same line only one succeeds, because
 * BankingService::match accepts a pending line once and its refusal undoes the entry.
 */
final class StatementRecordingService {
    private const MODULE = 'librefinance_banking';
    public const KINDS = ['entry', 'transfer', 'payment', 'payments'];
    /** One bank movement rarely settles more, and every payment posts its own entry. */
    public const MAX_PAYMENTS = 50;

    public function __construct(
        private FinanceApi $finance,
        private BankingService $banking,
        private ReconciliationCandidateService $candidates,
        private LedgerService $ledger,
        private CategoryService $categories,
        private PaymentWorkflowService $payments,
        private FiscalPeriodService $periods,
        private AccountReferenceGuard $accountGuard,
        private IDBConnection $db,
    ) {}

    /**
     * @param bool $separateMoney The user confirmed that this is not the other side of a recorded transfer
     * @param array<array-key,mixed> $payments Documents settled together by kind "payments"
     * @return array{id:int,status:string,journalId:int,replayed:bool,otherSideId:?int}
     */
    public function record(int $spaceId, int $transactionId, string $kind, string $operationKey,
        ?int $counterAccountId = null, ?int $categoryId = null, ?int $obligationId = null,
        string $description = '', bool $separateMoney = false, array $payments = []): array {
        $recorded = $this->recordLine($spaceId, $transactionId, $kind, $operationKey, $counterAccountId,
            $categoryId, $obligationId, $description, $separateMoney, $payments);
        // After the commit: the line of the other statement never undoes what was recorded here.
        return $recorded + ['otherSideId' => $this->candidates->matchOtherSide($spaceId, $transactionId, $recorded['journalId'])];
    }

    /** @return array{id:int,status:string,journalId:int,replayed:bool} */
    private function recordLine(int $spaceId, int $transactionId, string $kind, string $operationKey,
        ?int $counterAccountId, ?int $categoryId, ?int $obligationId, string $description, bool $separateMoney,
        array $payments): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.reconcile');
        if (!in_array($kind, self::KINDS, true)) {
            throw new DomainException('invalid_record_kind');
        }
        // PaymentWorkflowService prefixes the key, so its shorter limit applies to every kind.
        if (preg_match('/^[A-Za-z0-9_.:-]{12,55}$/D', $operationKey) !== 1) {
            throw new DomainException('invalid_idempotency_key');
        }
        $parts = $kind === 'payments' ? self::parts($payments) : [];
        $this->db->beginTransaction();
        try {
            $line = $this->line($spaceId, $transactionId);
            if ($line['status'] !== 'pending') {
                $replay = $this->replay($transactionId, $line, $operationKey)
                    ?? throw new DomainException('bank_transaction_matched');
                $this->db->commit();
                return $replay;
            }
            if ($line['amount'] === 0) {
                throw new DomainException('invalid_amount');
            }
            // Lock order of every posting: period first, then category and accounts.
            $this->periods->assertPostingAllowed($spaceId, $line['date']);
            $memo = mb_substr(trim($description) !== '' ? trim($description) : $line['description'], 0, 255);
            $journalId = match ($kind) {
                'payment' => $this->payment($spaceId, $line, $obligationId, $counterAccountId, $operationKey),
                'payments' => $this->payments($spaceId, $line, $counterAccountId, $parts, $memo, $operationKey),
                'transfer' => $this->transfer($spaceId, $line, $counterAccountId, $memo, $operationKey),
                'entry' => $this->entry($spaceId, $line, $counterAccountId, $categoryId, $memo, $operationKey),
            };
            // Checked under the account reservations of the posting, so two people recording the
            // two sides at the same time are seen as well; the refusal undoes the entry.
            if (!$separateMoney && $this->otherSideReconciled($spaceId, $line)) {
                throw new DomainException('transfer_already_recorded');
            }
            $this->banking->match($spaceId, $transactionId, $journalId);
            $this->db->commit();
            return ['id' => $transactionId, 'status' => 'matched', 'journalId' => $journalId, 'replayed' => false];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            // The same request may have finished in parallel: its retry is a replay, not a conflict.
            $replay = $e instanceof DomainException && $e->getMessage() === 'bank_transaction_matched'
                ? $this->replay($transactionId, $this->line($spaceId, $transactionId), $operationKey) : null;
            return $replay ?? throw $e;
        }
    }

    /**
     * @param array{journalId:?int,externalKey:?string} $line
     * @return ?array{id:int,status:string,journalId:int,replayed:bool}
     */
    private function replay(int $transactionId, array $line, string $operationKey): ?array {
        if ($line['journalId'] === null || $line['externalKey'] === null
            || !in_array($line['externalKey'], [$operationKey, 'lfpay:' . $operationKey], true)) {
            return null;
        }
        return ['id' => $transactionId, 'status' => 'matched', 'journalId' => $line['journalId'], 'replayed' => true];
    }

    /** @return array{account:int,date:string,amount:int,description:string,status:string,journalId:?int,externalKey:?string} */
    private function line(int $spaceId, int $transactionId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('t.bank_account_id', 't.booking_date', 't.amount_minor', 't.description', 't.status',
            't.matched_journal_id', 'j.external_key')
            ->from('lfb_transactions', 't')
            ->leftJoin('t', 'lf_journals', 'j', $q->expr()->andX(
                $q->expr()->eq('j.id', 't.matched_journal_id'), $q->expr()->eq('j.space_id', 't.space_id')))
            ->where($q->expr()->eq('t.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('t.id', $q->createNamedParameter($transactionId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new DomainException('bank_transaction_not_found');
        }
        return [
            'account' => (int)$row['bank_account_id'], 'date' => (string)$row['booking_date'],
            'amount' => (int)$row['amount_minor'], 'description' => trim((string)$row['description']),
            'status' => (string)$row['status'],
            'journalId' => $row['matched_journal_id'] === null ? null : (int)$row['matched_journal_id'],
            'externalKey' => $row['external_key'] === null ? null : (string)$row['external_key'],
        ];
    }

    /**
     * Money that is neither a transfer nor the payment of a document. The category names the ledger
     * account, a balance sheet one included (member capital, an advance); without a category the
     * account is explicit and must be revenue for money in or expense for money out.
     *
     * @param array{account:int,date:string,amount:int} $line
     */
    private function entry(int $spaceId, array $line, ?int $counterId, ?int $categoryId, string $memo, string $key): int {
        if ($categoryId !== null) {
            $counterId = $this->categories->resolveForPosting($spaceId, $categoryId);
        }
        $class = $counterId === null ? null : $this->counterClass($spaceId, $counterId);
        if ($counterId === null || $class === null || !$this->categories->acceptsDocumentCounterpart($spaceId,
            $line['amount'] > 0 ? 'invoice' : 'bill', $categoryId, $counterId, $class)) {
            throw new DomainException('invalid_payment_counterpart');
        }
        return $this->post($spaceId, $line, $counterId, $memo, $key, $categoryId);
    }

    /** @param array{account:int,date:string,amount:int} $line */
    private function transfer(int $spaceId, array $line, ?int $otherId, string $memo, string $key): int {
        if ($otherId === null || $otherId === $line['account']) {
            throw new DomainException('invalid_postings');
        }
        $this->finance->requireBankAccount($spaceId, self::MODULE, $otherId);
        return $this->post($spaceId, $line, $otherId, $memo, $key, null);
    }

    /**
     * Settle an open payable or receivable, whole or in part. An invoice is paid through its own flow.
     *
     * @param array{account:int,date:string,amount:int} $line
     */
    private function payment(int $spaceId, array $line, ?int $obligationId, ?int $counterId, string $key): int {
        if ($obligationId === null || $counterId === null) {
            throw new DomainException('invalid_payment');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('o.kind', 'l.invoice_id')->from('lfob_obligations', 'o')
            ->leftJoin('o', 'lf_invoice_obligation_links', 'l', $q->expr()->andX(
                $q->expr()->eq('l.obligation_id', 'o.id'), $q->expr()->eq('l.space_id', 'o.space_id')))
            ->where($q->expr()->eq('o.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('o.id', $q->createNamedParameter($obligationId, IQueryBuilder::PARAM_INT)));
        $target = $q->executeQuery()->fetchAssociative();
        if ($target === false) {
            throw new DomainException('obligation_not_found');
        }
        // Money in never pays a bill, and money out never receives an invoice.
        if ((string)$target['kind'] !== ($line['amount'] > 0 ? 'receivable' : 'payable')) {
            throw new DomainException('invalid_payment');
        }
        $amount = abs($line['amount']);
        $paid = $target['invoice_id'] !== null
            ? $this->payments->forInvoice($spaceId, (int)$target['invoice_id'], $line['account'], $counterId,
                $amount, $line['date'], $key)
            : $this->payments->forObligation($spaceId, $obligationId, $line['account'], $counterId,
                $amount, $line['date'], $key);
        return (int)$paid['journalId'];
    }

    /**
     * One bank movement that settled several documents. Each document is paid in the passage account with
     * its own entry, receipt and rules, and the whole amount moves between that account and the account of
     * the statement, so the passage account ends where it was and the line has its single entry. Undoing
     * one of the payments later leaves its money in the passage account, waiting for its real destination.
     *
     * @param array{account:int,date:string,amount:int} $line
     * @param non-empty-list<array{obligationId:int,amountMinor:int,counterAccountId:int}> $parts
     */
    private function payments(int $spaceId, array $line, ?int $passageId, array $parts, string $memo, string $key): int {
        if ($passageId === null || $passageId === $line['account']) {
            throw new DomainException('invalid_postings');
        }
        if (array_sum(array_column($parts, 'amountMinor')) !== abs($line['amount'])) {
            throw new DomainException('payments_total_mismatch');
        }
        $this->finance->requireBankAccount($spaceId, self::MODULE, $passageId);
        // Every account of the group is reserved first, in the ascending order shared by all postings.
        $accounts = array_unique([$line['account'], $passageId, ...array_column($parts, 'counterAccountId')]);
        sort($accounts, SORT_NUMERIC);
        foreach ($accounts as $account) {
            $this->accountGuard->reserve($spaceId, $account);
        }
        foreach ($parts as $part) {
            $this->payment($spaceId, ['account' => $passageId, 'date' => $line['date'],
                'amount' => $line['amount'] > 0 ? $part['amountMinor'] : -$part['amountMinor']],
                $part['obligationId'], $part['counterAccountId'],
                'group:' . substr(hash('sha256', $key . '|' . $part['obligationId']), 0, 48));
        }
        return $this->transfer($spaceId, $line, $passageId, $memo, $key);
    }

    /**
     * @param array<array-key,mixed> $payments
     * @return non-empty-list<array{obligationId:int,amountMinor:int,counterAccountId:int}>
     */
    private static function parts(array $payments): array {
        $parts = [];
        foreach ($payments as $payment) {
            $part = [];
            foreach (['obligationId', 'amountMinor', 'counterAccountId'] as $field) {
                $value = is_array($payment) ? ($payment[$field] ?? null) : null;
                if (!is_int($value) || $value < 1) {
                    throw new DomainException('invalid_payment');
                }
                $part[$field] = $value;
            }
            // A document listed twice is a mistake of the request, never two payments.
            if (isset($parts[$part['obligationId']])) {
                throw new DomainException('invalid_payment');
            }
            $parts[$part['obligationId']] = $part;
        }
        if ($parts === [] || count($parts) > self::MAX_PAYMENTS) {
            throw new DomainException('invalid_payment');
        }
        // The same order for every request, so two groups never wait for each other's documents.
        ksort($parts, SORT_NUMERIC);
        return array_values($parts);
    }

    /** @param array{account:int,date:string,amount:int} $line */
    private function post(int $spaceId, array $line, int $counterId, string $memo, string $key, ?int $categoryId): int {
        $in = $line['amount'] > 0;
        return (int)$this->ledger->createJournal($spaceId, $in ? $line['account'] : $counterId,
            $in ? $counterId : $line['account'], abs($line['amount']), $line['date'], $memo, $key, $categoryId)['id'];
    }

    private function counterClass(int $spaceId, int $accountId): ?string {
        $q = $this->db->getQueryBuilder();
        $q->select('class', 'is_bank')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false || (bool)$row['is_bank'] ? null : (string)$row['class'];
    }

    /**
     * The same transfer may arrive in both statements. When the line of another account already
     * recorded it, posting it again, as a transfer or as income or expense, would count the money twice.
     *
     * @param array{account:int,date:string,amount:int} $line
     */
    private function otherSideReconciled(int $spaceId, array $line): bool {
        $day = new \DateTimeImmutable($line['date']);
        $q = $this->db->getQueryBuilder();
        $q->select('t.id')->from('lfb_transactions', 't')
            ->innerJoin('t', 'lf_postings', 'p', $q->expr()->andX(
                $q->expr()->eq('p.journal_id', 't.matched_journal_id'), $q->expr()->eq('p.space_id', 't.space_id')))
            ->where($q->expr()->eq('t.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->neq('t.bank_account_id', $q->createNamedParameter($line['account'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('t.amount_minor', $q->createNamedParameter(-$line['amount'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gte('t.booking_date', $q->createNamedParameter(
                $day->modify('-' . ReconciliationCandidateService::TRANSFER_WINDOW_DAYS . ' days')->format('Y-m-d'))))
            ->andWhere($q->expr()->lte('t.booking_date', $q->createNamedParameter(
                $day->modify('+' . ReconciliationCandidateService::TRANSFER_WINDOW_DAYS . ' days')->format('Y-m-d'))))
            ->andWhere($q->expr()->eq('p.account_id', $q->createNamedParameter($line['account'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('p.amount_minor', $q->createNamedParameter($line['amount'], IQueryBuilder::PARAM_INT)))
            // An entry already reconciled in this account is another transfer.
            ->andWhere($q->expr()->notIn('t.matched_journal_id', $q->createFunction($this->reconciledHere($q, $spaceId, $line['account']))))
            ->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    private function reconciledHere(IQueryBuilder $outer, int $spaceId, int $accountId): string {
        $sub = $this->db->getQueryBuilder();
        $sub->select('m.matched_journal_id')->from('lfb_transactions', 'm')
            ->where($sub->expr()->eq('m.space_id', $outer->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($sub->expr()->eq('m.bank_account_id', $outer->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($sub->expr()->isNotNull('m.matched_journal_id'));
        return $sub->getSQL();
    }
}
