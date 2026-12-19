<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Domain\Banking\Providers;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * One payment the connection's account must send. Amounts in cents.
 *
 * $requestKey is the caller-chosen idempotency id handed to the bank (1-35
 * alphanumerics, the Pix txid/refund-id convention): sending again with the
 * same key never pays twice. $description is shown to the payee (0-140).
 * $payeeTaxId, when given, is the tax id the payee must have: core compares it
 * with the DICT answer before paying a key, and it must equal the holder of
 * an account destination. $scheduledFor asks the bank to pay on that date and
 * is only sent to providers that declare the bank_scheduling capability, and
 * only when the local time of day does not matter: bank scheduling is by date.
 */
final readonly class OutboundPayment {
    public const METHODS = PaymentDestination::METHODS;
    /**
     * Capability (besides METHODS) of a provider whose bank accepts a future
     * payment date. Date only: the provider uses just the calendar date of
     * $scheduledFor in the bank's own timezone (America/Sao_Paulo for
     * Brazilian banks) and ignores its time of day.
     */
    public const CAPABILITY_BANK_SCHEDULING = 'bank_scheduling';
    /** Capability of a provider that implements lookupPixKey() (DICT lookup). */
    public const CAPABILITY_PIX_KEY_LOOKUP = 'pix_key_lookup';
    /** Capability of a provider whose bank returns payment receipts (receipt()). */
    public const CAPABILITY_BANK_RECEIPT = 'bank_receipt';
    public const REQUEST_KEY_PATTERN = PixRefund::ID_PATTERN;
    public const MAX_AMOUNT_CENTS = 9_000_000_000_000;
    public const DESCRIPTION_MAX_LENGTH = 140;

    public function __construct(
        public string $requestKey,
        public int $amountCents,
        public PaymentDestination $destination,
        public string $description = '',
        public ?string $payeeTaxId = null,
        public ?DateTimeImmutable $scheduledFor = null,
    ) {
        if (!preg_match(self::REQUEST_KEY_PATTERN, $requestKey)
            || $amountCents < 1 || $amountCents > self::MAX_AMOUNT_CENTS
            || ($description !== '' && !PaymentDestination::isValidName($description))
            || ($payeeTaxId !== null && !BrazilianTaxId::isValid($payeeTaxId))
            || ($payeeTaxId !== null && $destination->holderTaxId !== null && $payeeTaxId !== $destination->holderTaxId)) {
            throw new InvalidArgumentException('invalid_outbound_payment');
        }
    }

    /** @return list<string> */
    public static function capabilities(): array {
        return [...self::METHODS, self::CAPABILITY_BANK_SCHEDULING, self::CAPABILITY_PIX_KEY_LOOKUP,
            self::CAPABILITY_BANK_RECEIPT];
    }

    /**
     * Canonical form of everything that defines the payment except its key.
     * @return array{amountCents: int, destination: array<string, ?string>, description: string, payeeTaxId: ?string, scheduledFor: ?string}
     */
    public function toArray(): array {
        return [
            'amountCents' => $this->amountCents,
            'destination' => $this->destination->toArray(),
            'description' => $this->description,
            'payeeTaxId' => $this->payeeTaxId,
            'scheduledFor' => $this->scheduledFor?->setTimezone(new DateTimeZone('UTC'))->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * SHA-256 of toArray(): a repeat with the same request key must carry the
     * same fingerprint, otherwise it is a different payment (idempotency conflict).
     */
    public function fingerprint(): string {
        return hash('sha256', json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
