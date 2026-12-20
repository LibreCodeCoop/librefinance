<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking\Providers;

use DateTimeImmutable;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPayment;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentException;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentResult;
use OCA\LibreFinance\Domain\Banking\Providers\PaymentDestination;
use OCA\LibreFinance\Domain\Banking\Providers\PaymentReceipt;
use OCA\LibreFinance\Domain\Banking\Providers\PixKeyOwner;

/**
 * Deterministic in-memory bank for tests. Idempotent by request key: a
 * repeated key returns the stored payment and never pays again.
 *  - Pix (key or account) and internal transfers are paid at once; TED stays
 *    sent until settle(); a scheduled payment stays processing until settle().
 *  - failNextSend() injects one normalized failure. With PAYMENT_UNKNOWN and
 *    $reachedBank true the payment IS recorded (and paid) before the
 *    exception, like a timeout after the bank accepted the request.
 *  - With $requiresBankSignature every accepted payment first stays
 *    awaiting_bank_signature until signInBank() (a person approving it in the
 *    bank's own app); it then takes the status it would have had.
 */
final class FakeOutboundPaymentProvider implements OutboundPaymentProviderInterface {
    /** Fake ISPB used in generated end-to-end ids. */
    public const ISPB = '12345678';

    /** @var array<string, OutboundPaymentResult> */
    private array $results = [];
    /** @var array<string, OutboundPayment> */
    private array $payments = [];
    /** @var array<string, string> bank reference => request key */
    private array $references = [];
    /** @var array<string, OutboundPaymentResult> result each unsigned payment takes once signed */
    private array $unsigned = [];
    private ?string $nextFailure = null;
    private bool $nextFailureReachedBank = false;
    /** Number of sendPayment() calls, successful or not. */
    public int $sendCalls = 0;

    /**
     * @param list<string> $capabilities
     * @param array<string, PixKeyOwner> $keys indexed by "keyType:key"
     */
    public function __construct(
        private array $capabilities = ['pix_key', 'pix_account', 'ted', 'internal', 'bank_scheduling',
            'pix_key_lookup', 'bank_receipt'],
        private array $keys = [],
        private DateTimeImmutable $now = new DateTimeImmutable('2026-12-19T12:00:00-03:00'),
        private bool $requiresBankSignature = false,
    ) {
    }

    /** Sign a payment awaiting signature, as a person would in the bank's app. */
    public function signInBank(string $requestKey): void {
        $signed = $this->unsigned[$requestKey];
        unset($this->unsigned[$requestKey]);
        $this->results[$requestKey] = $signed;
    }

    public function failNextSend(string $code, bool $reachedBank = false): void {
        $this->nextFailure = $code;
        $this->nextFailureReachedBank = $reachedBank;
    }

    /** Settle a sent TED or a scheduled payment. */
    public function settle(string $requestKey): void {
        $current = $this->results[$requestKey];
        $this->results[$requestKey] = new OutboundPaymentResult($requestKey, OutboundPaymentResult::PAID,
            $current->bankReference, paidAt: $this->now);
    }

    /** Payments that moved money (each request key at most once). */
    public function paidCount(): int {
        return count(array_filter($this->results, static fn (OutboundPaymentResult $r): bool => $r->status === OutboundPaymentResult::PAID));
    }

    /** Payments the bank accepted (each request key at most once), whatever their status. */
    public function acceptedCount(): int {
        return count($this->payments);
    }

    public function sentPayment(string $requestKey): ?OutboundPayment {
        return $this->payments[$requestKey] ?? null;
    }

    public function outboundCapabilities(BankConnectionContext $context): array {
        return $this->capabilities;
    }

    public function lookupPixKey(BankConnectionContext $context, string $keyType, string $key): PixKeyOwner {
        if (!in_array(OutboundPayment::CAPABILITY_PIX_KEY_LOOKUP, $this->capabilities, true)) {
            throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_CAPABILITY_UNSUPPORTED);
        }
        return $this->keys[$keyType . ':' . $key]
            ?? throw new OutboundPaymentException(OutboundPaymentException::PIX_KEY_NOT_FOUND);
    }

    public function sendPayment(BankConnectionContext $context, OutboundPayment $payment): OutboundPaymentResult {
        $this->sendCalls++;
        $key = $payment->requestKey;
        if (isset($this->results[$key])) {
            return $this->results[$key];
        }
        $destination = $payment->destination;
        if (!in_array($destination->method, $this->capabilities, true)
            || ($payment->scheduledFor !== null && !in_array(OutboundPayment::CAPABILITY_BANK_SCHEDULING, $this->capabilities, true))) {
            throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_CAPABILITY_UNSUPPORTED);
        }
        if ($this->nextFailure !== null && !$this->nextFailureReachedBank) {
            $code = $this->nextFailure;
            $this->nextFailure = null;
            throw new OutboundPaymentException($code);
        }
        if ($destination->method === PaymentDestination::PIX_KEY
            && !isset($this->keys[$destination->keyType . ':' . $destination->key])) {
            throw new OutboundPaymentException(OutboundPaymentException::PIX_KEY_NOT_FOUND);
        }
        $reference = $this->reference($payment);
        $this->payments[$key] = $payment;
        $this->references[$reference] = $key;
        if ($payment->scheduledFor !== null) {
            $result = new OutboundPaymentResult($key, OutboundPaymentResult::PROCESSING, $reference);
        } elseif ($destination->method === PaymentDestination::TED) {
            $result = new OutboundPaymentResult($key, OutboundPaymentResult::SENT, $reference);
        } else {
            $result = new OutboundPaymentResult($key, OutboundPaymentResult::PAID, $reference, paidAt: $this->now);
        }
        if ($this->requiresBankSignature) {
            $this->unsigned[$key] = $result;
            $result = new OutboundPaymentResult($key, OutboundPaymentResult::AWAITING_BANK_SIGNATURE, $reference);
        }
        $this->results[$key] = $result;
        if ($this->nextFailure !== null) {
            $code = $this->nextFailure;
            $this->nextFailure = null;
            throw new OutboundPaymentException($code);
        }
        return $result;
    }

    public function paymentStatus(BankConnectionContext $context, string $requestKey, ?string $bankReference): OutboundPaymentResult {
        return $this->results[$requestKey]
            ?? throw new OutboundPaymentException(OutboundPaymentException::PAYMENT_NOT_SENT);
    }

    public function receipt(BankConnectionContext $context, string $bankReference): ?PaymentReceipt {
        $key = $this->references[$bankReference] ?? null;
        if ($key === null || $this->results[$key]->status !== OutboundPaymentResult::PAID
            || !in_array(OutboundPayment::CAPABILITY_BANK_RECEIPT, $this->capabilities, true)) {
            return null;
        }
        $payment = $this->payments[$key];
        return new PaymentReceipt('text/plain', sprintf("%s\n%d\n%s\n", $bankReference,
            $payment->amountCents, $payment->destination->masked()), $bankReference);
    }

    /** Pix end-to-end id shape: E + ISPB + yyyyMMddHHmm + 11 alphanumerics derived from the key. */
    private function reference(OutboundPayment $payment): string {
        $suffix = strtoupper(substr(hash('sha256', $payment->requestKey), 0, 11));
        return ($payment->destination->isPix() ? 'E' : 'T') . self::ISPB
            . $this->now->format('YmdHi') . $suffix;
    }
}
