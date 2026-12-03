<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Currency;

use DomainException;

/**
 * Pure validation of a bounded multi-leg journal candidate (docs/SCHEMA.md,
 * currency contract). It performs no I/O, authorization, quote lookup,
 * posting, rounding policy or currency activation: callers must still verify
 * account ownership, permissions and quote existence in the authoritative
 * write boundary.
 *
 * Each leg is an array with exactly these keys:
 *  - accountId (int >= 1), spaceId (int), accountCurrency, accountScale,
 *    functionalMinor (non-zero int), kind
 *  - kind 'conversion': original movement converted exactly. Optional
 *    originalCurrency/originalScale/originalMinor (defaults only when the
 *    account is in the functional unit: identity, no quote) and quote
 *    (required for a foreign unit; forbidden for identity).
 *  - kind 'allocation': documented carrying allocation of an original
 *    movement; requires originalCurrency/Scale/Minor with the sign of the
 *    functional amount and a non-empty evidence reference. The functional
 *    amount is NOT required to equal a conversion of the original. A quote,
 *    if supplied, must still be coherent in pair, scope and date.
 *  - kind 'functional_only': no original amount; requires reason and evidence.
 *
 * @psalm-type Leg = array<string,mixed>
 */
final class JournalPostingValidation {
    public const MAX_MINOR = 9000000000000;
    public const MAX_LEGS = 100;

    private const KEYS = [
        'accountId', 'spaceId', 'accountCurrency', 'accountScale', 'functionalMinor', 'kind',
        'originalCurrency', 'originalScale', 'originalMinor', 'quote', 'reason', 'evidence',
    ];
    private const REQUIRED = ['accountId', 'spaceId', 'accountCurrency', 'accountScale', 'functionalMinor', 'kind'];

    /**
     * @param list<array<string,mixed>> $legs
     * @return array{functionalCurrency:string,functionalScale:int,accountingDate:string,legCount:int,functionalSum:int}
     * @throws DomainException with a stable machine-readable code
     */
    public static function validate(int $spaceId, string $functionalCurrency, string $accountingDate, array $legs): array {
        if ($spaceId < 1) {
            throw new DomainException('invalid_workspace');
        }
        $functionalScale = CurrencyMetadata::precision($functionalCurrency);
        if (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $accountingDate, $date) !== 1
            || !checkdate((int)$date[2], (int)$date[3], (int)$date[1])) {
            throw new DomainException('invalid_date');
        }
        if (!array_is_list($legs) || count($legs) < 2 || count($legs) > self::MAX_LEGS) {
            throw new DomainException('invalid_journal_legs');
        }

        $sum = 0;
        foreach ($legs as $leg) {
            if (!is_array($leg)) {
                throw new DomainException('invalid_journal_leg');
            }
            $sum += self::validateLeg($leg, $spaceId, $functionalCurrency, $functionalScale, $accountingDate);
        }
        if ($sum !== 0) {
            throw new DomainException('unbalanced_journal');
        }
        return [
            'functionalCurrency' => $functionalCurrency,
            'functionalScale' => $functionalScale,
            'accountingDate' => $accountingDate,
            'legCount' => count($legs),
            'functionalSum' => $sum,
        ];
    }

    /** @param array<string,mixed> $leg */
    private static function validateLeg(array $leg, int $spaceId, string $fCurrency, int $fScale, string $date): int {
        if (array_diff(array_keys($leg), self::KEYS) !== [] || array_diff(self::REQUIRED, array_keys($leg)) !== []) {
            throw new DomainException('invalid_journal_leg');
        }
        $accountId = $leg['accountId'];
        $functional = $leg['functionalMinor'];
        if (!is_int($accountId) || $accountId < 1 || !is_int($leg['spaceId'])) {
            throw new DomainException('invalid_account');
        }
        if ($leg['spaceId'] !== $spaceId) {
            throw new DomainException('foreign_workspace_account');
        }
        if (!is_int($functional) || $functional < -self::MAX_MINOR || $functional > self::MAX_MINOR) {
            throw new DomainException('currency_amount_overflow');
        }
        if ($functional === 0) {
            // Zero-functional original legs are an unresolved policy: fail closed.
            throw new DomainException('zero_amount_leg');
        }
        $accountCurrency = $leg['accountCurrency'];
        if (!is_string($accountCurrency) || !is_int($leg['accountScale'])
            || CurrencyMetadata::precision($accountCurrency) !== $leg['accountScale']) {
            throw new DomainException('invalid_currency_scale');
        }
        $kind = $leg['kind'];
        if ($kind === 'functional_only') {
            foreach (['originalCurrency', 'originalScale', 'originalMinor', 'quote'] as $key) {
                if (array_key_exists($key, $leg) && $leg[$key] !== null) {
                    throw new DomainException('unexpected_original_amount');
                }
            }
            self::text($leg, 'reason');
            self::text($leg, 'evidence');
            return $functional;
        }
        if ($kind !== 'conversion' && $kind !== 'allocation') {
            throw new DomainException('unsupported_leg_kind');
        }
        // Text that cannot be persisted for this kind must not be silently discarded.
        if (($leg['reason'] ?? null) !== null || ($kind === 'conversion' && ($leg['evidence'] ?? null) !== null)) {
            throw new DomainException('unexpected_leg_text');
        }

        $quote = $leg['quote'] ?? null;
        if ($quote !== null && !$quote instanceof RateQuote) {
            throw new DomainException('invalid_rate_quote');
        }
        $identityDefault = $kind === 'conversion' && $accountCurrency === $fCurrency
            && !isset($leg['originalCurrency']) && !isset($leg['originalScale']) && !isset($leg['originalMinor']);
        if ($identityDefault) {
            $oCurrency = $accountCurrency;
            $oScale = $fScale;
            $original = $functional;
        } else {
            $oCurrency = $leg['originalCurrency'] ?? null;
            $oScale = $leg['originalScale'] ?? null;
            $original = $leg['originalMinor'] ?? null;
            if (!is_string($oCurrency) || !is_int($oScale) || !is_int($original)) {
                throw new DomainException('missing_original_amount');
            }
            if (CurrencyMetadata::precision($oCurrency) !== $oScale) {
                throw new DomainException('invalid_currency_scale');
            }
            if ($original < -self::MAX_MINOR || $original > self::MAX_MINOR) {
                throw new DomainException('currency_amount_overflow');
            }
            if ($original === 0) {
                throw new DomainException('zero_amount_leg');
            }
        }
        if ($oCurrency !== $accountCurrency) {
            throw new DomainException('account_currency_mismatch');
        }

        if ($kind === 'allocation') {
            self::text($leg, 'evidence');
            if (($original < 0) !== ($functional < 0)) {
                throw new DomainException('allocation_sign_mismatch');
            }
        }

        if ($oCurrency === $fCurrency) {
            if ($quote !== null) {
                throw new DomainException('unexpected_rate_quote');
            }
            if ($oScale !== $fScale || $original !== $functional) {
                throw new DomainException('identity_amount_mismatch');
            }
            return $functional;
        }

        if ($quote === null) {
            if ($kind === 'allocation') {
                // A carrying allocation need not perform a new conversion.
                return $functional;
            }
            throw new DomainException('missing_rate_quote');
        }
        if ($quote->spaceId !== $spaceId) {
            throw new DomainException('foreign_workspace_quote');
        }
        if ($quote->sourceCurrency !== $oCurrency || $quote->targetCurrency !== $fCurrency
            || $quote->sourcePrecision !== $oScale || $quote->targetPrecision !== $fScale) {
            throw new DomainException('rate_pair_mismatch');
        }
        if (strcmp($quote->effectiveOn, $date) > 0) {
            throw new DomainException('future_rate_quote');
        }
        // Only an explicit conversion is tied to the quote's arithmetic; a
        // documented carrying allocation intentionally is not.
        if ($kind === 'conversion' && $quote->convert($original) !== $functional) {
            throw new DomainException('conversion_amount_mismatch');
        }
        return $functional;
    }

    /** @param array<string,mixed> $leg */
    private static function text(array $leg, string $key): void {
        $value = $leg[$key] ?? null;
        if (!is_string($value) || $value === '' || strlen($value) > 255 || trim($value) !== $value) {
            throw new DomainException('missing_' . $key);
        }
    }
}
