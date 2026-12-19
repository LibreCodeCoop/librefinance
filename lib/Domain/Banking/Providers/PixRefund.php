<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Domain\Banking\Providers;

use InvalidArgumentException;

/** A Pix refund (devolução) as the bank reports it. */
final readonly class PixRefund {
    public const PROCESSING = 'processing';
    public const REFUNDED = 'refunded';
    public const FAILED = 'failed';
    public const ID_PATTERN = '/^[A-Za-z0-9]{1,35}$/D';

    public function __construct(
        public string $refundId,
        public int $amountCents,
        public string $status,
        public ?string $returnId = null,
    ) {
        if (!preg_match(self::ID_PATTERN, $refundId) || $amountCents < 1
            || !in_array($status, [self::PROCESSING, self::REFUNDED, self::FAILED], true)
            || ($returnId !== null && !preg_match('/^[A-Za-z0-9]{1,40}$/D', $returnId))) {
            throw new InvalidArgumentException('invalid_pix_refund');
        }
    }
}
