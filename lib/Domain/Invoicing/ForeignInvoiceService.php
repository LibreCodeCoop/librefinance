<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Invoicing;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\AccrualPlan;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\AccountReferenceGuard;
use OCA\LibreFinance\Service\AccrualPostingService;
use OCA\LibreFinance\Service\CategoryService;
use OCA\LibreFinance\Service\FiscalPeriodService;
use OCA\LibreFinance\Service\LedgerService;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Sales invoices in USD or EUR of a workspace that keeps its books in Brazilian reais.
 *
 * The invoice itself is an ordinary one in reais, converted at the rate chosen for its issue, so every report
 * keeps adding reais only. This service keeps what the customer sees (the foreign lines, the rate, its date and
 * source) and records payments: what they settle at the rate of the issue, what reached the bank, the bank fee
 * and the exchange gain or loss. A payment is undone by the ordinary reversal of invoice payments.
 *
 * Invoices without taxes only.
 */
final class ForeignInvoiceService {
    public const CURRENCIES = ['USD', 'EUR'];
    private const BOOKS = 'BRL';
    private const ACCOUNTS = ['gainAccountId' => ['gain_account_id', 'revenue'], 'lossAccountId' => ['loss_account_id', 'expense'],
        'feeAccountId' => ['fee_account_id', 'expense']];

    public function __construct(
        private AccessService $access,
        private InvoiceService $invoices,
        private AccrualPostingService $accruals,
        private CategoryService $categories,
        private LedgerService $ledger,
        private FiscalPeriodService $periods,
        private AccountReferenceGuard $accounts,
        private WriteService $write,
        private IDBConnection $db,
    ) {}

    /** @return array{available:bool,gainAccountId:?int,lossAccountId:?int,feeAccountId:?int,version:int} */
    public function settings(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.read');
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfi_foreign_settings')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative() ?: [];
        $result = ['available' => $this->currency($spaceId) === self::BOOKS];
        foreach (self::ACCOUNTS as $field => [$column]) {
            $result[$field] = ($row[$column] ?? null) === null ? null : (int)$row[$column];
        }
        return $result + ['version' => (int)($row['version'] ?? 0)];
    }

    /**
     * @param array<string,?int> $accounts by the names of ACCOUNTS
     * @return array<string,mixed>
     */
    public function saveSettings(int $spaceId, array $accounts, int $expectedVersion): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        $this->requireAvailable($spaceId);
        return $this->atomic(function () use ($spaceId, $accounts, $expectedVersion): array {
            $values = [];
            foreach (self::ACCOUNTS as $field => [$column, $class]) {
                $values[$column] = $accounts[$field] ?? null;
                if ($values[$column] !== null) {
                    $this->requireAccount($spaceId, $values[$column], $class);
                }
            }
            $values += ['version' => $expectedVersion + 1, 'updated_by' => $this->access->uid(), 'updated_at' => time()];
            if ($expectedVersion === 0) {
                if ($this->settings($spaceId)['version'] !== 0) {
                    throw new DomainException('concurrent_change');
                }
                $this->write->insert('lfi_foreign_settings', ['space_id' => $spaceId] + $values);
            } else {
                $q = $this->db->getQueryBuilder();
                $q->update('lfi_foreign_settings')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->eq('version', $q->createNamedParameter($expectedVersion, IQueryBuilder::PARAM_INT)));
                foreach ($values as $column => $value) {
                    $q->set($column, $q->createNamedParameter($value, $value === null ? IQueryBuilder::PARAM_NULL
                        : (is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR)));
                }
                if ($q->executeStatement() !== 1) {
                    throw new DomainException('concurrent_change');
                }
            }
            return $this->settings($spaceId);
        });
    }

    /** @return array<string,mixed> the foreign side of an invoice with its payments in force */
    public function show(int $spaceId, int $invoiceId): array {
        $this->access->requireFinancialCapability($spaceId, 'invoice.read');
        $terms = $this->terms($spaceId, $invoiceId);
        $invoice = $this->invoices->show($spaceId, $invoiceId)['invoice'];
        $q = $this->db->getQueryBuilder();
        $q->select('l.line_no', 'l.description', 'l.quantity', 'l.unit_price_minor', 'l.total_minor')->selectAlias('b.total_minor', 'book_minor')
            ->from('lfi_foreign_lines', 'l')
            ->innerJoin('l', 'lfi_invoice_lines', 'b', 'b.space_id = l.space_id AND b.invoice_id = l.invoice_id AND b.line_no = l.line_no')
            ->where($q->expr()->eq('l.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('l.invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))->orderBy('l.line_no', 'ASC');
        $lines = $q->executeQuery()->fetchAllAssociative();
        $payments = array_map(static fn(array $r): array => ['allocationId' => (int)$r['allocation_id'], 'journalId' => (int)$r['journal_id'],
            'paidOn' => (string)$r['paid_on'], 'foreignMinor' => (int)$r['foreign_minor'], 'receivedMinor' => (int)$r['received_minor'],
            'feeMinor' => (int)$r['fee_minor'], 'settledMinor' => (int)$r['settled_minor'], 'differenceMinor' => (int)$r['difference_minor']],
            $this->payments($spaceId, $invoiceId));
        $paid = array_sum(array_column($payments, 'foreignMinor'));
        return ['invoiceId' => $invoiceId, 'version' => (int)$invoice['version'], 'status' => (string)$invoice['status'],
            'currency' => (string)$terms['currency'], 'totalMinor' => (int)$terms['total_minor'], 'paidMinor' => $paid,
            'openMinor' => in_array($invoice['status'], ['issued', 'partially_paid', 'paid', 'draft'], true) ? (int)$terms['total_minor'] - $paid : 0,
            'bookCurrency' => (string)$invoice['currency'], 'bookTotalMinor' => (int)$invoice['total_minor'], 'bookPaidMinor' => (int)$invoice['paid_minor'],
            'rateId' => (int)$terms['rate_id'], 'rate' => (string)$terms['rate'], 'rateOn' => (string)$terms['rate_on'],
            'rateSourceType' => (string)$terms['rate_source_type'], 'rateSourceRef' => (string)$terms['rate_source_ref'],
            'lines' => array_map(static fn(array $r): array => ['number' => (int)$r['line_no'], 'description' => (string)$r['description'],
                'quantity' => (int)$r['quantity'], 'unitPriceMinor' => (int)$r['unit_price_minor'], 'totalMinor' => (int)$r['total_minor'],
                'bookMinor' => (int)$r['book_minor']], $lines), 'payments' => $payments];
    }

    /**
     * Create a draft (without an invoice) or correct one. The rate must be one already recorded in the workspace;
     * nothing is assumed when there is none.
     *
     * @param array{number:string,contactId:int,issueOn:string,dueOn:string,currency:string,rateId:int,country:string,region:?string} $data
     * @param list<mixed> $lines
     * @return array<string,mixed>
     */
    public function save(int $spaceId, array $data, array $lines, ?int $invoiceId = null, int $expectedVersion = 0): array {
        $this->access->requireFinancialCapability($spaceId, 'invoice.manage');
        $this->requireAvailable($spaceId);
        if (!in_array($data['currency'], self::CURRENCIES, true)) {
            throw new DomainException('foreign_currency_unsupported');
        }
        $rate = $this->rate($spaceId, $data['rateId'], $data['currency'], $data['issueOn']);
        $amounts = ForeignAmounts::convert(self::lines($lines), (int)$rate['source_precision'], (int)$rate['target_precision'], (string)$rate['rate']);
        // The book lines have quantity 1: a converted unit price times the quantity would not give the total.
        $book = array_map(static fn(array $l): array => ['description' => $l['description'], 'quantity' => 1, 'unitPriceMinor' => $l['bookMinor']], $amounts['lines']);
        return $this->atomic(function () use ($spaceId, $data, $invoiceId, $expectedVersion, $rate, $amounts, $book): array {
            if ($invoiceId === null) {
                $id = (int)$this->invoices->create($spaceId, $data['number'], 'invoice', $data['contactId'], $data['issueOn'], $data['dueOn'], $book,
                    $data['country'], $data['region'])['id'];
            } else {
                $id = $invoiceId;
                $this->terms($spaceId, $id);
                $this->invoices->update($spaceId, $id, $expectedVersion, $data['contactId'], $data['issueOn'], $data['dueOn'], $book, $data['country'],
                    $data['region'], [], true);
                foreach (['lfi_foreign_invoices', 'lfi_foreign_lines'] as $table) {
                    $q = $this->db->getQueryBuilder();
                    $q->delete($table)->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                        ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
                }
            }
            $this->write->insert('lfi_foreign_invoices', ['space_id' => $spaceId, 'invoice_id' => $id, 'currency' => $data['currency'],
                'total_minor' => $amounts['totalMinor'], 'rate_id' => (int)$rate['id'], 'rate' => (string)$rate['rate'], 'rate_on' => (string)$rate['effective_on'],
                'rate_source_type' => (string)$rate['source_type'], 'rate_source_ref' => (string)$rate['source_ref'],
                'source_precision' => (int)$rate['source_precision'], 'target_precision' => (int)$rate['target_precision']]);
            foreach ($amounts['lines'] as $i => $line) {
                $this->write->insert('lfi_foreign_lines', ['space_id' => $spaceId, 'invoice_id' => $id, 'line_no' => $i + 1,
                    'description' => $line['description'], 'quantity' => $line['quantity'], 'unit_price_minor' => $line['unitPriceMinor'],
                    'total_minor' => $line['totalMinor']]);
            }
            return $this->show($spaceId, $id);
        });
    }

    /**
     * Record money that arrived for the invoice: how much of the foreign amount it pays, what reached the bank in
     * reais and what the bank kept. The difference to the rate of the issue is an exchange gain or loss.
     *
     * @return array<string,mixed>
     */
    public function pay(int $spaceId, int $invoiceId, int $foreignMinor, int $receivedMinor, int $feeMinor, int $bankAccountId, string $paidOn,
        string $operationKey): array {
        $this->access->requireFinancialCapability($spaceId, 'invoice.manage');
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        if (preg_match('/^[A-Za-z0-9_.:-]{12,55}$/D', $operationKey) !== 1) {
            throw new DomainException('invalid_idempotency_key');
        }
        $hash = hash('sha256', json_encode([$invoiceId, $foreignMinor, $receivedMinor, $feeMinor, $bankAccountId, $paidOn], JSON_THROW_ON_ERROR));
        return $this->atomic(function () use ($spaceId, $invoiceId, $foreignMinor, $receivedMinor, $feeMinor, $bankAccountId, $paidOn, $operationKey, $hash): array {
            $this->lock($spaceId, $invoiceId);
            if ($this->recorded($spaceId, $operationKey, $hash)) {
                return $this->show($spaceId, $invoiceId);
            }
            $terms = $this->terms($spaceId, $invoiceId);
            $invoice = $this->invoices->show($spaceId, $invoiceId)['invoice'];
            if ($invoice['status'] === 'paid') {
                throw new DomainException('invoice_overpayment');
            }
            if (!in_array($invoice['status'], ['issued', 'partially_paid'], true)) {
                throw new DomainException('invoice_not_issued');
            }
            $paid = array_sum(array_map('intval', array_column($this->payments($spaceId, $invoiceId), 'foreign_minor')));
            ['settledMinor' => $settled, 'differenceMinor' => $difference] = ForeignAmounts::payment((int)$invoice['total_minor'] - (int)$invoice['paid_minor'],
                (int)$terms['total_minor'] - $paid, $foreignMinor, $receivedMinor, $feeMinor);
            $settings = $this->settings($spaceId);
            $legs = [];
            foreach ([[$bankAccountId, $receivedMinor], [$settings['feeAccountId'], $feeMinor], [$this->counterpart($spaceId, $invoiceId, $invoice), -$settled],
                [$settings[$difference > 0 ? 'gainAccountId' : 'lossAccountId'], -$difference]] as [$account, $amount]) {
                if ($amount !== 0) {
                    $account ?? throw new DomainException('foreign_accounts_missing');
                    $legs[$account] = ($legs[$account] ?? 0) + $amount;
                }
            }
            $legs = array_filter($legs);
            $this->periods->assertPostingAllowed($spaceId, $paidOn);
            $journal = $this->ledger->postJournal($spaceId, $paidOn, mb_substr('Recebimento da venda ' . $invoice['number'] . ' em ' . $terms['currency'], 0, 255),
                'lfpay:' . $operationKey, array_map(AccrualPlan::leg(...), array_keys($legs), array_values($legs)));
            if (($journal['replayed'] ?? false) === true) {
                throw new DomainException('idempotency_conflict');
            }
            $allocation = $this->invoices->allocateReceived($spaceId, $invoiceId, $bankAccountId, (int)$journal['id'], $settled, $receivedMinor);
            $this->write->insert('lfi_foreign_payments', ['space_id' => $spaceId, 'invoice_id' => $invoiceId, 'allocation_id' => (int)$allocation['id'],
                'journal_id' => (int)$journal['id'], 'paid_on' => $paidOn, 'foreign_minor' => $foreignMinor, 'received_minor' => $receivedMinor,
                'fee_minor' => $feeMinor, 'settled_minor' => $settled, 'difference_minor' => $difference, 'operation_key' => $operationKey,
                'request_hash' => $hash, 'created_by' => $this->access->uid(), 'created_at' => time()]);
            return $this->show($spaceId, $invoiceId);
        });
    }

    /** The receivable of a recognized invoice, or the revenue account of its category on cash basis. */
    private function counterpart(int $spaceId, int $invoiceId, array $invoice): int {
        $control = $this->accruals->controlAccount($spaceId, $invoiceId);
        if ($control !== null) {
            return $control;
        }
        if (($this->accruals->stateOf($spaceId, $invoiceId)['reason'] ?? null) !== null) {
            // Recognition failed at issue: posting revenue now would count it twice later.
            throw new DomainException('invoice_accrual_pending');
        }
        if (($invoice['category_id'] ?? null) === null) {
            throw new DomainException('category_missing');
        }
        return $this->categories->resolveForPosting($spaceId, (int)$invoice['category_id']);
    }

    /** @return list<array<string,mixed>> payments that were not reversed */
    private function payments(int $spaceId, int $invoiceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('p.*')->from('lfi_foreign_payments', 'p')
            ->innerJoin('p', 'lfi_allocations', 'a', 'a.id = p.allocation_id AND a.space_id = p.space_id AND a.journal_id = p.journal_id')
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('p.invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))->orderBy('p.id', 'ASC');
        return $q->executeQuery()->fetchAllAssociative();
    }

    /** Payments of one invoice wait for each other: the same-value update holds its row until the end. */
    private function lock(int $spaceId, int $invoiceId): void {
        $q = $this->db->getQueryBuilder();
        $q->update('lfi_foreign_invoices')->set('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))->executeStatement();
    }

    private function recorded(int $spaceId, string $key, string $hash): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('request_hash')->from('lfi_foreign_payments')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('operation_key', $q->createNamedParameter($key)));
        $stored = $q->executeQuery()->fetchOne();
        return $stored !== false && (hash_equals((string)$stored, $hash) ?: throw new DomainException('idempotency_conflict'));
    }

    /** @return array<string,mixed> */
    private function terms(int $spaceId, int $invoiceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfi_foreign_invoices')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: throw new DomainException('foreign_invoice_not_found');
    }

    /** @return array<string,mixed> a recorded rate to reais that was already known on the date of issue */
    private function rate(int $spaceId, int $rateId, string $currency, string $issueOn): array {
        $this->access->requireFinancialCapability($spaceId, 'currency.rates.read');
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_fx_rates')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($rateId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('source_currency', $q->createNamedParameter($currency)))
            ->andWhere($q->expr()->eq('target_currency', $q->createNamedParameter(self::BOOKS)));
        $rate = $q->executeQuery()->fetchAssociative();
        if ($rate === false) {
            throw new DomainException('exchange_rate_missing');
        }
        if ((string)$rate['effective_on'] > $issueOn) {
            throw new DomainException('exchange_rate_after_issue');
        }
        return $rate;
    }

    /**
     * @param list<mixed> $lines
     * @return list<array{description:string,quantity:int,unitPriceMinor:int}>
     */
    private static function lines(array $lines): array {
        $result = [];
        foreach ($lines as $line) {
            if (!is_array($line) || array_diff(array_keys($line), ['description', 'quantity', 'unitPriceMinor']) !== []
                || !is_string($line['description'] ?? null) || !is_int($line['quantity'] ?? null) || !is_int($line['unitPriceMinor'] ?? null)) {
                throw new DomainException('invalid_invoice_lines');
            }
            $result[] = ['description' => trim($line['description']), 'quantity' => $line['quantity'], 'unitPriceMinor' => $line['unitPriceMinor']];
        }
        return $result;
    }

    private function requireAvailable(int $spaceId): void {
        if ($this->currency($spaceId) !== self::BOOKS) {
            throw new DomainException('foreign_invoice_unavailable');
        }
    }

    private function currency(int $spaceId): string {
        $q = $this->db->getQueryBuilder();
        $q->select('currency')->from('lf_spaces')->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return (string)($q->executeQuery()->fetchOne() ?: throw new DomainException('space_not_found'));
    }

    private function requireAccount(int $spaceId, int $accountId, string $class): void {
        $this->accounts->reserve($spaceId, $accountId);
        $q = $this->db->getQueryBuilder();
        $q->select('class', 'kind')->from('lf_accounts')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false || $row['class'] !== $class || $row['kind'] !== 'leaf') {
            throw new DomainException('foreign_account_incompatible');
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
