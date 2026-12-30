<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Orders;

use DomainException;

/** Quantities of an order: what may still be delivered or invoiced, and the part of a discount each invoice takes. Pure. */
final class OrderQuantities {
    /**
     * Quantities asked for, by line, checked against what is left.
     *
     * @param array<mixed> $asked list of {lineId, quantity}
     * @param array<int,int> $left what is left, by line id
     * @return array{parts:array<int,int>,exceeds:bool}
     */
    public static function parts(array $asked, array $left): array {
        $parts = [];
        $exceeds = false;
        foreach ($asked as $row) {
            $line = is_array($row) ? ($row['lineId'] ?? null) : null;
            $quantity = is_array($row) ? ($row['quantity'] ?? null) : null;
            if (!is_int($line) || !isset($left[$line]) || isset($parts[$line]) || !is_int($quantity) || $quantity < 0 || $quantity > 1000000) {
                throw new DomainException('invalid_order_quantity');
            }
            $parts[$line] = $quantity;
            $exceeds = $exceeds || $quantity > max(0, $left[$line]);
        }
        $parts = array_filter($parts);
        if ($parts === []) {
            throw new DomainException('invalid_order_quantity');
        }
        return ['parts' => $parts, 'exceeds' => $exceeds];
    }

    /**
     * The discount of a part of a line. The part that completes the ordered quantity takes all that is left, so the parts
     * add up to the discount of the line exactly.
     */
    public static function discount(int $discount, int $ordered, int $invoicedBefore, int $usedBefore, int $quantity): int {
        $left = max(0, $discount - $usedBefore);
        return $invoicedBefore + $quantity >= $ordered ? $left : min($left, intdiv($discount * $quantity, $ordered));
    }

    /**
     * Whether an invoice made from an order now has more than what was taken from it: more units in all, or more of one item.
     *
     * @param array<string,int> $taken quantity by description
     * @param array<string,int> $invoiced quantity by description
     */
    public static function grew(array $taken, array $invoiced): bool {
        foreach ($taken as $description => $quantity) {
            if (($invoiced[$description] ?? 0) > $quantity) {
                return true;
            }
        }
        return array_sum($invoiced) > array_sum($taken);
    }
}
