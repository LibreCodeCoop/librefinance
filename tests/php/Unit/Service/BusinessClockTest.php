<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use DateTimeZone;
use DomainException;
use OCA\LibreFinance\Service\BusinessClock;
use PHPUnit\Framework\TestCase;

final class BusinessClockTest extends TestCase {
    /** 2026-12-20 01:30 UTC: still the 19th in Brasília, already the 20th in Lisbon. */
    private const LATE_EVENING_BRASILIA = 1797730200;

    public function testDateOfAnInstantDependsOnTheCalendar(): void {
        $this->assertSame('2026-12-19', BusinessClock::dateIn(self::LATE_EVENING_BRASILIA, new DateTimeZone('America/Sao_Paulo')));
        $this->assertSame('2026-12-20', BusinessClock::dateIn(self::LATE_EVENING_BRASILIA, new DateTimeZone('UTC')));
        $this->assertSame('2026-12-20', BusinessClock::dateIn(self::LATE_EVENING_BRASILIA, new DateTimeZone('Europe/Lisbon')));
    }

    public function testDayBoundsAreLocalMidnightsEndExclusive(): void {
        [$start, $end] = BusinessClock::dayBoundsIn('2026-12-20', new DateTimeZone('America/Sao_Paulo'));
        $this->assertSame('2026-12-20T00:00:00-03:00', $start->format('c'));
        $this->assertSame('2026-12-21T00:00:00-03:00', $end->format('c'));
        $this->assertSame(1797735600, $start->getTimestamp());
    }

    public function testDayBoundsFollowDaylightSavingChanges(): void {
        // Lisbon moves to summer time on 2026-03-29: that day has 23 hours.
        [$start, $end] = BusinessClock::dayBoundsIn('2026-03-29', new DateTimeZone('Europe/Lisbon'));
        $this->assertSame(23 * 3600, $end->getTimestamp() - $start->getTimestamp());
    }

    /** @return list<array{0:string}> */
    public static function badDates(): array {
        return [['2026-02-30'], ['20/12/2026'], [''], ['2026-12-20T00:00:00']];
    }

    /** @dataProvider badDates */
    #[\PHPUnit\Framework\Attributes\DataProvider('badDates')]
    public function testDayBoundsRejectInvalidDates(string $date): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_date');
        BusinessClock::dayBoundsIn($date, new DateTimeZone('UTC'));
    }

    public function testOnlyIanaZoneNamesAreAccepted(): void {
        $this->assertSame('America/Sao_Paulo', BusinessClock::zone('America/Sao_Paulo')?->getName());
        $this->assertSame('UTC', BusinessClock::zone('UTC')?->getName());
        foreach (['', 'Mars/Olympus', '-03:00', 'america/sao_paulo', str_repeat('A', 65)] as $bad) {
            $this->assertNull(BusinessClock::zone($bad), $bad);
        }
    }
}
