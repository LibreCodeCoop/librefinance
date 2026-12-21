<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Reports;

use OCA\LibreFinance\Domain\Reports\IncomeStatement;
use PHPUnit\Framework\TestCase;

final class IncomeStatementTest extends TestCase {
    private static function account(int $id, string $code, string $class, int $movement, string $kind = 'leaf',
        ?int $parent = null, ?string $nature = null): array {
        return ['id' => $id, 'code' => $code, 'name' => 'Synthetic ' . $code, 'class' => $class, 'kind' => $kind,
            'parentId' => $parent, 'nature' => $nature, 'movementMinor' => $movement];
    }

    public function testSectionsRollUpByHierarchy(): void {
        $statement = IncomeStatement::build([
            self::account(1, '1.1', 'asset', 999),
            self::account(2, '3', 'revenue', 0, 'group'),
            self::account(3, '3.1', 'revenue', -80000, 'leaf', 2),
            self::account(4, '3.2', 'revenue', -20000, 'leaf', 2),
            self::account(5, '4', 'expense', 0, 'group'),
            self::account(6, '4.1', 'expense', 30000, 'leaf', 5),
            self::account(7, '4.2', 'expense', -1000, 'leaf', 5),
        ]);
        self::assertSame(100000, $statement['sections']['revenue']['totalMinor']);
        self::assertSame([100000, 80000, 20000], array_column($statement['sections']['revenue']['accounts'], 'amountMinor'));
        self::assertSame([0, 1, 1], array_column($statement['sections']['revenue']['accounts'], 'depth'));
        self::assertSame(29000, $statement['sections']['expense']['totalMinor']);
        self::assertSame([29000, 30000, -1000], array_column($statement['sections']['expense']['accounts'], 'amountMinor'));
        self::assertSame(71000, $statement['netResultMinor']);
    }

    public function testOverriddenResultAccountsAreLeftOut(): void {
        $statement = IncomeStatement::build([
            self::account(1, '3.1', 'revenue', -500),
            self::account(2, '3.9', 'revenue', -100, 'leaf', null, 'memorandum'),
        ]);
        self::assertSame(500, $statement['netResultMinor']);
        self::assertSame([1], array_column($statement['sections']['revenue']['accounts'], 'id'));
    }

    public function testALossIsNegative(): void {
        $statement = IncomeStatement::build([
            self::account(1, '3.1', 'revenue', -100),
            self::account(2, '4.1', 'expense', 350),
        ]);
        self::assertSame(-250, $statement['netResultMinor']);
    }
}
