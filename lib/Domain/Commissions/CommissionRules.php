<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Commissions;

use DomainException;

/** Which rule a sale follows and the exact amounts it gives. Halves round away from zero. */
final class CommissionRules {
    /** One hundred percent, in hundredths of one percent. */
    public const FULL_RATE = 10_000;

    /**
     * The rule of one invoice item, by the month the invoice was issued. The rule of the person and
     * the product comes first, then the one of the person, of the product and the general one. Of
     * equal rules, the one that started last.
     *
     * @param list<array{id:int,value:string|int|null,product:?string,basis:string,rateBps:int,startsMonth:string,endsMonth:?string}> $rules
     * @return ?array{id:int,value:string|int|null,product:?string,basis:string,rateBps:int,startsMonth:string,endsMonth:?string}
     */
    public static function choose(array $rules, string|int $value, string $product, string $issueOn): ?array {
        $month = substr($issueOn, 0, 7);
        $best = null;
        $bestRank = null;
        foreach ($rules as $rule) {
            if (($rule['value'] !== null && $rule['value'] !== $value)
                || ($rule['product'] !== null && self::name($rule['product']) !== self::name($product))
                || $rule['startsMonth'] > $month || ($rule['endsMonth'] !== null && $rule['endsMonth'] < $month)) {
                continue;
            }
            $rank = [$rule['value'] !== null, $rule['product'] !== null, $rule['startsMonth'], $rule['id']];
            if ($bestRank === null || $rank > $bestRank) {
                [$best, $bestRank] = [$rule, $rank];
            }
        }
        return $best;
    }

    /** The part of an item that a payment covers: base × payment ÷ total, without overflow. */
    public static function share(int $baseMinor, int $paymentMinor, int $totalMinor): int {
        if ($totalMinor < 1 || $totalMinor > intdiv(PHP_INT_MAX, 4) || $paymentMinor < 0 || $baseMinor < 0) {
            throw new DomainException('money_overflow');
        }
        $quotient = 0;
        $rest = 0;
        // Bit by bit, keeping quotient × total + rest = base × (bits read so far).
        foreach (str_split(decbin($paymentMinor)) as $bit) {
            $rest = 2 * $rest + ($bit === '1' ? $baseMinor % $totalMinor : 0);
            $quotient = 2 * $quotient + ($bit === '1' ? intdiv($baseMinor, $totalMinor) : 0) + intdiv($rest, $totalMinor);
            $rest %= $totalMinor;
            if (!is_int($quotient)) {
                throw new DomainException('money_overflow');
            }
        }
        return $quotient + (2 * $rest >= $totalMinor ? 1 : 0);
    }

    public static function commission(int $baseMinor, int $rateBps): int {
        if ($rateBps < 1 || $rateBps > self::FULL_RATE) {
            throw new DomainException('invalid_commission_rate');
        }
        return self::share($baseMinor, $rateBps, self::FULL_RATE);
    }

    /** Names are compared without case or repeated spaces. */
    private static function name(string $name): string {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));
    }
}
