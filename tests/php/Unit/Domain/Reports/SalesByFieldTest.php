<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Reports;

use OCA\LibreFinance\Domain\Reports\SalesByField;
use PHPUnit\Framework\TestCase;

final class SalesByFieldTest extends TestCase {
    /**
     * @param array<string,mixed> $change
     * @return array<string,mixed>
     */
    private static function row(array $change = [], int $received = 0): array {
        return SalesByField::row($change + ['id' => 1, 'number' => 'A', 'contactId' => null, 'currency' => 'BRL', 'status' => 'issued',
            'issueOn' => '2026-11-10', 'dueOn' => '2026-11-20', 'totalMinor' => 1000, 'paidMinor' => 0, 'value' => 'Ana'],
            $received, '2026-11-01', '2026-11-30', '2026-11-25');
    }

    public function testAnOverdueInvoiceIsInvoicedAndOpen(): void {
        $row = self::row(['status' => 'partially_paid', 'paidMinor' => 300], 300);
        self::assertSame([1000, 0, 300, 700, 700], [$row['invoicedMinor'], $row['cancelledMinor'], $row['receivedMinor'], $row['openMinor'], $row['overdueMinor']]);
        self::assertSame(0, self::row(['dueOn' => '2026-11-25'])['overdueMinor']);
    }

    public function testACancelledInvoiceIsOnlyCancelled(): void {
        $row = self::row(['status' => 'cancelled']);
        self::assertSame([0, 1000, 0], [$row['invoicedMinor'], $row['cancelledMinor'], $row['openMinor']]);
    }

    public function testAPaymentOfAnEarlierInvoiceIsOnlyReceived(): void {
        $row = self::row(['issueOn' => '2026-10-31', 'paidMinor' => 400], 400);
        self::assertSame([0, 0, 400, 0, 0], [$row['invoicedMinor'], $row['cancelledMinor'], $row['receivedMinor'], $row['openMinor'], $row['overdueMinor']]);
    }

    public function testGroupsKeepCurrenciesApartAndPutNoValueLast(): void {
        $groups = SalesByField::groups([self::row(['value' => null, 'totalMinor' => 9000]), self::row(), self::row(['value' => 'Bia', 'totalMinor' => 2000]),
            self::row([], -100), self::row(['currency' => 'EUR']), self::row(['value' => 7])]);
        self::assertSame([['Bia', 'BRL', 1, 2000, 0], ['Ana', 'BRL', 2, 2000, -100], [7, 'BRL', 1, 1000, 0], ['Ana', 'EUR', 1, 1000, 0], [null, 'BRL', 1, 9000, 0]],
            array_map(static fn(array $g): array => [$g['value'], $g['currency'], $g['invoiceCount'], $g['invoicedMinor'], $g['receivedMinor']], $groups));
    }
}
