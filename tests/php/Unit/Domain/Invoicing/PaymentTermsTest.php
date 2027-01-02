<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Invoicing;

use OCA\LibreFinance\Domain\Invoicing\PaymentTerms;
use OCA\LibreFinance\Domain\Invoicing\TaxCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaymentTermsTest extends TestCase {
    /** @param list<array{int,int}> $parts @return array<string,mixed> */
    private static function term(array $parts, array $more = []): array {
        return PaymentTerms::normalize(['installments' => array_map(static fn(array $p): array => ['days' => $p[0], 'shareBps' => $p[1]], $parts)] + $more);
    }

    public function testInstallmentsAlwaysAddUpToTheTotal(): void {
        foreach ([[[30, 10000]], [[0, 3333], [30, 3333], [60, 3334]], [[0, 1], [1, 9999]],
            array_map(static fn(int $i): array => [$i * 30, $i === 35 ? 10000 - 35 * 277 : 277], range(0, 35))] as $parts) {
            foreach ([0, 1, 2, 99, 100, 10001, 123457, TaxCalculator::MAX_MINOR] as $total) {
                $schedule = PaymentTerms::schedule(self::term($parts), '2027-01-04', $total, []);
                self::assertSame($total, array_sum(array_column($schedule, 'amountMinor')));
                self::assertGreaterThanOrEqual(0, min(array_column($schedule, 'amountMinor')));
            }
        }
    }

    public function testThirtySixtyNinetyWithADownPayment(): void {
        $schedule = PaymentTerms::schedule(self::term([[0, 1000], [30, 3000], [60, 3000], [90, 3000]], ['businessDays' => 'none']), '2027-01-31', 100, []);
        self::assertSame([['2027-01-31', 10], ['2027-03-02', 30], ['2027-04-01', 30], ['2027-05-01', 30]],
            array_map(static fn(array $r): array => [$r['dueOn'], $r['amountMinor']], $schedule));
    }

    public function testWeekendsAndHolidaysMoveForwardButNeverADownPayment(): void {
        // 2027-01-02 is a Saturday, 2027-01-04 a registered holiday.
        $schedule = PaymentTerms::schedule(self::term([[0, 5000], [1, 5000]]), '2027-01-02', 10, ['2027-01-04' => 'x']);
        self::assertSame(['2027-01-02', '2027-01-05'], array_column($schedule, 'dueOn'));
        self::assertSame('2027-01-08', PaymentTerms::businessDay('2027-01-08', []));
    }

    public function testDiscountIsRoundedDownAndItsDeadlineIsNotMoved(): void {
        $term = self::term([[30, 10000]], ['discount' => ['withinDays' => 5, 'bps' => 150]]);
        self::assertSame(['until' => '2027-01-09', 'discountMinor' => 14], PaymentTerms::discount($term, '2027-01-04', 999));
        self::assertNull(PaymentTerms::discount(self::term([[30, 10000]]), '2027-01-04', 999));
    }

    public function testLateChargesAreOffByDefault(): void {
        self::assertNull(self::term([[30, 10000]])['late']);
    }

    /** @return iterable<string,array{array<string,mixed>,string}> */
    public static function invalid(): iterable {
        $one = [['days' => 30, 'shareBps' => 10000]];
        yield 'no installments' => [['installments' => []], 'invalid_payment_term'];
        yield 'shares below 100%' => [['installments' => [['days' => 30, 'shareBps' => 9999]]], 'invalid_payment_term_shares'];
        yield 'days that do not grow' => [['installments' => [['days' => 30, 'shareBps' => 5000], ['days' => 30, 'shareBps' => 5000]]], 'invalid_payment_term'];
        yield 'a float share' => [['installments' => [['days' => 30, 'shareBps' => 10000.0]]], 'invalid_payment_term'];
        yield 'an unknown field' => [['installments' => $one, 'x' => 1], 'invalid_payment_term'];
        yield 'an unknown calendar rule' => [['installments' => $one, 'businessDays' => 'previous'], 'invalid_payment_term'];
        yield 'late charges of nothing' => [['installments' => $one, 'late' => ['graceDays' => 0, 'fineBps' => 0, 'monthlyInterestBps' => 0]], 'invalid_payment_term'];
        yield 'a total discount' => [['installments' => $one, 'discount' => ['withinDays' => 1, 'bps' => 10000]], 'invalid_payment_term'];
    }

    /** @param array<string,mixed> $input */
    #[DataProvider('invalid')]
    public function testRefuses(array $input, string $code): void {
        $this->expectExceptionMessage($code);
        PaymentTerms::normalize($input);
    }
}
