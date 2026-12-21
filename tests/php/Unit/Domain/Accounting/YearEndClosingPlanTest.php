<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Accounting;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\YearEndClosingPlan;
use PHPUnit\Framework\TestCase;

final class YearEndClosingPlanTest extends TestCase {
    /** Revenue 10000.00 (credit), expenses 7000.01 (debit): surplus 2999.99. */
    private const RESULTS = [
        ['accountId' => 1, 'currentMinor' => -1000000, 'baseMinor' => -1000000],
        ['accountId' => 2, 'currentMinor' => 700001, 'baseMinor' => 700001],
    ];

    /** @param array{resultLegs:list<array{accountId:int,amountMinor:int}>,shares:list<array{amountMinor:int}>,remainderMinor:int} $plan */
    private static function assertBalanced(array $plan): void {
        $sum = $plan['remainderMinor'];
        foreach ($plan['resultLegs'] as $leg) {
            $sum += $leg['amountMinor'];
        }
        foreach ($plan['shares'] as $share) {
            $sum += $share['amountMinor'];
        }
        self::assertSame(0, $sum);
    }

    public function testSurplusGoesToTheRemainderWithoutRules(): void {
        $plan = YearEndClosingPlan::compute(self::RESULTS, [], 99);
        self::assertSame(299999, $plan['netResultMinor']);
        self::assertSame([['accountId' => 1, 'amountMinor' => 1000000], ['accountId' => 2, 'amountMinor' => -700001]], $plan['resultLegs']);
        self::assertSame(-299999, $plan['remainderMinor']);
        self::assertTrue($plan['final']);
        self::assertBalanced($plan);
    }

    public function testRulesTakeRoundedDownSharesOfASurplus(): void {
        $plan = YearEndClosingPlan::compute(self::RESULTS, [
            ['accountId' => 10, 'basisPoints' => 1000, 'postedMinor' => 0],
            ['accountId' => 11, 'basisPoints' => 500, 'postedMinor' => 0],
        ], 97);
        // 10% of 299999 = 29999.9 -> 29999; 5% = 14999.95 -> 14999.
        self::assertSame([29999, 14999], array_column($plan['shares'], 'targetMinor'));
        self::assertSame([-29999, -14999], array_column($plan['shares'], 'amountMinor'));
        self::assertSame(-(299999 - 29999 - 14999), $plan['remainderMinor']);
        self::assertBalanced($plan);
    }

    public function testALossGoesEntirelyToTheRemainder(): void {
        $plan = YearEndClosingPlan::compute([
            ['accountId' => 1, 'currentMinor' => -100, 'baseMinor' => -100],
            ['accountId' => 2, 'currentMinor' => 350, 'baseMinor' => 350],
        ], [['accountId' => 10, 'basisPoints' => 1000, 'postedMinor' => 0]], 98);
        self::assertSame(-250, $plan['netResultMinor']);
        self::assertSame([0], array_column($plan['shares'], 'amountMinor'));
        self::assertSame(250, $plan['remainderMinor']);
        self::assertBalanced($plan);
    }

    public function testAComplementaryClosingPostsOnlyTheDifference(): void {
        // A first closing zeroed both accounts and allocated 10% of 299999; then a late expense of 99.99.
        $plan = YearEndClosingPlan::compute([
            ['accountId' => 1, 'currentMinor' => 0, 'baseMinor' => -1000000],
            ['accountId' => 2, 'currentMinor' => 9999, 'baseMinor' => 710000],
        ], [['accountId' => 10, 'basisPoints' => 1000, 'postedMinor' => -29999]], 98);
        self::assertSame(290000, $plan['netResultMinor']);
        self::assertSame([['accountId' => 2, 'amountMinor' => -9999]], $plan['resultLegs']);
        // New target 29000, already 29999 credited: debit 999 back.
        self::assertSame([999], array_column($plan['shares'], 'amountMinor'));
        self::assertSame(29999, $plan['shares'][0]['postedMinor']);
        self::assertBalanced($plan);
    }

    public function testNothingLeftToClose(): void {
        $plan = YearEndClosingPlan::compute([
            ['accountId' => 1, 'currentMinor' => 0, 'baseMinor' => -500],
        ], [['accountId' => 10, 'basisPoints' => 1000, 'postedMinor' => -50]], 98);
        self::assertSame([], $plan['resultLegs']);
        self::assertSame([0], array_column($plan['shares'], 'amountMinor'));
        self::assertSame(0, $plan['remainderMinor']);
    }

    public function testLargeChartsCloseInStepsWithTheAllocationLast(): void {
        $results = [];
        for ($i = 1; $i <= 5; $i++) {
            $results[] = ['accountId' => $i, 'currentMinor' => -100, 'baseMinor' => -100];
        }
        $rules = [['accountId' => 10, 'basisPoints' => 1000, 'postedMinor' => 0]];
        $first = YearEndClosingPlan::compute($results, $rules, 3);
        self::assertSame(2, $first['remaining']);
        self::assertFalse($first['final']);
        self::assertSame([], $first['shares']);
        self::assertSame(-300, $first['remainderMinor']);
        self::assertBalanced($first);
        // After the first step accounts 1-3 are zero; the second step closes 4-5 and allocates on the whole year.
        foreach ([0, 1, 2] as $i) {
            $results[$i]['currentMinor'] = 0;
        }
        $last = YearEndClosingPlan::compute($results, $rules, 3);
        self::assertTrue($last['final']);
        self::assertSame(500, $last['netResultMinor']);
        self::assertSame([-50], array_column($last['shares'], 'amountMinor'));
        self::assertSame(-150, $last['remainderMinor']);
        self::assertBalanced($last);
    }

    public function testShareIsExactForLargeAmounts(): void {
        self::assertSame(899999999999999, YearEndClosingPlan::share(8999999999999999, 1000));
        self::assertSame(0, YearEndClosingPlan::share(9, 1000));
        self::assertSame(0, YearEndClosingPlan::share(-1000, 1000));
        self::assertSame(1000, YearEndClosingPlan::share(1000, 10000));
    }

    public function testRejectsInvalidBasisPoints(): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_closing_rule');
        YearEndClosingPlan::share(100, 0);
    }
}
