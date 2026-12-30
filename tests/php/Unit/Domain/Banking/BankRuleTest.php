<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking;

use DomainException;
use OCA\LibreFinance\Domain\Banking\BankRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BankRuleTest extends TestCase {
    public function testTextIgnoresCaseAccentsAndSpacing(): void {
        $rule = new BankRule(' São  Paulo ', 'any', null, null, null);
        self::assertTrue($rule->matches(1, -100, 'TARIFA SAO PAULO 12'));
        self::assertTrue($rule->matches(1, 100, 'x', "são\npaulo energia"));
        self::assertFalse($rule->matches(1, 100, 'tarifa sao', 'paulo'), 'never across the two fields');
        self::assertSame('São  Paulo', $rule->text, 'the text is kept as typed');
    }

    public function testEveryConditionMustHold(): void {
        $rule = new BankRule('rent', 'out', 7, 1000, 2000);
        self::assertTrue($rule->matches(7, -1000, 'Rent'));
        self::assertTrue($rule->matches(7, -2000, 'Rent'));
        self::assertFalse($rule->matches(7, -999, 'Rent'));
        self::assertFalse($rule->matches(7, -2001, 'Rent'));
        self::assertFalse($rule->matches(7, 1500, 'Rent'));
        self::assertFalse($rule->matches(8, -1500, 'Rent'));
        self::assertFalse($rule->matches(7, -1500, 'Fee'));
        self::assertTrue((new BankRule('', 'in', null, 5, null))->matches(1, 5, ''));
    }

    #[DataProvider('invalid')]
    public function testRefuses(array $arguments, string $code): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($code);
        new BankRule(...$arguments);
    }

    public static function invalid(): array {
        return [
            'nothing to look for' => [['', 'in', 3, null, null], 'bank_rule_too_broad'],
            'one letter' => [['a', 'any', null, null, null], 'invalid_bank_rule'],
            'only accents' => [["\u{301}\u{301}", 'any', null, null, null], 'invalid_bank_rule'],
            'control character' => [["ab\ncd", 'any', null, null, null], 'invalid_bank_rule'],
            'too long' => [[str_repeat('a', 161), 'any', null, null, null], 'invalid_bank_rule'],
            'direction' => [['rent', 'both', null, null, null], 'invalid_bank_rule'],
            'account' => [['rent', 'any', 0, null, null], 'invalid_bank_rule'],
            'negative amount' => [['', 'any', null, -5, null], 'invalid_bank_rule'],
            'reversed amounts' => [['', 'any', null, 10, 9], 'invalid_bank_rule'],
        ];
    }
}
