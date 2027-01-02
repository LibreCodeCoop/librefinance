<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI\Events;

/** A payment of an invoice, bill, payable or receivable was recorded. No bank was instructed. */
final class PaymentRecordedEvent extends FinancialEvent {
    public static function type(): string {
        return 'payment.recorded';
    }
}
