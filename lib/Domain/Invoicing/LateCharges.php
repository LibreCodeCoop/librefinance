<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Invoicing;

use DateTimeImmutable;

/**
 * Late fee and simple interest accrued up to one day. Payments fill the installments in order. An installment paid by the
 * end of its grace period owes nothing. After it, the fine is a share of what was open when the grace ended, and interest
 * runs per calendar day since the due date, on what stayed open, at 1/30 of the monthly rate. Pure integer arithmetic.
 */
final class LateCharges {
    private const MONTH = 300000;

    /**
     * @param list<array{position:int,dueOn:string,amountMinor:int}> $installments
     * @param list<array{on:string,amountMinor:int}> $payments
     * @param array{graceDays:int,fineBps:int,monthlyInterestBps:int} $late
     * @return array{fineMinor:int,interestMinor:int,installments:list<array{position:int,daysLate:int,overdueMinor:int,fineMinor:int,interestMinor:int}>}
     */
    public static function accrued(array $installments, array $payments, array $late, string $on): array {
        $payments = array_values(array_filter($payments, static fn(array $p): bool => $p['on'] <= $on));
        usort($payments, static fn(array $a, array $b): int => $a['on'] <=> $b['on']);
        $rows = [];
        foreach ($installments as $installment) {
            // Its own part of each payment, oldest first.
            $open = $installment['amountMinor'];
            $paid = [];
            foreach ($payments as &$payment) {
                $part = min($open, $payment['amountMinor']);
                if ($part > 0) {
                    $open -= $part;
                    $payment['amountMinor'] -= $part;
                    $paid[] = [self::days($installment['dueOn'], $payment['on']), $part];
                }
            }
            unset($payment);
            $days = self::days($installment['dueOn'], $on);
            if ($days <= $late['graceDays']) {
                continue;
            }
            $lateParts = array_values(array_filter($paid, static fn(array $p): bool => $p[0] > $late['graceDays']));
            $overdue = $open + array_sum(array_column($lateParts, 1));
            if ($overdue === 0) {
                continue;
            }
            $interest = self::share([...array_map(static fn(array $p): array => [$p[1], $p[0]], $lateParts), [$open, $days]],
                $late['monthlyInterestBps'], self::MONTH);
            $rows[] = ['position' => $installment['position'], 'daysLate' => $open > 0 ? $days : max(array_column($lateParts, 0)), 'overdueMinor' => $open,
                'fineMinor' => self::share([[$overdue, 1]], $late['fineBps'], 10000), 'interestMinor' => $interest];
        }
        return ['fineMinor' => array_sum(array_column($rows, 'fineMinor')), 'interestMinor' => array_sum(array_column($rows, 'interestMinor')),
            'installments' => $rows];
    }

    /** Sum of amount x days x rate / divisor, rounded once, half up; split so that no product leaves 64 bits. @param list<array{int,int}> $parts */
    private static function share(array $parts, int $rate, int $divisor): int {
        $whole = 0;
        $rest = 0;
        foreach ($parts as [$amount, $days]) {
            $whole += intdiv($amount, $divisor) * $days * $rate;
            $rest += ($amount % $divisor) * $days * $rate;
        }
        return $whole + intdiv($rest + intdiv($divisor, 2), $divisor);
    }

    private static function days(string $from, string $to): int {
        return (int)(new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->format('%r%a');
    }
}
