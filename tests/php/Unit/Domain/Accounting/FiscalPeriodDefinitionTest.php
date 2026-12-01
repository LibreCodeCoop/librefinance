<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Accounting;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\FiscalPeriodDefinition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FiscalPeriodDefinitionTest extends TestCase {
    private const MONTH_ENDS = [
        1 => '2024-01-31', 2 => '2024-02-29', 3 => '2024-03-31', 4 => '2024-04-30',
        5 => '2024-05-31', 6 => '2024-06-30', 7 => '2024-07-31', 8 => '2024-08-31',
        9 => '2024-09-30', 10 => '2024-10-31', 11 => '2024-11-30', 12 => '2024-12-31',
    ];

    /** @return list<FiscalPeriodDefinition> */
    private static function months(int $workspace = 1, int $year = 7): array {
        $periods = [];
        foreach (self::MONTH_ENDS as $month => $end) {
            $periods[] = new FiscalPeriodDefinition(
                $workspace, $year, $month, sprintf('2024-%02d-01', $month), $end,
            );
        }
        return $periods;
    }

    private static function p(int $id, string $start, string $end, int $workspace = 1, int $year = 7): FiscalPeriodDefinition {
        return new FiscalPeriodDefinition($workspace, $year, $id, $start, $end);
    }

    private static function assertCode(string $code, callable $call): void {
        try {
            $call();
        } catch (DomainException $e) {
            self::assertSame($code, $e->getMessage());
            return;
        }
        self::fail('Expected DomainException ' . $code);
    }

    public function testLeapYearMonthsCoverYearContiguously(): void {
        $sorted = FiscalPeriodDefinition::validateYear(1, 7, '2024-01-01', '2024-12-31', array_reverse(self::months()));

        self::assertCount(12, $sorted);
        self::assertSame(1, $sorted[0]->id);
        self::assertSame('2024-02-29', $sorted[1]->endsOn);
    }

    public function testQuarterBoundariesAndLeapDay(): void {
        $quarters = [
            self::p(1, '2024-01-01', '2024-03-31'),
            self::p(2, '2024-04-01', '2024-06-30'),
            self::p(3, '2024-07-01', '2024-09-30'),
            self::p(4, '2024-10-01', '2024-12-31'),
        ];

        self::assertCount(4, FiscalPeriodDefinition::validateYear(1, 7, '2024-01-01', '2024-12-31', $quarters));
        self::assertSame(1, FiscalPeriodDefinition::containing($quarters, '2024-03-31')?->id);
        self::assertSame(2, FiscalPeriodDefinition::containing($quarters, '2024-04-01')?->id);
        self::assertNull(FiscalPeriodDefinition::containing($quarters, '2025-01-01'));
        $months = self::months();
        self::assertSame(2, FiscalPeriodDefinition::containing($months, '2024-02-29')?->id);
        self::assertSame(3, FiscalPeriodDefinition::containing($months, '2024-03-01')?->id);
    }

    public function testNonContiguousAllowedWhenNotRequired(): void {
        $periods = [self::p(1, '2024-01-01', '2024-01-31'), self::p(2, '2024-03-01', '2024-03-31')];

        self::assertCount(2, FiscalPeriodDefinition::validateYear(1, 7, '2024-01-01', '2024-12-31', $periods, false));
        self::assertCount(0, FiscalPeriodDefinition::validateYear(1, 7, '2024-01-01', '2024-12-31', [], false));
    }

    public static function invalidDates(): array {
        return [
            'non leap day' => ['2023-02-29'],
            'month 13' => ['2024-13-01'],
            'day 32' => ['2024-01-32'],
            'not padded' => ['2024-1-01'],
            'time suffix' => ['2024-01-01T00:00:00'],
            'whitespace' => [' 2024-01-01'],
            'year zero' => ['0000-01-01'],
            'empty' => [''],
        ];
    }

    #[DataProvider('invalidDates')]
    public function testRejectsInvalidDates(string $date): void {
        self::assertCode('invalid_date', static fn () => new FiscalPeriodDefinition(1, 1, 1, $date, '2024-12-31'));
        self::assertCode('invalid_date', static fn () => new FiscalPeriodDefinition(1, 1, 1, '2024-01-01', $date));
    }

    public function testRejectsReversedRangeButAllowsSingleDay(): void {
        self::assertCode('invalid_range', static fn () => self::p(1, '2024-02-02', '2024-02-01'));
        $day = self::p(1, '2024-02-29', '2024-02-29');

        self::assertTrue($day->contains('2024-02-29'));
        self::assertFalse($day->contains('2024-03-01'));
    }

    public static function invalidIdentities(): array {
        return [
            'workspace zero' => [0, 1, 1],
            'negative workspace' => [-1, 1, 1],
            'year zero' => [1, 0, 1],
            'period zero' => [1, 1, 0],
            'period negative' => [1, 1, -5],
        ];
    }

    #[DataProvider('invalidIdentities')]
    public function testRejectsNonPositiveIdentity(int $workspace, int $year, int $id): void {
        self::assertCode('invalid_identity', static fn () => new FiscalPeriodDefinition($workspace, $year, $id, '2024-01-01', '2024-01-31'));
    }

    public function testRejectsOverlapIncludingSharedBoundaryDayAndContainment(): void {
        $year = ['2024-01-01', '2024-12-31'];
        self::assertCode('overlap', fn () => FiscalPeriodDefinition::validateYear(
            1, 7, ...$year, periods: [self::p(1, '2024-01-01', '2024-06-30'), self::p(2, '2024-06-30', '2024-12-31')],
        ));
        self::assertCode('overlap', fn () => FiscalPeriodDefinition::validateYear(
            1, 7, ...$year, periods: [self::p(1, '2024-01-01', '2024-12-31'), self::p(2, '2024-05-01', '2024-05-31')],
            requireContiguous: false,
        ));
    }

    public function testRejectsGaps(): void {
        $year = ['2024-01-01', '2024-12-31'];
        $middle = self::months();
        unset($middle[1]);
        self::assertCode('gap', fn () => FiscalPeriodDefinition::validateYear(1, 7, ...$year, periods: array_values($middle)));
        self::assertCode('gap', fn () => FiscalPeriodDefinition::validateYear(
            1, 7, ...$year, periods: [self::p(1, '2024-01-02', '2024-12-31')],
        ));
        self::assertCode('gap', fn () => FiscalPeriodDefinition::validateYear(
            1, 7, ...$year, periods: [self::p(1, '2024-01-01', '2024-12-30')],
        ));
        self::assertCode('gap', fn () => FiscalPeriodDefinition::validateYear(1, 7, ...$year, periods: []));
    }

    public function testRejectsPeriodsOutsideFiscalYear(): void {
        self::assertCode('outside_fiscal_year', fn () => FiscalPeriodDefinition::validateYear(
            1, 7, '2024-01-01', '2024-12-31', [self::p(1, '2023-12-31', '2024-12-31')], false,
        ));
        self::assertCode('outside_fiscal_year', fn () => FiscalPeriodDefinition::validateYear(
            1, 7, '2024-01-01', '2024-12-31', [self::p(1, '2024-01-01', '2025-01-01')], false,
        ));
    }

    public function testRejectsCrossWorkspaceAndMismatchedYearReferences(): void {
        $periods = self::months();
        $periods[3] = self::p(4, '2024-04-01', '2024-04-30', 2);
        self::assertCode('cross_workspace', fn () => FiscalPeriodDefinition::validateYear(1, 7, '2024-01-01', '2024-12-31', $periods));
        self::assertCode('cross_workspace', fn () => FiscalPeriodDefinition::validateYear(2, 7, '2024-01-01', '2024-12-31', self::months()));

        $periods = self::months();
        $periods[3] = self::p(4, '2024-04-01', '2024-04-30', 1, 8);
        self::assertCode('fiscal_year_mismatch', fn () => FiscalPeriodDefinition::validateYear(1, 7, '2024-01-01', '2024-12-31', $periods));
    }

    public function testRejectsDuplicatePeriodIdentity(): void {
        self::assertCode('duplicate_identity', fn () => FiscalPeriodDefinition::validateYear(
            1, 7, '2024-01-01', '2024-12-31',
            [self::p(1, '2024-01-01', '2024-06-30'), self::p(1, '2024-07-01', '2024-12-31')],
        ));
    }

    public function testRejectsInvalidYearArguments(): void {
        self::assertCode('invalid_identity', fn () => FiscalPeriodDefinition::validateYear(0, 7, '2024-01-01', '2024-12-31', []));
        self::assertCode('invalid_identity', fn () => FiscalPeriodDefinition::validateYear(1, 0, '2024-01-01', '2024-12-31', []));
        self::assertCode('invalid_date', fn () => FiscalPeriodDefinition::validateYear(1, 7, '2023-02-29', '2024-12-31', []));
        self::assertCode('invalid_range', fn () => FiscalPeriodDefinition::validateYear(1, 7, '2024-12-31', '2024-01-01', []));
    }

    public function testNonCalendarFiscalYearIsAcceptedWithoutStatutoryPolicy(): void {
        $periods = [self::p(1, '2024-07-01', '2024-12-31'), self::p(2, '2025-01-01', '2025-06-30')];

        self::assertCount(2, FiscalPeriodDefinition::validateYear(1, 7, '2024-07-01', '2025-06-30', $periods));
    }

    private static function year(int $id, string $start, string $end, int $workspace = 1): array {
        return ['workspaceId' => $workspace, 'id' => $id, 'startsOn' => $start, 'endsOn' => $end];
    }

    public function testYearSequenceContiguousAcrossLeapBoundary(): void {
        $years = [
            self::year(2, '2024-01-01', '2024-12-31'),
            self::year(1, '2023-01-01', '2023-12-31'),
        ];

        $sorted = FiscalPeriodDefinition::validateYears(1, $years, true);

        self::assertSame([1, 2], array_column($sorted, 'id'));
    }

    public function testYearSequenceRejections(): void {
        self::assertCode('overlap', fn () => FiscalPeriodDefinition::validateYears(1, [
            self::year(1, '2023-01-01', '2023-12-31'), self::year(2, '2023-12-31', '2024-12-30'),
        ]));
        self::assertCode('gap', fn () => FiscalPeriodDefinition::validateYears(1, [
            self::year(1, '2023-01-01', '2023-12-30'), self::year(2, '2024-01-01', '2024-12-31'),
        ], true));
        self::assertCount(2, FiscalPeriodDefinition::validateYears(1, [
            self::year(1, '2023-01-01', '2023-12-30'), self::year(2, '2024-01-01', '2024-12-31'),
        ]));
        self::assertCode('cross_workspace', fn () => FiscalPeriodDefinition::validateYears(1, [
            self::year(1, '2023-01-01', '2023-12-31', 2),
        ]));
        self::assertCode('duplicate_identity', fn () => FiscalPeriodDefinition::validateYears(1, [
            self::year(1, '2022-01-01', '2022-12-31'), self::year(1, '2023-01-01', '2023-12-31'),
        ]));
        self::assertCode('invalid_identity', fn () => FiscalPeriodDefinition::validateYears(1, [
            self::year(0, '2023-01-01', '2023-12-31'),
        ]));
        self::assertCode('invalid_identity', fn () => FiscalPeriodDefinition::validateYears(0, []));
        self::assertCode('invalid_identity', fn () => FiscalPeriodDefinition::validateYears(1, ['2023-01-01']));
        self::assertCode('invalid_identity', fn () => FiscalPeriodDefinition::validateYears(1, [null]));
        self::assertCode('invalid_date', fn () => FiscalPeriodDefinition::validateYears(1, [
            self::year(1, '2023-02-29', '2023-12-31'),
        ]));
    }

    public function testLastRepresentableDateHasNoSuccessor(): void {
        $last = self::p(1, '9999-12-01', '9999-12-31');

        self::assertTrue($last->contains('9999-12-31'));
        self::assertCount(1, FiscalPeriodDefinition::validateYear(1, 7, '9999-12-01', '9999-12-31', [$last]));
        self::assertCode('overlap', fn () => FiscalPeriodDefinition::validateYear(
            1, 7, '9999-12-01', '9999-12-31', [$last, self::p(2, '9999-12-31', '9999-12-31')], false,
        ));
        self::assertCode('overlap', fn () => FiscalPeriodDefinition::validateYears(1, [
            self::year(1, '9999-01-01', '9999-12-31'), self::year(2, '9999-12-31', '9999-12-31'),
        ]));
    }

    public function testContainingRejectsInvalidLookupDate(): void {
        self::assertCode('invalid_date', fn () => FiscalPeriodDefinition::containing(self::months(), '2023-02-29'));
    }
}
