<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Currency;

use DomainException;

/**
 * Versioned, deliberately bounded currency metadata for rate snapshots.
 * Adding a currency or changing its scale requires a reviewed contract;
 * existing snapshots retain their stored precision. This does not activate
 * foreign-currency ledgers or pretend to be the complete ISO currency list.
 */
final class CurrencyMetadata {
    public const VERSION = 1;

    private const PRECISIONS = [
        'AUD' => 2, 'BRL' => 2, 'CAD' => 2, 'CHF' => 2,
        'CLP' => 0, 'CNY' => 2, 'EUR' => 2, 'GBP' => 2,
        'JPY' => 0, 'KWD' => 3, 'USD' => 2,
    ];

    /**
     * Currencies for which the whole single-currency workflow (accounts,
     * posting, reports, forms) is qualified for a NEW independent book.
     * Deliberately narrower than PRECISIONS (rate snapshots) and covering
     * scales 0, 2 and 3. Mixed-currency transactions are not implied.
     */
    private const CREATABLE = ['BRL', 'JPY', 'KWD'];

    /** @return array<string,int> */
    public static function supported(): array {
        return self::PRECISIONS;
    }

    /** @return array<string,int> Currency code => precision, server-qualified for new books. */
    public static function creatable(): array {
        $result = [];
        foreach (self::CREATABLE as $code) {
            $result[$code] = self::PRECISIONS[$code];
        }
        return $result;
    }

    public static function isCreatable(string $currency): bool {
        return in_array($currency, self::CREATABLE, true);
    }

    /** @return list<array{code:string,precision:int}> */
    public static function creatableList(): array {
        $list = [];
        foreach (self::creatable() as $code => $precision) {
            $list[] = ['code' => $code, 'precision' => $precision];
        }
        return $list;
    }

    /**
     * Describe the current registry's interpretation without changing the stored
     * code. Unrecognized historical values stay readable, but have no known scale.
     * This is not a persisted precision snapshot or a grant to post in that unit.
     *
     * @return array{currency:string,currencyPrecision:?int,currencyMetadataVersion:int}
     */
    public static function readMetadata(string $currency): array {
        return [
            'currency' => $currency,
            'currencyPrecision' => self::PRECISIONS[$currency] ?? null,
            'currencyMetadataVersion' => self::VERSION,
        ];
    }

    /**
     * Pure classification of one observed (currency, declared scale) pair against
     * this registry. Several scales or currencies within one record or resource
     * ("inconsistent") need more than one observation and are decided by the caller.
     * Read-only: never converts, revalues or grants a posting capability.
     *
     * @return 'supported_creatable'|'supported_rate_only'|'unsupported_currency'|'scale_mismatch'|'unresolved'
     */
    public static function classify(mixed $currency, mixed $scale): string {
        if (!is_string($currency) || preg_match('/^[A-Z]{3}$/D', $currency) !== 1
            || !is_int($scale) || $scale < 0 || $scale > 8) {
            return 'unresolved';
        }
        $registry = self::PRECISIONS[$currency] ?? null;
        if ($registry === null) {
            return 'unsupported_currency';
        }
        if ($registry !== $scale) {
            return 'scale_mismatch';
        }
        return self::isCreatable($currency) ? 'supported_creatable' : 'supported_rate_only';
    }

    public static function precision(string $currency): int {
        return self::PRECISIONS[$currency] ?? throw new DomainException('unsupported_currency');
    }
}
