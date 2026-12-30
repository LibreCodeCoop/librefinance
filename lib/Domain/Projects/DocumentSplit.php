<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Projects;

use OCA\LibreFinance\Domain\Accounting\AccrualPlan;

/** Exact division of an amount in the proportions of a document. */
final class DocumentSplit {
    /**
     * Each part is taken from the running total of the proportions, so the parts always add up to the
     * amount, and the whole document gives back exactly its own parts.
     *
     * @param array<int,int> $parts amount of the document by value, all positive
     * @return array<int,int> the amount by value
     */
    public static function divide(int $amountMinor, array $parts): array {
        ksort($parts);
        $total = array_sum($parts);
        $size = abs($amountMinor);
        $running = 0;
        $given = 0;
        $divided = [];
        foreach ($parts as $value => $part) {
            $running += $part;
            $upTo = AccrualPlan::share($size, $running, $total);
            $divided[$value] = $amountMinor < 0 ? $given - $upTo : $upTo - $given;
            $given = $upTo;
        }
        return $divided;
    }
}
