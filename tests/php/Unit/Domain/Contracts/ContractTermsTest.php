<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Contracts;

use DomainException;
use OCA\LibreFinance\Domain\Contracts\ContractTerms;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContractTermsTest extends TestCase {
    private const LINES = [['description' => 'Retainer', 'quantity' => 2, 'unitPriceMinor' => 10050, 'taxRuleId' => null]];

    private static function details(array $in = []): array {
        return ContractTerms::details($in + ['kind' => 'customer', 'number' => ' 1/2027 ', 'title' => 'Support',
            'contactId' => 7, 'startsOn' => '2027-01-01', 'endsOn' => '2027-12-31', 'renewal' => 'manual', 'noticeDays' => 30]);
    }

    public function testDetailsAreTrimmedAndEmptyTextsAreNull(): void {
        $details = self::details(['notes' => '  ', 'endsOn' => '']);
        self::assertSame('1/2027', $details['number']);
        self::assertNull($details['notes']);
        self::assertNull($details['endsOn']);
    }

    /** @return array<string,array{array<string,mixed>,string}> */
    public static function invalidDetails(): array {
        return ['kind' => [['kind' => 'partner'], 'invalid_contract'], 'number' => [['number' => ' '], 'invalid_contract'],
            'title' => [['title' => str_repeat('a', 201)], 'invalid_contract'],
            'notice' => [['noticeDays' => 731], 'invalid_contract'], 'renewal' => [['renewal' => 'always'], 'invalid_contract'],
            'date' => [['startsOn' => '2027-02-30'], 'invalid_date'],
            'period' => [['endsOn' => '2026-12-31'], 'invalid_contract_period']];
    }

    /** @param array<string,mixed> $in */
    #[DataProvider('invalidDetails')]
    public function testInvalidDetailsAreRefused(array $in, string $error): void {
        $this->expectExceptionMessage($error);
        $this->expectException(DomainException::class);
        self::details($in);
    }

    public function testBillingFollowsThePeriodOfTheContract(): void {
        $terms = ContractTerms::billing(['country' => 'br', 'lines' => self::LINES, 'dueDays' => 10], '2027-01-31', '2027-12-31');
        self::assertSame(['BR', '2027-01-31', 'monthly', 1, 10],
            [$terms['country'], $terms['firstIssueOn'], $terms['frequency'], $terms['interval'], $terms['dueDays']]);
        self::assertNull(ContractTerms::billing(null, '2027-01-31', null));
        $spec = ContractTerms::recurrence(self::details(['kind' => 'supplier']), $terms);
        self::assertSame(['bill', 'until', '2027-12-31', '2027-01-31'],
            [$spec['kind'], $spec['limitBy'], $spec['untilOn'], $spec['startOn']]);
        self::assertSame('never', ContractTerms::recurrence(self::details(['endsOn' => null]), $terms)['limitBy']);
        $this->expectExceptionMessage('invalid_contract_period');
        ContractTerms::billing(['firstIssueOn' => '2028-01-01', 'lines' => self::LINES], '2027-01-01', '2027-12-31');
    }

    /** @return array<string,array{string,int}> */
    public static function percentages(): array {
        // 10050 minor units with half away from zero.
        return ['whole' => ['10', 11055], 'index' => ['4.62', 10514], 'four places' => ['0.0049', 10050],
            'reduction' => ['-12.5', 8794], 'double' => ['100', 20100]];
    }

    #[DataProvider('percentages')]
    public function testAdjustmentRoundsEachUnitPriceExactly(string $percent, int $expected): void {
        $lines = ContractTerms::adjust(self::LINES, $percent);
        self::assertSame($expected, $lines[0]['unitPriceMinor']);
        self::assertSame(2, $lines[0]['quantity']);
    }

    public function testHalvesRoundAwayFromZeroAndDiscountsFollow(): void {
        $lines = ContractTerms::adjust([['unitPriceMinor' => 50, 'discountMinor' => 10], ['unitPriceMinor' => -50]], '5');
        self::assertSame([53, 11, -53], [$lines[0]['unitPriceMinor'], $lines[0]['discountMinor'], $lines[1]['unitPriceMinor']]);
    }

    /** @return list<array{string}> */
    public static function invalidPercentages(): array {
        return [['0'], ['-100'], ['1001'], ['4,62'], ['1.23456'], [''], ['1e2']];
    }

    #[DataProvider('invalidPercentages')]
    public function testInvalidPercentagesAreRefused(string $percent): void {
        $this->expectExceptionMessage('invalid_contract_percent');
        ContractTerms::adjust(self::LINES, $percent);
    }

    public function testAnAmountTooLargeToAdjustIsRefused(): void {
        $this->expectExceptionMessage('money_overflow');
        ContractTerms::adjust([['unitPriceMinor' => PHP_INT_MAX]], '1');
    }

    public function testNoticeDay(): void {
        self::assertSame('2027-12-01', ContractTerms::noticeOn('2027-12-31', 30));
        self::assertNull(ContractTerms::noticeOn(null, 30));
    }
}
