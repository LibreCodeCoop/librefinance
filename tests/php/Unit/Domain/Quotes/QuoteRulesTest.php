<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Quotes;

use OCA\LibreFinance\Domain\Quotes\QuoteRules;
use PHPUnit\Framework\TestCase;

final class QuoteRulesTest extends TestCase {
    public function testOnlyASentQuoteExpiresAndOnlyAfterItsLastDay(): void {
        self::assertSame('sent', QuoteRules::state('sent', '2027-01-10', '2027-01-10'));
        self::assertSame('expired', QuoteRules::state('sent', '2027-01-10', '2027-01-11'));
        foreach (['draft', 'accepted', 'declined', 'cancelled'] as $status) {
            self::assertSame($status, QuoteRules::state($status, '2027-01-10', '2027-01-11'));
        }
    }

    public function testEachStateAllowsOnlyItsActions(): void {
        self::assertSame(['edit', 'send', 'cancel'], QuoteRules::actions('draft'));
        self::assertSame(['answer', 'link', 'revise', 'cancel'], QuoteRules::actions('sent'));
        self::assertSame(['revise', 'cancel'], QuoteRules::actions('expired'));
        self::assertSame(['cancel', 'convert'], QuoteRules::actions('accepted'));
        self::assertSame(['revise', 'cancel'], QuoteRules::actions('declined'));
        self::assertSame([], QuoteRules::actions('cancelled'));
    }

    public function testAnExpiredQuoteSaysSo(): void {
        $this->expectExceptionMessage('quote_expired');
        QuoteRules::assertAllowed('answer', 'expired');
    }

    public function testLinesTakeOnlyTheFieldsOfAnInvoice(): void {
        $line = ['description' => 'x', 'quantity' => 1, 'unitPriceMinor' => 1, 'taxRuleId' => null];
        self::assertSame([$line], QuoteRules::lines([$line]));
        self::assertSame([$line], QuoteRules::lines([['description' => str_repeat(' ', 5000) . 'x'] + $line]));
        foreach ([[], [$line + ['recordedWithholdings' => []]], ['x' => $line], array_fill(0, QuoteRules::MAX_LINES + 1, $line),
            [['description' => ['x']] + $line], [['description' => ' '] + $line], [['description' => str_repeat('x', 256)] + $line]] as $lines) {
            try {
                QuoteRules::lines($lines);
                self::fail('accepted');
            } catch (\DomainException $e) {
                self::assertSame('invalid_invoice_lines', $e->getMessage());
            }
        }
    }

    public function testTextIsTrimmedAndBounded(): void {
        self::assertNull(QuoteRules::text('  ', 10));
        self::assertSame("a\nb", QuoteRules::text("a\r\nb ", 10, true));
        foreach ([["a\nb", 10, false], ["a\0b", 10, true], ['abc', 2, true]] as [$text, $limit, $breaks]) {
            try {
                QuoteRules::text($text, $limit, $breaks);
                self::fail('accepted');
            } catch (\DomainException $e) {
                self::assertSame('invalid_quote_text', $e->getMessage());
            }
        }
    }
}
