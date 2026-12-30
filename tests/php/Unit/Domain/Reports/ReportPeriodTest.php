<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Reports;

use DomainException;
use OCA\LibreFinance\Domain\Reports\ReportPeriod;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReportPeriod::class)]
final class ReportPeriodTest extends TestCase {
    /** @return iterable<string,array{string,string,string,string,string}> */
    public static function days(): iterable {
        yield 'Monday takes the week that ended on Sunday' => ['weekly', '2026-12-28', '2026-12-21', '2026-12-27', '2027-01-04'];
        yield 'Sunday is still inside its week' => ['weekly', '2027-01-03', '2026-12-21', '2026-12-27', '2027-01-04'];
        yield 'a week across two years' => ['weekly', '2027-01-04', '2026-12-28', '2027-01-03', '2027-01-11'];
        yield 'the first day takes the whole month before' => ['monthly', '2027-01-01', '2026-12-01', '2026-12-31', '2027-02-01'];
        yield 'the last day of a long month' => ['monthly', '2026-03-31', '2026-02-01', '2026-02-28', '2026-04-01'];
        yield 'a leap year' => ['monthly', '2028-03-15', '2028-02-01', '2028-02-29', '2028-04-01'];
    }

    #[DataProvider('days')]
    public function testCompletedPeriodAndNextDue(string $frequency, string $today, string $from, string $through, string $next): void {
        self::assertSame(['from' => $from, 'through' => $through], ReportPeriod::completed($frequency, $today));
        self::assertSame($next, ReportPeriod::nextDue($frequency, $today));
    }

    public function testUnknownFrequencyIsRefused(): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_report_frequency');
        ReportPeriod::nextDue('daily', '2026-12-28');
    }
}
