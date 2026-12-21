<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Reports;

use DomainException;
use OCA\LibreFinance\Domain\Reports\ProjectedCashFlowService;
use PHPUnit\Framework\TestCase;

final class ProjectedCashFlowServiceTest extends TestCase {
    private static function row(string $source, int $id, string $direction, string $dueOn, int $open,
        string $currency = 'BRL'): array {
        return ['source' => $source, 'id' => $id, 'direction' => $direction, 'reference' => 'R' . $id,
            'description' => '', 'contactId' => null, 'dueOn' => $dueOn, 'openMinor' => $open,
            'currency' => $currency];
    }

    public function testScheduledRecurrencesAreReportedApartAndJoinTheBalance(): void {
        $rows = [
            self::row('title', 1, 'receivable', '2027-01-10', 1000),
            self::row('scheduled', 2, 'receivable', '2027-01-10', 500),
            self::row('scheduled', 3, 'payable', '2027-02-05', 300),
        ];
        $r = ProjectedCashFlowService::aggregate($rows, '2026-12-19',
            ProjectedCashFlowService::monthKeys('2026-12-19', 3), 0, 'BRL');
        [, $jan, $feb] = $r['months'];
        self::assertSame([1000, 500, 1500, 1500], [$jan['receivableMinor'], $jan['scheduledReceivableMinor'],
            $jan['inflowMinor'], $jan['balanceMinor']]);
        self::assertSame([300, 300, 1200], [$feb['scheduledPayableMinor'], $feb['outflowMinor'], $feb['balanceMinor']]);
        self::assertSame(['scheduled', 'title'], [$r['items'][0]['source'], $r['items'][1]['source']]);
    }

    public function testMonthKeysCrossTheYear(): void {
        self::assertSame(['2026-12', '2027-01', '2027-02'],
            ProjectedCashFlowService::monthKeys('2026-12-19', 3));
        self::assertSame(['2027-01'], ProjectedCashFlowService::monthKeys('2027-01-31', 1));
    }

    public function testAggregatesByDueMonthWithDraftsApartAndOverdueOutOfBalance(): void {
        $rows = [
            self::row('title', 1, 'receivable', '2026-12-20', 10000),
            self::row('title', 2, 'receivable', '2027-01-15', 15000),
            self::row('title', 3, 'receivable', '2026-11-30', 3000),   // overdue
            self::row('title', 4, 'payable', '2027-01-05', 7000),
            self::row('draft', 5, 'payable', '2027-01-20', 1000),
            self::row('draft', 6, 'receivable', '2027-02-10', 5000),
            self::row('draft', 7, 'receivable', '2018-04-09', 900),    // stale draft: overdue
            self::row('title', 8, 'receivable', '2026-12-19', 100),    // due today: not overdue
            self::row('title', 9, 'receivable', '2027-01-02', 400, 'USD'),
            self::row('title', 10, 'payable', '2027-01-03', 0),        // nothing left to pay
        ];
        $r = ProjectedCashFlowService::aggregate($rows, '2026-12-19',
            ProjectedCashFlowService::monthKeys('2026-12-19', 3), 10000, 'BRL');

        self::assertSame(10000, $r['openingMinor']);
        self::assertSame(['receivableMinor' => 3000, 'payableMinor' => 0,
            'draftReceivableMinor' => 900, 'draftPayableMinor' => 0,
            'scheduledReceivableMinor' => 0, 'scheduledPayableMinor' => 0, 'count' => 2], $r['overdue']);
        [$dec, $jan, $feb] = $r['months'];
        self::assertSame(['2026-12', 10100, 0, 10100, 20100],
            [$dec['month'], $dec['inflowMinor'], $dec['outflowMinor'], $dec['netMinor'], $dec['balanceMinor']]);
        self::assertSame([15000, 7000, 0, 1000, 7000, 27100],
            [$jan['receivableMinor'], $jan['payableMinor'], $jan['draftReceivableMinor'],
                $jan['draftPayableMinor'], $jan['netMinor'], $jan['balanceMinor']]);
        self::assertSame([0, 5000, 5000, 32100],
            [$feb['receivableMinor'], $feb['draftReceivableMinor'], $feb['netMinor'], $feb['balanceMinor']]);
        self::assertSame(30100, $r['inflowMinor']);
        self::assertSame(8000, $r['outflowMinor']);
        self::assertSame(32100, $r['closingMinor']);
        self::assertSame(1, $r['otherCurrencyCount']);
        self::assertCount(8, $r['items']);
        self::assertSame([7, 'overdue'], [$r['items'][0]['id'], $r['items'][0]['period']]);
        self::assertSame('2027-02', end($r['items'])['period']);
    }

    public function testSeparateOverdueTotalsWinOverTheListedOverdueRows(): void {
        $rows = [
            self::row('title', 1, 'receivable', '2026-11-30', 3000),   // listed overdue row
            self::row('title', 2, 'payable', '2026-12-20', 400),
        ];
        $totals = [
            ['source' => 'title', 'direction' => 'receivable', 'currency' => 'BRL', 'count' => 7, 'openMinor' => 9000],
            ['source' => 'draft', 'direction' => 'payable', 'currency' => 'BRL', 'count' => 2, 'openMinor' => 150],
            ['source' => 'title', 'direction' => 'payable', 'currency' => 'USD', 'count' => 1, 'openMinor' => 50],
        ];
        $r = ProjectedCashFlowService::aggregate($rows, '2026-12-19', ['2026-12'], 1000, 'BRL', $totals);
        self::assertSame(['receivableMinor' => 9000, 'payableMinor' => 0,
            'draftReceivableMinor' => 0, 'draftPayableMinor' => 150,
            'scheduledReceivableMinor' => 0, 'scheduledPayableMinor' => 0, 'count' => 9], $r['overdue']);
        self::assertSame(600, $r['closingMinor']);
        self::assertSame(['overdue', '2026-12'], array_column($r['items'], 'period'));
    }

    public function testItemsBeyondTheHorizonAreIgnored(): void {
        $r = ProjectedCashFlowService::aggregate([self::row('title', 1, 'payable', '2027-06-01', 500)],
            '2026-12-19', ProjectedCashFlowService::monthKeys('2026-12-19', 2), 0, 'BRL');
        self::assertSame(0, $r['closingMinor']);
        self::assertSame([], $r['items']);
    }

    public function testOverflowIsAnError(): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('money_overflow');
        ProjectedCashFlowService::aggregate([self::row('title', 1, 'receivable', '2026-12-20', 10)],
            '2026-12-19', ['2026-12'], PHP_INT_MAX, 'BRL');
    }
}
