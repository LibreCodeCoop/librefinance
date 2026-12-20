<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking\Providers;

use InvalidArgumentException;

/**
 * A charge as the bank reports it. $providerRef is the bank's own identity when it
 * differs from the request ids (boleto nosso número). For a paid charge,
 * $paidCents and $paidAt are what the bank credited and when, and $paymentRef the
 * payment's identity (Pix end-to-end id) when the bank gives one.
 */
final readonly class ProviderCharge {
    public const OPEN = 'open';
    public const PAID = 'paid';
    public const CANCELLED = 'cancelled';
    public const EXPIRED = 'expired';
    public const STATUSES = [self::OPEN, self::PAID, self::CANCELLED, self::EXPIRED];

    public function __construct(
        public string $status,
        public int $amountCents,
        public ?string $providerRef = null,
        public ?string $pixCopyPaste = null,
        public ?string $boletoLine = null,
        public ?string $barcode = null,
        public ?int $paidCents = null,
        public ?int $paidAt = null,
        public ?string $paymentRef = null,
    ) {
        if (!in_array($status, self::STATUSES, true) || $amountCents < 1
            || ($providerRef !== null && !preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $providerRef))
            || ($pixCopyPaste !== null && (strlen($pixCopyPaste) > 512 || !preg_match('/^[\x20-\x7E]+$/D', $pixCopyPaste)))
            || ($boletoLine !== null && !preg_match('/^[0-9]{47,48}$/D', $boletoLine))
            || ($barcode !== null && !preg_match('/^[0-9]{44}$/D', $barcode))
            || ($status === self::PAID && ($paidCents === null || $paidCents < 1 || $paidAt === null || $paidAt < 1))
            || ($paymentRef !== null && !preg_match('/^[A-Za-z0-9]{1,64}$/D', $paymentRef))) {
            throw new InvalidArgumentException('invalid_provider_charge');
        }
    }
}
