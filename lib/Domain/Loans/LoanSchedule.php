<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Loans;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\AccrualPlan;

/**
 * Monthly installments of a loan in integer minor units.
 *
 * The interest of each month is the rounded product of the balance and the rate. With fixed installments
 * the last one closes the balance, so it may differ from the others by some units. With constant
 * amortization the parts of the principal differ by at most one unit. In both, the principal parts add up
 * exactly to the balance they started from.
 */
final class LoanSchedule {
    public const RATE_SCALE = 100000000;
    public const MAX_COUNT = 600;
    public const MAX_PRINCIPAL = 1000000000000;

    /** Percentage a month as text ("1.5") to the integer used here; at most six decimals and below 100. */
    public static function rate(string $percent): int {
        if (preg_match('/^(\d{1,2})(?:\.(\d{1,6}))?$/D', $percent, $m) !== 1) {
            throw new DomainException('invalid_loan_rate');
        }
        return (int)$m[1] * 1000000 + (int)str_pad($m[2] ?? '', 6, '0');
    }

    public static function interest(int $balance, int $rateE8): int {
        return AccrualPlan::share($balance, $rateE8, self::RATE_SCALE);
    }

    /** Principal plus interest of each fixed installment. */
    public static function installment(int $balance, int $rateE8, int $count): int {
        if ($rateE8 === 0) {
            return AccrualPlan::share($balance, 1, $count);
        }
        // Only this amount leaves integers. Within the limits above the error of a double stays far below
        // one hundredth of a minor unit, and the schedule itself is closed by its last installment.
        $rate = $rateE8 / self::RATE_SCALE;
        return (int)round($balance * $rate / -expm1(-$count * log1p($rate)));
    }

    /**
     * @param ?int $keep installment (fixed) or amortization (constant) to keep while it pays the balance off
     *                   sooner; null to spread the balance over all of $count
     * @return list<array{principalMinor:int,interestMinor:int,balanceMinor:int}>
     */
    public static function rows(string $method, int $balance, int $rateE8, int $count, ?int $keep = null): array {
        if ($balance < 1 || $balance > self::MAX_PRINCIPAL || $count < 1 || $count > self::MAX_COUNT || $rateE8 < 0
            || $rateE8 >= self::RATE_SCALE || !in_array($method, ['fixed', 'constant'], true)) {
            throw new DomainException('invalid_loan');
        }
        $start = $balance;
        $payment = $method === 'fixed' ? $keep ?? self::installment($balance, $rateE8, $count) : 0;
        $rows = [];
        for ($number = 1; $balance > 0; ++$number) {
            $interest = self::interest($balance, $rateE8);
            $principal = match (true) {
                $number === $count => $balance,
                $method === 'fixed' => $payment - $interest,
                $keep !== null => $keep,
                default => AccrualPlan::share($start, $number, $count) - AccrualPlan::share($start, $number - 1, $count),
            };
            // Without a kept amount nothing may end before the last installment, nor grow.
            if ($principal < 1 || $number > $count || ($keep === null && $principal >= $balance && $number < $count)) {
                throw new DomainException('invalid_loan');
            }
            $principal = min($principal, $balance);
            $balance -= $principal;
            $rows[] = ['principalMinor' => $principal, 'interestMinor' => $interest, 'balanceMinor' => $balance];
        }
        return $rows;
    }

    /** The same day $months later, or the last day of a shorter month. */
    public static function dueOn(string $first, int $months): string {
        $index = (int)substr($first, 0, 4) * 12 + (int)substr($first, 5, 2) - 1 + $months;
        $month = sprintf('%04d-%02d', intdiv($index, 12), $index % 12 + 1);
        $last = (int)(new \DateTimeImmutable($month . '-01'))->format('t');
        return $month . '-' . sprintf('%02d', min($last, (int)substr($first, 8, 2)));
    }
}
