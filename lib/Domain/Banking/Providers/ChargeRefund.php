<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking\Providers;

use InvalidArgumentException;

/**
 * A refund of a paid charge as the provider reports it. $refundId is the id core sent,
 * null for a refund made outside LibreFinance (the provider's own panel); $providerRef is
 * the provider's identity of the refund. At least one of them is present.
 */
final readonly class ChargeRefund {
    public const PROCESSING = 'processing';
    public const REFUNDED = 'refunded';
    public const FAILED = 'failed';

    public function __construct(
        public ?string $refundId,
        public int $amountCents,
        public string $status,
        public ?string $providerRef = null,
    ) {
        if (($refundId === null && $providerRef === null) || $amountCents < 1
            || ($refundId !== null && !preg_match('/^[A-Za-z0-9]{1,35}$/D', $refundId))
            || ($providerRef !== null && !preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $providerRef))
            || !in_array($status, [self::PROCESSING, self::REFUNDED, self::FAILED], true)) {
            throw new InvalidArgumentException('invalid_charge_refund');
        }
    }

    /** Whether this is the refund core recorded with these identities. */
    public function is(string $refundId, ?string $providerRef): bool {
        return $this->refundId === $refundId || ($providerRef !== null && $this->providerRef === $providerRef);
    }
}
