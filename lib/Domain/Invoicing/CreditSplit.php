<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Invoicing;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\AccrualPlan;

/**
 * Base, tax and withholding of a credit note, in the proportion of its document.
 *
 * Each part is taken from the running total of the credits, so partial credits that add up to the
 * document give back exactly its base, its tax and its withholding, whatever the rounding of each one.
 */
final class CreditSplit {
    /**
     * @param array{subtotal_minor:int,tax_minor:int,withheld_minor:int,total_minor:int} $document
     * @param array{subtotal_minor:int,tax_minor:int,withheld_minor:int,total_minor:int} $credited credits in force
     * @return array{subtotal_minor:int,tax_minor:int,withheld_minor:int,total_minor:int}
     */
    public static function next(array $document, array $credited, int $amountMinor): array {
        if ($document['subtotal_minor'] + $document['tax_minor'] - $document['withheld_minor'] !== $document['total_minor']) {
            throw new DomainException('invoice_totals_mismatch');
        }
        if ($amountMinor < 1) {
            throw new DomainException('invalid_amount');
        }
        $total = $credited['total_minor'] + $amountMinor;
        if ($total > $document['total_minor']) {
            throw new DomainException('credit_exceeds_invoice');
        }
        $part = static fn(string $key): int => max(0, min($document[$key] - $credited[$key],
            AccrualPlan::share($document[$key], $total, $document['total_minor']) - $credited[$key]));
        $tax = $part('tax_minor');
        $withheld = $part('withheld_minor');
        $subtotal = $amountMinor - $tax + $withheld;
        // One cent of rounding may not take more base than the document has left, nor less than nothing.
        $left = $document['subtotal_minor'] - $credited['subtotal_minor'];
        if ($subtotal < 0) {
            $tax += $subtotal;
            $subtotal = 0;
        } elseif ($subtotal > $left) {
            $tax += $subtotal - $left;
            $subtotal = $left;
        }
        if ($tax < 0 || $tax > $document['tax_minor'] - $credited['tax_minor']) {
            throw new DomainException('credit_too_small');
        }
        return ['subtotal_minor' => $subtotal, 'tax_minor' => $tax, 'withheld_minor' => $withheld,
            'total_minor' => $amountMinor];
    }
}
