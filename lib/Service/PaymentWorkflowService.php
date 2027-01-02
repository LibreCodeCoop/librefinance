<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\Domain\Banking\ChargeService;
use OCA\LibreFinance\Domain\Invoicing\InvoiceService;
use OCA\LibreFinance\Domain\Obligations\ObligationService;
use OCA\LibreFinance\Domain\Obligations\PaymentList;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * One user payment action, one financial journal and one linked settlement.
 *
 * A double-entry cash journal and its linked invoice allocation/obligation
 * settlement are committed together, or neither exists. No external bank
 * transfer or fiscal issuance happens here.
 */
final class PaymentWorkflowService {
    private const MAX_MINOR = 9000000000000;

    public function __construct(
        private FinanceApi $finance,
        private LedgerService $ledger,
        private InvoiceService $invoices,
        private ObligationService $obligations,
        private IDBConnection $db,
        private FiscalPeriodService $periods,
        private ReceiptNumberService $receipts,
        private CategoryService $categories,
        private AccrualPostingService $accruals,
        private ?BusinessClock $clock = null,
    ) {}

    /** Autowired; resolved lazily so older manual constructions stay valid. */
    private function clock(): BusinessClock {
        return $this->clock ??= \OCP\Server::get(BusinessClock::class);
    }

    /** @return array<string,int|string|bool> */
    public function forInvoice(int $spaceId, int $invoiceId,
        int $bankAccountId, int $counterAccountId, int $amountMinor,
        string $paidOn, string $operationKey): array {
        return $this->pay('invoice', $spaceId, $invoiceId, $bankAccountId,
            $counterAccountId, $amountMinor, $paidOn, $operationKey);
    }

    /** @return array<string,int|string|bool> */
    public function forObligation(int $spaceId, int $obligationId,
        int $bankAccountId, int $counterAccountId, int $amountMinor,
        string $paidOn, string $operationKey): array {
        return $this->pay('obligation', $spaceId, $obligationId, $bankAccountId,
            $counterAccountId, $amountMinor, $paidOn, $operationKey);
    }

    /**
     * Payments that already happened, one per bill. Each row is a payment of its own, recorded or refused
     * alone: a refused row never undoes the others, and the same request sent again records only what is
     * missing. The role is checked again for every row, so access revoked meanwhile stops the rest.
     *
     * @param array<array-key,mixed> $rows
     * @return array{recorded:int,refused:int,results:list<array{obligationId:int,recorded:bool,replayed:bool,journalId:?int,receiptNumber:?string,error:?string}>}
     */
    public function forSeveral(int $spaceId, int $bankAccountId, string $paidOn, array $rows): array {
        $this->finance->requireModuleCapability($spaceId, 'librefinance_obligations', 'obligations.manage');
        $rows = PaymentList::parse($rows);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $paidOn);
        if (!$date || $date->format('Y-m-d') !== $paidOn) {
            throw new DomainException('invalid_date');
        }
        $this->finance->requireBankAccount($spaceId, 'librefinance_obligations', $bankAccountId);
        $results = [];
        foreach ($rows as $row) {
            try {
                $invoiceId = $this->obligations->show($spaceId, $row['obligationId'])['obligation']['linkedInvoiceId'];
                $paid = $invoiceId !== null
                    ? $this->forInvoice($spaceId, (int)$invoiceId, $bankAccountId, $row['counterAccountId'],
                        $row['amountMinor'], $paidOn, $row['operationKey'])
                    : $this->forObligation($spaceId, $row['obligationId'], $bankAccountId, $row['counterAccountId'],
                        $row['amountMinor'], $paidOn, $row['operationKey']);
                $results[] = ['obligationId' => $row['obligationId'], 'recorded' => true, 'replayed' => (bool)$paid['replayed'],
                    'journalId' => (int)$paid['journalId'],
                    'receiptNumber' => ($paid['receiptNumber'] ?? null) === null ? null : (string)$paid['receiptNumber'],
                    'error' => null];
            } catch (DomainException $e) {
                $results[] = ['obligationId' => $row['obligationId'], 'recorded' => false, 'replayed' => false,
                    'journalId' => null, 'receiptNumber' => null, 'error' => $e->getMessage()];
            }
        }
        $recorded = count(array_filter($results, static fn (array $result): bool => $result['recorded']));
        return ['recorded' => $recorded, 'refused' => count($results) - $recorded, 'results' => $results];
    }

    /**
     * Reverse one recorded invoice payment (estorno) in one transaction: the invoice claim on its journal
     * is released, the inverse journal is posted today through the native reversal, the allocation and its
     * obligation settlement are removed (the document is open again for that amount) and a history row
     * keeps what was undone. A bank charge settled by that payment is marked reversed, so it never
     * settles again. A bank statement match of the original journal stays: the money did move, and the
     * reversal journal is the entry for the refund or correction. A payment dated in a closed period is
     * refused (fiscal_period_closed); reopen the period first. Idempotent per allocation and per key.
     *
     * @return array{replayed:bool,invoiceId:int,allocationId:int,journalId:int,reversalJournalId:int,amountMinor:int,status:string,paidMinor:int}
     */
    public function reverseInvoicePayment(int $spaceId, int $invoiceId, int $allocationId,
        string $reason, string $operationKey): array {
        $reason = trim($reason);
        if ($invoiceId < 1 || $allocationId < 1) {
            throw new DomainException('allocation_not_found');
        }
        if ($reason === '' || mb_strlen($reason) > 255 || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new DomainException('invalid_reason');
        }
        if (!preg_match('/^[A-Za-z0-9_.:-]{12,64}$/D', $operationKey)) {
            throw new DomainException('invalid_idempotency_key');
        }
        return $this->undoInvoicePayment($spaceId, $invoiceId, $allocationId, $reason, $operationKey, false);
    }

    /**
     * Unlink a movement from the document it was linked to by mistake. The money did move, so its journal,
     * bank match and balances stay exactly as they are; only the link, its settlement and the paid amount of
     * the document are undone, with the same history row as a reversal but no reversal journal (0). Refused
     * for a payment made by a charge or a payment batch, which would still count it as settled.
     *
     * @return array{replayed:bool,invoiceId:int,allocationId:int,journalId:int,amountMinor:int,status:string,paidMinor:int}
     */
    public function unlinkInvoicePayment(int $spaceId, int $invoiceId, int $allocationId, string $operationKey): array {
        if ($invoiceId < 1 || $allocationId < 1) {
            throw new DomainException('allocation_not_found');
        }
        if (!preg_match('/^[A-Za-z0-9_.:-]{12,64}$/D', $operationKey)) {
            throw new DomainException('invalid_idempotency_key');
        }
        $result = $this->undoInvoicePayment($spaceId, $invoiceId, $allocationId, 'unlinked', $operationKey, true);
        unset($result['reversalJournalId']);
        return $result;
    }

    /** @return array{replayed:bool,invoiceId:int,allocationId:int,journalId:int,reversalJournalId:int,amountMinor:int,status:string,paidMinor:int} */
    private function undoInvoicePayment(int $spaceId, int $invoiceId, int $allocationId,
        string $reason, string $operationKey, bool $keepMovement): array {
        $this->finance->requireModuleCapability($spaceId, 'librefinance_invoicing', 'invoice.manage');
        $hash = hash('sha256', json_encode($keepMovement ? [$invoiceId, $allocationId, 'unlink']
            : [$invoiceId, $allocationId], JSON_THROW_ON_ERROR));
        for ($busyRetries = 0; ; ) {
            try {
                return $this->undoInvoicePaymentOnce($spaceId, $invoiceId, $allocationId, $reason,
                    $operationKey, $hash, $keepMovement);
            } catch (DomainException $e) {
                if (!FiscalPeriodService::isRetryableBusy($e) || $busyRetries >= 19) {
                    throw $e;
                }
                ++$busyRetries;
                usleep(30000);
            }
        }
    }

    /** @return array{replayed:bool,invoiceId:int,allocationId:int,journalId:int,reversalJournalId:int,amountMinor:int,status:string,paidMinor:int} */
    private function undoInvoicePaymentOnce(int $spaceId, int $invoiceId, int $allocationId,
        string $reason, string $key, string $hash, bool $keepMovement): array {
        $prior = $this->recordedReversal($spaceId, 'operation_key', $key);
        if ($prior !== null) {
            return $this->reversalReplay($spaceId, $prior, $hash);
        }
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $q->select('journal_id')->from('lfi_allocations')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($allocationId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
            $journalId = $q->executeQuery()->fetchOne();
            if ($journalId === false) {
                // Already reversed under another key: the same allocation is never reversed twice.
                $done = $this->recordedReversal($spaceId, 'allocation_id', $allocationId);
                if ($done !== null && (int)$done['invoice_id'] === $invoiceId
                    && ((int)$done['reversal_journal_id'] === 0) === $keepMovement) {
                    $this->db->commit();
                    return $this->reversalReplay($spaceId, $done, (string)$done['request_hash']);
                }
                throw new DomainException('allocation_not_found');
            }
            $journalId = (int)$journalId;
            $this->lockForReversal($spaceId, $journalId);
            try {
                $this->finance->releaseJournalClaim($spaceId, 'librefinance_invoicing', $journalId,
                    'invoice:' . $invoiceId);
            } catch (DomainException $e) {
                if (in_array($e->getMessage(), ['journal_claim_not_found', 'journal_claim_owner_mismatch'], true)) {
                    throw new DomainException('invoice_concurrent_change', previous: $e);
                }
                throw $e;
            }
            if ($keepMovement) {
                $this->requireUnlinkable($spaceId, $journalId);
            }
            $reversal = $keepMovement ? 0
                : (int)$this->ledger->reverse($spaceId, $journalId, ['librefinance_banking'])['id'];
            $result = $this->invoices->reverseAllocation($spaceId, $invoiceId, $allocationId, $journalId,
                $reversal, $reason, $key, $hash);
            $c = $this->db->getQueryBuilder();
            $c->update('lfb_charges')
                ->set('settlement', $c->createNamedParameter(ChargeService::SETTLEMENT_REVERSED))
                ->set('updated_at', $c->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
                ->where($c->expr()->eq('space_id', $c->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($c->expr()->eq('invoice_id', $c->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($c->expr()->eq('journal_id', $c->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
                ->andWhere($c->expr()->eq('settlement', $c->createNamedParameter(ChargeService::SETTLEMENT_SETTLED)))
                ->executeStatement();
            $this->db->commit();
            return ['replayed' => false, 'invoiceId' => $invoiceId, 'allocationId' => $allocationId,
                'journalId' => $journalId, 'reversalJournalId' => $reversal,
                'amountMinor' => $result['amountMinor'], 'status' => $result['status'],
                'paidMinor' => $result['paidMinor']];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            // A concurrent identical request may have committed first: its key or its allocation decides.
            $unique = $e instanceof \OCP\DB\Exception
                && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION;
            if ($unique || ($e instanceof DomainException && in_array($e->getMessage(),
                ['invoice_concurrent_change', 'allocation_not_found', 'journal_not_found', 'invoice_not_paid'], true))) {
                $done = $this->recordedReversal($spaceId, 'operation_key', $key)
                    ?? $this->recordedReversal($spaceId, 'allocation_id', $allocationId);
                if ($done !== null && (int)$done['invoice_id'] === $invoiceId
                    && (int)$done['allocation_id'] === $allocationId
                    && ((int)$done['reversal_journal_id'] === 0) === $keepMovement) {
                    return $this->reversalReplay($spaceId, $done, $hash);
                }
            }
            if ($unique) {
                throw new DomainException('idempotency_conflict', previous: $e);
            }
            throw $e;
        }
    }

    /** A charge or a payment batch that settled with this journal would still say the document is paid. */
    private function requireUnlinkable(int $spaceId, int $journalId): void {
        foreach (['lfb_charges' => 'journal_id', 'lf_payment_batch_items' => 'settled_journal_id'] as $table => $column) {
            $q = $this->db->getQueryBuilder();
            $q->select('id')->from($table)
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq($column, $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
                ->setMaxResults(1);
            if ($q->executeQuery()->fetchOne() !== false) {
                throw new DomainException('payment_unlink_unavailable');
            }
        }
    }

    /**
     * Take every period lock first, in the order of the rest of the ledger: the workspace row (as
     * period definition and closure do), then the period of the payment date and the period of today
     * in ascending date order. Only then are the journal (claim release), the accounts and the journal
     * again (native reversal) and the document rows locked, so no writer that locks a period before
     * accounts or the journal can wait in a cycle with this transaction.
     */
    private function lockForReversal(int $spaceId, int $journalId): void {
        $q = $this->db->getQueryBuilder();
        $q->select('effective_on')->from('lf_journals')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
        $paidOn = $q->executeQuery()->fetchOne();
        if ($paidOn === false) {
            throw new DomainException('journal_not_found');
        }
        $dates = array_values(array_unique([(string)$paidOn, $this->clock()->today($spaceId)]));
        sort($dates, SORT_STRING);
        try {
            $w = $this->db->getQueryBuilder();
            $w->update('lf_spaces')->set('id', 'id')
                ->where($w->expr()->eq('id', $w->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->executeStatement();
        } catch (\OCP\DB\Exception $e) {
            throw new DomainException('account_reference_busy', previous: $e);
        }
        foreach ($dates as $date) {
            // Closed or open is decided again by the release and the reversal; only the lock matters here.
            $this->periods->lockPeriodClosed($spaceId, $date);
        }
    }

    /** @return array<string,mixed>|null */
    private function recordedReversal(int $spaceId, string $column, string|int $value): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('invoice_id', 'allocation_id', 'journal_id', 'reversal_journal_id', 'amount_minor', 'request_hash')
            ->from('lfi_allocation_reversals')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq($column, $q->createNamedParameter($value,
                is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    /**
     * @param array<string,mixed> $prior
     * @return array{replayed:bool,invoiceId:int,allocationId:int,journalId:int,reversalJournalId:int,amountMinor:int,status:string,paidMinor:int}
     */
    private function reversalReplay(int $spaceId, array $prior, string $hash): array {
        if (!hash_equals((string)$prior['request_hash'], $hash)) {
            throw new DomainException('idempotency_conflict');
        }
        $invoice = $this->invoices->show($spaceId, (int)$prior['invoice_id'])['invoice'];
        return ['replayed' => true, 'invoiceId' => (int)$prior['invoice_id'],
            'allocationId' => (int)$prior['allocation_id'], 'journalId' => (int)$prior['journal_id'],
            'reversalJournalId' => (int)$prior['reversal_journal_id'], 'amountMinor' => (int)$prior['amount_minor'],
            'status' => (string)$invoice['status'], 'paidMinor' => (int)$invoice['paid_minor']];
    }

    /**
     * Link a prior posted cash journal to a standalone obligation without
     * generating a new journal. Invoice-born obligations must use their
     * originating commercial document instead.
     *
     * @return array<string,int|string|bool>
     */
    public function linkExistingObligation(int $spaceId, int $obligationId,
        int $bankAccountId, int $journalId, int $amountMinor,
        string $paidOn, string $operationKey): array {
        if ($obligationId < 1 || $bankAccountId < 1 || $journalId < 1
            || $amountMinor < 1 || $amountMinor > self::MAX_MINOR
            || !preg_match('/^[A-Za-z0-9_.:-]{12,55}$/D', $operationKey)) {
            throw new DomainException('invalid_payment');
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $paidOn);
        if (!$date || $date->format('Y-m-d') !== $paidOn) {
            throw new DomainException('invalid_date');
        }
        $this->finance->requireModuleCapability($spaceId, 'librefinance_obligations', 'obligations.manage');
        for ($busyRetries = 0; ; ) {
            try {
                return $this->linkExistingObligationOnce($spaceId, $obligationId,
                    $bankAccountId, $journalId, $amountMinor, $paidOn, $operationKey);
            } catch (DomainException $e) {
                // The period lock maps SQLite contention to
                // account_reference_busy; retry a genuinely new link from a
                // fresh transaction, as LedgerService::reverse does.
                if (!FiscalPeriodService::isRetryableBusy($e) || $busyRetries >= 19) {
                    throw $e;
                }
                ++$busyRetries;
                usleep(30000);
            }
        }
    }

    /** @return array<string,int|string|bool> */
    private function linkExistingObligationOnce(int $spaceId, int $obligationId,
        int $bankAccountId, int $journalId, int $amountMinor,
        string $paidOn, string $operationKey): array {
        // Read-only replay probe before any lock: an already committed link
        // is resolved (or rejected as idempotency_conflict by
        // settleWithJournal) without contending for the period lock.
        $p = $this->db->getQueryBuilder();
        $p->select('id')->from('lfob_settlements')
            ->where($p->expr()->eq('space_id',
                $p->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($p->expr()->eq('obligation_id',
                $p->createNamedParameter($obligationId, IQueryBuilder::PARAM_INT)))
            ->andWhere($p->expr()->eq('operation_key',
                $p->createNamedParameter('lfjournal:' . $operationKey)));
        $recorded = $p->executeQuery()->fetchOne() !== false;
        $this->db->beginTransaction();
        try {
            // Lock order: the period row first. The journal date equals
            // $paidOn (checked below); a new settlement into a closed period
            // is denied, an exact replay of a recorded one is not.
            $periodClosed = $recorded ? false
                : $this->periods->lockPeriodClosed($spaceId, $paidOn);
            $detail = $this->obligations->show($spaceId, $obligationId);
            if ($detail['obligation']['linkedInvoiceId'] !== null) {
                throw new DomainException('invoice_payment_via_allocation');
            }
            $linkBankCurrency = $this->finance->requireBankAccount($spaceId,
                'librefinance_obligations', $bankAccountId);
            if ((string)$detail['obligation']['currency'] !== $linkBankCurrency
                || $linkBankCurrency !== $this->finance->currency($spaceId, 'librefinance_obligations')) {
                throw new DomainException('payment_currency_mismatch');
            }
            $q = $this->db->getQueryBuilder();
            $q->select('effective_on')->from('lf_journals')
                ->where($q->expr()->eq('space_id',
                    $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id',
                    $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
            $effectiveOn = $q->executeQuery()->fetchOne();
            if ($effectiveOn === false) {
                throw new DomainException('journal_not_found');
            }
            if ((string)$effectiveOn !== $paidOn) {
                throw new DomainException('invalid_payment_date');
            }
            $payment = $this->obligations->settleWithJournal($spaceId, $obligationId,
                $amountMinor, $paidOn, 'lfjournal:' . $operationKey,
                $journalId, $bankAccountId);
            if ($periodClosed && !(bool)($payment['replayed'] ?? false)) {
                // Rolls back the settlement written above: nothing persists.
                throw new DomainException('fiscal_period_closed');
            }
            $replayed = (bool)($payment['replayed'] ?? false);
            $receiptNumber = $replayed ? $this->receipts->forJournal($spaceId, $journalId)
                : $this->receipts->assignNext($spaceId, $journalId)['number'];
            $this->db->commit();
            return ['replayed' => $replayed,
                'journalId' => $journalId, 'id' => (int)$payment['id'],
                'sourceId' => $obligationId, 'receiptNumber' => $receiptNumber];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** @return array<string,int|string|bool> */
    private function pay(string $source, int $spaceId, int $sourceId,
        int $bankId, int $counterId, int $amount, string $paidOn, string $key): array {
        if ($sourceId < 1 || $bankId < 1 || $counterId < 1 || $bankId === $counterId
            || $amount < 1 || $amount > self::MAX_MINOR) {
            throw new DomainException('invalid_payment');
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $paidOn);
        if (!$date || $date->format('Y-m-d') !== $paidOn) {
            throw new DomainException('invalid_date');
        }
        if (!preg_match('/^[A-Za-z0-9_.:-]{12,55}$/D', $key)) {
            throw new DomainException('invalid_idempotency_key');
        }

        $module = $source === 'invoice' ? 'librefinance_invoicing' : 'librefinance_obligations';
        $this->finance->requireModuleCapability($spaceId, $module,
            $source === 'invoice' ? 'invoice.manage' : 'obligations.manage');
        // Expected journal request, set once derived, so the recovery below
        // compares the same debit, credit, date and memo as the ledger hash.
        $expected = null;
        $this->db->beginTransaction();
        $control = null;
        try {
            $detail = $source === 'invoice'
                ? $this->invoices->show($spaceId, $sourceId)
                : $this->obligations->show($spaceId, $sourceId);
            if ($source === 'invoice') {
                $invoice = $detail['invoice'];
                if (!in_array($invoice['status'], ['issued', 'partially_paid', 'paid'], true)) {
                    throw new DomainException('invoice_not_issued');
                }
                if ($detail['obligationId'] === null) {
                    throw new DomainException('invoice_obligation_unlinked');
                }
                // The current two-entry cash journal cannot split VAT or tax
                // withholdings. Crediting the gross amount to revenue (or
                // debiting expense) would misstate tax liabilities. Require
                // separately reviewed accounting entries for taxed documents.
                // An accrued document already split them when it was issued: its
                // payment only clears the receivable or payable.
                $control = $this->accruals->controlAccount($spaceId, $sourceId);
                $counterId = $control ?? $counterId;
                if ($control === null && ((int)$invoice['tax_minor'] !== 0
                    || (int)$invoice['withheld_minor'] !== 0)) {
                    throw new DomainException('invoice_tax_allocation_required');
                }
                $kind = $invoice['kind'] === 'invoice' ? 'receivable' : 'payable';
                $description = ($kind === 'receivable' ? 'Recebimento da venda ' : 'Pagamento da compra ')
                    . (string)$invoice['number'];
            } else {
                $obligation = $detail['obligation'];
                if ($obligation['linkedInvoiceId'] !== null) {
                    throw new DomainException('invoice_payment_via_allocation');
                }
                $kind = (string)$obligation['kind'];
                $description = ($kind === 'receivable' ? 'Recebimento do compromisso ' : 'Pagamento do compromisso ')
                    . (string)$obligation['reference'];
            }
            if (!in_array($kind, ['payable', 'receivable'], true)) {
                throw new DomainException('invalid_payment');
            }
            $bankCurrency = $this->finance->requireBankAccount($spaceId, $module, $bankId);
            // Document/obligation, bank account and ledger must share one
            // currency before any journal or settlement is written.
            $documentCurrency = $source === 'invoice'
                ? (string)$invoice['currency'] : (string)$obligation['currency'];
            if ($documentCurrency !== $bankCurrency
                || $documentCurrency !== $this->finance->currency($spaceId, $module)) {
                throw new DomainException('payment_currency_mismatch');
            }
            $account = $this->counterAccount($spaceId, $counterId);
            if ($account === null || !$account['active'] || $account['is_bank']
                || $account['currency'] !== $bankCurrency) {
                throw new DomainException('payment_account_not_found');
            }
            // Without an accrual (AccrualPostingService), issuing a commercial
            // document books no journal. Automatic cash posting then
            // uses revenue/expense once, rather than crediting an unrecognized
            // receivable/debiting an unrecognized payable balance. For existing
            // accrual postings, use the explicit link-existing-journal flow.
            // The document's own category may name a balance sheet account
            // (member capital, an advance): that exact account is accepted.
            if ($source === 'invoice' && $control === null
                && !$this->categories->acceptsDocumentCounterpart($spaceId, (string)$invoice['kind'],
                    $invoice['category_id'] === null ? null : (int)$invoice['category_id'],
                    $counterId, $account['class'])) {
                throw new DomainException('invalid_payment_counterpart');
            }
            $externalKey = 'lfpay:' . $key;
            $bankIn = $kind === 'receivable';
            $debit = $bankIn ? $bankId : $counterId;
            $credit = $bankIn ? $counterId : $bankId;
            $memo = mb_substr($description, 0, 255);
            $expected = [$debit, $credit, $paidOn, $memo];
            $journal = $this->ledger->createJournal($spaceId, $debit, $credit,
                $amount, $paidOn, $memo, $externalKey);
            $journalId = (int)$journal['id'];

            if (($journal['replayed'] ?? false) === true) {
                $prior = $this->existingLinkedPayment($source, $spaceId, $sourceId,
                    $bankId, $journalId, $amount);
                if ($prior === null) {
                    throw new DomainException('idempotency_conflict');
                }
                $this->db->commit();
                return ['replayed' => true, 'journalId' => $journalId,
                    'id' => $prior, 'sourceId' => $sourceId,
                    'receiptNumber' => $this->receipts->forJournal($spaceId, $journalId)];
            }

            if ($source === 'invoice') {
                // A paid document accepts only an exact retry of a recorded
                // payment; any new posting must roll back and cannot overpay.
                if ($invoice['status'] === 'paid') {
                    throw new DomainException('invoice_overpayment');
                }
                $payment = $this->invoices->allocate($spaceId, $sourceId,
                    $bankId, $journalId, $amount);
            } else {
                $payment = $this->obligations->settleWithJournal($spaceId, $sourceId,
                    $amount, $paidOn, 'lfpay:' . $key, $journalId, $bankId);
            }
            // The receipt number is taken in the same transaction as the payment.
            $receipt = $this->receipts->assignNext($spaceId, $journalId);
            $this->db->commit();
            return ['replayed' => false, 'journalId' => $journalId,
                'id' => (int)$payment['id'], 'sourceId' => $sourceId,
                'receiptNumber' => $receipt['number']];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($expected !== null && $e instanceof DomainException
                && in_array($e->getMessage(), ['fiscal_period_closed', 'account_reference_busy'], true)) {
                // An identical payment may have committed after this request's
                // replay lookup (and the period closed afterwards). The nested
                // ledger recovery cannot see it from inside this rollback-only
                // transaction, so reconcile here, after the outer transaction
                // is left, from a fresh snapshot: a replay is never denied.
                $replay = $this->committedPaymentReplay($source, $spaceId, $sourceId,
                    $bankId, $amount, 'lfpay:' . $key, $expected);
                if ($replay !== null) {
                    return $replay;
                }
            }
            throw $e;
        }
    }

    /**
     * Read-only lookup of an already committed identical payment (same
     * idempotency key, journal, bank account and amount) and its payment link.
     * Runs with no open transaction; writes nothing.
     *
     * The ledger owns the exact-request comparison (debit, credit, amount,
     * date and memo); a key reused for a different request raises
     * idempotency_conflict instead of replaying.
     *
     * @param array{0:int,1:int,2:string,3:string} $expected debit, credit, date, memo
     * @return array<string,int|string|bool>|null
     */
    private function committedPaymentReplay(string $source, int $spaceId, int $sourceId,
        int $bankId, int $amount, string $externalKey, array $expected): ?array {
        $journalId = $this->ledger->committedJournalReplayId($spaceId, $expected[0],
            $expected[1], $amount, $expected[2], $expected[3], $externalKey);
        if ($journalId === null) {
            return null;
        }
        // Fresh short transaction so the lookup is routed to the primary.
        $prior = null;
        $open = false;
        try {
            $this->db->beginTransaction();
            $open = true;
            $prior = $this->existingLinkedPayment($source, $spaceId, $sourceId,
                $bankId, $journalId, $amount);
            $this->db->commit();
            $open = false;
        } catch (\Throwable) {
            if ($open) {
                try {
                    $this->db->rollBack();
                } catch (\Throwable) {
                    // lookup failed; the original error is preserved by the caller
                }
            }
            $prior = null;
        }
        if ($prior === null) {
            return null;
        }
        return ['replayed' => true, 'journalId' => (int)$journalId,
            'id' => $prior, 'sourceId' => $sourceId,
            'receiptNumber' => $this->receipts->forJournal($spaceId, (int)$journalId)];
    }

    /** @return array{class:string,currency:string,active:bool,is_bank:bool}|null */
    private function counterAccount(int $spaceId, int $id): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('class', 'currency', 'active', 'is_bank')->from('lf_accounts')
            ->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) return null;
        return ['class' => (string)$row['class'], 'currency' => (string)$row['currency'],
            'active' => (bool)$row['active'], 'is_bank' => (bool)$row['is_bank']];
    }

    private function existingLinkedPayment(string $source, int $spaceId, int $sourceId,
        int $bankId, int $journalId, int $amount): ?int {
        $q = $this->db->getQueryBuilder();
        if ($source === 'invoice') {
            $q->select('id')->from('lfi_allocations')
                ->where($q->expr()->eq('invoice_id',
                    $q->createNamedParameter($sourceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('bank_account_id',
                    $q->createNamedParameter($bankId, IQueryBuilder::PARAM_INT)));
        } else {
            $q->select('id')->from('lfob_settlements')
                ->where($q->expr()->eq('obligation_id',
                    $q->createNamedParameter($sourceId, IQueryBuilder::PARAM_INT)));
        }
        $q->andWhere($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('journal_id',
                $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('amount_minor',
                $q->createNamedParameter($amount, IQueryBuilder::PARAM_INT)));
        $found = $q->executeQuery()->fetchOne();
        return $found === false ? null : (int)$found;
    }
}
