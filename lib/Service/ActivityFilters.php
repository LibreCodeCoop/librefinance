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
        /** @var list<string> Inverted filters: category, contact or amount */
        public readonly array $exclude = [],
        /** Only money in or out that settles nothing yet */
        public readonly bool $unlinked = false,
        /** @var list<array{fieldId:int,entityKind:string,mode:string,json:?string}> Journal custom field filters */
        public readonly array $fields = [],
    ) {}

    /**
     * Planned items and statement lines carry no journal custom field: they stay only while every
     * custom field filter asks for no value.
     */
    public function allowsRecordsWithoutFields(): bool {
        foreach ($this->fields as $filter) {
            if ($filter['mode'] !== 'none') {
                return false;
            }
        }
        return true;
    }

    public function excludes(string $filter): bool {
        return in_array($filter, $this->exclude, true);
    }

    /** True when the filter keeps only items that carry this category or contact. */
    public function requires(string $filter): bool {
        $set = $filter === 'category' ? $this->categoryIds !== [] : $this->contactId > 0;
        return $set && !$this->excludes($filter);
    }
}
