<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Obligations;

use DomainException;

/**
 * A repetition rule shared by recurring titles and recurring documents, in the
 * shape of an RFC 5545 RRULE subset: a frequency (daily, weekly, monthly,
 * yearly) every N units, ending after a number of occurrences, on a date or
 * never, plus the month-end policy and how many days before each date the
 * entry is created.
 *
 * Occurrence k (k >= 1) is always computed from the anchor date, never from
 * the previous occurrence, so a 31st clamped to the 28th comes back to the
 * 31st in the following months and dates never drift.
 */
final class RecurrenceRule {
    public const FREQUENCIES = ['daily', 'weekly', 'monthly', 'yearly'];
    public const LIMITS = ['count', 'until', 'never'];
    public const MAX_COUNT = 999;
    public const MAX_LEAD_DAYS = 365;
    /** Occurrences are stored ahead of time up to this many days after today. */
    public const HORIZON_DAYS = 760;
    /** At most this many occurrences are stored per template in one step. */
    public const MAX_BATCH = 800;
    /** Bound on dates skipped as already past when the anchor is old. */
    private const MAX_SKIP = 40000;
    private const MAX_INTERVAL = ['daily' => 366, 'weekly' => 52, 'monthly' => 12, 'yearly' => 10];

    private function __construct(
        public readonly string $frequency,
        public readonly int $interval,
        public readonly string $limitBy,
        public readonly int $count,
        public readonly ?string $untilOn,
        public readonly string $endOfMonth,
        public readonly int $leadDays,
    ) {}

    /**
     * @param array<string,mixed> $in frequency, interval, limitBy, count, untilOn, endOfMonth, leadDays;
     *                                stepMonths is accepted as the legacy monthly interval
     */
    public static function fromInput(array $in): self {
        $frequency = (string)($in['frequency'] ?? '') ?: 'monthly';
        $interval = (int)($in['interval'] ?? 0);
        if ($interval === 0) {
            $interval = $frequency === 'monthly' ? (int)($in['stepMonths'] ?? 1) : 1;
        }
        $limitBy = (string)($in['limitBy'] ?? '') ?: 'count';
        $count = $limitBy === 'count' ? (int)($in['count'] ?? 0) : 0;
        $until = $limitBy === 'until' ? (string)($in['untilOn'] ?? '') : null;
        $endOfMonth = (string)($in['endOfMonth'] ?? '') ?: 'clamp';
        $leadDays = (int)($in['leadDays'] ?? 0);
        return self::of($frequency, $interval, $limitBy, $count, $until, $endOfMonth, $leadDays);
    }

    /** The legacy monthly rule: $count occurrences every $stepMonths months. */
    public static function monthly(int $count, int $stepMonths, string $endOfMonth): self {
        return self::of('monthly', $stepMonths, 'count', $count, null, $endOfMonth, 0);
    }

    /**
     * Rebuild the stored rule of a template row. Rows written before the rule
     * columns existed default to monthly by count with step_months as interval.
     *
     * @param array<string,mixed> $row
     */
    public static function fromRow(array $row): self {
        $frequency = (string)($row['frequency'] ?? '') ?: 'monthly';
        $interval = isset($row['rec_interval']) && (int)$row['rec_interval'] > 0
            ? (int)$row['rec_interval'] : (int)$row['step_months'];
        $limitBy = (string)($row['limit_by'] ?? '') ?: 'count';
        return self::of($frequency, $interval, $limitBy,
            $limitBy === 'count' ? (int)$row['occurrence_count'] : 0,
            $limitBy === 'until' ? (string)$row['until_on'] : null,
            (string)$row['end_of_month'], (int)($row['lead_days'] ?? 0));
    }

    public static function of(string $frequency, int $interval, string $limitBy, int $count,
        ?string $untilOn, string $endOfMonth, int $leadDays): self {
        if (!in_array($frequency, self::FREQUENCIES, true)
            || $interval < 1 || $interval > self::MAX_INTERVAL[$frequency]
            || !in_array($limitBy, self::LIMITS, true)
            || ($endOfMonth !== 'clamp' && $endOfMonth !== 'reject')) {
            throw new DomainException('invalid_recurrence');
        }
        if ($limitBy === 'count' && ($count < 1 || $count > self::MAX_COUNT)) {
            throw new DomainException('invalid_recurrence');
        }
        if ($limitBy === 'until') {
            if ($untilOn === null || !self::isDate($untilOn)) {
                throw new DomainException('invalid_recurrence');
            }
        } else {
            $untilOn = null;
        }
        if ($limitBy !== 'count') {
            $count = 0;
        }
        if ($leadDays < 0 || $leadDays > self::MAX_LEAD_DAYS) {
            throw new DomainException('invalid_recurrence');
        }
        return new self($frequency, $interval, $limitBy, $count, $untilOn, $endOfMonth, $leadDays);
    }

    /** True when the rule may produce occurrences without end. */
    public function isOpenEnded(): bool {
        return $this->limitBy === 'never';
    }

    /** Occurrence $k (k >= 1) after $anchor, or throws recurrence_day_unavailable in reject mode. */
    public function dateAt(string $anchor, int $k): string {
        if ($k < 1 || !self::isDate($anchor)) {
            throw new DomainException('invalid_recurrence');
        }
        [$year, $month, $day] = array_map('intval', explode('-', $anchor));
        if ($this->frequency === 'daily' || $this->frequency === 'weekly') {
            $days = $k * $this->interval * ($this->frequency === 'weekly' ? 7 : 1);
            try {
                return self::plusDays($anchor, $days);
            } catch (DomainException) {
                throw new DomainException('invalid_recurrence');
            }
        }
        $months = $k * $this->interval * ($this->frequency === 'yearly' ? 12 : 1);
        $total = ($year * 12) + ($month - 1) + $months;
        $targetYear = intdiv($total, 12);
        $targetMonth = ($total % 12) + 1;
        if ($targetYear < 1 || $targetYear > 9999) {
            throw new DomainException('invalid_recurrence');
        }
        $last = self::daysInMonth($targetYear, $targetMonth);
        if ($day > $last) {
            if ($this->endOfMonth === 'reject') {
                throw new DomainException('recurrence_day_unavailable');
            }
            $day = $last;
        }
        return sprintf('%04d-%02d-%02d', $targetYear, $targetMonth, $day);
    }

    /**
     * Occurrences from index $fromIndex on, skipping dates not after $after,
     * stopping at the rule's end, after $through and after $max dates.
     *
     * @return array{dates:array<int,string>,complete:bool,nextIndex:int}
     *         dates keyed by occurrence index; complete is true when the rule
     *         has no occurrence after the last one returned; nextIndex is the
     *         first index not yet returned
     */
    public function occurrences(string $anchor, int $fromIndex, ?string $after, ?string $through,
        int $max = self::MAX_BATCH): array {
        $dates = [];
        $skipped = 0;
        $k = max(1, $fromIndex);
        while (true) {
            if ($this->limitBy === 'count' && $k > $this->count) {
                return ['dates' => $dates, 'complete' => true, 'nextIndex' => $k];
            }
            try {
                $date = $this->dateAt($anchor, $k);
            } catch (DomainException $e) {
                if ($e->getMessage() === 'invalid_recurrence' && $dates !== []) {
                    // Year 9999 reached: nothing after this.
                    return ['dates' => $dates, 'complete' => true, 'nextIndex' => $k];
                }
                throw $e;
            }
            if ($this->untilOn !== null && $date > $this->untilOn) {
                return ['dates' => $dates, 'complete' => true, 'nextIndex' => $k];
            }
            if ($through !== null && $date > $through) {
                return ['dates' => $dates, 'complete' => false, 'nextIndex' => $k];
            }
            if ($after !== null && $date <= $after) {
                if (++$skipped > self::MAX_SKIP) {
                    throw new DomainException('recurrence_too_long');
                }
                ++$k;
                continue;
            }
            if (count($dates) >= $max) {
                return ['dates' => $dates, 'complete' => false, 'nextIndex' => $k];
            }
            $dates[$k] = $date;
            ++$k;
        }
    }

    /**
     * A series where index 1 is $start itself and index i is occurrence i - 1
     * after it (recurring documents). A count limit counts $start.
     *
     * @return array{dates:array<int,string>,complete:bool,nextIndex:int}
     */
    public function series(string $start, int $fromIndex, ?string $through, int $max = self::MAX_BATCH): array {
        if (!self::isDate($start)) {
            throw new DomainException('invalid_date');
        }
        $dates = [];
        $i = max(1, $fromIndex);
        while (true) {
            if ($this->limitBy === 'count' && $i > $this->count) {
                return ['dates' => $dates, 'complete' => true, 'nextIndex' => $i];
            }
            try {
                $date = $i === 1 ? $start : $this->dateAt($start, $i - 1);
            } catch (DomainException $e) {
                if ($e->getMessage() === 'invalid_recurrence' && $dates !== []) {
                    return ['dates' => $dates, 'complete' => true, 'nextIndex' => $i];
                }
                throw $e;
            }
            if ($this->untilOn !== null && $date > $this->untilOn) {
                return ['dates' => $dates, 'complete' => true, 'nextIndex' => $i];
            }
            if (($through !== null && $date > $through) || count($dates) >= $max) {
                return ['dates' => $dates, 'complete' => false, 'nextIndex' => $i];
            }
            $dates[$i] = $date;
            ++$i;
        }
    }

    /** The date $days before $date (creation date of an occurrence with lead days). */
    public static function minusDays(string $date, int $days): string {
        return self::plusDays($date, -$days);
    }

    public static function plusDays(string $date, int $days): string {
        if (!self::isDate($date)) {
            throw new DomainException('invalid_date');
        }
        $result = (new \DateTimeImmutable($date . ' 12:00:00', new \DateTimeZone('UTC')))
            ->modify(($days >= 0 ? '+' : '-') . abs($days) . ' days')->format('Y-m-d');
        if (!self::isDate($result)) {
            throw new DomainException('invalid_date');
        }
        return $result;
    }

    /** Last date for which occurrences are stored ahead of time. */
    public static function horizon(string $today): string {
        return self::plusDays($today, self::HORIZON_DAYS);
    }

    /**
     * RFC 5545 RRULE value. Month-end clamping has no exact RRULE form, so a
     * clamped monthly or yearly rule starting after the 28th is exported with
     * BYMONTHDAY=-1 only when the anchor is the last day of its month.
     */
    public function toRrule(?string $anchor = null): string {
        $parts = ['FREQ=' . strtoupper($this->frequency), 'INTERVAL=' . $this->interval];
        if ($anchor !== null && self::isDate($anchor) && $this->endOfMonth === 'clamp'
            && in_array($this->frequency, ['monthly', 'yearly'], true)) {
            [$y, $m, $d] = array_map('intval', explode('-', $anchor));
            if ($d > 28 && $d === self::daysInMonth($y, $m)) {
                $parts[] = 'BYMONTHDAY=-1';
            }
        }
        if ($this->limitBy === 'count') {
            $parts[] = 'COUNT=' . $this->count;
        } elseif ($this->untilOn !== null) {
            $parts[] = 'UNTIL=' . str_replace('-', '', $this->untilOn);
        }
        return implode(';', $parts);
    }

    /** @return array{frequency:string,interval:int,limitBy:string,count:?int,untilOn:?string,endOfMonth:string,leadDays:int,rrule:string} */
    public function describe(): array {
        return ['frequency' => $this->frequency, 'interval' => $this->interval, 'limitBy' => $this->limitBy,
            'count' => $this->limitBy === 'count' ? $this->count : null, 'untilOn' => $this->untilOn,
            'endOfMonth' => $this->endOfMonth, 'leadDays' => $this->leadDays, 'rrule' => $this->toRrule()];
    }

    /** Column values stored on both template tables. @return array<string,int|string|null> */
    public function columns(): array {
        return ['frequency' => $this->frequency, 'rec_interval' => $this->interval,
            'limit_by' => $this->limitBy, 'occurrence_count' => $this->count,
            'step_months' => $this->frequency === 'monthly' ? $this->interval : 1,
            'until_on' => $this->untilOn, 'end_of_month' => $this->endOfMonth, 'lead_days' => $this->leadDays];
    }

    private static function daysInMonth(int $year, int $month): int {
        $last = 31;
        while (!checkdate($month, $last, $year)) {
            --$last;
        }
        return $last;
    }

    private static function isDate(string $value): bool {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m)) {
            return false;
        }
        return (int)$m[1] >= 1 && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }
}
