<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking\Providers;

use InvalidArgumentException;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRefund;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeReversals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChargeReversalsTest extends TestCase {
    public function testSumsByStatus(): void {
        $r = new ChargeReversals([new ChargeRefund('LF1', 100, ChargeRefund::REFUNDED),
            new ChargeRefund('LF2', 30, ChargeRefund::PROCESSING), new ChargeRefund('LF3', 7, ChargeRefund::FAILED)]);
        $this->assertSame([100, 130], [$r->refundedCents(), $r->committedCents()]);
        $this->assertSame('LF2', $r->find('LF2', null)?->refundId);
        $this->assertNull($r->find('LF9', null));
    }

    /** @return iterable<array{array,?string,?int}> */
    public static function invalid(): iterable {
        yield 'dispute without amount' => [[], ChargeReversals::DISPUTE_OPEN, null];
        yield 'amount without dispute' => [[], null, 100];
        yield 'unknown dispute' => [[], 'maybe', 100];
        yield 'not a refund' => [['x'], null, null];
    }

    #[DataProvider('invalid')]
    public function testRejectsInvalidReversals(array $refunds, ?string $dispute, ?int $cents): void {
        $this->expectException(InvalidArgumentException::class);
        new ChargeReversals($refunds, $dispute, $cents);
    }
}
