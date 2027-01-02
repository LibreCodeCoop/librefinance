<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Accounting;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\JournalEntryLines;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JournalEntryLinesTest extends TestCase {
    /** @return array<string,mixed> */
    private static function line(mixed $account, mixed $debit, mixed $credit = 0): array {
        return ['accountId' => $account, 'debitMinor' => $debit, 'creditMinor' => $credit];
    }

    public function testDebitsArePositiveAndEqualTheCredits(): void {
        self::assertSame([300, 45, -345], array_column(JournalEntryLines::legs(
            [self::line(1, 300), self::line(2, 45), self::line(3, 0, 345)]), 'functionalMinor'));
        // The same account may appear twice, on both sides.
        self::assertSame([1, 1], array_column(JournalEntryLines::legs([self::line(1, 5), self::line(1, 0, 5)]), 'accountId'));
    }

    /** @return iterable<string,array{array<array-key,mixed>,string}> */
    public static function refused(): iterable {
        yield 'one line' => [[self::line(1, 5)], 'invalid_entry_lines'];
        yield 'too many' => [array_fill(0, JournalEntryLines::MAX_LINES + 1, self::line(1, 5)), 'invalid_entry_lines'];
        yield 'not a list' => [['a' => self::line(1, 5), 'b' => self::line(2, 0, 5)], 'invalid_entry_lines'];
        yield 'one cent apart' => [[self::line(1, 100), self::line(2, 0, 99)], 'entry_not_balanced'];
        yield 'empty line' => [[self::line(1, 5), self::line(2, 0, 5), self::line(3, 0)], 'invalid_entry_line'];
        yield 'both sides' => [[self::line(1, 5, 5), self::line(2, 0, 5)], 'invalid_entry_line'];
        yield 'negative' => [[self::line(1, -5), self::line(2, 0, -5)], 'invalid_entry_line'];
        yield 'fraction' => [[self::line(1, 5.0), self::line(2, 0, 5)], 'invalid_entry_line'];
        yield 'too large' => [[self::line(1, JournalEntryLines::MAX_MINOR + 1), self::line(2, 0, 5)], 'invalid_entry_line'];
        yield 'no account' => [[self::line(null, 5), self::line(2, 0, 5)], 'invalid_entry_line'];
        yield 'text' => [['5', '6'], 'invalid_entry_line'];
    }

    /** @param array<array-key,mixed> $lines */
    #[DataProvider('refused')]
    public function testRefusesWhatIsNotAnEntry(array $lines, string $code): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($code);
        JournalEntryLines::legs($lines);
    }

    public function testATemplateMayLeaveAmountsOpen(): void {
        $lines = [['accountId' => 1, 'side' => 'debit'], ['accountId' => 2, 'side' => 'credit', 'amountMinor' => 700]];
        self::assertSame([['accountId' => 1, 'side' => 'debit', 'amountMinor' => 0], ['accountId' => 2, 'side' => 'credit', 'amountMinor' => 700]],
            JournalEntryLines::template($lines));
        $this->expectExceptionMessage('invalid_entry_line');
        JournalEntryLines::template([['accountId' => 1, 'side' => 'left'], ['accountId' => 2, 'side' => 'credit']]);
    }
}
