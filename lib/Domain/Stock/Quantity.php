<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Stock;

use DomainException;

/** Exact quantities: an integer number of thousandths inside, plain decimal text outside. Never a float. */
final class Quantity {
    /** Decimal places a product can accept, from whole units to grams of a kilogram. */
    public const MAX_DECIMALS = 3;
    private const SCALE = 1000;
    private const MAX_WHOLE_DIGITS = 9;

    /** "1.5" => 1500. The sign is only accepted when the caller asks for it. */
    public static function parse(string $text, int $decimals, bool $signed = false): int {
        if (!preg_match('/^(-?)(0|[1-9]\d{0,' . (self::MAX_WHOLE_DIGITS - 1) . '})(?:\.(\d{1,' . self::MAX_DECIMALS . '}))?$/D', $text, $m)
            || ($m[1] === '-' && !$signed)) {
            throw new DomainException('invalid_stock_quantity');
        }
        $quantity = (int)$m[2] * self::SCALE + (int)str_pad($m[3] ?? '', self::MAX_DECIMALS, '0');
        if (!self::fits($quantity, $decimals)) {
            throw new DomainException('stock_quantity_too_precise');
        }
        return $m[1] === '-' ? -$quantity : $quantity;
    }

    /** 1500 => "1.5" */
    public static function format(int $quantity): string {
        $digits = str_pad((string)abs($quantity), self::MAX_DECIMALS + 1, '0', STR_PAD_LEFT);
        $fraction = rtrim(substr($digits, -self::MAX_DECIMALS), '0');
        return ($quantity < 0 ? '-' : '') . substr($digits, 0, -self::MAX_DECIMALS) . ($fraction === '' ? '' : '.' . $fraction);
    }

    public static function fits(int $quantity, int $decimals): bool {
        return $quantity % (10 ** (self::MAX_DECIMALS - $decimals)) === 0;
    }
}
