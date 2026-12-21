<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking\Connector;

use RuntimeException;

/**
 * Exact money conversions for bank payloads; never through floats except where a
 * bank sends a JSON number, which is checked to have at most two places.
 * Anything unexpected is bank_api_response_invalid.
 */
final class Money {
    private function __construct() {
    }

    /** BACEN decimal string with exactly two places ("12.34") to cents. */
    public static function centsFromDecimal(mixed $value): int {
        if (!is_string($value) || !preg_match('/^([0-9]{1,13})\.([0-9]{2})$/D', $value, $m)) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        return (int)$m[1] * 100 + (int)$m[2];
    }

    /**
     * Lenient non-negative amount: "12.34", "12.3", "12", or a JSON number with
     * at most two places, to cents.
     */
    public static function centsFromNumber(mixed $value): int {
        if (is_int($value) && $value >= 0) {
            return $value * 100;
        }
        if (is_float($value) && $value >= 0 && abs($value * 100 - round($value * 100)) < 1e-6) {
            return (int)round($value * 100);
        }
        if (is_string($value) && preg_match('/^([0-9]{1,13})(?:\.([0-9]{1,2}))?$/D', $value, $m)) {
            return (int)$m[1] * 100 + (int)str_pad($m[2] ?? '', 2, '0');
        }
        throw new RuntimeException('bank_api_response_invalid');
    }

    /** Integer minor units as sent by APIs that already speak cents (e.g. 10534). */
    public static function centsFromMinor(mixed $value): int {
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[0-9]{1,15}$/D', $value)) {
            return (int)$value;
        }
        throw new RuntimeException('bank_api_response_invalid');
    }

    /** Cents to a two-place decimal string ("12.34"). */
    public static function decimal(int $cents): string {
        if ($cents < 0) {
            throw new \InvalidArgumentException('invalid_money_amount');
        }
        return intdiv($cents, 100) . '.' . str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
