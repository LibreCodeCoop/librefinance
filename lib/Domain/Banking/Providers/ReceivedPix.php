<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Domain\Banking\Providers;

use InvalidArgumentException;

/** A Pix received by the connection's account, as the bank reports it. Amounts in cents. */
final readonly class ReceivedPix {
    /** BACEN end-to-end id: E or D, 8-digit ISPB, yyyyMMddHHmm, 11 alphanumerics. */
    public const END_TO_END_PATTERN = '/^[ED][0-9]{20}[A-Za-z0-9]{11}$/D';

    /** @param list<PixRefund> $refunds */
    public function __construct(
        public string $endToEndId,
        public int $amountCents,
        public int $receivedAt,
        public ?string $txid = null,
        public ?string $payerName = null,
        public array $refunds = [],
    ) {
        if (!preg_match(self::END_TO_END_PATTERN, $endToEndId) || $amountCents < 1 || $receivedAt < 1
            || ($txid !== null && !preg_match('/^[A-Za-z0-9]{1,35}$/D', $txid))
            || ($payerName !== null && mb_strlen($payerName) > 200)) {
            throw new InvalidArgumentException('invalid_received_pix');
        }
        foreach ($refunds as $refund) {
            if (!$refund instanceof PixRefund) {
                throw new InvalidArgumentException('invalid_received_pix');
            }
        }
    }

    /** Amount still refundable: the bank counts every refund that is not failed. */
    public function refundableCents(): int {
        $used = 0;
        foreach ($this->refunds as $refund) {
            if ($refund->status !== PixRefund::FAILED) {
                $used += $refund->amountCents;
            }
        }
        return max(0, $this->amountCents - $used);
    }
}
