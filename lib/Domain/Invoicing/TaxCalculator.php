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
    public const HISTORICAL_ADJUSTMENT_VERSION='librefinance.historical-adjustment.v1';
    public const HISTORICAL_WITHHOLDING_VERSION='librefinance.historical-withholding.v1';

    /**
     * Immutable source evidence, not an effective tax rule. The source rate
     * is descriptive; the independently recorded amount is authoritative.
     * Only explicit, non-negative withholding components are supported.
     *
     * @param list<array<string,mixed>> $components
     */
    public static function validateRecordedWithholdings(array $components): void {
        if (!array_is_list($components) || $components===[] || count($components)>self::MAX_COMPONENTS) {
            throw new DomainException('invalid_historical_withholding');
        }
        $seen=[];
        foreach ($components as $component) {
            if (!is_array($component) || count($component)!==5
                || array_diff(array_keys($component),['source_id','tax_id','label','rate_bps','amount_minor'])!==[]
                || !is_string($component['source_id']??null)
                || preg_match('/^[A-Za-z0-9_.:-]{1,80}$/D',$component['source_id'])!==1
                || isset($seen[$component['source_id']])
                || !is_string($component['tax_id']??null)
                || preg_match('/^[A-Za-z0-9_.:-]{1,80}$/D',$component['tax_id'])!==1
                || !is_string($component['label']??null) || trim($component['label'])===''
                || strlen($component['label'])>255 || preg_match('//u',$component['label'])!==1
                || preg_match('/[\x00-\x1F\x7F]/',$component['label'])!==0
                || !is_int($component['rate_bps']??null)
                || $component['rate_bps']<0 || $component['rate_bps']>100000
                || !is_int($component['amount_minor']??null)
                || $component['amount_minor']<0 || $component['amount_minor']>self::MAX_MINOR) {
                throw new DomainException('invalid_historical_withholding');
            }
            $seen[$component['source_id']]=true;
        }
    }

    /** Exact historical withholding; no current rate or rounding is applied. */
    public static function calculateRecordedWithholding(int $quantity,int $unitPriceMinor,int $discountMinor,
        array $components): array {
        self::validateRecordedWithholdings($components);
        $base=self::calculateComponents($quantity,$unitPriceMinor,$discountMinor,[]);
        $withheld=0;
        $reported=[];
        foreach ($components as $component) {
            $withheld+=$component['amount_minor'];
            if ($withheld>$base['baseMinor']) {
                throw new DomainException('invalid_historical_withholding');
            }
            $reported[]=['kind'=>'withholding','code'=>$component['label'],
                'ruleId'=>null,'rateBps'=>$component['rate_bps'],'inclusive'=>false,
                'taxableBaseMinor'=>$base['baseMinor'],'amountMinor'=>$component['amount_minor']];
        }
        return ['contractVersion'=>self::HISTORICAL_WITHHOLDING_VERSION,'isFiscalDocument'=>false,
            'grossMinor'=>$base['grossMinor'],'discountMinor'=>$discountMinor,
            'baseMinor'=>$base['baseMinor'],'taxMinor'=>0,'withheldMinor'=>$withheld,
            'totalMinor'=>$base['baseMinor']-$withheld,'components'=>$reported];
    }

    /**
     * Historical negative line with exact positive unit price and no tax or
     * discount. This is not a newly issued credit note or an allocation.
     * The enclosing imported document must still have positive net total.
     */
    public static function calculateHistoricalAdjustment(int $quantity,int $unitPriceMinor):array {
        if ($quantity>=0 || $quantity < -100000 || $unitPriceMinor<=0
            || $unitPriceMinor>intdiv(self::MAX_MINOR,abs($quantity))) {
            throw new DomainException('invalid_line_amount');
        }
        $gross=$quantity*$unitPriceMinor;
        return ['contractVersion'=>self::HISTORICAL_ADJUSTMENT_VERSION,
            'isFiscalDocument'=>false,'grossMinor'=>$gross,'discountMinor'=>0,
            'baseMinor'=>$gross,'taxMinor'=>0,'withheldMinor'=>0,'totalMinor'=>$gross,
            'components'=>[]];
    }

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

    /**
     * Read-only reconciliation of ONE stored invoice line with its immutable
     * tax snapshot, for reports. It recalculates nothing and invents no rule:
     * it only normalizes the stored discount and tax components (v1 contract or
     * the legacy single rule) and proves they add up to the stored line amounts.
     * Returns null when the evidence is incomplete or inconsistent, so a report
     * omits the value instead of guessing it.
     *
     * @param array<string,mixed> $line quantity, unit_price_minor, tax_snapshot (JSON or array),
     *     base_minor, tax_minor, withheld_minor, total_minor
     * @return array{discountMinor:int,components:list<array{kind:string,code:?string,ruleId:?int,rateBps:int,inclusive:bool,taxableBaseMinor:int,amountMinor:int}>}|null
     */
    public static function reconcileLine(array $line):?array {
        foreach (['quantity','unit_price_minor','base_minor','tax_minor','withheld_minor','total_minor'] as $key) {
            if (!isset($line[$key]) || !(is_int($line[$key]) || (is_string($line[$key])
                    && preg_match('/^-?\d{1,18}$/D',$line[$key])===1))) {
                return null;
            }
        }
        $quantity=(int)$line['quantity'];
        $unit=(int)$line['unit_price_minor'];
        $base=(int)$line['base_minor'];
        $tax=(int)$line['tax_minor'];
        $withheld=(int)$line['withheld_minor'];
        $total=(int)$line['total_minor'];
        if ($quantity<0) {
            $snapshot=$line['tax_snapshot']??null;
            if (is_string($snapshot)) $snapshot=json_decode($snapshot,true);
            try {
                $adjustment=self::calculateHistoricalAdjustment($quantity,$unit);
            } catch (DomainException) {
                return null;
            }
            if (!is_array($snapshot)
                || ($snapshot['contractVersion']??null)!==self::HISTORICAL_ADJUSTMENT_VERSION
                || ($snapshot['isFiscalDocument']??null)!==false
                || ($snapshot['grossMinor']??null)!==$adjustment['grossMinor']
                || ($snapshot['discountMinor']??null)!==0 || ($snapshot['components']??null)!==[]
                || $base!==$adjustment['baseMinor'] || $total!==$adjustment['totalMinor']
                || $tax!==0 || $withheld!==0) {
                return null;
            }
            return ['discountMinor'=>0,'components'=>[]];
        }
        if ($quantity<1 || $quantity>100000 || $unit<0 || $unit>intdiv(self::MAX_MINOR,$quantity)
            || $base<0 || $tax<0 || $withheld<0 || $total!==$base+$tax-$withheld
            || $total<0 || $total>self::MAX_MINOR) {
            return null;
        }
        $gross=$quantity*$unit;
        $snapshot=$line['tax_snapshot']??null;
        if (is_string($snapshot)) {
            $snapshot=json_decode($snapshot,true);
            if (!is_array($snapshot)) {
                return null;
            }
        }
        if ($snapshot===null) {
            return ($base===$gross && $tax===0 && $withheld===0)
                ? ['discountMinor'=>0,'components'=>[]] : null;
        }
        if (!is_array($snapshot)) {
            return null;
        }
        $components=[];
        if (($snapshot['contractVersion']??null)===self::HISTORICAL_WITHHOLDING_VERSION) {
            if (($snapshot['isFiscalDocument']??null)!==false
                || !is_int($snapshot['discountMinor']??null)
                || !is_array($snapshot['recordedWithholdings']??null)) {
                return null;
            }
            try {
                $recorded=self::calculateRecordedWithholding($quantity,$unit,
                    $snapshot['discountMinor'],$snapshot['recordedWithholdings']);
            } catch (DomainException) {
                return null;
            }
            if (($snapshot['grossMinor']??null)!==$recorded['grossMinor']
                || $base!==$recorded['baseMinor'] || $tax!==0
                || $withheld!==$recorded['withheldMinor'] || $total!==$recorded['totalMinor']) {
                return null;
            }
            return ['discountMinor'=>$recorded['discountMinor'],'components'=>$recorded['components']];
        }
        if (($snapshot['contractVersion']??null)===self::CONTRACT_VERSION) {
            $discount=$snapshot['discountMinor']??null;
            if (!is_int($discount) || ($snapshot['grossMinor']??null)!==$gross
                || $discount<0 || $discount>$gross || !is_array($snapshot['components']??null)
                || !array_is_list($snapshot['components'])) {
                return null;
            }
            $taxSum=0;
            $withheldSum=0;
            foreach ($snapshot['components'] as $component) {
                if (!is_array($component) || !is_int($component['amountMinor']??null)
                    || !is_int($component['taxableBaseMinor']??null) || !is_int($component['rateBps']??null)
                    || !is_string($component['kind']??null) || !is_bool($component['inclusive']??null)
                    || !in_array($component['kind'],['vat','sales','withholding','other'],true)
                    || $component['amountMinor']<0 || $component['taxableBaseMinor']!==$base
                    || $component['rateBps']<0 || $component['rateBps']>100000
                    || ($component['kind']==='withholding' && $component['inclusive'])) {
                    return null;
                }
                $component['kind']==='withholding'
                    ? $withheldSum+=$component['amountMinor'] : $taxSum+=$component['amountMinor'];
                $components[]=['kind'=>$component['kind'],
                    'code'=>is_string($component['code']??null)?$component['code']:null,
                    'ruleId'=>is_int($component['ruleId']??null)?$component['ruleId']:null,
                    'rateBps'=>$component['rateBps'],'inclusive'=>$component['inclusive'],
                    'taxableBaseMinor'=>$component['taxableBaseMinor'],'amountMinor'=>$component['amountMinor']];
            }
            if ($taxSum!==$tax || $withheldSum!==$withheld) {
                return null;
            }
            // Discounted net = base plus any inclusive tax extracted from it.
            $inclusiveTax=0;
            $inclusiveCount=0;
            $taxCount=0;
            foreach ($components as $component) {
                if ($component['kind']!=='withholding') {
                    ++$taxCount;
                }
                if ($component['inclusive'] && $component['kind']!=='withholding') {
                    $inclusiveTax+=$component['amountMinor'];
                    ++$inclusiveCount;
                }
            }
            // The writer allows one inclusive tax alone, never several or mixed with exclusive taxes.
            if ($inclusiveCount>1 || ($inclusiveCount===1 && $taxCount!==1)) {
                return null;
            }
            return $base+$inclusiveTax===$gross-$discount
                ? ['discountMinor'=>$discount,'components'=>$components] : null;
        }
        // Legacy single rule (snapshot is the rule row).
        $kind=$snapshot['kind']??null;
        $rate=$snapshot['rate_bps']??null;
        if (!is_string($kind) || !in_array($kind,['vat','sales','withholding','other'],true)
            || !(is_int($rate) || (is_string($rate) && preg_match('/^\d{1,9}$/D',$rate)===1))) {
            return null;
        }
        if ((int)$rate<0 || (int)$rate>100000) {
            return null;
        }
        $inclusive=(bool)($snapshot['inclusive']??false);
        $amount=$kind==='withholding' ? $withheld : $tax;
        if (($kind==='withholding' && $inclusive) || ($kind==='withholding' && $tax!==0) || ($kind!=='withholding' && $withheld!==0)
            || $base!==($inclusive && $kind!=='withholding' ? $gross-$tax : $gross)) {
            return null;
        }
        return ['discountMinor'=>0,'components'=>[['kind'=>$kind,
            'code'=>is_string($snapshot['code']??null)?$snapshot['code']:null,
            'ruleId'=>isset($snapshot['id'])?(int)$snapshot['id']:null,
            'rateBps'=>(int)$rate,'inclusive'=>$inclusive,
            'taxableBaseMinor'=>$base,'amountMinor'=>$amount]]];
    }

    private static function divideRound(int $numerator,int $denominator):int {
        return intdiv($numerator+intdiv($denominator,2),$denominator);
    }
}
