<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking\Providers;

use InvalidArgumentException;

/**
 * Everything that took money back from a paid charge, as the provider reports it: every
 * refund, and the payer's dispute (chargeback, Pix MED) when there is one.
 */
final readonly class ChargeReversals {
    public const DISPUTE_OPEN = 'open';
    public const DISPUTE_WON = 'won';
    public const DISPUTE_LOST = 'lost';

    /** @param list<ChargeRefund> $refunds */
    public function __construct(
        public array $refunds = [],
        public ?string $dispute = null,
        public ?int $disputedCents = null,
    ) {
        foreach ($refunds as $refund) {
            if (!$refund instanceof ChargeRefund) {
                throw new InvalidArgumentException('invalid_charge_reversals');
            }
        }
        if (($dispute === null) !== ($disputedCents === null) || ($disputedCents !== null && $disputedCents < 1)
            || ($dispute !== null && !in_array($dispute, [self::DISPUTE_OPEN, self::DISPUTE_WON, self::DISPUTE_LOST], true))) {
            throw new InvalidArgumentException('invalid_charge_reversals');
        }
    }

    /** Money already returned to the payer by refunds. */
    public function refundedCents(): int {
        return $this->sum([ChargeRefund::REFUNDED]);
    }

    /** Money returned or on its way back: it can no longer be refunded. */
    public function committedCents(): int {
        return $this->sum([ChargeRefund::REFUNDED, ChargeRefund::PROCESSING]);
    }

    public function find(string $refundId, ?string $providerRef): ?ChargeRefund {
        foreach ($this->refunds as $refund) {
            if ($refund->is($refundId, $providerRef)) {
                return $refund;
            }
        }
        return null;
    }

    /** @param list<string> $statuses */
    private function sum(array $statuses): int {
        $total = 0;
        foreach ($this->refunds as $refund) {
            $total += in_array($refund->status, $statuses, true) ? $refund->amountCents : 0;
        }
        return $total;
    }
}
