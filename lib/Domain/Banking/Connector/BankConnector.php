<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking\Connector;

use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use OCA\LibreFinance\Domain\Banking\Providers\BalanceProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\BankProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\BankTimeZoneInterface;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRefund;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRefundProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRequest;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeReversals;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPayment;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentException;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentResult;
use OCA\LibreFinance\Domain\Banking\Providers\PaymentReceipt;
use OCA\LibreFinance\Domain\Banking\Providers\PixKeyOwner;
use OCA\LibreFinance\Domain\Banking\Providers\PixProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\PixRefund;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderBalance;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderCharge;
use OCA\LibreFinance\Domain\Banking\Providers\ReceivedPix;

/**
 * The one object a bank app registers for its provider id. The registry holds a
 * single provider per id and core services find a capability with instanceof, so
 * this class implements every capability interface and delegates each one to an
 * optional part. A missing part fails closed with the code a provider without that
 * credential gives: *_provider_unavailable for reads, a "not sent" code for writes,
 * no charge methods and no outbound capabilities.
 *
 * A bank app writes only its parts, each against the core interface it implements,
 * and registers one connector (see docs/BANK-CONNECTORS.md):
 *
 *     $event->register(new BankConnector('librefinance_mybank', 'mybank', 'My Bank',
 *         statements: new MyBankStatements(...), pix: new BacenPixProvider(...)));
 */
final class BankConnector implements BankProviderInterface, PixProviderInterface, BalanceProviderInterface,
    ChargeProviderInterface, ChargeRefundProviderInterface, OutboundPaymentProviderInterface, BankTimeZoneInterface {
    public function __construct(
        private readonly string $appId,
        private readonly string $providerId,
        private readonly string $name,
        private readonly ?StatementSourceInterface $statements = null,
        private readonly ?PixProviderInterface $pix = null,
        private readonly ?BalanceProviderInterface $balance = null,
        private readonly ?ChargeProviderInterface $charges = null,
        private readonly ?OutboundPaymentProviderInterface $payments = null,
        private readonly ?string $timeZone = null,
    ) {
        if (!preg_match('/^[a-z][a-z0-9_]{1,63}$/D', $appId) || !preg_match('/^[a-z][a-z0-9_]{1,40}$/D', $providerId)
            || trim($name) === '' || mb_strlen($name) > 120
            || ($timeZone !== null && !in_array($timeZone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true))) {
            throw new InvalidArgumentException('invalid_bank_connector');
        }
        foreach ([$statements, $pix, $balance, $charges, $payments] as $part) {
            // A part that is itself a registered provider would be a second identity for the same id.
            if ($part instanceof BankProviderInterface) {
                throw new InvalidArgumentException('invalid_bank_connector');
            }
        }
    }

    public function appId(): string {
        return $this->appId;
    }

    public function id(): string {
        return $this->providerId;
    }

    public function name(): string {
        return $this->name;
    }

    /**
     * IANA zone of the bank's own calendar (statement days, due dates), when the
     * connector declares one; an empty answer means "use the space's zone".
     */
    public function bankTimeZone(): string {
        return $this->timeZone ?? '';
    }

    /** Parts this connector offers, for diagnostics and tests. @return list<string> */
    public function capabilities(): array {
        $out = [];
        foreach (['statements' => $this->statements, 'pix' => $this->pix, 'balance' => $this->balance,
            'charges' => $this->charges, 'payments' => $this->payments] as $name => $part) {
            if ($part !== null) {
                $out[] = $name;
            }
        }
        return $out;
    }

    public function fetch(BankConnectionContext $context, DateTimeImmutable $from, DateTimeImmutable $through): iterable {
        return self::part($this->statements, 'sync_reader_unavailable')->fetch($context, $from, $through);
    }

    public function receivedPix(BankConnectionContext $context, DateTimeImmutable $from, DateTimeImmutable $through): array {
        return self::part($this->pix, 'pix_provider_unavailable')->receivedPix($context, $from, $through);
    }

    public function receivedPixById(BankConnectionContext $context, string $endToEndId): ?ReceivedPix {
        return self::part($this->pix, 'pix_provider_unavailable')->receivedPixById($context, $endToEndId);
    }

    public function refundPix(BankConnectionContext $context, string $endToEndId, string $refundId,
        int $amountCents, string $description): PixRefund {
        // Without a Pix part nothing can have reached the bank.
        return self::part($this->pix, 'pix_refund_not_sent')->refundPix($context, $endToEndId, $refundId, $amountCents, $description);
    }

    public function pixRefund(BankConnectionContext $context, string $endToEndId, string $refundId): PixRefund {
        return self::part($this->pix, 'pix_provider_unavailable')->pixRefund($context, $endToEndId, $refundId);
    }

    public function currentBalance(BankConnectionContext $context): ProviderBalance {
        return self::part($this->balance, 'balance_provider_unavailable')->currentBalance($context);
    }

    public function chargeMethods(BankConnectionContext $context): array {
        return $this->charges === null ? [] : $this->charges->chargeMethods($context);
    }

    public function createCharge(BankConnectionContext $context, ChargeRequest $request): ProviderCharge {
        return self::part($this->charges, 'charge_method_unavailable')->createCharge($context, $request);
    }

    public function charge(BankConnectionContext $context, ChargeRequest $request, ?string $providerRef): ?ProviderCharge {
        return self::part($this->charges, 'charge_provider_unavailable')->charge($context, $request, $providerRef);
    }

    public function cancelCharge(BankConnectionContext $context, ChargeRequest $request, ?string $providerRef): ProviderCharge {
        return self::part($this->charges, 'charge_provider_unavailable')->cancelCharge($context, $request, $providerRef);
    }

    public function refundableMethods(BankConnectionContext $context): array {
        return $this->charges instanceof ChargeRefundProviderInterface ? $this->charges->refundableMethods($context) : [];
    }

    public function refundCharge(BankConnectionContext $context, ChargeRequest $request, ?string $providerRef,
        string $refundId, int $amountCents): ChargeRefund {
        // Without this part nothing can have reached the bank.
        return self::part($this->refunds(), 'charge_refund_not_sent')->refundCharge($context, $request, $providerRef, $refundId, $amountCents);
    }

    public function chargeReversals(BankConnectionContext $context, ChargeRequest $request, ?string $providerRef): ChargeReversals {
        // Charges that cannot be refunded here have nothing to report.
        return $this->refunds()?->chargeReversals($context, $request, $providerRef) ?? new ChargeReversals();
    }

    /** The charges part, when it can also refund. */
    private function refunds(): ?ChargeRefundProviderInterface {
        return $this->charges instanceof ChargeRefundProviderInterface ? $this->charges : null;
    }

    public function outboundCapabilities(BankConnectionContext $context): array {
        return $this->payments === null ? [] : $this->payments->outboundCapabilities($context);
    }

    public function lookupPixKey(BankConnectionContext $context, string $keyType, string $key): PixKeyOwner {
        return $this->payments()->lookupPixKey($context, $keyType, $key);
    }

    public function sendPayment(BankConnectionContext $context, OutboundPayment $payment): OutboundPaymentResult {
        return $this->payments()->sendPayment($context, $payment);
    }

    public function paymentStatus(BankConnectionContext $context, string $requestKey, ?string $bankReference): OutboundPaymentResult {
        return $this->payments()->paymentStatus($context, $requestKey, $bankReference);
    }

    public function receipt(BankConnectionContext $context, string $bankReference): ?PaymentReceipt {
        return $this->payments?->receipt($context, $bankReference);
    }

    private function payments(): OutboundPaymentProviderInterface {
        if ($this->payments === null) {
            throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_CAPABILITY_UNSUPPORTED);
        }
        return $this->payments;
    }

    /**
     * @template T of object
     * @param T|null $part
     * @return T
     */
    private static function part(?object $part, string $code): object {
        if ($part === null) {
            throw new DomainException($code);
        }
        return $part;
    }
}
