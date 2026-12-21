<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Obligations;

use DomainException;
use OCA\LibreFinance\Domain\Obligations\RecurrenceRule;
use OCA\LibreFinance\Domain\Obligations\RecurrenceSchedule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RecurrenceRuleTest extends TestCase {
    private static function rule(array $in): RecurrenceRule {
        return RecurrenceRule::fromInput($in);
    }

    public function testLegacyMonthlyMatchesTheOriginalSchedule(): void {
        $rule = RecurrenceRule::monthly(5, 1, 'clamp');
        self::assertSame(RecurrenceSchedule::dates('2027-01-31', 5, 1, 'clamp'),
            array_values($rule->occurrences('2027-01-31', 1, null, null)['dates']));
    }

    public function testDailyAndWeeklyEveryN(): void {
        $daily = self::rule(['frequency' => 'daily', 'interval' => 3, 'limitBy' => 'count', 'count' => 3]);
        self::assertSame([1 => '2026-12-31', 2 => '2027-01-03', 3 => '2027-01-06'],
            $daily->occurrences('2026-12-28', 1, null, null)['dates']);
        $weekly = self::rule(['frequency' => 'weekly', 'interval' => 2, 'limitBy' => 'count', 'count' => 2]);
        self::assertSame([1 => '2027-01-11', 2 => '2027-01-25'],
            $weekly->occurrences('2026-12-28', 1, null, null)['dates']);
    }

    public function testYearlyClampsLeapDayWithoutDrift(): void {
        $rule = self::rule(['frequency' => 'yearly', 'limitBy' => 'count', 'count' => 4]);
        self::assertSame(['2025-02-28', '2026-02-28', '2027-02-28', '2028-02-29'],
            array_values($rule->occurrences('2024-02-29', 1, null, null)['dates']));
    }

    public function testRejectModeRefusesAMissingDay(): void {
        $this->expectExceptionMessage('recurrence_day_unavailable');
        self::rule(['frequency' => 'monthly', 'limitBy' => 'count', 'count' => 2, 'endOfMonth' => 'reject'])
            ->occurrences('2027-01-31', 1, null, null);
    }

    public function testUntilStopsAndReportsCompletion(): void {
        $rule = self::rule(['frequency' => 'monthly', 'limitBy' => 'until', 'untilOn' => '2027-04-15']);
        $result = $rule->occurrences('2027-01-15', 1, null, null);
        self::assertSame(['2027-02-15', '2027-03-15', '2027-04-15'], array_values($result['dates']));
        self::assertTrue($result['complete']);
    }

    public function testNeverEndingStopsAtTheHorizonAndContinuesFromNextIndex(): void {
        $rule = self::rule(['frequency' => 'monthly', 'limitBy' => 'never']);
        $first = $rule->occurrences('2027-01-10', 1, null, '2027-03-31');
        self::assertSame([1 => '2027-02-10', 2 => '2027-03-10'], $first['dates']);
        self::assertFalse($first['complete']);
        self::assertSame(3, $first['nextIndex']);
        $next = $rule->occurrences('2027-01-10', $first['nextIndex'], null, '2027-05-31');
        self::assertSame([3 => '2027-04-10', 4 => '2027-05-10'], $next['dates']);
    }

    public function testPastDatesAreSkippedButKeepTheirIndex(): void {
        $rule = self::rule(['frequency' => 'monthly', 'limitBy' => 'never']);
        $result = $rule->occurrences('2020-01-10', 1, '2027-01-10', '2027-03-31');
        self::assertSame([85 => '2027-02-10', 86 => '2027-03-10'], $result['dates']);
    }

    public function testBatchCapReportsAnIncompleteWindow(): void {
        $rule = self::rule(['frequency' => 'daily', 'limitBy' => 'never']);
        $result = $rule->occurrences('2027-01-01', 1, null, '2030-01-01', 10);
        self::assertCount(10, $result['dates']);
        self::assertFalse($result['complete']);
        self::assertSame(11, $result['nextIndex']);
    }

    public function testSeriesCountsTheStartDate(): void {
        $rule = self::rule(['frequency' => 'weekly', 'limitBy' => 'count', 'count' => 3]);
        self::assertSame([1 => '2027-01-04', 2 => '2027-01-11', 3 => '2027-01-18'],
            $rule->series('2027-01-04', 1, null)['dates']);
    }

    public function testRruleAndLeadDays(): void {
        $rule = self::rule(['frequency' => 'monthly', 'interval' => 2, 'limitBy' => 'until',
            'untilOn' => '2027-12-31', 'leadDays' => 5]);
        self::assertSame('FREQ=MONTHLY;INTERVAL=2;UNTIL=20271231', $rule->toRrule());
        self::assertSame('FREQ=MONTHLY;INTERVAL=2;BYMONTHDAY=-1;UNTIL=20271231', $rule->toRrule('2027-01-31'));
        self::assertSame(5, $rule->describe()['leadDays']);
        self::assertSame('2027-02-24', RecurrenceRule::minusDays('2027-03-01', 5));
    }

    public function testStoredRowsWithoutRuleColumnsStayMonthlyByCount(): void {
        $rule = RecurrenceRule::fromRow(['occurrence_count' => 3, 'step_months' => 2, 'end_of_month' => 'clamp']);
        self::assertSame('FREQ=MONTHLY;INTERVAL=2;COUNT=3', $rule->toRrule());
    }

    #[DataProvider('invalid')]
    public function testInvalidRulesAreRefused(array $in): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_recurrence');
        self::rule($in);
    }

    public static function invalid(): array {
        return [
            'frequency' => [['frequency' => 'hourly', 'count' => 1]],
            'interval' => [['frequency' => 'monthly', 'interval' => 13, 'count' => 1]],
            'count' => [['limitBy' => 'count', 'count' => 1000]],
            'until missing' => [['limitBy' => 'until']],
            'until invalid' => [['limitBy' => 'until', 'untilOn' => '2027-02-30']],
            'limit' => [['limitBy' => 'forever']],
            'lead days' => [['limitBy' => 'never', 'leadDays' => 400]],
            'month end' => [['limitBy' => 'never', 'endOfMonth' => 'skip']],
        ];
    }
}
