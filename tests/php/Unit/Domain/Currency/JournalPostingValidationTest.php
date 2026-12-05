<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Currency;

use DomainException;
use OCA\LibreFinance\Domain\Currency\JournalPostingValidation as V;
use OCA\LibreFinance\Domain\Currency\RateQuote;
use PHPUnit\Framework\TestCase;

final class JournalPostingValidationTest extends TestCase {
    private static function brl(int $id, int $minor, array $extra = []): array {
        return array_replace([
            'accountId' => $id, 'spaceId' => 1, 'accountCurrency' => 'BRL', 'accountScale' => 2,
            'functionalMinor' => $minor, 'kind' => 'conversion',
        ], $extra);
    }

    private static function jpyQuote(string $date = '2026-01-10', int $space = 1): RateQuote {
        return new RateQuote($space, 'JPY', 'BRL', '0.0345', $date, 'manual', 'synthetic-jpy');
    }

    private static function kwdQuote(): RateQuote {
        return new RateQuote(1, 'KWD', 'BRL', '15.80', '2026-01-10', 'manual', 'synthetic-kwd');
    }

    private function expectRejection(array $legs, string $code, string $date = '2026-02-01'): void {
        try {
            V::validate(1, 'BRL', $date, $legs);
            self::fail('expected ' . $code);
        } catch (DomainException $e) {
            self::assertSame($code, $e->getMessage());
        }
    }

    public function testLegacyTwoLegBrl(): void {
        $r = V::validate(1, 'BRL', '2026-02-01', [self::brl(1, 12345), self::brl(2, -12345)]);
        self::assertSame(0, $r['functionalSum']);
        self::assertSame(2, $r['legCount']);
    }

    public function testForeignReceiptJpy(): void {
        $r = V::validate(1, 'BRL', '2026-02-01', [
            self::brl(1, 17250, ['accountCurrency' => 'JPY', 'accountScale' => 0,
                'originalCurrency' => 'JPY', 'originalScale' => 0, 'originalMinor' => 5000, 'quote' => self::jpyQuote()]),
            self::brl(2, -17250),
        ]);
        self::assertSame(2, $r['legCount']);
    }

    public function testPartialCollectionWithCarryingAllocation(): void {
        // 14000 - 13800 - 200 = 0; carrying leg is not a conversion of JPY 4000 at the settlement rate.
        $r = V::validate(1, 'BRL', '2026-02-01', [
            self::brl(1, 14000),
            self::brl(2, -13800, ['accountCurrency' => 'JPY', 'accountScale' => 0, 'kind' => 'allocation',
                'originalCurrency' => 'JPY', 'originalScale' => 0, 'originalMinor' => -4000,
                'quote' => self::jpyQuote(), 'evidence' => 'alloc-synthetic-1']),
            self::brl(3, -200, ['kind' => 'functional_only', 'reason' => 'realized difference', 'evidence' => 'settle-1']),
        ]);
        self::assertSame(3, $r['legCount']);
    }

    public function testKwdTransferWithFee(): void {
        // 19500 + 252 - 19505 - 247 = 0
        $r = V::validate(1, 'BRL', '2026-02-01', [
            self::brl(1, 19500),
            self::brl(2, 252),
            self::brl(3, -19505, ['accountCurrency' => 'KWD', 'accountScale' => 3,
                'originalCurrency' => 'KWD', 'originalScale' => 3, 'originalMinor' => -12345, 'quote' => self::kwdQuote()]),
            self::brl(4, -247, ['kind' => 'functional_only', 'reason' => 'realized difference', 'evidence' => 'xfer-1']),
        ]);
        self::assertSame(4, $r['legCount']);
    }

    public function testRejectsUnbalanced(): void {
        $this->expectRejection([self::brl(1, 100), self::brl(2, -99)], 'unbalanced_journal');
    }

    public function testRejectsOverflowAndZero(): void {
        $this->expectRejection([self::brl(1, V::MAX_MINOR + 1), self::brl(2, -V::MAX_MINOR - 1)], 'currency_amount_overflow');
        $this->expectRejection([self::brl(1, PHP_INT_MAX), self::brl(2, PHP_INT_MIN)], 'currency_amount_overflow');
        $this->expectRejection([self::brl(1, 0), self::brl(2, 0)], 'zero_amount_leg');
    }

    public function testRejectsLegCountAndShape(): void {
        $this->expectRejection([self::brl(1, 5)], 'invalid_journal_legs');
        $this->expectRejection(array_fill(0, V::MAX_LEGS + 1, self::brl(1, 0)), 'invalid_journal_legs');
        $this->expectRejection([self::brl(1, 5, ['extra' => 1]), self::brl(2, -5)], 'invalid_journal_leg');
        $this->expectRejection([self::brl(1, 5, ['kind' => 'other']), self::brl(2, -5)], 'unsupported_leg_kind');
        $this->expectRejection([self::brl(1, 5, ['accountId' => 0]), self::brl(2, -5)], 'invalid_account');
    }

    public function testRejectsForeignWorkspaceAccountAndQuote(): void {
        $this->expectRejection([self::brl(1, 5, ['spaceId' => 2]), self::brl(2, -5)], 'foreign_workspace_account');
        $legs = [self::brl(1, 17250, ['accountCurrency' => 'JPY', 'accountScale' => 0, 'originalCurrency' => 'JPY',
            'originalScale' => 0, 'originalMinor' => 5000, 'quote' => self::jpyQuote('2026-01-10', 2)]), self::brl(2, -17250)];
        $this->expectRejection($legs, 'foreign_workspace_quote');
    }

    public function testRejectsWrongQuote(): void {
        $base = ['accountCurrency' => 'JPY', 'accountScale' => 0, 'originalCurrency' => 'JPY', 'originalScale' => 0, 'originalMinor' => 5000];
        $this->expectRejection([self::brl(1, 17250, $base + ['quote' => self::kwdQuote()]), self::brl(2, -17250)], 'rate_pair_mismatch');
        $this->expectRejection([self::brl(1, 17250, $base + ['quote' => self::jpyQuote('2026-03-01')]), self::brl(2, -17250)], 'future_rate_quote');
        $this->expectRejection([self::brl(1, 17251, $base + ['quote' => self::jpyQuote()]), self::brl(2, -17251)], 'conversion_amount_mismatch');
        $this->expectRejection([self::brl(1, 17250, $base), self::brl(2, -17250)], 'missing_rate_quote');
        $this->expectRejection([self::brl(1, 5, ['quote' => self::jpyQuote()]), self::brl(2, -5)], 'unexpected_rate_quote');
    }

    public function testRejectsScaleAndUnknownMonetaryFacts(): void {
        $this->expectRejection([self::brl(1, 5, ['accountScale' => 3]), self::brl(2, -5)], 'invalid_currency_scale');
        $this->expectRejection([self::brl(1, 5, ['accountCurrency' => 'XXX']), self::brl(2, -5)], 'unsupported_currency');
        $this->expectRejection([self::brl(1, 5, ['accountCurrency' => 'JPY', 'accountScale' => 0]), self::brl(2, -5)], 'missing_original_amount');
        $this->expectRejection([self::brl(1, 5, ['kind' => 'functional_only', 'originalMinor' => 5]), self::brl(2, -5)], 'unexpected_original_amount');
        $this->expectRejection([self::brl(1, 5, ['kind' => 'functional_only']), self::brl(2, -5)], 'missing_reason');
        $orig = ['originalCurrency' => 'BRL', 'originalScale' => 2, 'originalMinor' => 5];
        $this->expectRejection([self::brl(1, 5, ['kind' => 'allocation'] + $orig), self::brl(2, -5)], 'missing_evidence');
    }

    public function testRejectsUnstorableLegText(): void {
        $this->expectRejection([self::brl(1, 5, ['reason' => 'alternative quote']), self::brl(2, -5)], 'unexpected_leg_text');
        $this->expectRejection([self::brl(1, 5, ['evidence' => 'ref-1']), self::brl(2, -5)], 'unexpected_leg_text');
        $r = V::validate(1, 'BRL', '2026-02-01', [self::brl(1, 5), self::brl(2, -5)]);
        self::assertSame(2, $r['legCount']);
    }

    public function testAllocationRequiresExplicitOriginalFacts(): void {
        $this->expectRejection([self::brl(1, 5, ['kind' => 'allocation', 'evidence' => 'alloc-1']), self::brl(2, -5)], 'missing_original_amount');
        $r = V::validate(1, 'BRL', '2026-02-01', [
            self::brl(1, 5, ['kind' => 'allocation', 'evidence' => 'alloc-1',
                'originalCurrency' => 'BRL', 'originalScale' => 2, 'originalMinor' => 5]),
            self::brl(2, -5),
        ]);
        self::assertSame(2, $r['legCount']);
    }

    public function testForeignAllocationQuoteOptionalButCoherentWhenSupplied(): void {
        $alloc = ['accountCurrency' => 'JPY', 'accountScale' => 0, 'kind' => 'allocation', 'evidence' => 'alloc-2',
            'originalCurrency' => 'JPY', 'originalScale' => 0, 'originalMinor' => -4000];
        $r = V::validate(1, 'BRL', '2026-02-01', [self::brl(1, 13800), self::brl(2, -13800, $alloc)]);
        self::assertSame(2, $r['legCount']);
        $this->expectRejection([self::brl(1, 13800), self::brl(2, -13800, $alloc + ['quote' => self::kwdQuote()])], 'rate_pair_mismatch');
        $this->expectRejection([self::brl(1, 13800), self::brl(2, -13800, $alloc + ['quote' => self::jpyQuote('2026-03-01')])], 'future_rate_quote');
    }

    public function testRejectsBadContext(): void {
        $this->expectRejection([self::brl(1, 5), self::brl(2, -5)], 'invalid_date', '2026-02-30');
        $this->expectException(DomainException::class);
        V::validate(0, 'BRL', '2026-02-01', [self::brl(1, 5), self::brl(2, -5)]);
    }
}
