<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Sales;

use DomainException;
use OCA\LibreFinance\Domain\Sales\SalesPayoutService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SalesPayoutServiceTest extends TestCase {
    public function testDepositsAndRefundsAreKeptByDeposit(): void {
        self::assertSame([3 => 500, 4 => -20], SalesPayoutService::items(
            [['depositId' => 3, 'amountMinor' => 500], ['depositId' => 4, 'amountMinor' => -20]]));
    }

    /** @return array<string,array{array<array-key,mixed>}> */
    public static function invalid(): array {
        return ['nothing chosen' => [[]], 'a zero amount' => [[['depositId' => 3, 'amountMinor' => 0]]],
            'the same deposit twice' => [[['depositId' => 3, 'amountMinor' => 5], ['depositId' => 3, 'amountMinor' => 5]]],
            'a text amount' => [[['depositId' => 3, 'amountMinor' => '5']]], 'not a list' => [['a' => ['depositId' => 3, 'amountMinor' => 5]]]];
    }

    /** @param array<array-key,mixed> $items */
    #[DataProvider('invalid')]
    public function testAnInvalidChoiceIsRefused(array $items): void {
        $this->expectExceptionObject(new DomainException('invalid_sales_payout'));
        SalesPayoutService::items($items);
    }
}
