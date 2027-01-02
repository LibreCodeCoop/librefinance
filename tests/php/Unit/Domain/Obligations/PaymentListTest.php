<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Obligations;

use DomainException;
use OCA\LibreFinance\Domain\Obligations\PaymentList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaymentListTest extends TestCase {
    /** @return array<string,mixed> */
    private static function row(int $bill, array $changes = []): array {
        return $changes + ['obligationId' => $bill, 'amountMinor' => 100, 'counterAccountId' => 9,
            'operationKey' => 'synthetic-key-' . $bill];
    }

    public function testKeepsTheRowsInOrderWithoutUnknownFields(): void {
        self::assertSame([self::sorted(7), self::sorted(3)],
            PaymentList::parse([self::row(7, ['note' => 'ignored']), self::row(3)]));
    }

    /** @return array<string,mixed> */
    private static function sorted(int $bill): array {
        return ['obligationId' => $bill, 'amountMinor' => 100, 'counterAccountId' => 9, 'operationKey' => 'synthetic-key-' . $bill];
    }

    public function testAcceptsTheLimitAndRefusesOneMore(): void {
        $rows = array_map(static fn (int $bill): array => self::row($bill), range(1, PaymentList::MAX_ROWS));
        self::assertCount(PaymentList::MAX_ROWS, PaymentList::parse($rows));
        $this->expectExceptionMessage('invalid_payment_list');
        PaymentList::parse([...$rows, self::row(1000)]);
    }

    /** @return iterable<string,array{array<array-key,mixed>,string}> */
    public static function refused(): iterable {
        yield 'no row' => [[], 'invalid_payment_list'];
        yield 'not a list' => [['a' => self::row(1)], 'invalid_payment_list'];
        yield 'row that is not an object' => [[5], 'invalid_payment_list'];
        yield 'zero amount' => [[self::row(1, ['amountMinor' => 0])], 'invalid_payment_list'];
        yield 'fraction' => [[self::row(1, ['amountMinor' => 1.5])], 'invalid_payment_list'];
        yield 'text instead of a number' => [[self::row(1, ['obligationId' => '1'])], 'invalid_payment_list'];
        yield 'no account' => [[self::row(1, ['counterAccountId' => null])], 'invalid_payment_list'];
        yield 'short key' => [[self::row(1, ['operationKey' => 'short'])], 'invalid_idempotency_key'];
        yield 'same bill twice' => [[self::row(1), self::row(1, ['operationKey' => 'another-key-123'])], 'invalid_payment_list'];
        yield 'same key twice' => [[self::row(1), self::row(2, ['operationKey' => 'synthetic-key-1'])], 'invalid_payment_list'];
    }

    /** @param array<array-key,mixed> $rows */
    #[DataProvider('refused')]
    public function testRefusesAnUnclearList(array $rows, string $code): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($code);
        PaymentList::parse($rows);
    }
}
