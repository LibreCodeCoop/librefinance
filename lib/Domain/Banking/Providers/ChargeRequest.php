<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking\Providers;

use InvalidArgumentException;

/**
 * One charge as core asks for it. $chargeId (26-35 alphanumerics) is chosen by
 * core and is the bank-side identity of a Pix charge (txid); $reference (1-18
 * alphanumerics) is the short identity a boleto carries (seu número). Both are
 * stable across retries, so the provider can find a charge whose creation
 * answer was lost. $dueOn is a Brasília calendar date: a Pix with a due date is
 * a "cobv", without one an immediate "cob" valid for $expiresInSeconds; a
 * boleto always has one.
 */
final readonly class ChargeRequest {
    public const PIX = 'pix';
    public const BOLETO = 'boleto';
    public const METHODS = [self::PIX, self::BOLETO];
    public const CHARGE_ID_PATTERN = '/^[A-Za-z0-9]{26,35}$/D';
    public const REFERENCE_PATTERN = '/^[A-Za-z0-9]{1,18}$/D';

    public function __construct(
        public string $method,
        public string $chargeId,
        public string $reference,
        public int $amountCents,
        public ?string $dueOn,
        public int $expiresInSeconds,
        public string $description,
        public ChargePayer $payer,
        public string $issuedOn,
    ) {
        if (!in_array($method, self::METHODS, true) || !preg_match(self::CHARGE_ID_PATTERN, $chargeId)
            || !preg_match(self::REFERENCE_PATTERN, $reference) || $amountCents < 1 || $amountCents > 99999999999
            || ($dueOn !== null && !self::isDate($dueOn)) || !self::isDate($issuedOn)
            || ($method === self::BOLETO && $dueOn === null)
            || $expiresInSeconds < 60 || $expiresInSeconds > 31536000
            || mb_strlen($description) > 140 || preg_match('/[\x00-\x1F\x7F]/u', $description)) {
            throw new InvalidArgumentException('invalid_charge_request');
        }
    }

    private static function isDate(string $value): bool {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $d !== false && $d->format('Y-m-d') === $value;
    }
}
