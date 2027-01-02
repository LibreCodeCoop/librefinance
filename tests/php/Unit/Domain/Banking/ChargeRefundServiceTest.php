<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking;

use OCA\LibreFinance\Domain\Banking\ChargeRefundService;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRefund;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeReversals;
use PHPUnit\Framework\TestCase;

final class ChargeRefundServiceTest extends TestCase {
    private static function request(string $id, int $amount, string $status): array {
        return ['refund_id' => $id, 'amount' => (string)$amount, 'status' => $status, 'provider_ref' => null];
    }

    public function testEachRefundIsDiscountedOnce(): void {
        $reported = new ChargeReversals([new ChargeRefund('LF1', 100, ChargeRefund::REFUNDED),
            new ChargeRefund(null, 50, ChargeRefund::PROCESSING, 'PANEL')]);
        $rows = [self::request('LF1', 100, ChargeRefund::REFUNDED), self::request('LF2', 200, ChargeRefundService::REQUESTED),
            self::request('LF3', 25, ChargeRefund::REFUNDED), self::request('LF4', 400, ChargeRefund::FAILED)];
        // 1000 - 100 (both) - 50 (panel only) - 200 (not listed yet) - 25 (answered, not listed yet).
        $this->assertSame(625, ChargeRefundService::refundableCents(1000, $reported, $rows));
    }

    public function testNeverBelowZero(): void {
        $this->assertSame(0, ChargeRefundService::refundableCents(100, new ChargeReversals(), [self::request('LF1', 300, ChargeRefund::PROCESSING)]));
    }
}
