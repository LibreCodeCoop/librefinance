<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Mail;

use DateTimeImmutable;
use DomainException;

/** Which reminder is due on a day. Pure: dates in, dates out. */
final class ReminderRules {
    /** A reminder whose day was missed (no background jobs) still goes out this many days later, never after. */
    public const CATCH_UP_DAYS = 2;
    private const MAX_RULES = 5;
    private const MAX_BEFORE = 60;
    private const MAX_AFTER = 180;

    /** Distinct sorted days; 0 before is the due date itself. @return list<int> */
    public static function days(mixed $input, string $when): array {
        [$min, $max] = $when === 'before' ? [0, self::MAX_BEFORE] : [1, self::MAX_AFTER];
        if (!is_array($input) || !array_is_list($input) || count($input) > self::MAX_RULES) {
            throw new DomainException('invalid_reminder_days');
        }
        foreach ($input as $day) {
            if (!is_int($day) || $day < $min || $day > $max) {
                throw new DomainException('invalid_reminder_days');
            }
        }
        $days = array_values(array_unique($input));
        sort($days);
        return $days;
    }

    /**
     * The most recent reminder scheduled for $today or the catch-up days before it, not earlier than $from (the day
     * the rules were approved). Only one: a customer never gets two reminders of an invoice at once.
     *
     * @param list<int> $before
     * @param list<int> $after
     * @return ?array{kind:string,days:int,on:string}
     */
    public static function due(string $dueOn, string $today, string $from, array $before, array $after): ?array {
        $due = new DateTimeImmutable($dueOn . ' 00:00:00 UTC');
        $first = max($from, (new DateTimeImmutable($today . ' 00:00:00 UTC'))->modify('-' . self::CATCH_UP_DAYS . ' days')->format('Y-m-d'));
        $best = null;
        foreach (['before' => $before, 'after' => $after] as $kind => $list) {
            foreach ($list as $days) {
                $on = $due->modify(($kind === 'before' ? '-' : '+') . $days . ' days')->format('Y-m-d');
                // Late by a day or two, a "before" reminder is still true only up to the due date.
                if ($on >= $first && $on <= $today && ($kind === 'after' || $today <= $dueOn) && ($best === null || $on > $best['on'])) {
                    $best = ['kind' => $kind, 'days' => $days, 'on' => $on];
                }
            }
        }
        return $best;
    }

    /** Due dates that can have a reminder on $today. @param list<int> $before @param list<int> $after @return array{string,string} */
    public static function dueRange(string $today, array $before, array $after): array {
        $day = new DateTimeImmutable($today . ' 00:00:00 UTC');
        return [$day->modify('-' . (($after === [] ? 0 : max($after)) + self::CATCH_UP_DAYS) . ' days')->format('Y-m-d'),
            $day->modify('+' . ($before === [] ? 0 : max($before)) . ' days')->format('Y-m-d')];
    }

    /** The same reminder of the same due date has one key for ever. */
    public static function key(int $invoiceId, string $kind, int $days, string $dueOn): string {
        return 'reminder:' . $invoiceId . ':' . $kind . ':' . $days . ':' . $dueOn;
    }
}
