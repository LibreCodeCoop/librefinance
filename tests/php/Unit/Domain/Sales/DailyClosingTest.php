<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Sales;

use DomainException;
use OCA\LibreFinance\Domain\Sales\DailyClosing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DailyClosingTest extends TestCase {
    private const EXAMPLES = __DIR__ . '/../../../../../docs/examples/';

    /**
     * @param array<string,mixed> $change
     * @return array<string,mixed>
     */
    private static function closing(array $change = []): array {
        return $change + ['format' => DailyClosing::FORMAT, 'store' => 'centro', 'closingId' => 'D1', 'businessDate' => '2026-11-20',
            'currency' => 'BRL', 'grossSalesMinor' => 10000, 'payments' => [['method' => 'Pix', 'amountMinor' => 10000]]];
    }

    public function testTheCsvExampleBecomesABalancedEntry(): void {
        $closing = DailyClosing::fromCsv((string)file_get_contents(self::EXAMPLES . 'daily-sales.csv'), 2);
        self::assertSame(96000, array_sum(array_column($closing['payments'], 'amountMinor')));
        self::assertSame(['roles' => ['discounts', 'refunds', 'tips', 'paymentFees'],
            'methods' => ['Dinheiro', 'Crédito', 'Pix'], 'categories' => ['Bebidas', 'Refeições']], DailyClosing::needs($closing));
        self::assertSame([1 => 16000, 2 => 58200, 3 => 20000, 4 => 5000, 5 => 2000, 6 => -3000, 7 => 1800, 8 => -30000, 9 => -70000],
            DailyClosing::ledger($closing, ['methods' => ['Dinheiro' => 1, 'Crédito' => 2, 'Pix' => 3],
                'roles' => ['discounts' => 4, 'refunds' => 5, 'tips' => 6, 'paymentFees' => 7],
                'categories' => ['Bebidas' => 8, 'Refeições' => 9]]));
    }

    public function testTheOnlineStoreExampleExpectsTheNetAmount(): void {
        $closing = DailyClosing::normalize(json_decode((string)file_get_contents(self::EXAMPLES . 'daily-sales-online-store.json'), true));
        self::assertSame(['Marketplace|2026-12-04' => ['method' => 'Marketplace', 'expectedOn' => '2026-12-04', 'amountMinor' => 43000]],
            DailyClosing::deposits($closing));
        self::assertSame(['discounts', 'shipping', 'paymentFees', 'platformFees'], DailyClosing::needs($closing)['roles']);
        self::assertSame(['sales'], DailyClosing::needs($closing)['categories']);
    }

    public function testAPrepaidBalanceIsOwedUntilItIsSpentOrReturned(): void {
        $closing = DailyClosing::normalize(json_decode((string)file_get_contents(self::EXAMPLES . 'cashless-closing.json'), true));
        self::assertSame(['roles' => ['cancellations', 'customerBalances'], 'methods' => ['Dinheiro', 'Cartão'], 'categories' => ['Barraca 1']],
            DailyClosing::needs($closing));
        $mapping = ['methods' => ['Dinheiro' => 1, 'Cartão' => 2], 'categories' => ['Barraca 1' => 4],
            'roles' => ['cancellations' => 4, 'customerBalances' => 3, 'cashDifferences' => 5]];
        self::assertSame([1 => 21800, 2 => 10000, 3 => -3000, 4 => -28800], DailyClosing::ledger($closing, $mapping));
        $short = DailyClosing::normalize(self::closing(['cashDifferenceMinor' => -500, 'payments' => [['method' => 'Dinheiro', 'amountMinor' => 9500]]]));
        self::assertSame([1 => 9500, 4 => -10000, 5 => 500], DailyClosing::ledger($short, ['categories' => ['sales' => 4]] + $mapping));
    }

    public function testTheCsvFormReadsPrepaidBalances(): void {
        $csv = "type,key,value,fee,platform_fee,deposit_on\nfield,format,librefinance.daily-sales.v1\nfield,store,festival\nfield,closing_id,E1\n"
            . "field,business_date,2026-12-12\nfield,currency,BRL\ntotal,gross_sales,65.00\ntotal,top_ups,80.00\ntotal,balance_refunds,15.00\n"
            . "total,paid_with_balance,65.00\ntotal,cash_difference,-1.00\npayment,Dinheiro,64.00\n";
        $closing = DailyClosing::fromCsv($csv, 2);
        self::assertSame([8000, 1500, 6500, -100], [$closing['topUpsMinor'], $closing['balanceRefundsMinor'],
            $closing['paidWithBalanceMinor'], $closing['cashDifferenceMinor']]);
        self::assertNotContains('customerBalances', DailyClosing::needs($closing)['roles']);
    }

    public function testARefundDaysLaterIsADayWithoutSales(): void {
        $closing = DailyClosing::normalize(self::closing(['grossSalesMinor' => 0, 'refundsMinor' => 1500,
            'payments' => [['method' => '10', 'amountMinor' => -1500, 'feeMinor' => -45]]]));
        self::assertSame([5 => 1500, 6 => -45, 7 => -1455], self::sorted(DailyClosing::ledger($closing,
            ['methods' => ['10' => 7], 'roles' => ['refunds' => 5, 'paymentFees' => 6], 'categories' => []])));
    }

    public function testTheSameContentHasTheSameHashAndACorrectionOnlyItsDifference(): void {
        $one = DailyClosing::normalize(self::closing());
        $two = DailyClosing::normalize(array_reverse(self::closing(['tipsMinor' => 0]), true));
        self::assertSame(DailyClosing::hash($one), DailyClosing::hash($two));
        self::assertSame([1 => -200, 2 => 200, 4 => 50], self::sorted(DailyClosing::difference([1 => 800, 2 => 0, 3 => 7, 4 => 50], [1 => 1000, 2 => -200, 3 => 7])));
    }

    /**
     * @param array<int,int> $values
     * @return array<int,int>
     */
    private static function sorted(array $values): array {
        ksort($values);
        return $values;
    }

    /** @return array<string,array{array<string,mixed>,string}> */
    public static function refused(): array {
        return [
            'payments that do not add up' => [['grossSalesMinor' => 10001], 'closing_payments_mismatch'],
            'categories that do not add up' => [['categories' => [['category' => 'A', 'amountMinor' => 9999]]], 'closing_categories_mismatch'],
            'another version' => [['format' => 'librefinance.daily-sales.v2'], 'closing_unknown_format'],
            'a customer name' => [['customer' => 'Maria'], 'closing_unknown_field'],
            'a card number field' => [['payments' => [['method' => 'Pix', 'amountMinor' => 10000, 'card' => '4111']]], 'closing_unknown_field'],
            'a card number as a name' => [['payments' => [['method' => '4111 1111 1111 1111', 'amountMinor' => 10000]]], 'closing_sensitive_data'],
            'a decimal amount' => [['grossSalesMinor' => 100.5], 'invalid_closing_amount'],
            'a top-up that no payment explains' => [['topUpsMinor' => 100], 'closing_payments_mismatch'],
            'a negative top-up' => [['topUpsMinor' => -1], 'invalid_closing_amount'],
            'a negative total' => [['discountsMinor' => -1], 'invalid_closing_amount'],
            'an impossible date' => [['businessDate' => '2026-02-30'], 'invalid_closing_date'],
            'no payment method' => [['payments' => [['method' => ' ', 'amountMinor' => 10000]]], 'invalid_closing'],
            'revision zero' => [['revision' => 0], 'invalid_closing'],
        ];
    }

    /** @param array<string,mixed> $change */
    #[DataProvider('refused')]
    public function testABadClosingIsRefusedWithItsReason(array $change, string $code): void {
        $this->expectExceptionObject(new DomainException($code));
        DailyClosing::normalize(self::closing($change));
    }

    /** @return array<string,array{string,string}> */
    public static function badFiles(): array {
        $head = "type,key,value,fee,platform_fee,deposit_on\n";
        return [
            'another header' => ["a,b\n1,2", 'closing_invalid_file'],
            'no lines' => [$head, 'closing_invalid_file'],
            'an unknown line' => [$head . 'customer,name,Maria', 'closing_invalid_file'],
            'a total given twice' => [$head . "total,tips,1.00\ntotal,tips,1.00", 'closing_invalid_file'],
            'a decimal comma' => [$head . 'total,tips,"1,00"', 'invalid_closing_amount'],
            'too many decimals' => [$head . 'total,tips,1.001', 'invalid_closing_amount'],
        ];
    }

    #[DataProvider('badFiles')]
    public function testABadFileIsRefused(string $csv, string $code): void {
        $this->expectExceptionObject(new DomainException($code));
        DailyClosing::fromCsv($csv, 2);
    }
}
