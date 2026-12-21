<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use DomainException;
use OCA\LibreFinance\Service\YearEndClosingService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class YearEndClosingServiceTest extends TestCase {
    public function testNormalizesRules(): void {
        self::assertSame(
            [['accountId' => 7, 'basisPoints' => 1000], ['accountId' => 8, 'basisPoints' => 9000]],
            YearEndClosingService::normalizeRules([['accountId' => 7, 'basisPoints' => 1000], ['basisPoints' => 9000, 'accountId' => 8]], 5),
        );
        self::assertSame([], YearEndClosingService::normalizeRules([], 5));
    }

    /** @return iterable<string, array{array<mixed>, int}> */
    public static function badRules(): iterable {
        yield 'no remainder' => [[], 0];
        yield 'not a list' => [['a' => ['accountId' => 7, 'basisPoints' => 1]], 5];
        yield 'extra field' => [[['accountId' => 7, 'basisPoints' => 1, 'x' => 1]], 5];
        yield 'string id' => [[['accountId' => '7', 'basisPoints' => 1]], 5];
        yield 'zero points' => [[['accountId' => 7, 'basisPoints' => 0]], 5];
        yield 'over 100%' => [[['accountId' => 7, 'basisPoints' => 6000], ['accountId' => 8, 'basisPoints' => 4001]], 5];
        yield 'duplicated account' => [[['accountId' => 7, 'basisPoints' => 1], ['accountId' => 7, 'basisPoints' => 1]], 5];
        yield 'remainder as rule' => [[['accountId' => 5, 'basisPoints' => 1]], 5];
        yield 'too many' => [array_map(static fn (int $i): array => ['accountId' => 10 + $i, 'basisPoints' => 1], range(1, 11)), 5];
    }

    /** @param array<mixed> $rules */
    #[DataProvider('badRules')]
    public function testRejectsInvalidRules(array $rules, int $remainder): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_closing_rule');
        YearEndClosingService::normalizeRules($rules, $remainder);
    }

    public function testJournalKeyFitsTheLedgerKeyFormat(): void {
        $key = YearEndClosingService::journalKey(123456789, str_repeat('ab', 32));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_.:-]{12,64}$/', $key);
        self::assertStringStartsWith('year-close:123456789:', $key);
    }
}
