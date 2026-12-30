<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Pricing;

use DomainException;

/**
 * The price of an item for a customer, a quantity and a day. Pure.
 *
 * Several lists may give a price. The result is always the same:
 *  1. lists made for chosen customers win over lists for everyone;
 *  2. inside a list, the rule with the highest minimum quantity already reached applies;
 *  3. between lists of the same kind, the lowest price applies, then the oldest list.
 */
final class PriceRules {
    public const MODES = ['price', 'percent', 'fixed'];
    public const BPS = 10000;

    /** The unit price a rule gives over the catalogue price, never below zero. Half a minor unit rounds up. */
    public static function unitPrice(string $mode, int $value, int $catalog): int {
        return match ($mode) {
            'price' => $value,
            'fixed' => max(0, $catalog - $value),
            'percent' => $catalog - self::share($catalog, $value),
            default => throw new DomainException('invalid_price_rule'),
        };
    }

    /**
     * The rule that sets the price, or null when only the catalogue price remains.
     *
     * @param list<array{listId:int,scope:string,minQuantity:int,mode:string,value:int}> $rules rules of the item, from lists valid for the customer and day
     * @return array{rule:?array{listId:int,scope:string,minQuantity:int,mode:string,value:int},unitPriceMinor:int}
     */
    public static function choose(int $catalog, int $quantity, array $rules): array {
        $byList = [];
        foreach ($rules as $rule) {
            $kept = $byList[$rule['listId']] ?? null;
            if ($rule['minQuantity'] <= $quantity && ($kept === null || $rule['minQuantity'] > $kept['minQuantity'])) {
                $byList[$rule['listId']] = $rule;
            }
        }
        $best = null;
        $price = $catalog;
        foreach ($byList as $rule) {
            $candidate = self::unitPrice($rule['mode'], $rule['value'], $catalog);
            if ($best === null || [$rule['scope'] === 'customers' ? 0 : 1, $candidate, $rule['listId']]
                < [$best['scope'] === 'customers' ? 0 : 1, $price, $best['listId']]) {
                $best = $rule;
                $price = $candidate;
            }
        }
        return ['rule' => $best, 'unitPriceMinor' => $price];
    }

    /** Whether a line gives more than the limit away from the price the rules set. A higher price is never a discount. */
    public static function exceeds(int $reference, int $quantity, int $unitPrice, int $discount, int $maxBps): bool {
        $full = $reference * $quantity;
        $asked = $unitPrice * $quantity;
        if (!is_int($full) || !is_int($asked)) {
            throw new DomainException('invalid_invoice_lines');
        }
        return $full - ($asked - $discount) > self::share($full, $maxBps, false);
    }

    private static function share(int $amount, int $bps, bool $half = true): int {
        // In two steps, so that a large amount does not overflow.
        $rest = ($amount % self::BPS) * $bps;
        return intdiv($amount, self::BPS) * $bps + ($half ? intdiv($rest + intdiv(self::BPS, 2), self::BPS) : intdiv($rest, self::BPS));
    }
}
