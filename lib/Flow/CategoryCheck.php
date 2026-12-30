<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Flow;

use OCA\LibreFinance\PublicAPI\Events\FinancialEvent;

/** The category of the invoice or bill, by its number. */
final class CategoryCheck extends FinancialCheck {
    protected function field(FinancialEvent $event): string {
        return (string)$event->categoryId;
    }

    protected function accepts(string $value): bool {
        return ctype_digit($value);
    }
}
