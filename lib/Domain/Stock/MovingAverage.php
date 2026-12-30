<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Stock;

/**
 * The arithmetic of the moving weighted average, in integers only. The average itself is never rounded or kept: what
 * is kept is the total value of the units on hand, and a part of the units takes its share of that total.
 */
final class MovingAverage {
    /**
     * $value x $part / $whole, rounded half up, without a product that could pass 64 bits. The last units
     * ($part equal to $whole) take the whole value, so nothing is left when the stock ends.
     */
    public static function share(int $value, int $part, int $whole): int {
        if ($value < 0 || $part < 0 || $whole < 1 || $whole > intdiv(PHP_INT_MAX, 4)) {
            throw new \InvalidArgumentException('invalid_average');
        }
        // Binary long multiplication: the remainder stays below $whole at every step.
        $quotient = $remainder = 0;
        foreach (str_split(decbin($part)) as $bit) {
            $quotient *= 2;
            $remainder *= 2;
            if ($bit === '1') {
                $quotient += intdiv($value, $whole);
                $remainder += $value % $whole;
            }
            $quotient += intdiv($remainder, $whole);
            $remainder %= $whole;
        }
        return $quotient + ($remainder * 2 >= $whole ? 1 : 0);
    }
}
