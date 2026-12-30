<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use OCA\LibreFinance\Service\DueReminderService;
use PHPUnit\Framework\TestCase;

final class DueReminderServiceTest extends TestCase {
    public function testWindowsCoverTheDaysBeforeTheDayAndRecentOverdue(): void {
        self::assertSame(['today' => ['2026-03-01', '2026-03-01'], 'before' => ['2026-03-02', '2026-03-04'],
            'overdue' => ['2026-02-22', '2026-02-28']], DueReminderService::windows('2026-03-01', 3, '2026-01-01'));
    }

    public function testOverdueStartsOnTheDayRemindersWereTurnedOn(): void {
        self::assertSame(['2026-02-27', '2026-02-28'],
            DueReminderService::windows('2026-03-01', 3, '2026-02-27')['overdue']);
        self::assertArrayNotHasKey('overdue', DueReminderService::windows('2026-03-01', 3, '2026-03-01'));
        self::assertArrayNotHasKey('overdue', DueReminderService::windows('2026-03-01', 3, ''));
    }

    public function testZeroDaysRemindsOnlyOnTheDay(): void {
        self::assertSame(['today' => ['2026-03-01', '2026-03-01']], DueReminderService::windows('2026-03-01', 0, '2026-03-01'));
    }

    public function testPhaseFollowsTheWorkspaceDay(): void {
        self::assertSame('before', DueReminderService::phase('2027-01-01', '2026-12-31'));
        self::assertSame('today', DueReminderService::phase('2026-12-31', '2026-12-31'));
        self::assertSame('overdue', DueReminderService::phase('2026-12-30', '2026-12-31'));
    }
}
