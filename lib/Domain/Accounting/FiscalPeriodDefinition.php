<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Accounting;

use DateTimeImmutable;
use DomainException;

/**
 * Pure, database-free accounting period definition (workspace-owned, inclusive
 * canonical Gregorian date bounds, `YYYY-MM-DD`).
 *
 * This is only a definition contract. It is separate from bank review periods,
 * due dates and agreement eligibility, and it does NOT lock or block posting.
 * No statutory fiscal policy is implied: any start/end pair is accepted as long
 * as it is a valid calendar range, so 52-week or non-calendar years are the
 * caller's choice.
 *
 * Intended persistence handoff: a later authorized service loads the rows of one
 * fiscal year (already filtered by the caller's workspace), builds one instance
 * per row from the stored ids and bounds, and calls validateYear() inside the
 * same transaction that inserts/updates (revision-checked) the rows, mapping the
 * DomainException message codes to API errors. Cross-year checks use
 * validateYears(). A future posting lock can use containing() to resolve the
 * period for an entry's effective date; the bounds are inclusive on both ends.
 * Error codes: invalid_identity, invalid_date, invalid_range, cross_workspace,
 * fiscal_year_mismatch, duplicate_identity, outside_fiscal_year, overlap, gap.
 */
final readonly class FiscalPeriodDefinition {
    public function __construct(
        public int $workspaceId,
        public int $fiscalYearId,
        public int $id,
        public string $startsOn,
        public string $endsOn,
    ) {
        if ($workspaceId < 1 || $fiscalYearId < 1 || $id < 1) {
            throw new DomainException('invalid_identity');
        }
        self::assertRange($startsOn, $endsOn);
    }

    public function contains(string $date): bool {
        self::assertDate($date);
        return $date >= $this->startsOn && $date <= $this->endsOn;
    }

    /**
     * Validate the periods of one fiscal year. With $requireContiguous the
     * periods must cover the year exactly, with no gaps. Returns the periods
     * sorted by start date.
     *
     * @param list<FiscalPeriodDefinition> $periods
     * @return list<FiscalPeriodDefinition>
     */
    public static function validateYear(
        int $workspaceId,
        int $fiscalYearId,
        string $yearStartsOn,
        string $yearEndsOn,
        array $periods,
        bool $requireContiguous = true,
    ): array {
        if ($workspaceId < 1 || $fiscalYearId < 1) {
            throw new DomainException('invalid_identity');
        }
        self::assertRange($yearStartsOn, $yearEndsOn);
        $ids = [];
        foreach ($periods as $period) {
            if (!$period instanceof self) {
                throw new DomainException('invalid_identity');
            }
            if ($period->workspaceId !== $workspaceId) {
                throw new DomainException('cross_workspace');
            }
            if ($period->fiscalYearId !== $fiscalYearId) {
                throw new DomainException('fiscal_year_mismatch');
            }
            if (isset($ids[$period->id])) {
                throw new DomainException('duplicate_identity');
            }
            $ids[$period->id] = true;
            if ($period->startsOn < $yearStartsOn || $period->endsOn > $yearEndsOn) {
                throw new DomainException('outside_fiscal_year');
            }
        }
        $sorted = array_values($periods);
        usort($sorted, static fn (self $a, self $b): int => [$a->startsOn, $a->endsOn] <=> [$b->startsOn, $b->endsOn]);

        $previousEnd = null;
        foreach ($sorted as $period) {
            if ($previousEnd === null) {
                if ($requireContiguous && $period->startsOn > $yearStartsOn) {
                    throw new DomainException('gap');
                }
            } else {
                $next = self::nextDay($previousEnd);
                if ($next === null || $period->startsOn < $next) {
                    throw new DomainException('overlap');
                }
                if ($requireContiguous && $period->startsOn > $next) {
                    throw new DomainException('gap');
                }
            }
            $previousEnd = $period->endsOn;
        }
        if ($requireContiguous && ($previousEnd === null || $previousEnd < $yearEndsOn)) {
            throw new DomainException('gap');
        }
        return $sorted;
    }

    /**
     * Validate fiscal-year bounds for one workspace: unique positive ids, no
     * overlap and, when required, each year starting the day after the previous.
     *
     * @param list<array{workspaceId:int,id:int,startsOn:string,endsOn:string}> $years
     * @return list<array{workspaceId:int,id:int,startsOn:string,endsOn:string}>
     */
    public static function validateYears(int $workspaceId, array $years, bool $requireContiguous = false): array {
        if ($workspaceId < 1) {
            throw new DomainException('invalid_identity');
        }
        $ids = [];
        foreach ($years as $year) {
            if (!is_array($year)) {
                throw new DomainException('invalid_identity');
            }
            if (!is_int($year['workspaceId'] ?? null) || !is_int($year['id'] ?? null)
                || !is_string($year['startsOn'] ?? null) || !is_string($year['endsOn'] ?? null)) {
                throw new DomainException('invalid_identity');
            }
            if ($year['workspaceId'] !== $workspaceId) {
                throw new DomainException('cross_workspace');
            }
            if ($year['id'] < 1) {
                throw new DomainException('invalid_identity');
            }
            if (isset($ids[$year['id']])) {
                throw new DomainException('duplicate_identity');
            }
            $ids[$year['id']] = true;
            self::assertRange($year['startsOn'], $year['endsOn']);
        }
        $sorted = array_values($years);
        usort($sorted, static fn (array $a, array $b): int => [$a['startsOn'], $a['endsOn']] <=> [$b['startsOn'], $b['endsOn']]);
        for ($i = 1; $i < count($sorted); $i++) {
            $next = self::nextDay($sorted[$i - 1]['endsOn']);
            if ($next === null || $sorted[$i]['startsOn'] < $next) {
                throw new DomainException('overlap');
            }
            if ($requireContiguous && $sorted[$i]['startsOn'] > $next) {
                throw new DomainException('gap');
            }
        }
        return $sorted;
    }

    /**
     * Resolve the single period containing an effective date, or null.
     *
     * @param list<FiscalPeriodDefinition> $periods Already validated, one workspace.
     */
    public static function containing(array $periods, string $date): ?self {
        self::assertDate($date);
        foreach ($periods as $period) {
            if ($period->contains($date)) {
                return $period;
            }
        }
        return null;
    }

    private static function assertRange(string $startsOn, string $endsOn): void {
        self::assertDate($startsOn);
        self::assertDate($endsOn);
        if ($startsOn > $endsOn) {
            throw new DomainException('invalid_range');
        }
    }

    private static function assertDate(string $date): void {
        if (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $date, $m) !== 1
            || (int)$m[1] < 1 || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            throw new DomainException('invalid_date');
        }
    }

    /** Null at the last representable date (9999-12-31): nothing can follow it. */
    private static function nextDay(string $date): ?string {
        if ($date === '9999-12-31') {
            return null;
        }
        return (new DateTimeImmutable($date . ' 00:00:00 UTC'))->modify('+1 day')->format('Y-m-d');
    }
}
