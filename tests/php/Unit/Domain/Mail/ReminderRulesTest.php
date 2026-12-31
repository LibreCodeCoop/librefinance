<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Mail;

use DomainException;
use OCA\LibreFinance\Domain\Mail\ReminderRules;
use PHPUnit\Framework\TestCase;

final class ReminderRulesTest extends TestCase {
    private const DUE = '2027-01-10';

    /** @param list<int> $before @param list<int> $after */
    private static function on(string $today, array $before = [3, 0], array $after = [1, 7], string $from = '2026-01-01'): ?string {
        $reminder = ReminderRules::due(self::DUE, $today, $from, $before, $after);
        return $reminder === null ? null : $reminder['kind'] . $reminder['days'];
    }

    public function testOneReminderOnItsDay(): void {
        self::assertNull(self::on('2027-01-06'));
        self::assertSame('before3', self::on('2027-01-07'));
        self::assertSame('before0', self::on('2027-01-10'));
        self::assertSame('after1', self::on('2027-01-11'));
        self::assertSame('after7', self::on('2027-01-17'));
        self::assertNull(self::on('2027-01-21'));
    }

    public function testAMissedDayIsCaughtUpForTwoDaysAndOnlyTheLastOne(): void {
        self::assertSame('before3', self::on('2027-01-09', [3], []));
        self::assertNull(self::on('2027-01-10', [3], []));
        self::assertSame('after1', self::on('2027-01-13', [3, 0], [1, 7]));
        self::assertSame('before0', self::on('2027-01-10', [2, 1, 0], []));
        self::assertNull(self::on('2027-01-11', [0], []), 'a reminder that the invoice falls due is wrong after the due date');
    }

    public function testNothingFromBeforeTheApproval(): void {
        self::assertNull(self::on('2027-01-12', [], [1], '2027-01-12'));
        self::assertSame('after1', self::on('2027-01-12', [], [1], '2027-01-11'));
    }

    public function testTheRangeCoversEveryReminder(): void {
        [$from, $through] = ReminderRules::dueRange('2027-01-17', [3, 60], [1, 7]);
        self::assertSame(['2027-01-08', '2027-03-18'], [$from, $through]);
        self::assertSame(['2027-01-15', '2027-01-17'], ReminderRules::dueRange('2027-01-17', [], []));
    }

    public function testDaysAreDistinctSortedAndBounded(): void {
        self::assertSame([0, 3], ReminderRules::days([3, 0, 3], 'before'));
        foreach ([[[0], 'after'], [[61], 'before'], [[181], 'after'], [['3'], 'before'], [[1, 2, 3, 4, 5, 6], 'after'], ['3', 'before']] as [$input, $when]) {
            try {
                ReminderRules::days($input, $when);
                self::fail(json_encode($input) ?: '');
            } catch (DomainException $e) {
                self::assertSame('invalid_reminder_days', $e->getMessage());
            }
        }
    }

    public function testTheKeyChangesOnlyWithTheReminderOrTheDueDate(): void {
        self::assertSame('reminder:7:after:3:2027-01-10', ReminderRules::key(7, 'after', 3, self::DUE));
        self::assertLessThanOrEqual(100, strlen(ReminderRules::key(PHP_INT_MAX, 'before', 180, self::DUE)));
    }
}
