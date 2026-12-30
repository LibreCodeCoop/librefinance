<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Invoicing;

use DateTimeImmutable;
use DomainException;

/**
 * One payment term: how a total is split and when each part is due, with an optional discount for early payment and
 * optional late charges. Shares, discount and rates are basis points (100 = 1%). Pure integer arithmetic.
 */
final class PaymentTerms {
    public const MAX_INSTALLMENTS = 36;
    private const MAX_DAYS = 3650;
    private const FULL = 10000;

    /**
     * The canonical definition, or invalid_payment_term. Late charges and discount are absent unless given.
     *
     * @param array<string,mixed> $input
     * @return array{installments:list<array{days:int,shareBps:int}>,businessDays:string,discount:?array{withinDays:int,bps:int},late:?array{graceDays:int,fineBps:int,monthlyInterestBps:int}}
     */
    public static function normalize(array $input): array {
        $rows = $input['installments'] ?? null;
        $businessDays = $input['businessDays'] ?? 'next';
        if (array_diff(array_keys($input), ['installments', 'businessDays', 'discount', 'late']) !== [] || !is_array($rows) || !array_is_list($rows)
            || $rows === [] || count($rows) > self::MAX_INSTALLMENTS || !in_array($businessDays, ['next', 'none'], true)) {
            throw new DomainException('invalid_payment_term');
        }
        $installments = [];
        $previous = -1;
        foreach ($rows as $row) {
            $row = self::integers($row, ['days' => [$previous + 1, self::MAX_DAYS], 'shareBps' => [1, self::FULL]]);
            $previous = $row['days'];
            $installments[] = $row;
        }
        if (array_sum(array_column($installments, 'shareBps')) !== self::FULL) {
            throw new DomainException('invalid_payment_term_shares');
        }
        $discount = $input['discount'] ?? null;
        $late = $input['late'] ?? null;
        $discount = $discount === null ? null : self::integers($discount, ['withinDays' => [0, self::MAX_DAYS], 'bps' => [1, self::FULL - 1]]);
        $late = $late === null ? null
            : self::integers($late, ['graceDays' => [0, 365], 'fineBps' => [0, self::FULL], 'monthlyInterestBps' => [0, self::FULL]]);
        if ($late !== null && $late['fineBps'] + $late['monthlyInterestBps'] === 0) {
            throw new DomainException('invalid_payment_term');
        }
        return ['installments' => $installments, 'businessDays' => $businessDays, 'discount' => $discount, 'late' => $late];
    }

    /**
     * Amounts and due dates. Each part is a difference of rounded-down running shares, so the parts always add up to
     * the total and the last one carries the remainder. A part due on the issue date is never moved.
     *
     * @param array{installments:list<array{days:int,shareBps:int}>,businessDays:string} $term
     * @param array<string,mixed> $holidays dates (YYYY-MM-DD) as keys
     * @return list<array{position:int,dueOn:string,amountMinor:int}>
     */
    public static function schedule(array $term, string $issueOn, int $totalMinor, array $holidays): array {
        if ($totalMinor < 0 || $totalMinor > TaxCalculator::MAX_MINOR) {
            throw new DomainException('invalid_amount');
        }
        $out = [];
        $share = 0;
        $before = 0;
        foreach ($term['installments'] as $index => $part) {
            $share += $part['shareBps'];
            $through = intdiv($totalMinor * $share, self::FULL);
            $due = self::plusDays($issueOn, $part['days']);
            $out[] = ['position' => $index + 1, 'dueOn' => $part['days'] === 0 || $term['businessDays'] === 'none' ? $due : self::businessDay($due, $holidays),
                'amountMinor' => $through - $before];
            $before = $through;
        }
        return $out;
    }

    /**
     * What a full payment by the deadline saves, rounded down. The deadline is a calendar day and is never moved.
     *
     * @param array{discount:?array{withinDays:int,bps:int}} $term
     * @return ?array{until:string,discountMinor:int}
     */
    public static function discount(array $term, string $issueOn, int $totalMinor): ?array {
        return $term['discount'] === null ? null : ['until' => self::plusDays($issueOn, $term['discount']['withinDays']),
            'discountMinor' => intdiv($totalMinor * $term['discount']['bps'], self::FULL)];
    }

    /** The day itself, or the next one that is not a Saturday, a Sunday or a registered holiday. @param array<string,mixed> $holidays */
    public static function businessDay(string $date, array $holidays): string {
        for ($i = 0; $i < 60; $i++) {
            if ((int)(new DateTimeImmutable($date))->format('N') < 6 && !isset($holidays[$date])) {
                return $date;
            }
            $date = self::plusDays($date, 1);
        }
        throw new DomainException('invalid_holidays');
    }

    private static function plusDays(string $date, int $days): string {
        return (new DateTimeImmutable($date))->modify('+' . $days . ' days')->format('Y-m-d');
    }

    /** @param array<string,array{int,int}> $limits @return array<string,int> */
    private static function integers(mixed $input, array $limits): array {
        if (!is_array($input) || array_diff(array_keys($input), array_keys($limits)) !== []) {
            throw new DomainException('invalid_payment_term');
        }
        $out = [];
        foreach ($limits as $name => [$min, $max]) {
            $value = $input[$name] ?? null;
            if (!is_int($value) || $value < $min || $value > $max) {
                throw new DomainException('invalid_payment_term');
            }
            $out[$name] = $value;
        }
        return $out;
    }
}
