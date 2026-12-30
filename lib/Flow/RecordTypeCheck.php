<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Flow;

use OCA\LibreFinance\PublicAPI\Events\FinancialEvent;

/** The type of the record. */
final class RecordTypeCheck extends FinancialCheck {
    protected function field(FinancialEvent $event): string {
        return $event->recordType;
    }

    protected function accepts(string $value): bool {
        return in_array($value, ['invoice', 'bill', 'receivable', 'payable', 'import'], true);
    }
}
