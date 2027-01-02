<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DateTimeImmutable;
use DomainException;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\BankProviderRegistry;
use OCA\LibreFinance\Domain\Banking\Providers\ChargePayer;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRequest;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeReversals;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderCharge;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\CategoryService;
use OCA\LibreFinance\Service\PaymentWorkflowService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;

/**
 * Bank charges (Pix or boleto) for issued sales invoices, through a connection whose
 * provider implements ChargeProviderInterface. A charge collects money from the
 * payer; nothing leaves the account. Each request is recorded before the provider
 * is called and carries ids that stay the same on every retry, so a lost answer is
 * recovered by asking the bank, never by charging twice.
 *
 * When the bank reports the charge paid (read back from the bank: on a manual
 * refresh, on a webhook hint or by the scheduled job; a webhook body is never
 * trusted) the invoice is settled with the regular cash payment workflow, on the
 * connection's bank account against the revenue account chosen for the charge,
 * in the name of the user who issued the charge. When that workflow refuses (for
 * example a taxed invoice, a closed period or a lost permission) the charge stays
 * paid with settlement "manual" and the reason, for a person to settle.
 */
class ChargeService {
    private const BANK_MODULE = 'librefinance_banking';
    private const INVOICE_MODULE = 'librefinance_invoicing';
    public const REQUESTED = 'requested';
    public const FAILED = 'failed';
    public const SETTLEMENT_NONE = 'none';
    public const SETTLEMENT_SETTLED = 'settled';
    public const SETTLEMENT_MANUAL = 'manual';
    /** The settled invoice payment was reversed afterwards (PaymentWorkflowService::reverseInvoicePayment). */
    public const SETTLEMENT_REVERSED = 'reversed';
    /** Default validity of a Pix charge without due date: 7 days. */
    public const DEFAULT_EXPIRES_IN = 604800;
    public const MAX_SCAN = 50;
    /** A requested charge younger than this may still be in flight: never sent again before it. */
    public const RESEND_AFTER_SECONDS = 120;
    private const KEY_PATTERN = '/^[A-Za-z0-9_-]{8,64}$/D';
    private const LIVE = [self::REQUESTED, ProviderCharge::OPEN];
    /** Provider answers that prove nothing was created at the bank. */
    private const NOT_CREATED = ['charge_rejected', 'charge_not_sent', 'charge_rate_limited', 'charge_access_rejected',
        'charge_binding_mismatch', 'charge_payer_invalid', 'charge_method_unavailable'];
    private const READ_CODES = ['charge_rate_limited', 'charge_access_rejected', 'charge_binding_mismatch',
        'charge_not_found', 'charge_method_unavailable'];

    public function __construct(
        private FinanceApi $finance,
        private BankConnectionService $connections,
        private BankProviderRegistry $providers,
        private PaymentWorkflowService $payments,
        private IDBConnection $db,
        private IUserSession $session,
        private IUserManager $users,
        private ITimeFactory $time,
        private ISecureRandom $random,
        private LoggerInterface $logger,
        private CategoryService $categories,
        private ?BankCalendar $calendar = null,
    ) {}

    /** Autowired; resolved lazily so older manual constructions stay valid. */
    private function calendar(): BankCalendar {
        return $this->calendar ??= \OCP\Server::get(BankCalendar::class);
    }

    /**
     * Issue a charge for what is still open on a sales invoice.
     * @return array<string,mixed> the stored charge after the provider answered
     */
    public function create(int $spaceId, int $invoiceId, int $connectionId, string $method, ?string $dueOn,
        int $counterAccountId, string $requestKey, ?int $expiresInSeconds = null): array {
        $this->finance->requireModuleCapability($spaceId, self::INVOICE_MODULE, 'invoice.manage');
        $this->connections->requireReadableConnection($spaceId, $connectionId);
        if (!in_array($method, ChargeRequest::METHODS, true)) {
            throw new DomainException('charge_method_invalid');
        }
        if (!preg_match(self::KEY_PATTERN, $requestKey)) {
            throw new DomainException('charge_request_key_invalid');
        }
        $dueOn = $dueOn === '' ? null : $dueOn;
        $today = $this->calendar()->today($spaceId, $this->connections->executionContext($spaceId, $connectionId)?->providerId);
        if ($dueOn !== null && (!self::isDate($dueOn) || $dueOn < $today)) {
            throw new DomainException('charge_due_date_invalid');
        }
        if ($method === ChargeRequest::BOLETO && $dueOn === null) {
            throw new DomainException('charge_due_date_invalid');
        }
        $expiresIn = $expiresInSeconds ?? self::DEFAULT_EXPIRES_IN;
        if ($expiresIn < 60 || $expiresIn > 31536000) {
            throw new DomainException('charge_expiration_invalid');
        }
        if (($stored = $this->replay($connectionId, $spaceId, $invoiceId, $method, $dueOn, $counterAccountId, $requestKey)) !== null) {
            return $stored;
        }
        $invoice = $this->invoice($spaceId, $invoiceId);
        if ($invoice['kind'] !== 'invoice') {
            throw new DomainException('charge_invoice_kind_invalid');
        }
        if (!in_array($invoice['status'], ['issued', 'partially_paid'], true)) {
            throw new DomainException('invoice_not_issued');
        }
        if ($invoice['currency'] !== 'BRL') {
            throw new DomainException('payment_currency_mismatch');
        }
        $amount = $invoice['total_minor'] - $invoice['paid_minor'] - $this->historicalPaid($spaceId, $invoiceId);
        if ($amount < 1) {
            throw new DomainException('charge_nothing_due');
        }
        $this->requireCounterAccount($spaceId, $counterAccountId, $invoice['category_id']);
        if ($this->liveCharge($spaceId, $invoiceId) !== null) {
            return $this->replay($connectionId, $spaceId, $invoiceId, $method, $dueOn, $counterAccountId, $requestKey)
                ?? throw new DomainException('charge_already_open');
        }
        [$context, $provider] = $this->chargeContext($spaceId, $connectionId, false);
        $offered = self::read(fn () => $provider->chargeMethods($context));
        if (!is_array($offered) || !in_array($method, $offered, true)) {
            throw new DomainException('charge_method_unavailable');
        }
        $payer = $this->payer($spaceId, $invoice['contact_id']);
        try {
            $id = $this->insert($spaceId, $connectionId, $invoiceId, $method, $amount, $today, $dueOn, $expiresIn,
                $counterAccountId, $requestKey);
        } catch (DomainException $e) {
            if ($e->getMessage() === 'idempotency_conflict'
                && ($stored = $this->replay($connectionId, $spaceId, $invoiceId, $method, $dueOn, $counterAccountId, $requestKey)) !== null) {
                return $stored;
            }
            throw $e;
        }
        // Two creations with different keys can pass the live check together: the older row wins
        // and the newer one is failed before anything reaches the bank.
        $live = $this->liveCharge($spaceId, $invoiceId);
        if ($live !== null && (int)$live['id'] !== $id) {
            $this->fail($id, 'charge_already_open');
            throw new DomainException('charge_already_open');
        }
        $this->submit($this->rowById($id), $context, $provider, $payer, $invoice);
        return self::row($this->rowById($id));
    }

    /** @return array{charges:list<array<string,mixed>>} */
    public function forInvoice(int $spaceId, int $invoiceId): array {
        $this->finance->requireModuleCapability($spaceId, self::INVOICE_MODULE, 'invoice.read');
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_charges')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'DESC')->setMaxResults(100);
        return ['charges' => array_map([self::class, 'row'], $q->executeQuery()->fetchAllAssociative())];
    }

    /** Ask the bank again; settles the invoice when the charge was paid. */
    public function refresh(int $spaceId, int $chargeRowId): array {
        $this->finance->requireModuleCapability($spaceId, self::INVOICE_MODULE, 'invoice.manage');
        $row = $this->ownRow($spaceId, $chargeRowId);
        $this->connections->requireReadableConnection($spaceId, (int)$row['connection_id']);
        [$context, $provider] = $this->chargeContext($spaceId, (int)$row['connection_id'], false);
        $this->refreshRow($row, $context, $provider, true);
        return self::row($this->rowById($chargeRowId));
    }

    /** Cancel an open charge at the bank so it can no longer be paid. */
    public function cancel(int $spaceId, int $chargeRowId): array {
        $this->finance->requireModuleCapability($spaceId, self::INVOICE_MODULE, 'invoice.manage');
        $row = $this->ownRow($spaceId, $chargeRowId);
        $this->connections->requireReadableConnection($spaceId, (int)$row['connection_id']);
        if ($row['status'] === self::REQUESTED) {
            throw new DomainException('charge_not_confirmed');
        }
        if ($row['status'] !== ProviderCharge::OPEN) {
            return self::row($row);
        }
        [$context, $provider] = $this->chargeContext($spaceId, (int)$row['connection_id'], false);
        $request = $this->requestFor($row, $this->payerForRow($row));
        try {
            $result = $provider->cancelCharge($context, $request, $row['provider_ref'] === null ? null : (string)$row['provider_ref']);
        } catch (\Throwable $e) {
            $code = $e instanceof DomainException ? $e->getMessage() : '';
            throw new DomainException(in_array($code, [...self::READ_CODES, 'charge_rejected'], true) ? $code : 'charge_provider_unavailable');
        }
        if (!$result instanceof ProviderCharge) {
            throw new DomainException('charge_provider_unavailable');
        }
        $this->apply((int)$row['id'], $result);
        $this->settleIfPaid((int)$row['id']);
        return self::row($this->rowById((int)$row['id']));
    }

    /**
     * Unattended refresh of the live charges of one connection (webhook hint): no session,
     * the connection must be schedulable. Settles paid charges in their issuer's name.
     * @return array{checked:int,paid:int,settled:int}
     */
    public function refreshConnection(int $spaceId, int $connectionId, int $limit = self::MAX_SCAN): array {
        $context = $this->connections->requireScheduledExecutionContext($spaceId, $connectionId);
        $provider = $this->providers->provider($context->providerId);
        $out = ['checked' => 0, 'paid' => 0, 'settled' => 0];
        if (!$provider instanceof ChargeProviderInterface) {
            return $out;
        }
        foreach ($this->pendingRows($spaceId, $connectionId, 0, max(1, min($limit, self::MAX_SCAN))) as $row) {
            $out['checked']++;
            try {
                $this->refreshRow($row, $context, $provider, false);
            } catch (\Throwable $e) {
                $this->logger->info('Charge refresh deferred', ['app' => 'librefinance', 'charge' => (int)$row['id'],
                    'code' => $e instanceof DomainException ? $e->getMessage() : 'charge_provider_unavailable']);
                continue;
            }
            $after = $this->rowById((int)$row['id']);
            if ($after['status'] === ProviderCharge::PAID) {
                $out['paid']++;
                if ($after['settlement'] === self::SETTLEMENT_SETTLED) {
                    $out['settled']++;
                }
            }
        }
        return $out;
    }

    /**
     * Scheduled pass over live charges of every connection, ordered by id, from $afterId.
     * @return array{nextAfterId:int,checked:int}
     */
    public function scan(int $afterId, int $limit = self::MAX_SCAN): array {
        $rows = $this->pendingRows(null, null, $afterId, max(1, min($limit, self::MAX_SCAN)));
        $checked = 0;
        $next = 0;
        $contexts = [];
        foreach ($rows as $row) {
            $next = (int)$row['id'];
            $key = $row['space_id'] . ':' . $row['connection_id'];
            if (!array_key_exists($key, $contexts)) {
                try {
                    $context = $this->connections->requireScheduledExecutionContext((int)$row['space_id'], (int)$row['connection_id']);
                    $provider = $this->providers->provider($context->providerId);
                    $contexts[$key] = $provider instanceof ChargeProviderInterface ? [$context, $provider] : null;
                } catch (\Throwable) {
                    $contexts[$key] = null;
                }
            }
            if ($contexts[$key] === null) {
                continue;
            }
            $checked++;
            try {
                $this->refreshRow($row, $contexts[$key][0], $contexts[$key][1], false);
            } catch (\Throwable $e) {
                $this->logger->info('Charge refresh deferred', ['app' => 'librefinance', 'charge' => (int)$row['id'],
                    'code' => $e instanceof DomainException ? $e->getMessage() : 'charge_provider_unavailable']);
            }
        }
        return ['nextAfterId' => count($rows) < $limit ? 0 : $next, 'checked' => $checked];
    }

    /** @param array<string,mixed> $row */
    private function refreshRow(array $row, BankConnectionContext $context, ChargeProviderInterface $provider, bool $interactive): void {
        $id = (int)$row['id'];
        if ($row['status'] === ProviderCharge::PAID) {
            $this->settleIfPaid($id, $interactive);
            return;
        }
        if (!in_array($row['status'], self::LIVE, true)) {
            return;
        }
        $payer = $this->payerForRow($row);
        $request = $this->requestFor($row, $payer);
        $ref = $row['provider_ref'] === null ? null : (string)$row['provider_ref'];
        $current = self::read(fn () => $provider->charge($context, $request, $ref));
        if ($current === null) {
            if ($row['status'] === self::REQUESTED) {
                if ($this->time->getTime() - (int)$row['updated_at'] < self::RESEND_AFTER_SECONDS) {
                    // The first request may still be on its way: wait before sending it again.
                    return;
                }
                // Never reached the bank (or the bank does not know it): send it now with the same ids.
                $this->submit($row, $context, $provider, $payer, null);
                $this->settleIfPaid($id, $interactive);
                return;
            }
            throw new DomainException('charge_not_found');
        }
        if (!$current instanceof ProviderCharge) {
            throw new DomainException('charge_provider_unavailable');
        }
        $this->apply($id, $current);
        $this->settleIfPaid($id, $interactive);
    }

    /** @param array<string,mixed> $row @param array<string,mixed>|null $invoice */
    private function submit(array $row, BankConnectionContext $context, ChargeProviderInterface $provider,
        ChargePayer $payer, ?array $invoice): void {
        $id = (int)$row['id'];
        try {
            $request = $this->requestFor($row, $payer, $invoice);
        } catch (\InvalidArgumentException) {
            // Built before anything is sent, so nothing exists at the bank.
            $this->fail($id, 'charge_payer_invalid');
            return;
        }
        try {
            $result = $provider->createCharge($context, $request);
            if (!$result instanceof ProviderCharge) {
                throw new DomainException('charge_unconfirmed');
            }
            $this->apply($id, $result);
        } catch (\Throwable $e) {
            // After the call only the provider's closed codes prove nothing was created; anything
            // else (including an answer that does not parse) leaves the charge requested.
            $code = $e instanceof DomainException ? $e->getMessage() : '';
            if (in_array($code, self::NOT_CREATED, true)) {
                $this->fail($id, $code);
            } else {
                $this->update($id, ['failure_code' => 'charge_unconfirmed'], self::LIVE);
            }
        }
    }

    /**
     * Store what the bank reported. A final state is never overwritten by a late answer; a failed
     * row is, because the bank itself says the charge exists (a duplicate send refused first).
     */
    private function apply(int $id, ProviderCharge $charge): void {
        $values = ['status' => $charge->status, 'failure_code' => null];
        foreach (['provider_ref' => $charge->providerRef, 'pix_copy_paste' => $charge->pixCopyPaste,
            'boleto_line' => $charge->boletoLine, 'barcode' => $charge->barcode] as $column => $value) {
            if ($value !== null) {
                $values[$column] = $value;
            }
        }
        if ($charge->status === ProviderCharge::PAID) {
            $values['paid_amount'] = $charge->paidCents;
            $values['paid_at'] = $charge->paidAt;
            $values['payment_ref'] = $charge->paymentRef;
        }
        $this->update($id, $values, [...self::LIVE, self::FAILED]);
    }

    /** Only a charge still requested can fail: an open one exists at the bank. */
    private function fail(int $id, string $code): void {
        $this->update($id, ['status' => self::FAILED, 'failure_code' => $code], [self::REQUESTED]);
    }

    /**
     * Settle the invoice for a paid charge once. Runs as the session user when there is one
     * (interactive refresh), otherwise as the user who issued the charge.
     */
    private function settleIfPaid(int $id, bool $interactive = true): void {
        $row = $this->rowById($id);
        if ($row === null || $row['status'] !== ProviderCharge::PAID || $row['settlement'] !== self::SETTLEMENT_NONE) {
            return;
        }
        if ((int)$row['paid_amount'] !== (int)$row['amount']) {
            $this->settlement($id, self::SETTLEMENT_MANUAL, 'charge_paid_amount_differs', null);
            return;
        }
        $context = $this->connections->executionContext((int)$row['space_id'], (int)$row['connection_id']);
        if ($context === null) {
            $this->settlement($id, self::SETTLEMENT_MANUAL, 'sync_connection_inactive', null);
            return;
        }
        $paidOn = $this->calendar()->dateOf((int)$row['paid_at'], (int)$row['space_id'], $context->providerId);
        $previous = $this->session->getUser();
        $impersonate = $previous === null || !$interactive;
        $issuer = $impersonate ? $this->users->get((string)$row['requested_by']) : $previous;
        if ($issuer === null) {
            $this->settlement($id, self::SETTLEMENT_MANUAL, 'charge_issuer_unavailable', null);
            return;
        }
        try {
            if ($impersonate) {
                $this->session->setVolatileActiveUser($issuer);
            }
            $payment = $this->payments->forInvoice((int)$row['space_id'], (int)$row['invoice_id'], $context->bankAccountId,
                (int)$row['counter_account_id'], (int)$row['paid_amount'], $paidOn, 'lfcharge:' . $row['charge_id']);
            // The payment may have been reversed between the workflow's commit and this mark.
            $this->settlement($id, $this->journalReversed((int)$row['space_id'], (int)$payment['journalId'])
                ? self::SETTLEMENT_REVERSED : self::SETTLEMENT_SETTLED, null, (int)$payment['journalId']);
        } catch (\Throwable $e) {
            $code = $e instanceof DomainException && preg_match('/^[a-z][a-z0-9_]{1,63}$/D', $e->getMessage()) === 1
                ? $e->getMessage() : 'charge_settlement_failed';
            $this->settlement($id, self::SETTLEMENT_MANUAL, $code, null);
        } finally {
            if ($impersonate) {
                $this->session->setVolatileActiveUser($previous);
            }
        }
    }

    private function settlement(int $id, string $state, ?string $code, ?int $journalId): void {
        $q = $this->db->getQueryBuilder();
        $q->update('lfb_charges')
            ->set('settlement', $q->createNamedParameter($state))
            ->set('settlement_code', $q->createNamedParameter($code))
            ->set('journal_id', $q->createNamedParameter($journalId, $journalId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT))
            ->set('updated_at', $q->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            // A successful settlement also replaces a manual mark written by a concurrent attempt
            // that failed, so nobody settles by hand what the workflow already posted.
            ->andWhere($q->expr()->in('settlement', $q->createNamedParameter(
                in_array($state, [self::SETTLEMENT_SETTLED, self::SETTLEMENT_REVERSED], true)
                ? [self::SETTLEMENT_NONE, self::SETTLEMENT_MANUAL] : [self::SETTLEMENT_NONE], IQueryBuilder::PARAM_STR_ARRAY)))
            ->executeStatement();
    }

    private function journalReversed(int $spaceId, int $journalId): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_journals')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('reversed_journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    /** @param array<string,mixed> $row @param array<string,mixed>|null $invoice */
    private function requestFor(array $row, ChargePayer $payer, ?array $invoice = null): ChargeRequest {
        $invoice ??= $this->invoiceRow((int)$row['space_id'], (int)$row['invoice_id']);
        $number = $invoice === null ? '' : (string)$invoice['number'];
        $description = mb_substr('Fatura ' . preg_replace('/[\x00-\x1F\x7F]/u', '', $number), 0, 140);
        return new ChargeRequest((string)$row['method'], (string)$row['charge_id'], (string)$row['reference'],
            (int)$row['amount'], $row['due_on'] === null ? null : (string)$row['due_on'], (int)$row['expires_in'],
            $description, $payer, (string)$row['issued_on']);
    }

    /** @param array<string,mixed> $row */
    private function payerForRow(array $row): ChargePayer {
        $invoice = $this->invoiceRow((int)$row['space_id'], (int)$row['invoice_id']);
        return $this->payer((int)$row['space_id'], $invoice === null ? null : ($invoice['contact_id'] === null ? null : (int)$invoice['contact_id']));
    }

    private function payer(int $spaceId, ?int $contactId): ChargePayer {
        if ($contactId === null) {
            throw new DomainException('charge_payer_invalid');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('name', 'tax_id', 'email', 'billing_line1', 'billing_line2', 'billing_city', 'billing_region', 'billing_postal_code')
            ->from('lf_contacts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
        $c = $q->executeQuery()->fetchAssociative();
        if ($c === false) {
            throw new DomainException('charge_payer_invalid');
        }
        $digits = preg_replace('/\D/', '', (string)($c['tax_id'] ?? ''));
        $text = static fn ($v): ?string => $v === null || trim((string)$v) === '' ? null : trim((string)$v);
        try {
            return new ChargePayer(trim((string)$c['name']), in_array(strlen($digits), [11, 14], true) ? $digits : null,
                $text($c['email']), $text($c['billing_line1']), $text($c['billing_line2']), $text($c['billing_city']),
                $text($c['billing_region']), $text($c['billing_postal_code']) === null ? null : preg_replace('/\D/', '', (string)$c['billing_postal_code']));
        } catch (\InvalidArgumentException) {
            throw new DomainException('charge_payer_invalid');
        }
    }

    /** @return array{0:BankConnectionContext,1:ChargeProviderInterface} */
    private function chargeContext(int $spaceId, int $connectionId, bool $scheduled): array {
        $context = $scheduled ? $this->connections->requireScheduledExecutionContext($spaceId, $connectionId)
            : $this->connections->requireExecutionContext($spaceId, $connectionId);
        $provider = $this->providers->provider($context->providerId);
        if (!$provider instanceof ChargeProviderInterface) {
            throw new DomainException('charge_unsupported');
        }
        return [$context, $provider];
    }

    /**
     * @internal for ChargeRefundService; the caller checks the capability.
     * @param array<string,mixed> $row
     * @return array{0:BankConnectionContext,1:ChargeProviderInterface,2:ChargeRequest}
     */
    public function providerCall(array $row, bool $scheduled): array {
        [$context, $provider] = $this->chargeContext((int)$row['space_id'], (int)$row['connection_id'], $scheduled);
        return [$context, $provider, $this->requestFor($row, $this->payerForRow($row))];
    }

    private static function read(callable $call): mixed {
        try {
            return $call();
        } catch (\Throwable $e) {
            $code = $e instanceof DomainException ? $e->getMessage() : '';
            throw new DomainException(in_array($code, self::READ_CODES, true) ? $code : 'charge_provider_unavailable');
        }
    }

    /** @return array<string,mixed>|null */
    private function replay(int $connectionId, int $spaceId, int $invoiceId, string $method, ?string $dueOn,
        int $counterAccountId, string $requestKey): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_charges')
            ->where($q->expr()->eq('connection_id', $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('request_key', $q->createNamedParameter($requestKey)));
        $existing = $q->executeQuery()->fetchAssociative();
        if ($existing === false) {
            return null;
        }
        if ((int)$existing['space_id'] !== $spaceId || (int)$existing['invoice_id'] !== $invoiceId
            || $existing['method'] !== $method || ($existing['due_on'] === null ? null : (string)$existing['due_on']) !== $dueOn
            || (int)$existing['counter_account_id'] !== $counterAccountId) {
            throw new DomainException('idempotency_conflict');
        }
        return self::row($existing);
    }

    /** @return array<string,mixed>|null */
    private function liveCharge(int $spaceId, int $invoiceId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_charges')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('status', $q->createNamedParameter(self::LIVE, IQueryBuilder::PARAM_STR_ARRAY)))
            ->orderBy('id', 'ASC')->setMaxResults(1);
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> live charges, and paid ones not yet settled */
    private function pendingRows(?int $spaceId, ?int $connectionId, int $afterId, int $limit): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_charges')
            ->where($q->expr()->gt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->orX(
                $q->expr()->in('status', $q->createNamedParameter(self::LIVE, IQueryBuilder::PARAM_STR_ARRAY)),
                $q->expr()->andX(
                    $q->expr()->eq('status', $q->createNamedParameter(ProviderCharge::PAID)),
                    $q->expr()->eq('settlement', $q->createNamedParameter(self::SETTLEMENT_NONE)))))
            ->orderBy('id', 'ASC')->setMaxResults($limit);
        if ($spaceId !== null) {
            $q->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        }
        if ($connectionId !== null) {
            $q->andWhere($q->expr()->eq('connection_id', $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT)));
        }
        return $q->executeQuery()->fetchAllAssociative();
    }

    /**
     * @internal for ChargeRefundService; the caller checks the capability.
     * @return array<string,mixed>
     */
    public function ownRow(int $spaceId, int $id): array {
        $row = $this->rowById($id);
        if ($row === null || (int)$row['space_id'] !== $spaceId) {
            throw new DomainException('charge_not_found');
        }
        return $row;
    }

    /** @return array<string,mixed>|null */
    private function rowById(int $id): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_charges')
            ->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    /** @return array{kind:string,status:string,currency:string,total_minor:int,paid_minor:int,contact_id:?int,category_id:?int,number:string} */
    private function invoice(int $spaceId, int $invoiceId): array {
        $row = $this->invoiceRow($spaceId, $invoiceId) ?? throw new DomainException('invoice_not_found');
        return ['kind' => (string)$row['kind'], 'status' => (string)$row['status'], 'currency' => (string)$row['currency'],
            'total_minor' => (int)$row['total_minor'], 'paid_minor' => (int)$row['paid_minor'],
            'contact_id' => $row['contact_id'] === null ? null : (int)$row['contact_id'],
            'category_id' => $row['category_id'] === null ? null : (int)$row['category_id'], 'number' => (string)$row['number']];
    }

    /** @return array<string,mixed>|null */
    private function invoiceRow(int $spaceId, int $invoiceId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('kind', 'status', 'currency', 'total_minor', 'paid_minor', 'contact_id', 'category_id', 'number')->from('lfi_invoices')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    private function historicalPaid(int $spaceId, int $invoiceId): int {
        $q = $this->db->getQueryBuilder();
        $q->select('source_paid_minor')->from('lfi_bill_origins')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
        $paid = $q->executeQuery()->fetchOne();
        return $paid === false || $paid === null ? 0 : (int)$paid;
    }

    private function requireCounterAccount(int $spaceId, int $accountId, ?int $categoryId): void {
        $q = $this->db->getQueryBuilder();
        $q->select('class', 'currency', 'active', 'is_bank')->from('lf_accounts')
            ->where($q->expr()->eq('id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $a = $q->executeQuery()->fetchAssociative();
        if ($a === false || !(bool)$a['active'] || (bool)$a['is_bank'] || (string)$a['currency'] !== 'BRL'
            || !$this->categories->acceptsDocumentCounterpart($spaceId, 'invoice', $categoryId, $accountId,
                (string)$a['class'])) {
            throw new DomainException('payment_account_not_found');
        }
    }

    private function insert(int $spaceId, int $connectionId, int $invoiceId, string $method, int $amount,
        string $issuedOn, ?string $dueOn, int $expiresIn, int $counterAccountId, string $requestKey): int {
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null) {
            throw new DomainException('authentication_required');
        }
        $now = $this->time->getTime();
        $chargeId = 'LF' . $this->random->generate(30, ISecureRandom::CHAR_ALPHANUMERIC);
        $q = $this->db->getQueryBuilder();
        $q->insert('lfb_charges')->values([
            'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
            'connection_id' => $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT),
            'invoice_id' => $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT),
            'method' => $q->createNamedParameter($method),
            'charge_id' => $q->createNamedParameter($chargeId),
            // The short reference (boleto "seu número") is a prefix of the charge id: stable on every retry.
            'reference' => $q->createNamedParameter(substr($chargeId, 0, 18)),
            'request_key' => $q->createNamedParameter($requestKey),
            'amount' => $q->createNamedParameter($amount, IQueryBuilder::PARAM_INT),
            'issued_on' => $q->createNamedParameter($issuedOn),
            'due_on' => $q->createNamedParameter($dueOn, $dueOn === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
            'expires_in' => $q->createNamedParameter($expiresIn, IQueryBuilder::PARAM_INT),
            'counter_account_id' => $q->createNamedParameter($counterAccountId, IQueryBuilder::PARAM_INT),
            'status' => $q->createNamedParameter(self::REQUESTED),
            'settlement' => $q->createNamedParameter(self::SETTLEMENT_NONE),
            'requested_by' => $q->createNamedParameter($uid),
            'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
            'updated_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
        ]);
        try {
            $q->executeStatement();
        } catch (DbException $e) {
            if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('idempotency_conflict');
            }
            throw $e;
        }
        return $q->getLastInsertId();
    }

    /** @param array<string,mixed> $values @param list<string> $from */
    private function update(int $id, array $values, array $from): void {
        $q = $this->db->getQueryBuilder();
        $q->update('lfb_charges');
        foreach ($values as $column => $value) {
            $q->set($column, $q->createNamedParameter($value, match (true) {
                $value === null => IQueryBuilder::PARAM_NULL,
                is_int($value) => IQueryBuilder::PARAM_INT,
                default => IQueryBuilder::PARAM_STR,
            }));
        }
        $q->set('updated_at', $q->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('status', $q->createNamedParameter($from, IQueryBuilder::PARAM_STR_ARRAY)));
        $q->executeStatement();
    }

    private static function isDate(string $value): bool {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $d !== false && $d->format('Y-m-d') === $value;
    }

    /** @return array<string,mixed> */
    public static function row(array $r): array {
        $int = static fn ($v): ?int => $v === null ? null : (int)$v;
        $str = static fn ($v): ?string => $v === null ? null : (string)$v;
        return ['id' => (int)$r['id'], 'connectionId' => (int)$r['connection_id'], 'invoiceId' => (int)$r['invoice_id'],
            'method' => (string)$r['method'], 'chargeId' => (string)$r['charge_id'], 'reference' => (string)$r['reference'],
            'amountCents' => (int)$r['amount'], 'issuedOn' => (string)$r['issued_on'], 'dueOn' => $str($r['due_on']),
            'expiresInSeconds' => (int)$r['expires_in'], 'counterAccountId' => (int)$r['counter_account_id'],
            'status' => (string)$r['status'], 'failureCode' => $str($r['failure_code']),
            'providerRef' => $str($r['provider_ref']), 'pixCopyPaste' => $str($r['pix_copy_paste']),
            'boletoLine' => $str($r['boleto_line']), 'barcode' => $str($r['barcode']),
            'paidCents' => $int($r['paid_amount']), 'paidAt' => $int($r['paid_at']), 'paymentRef' => $str($r['payment_ref']),
            'settlement' => (string)$r['settlement'], 'settlementCode' => $str($r['settlement_code']),
            'journalId' => $int($r['journal_id']), 'refundedCents' => (int)($r['refunded_amount'] ?? 0),
            'dispute' => $str($r['dispute'] ?? null), 'disputedCents' => $int($r['disputed_amount'] ?? null),
            // The receipt is still in the books although the provider returned or is holding the money.
            'needsReview' => $r['settlement'] === self::SETTLEMENT_SETTLED && ((int)($r['refunded_amount'] ?? 0) > 0
                || in_array($r['dispute'] ?? null, [ChargeReversals::DISPUTE_OPEN, ChargeReversals::DISPUTE_LOST], true)),
            'requestedBy' => (string)$r['requested_by'],
            'createdAt' => (int)$r['created_at'], 'updatedAt' => (int)$r['updated_at']];
    }
}
