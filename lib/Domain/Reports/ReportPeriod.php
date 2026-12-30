<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Reports;

use DateTimeImmutable;
use DomainException;

/** The complete week or month that a scheduled report covers, and when it is due. */
final class ReportPeriod {
    public const FREQUENCIES = ['weekly', 'monthly'];

    /**
     * The last week (Monday to Sunday) or calendar month that ended before a day.
     *
     * @return array{from:string,through:string}
     */
    public static function completed(string $frequency, string $today): array {
        $start = self::start($frequency, $today);
        $from = $start->modify($frequency === 'weekly' ? '-7 days' : '-1 month');
        return ['from' => $from->format('Y-m-d'), 'through' => $start->modify('-1 day')->format('Y-m-d')];
    }

    /** The first day after `$today` on which a period has just ended. */
    public static function nextDue(string $frequency, string $today): string {
        return self::start($frequency, $today)->modify($frequency === 'weekly' ? '+7 days' : '+1 month')->format('Y-m-d');
    }

    private static function start(string $frequency, string $today): DateTimeImmutable {
        if (!in_array($frequency, self::FREQUENCIES, true)) {
            throw new DomainException('invalid_report_frequency');
        }
        $day = new DateTimeImmutable($today . ' 00:00:00 UTC');
        return $day->modify($frequency === 'weekly' ? '-' . ((int)$day->format('N') - 1) . ' days' : 'first day of this month');
    }
}
