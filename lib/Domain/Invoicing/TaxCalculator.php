<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinance\Domain\Invoicing;

use DomainException;

/**
 * General arithmetic primitives; not a tax-law or tax-presence engine.
 * Amounts and rates are bounded integers. One explicit tax rule per line.
 */
final class TaxCalculator {
    public const MAX_MINOR=9000000000000;

    /** @param array<string,mixed>|null $rule */
    public static function calculate(int $quantity, int $unitPriceMinor, ?array $rule):array {
        if ($quantity<1 || $quantity>100000 || $unitPriceMinor<0
            || $unitPriceMinor>self::MAX_MINOR
            || $unitPriceMinor>intdiv(self::MAX_MINOR,$quantity)) {
            throw new DomainException('invalid_line_amount');
        }
        $gross=$quantity*$unitPriceMinor;
        $base=$gross;
        $tax=0;
        $withheld=0;
        if ($rule!==null) {
            $rate=(int)$rule['rate_bps'];
            $kind=(string)$rule['kind'];
            $inclusive=(bool)$rule['inclusive'];
            if ($rate<0 || $rate>100000
                || !in_array($kind,['vat','sales','withholding','other'],true)
                || ($kind==='withholding' && $inclusive)) {
                throw new DomainException('invalid_tax_rule');
            }
            if ($kind==='withholding') {
                $withheld=self::divideRound($gross*$rate,10000);
            } elseif ($inclusive) {
                $tax=self::divideRound($gross*$rate,10000+$rate);
                $base=$gross-$tax;
            } else {
                $tax=self::divideRound($gross*$rate,10000);
            }
        }
        $total=$base+$tax-$withheld;
        if ($total<0 || $total>self::MAX_MINOR) {
            throw new DomainException('invalid_invoice_total');
        }
        return ['baseMinor'=>$base,'taxMinor'=>$tax,
            'withheldMinor'=>$withheld,'totalMinor'=>$total];
    }

    public const CONTRACT_VERSION='librefinance.commercial-calculation.v1';
    public const MAX_COMPONENTS=10;

    /**
     * Versioned generic commercial contract (v1). Not a fiscal qualification:
     * it never infers statutory rates and issues no official document.
     *
     * Semantics (all integer minor units, half-up rounding per component):
     *  1. gross = quantity * unit price; the line discount (0..gross) is
     *     subtracted first, giving the discounted net.
     *  2. Components are applied in the given order, each on the same base;
     *     taxes are additive (never compounding). Order only fixes the
     *     reported sequence, so results are order independent.
     *  3. Exclusive taxes: round(net*rate/10000). At most one inclusive tax
     *     component is supported (extracting several would make rounding
     *     allocation ambiguous); inclusive and exclusive taxes cannot mix.
     *  4. Withholding is exclusive-only, computed on the taxable base
     *     (net minus any inclusive tax) and subtracted from the total.
     *  5. total = base + taxes - withheld, must be within 0..MAX_MINOR.
     * Document-level discounts are expressed by the caller as a line
     * discount allocated explicitly; no implicit proration is performed.
     * InvoiceService::create opts into this contract per line via
     * taxRuleIds/discountMinor; lines using only taxRuleId stay on calculate().
     * Open decisions (recorded in docs/FINANCIAL-WORKFLOW.md):
     * document-level discount proration, compounding, rounding allocation.
     * Malformed rule types (non-integer rate, non-string kind) are rejected
     * as invalid_tax_rule rather than truncated.
     * Unresolved legal decisions (country-specific precedence, compounding,
     * rounding at document level) are deliberately rejected, not guessed.
     *
     * @param list<array<string,mixed>> $rules ordered rule snapshots
     * @return array<string,mixed>
     */
    public static function calculateComponents(int $quantity,int $unitPriceMinor,
        int $discountMinor,array $rules):array {
        if ($quantity<1 || $quantity>100000 || $unitPriceMinor<0
            || $unitPriceMinor>self::MAX_MINOR
            || $unitPriceMinor>intdiv(self::MAX_MINOR,$quantity)) {
            throw new DomainException('invalid_line_amount');
        }
        $gross=$quantity*$unitPriceMinor;
        if ($discountMinor<0 || $discountMinor>$gross) {
            throw new DomainException('invalid_discount');
        }
        if (!array_is_list($rules) || count($rules)>self::MAX_COMPONENTS) {
            throw new DomainException('unsupported_tax_combination');
        }
        $net=$gross-$discountMinor;
        $inclusiveCount=0;
        $exclusiveTax=false;
        foreach ($rules as $rule) {
            if (!is_array($rule) || !isset($rule['rate_bps'],$rule['kind'])
                || !array_key_exists('inclusive',$rule)) {
                throw new DomainException('invalid_tax_rule');
            }
            // Reject malformed types instead of silently truncating (e.g. 12.5 -> 12).
            if (!(is_int($rule['rate_bps'])
                    || (is_string($rule['rate_bps']) && preg_match('/^-?\d{1,18}$/',$rule['rate_bps'])===1))
                || !is_string($rule['kind'])) {
                throw new DomainException('invalid_tax_rule');
            }
            $rate=(int)$rule['rate_bps'];
            $kind=$rule['kind'];
            $inclusive=(bool)$rule['inclusive'];
            if ($rate<0 || $rate>100000
                || !in_array($kind,['vat','sales','withholding','other'],true)
                || ($kind==='withholding' && $inclusive)) {
                throw new DomainException('invalid_tax_rule');
            }
            if ($kind!=='withholding') {
                $inclusive?++$inclusiveCount:$exclusiveTax=true;
            }
        }
        if ($inclusiveCount>1 || ($inclusiveCount===1 && $exclusiveTax)) {
            throw new DomainException('unsupported_tax_combination');
        }
        $inclusiveRate=0;
        foreach ($rules as $rule) {
            if ($rule['kind']!=='withholding' && (bool)$rule['inclusive']) {
                $inclusiveRate=(int)$rule['rate_bps'];
            }
        }
        $inclusiveTax=$inclusiveRate>0?self::divideRound($net*$inclusiveRate,10000+$inclusiveRate):0;
        $base=$net-$inclusiveTax;
        $components=[];
        $tax=0;
        $withheld=0;
        foreach ($rules as $position=>$rule) {
            $rate=(int)$rule['rate_bps'];
            $kind=(string)$rule['kind'];
            if ($kind==='withholding') {
                $amount=self::divideRound($base*$rate,10000);
                $withheld+=$amount;
            } elseif ((bool)$rule['inclusive']) {
                $amount=$inclusiveTax;
                $tax+=$amount;
            } else {
                $amount=self::divideRound($base*$rate,10000);
                $tax+=$amount;
            }
            $components[]=['position'=>$position+1,'ruleId'=>isset($rule['id'])?(int)$rule['id']:null,
                'code'=>isset($rule['code'])?(string)$rule['code']:null,'kind'=>$kind,
                'rateBps'=>$rate,'inclusive'=>(bool)$rule['inclusive'],
                'taxableBaseMinor'=>$base,'amountMinor'=>$amount];
        }
        $total=$base+$tax-$withheld;
        if ($total<0 || $total>self::MAX_MINOR) {
            throw new DomainException('invalid_invoice_total');
        }
        return ['contractVersion'=>self::CONTRACT_VERSION,'isFiscalDocument'=>false,
            'grossMinor'=>$gross,'discountMinor'=>$discountMinor,'baseMinor'=>$base,
            'taxMinor'=>$tax,'withheldMinor'=>$withheld,'totalMinor'=>$total,
            'components'=>$components];
    }

    private static function divideRound(int $numerator,int $denominator):int {
        return intdiv($numerator+intdiv($denominator,2),$denominator);
    }
}
