<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Purchasing;

/**
 * The lines of the draft bill of a supplier invoice. They always add up to the total of the invoice.
 *
 * Bills have whole units and prices in cents. When an item does not fit, it becomes one unit with its net value,
 * and the description keeps the quantity. Freight, taxes on top and other amounts come in one line.
 */
final class SupplierInvoiceLines {
    private const MAX_QUANTITY = 1000000;

    /**
     * @param list<array{code:string,description:string,unit:string,quantity:string,netMinor:int}> $items
     * @return list<array{description:string,quantity:int,unitPriceMinor:int}>
     */
    public static function of(array $items, int $totalMinor, string $whole, string $other, int $maxLines): array {
        $rest = $totalMinor - array_sum(array_column($items, 'netMinor'));
        // A discount on the whole invoice has no item to go to; neither do more items than a bill holds.
        if ($items === [] || $rest < 0 || count($items) >= $maxLines || min(array_column($items, 'netMinor')) < 0) {
            return [['description' => $whole, 'quantity' => 1, 'unitPriceMinor' => $totalMinor]];
        }
        $lines = [];
        foreach ($items as $item) {
            $units = ctype_digit($item['quantity']) && strlen($item['quantity']) < 8 ? (int)$item['quantity'] : 0;
            $lines[] = $units >= 1 && $units <= self::MAX_QUANTITY && $item['netMinor'] % $units === 0
                ? ['description' => $item['description'], 'quantity' => $units, 'unitPriceMinor' => intdiv($item['netMinor'], $units)]
                : ['description' => $item['description'] . ' (' . $item['quantity'] . ' ' . $item['unit'] . ')', 'quantity' => 1, 'unitPriceMinor' => $item['netMinor']];
        }
        if ($rest > 0) {
            $lines[] = ['description' => $other, 'quantity' => 1, 'unitPriceMinor' => $rest];
        }
        return $lines;
    }
}
