<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Domain\Banking\Providers;

use InvalidArgumentException;

/** The bank's proof of an outbound payment (comprovante), at most 2 MiB. */
final readonly class PaymentReceipt {
    public const MIME_TYPES = ['application/pdf', 'image/png', 'application/json', 'text/plain'];
    public const MAX_BYTES = 2 * 1024 * 1024;

    public function __construct(
        public string $mimeType,
        public string $content,
        public string $bankReference,
    ) {
        if (!in_array($mimeType, self::MIME_TYPES, true)
            || $content === '' || strlen($content) > self::MAX_BYTES
            || !preg_match(OutboundPaymentResult::BANK_REFERENCE_PATTERN, $bankReference)) {
            throw new InvalidArgumentException('invalid_payment_receipt');
        }
    }
}
