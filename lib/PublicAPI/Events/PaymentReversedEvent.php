<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI\Events;

/** The payment of an invoice or bill was reversed or unlinked. */
final class PaymentReversedEvent extends FinancialEvent {
    public static function type(): string {
        return 'payment.reversed';
    }
}
