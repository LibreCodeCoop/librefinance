<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use OCA\LibreFinance\Service\CalendarFeedService;
use PHPUnit\Framework\TestCase;

final class CalendarFeedServiceTest extends TestCase {
    public function testAlarmsRingAtNineSomeDaysBeforeAndOnTheDay(): void {
        self::assertSame(['PT9H'], CalendarFeedService::alarmTriggers(0));
        self::assertSame(['-P0DT15H', 'PT9H'], CalendarFeedService::alarmTriggers(1));
        self::assertSame(['-P2DT15H', 'PT9H'], CalendarFeedService::alarmTriggers(3));
    }

    public function testAmountsKeepTheirPrecision(): void {
        self::assertSame('BRL 1234,56', CalendarFeedService::money(123456, 'BRL'));
        self::assertSame('BRL 0,05', CalendarFeedService::money(5, 'BRL'));
    }
}
