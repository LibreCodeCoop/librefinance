<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Purchasing;

use DomainException;
use OCA\LibreFinance\Domain\Purchasing\PurchaseOrderRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PurchaseOrderRulesTest extends TestCase {
    private const LINE = ['description' => ' Paper ', 'quantity' => 3, 'unitPriceMinor' => 1999];

    public function testLinesAreExactAndNormalized(): void {
        $lines = PurchaseOrderRules::lines([self::LINE, ['id' => 4, 'itemId' => 9, ...self::LINE, 'unitPriceMinor' => 0]]);
        self::assertSame(['id' => null, 'itemId' => null, 'description' => 'Paper', 'quantity' => 3, 'unitPriceMinor' => 1999], $lines[0]);
        self::assertSame(9, $lines[1]['itemId']);
        self::assertSame(5997, PurchaseOrderRules::total($lines));
    }

    public static function badLines(): array {
        return [
            'none' => [[]],
            'not a list' => [['a' => self::LINE]],
            'no description' => [[['description' => ' '] + self::LINE]],
            'zero' => [[['quantity' => 0] + self::LINE]],
            'fraction' => [[['quantity' => 1.5] + self::LINE]],
            'text' => [[['quantity' => '3'] + self::LINE]],
            'negative price' => [[['unitPriceMinor' => -1] + self::LINE]],
            'too large' => [[['unitPriceMinor' => 9000000000000] + self::LINE]],
            'the same line twice' => [[['id' => 1] + self::LINE, ['id' => 1] + self::LINE]],
            'too many' => [array_fill(0, 201, self::LINE)],
        ];
    }

    #[DataProvider('badLines')]
    public function testRefusesLines(array $lines): void {
        $this->expectExceptionObject(new DomainException('invalid_purchase_lines'));
        PurchaseOrderRules::lines($lines);
    }

    public static function approvals(): array {
        // role, other approver asked for, who approves, total, expected refusal; limits: operator 100.00, manager 1000.00
        return [
            'operator within the limit' => ['operator', false, 'ana', 10000, null],
            'operator above it' => ['operator', false, 'ana', 10001, 'purchase_approval_limit'],
            'manager within the limit' => ['manager', false, 'ana', 100000, null],
            'manager above it' => ['manager', false, 'ana', 100001, 'purchase_approval_limit'],
            'owner has none' => ['owner', false, 'ana', 9000000000, null],
            'viewer never' => ['viewer', false, 'bia', 1, 'purchase_approval_limit'],
            'auditor never' => ['auditor', false, 'bia', 1, 'purchase_approval_limit'],
            'who requested' => ['owner', true, 'ana', 1, 'purchase_other_approver'],
            'who changed it' => ['owner', true, 'caio', 1, 'purchase_other_approver'],
            'someone else' => ['manager', true, 'bia', 1, null],
        ];
    }

    #[DataProvider('approvals')]
    public function testWhoMayApprove(string $role, bool $other, string $uid, int $total, ?string $expected): void {
        self::assertSame($expected, PurchaseOrderRules::refusal($role, $uid, ['ana', 'caio'], $total, $other, 10000, 100000));
    }

    public function testLimitsThatAreNotSet(): void {
        self::assertSame('purchase_approval_limit', PurchaseOrderRules::refusal('operator', 'ana', [], 0, false, 0, null));
        self::assertNull(PurchaseOrderRules::refusal('manager', 'ana', [], 9000000000, false, 0, null));
    }

    public function testTakingFromAnOrder(): void {
        $order = [7 => ['quantity' => 10, 'unitPriceMinor' => 500, 'done' => 4], 8 => ['quantity' => 1, 'unitPriceMinor' => 900, 'done' => 0]];
        $part = PurchaseOrderRules::take($order, [['lineId' => 7, 'quantity' => 6]]);
        self::assertSame(['lines' => [['lineId' => 7, 'quantity' => 6, 'unitPriceMinor' => 500]], 'excess' => false], $part);
        self::assertTrue(PurchaseOrderRules::take($order, [['lineId' => 7, 'quantity' => 7]])['excess']);
        self::assertTrue(PurchaseOrderRules::take($order, [['lineId' => 8, 'quantity' => 1, 'unitPriceMinor' => 901]])['excess']);
        self::assertFalse(PurchaseOrderRules::take($order, [['lineId' => 8, 'quantity' => 1, 'unitPriceMinor' => 899]])['excess']);
    }

    public static function badTakes(): array {
        return [[[]], [[['lineId' => 9, 'quantity' => 1]]], [[['lineId' => 7, 'quantity' => 0]]], [[['lineId' => 7, 'quantity' => -1]]],
            [[['lineId' => 7, 'quantity' => 1], ['lineId' => 7, 'quantity' => 1]]], [[['lineId' => 7, 'quantity' => 1, 'unitPriceMinor' => '1']]], [['x']]];
    }

    #[DataProvider('badTakes')]
    public function testRefusesWhatIsNotInTheOrder(array $lines): void {
        $this->expectExceptionObject(new DomainException('invalid_purchase_lines'));
        PurchaseOrderRules::take([7 => ['quantity' => 10, 'unitPriceMinor' => 500, 'done' => 0]], $lines);
    }

    public function testProgress(): void {
        self::assertSame('none', PurchaseOrderRules::progress([['quantity' => 2, 'done' => 0]]));
        self::assertSame('part', PurchaseOrderRules::progress([['quantity' => 2, 'done' => 2], ['quantity' => 1, 'done' => 0]]));
        self::assertSame('all', PurchaseOrderRules::progress([['quantity' => 2, 'done' => 3]]));
    }
}
