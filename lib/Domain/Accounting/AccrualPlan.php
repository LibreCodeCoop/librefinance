<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Accounting;

use DomainException;

/**
 * Journal legs of the accrual of a sales invoice or bill. Positive is debit, negative is credit.
 *
 * Sale:     receivable (total) + tax the customer withheld = revenue (base) + tax charged
 * Purchase: expense (base + tax, part of the cost) = payable (total) + tax withheld from the supplier
 */
final class AccrualPlan {
    /** What the document adds to its category's account: revenue without tax, or the whole cost. */
    public static function result(array $invoice): int {
        return $invoice['kind'] === 'invoice' ? $invoice['subtotal_minor'] : $invoice['subtotal_minor'] + $invoice['tax_minor'];
    }

    /**
     * @param array{kind:string,subtotal_minor:int,tax_minor:int,withheld_minor:int,total_minor:int} $invoice
     * @param array{receivable:int,payable:int,salesTax:?int,withheldAsset:?int,withheldDebt:?int} $accounts
     * @return list<array{accountId:int,functionalMinor:int,kind:string}>
     */
    public static function legs(array $invoice, int $resultAccountId, array $accounts): array {
        $sale = $invoice['kind'] === 'invoice';
        if ($invoice['subtotal_minor'] + $invoice['tax_minor'] - $invoice['withheld_minor'] !== $invoice['total_minor']) {
            throw new DomainException('invoice_totals_mismatch');
        }
        $sign = $sale ? 1 : -1;
        $parts = [[$accounts[$sale ? 'receivable' : 'payable'], $sign * $invoice['total_minor']],
            [$accounts[$sale ? 'withheldAsset' : 'withheldDebt'], $sign * $invoice['withheld_minor']],
            [$resultAccountId, -$sign * self::result($invoice)]];
        if ($sale) {
            $parts[] = [$accounts['salesTax'], -$invoice['tax_minor']];
        }
        $legs = [];
        foreach ($parts as [$account, $amount]) {
            if ($amount === 0) {
                continue;
            }
            if ($account === null) {
                throw new DomainException('accrual_tax_account_missing');
            }
            $legs[] = self::leg($account, $amount);
        }
        return $legs;
    }

    /** @return array{accountId:int,functionalMinor:int,kind:string} */
    public static function leg(int $accountId, int $amountMinor): array {
        return ['accountId' => $accountId, 'functionalMinor' => $amountMinor, 'kind' => 'conversion'];
    }

    /** round(result * paid / total), half up, without overflowing the product. */
    public static function share(int $resultMinor, int $paidMinor, int $totalMinor): int {
        if ($paidMinor >= $totalMinor) {
            return $resultMinor;
        }
        // The product may exceed 64 bits: halve the payment until it fits, one binary digit at a time.
        $quotient = 0;
        $rest = 0;
        for ($bit = 62; $bit >= 0; --$bit) {
            $quotient *= 2;
            $rest *= 2;
            if ((($paidMinor >> $bit) & 1) === 1) {
                $rest += $resultMinor;
            }
            $quotient += intdiv($rest, $totalMinor);
            $rest %= $totalMinor;
        }
        return $quotient + (2 * $rest >= $totalMinor ? 1 : 0);
    }
}
