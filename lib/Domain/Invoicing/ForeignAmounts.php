<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Invoicing;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\AccrualPlan;
use OCA\LibreFinance\Domain\Currency\ExactConversion;

/**
 * The arithmetic of an invoice in another currency, in minor units.
 *
 * The total is converted once and rounded once, half away from zero. Each line receives the difference between
 * two running totals, so the lines add up exactly to the converted total.
 */
final class ForeignAmounts {
    public const MAX_MINOR = 9000000000000;

    /**
     * @param list<array{description:string,quantity:int,unitPriceMinor:int}> $lines in the currency of the invoice
     * @return array{totalMinor:int,bookMinor:int,lines:list<array{description:string,quantity:int,unitPriceMinor:int,totalMinor:int,bookMinor:int}>}
     *         totalMinor in the currency of the invoice, bookMinor in the currency of the workspace
     */
    public static function convert(array $lines, int $sourcePrecision, int $targetPrecision, string $rate): array {
        $total = 0;
        $book = 0;
        $result = [];
        foreach ($lines as $line) {
            [$quantity, $price] = [$line['quantity'], $line['unitPriceMinor']];
            if ($quantity < 1 || $price < 0 || $price > self::MAX_MINOR || ($price > 0 && $quantity > intdiv(self::MAX_MINOR, $price))) {
                throw new DomainException('invalid_invoice_lines');
            }
            $total += $quantity * $price;
            if ($total > self::MAX_MINOR) {
                throw new DomainException('invalid_invoice_total');
            }
            $running = ExactConversion::convert($total, $sourcePrecision, $targetPrecision, $rate);
            $result[] = $line + ['totalMinor' => $quantity * $price, 'bookMinor' => $running - $book];
            $book = $running;
        }
        if ($total < 1 || $book < 1) {
            throw new DomainException('invalid_invoice_total');
        }
        return ['totalMinor' => $total, 'bookMinor' => $book, 'lines' => $result];
    }

    /**
     * What a payment settles of the invoice at the rate of the issue. The share is taken from what is still open,
     * so the last payment always leaves nothing, whatever was paid or reversed before.
     *
     * @return array{settledMinor:int,differenceMinor:int} a positive difference is a gain
     */
    public static function payment(int $openBookMinor, int $openForeignMinor, int $foreignMinor, int $receivedMinor, int $feeMinor): array {
        if ($foreignMinor < 1 || $receivedMinor < 1 || $feeMinor < 0 || $receivedMinor > self::MAX_MINOR || $feeMinor > self::MAX_MINOR) {
            throw new DomainException('invalid_payment');
        }
        if ($foreignMinor > $openForeignMinor) {
            throw new DomainException('invoice_overpayment');
        }
        $settled = AccrualPlan::share($openBookMinor, $foreignMinor, $openForeignMinor);
        if ($settled < 1 || ($settled === $openBookMinor && $foreignMinor < $openForeignMinor)) {
            // Too small to move a cent, or it would leave foreign money without a book value.
            throw new DomainException('invalid_payment');
        }
        return ['settledMinor' => $settled, 'differenceMinor' => $receivedMinor + $feeMinor - $settled];
    }
}
