<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use OCA\LibreFinance\Service\FinancialTasksService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FinancialTasksServiceTest extends TestCase {
    public function testApprovalsTakeAtMostHalfWhileTitlesWait(): void {
        self::assertSame(['a1', 'a2', 't1', 't2'],
            FinancialTasksService::prioritize(['a1', 'a2', 'a3', 'a4'], ['t1', 't2', 't3', 't4'], 4));
    }

    public function testApprovalsFillTheRoomThatTitlesLeave(): void {
        self::assertSame(['a1', 'a2', 'a3', 't1'], FinancialTasksService::prioritize(['a1', 'a2', 'a3', 'a4'], ['t1'], 4));
        self::assertSame(['t1', 't2'], FinancialTasksService::prioritize([], ['t1', 't2', 't3'], 2));
    }

    /** @return iterable<string,array{string}> */
    public static function unusable(): iterable {
        yield 'never saved' => [''];
        yield 'not json' => ['{'];
        yield 'not an object' => ['7'];
        yield 'wrong types' => ['{"spaceIds":"1","showAmounts":1,"daysAhead":"7"}'];
    }

    #[DataProvider('unusable')]
    public function testAnUnusableChoiceShowsNothingAndHidesAmounts(string $json): void {
        self::assertSame(['spaceIds' => [], 'showAmounts' => false, 'daysAhead' => 7], FinancialTasksService::decode($json));
    }

    public function testAStoredChoiceIsReadBack(): void {
        self::assertSame(['spaceIds' => [3, 5], 'showAmounts' => true, 'daysAhead' => 15],
            FinancialTasksService::decode('{"spaceIds":[3,"4",-1,5],"showAmounts":true,"daysAhead":15}'));
    }
}
