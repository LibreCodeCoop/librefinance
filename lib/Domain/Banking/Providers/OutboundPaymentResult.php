<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Domain\Banking\Providers;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * An outbound payment as the bank reports it:
 *  - sent: accepted by the bank, not yet settled (typical for TED);
 *  - processing: in flight or scheduled at the bank; ask again later;
 *  - awaiting_bank_signature: the bank accepted it, but a person must still
 *    sign (approve) it in the bank's own channel before it runs; ask again later;
 *  - paid: money left the account ($paidAt when the bank tells it);
 *  - failed: refused or returned, nothing left (or it came back); $failureCode says why;
 *  - cancelled: a scheduled payment cancelled before it ran.
 * $bankReference is the Pix end-to-end id or the TED control number.
 * $bankMessage is a short bank text for operators, cut to 255 characters.
 */
final readonly class OutboundPaymentResult {
    public const SENT = 'sent';
    public const PROCESSING = 'processing';
    public const AWAITING_BANK_SIGNATURE = 'awaiting_bank_signature';
    public const PAID = 'paid';
    public const FAILED = 'failed';
    public const CANCELLED = 'cancelled';
    public const STATUSES = [self::SENT, self::PROCESSING, self::AWAITING_BANK_SIGNATURE, self::PAID,
        self::FAILED, self::CANCELLED];
    public const BANK_REFERENCE_PATTERN = '/^[A-Za-z0-9]{1,40}$/D';
    public const FAILURE_CODE_PATTERN = '/^[a-z][a-z0-9_]{1,63}$/D';
    public const BANK_MESSAGE_MAX_LENGTH = 255;

    public ?string $bankMessage;

    public function __construct(
        public string $requestKey,
        public string $status,
        public ?string $bankReference = null,
        public ?string $failureCode = null,
        ?string $bankMessage = null,
        public ?DateTimeImmutable $paidAt = null,
    ) {
        if (!preg_match(OutboundPayment::REQUEST_KEY_PATTERN, $requestKey)
            || !in_array($status, self::STATUSES, true)
            || ($bankReference !== null && !preg_match(self::BANK_REFERENCE_PATTERN, $bankReference))
            || ($failureCode !== null && (!preg_match(self::FAILURE_CODE_PATTERN, $failureCode)
                || !in_array($status, [self::FAILED, self::CANCELLED], true)))
            || ($paidAt !== null && $status !== self::PAID)) {
            throw new InvalidArgumentException('invalid_outbound_payment_result');
        }
        $message = $bankMessage === null ? '' : trim((string)preg_replace('/[\p{C}\s]+/u', ' ', $bankMessage));
        $this->bankMessage = $message === '' ? null : mb_substr($message, 0, self::BANK_MESSAGE_MAX_LENGTH);
    }

    /**
     * paid, failed and cancelled never change again; sent, processing and
     * awaiting_bank_signature must be polled.
     */
    public function isFinal(): bool {
        return in_array($this->status, [self::PAID, self::FAILED, self::CANCELLED], true);
    }
}
