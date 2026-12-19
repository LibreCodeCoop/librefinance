<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Domain\Banking\Providers;

use DomainException;
use InvalidArgumentException;
use Throwable;

/**
 * Normalized failure of an outbound payment provider. The message is exactly
 * the code; provider texts and payloads never travel in it.
 *
 * Only PAYMENT_UNKNOWN leaves the money state open: after it (and after any
 * other throwable from sendPayment()) the caller must ask paymentStatus() with
 * the same request key before doing anything else, and must never send a new
 * request in the meantime. Every other code means nothing left the account.
 */
final class OutboundPaymentException extends DomainException {
    /** The request never reached the bank; safe to retry with the SAME request key. */
    public const PAYMENT_NOT_SENT = 'payment_not_sent';
    /** The request may have reached the bank: query paymentStatus() first. */
    public const PAYMENT_UNKNOWN = 'payment_unknown';
    /** The bank refused this payment (invalid account, limits, balance...). */
    public const PAYMENT_REJECTED = 'payment_rejected';
    /** Credentials, scopes or consent do not allow sending payments. */
    public const PAYMENT_ACCESS_REJECTED = 'payment_access_rejected';
    /** The bank asked to slow down; nothing was processed. */
    public const PAYMENT_RATE_LIMITED = 'payment_rate_limited';
    /** The provider does not offer this method or bank-side scheduling. */
    public const PAYMENT_CAPABILITY_UNSUPPORTED = 'payment_capability_unsupported';
    /** The DICT has no such key (lookupPixKey(), or sendPayment() by key). */
    public const PIX_KEY_NOT_FOUND = 'pix_key_not_found';
    /** A read (status, lookup, receipt) could not reach the bank. Never used for sendPayment(). */
    public const PAYMENT_PROVIDER_UNAVAILABLE = 'payment_provider_unavailable';

    public const CODES = [
        self::PAYMENT_NOT_SENT, self::PAYMENT_UNKNOWN, self::PAYMENT_REJECTED,
        self::PAYMENT_ACCESS_REJECTED, self::PAYMENT_RATE_LIMITED,
        self::PAYMENT_CAPABILITY_UNSUPPORTED, self::PIX_KEY_NOT_FOUND,
        self::PAYMENT_PROVIDER_UNAVAILABLE,
    ];

    public function __construct(string $code, ?Throwable $previous = null) {
        if (!in_array($code, self::CODES, true)) {
            throw new InvalidArgumentException('invalid_outbound_payment_code');
        }
        parent::__construct($code, 0, $previous);
    }

    public function code(): string {
        return $this->getMessage();
    }

    /** True when the bank state is unknown and must be queried before any retry. */
    public function outcomeUnknown(): bool {
        return $this->getMessage() === self::PAYMENT_UNKNOWN;
    }

    /**
     * Normalize anything a provider threw. Outside the contract, a send becomes
     * PAYMENT_UNKNOWN (it may have reached the bank) and a read becomes
     * PAYMENT_PROVIDER_UNAVAILABLE. A read can never claim PAYMENT_UNKNOWN, and
     * a send can never claim PAYMENT_PROVIDER_UNAVAILABLE: that read-only code
     * does not say whether the request reached the bank, so it becomes
     * PAYMENT_UNKNOWN.
     */
    public static function normalize(Throwable $e, bool $sending): self {
        if ($e instanceof self
            && ($sending ? $e->code() !== self::PAYMENT_PROVIDER_UNAVAILABLE : !$e->outcomeUnknown())) {
            return $e;
        }
        return new self($sending ? self::PAYMENT_UNKNOWN : self::PAYMENT_PROVIDER_UNAVAILABLE, $e);
    }
}
