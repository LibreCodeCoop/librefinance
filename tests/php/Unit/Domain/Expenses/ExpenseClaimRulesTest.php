<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Expenses;

use DomainException;
use OCA\LibreFinance\Domain\Expenses\ExpenseClaimRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExpenseClaimRulesTest extends TestCase {
    private const TODAY = '2027-03-10';
    private const ITEM = ['spentOn' => '2027-03-10', 'description' => ' Taxi ', 'amountMinor' => 2550, 'fileId' => 9];

    private static function claim(array $in = []): array {
        return ExpenseClaimRules::claim($in + ['kind' => 'expense', 'title' => ' Visit ', 'notes' => ' ',
            'items' => [self::ITEM, ['amountMinor' => 1, 'fileId' => null] + self::ITEM]], self::TODAY);
    }

    public function testTheTotalOfAnExpenseIsTheSumOfItsItems(): void {
        $claim = self::claim(['amountMinor' => 999999]);
        self::assertSame(2551, $claim['totalMinor']);
        self::assertSame('Visit', $claim['title']);
        self::assertNull($claim['notes']);
        self::assertNull($claim['advanceId']);
        self::assertSame(['Taxi', 9, null],
            [$claim['items'][0]['description'], $claim['items'][0]['fileId'], $claim['items'][1]['fileId']]);
    }

    public function testAnAdvanceHasAnAmountAndNoItems(): void {
        $claim = self::claim(['kind' => 'advance', 'items' => [], 'amountMinor' => 50000]);
        self::assertSame([50000, []], [$claim['totalMinor'], $claim['items']]);
    }

    /** @return array<string,array{array<string,mixed>,string}> */
    public static function refused(): array {
        return [
            'unknown kind' => [['kind' => 'travel'], 'invalid_expense_claim'],
            'no title' => [['title' => ' '], 'invalid_expense_claim'],
            'an advance on an advance' => [['kind' => 'advance', 'items' => [], 'amountMinor' => 1, 'advanceId' => 3], 'invalid_expense_claim'],
            'an advance with items' => [['kind' => 'advance', 'amountMinor' => 1], 'invalid_expense_claim'],
            'an advance without amount' => [['kind' => 'advance', 'items' => []], 'invalid_amount'],
            'no items' => [['items' => []], 'invalid_expense_item'],
            'too many items' => [['items' => array_fill(0, 51, self::ITEM)], 'invalid_expense_item'],
            'an item without description' => [['items' => [['description' => ''] + self::ITEM]], 'invalid_expense_item'],
            'a future expense' => [['items' => [['spentOn' => '2027-03-11'] + self::ITEM]], 'invalid_expense_date'],
            'an impossible date' => [['items' => [['spentOn' => '2027-02-30'] + self::ITEM]], 'invalid_expense_date'],
            'a zero amount' => [['items' => [['amountMinor' => 0] + self::ITEM]], 'invalid_amount'],
            'an amount with decimals' => [['items' => [['amountMinor' => 1.5] + self::ITEM]], 'invalid_amount'],
            'a file that is not a number' => [['items' => [['fileId' => '../x'] + self::ITEM]], 'receipt_not_found'],
        ];
    }

    /** @param array<string,mixed> $in */
    #[DataProvider('refused')]
    public function testInvalidClaimsAreRefused(array $in, string $error): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($error);
        self::claim($in);
    }

    /** @return array<string,array{int,int,int,int,int}> */
    public static function coverage(): array {
        return [
            'the advance pays everything' => [300, 1000, 0, 0, 300],
            'the advance pays a part' => [300, 1000, 800, 0, 200],
            'an advance not paid out covers nothing' => [300, 0, 0, 0, 0],
            'a partly paid advance covers what was paid' => [300, 250, 100, 0, 150],
            'a returned advance covers nothing' => [300, 1000, 400, 600, 0],
            'never a negative cover' => [300, 100, 200, 0, 0],
        ];
    }

    #[DataProvider('coverage')]
    public function testAnAdvanceCoversOnlyWhatWasPaidAndNotAccountedFor(int $total, int $paid, int $applied, int $returned, int $covered): void {
        self::assertSame($covered, ExpenseClaimRules::covered($total, $paid, $applied, $returned));
    }
}
