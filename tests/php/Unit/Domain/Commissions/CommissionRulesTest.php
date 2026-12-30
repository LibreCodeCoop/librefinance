<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Commissions;

use DomainException;
use OCA\LibreFinance\Domain\Commissions\CommissionRules;
use PHPUnit\Framework\TestCase;

final class CommissionRulesTest extends TestCase {
    /** @return array<string,mixed> */
    private static function rule(int $id, string|int|null $value, ?string $product, string $starts = '2026-01', ?string $ends = null): array {
        return ['id' => $id, 'value' => $value, 'product' => $product, 'basis' => 'received', 'rateBps' => 100, 'startsMonth' => $starts, 'endsMonth' => $ends];
    }

    public function testTheMostSpecificRuleWins(): void {
        $rules = [self::rule(1, null, null), self::rule(2, null, 'Hora técnica'), self::rule(3, 'Ana', null), self::rule(4, 'Ana', 'Curso')];
        $chosen = static fn(string $who, string $what): ?int => CommissionRules::choose($rules, $who, $what, '2026-11-20')['id'] ?? null;
        self::assertSame([4, 3, 2, 1], [$chosen('Ana', ' CURSO '), $chosen('Ana', 'Hora técnica'), $chosen('Bia', 'hora  TÉCNICA'), $chosen('Bia', 'Curso')]);
        self::assertNull(CommissionRules::choose([$rules[2]], 'Bia', 'Curso', '2026-11-20'));
        self::assertNull(CommissionRules::choose([self::rule(5, 7, null)], '7', 'Curso', '2026-11-20'), 'a contact is not a text');
    }

    public function testANewRuleReplacesTheOldOneFromItsMonth(): void {
        $rules = [self::rule(1, 'Ana', null), self::rule(2, 'Ana', null, '2026-12'), self::rule(3, null, null, '2026-01', '2026-10')];
        self::assertSame(1, CommissionRules::choose($rules, 'Ana', 'X', '2026-11-30')['id']);
        self::assertSame(2, CommissionRules::choose($rules, 'Ana', 'X', '2026-12-01')['id']);
        self::assertSame(3, CommissionRules::choose($rules, 'Bia', 'X', '2026-10-31')['id']);
        self::assertNull(CommissionRules::choose($rules, 'Bia', 'X', '2026-11-01'));
    }

    public function testSharesAreExactAndRoundHalvesUp(): void {
        self::assertSame(10000, CommissionRules::share(10000, 11000, 11000));
        self::assertSame(3333, CommissionRules::share(10000, 3667, 11001));
        self::assertSame(1, CommissionRules::share(1, 1, 2));
        self::assertSame(0, CommissionRules::share(1, 1, 3));
        self::assertSame(9_000_000_000_000, CommissionRules::share(9_000_000_000_000, 8_999_999_999_999, 8_999_999_999_999));
        self::assertSame(4_500_000_000_000, CommissionRules::share(8_999_999_999_999, 4_500_000_000_000, 9_000_000_000_000));
    }

    public function testTheRateIsInHundredthsOfOnePercent(): void {
        self::assertSame(1250, CommissionRules::commission(50000, 250));
        self::assertSame(3, CommissionRules::commission(100, 250));
        $this->expectExceptionObject(new DomainException('invalid_commission_rate'));
        CommissionRules::commission(100, 10001);
    }
}
