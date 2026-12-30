<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Assets;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\AccrualPlan;

/**
 * Straight-line depreciation in whole months, in integer minor units.
 *
 * The month an asset enters service counts as a whole month. Each amount is the difference of two rounded
 * running totals, so the months differ by at most one unit and add up exactly to the depreciable amount.
 */
final class DepreciationPlan {
    /**
     * @param int $depreciableMinor cost minus residual value and what was depreciated before
     * @param int $months months still to depreciate
     * @param int $number 1 for the first of these months
     */
    public static function amount(int $depreciableMinor, int $months, int $number): int {
        if ($depreciableMinor < 0 || $months < 0 || ($months === 0 && $depreciableMinor > 0)) {
            throw new DomainException('invalid_depreciation');
        }
        if ($number < 1 || $number > $months) {
            return 0;
        }
        return AccrualPlan::share($depreciableMinor, $number, $months) - AccrualPlan::share($depreciableMinor, $number - 1, $months);
    }

    /** The month (Y-m) that comes $count months after the one of a date or month. */
    public static function month(string $from, int $count = 0): string {
        $months = (int)substr($from, 0, 4) * 12 + (int)substr($from, 5, 2) - 1 + $count;
        return sprintf('%04d-%02d', intdiv($months, 12), $months % 12 + 1);
    }

    /** Whole months from one month to another; negative when it comes before. */
    public static function between(string $from, string $to): int {
        return ((int)substr($to, 0, 4) - (int)substr($from, 0, 4)) * 12 + (int)substr($to, 5, 2) - (int)substr($from, 5, 2);
    }

    /** The day a month is posted: its last one. */
    public static function lastDay(string $month): string {
        return (new \DateTimeImmutable($month . '-01'))->format('Y-m-t');
    }
}
