<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Invoicing;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\AccrualPlan;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\AccountReferenceGuard;
use OCA\LibreFinance\Service\AccrualPostingService;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\CategoryService;
use OCA\LibreFinance\Service\FiscalPeriodService;
use OCA\LibreFinance\Service\JournalClaimService;
use OCA\LibreFinance\Service\LedgerService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserSession;

/**
 * Credits of customers and suppliers: credit notes and advances.
 *
 * A credit note corrects an issued sale or purchase without changing it.
 *
 * A credit note first settles what is still open of its own document. The rest is money that came in (or
 * went out) for something that was taken back: it stays available to settle another document of the same
 * contact or to be refunded. So an available credit is always backed by a settlement, and the credits of
 * a document together never exceed its total, tax included.
 *
 * Ledger. A document recognized at its issue gets the inverse of its own journal for the credited part;
 * the credit then sits in the receivable or payable account until it is used. A document on the cash
 * basis was never posted, so its credit note posts nothing until money is refunded.
 *
 * An advance is money that came in (or went out) before its document, or above it: a credit without a
 * document. It stays in a liability (or asset) account and becomes revenue or expense only when it settles
 * a document.
 *
 * Every operation is one transaction. Creations are idempotent by operation key, reversals by their
 * nature: a second one returns the first.
 */
final class CreditService {
    public const MODULE = 'librefinance_invoicing';
    private const APPLICATION = 'application';
    private const REFUND = 'refund';
    private const PAGE = 100;
    private const PARTS = ['subtotal_minor', 'tax_minor', 'withheld_minor', 'total_minor'];
    /** A reversal keeps these claims on the original journal, as the reversal of a payment does. */
    private const KEPT_CLAIMS = [self::MODULE, 'librefinance_banking'];

    public function __construct(
        private FinanceApi $finance,
        private InvoiceService $invoices,
        private AccrualPostingService $accruals,
        private LedgerService $ledger,
        private JournalClaimService $claims,
        private CategoryService $categories,
        private FiscalPeriodService $periods,
        private BusinessClock $clock,
        private IDBConnection $db,
        private IUserSession $session,
    ) {}

    /** @return array{invoiceId:int,creditableMinor:int,currency:string,notes:list<array<string,mixed>>} */
    public function ofInvoice(int $spaceId, int $invoiceId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        $invoice = $this->invoice($spaceId, $invoiceId);
        $issued = in_array($invoice['status'], ['issued', 'partially_paid', 'paid'], true);
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfi_credits')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC');
        return ['invoiceId' => $invoiceId, 'currency' => $invoice['currency'],
            'creditableMinor' => $issued ? $invoice['total_minor'] - $this->credited($spaceId, $invoiceId)['total_minor'] : 0,
            'notes' => $this->present($spaceId, $q->executeQuery()->fetchAllAssociative())];
    }

    /** @return array<string,mixed> */
    public function show(int $spaceId, int $creditId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        return $this->present($spaceId, [$this->credit($spaceId, $creditId)])[0];
    }

    /**
     * Issue a credit note for part or all of an issued document.
     *
     * @return array<string,mixed> the credit note, with replayed
     */
    public function issueNote(int $spaceId, int $invoiceId, int $amountMinor, string $issueOn, string $reason,
        string $number, string $operationKey): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.issue');
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        self::amount($amountMinor);
        self::date($issueOn);
        $reason = self::text($reason, 255, 'invalid_reason');
        $number = trim($number) === '' ? '' : self::text($number, 80, 'invalid_number');
        self::key($operationKey);
        $hash = self::hash([$invoiceId, $amountMinor, $issueOn, $reason, $number]);
        $replay = fn(): ?array => $this->replayOf($spaceId, 'lfi_credits', $operationKey, $hash, 'id');
        return $this->atomic($replay, function () use ($spaceId, $invoiceId, $amountMinor, $issueOn, $reason, $number,
            $operationKey, $hash): array {
            $this->periods->assertPostingAllowed($spaceId, $issueOn);
            $invoice = $this->invoice($spaceId, $invoiceId);
            if (!in_array($invoice['status'], ['issued', 'partially_paid', 'paid'], true)) {
                throw new DomainException('invoice_not_issued');
            }
            if ($issueOn < $invoice['issue_on']) {
                throw new DomainException('credit_before_document');
            }
            if ($invoice['contact_id'] === null) {
                throw new DomainException('contact_required');
            }
            $this->requireBookCurrency($spaceId, $invoice['currency']);
            $this->accruals->requireNotWaiting($spaceId, $invoiceId);
            $parts = CreditSplit::next(self::parts($invoice), $this->credited($spaceId, $invoiceId), $amountMinor);
            $number = $number !== '' ? $number : $this->nextNumber($spaceId, $invoice);
            $this->insert('lfi_credits', ['space_id' => $spaceId, 'kind' => $invoice['kind'],
                'contact_id' => $invoice['contact_id'], 'invoice_id' => $invoiceId, 'number' => $number,
                'issue_on' => $issueOn, 'reason' => $reason, 'currency' => $invoice['currency'],
                'status' => 'issued', 'operation_key' => $operationKey, 'request_hash' => $hash,
                'created_by' => $this->uid(), 'created_at' => time()] + $parts);
            $creditId = (int)$this->db->lastInsertId('*PREFIX*lfi_credits');
            $posted = $this->accruals->creditIssued($spaceId, $invoiceId, $creditId, $parts, $issueOn,
                mb_substr(($invoice['kind'] === 'invoice' ? 'Nota de crédito ' : 'Crédito do fornecedor ') . $number, 0, 255));
            if ($posted !== null) {
                $this->claims->claim($spaceId, $posted['journalId'], self::MODULE, 'credit:' . $invoiceId);
            }
            $own = min($amountMinor, $invoice['total_minor'] - $invoice['historical_minor'] - $invoice['paid_minor']);
            $useId = 0;
            if ($own > 0) {
                $useId = $this->insertUse($spaceId, $creditId, self::APPLICATION, $invoiceId, null, $own, $issueOn,
                    $posted['controlAccountId'] ?? null, null, null);
            }
            $this->change($spaceId, $creditId, 0, ['used_minor' => $own, 'journal_id' => $posted['journalId'] ?? null,
                'holding_account_id' => $posted['controlAccountId'] ?? null]);
            $this->invoices->applyCredit($spaceId, $invoiceId, $useId, $own, $issueOn, $invoice['version']);
            $this->audit($spaceId, $invoiceId, 'credit.issued', $reason);
            return ['replayed' => false] + $this->show($spaceId, $creditId);
        }, fn(array $row): array => ['replayed' => true] + $this->show($spaceId, (int)$row['id']));
    }

    /**
     * Record money received from a customer, or paid to a supplier, before its document or above it.
     *
     * With a document, the money first settles what is open there and only the rest is available: that is how
     * an overpayment is recorded, with one bank journal.
     *
     * @param int $holdingAccountId liability account for a customer, asset account for a supplier
     * @param int $counterAccountId as in apply(), when the document is on the cash basis
     * @return array<string,mixed> the credit, with replayed
     */
    public function recordAdvance(int $spaceId, string $kind, int $contactId, int $bankAccountId, int $holdingAccountId,
        int $amountMinor, string $receivedOn, string $description, string $number, int $invoiceId, int $counterAccountId,
        string $operationKey): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        if (!in_array($kind, ['invoice', 'bill'], true)) {
            throw new DomainException('invalid_invoice_kind');
        }
        self::amount($amountMinor);
        self::date($receivedOn);
        $description = self::text($description, 255, 'invalid_reason');
        $number = trim($number) === '' ? '' : self::text($number, 80, 'invalid_number');
        self::key($operationKey);
        $hash = self::hash(['advance', $kind, $contactId, $bankAccountId, $holdingAccountId, $amountMinor, $receivedOn,
            $description, $number, $invoiceId, $counterAccountId]);
        $replay = fn(): ?array => $this->replayOf($spaceId, 'lfi_credits', $operationKey, $hash, 'id');
        return $this->atomic($replay, function () use ($spaceId, $kind, $contactId, $bankAccountId, $holdingAccountId,
            $amountMinor, $receivedOn, $description, $number, $invoiceId, $counterAccountId, $operationKey, $hash): array {
            $this->periods->assertPostingAllowed($spaceId, $receivedOn);
            $this->requireContact($spaceId, $contactId);
            $currency = $this->finance->currency($spaceId, self::MODULE);
            if ($this->finance->requireBankAccount($spaceId, self::MODULE, $bankAccountId) !== $currency) {
                throw new DomainException('payment_currency_mismatch');
            }
            $this->requireHolding($spaceId, $holdingAccountId, $kind === 'invoice' ? 'liability' : 'asset', $currency);
            $this->insert('lfi_credits', ['space_id' => $spaceId, 'kind' => $kind, 'contact_id' => $contactId,
                'invoice_id' => null, 'number' => $number, 'issue_on' => $receivedOn, 'reason' => $description,
                'currency' => $currency, 'subtotal_minor' => $amountMinor, 'tax_minor' => 0, 'withheld_minor' => 0,
                'total_minor' => $amountMinor, 'status' => 'issued', 'holding_account_id' => $holdingAccountId,
                'operation_key' => $operationKey, 'request_hash' => $hash, 'created_by' => $this->uid(), 'created_at' => time()]);
            $creditId = (int)$this->db->lastInsertId('*PREFIX*lfi_credits');
            $number = $number !== '' ? $number : 'AD-' . $creditId;
            $signed = $kind === 'invoice' ? $amountMinor : -$amountMinor;
            $journal = $this->ledger->postJournal($spaceId, $receivedOn, mb_substr('Adiantamento ' . $number . ' ' . $description, 0, 255),
                'credit:' . $creditId . ':advance', [AccrualPlan::leg($bankAccountId, $signed), AccrualPlan::leg($holdingAccountId, -$signed)]);
            if (($journal['replayed'] ?? false) === true) {
                throw new DomainException('idempotency_conflict');
            }
            $this->claims->claim($spaceId, (int)$journal['id'], self::MODULE, 'advance:' . $creditId);
            $this->change($spaceId, $creditId, 0, ['number' => $number, 'journal_id' => (int)$journal['id']]);
            $credit = $this->credit($spaceId, $creditId);
            $this->record($spaceId, $credit, 'credit.advance');
            if ($invoiceId > 0) {
                $target = $this->invoice($spaceId, $invoiceId);
                $open = min($amountMinor, $target['total_minor'] - $target['historical_minor'] - $target['paid_minor']);
                if ($open < 1) {
                    throw new DomainException('credit_exceeds_open_amount');
                }
                $this->settle($spaceId, $credit, $target, $open, $receivedOn, $counterAccountId, null, null);
            }
            return ['replayed' => false] + $this->show($spaceId, $creditId);
        }, fn(array $row): array => ['replayed' => true] + $this->show($spaceId, (int)$row['id']));
    }

    /**
     * Credits of the workspace, or of one contact, newest first.
     *
     * @return array{credits:list<array<string,mixed>>,nextBeforeId:?int}
     */
    public function list(int $spaceId, int $contactId, string $kind, bool $available, int $beforeId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        if ($contactId < 0 || $beforeId < 0) {
            throw new DomainException('invalid_cursor');
        }
        if (!in_array($kind, ['', 'invoice', 'bill'], true)) {
            throw new DomainException('invalid_invoice_kind');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfi_credits')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'DESC')->setMaxResults(self::PAGE + 1);
        if ($contactId > 0) {
            $q->andWhere($q->expr()->eq('contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
        }
        if ($kind !== '') {
            $q->andWhere($q->expr()->eq('kind', $q->createNamedParameter($kind)));
        }
        if ($available) {
            $q->andWhere($q->expr()->eq('status', $q->createNamedParameter('issued')))
                ->andWhere($q->expr()->gt('total_minor', 'used_minor'));
        }
        if ($beforeId > 0) {
            $q->andWhere($q->expr()->lt('id', $q->createNamedParameter($beforeId, IQueryBuilder::PARAM_INT)));
        }
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > self::PAGE;
        $rows = array_slice($rows, 0, self::PAGE);
        return ['credits' => $this->present($spaceId, $rows), 'nextBeforeId' => $more ? (int)end($rows)['id'] : null];
    }

    /**
     * Settle part of a document of the same contact with an available credit.
     *
     * @param int $counterAccountId revenue or expense account of the document that is on the cash basis, when
     *     the credit and the document are not on the same basis; 0 otherwise
     * @return array<string,mixed>
     */
    public function apply(int $spaceId, int $creditId, int $invoiceId, int $amountMinor, string $usedOn,
        int $counterAccountId, string $operationKey): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        self::amount($amountMinor);
        self::date($usedOn);
        self::key($operationKey);
        $hash = self::hash([self::APPLICATION, $creditId, $invoiceId, $amountMinor, $usedOn, $counterAccountId]);
        return $this->useCredit($spaceId, $creditId, $amountMinor, $usedOn, $operationKey, $hash, fn(array $credit): int
            => $this->settle($spaceId, $credit, $this->invoice($spaceId, $invoiceId), $amountMinor, $usedOn, $counterAccountId,
                $operationKey, $hash));
    }

    /**
     * Record that the money of an available credit went back. It does not move money at the bank.
     *
     * @param int $counterAccountId revenue or expense account to debit or credit when the credited document is
     *     on the cash basis; ignored for a document recognized at its issue
     * @return array<string,mixed>
     */
    public function refund(int $spaceId, int $creditId, int $bankAccountId, int $amountMinor, string $paidOn,
        int $counterAccountId, string $operationKey): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        self::amount($amountMinor);
        self::date($paidOn);
        self::key($operationKey);
        $hash = self::hash([self::REFUND, $creditId, $bankAccountId, $amountMinor, $paidOn, $counterAccountId]);
        return $this->useCredit($spaceId, $creditId, $amountMinor, $paidOn, $operationKey, $hash, function (array $credit)
            use ($spaceId, $bankAccountId, $amountMinor, $paidOn, $counterAccountId, $operationKey, $hash): void {
            if ($this->finance->requireBankAccount($spaceId, self::MODULE, $bankAccountId) !== $credit['currency']) {
                throw new DomainException('payment_currency_mismatch');
            }
            $origin = $credit['invoice_id'] === null ? null : $this->invoice($spaceId, $credit['invoice_id']);
            $held = $credit['holding_account_id'] ?? $this->cashCounterpart($spaceId,
                $origin ?? throw new DomainException('invoice_not_found'), $counterAccountId);
            $before = $this->refunded($spaceId, $credit['id']);
            $useId = $this->insertUse($spaceId, $credit['id'], self::REFUND, $credit['invoice_id'], $bankAccountId, $amountMinor,
                $paidOn, null, $operationKey, $hash);
            $journalId = $this->post($spaceId, $credit, $useId, $paidOn, 'Reembolso do crédito ' . $credit['number'],
                $held, $bankAccountId, $amountMinor, $credit['holding_account_id'] === null ? $origin['category_id'] ?? null : null);
            $this->change($spaceId, $credit['id'], $credit['version'], ['used_minor' => $credit['used_minor'] + $amountMinor]);
            if ($credit['holding_account_id'] !== null && $origin !== null) {
                $result = AccrualPlan::result($credit);
                $this->accruals->creditRefunded($spaceId, $origin['id'], $journalId,
                    AccrualPlan::share($result, $before + $amountMinor, $credit['total_minor'])
                        - AccrualPlan::share($result, $before, $credit['total_minor']));
            }
            $this->record($spaceId, $credit, 'credit.refunded');
        });
    }

    /**
     * Undo one use of a credit: the document is open again, or the refund did not happen. The use stays in
     * the history and its amount is available again.
     *
     * @return array<string,mixed>
     */
    public function reverseUse(int $spaceId, int $creditId, int $useId, string $reason): array {
        $this->requireReversal($spaceId);
        $reason = self::text($reason, 255, 'invalid_reason');
        $done = fn(): ?array => $this->use($spaceId, $creditId, $useId)['reversed_at'] === null ? null : [];
        return $this->atomic($done, function () use ($spaceId, $creditId, $useId, $reason): array {
            $use = $this->use($spaceId, $creditId, $useId);
            $this->lockDates($spaceId, $use['used_on']);
            $credit = $this->credit($spaceId, $creditId);
            $this->release($spaceId, $credit, $use, $reason);
            $this->change($spaceId, $creditId, (int)$credit['version'],
                ['used_minor' => (int)$credit['used_minor'] - (int)$use['amount_minor']]);
            return ['replayed' => false] + $this->show($spaceId, $creditId);
        }, fn(): array => ['replayed' => true] + $this->show($spaceId, $creditId));
    }

    /**
     * Void a credit note whose credit was not used elsewhere: its journal is reversed and what it settled of
     * its own document is open again. The note keeps its number and its history.
     *
     * @return array<string,mixed>
     */
    public function void(int $spaceId, int $creditId, string $reason): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.issue');
        $this->requireReversal($spaceId);
        $reason = self::text($reason, 255, 'invalid_reason');
        $done = fn(): ?array => $this->credit($spaceId, $creditId)['status'] === 'void' ? [] : null;
        return $this->atomic($done, function () use ($spaceId, $creditId, $reason): array {
            $credit = $this->credit($spaceId, $creditId);
            $this->lockDates($spaceId, (string)$credit['issue_on']);
            $own = [];
            foreach ($this->uses($spaceId, [$creditId]) as $use) {
                if ($use['reversed_at'] !== null) {
                    continue;
                }
                if ($use['kind'] !== self::APPLICATION || (int)$use['invoice_id'] !== (int)$credit['invoice_id']) {
                    throw new DomainException('credit_in_use');
                }
                $own[] = $use;
            }
            $journalId = $credit['journal_id'] === null ? null
                : (int)$this->ledger->reverse($spaceId, (int)$credit['journal_id'], self::KEPT_CLAIMS)['id'];
            $this->change($spaceId, $creditId, (int)$credit['version'], ['status' => 'void', 'used_minor' => 0,
                'void_journal_id' => $journalId, 'void_reason' => $reason, 'voided_by' => $this->uid(), 'voided_at' => time()]);
            foreach ($own as $use) {
                $this->release($spaceId, $credit, $use, $reason);
            }
            $this->record($spaceId, $credit, 'credit.voided', $reason);
            return ['replayed' => false] + $this->show($spaceId, $creditId);
        }, fn(): array => ['replayed' => true] + $this->show($spaceId, $creditId));
    }

    /**
     * Settle part of a document with a credit, in the caller's transaction.
     *
     * @param array<string,mixed> $credit
     * @param array<string,mixed> $target
     */
    private function settle(int $spaceId, array $credit, array $target, int $amountMinor, string $usedOn,
        int $counterAccountId, ?string $operationKey, ?string $hash): int {
        $invoiceId = $target['id'];
        if ($target['kind'] !== $credit['kind'] || $target['contact_id'] !== $credit['contact_id']) {
            throw new DomainException('credit_document_mismatch');
        }
        if ($target['currency'] !== $credit['currency']) {
            throw new DomainException('payment_currency_mismatch');
        }
        if ($usedOn < $target['issue_on']) {
            throw new DomainException('credit_before_document');
        }
        $this->accruals->requireNotWaiting($spaceId, $invoiceId);
        $control = $this->accruals->controlAccount($spaceId, $invoiceId);
        $from = $credit['holding_account_id'];
        if ($from === null && $control !== null) {
            $from = $this->cashCounterpart($spaceId, $this->invoice($spaceId, (int)$credit['invoice_id']), $counterAccountId);
        }
        $to = $control;
        if ($to === null && $credit['holding_account_id'] !== null) {
            $to = $this->cashCounterpart($spaceId, $target, $counterAccountId);
        }
        $useId = $this->insertUse($spaceId, $credit['id'], self::APPLICATION, $invoiceId, null, $amountMinor, $usedOn,
            $control, $operationKey, $hash);
        // Both on the cash basis: the money was already revenue or expense when it moved. Same receivable
        // or payable account: one open amount there cancels the other.
        if ($from !== $to) {
            $category = $control === null ? $target['category_id'] : null;
            $journalId = $this->post($spaceId, $credit, $useId, $usedOn, 'Crédito ' . $credit['number'] . ' em ' . $target['number'],
                (int)$from, (int)$to, $amountMinor, $category);
            if ($credit['invoice_id'] === null) {
                // The money of an advance was no revenue or expense when it moved: on the cash basis it is now.
                $this->accruals->advanceApplied($spaceId, $invoiceId, $journalId, $amountMinor, (int)$to);
            }
        }
        $this->change($spaceId, $credit['id'], $credit['version'], ['used_minor' => $credit['used_minor'] + $amountMinor]);
        $this->invoices->applyCredit($spaceId, $invoiceId, $useId, $amountMinor, $usedOn, $target['version']);
        return $useId;
    }

    /**
     * Common part of apply() and refund(): the replay, the period and the limit of the credit. The credit is
     * changed by its version, so two simultaneous uses can never spend the same amount.
     *
     * @param \Closure(array<string,mixed>):mixed $use
     * @return array<string,mixed>
     */
    private function useCredit(int $spaceId, int $creditId, int $amountMinor, string $usedOn, string $operationKey,
        string $hash, \Closure $use): array {
        $replay = fn(): ?array => $this->replayOf($spaceId, 'lfi_credit_uses', $operationKey, $hash, 'credit_id');
        return $this->atomic($replay, function () use ($spaceId, $creditId, $amountMinor, $usedOn, $use): array {
            $this->periods->assertPostingAllowed($spaceId, $usedOn);
            $credit = $this->credit($spaceId, $creditId);
            if ($credit['status'] !== 'issued') {
                throw new DomainException('credit_void');
            }
            if ($usedOn < $credit['issue_on']) {
                throw new DomainException('credit_before_document');
            }
            $this->requireBookCurrency($spaceId, $credit['currency']);
            if ($amountMinor > $credit['total_minor'] - $credit['used_minor']) {
                throw new DomainException('credit_exceeds_available');
            }
            $use($credit);
            return ['replayed' => false] + $this->show($spaceId, $creditId);
        }, fn(array $row): array => ['replayed' => true] + $this->show($spaceId, (int)$row['credit_id']));
    }

    /**
     * @param array<string,mixed> $credit
     * @param array<string,mixed> $use
     */
    private function release(int $spaceId, array $credit, array $use, string $reason): void {
        $useId = (int)$use['id'];
        $invoiceId = (int)$use['invoice_id'];
        $application = $use['kind'] === self::APPLICATION;
        // Recognized since then (or undone): the receivable or payable no longer matches what this use changed.
        if ($application && $this->accruals->controlAccount($spaceId, $invoiceId) !== self::id($use['control_account_id'])) {
            throw new DomainException('credit_basis_changed');
        }
        $reversal = $use['journal_id'] === null ? null
            : (int)$this->ledger->reverse($spaceId, (int)$use['journal_id'], self::KEPT_CLAIMS)['id'];
        $q = $this->db->getQueryBuilder();
        $q->update('lfi_credit_uses')
            ->set('reversed_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
            ->set('reversed_by', $q->createNamedParameter($this->uid()))
            ->set('reversal_reason', $q->createNamedParameter($reason))
            ->set('reversal_journal_id', $q->createNamedParameter($reversal,
                $reversal === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($useId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNull('reversed_at'));
        if ($q->executeStatement() !== 1) {
            throw new DomainException('concurrent_change');
        }
        if ($application) {
            $this->invoices->releaseCredit($spaceId, $invoiceId, $useId, (int)$use['amount_minor'], $reason);
        } else {
            $this->record($spaceId, $credit, 'credit.refund_reversed', $reason);
        }
        if ($reversal !== null) {
            $this->accruals->creditUseReversed($spaceId, (int)$use['journal_id'], $reversal);
        }
    }

    /**
     * Move the credit out of $from: a debit there for a customer's credit, a credit for a supplier's.
     *
     * @param array<string,mixed> $credit
     */
    private function post(int $spaceId, array $credit, int $useId, string $date, string $memo, int $from, int $to,
        int $amountMinor, ?int $categoryId): int {
        $signed = $credit['kind'] === 'invoice' ? $amountMinor : -$amountMinor;
        $journal = $this->ledger->postJournal($spaceId, $date, mb_substr($memo, 0, 255), 'credit:use:' . $useId . ':post',
            [AccrualPlan::leg($from, $signed), AccrualPlan::leg($to, -$signed)],
            $this->categoryOf($spaceId, $categoryId, [$from, $to]));
        if (($journal['replayed'] ?? false) === true) {
            throw new DomainException('idempotency_conflict');
        }
        // Undone only through the credit, never by itself from the journal.
        $this->claims->claim($spaceId, (int)$journal['id'], self::MODULE, self::reference($credit));
        $q = $this->db->getQueryBuilder();
        $q->update('lfi_credit_uses')
            ->set('journal_id', $q->createNamedParameter((int)$journal['id'], IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($useId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        return (int)$journal['id'];
    }

    /**
     * The result account of a document that is on the cash basis, as a payment of it would use. A document
     * with taxes cannot be split between its accounts there, so it is refused as its payments are.
     *
     * @param array<string,mixed> $invoice
     */
    private function cashCounterpart(int $spaceId, array $invoice, int $accountId): int {
        if ($invoice['tax_minor'] !== 0 || $invoice['withheld_minor'] !== 0) {
            throw new DomainException('invoice_tax_allocation_required');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('class', 'currency', 'active', 'is_bank')->from('lf_accounts')
            ->where($q->expr()->eq('id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $account = $q->executeQuery()->fetchAssociative();
        if ($account === false || !(bool)$account['active'] || (bool)$account['is_bank']
            || $account['currency'] !== $invoice['currency']) {
            throw new DomainException('payment_account_not_found');
        }
        if (!$this->categories->acceptsDocumentCounterpart($spaceId, $invoice['kind'], $invoice['category_id'],
            $accountId, (string)$account['class'])) {
            throw new DomainException('invalid_payment_counterpart');
        }
        return $accountId;
    }

    private function requireContact(int $spaceId, int $contactId): void {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_contacts')
            ->where($q->expr()->eq('id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        if ($q->executeQuery()->fetchOne() === false) {
            throw new DomainException('contact_not_found');
        }
    }

    /** Never a revenue or expense account: that is what keeps an advance out of the result until it is used. */
    private function requireHolding(int $spaceId, int $accountId, string $class, string $currency): void {
        $q = $this->db->getQueryBuilder();
        $q->select('class', 'currency', 'active', 'is_bank')->from('lf_accounts')
            ->where($q->expr()->eq('id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $account = $q->executeQuery()->fetchAssociative();
        if ($account === false || !(bool)$account['active']) {
            throw new DomainException('payment_account_not_found');
        }
        if ($account['class'] !== $class || (bool)$account['is_bank'] || $account['currency'] !== $currency) {
            throw new DomainException('advance_account_incompatible');
        }
    }

    /**
     * The document's category when it still names one of the accounts; otherwise the journal has none.
     *
     * @param list<int> $accountIds
     */
    private function categoryOf(int $spaceId, ?int $categoryId, array $accountIds): ?int {
        try {
            return $categoryId !== null && in_array($this->categories->resolveForPosting($spaceId, $categoryId), $accountIds, true)
                ? $categoryId : null;
        } catch (DomainException) {
            return null;
        }
    }

    /**
     * Run once, in one transaction. A committed result of the same request always wins over an error of this
     * attempt, and a short lock contention is retried from a new transaction.
     *
     * @param \Closure():?array<string,mixed> $replay the recorded result of this request, or null
     * @param \Closure():array<string,mixed> $work
     * @param \Closure(array<string,mixed>):array<string,mixed> $present
     * @return array<string,mixed>
     */
    private function atomic(\Closure $replay, \Closure $work, \Closure $present): array {
        for ($attempt = 0; ; ++$attempt) {
            $recorded = $replay();
            if ($recorded !== null) {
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
                $recorded = $replay();
                if ($recorded !== null) {
                    return $present($recorded);
                }
                throw $busy && !($e instanceof DomainException)
                    ? new DomainException('account_reference_busy', previous: $e) : $e;
            }
        }
    }

    /**
     * What a journal of a credit names: the credited document, or the advance itself.
     *
     * @param array<string,mixed> $credit
     */
    private static function reference(array $credit): string {
        return $credit['invoice_id'] === null ? 'advance:' . $credit['id'] : 'credit:' . $credit['invoice_id'];
    }

    /** @return array<string,mixed>|null */
    private function replayOf(int $spaceId, string $table, string $operationKey, string $hash, string $column): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select($column, 'request_hash')->from($table)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('operation_key', $q->createNamedParameter($operationKey)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            return null;
        }
        if (!hash_equals((string)$row['request_hash'], $hash)) {
            throw new DomainException('idempotency_conflict');
        }
        return $row;
    }

    private function requireReversal(int $spaceId): void {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'ledger.reverse');
    }

    /** Undoing something of a closed period is refused, as for a payment. Periods lock in the order of their dates. */
    private function lockDates(int $spaceId, string $date): void {
        $dates = array_values(array_unique([$date, $this->clock->today($spaceId)]));
        sort($dates, SORT_STRING);
        foreach ($dates as $day) {
            $this->periods->assertPostingAllowed($spaceId, $day);
        }
    }

    private function requireBookCurrency(int $spaceId, string $currency): void {
        if ($currency !== $this->finance->currency($spaceId, self::MODULE)) {
            throw new DomainException('payment_currency_mismatch');
        }
    }

    /** @param array<string,mixed> $invoice */
    private function nextNumber(int $spaceId, array $invoice): string {
        $q = $this->db->getQueryBuilder();
        $q->select($q->func()->count('id'))->from('lfi_credits')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoice['id'], IQueryBuilder::PARAM_INT)));
        $suffix = '-C' . ((int)$q->executeQuery()->fetchOne() + 1);
        return mb_substr($invoice['number'], 0, 80 - strlen($suffix)) . $suffix;
    }

    /** @return array{subtotal_minor:int,tax_minor:int,withheld_minor:int,total_minor:int} credit notes in force of a document */
    private function credited(int $spaceId, int $invoiceId): array {
        $q = $this->db->getQueryBuilder();
        foreach (self::PARTS as $part) {
            $q->selectAlias($q->createFunction('COALESCE(SUM(' . $part . '), 0)'), $part);
        }
        $q->from('lfi_credits')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('issued')));
        return self::parts($q->executeQuery()->fetchAssociative() ?: []);
    }

    private function refunded(int $spaceId, int $creditId): int {
        $sum = 0;
        foreach ($this->uses($spaceId, [$creditId]) as $use) {
            $sum += $use['kind'] === self::REFUND && $use['reversed_at'] === null ? (int)$use['amount_minor'] : 0;
        }
        return $sum;
    }

    /**
     * @param array<string,mixed> $row
     * @return array{subtotal_minor:int,tax_minor:int,withheld_minor:int,total_minor:int}
     */
    private static function parts(array $row): array {
        return ['subtotal_minor' => (int)($row['subtotal_minor'] ?? 0), 'tax_minor' => (int)($row['tax_minor'] ?? 0),
            'withheld_minor' => (int)($row['withheld_minor'] ?? 0), 'total_minor' => (int)($row['total_minor'] ?? 0)];
    }

    /** @return array{id:int,number:string,kind:string,status:string,contact_id:?int,category_id:?int,currency:string,issue_on:string,paid_minor:int,historical_minor:int,version:int,subtotal_minor:int,tax_minor:int,withheld_minor:int,total_minor:int} */
    private function invoice(int $spaceId, int $invoiceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('i.*', 'o.source_paid_minor')->from('lfi_invoices', 'i')
            ->leftJoin('i', 'lfi_bill_origins', 'o', 'o.invoice_id = i.id AND o.space_id = i.space_id')
            ->where($q->expr()->eq('i.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('i.id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new DomainException('invoice_not_found');
        }
        return ['id' => (int)$row['id'], 'number' => (string)$row['number'], 'kind' => (string)$row['kind'],
            'status' => (string)$row['status'], 'contact_id' => self::id($row['contact_id']),
            'category_id' => self::id($row['category_id']), 'currency' => (string)$row['currency'],
            'issue_on' => (string)$row['issue_on'], 'paid_minor' => (int)$row['paid_minor'],
            'historical_minor' => (int)$row['source_paid_minor'], 'version' => (int)$row['version']] + self::parts($row);
    }

    /** @return array<string,mixed> */
    private function credit(int $spaceId, int $creditId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfi_credits')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($creditId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new DomainException('credit_not_found');
        }
        foreach (['id', 'contact_id', 'invoice_id', 'used_minor', 'journal_id', 'holding_account_id', 'version'] as $column) {
            $row[$column] = self::id($row[$column]);
        }
        return self::parts($row) + $row;
    }

    /** @return array<string,mixed> */
    private function use(int $spaceId, int $creditId, int $useId): array {
        foreach ($this->uses($spaceId, [$creditId]) as $use) {
            if ((int)$use['id'] === $useId) {
                return $use;
            }
        }
        throw new DomainException('credit_not_found');
    }

    /**
     * @param list<int> $creditIds
     * @return list<array<string,mixed>>
     */
    private function uses(int $spaceId, array $creditIds): array {
        $q = $this->db->getQueryBuilder();
        $q->select('u.*')->selectAlias('i.number', 'invoice_number')->from('lfi_credit_uses', 'u')
            ->leftJoin('u', 'lfi_invoices', 'i', 'i.id = u.invoice_id AND i.space_id = u.space_id')
            ->where($q->expr()->eq('u.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('u.credit_id', $q->createNamedParameter($creditIds, IQueryBuilder::PARAM_INT_ARRAY)))
            ->orderBy('u.id', 'ASC');
        return $q->executeQuery()->fetchAllAssociative();
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function present(int $spaceId, array $rows): array {
        if ($rows === []) {
            return [];
        }
        $uses = [];
        foreach ($this->uses($spaceId, array_map(static fn(array $r): int => (int)$r['id'], $rows)) as $use) {
            $uses[(int)$use['credit_id']][] = ['id' => (int)$use['id'], 'kind' => (string)$use['kind'],
                'invoiceId' => self::id($use['invoice_id']), 'invoiceNumber' => (string)$use['invoice_number'],
                'bankAccountId' => self::id($use['bank_account_id']), 'amountMinor' => (int)$use['amount_minor'],
                'usedOn' => (string)$use['used_on'], 'journalId' => self::id($use['journal_id']),
                'reversed' => $use['reversed_at'] !== null, 'reversalJournalId' => self::id($use['reversal_journal_id']),
                'reversalReason' => $use['reversal_reason'] === null ? null : (string)$use['reversal_reason'],
                'createdBy' => (string)$use['created_by'], 'createdAt' => (int)$use['created_at']];
        }
        return array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'number' => (string)$r['number'],
            'kind' => (string)$r['kind'], 'status' => (string)$r['status'], 'invoiceId' => self::id($r['invoice_id']),
            'contactId' => (int)$r['contact_id'], 'issueOn' => (string)$r['issue_on'], 'reason' => (string)$r['reason'],
            'currency' => (string)$r['currency'], 'subtotalMinor' => (int)$r['subtotal_minor'],
            'taxMinor' => (int)$r['tax_minor'], 'withheldMinor' => (int)$r['withheld_minor'],
            'totalMinor' => (int)$r['total_minor'],
            'availableMinor' => $r['status'] === 'issued' ? (int)$r['total_minor'] - (int)$r['used_minor'] : 0,
            'holdingAccountId' => self::id($r['holding_account_id']),
            'journalId' => self::id($r['journal_id']), 'voidJournalId' => self::id($r['void_journal_id']),
            'voidReason' => $r['void_reason'] === null ? null : (string)$r['void_reason'],
            'createdBy' => (string)$r['created_by'], 'createdAt' => (int)$r['created_at'],
            'uses' => $uses[(int)$r['id']] ?? []], $rows);
    }

    private function insertUse(int $spaceId, int $creditId, string $kind, ?int $invoiceId, ?int $bankAccountId,
        int $amountMinor, string $usedOn, ?int $controlAccountId, ?string $operationKey, ?string $hash): int {
        $this->insert('lfi_credit_uses', ['space_id' => $spaceId, 'credit_id' => $creditId, 'kind' => $kind,
            'invoice_id' => $invoiceId, 'bank_account_id' => $bankAccountId, 'amount_minor' => $amountMinor,
            'used_on' => $usedOn, 'control_account_id' => $controlAccountId, 'operation_key' => $operationKey,
            'request_hash' => $hash, 'created_by' => $this->uid(), 'created_at' => time()]);
        return (int)$this->db->lastInsertId('*PREFIX*lfi_credit_uses');
    }

    /** @param array<string,int|string|null> $values */
    private function change(int $spaceId, int $creditId, int $version, array $values): void {
        $q = $this->db->getQueryBuilder();
        $q->update('lfi_credits')->set('version', $q->createNamedParameter($version + 1, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($creditId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('version', $q->createNamedParameter($version, IQueryBuilder::PARAM_INT)));
        foreach ($values as $column => $value) {
            $q->set($column, $q->createNamedParameter($value, self::type($value)));
        }
        if ($q->executeStatement() !== 1) {
            throw new DomainException('concurrent_change');
        }
    }

    /** @param array<string,int|string|null> $values */
    private function insert(string $table, array $values): void {
        $q = $this->db->getQueryBuilder();
        $params = [];
        foreach ($values as $column => $value) {
            $params[$column] = $q->createNamedParameter($value, self::type($value));
        }
        $q->insert($table)->values($params)->executeStatement();
    }

    /**
     * History of a credit: in its document, or in the workspace when it has none.
     *
     * @param array<string,mixed> $credit
     */
    private function record(int $spaceId, array $credit, string $action, ?string $reason = null): void {
        if ($credit['invoice_id'] !== null) {
            $this->audit($spaceId, (int)$credit['invoice_id'], $action, $reason);
            return;
        }
        $this->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->uid(), 'action' => $action,
            'entity' => 'credit', 'entity_id' => (int)$credit['id'], 'occurred_at' => time()]);
    }

    private function audit(int $spaceId, int $invoiceId, string $action, ?string $reason = null): void {
        $this->insert('lfi_audit', ['space_id' => $spaceId, 'invoice_id' => $invoiceId, 'action' => $action,
            'actor_uid' => $this->uid(), 'occurred_at' => time(), 'reason' => $reason]);
    }

    private function uid(): string {
        return $this->session->getUser()?->getUID() ?? throw new DomainException('authentication_required');
    }

    private static function type(int|string|null $value): int|string {
        return $value === null ? IQueryBuilder::PARAM_NULL
            : (is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
    }

    private static function id(mixed $value): ?int {
        return $value === null ? null : (int)$value;
    }

    /** @param list<int|string> $request */
    private static function hash(array $request): string {
        return hash('sha256', json_encode($request, JSON_THROW_ON_ERROR));
    }

    private static function amount(int $amountMinor): void {
        if ($amountMinor < 1 || $amountMinor > TaxCalculator::MAX_MINOR) {
            throw new DomainException('invalid_amount');
        }
    }

    private static function key(string $operationKey): void {
        if (preg_match('/^[A-Za-z0-9_.:-]{12,64}$/D', $operationKey) !== 1) {
            throw new DomainException('invalid_idempotency_key');
        }
    }

    private static function date(string $value): void {
        $date = str_contains($value, "\0") ? false : \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new DomainException('invalid_date');
        }
    }

    private static function text(string $value, int $limit, string $error): string {
        $value = trim($value);
        if ($value === '' || mb_strlen($value) > $limit || preg_match('/[\x00-\x1F\x7F]/', $value) === 1
            || preg_match('//u', $value) !== 1) {
            throw new DomainException($error);
        }
        return $value;
    }
}
