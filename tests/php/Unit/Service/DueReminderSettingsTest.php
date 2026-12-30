<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use OCA\LibreFinance\Service\DueReminderSettings;
use PHPUnit\Framework\TestCase;

final class DueReminderSettingsTest extends TestCase {
    public function testEverythingIsOffWithoutAChoice(): void {
        $choice = DueReminderSettings::choice(null);
        self::assertFalse($choice['notifications']);
        self::assertFalse($choice['showDetails']);
        self::assertFalse($choice['calendarAlarms']);
    }

    public function testAStoredChoiceIsReadWithDatabaseStrings(): void {
        self::assertSame(['notifications' => true, 'kinds' => 'payable', 'daysBefore' => 7, 'showDetails' => false,
            'calendarAlarms' => true], DueReminderSettings::choice(['notifications' => '1', 'kinds' => 'payable',
            'days_before' => '7', 'show_details' => '0', 'calendar_alarms' => '1']));
    }

    public function testKindsBecomeTitleKinds(): void {
        self::assertSame(['payable'], DueReminderSettings::kindList('payable'));
        self::assertSame(['receivable'], DueReminderSettings::kindList('receivable'));
        self::assertSame(['payable', 'receivable'], DueReminderSettings::kindList('both'));
    }
}
