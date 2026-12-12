<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Reports;

use DomainException;
use OCA\LibreFinance\Domain\Reports\MemberEquityReportService;
use PHPUnit\Framework\TestCase;

/**
 * Independent hand-calculated synthetic fixtures for the pure aggregation. Amounts are
 * the credit-positive effect on member equity in minor units: integralization and
 * retention positive, refund negative. Database-backed behavior (company isolation,
 * permission denial, drill-down, installed schema) runs in
 * tests/integration/domains/reports-general-ledger.php.
 */
final class MemberEquityReportServiceTest extends TestCase {
    private static int $next = 0;

    /** @return array<string,mixed> */
    private static function row(int $contact, int $month, string $class, string $origin, ?int $amount,
        ?string $problem = null, string $name = ''): array {
        ++self::$next;
        return [
            'attributionId' => self::$next, 'postingId' => 100 + self::$next, 'journalId' => 10 + self::$next,
            'date' => '2026-' . sprintf('%02d', max(1, min(12, $month))) . '-15', 'memo' => 'synthetic',
            'contactId' => $contact, 'contactName' => $name !== '' ? $name : 'Member ' . $contact,
            'year' => 2026, 'month' => $month, 'classification' => $class, 'origin' => $origin,
            'evidenceId' => 'ev' . self::$next, 'equityMinor' => $amount, 'problem' => $problem,
        ];
    }

    private static function member(array $result, int $contactId): array {
        foreach ($result['members'] as $member) {
            if ($member['contactId'] === $contactId) {
                return $member;
            }
        }
        self::fail('member ' . $contactId . ' missing');
    }

    /**
     * Ana (1): Jan capital 10000 + 2500 = 12500; Feb reserve 300.
     * Bob (2): Jan capital refund -4000; Feb reserve 700.
     * Capital total 8500, reserve total 1000; Jan capital 12500 - 4000 = 8500; Feb reserve 1000.
     */
    public function testRowMemberAndPeriodTotalsAreCentExactWithSigns(): void {
        $result = MemberEquityReportService::aggregate([
            self::row(1, 1, 'capital', 'production', 10000, null, 'Ana'),
            self::row(1, 1, 'capital', 'production', 2500, null, 'Ana'),
            self::row(1, 2, 'reserve', 'production', 300, null, 'Ana'),
            self::row(2, 1, 'capital', 'production', -4000, null, 'Bob'),
            self::row(2, 2, 'reserve', 'production', 700, null, 'Bob'),
        ]);
        $ana = self::member($result, 1);
        $bob = self::member($result, 2);
        self::assertSame(['12500', '300'], [$ana['capitalMinor'], $ana['reserveMinor']]);
        self::assertSame(['-4000', '700'], [$bob['capitalMinor'], $bob['reserveMinor']]);
        self::assertSame(8500, $result['capital']);
        self::assertSame(1000, $result['reserve']);
        self::assertSame(['month' => 1, 'capitalMinor' => '8500', 'reserveMinor' => '0'], $result['months'][0]);
        self::assertSame(['month' => 2, 'capitalMinor' => '0', 'reserveMinor' => '1000'], $result['months'][1]);
        self::assertSame(['Ana', 'Bob'], array_column($result['members'], 'name'));
        // Member totals, month totals and the grand total agree.
        $members = array_sum(array_map(static fn(array $m): int => (int)$m['capitalMinor'], $result['members']));
        $months = array_sum(array_map(static fn(array $m): int => (int)$m['capitalMinor'], $result['months']));
        self::assertSame([8500, 8500], [$members, $months]);
        self::assertSame(5, count(array_filter($result['rows'], static fn(array $r): bool => $r['counted'])));
        self::assertSame([], $result['unresolved']);
    }

    /**
     * Same member, month and class. March: production 1000 wins over annual 1800 (difference 800,
     * one superseded row, no double counting). April: only annual rows 600 + 400 count in full.
     */
    public function testProductionSourceTakesPriorityOverAnnualWithoutDoubleCounting(): void {
        $result = MemberEquityReportService::aggregate([
            self::row(1, 3, 'reserve', 'annual', 1800),
            self::row(1, 3, 'reserve', 'production', 1000),
            self::row(1, 4, 'reserve', 'annual', 600),
            self::row(1, 4, 'reserve', 'annual', 400),
            // A different classification of the same month is a separate group, not an overlap.
            self::row(1, 3, 'capital', 'annual', 50),
        ]);
        self::assertSame(2000, $result['reserve']);
        self::assertSame(50, $result['capital']);
        self::assertSame(1, $result['supersededAnnualCount']);
        self::assertSame(800, $result['overlapDifference']);
        $counted = array_column(array_filter($result['rows'], static fn(array $r): bool => $r['counted']), 'equityMinor');
        self::assertSame(['1000', '600', '400', '50'], array_values($counted));
        self::assertFalse($result['rows'][0]['counted']);
    }

    public function testUnverifiedAttributionIsUnresolvedNeverCountedOrZero(): void {
        $result = MemberEquityReportService::aggregate([
            self::row(1, 1, 'capital', 'production', 1000),
            self::row(1, 1, 'capital', 'production', 777, 'evidence_unavailable'),
            self::row(1, 1, 'capital', 'production', null, 'posting_unavailable'),
            self::row(1, 13, 'capital', 'production', 5),
            self::row(1, 2, 'other', 'production', 5),
            self::row(1, 2, 'capital', 'manual', 5),
            self::row(1, 2, 'capital', 'production', null),
        ]);
        self::assertSame(1000, $result['capital']);
        self::assertSame(1000, (int)self::member($result, 1)['capitalMinor']);
        self::assertSame(['evidence_unavailable', 'posting_unavailable', 'invalid_attribution',
            'invalid_attribution', 'invalid_attribution', 'invalid_attribution'],
            array_column($result['unresolved'], 'reason'));
        // An unavailable amount stays null, an unverified one keeps its recorded value for audit.
        self::assertSame(['777', null, '5', '5', '5', null], array_column($result['unresolved'], 'amountMinor'));
        self::assertSame(1, count(array_filter($result['rows'], static fn(array $r): bool => $r['counted'])));
    }

    /**
     * Unresolved rows keep input order (the order attribute ids were read) and their reasons; a revoked
     * evidence row and a currency-mismatched row never reach the member, month or grand totals.
     */
    public function testEvidenceUnavailableAndCurrencyMismatchKeepOrderAndAreExcludedFromTotals(): void {
        $result = MemberEquityReportService::aggregate([
            self::row(1, 1, 'capital', 'production', 1000),
            self::row(1, 1, 'capital', 'production', 2000, 'evidence_unavailable'),
            self::row(1, 1, 'capital', 'production', 4000, 'currency_mismatch'),
            self::row(1, 1, 'reserve', 'production', 300),
            self::row(1, 1, 'reserve', 'annual', 900, 'evidence_unavailable'),
        ]);
        self::assertSame(['evidence_unavailable', 'currency_mismatch', 'evidence_unavailable'],
            array_column($result['unresolved'], 'reason'));
        self::assertSame(['2000', '4000', '900'], array_column($result['unresolved'], 'amountMinor'));
        self::assertSame([1000, 300], [$result['capital'], $result['reserve']]);
        $member = self::member($result, 1);
        self::assertSame(['1000', '300'], [$member['capitalMinor'], $member['reserveMinor']]);
        self::assertSame(['1000', '300'], [$result['months'][0]['capitalMinor'], $result['months'][0]['reserveMinor']]);
        // The unresolved annual row does not supersede nor overlap anything.
        self::assertSame([0, 0], [$result['supersededAnnualCount'], $result['overlapDifference']]);
        self::assertSame([true, false, false, true, false], array_column($result['rows'], 'counted'));
    }

    public function testMembersWithOnlyUnresolvedRowsAreNotInventedAsZeroTotals(): void {
        $result = MemberEquityReportService::aggregate([
            self::row(9, 5, 'capital', 'production', 100, 'not_equity_account'),
        ]);
        self::assertSame([], $result['members']);
        self::assertSame([0, 0], [$result['capital'], $result['reserve']]);
        self::assertSame(1, count($result['unresolved']));
    }

    public function testSameNameDistinctContactsAreNeverMerged(): void {
        $result = MemberEquityReportService::aggregate([
            self::row(1, 1, 'capital', 'production', 125, null, 'Same'),
            self::row(2, 1, 'capital', 'production', 275, null, 'Same'),
        ]);
        self::assertCount(2, $result['members']);
        self::assertSame(['125', '275'], array_column($result['members'], 'capitalMinor'));
        self::assertSame(400, $result['capital']);
    }

    public function testOverflowIsRejectedNotWrapped(): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('money_overflow');
        MemberEquityReportService::aggregate([
            self::row(1, 1, 'capital', 'production', PHP_INT_MAX),
            self::row(1, 1, 'capital', 'production', 1),
        ]);
    }

    public function testEmptyYearHasTwelveZeroMonthsAndNoMembers(): void {
        $result = MemberEquityReportService::aggregate([]);
        self::assertCount(12, $result['months']);
        self::assertSame([], $result['members']);
        self::assertSame([], $result['rows']);
    }
}
