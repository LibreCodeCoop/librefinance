<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

/** Optional activity filters beyond direction, state, account, text and period. */
final class ActivityFilters {
    /** @param list<int> $categoryIds */
    public function __construct(
        public readonly array $categoryIds = [],
        public readonly int $contactId = 0,
        public readonly int $amountMin = 0,
        public readonly int $amountMax = 0,
    ) {}
}
