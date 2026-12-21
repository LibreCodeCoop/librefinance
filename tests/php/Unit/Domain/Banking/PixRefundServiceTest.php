<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking;

use DomainException;
use InvalidArgumentException;
use OCA\LibreFinance\Domain\Banking\PixRefundService;
use OCA\LibreFinance\Domain\Banking\Providers\PixRefund;
use OCA\LibreFinance\Domain\Banking\Providers\ReceivedPix;
use PHPUnit\Framework\TestCase;

final class PixRefundServiceTest extends TestCase {
    private const E2E = 'E00000000202612191158ABCDEFGHIJK';
    /** 2026-12-19 12:00 UTC = 09:00 in Brasília. */
    private const NOW = 1797681600;

    private static function bank(): \DateTimeZone {
        return new \DateTimeZone('America/Sao_Paulo');
    }

    public function testWindowFollowsTheBankCalendar(): void {
        // The same dates in another bank's calendar are other instants.
        [$start, $end] = PixRefundService::window('2026-12-18', '2026-12-19', self::NOW, new \DateTimeZone('Europe/Lisbon'));
        $this->assertSame('2026-12-18T00:00:00+00:00', $start->format('c'));
        $this->assertSame('2026-12-20T00:00:00+00:00', $end->format('c'));
    }

    public function testWindowIsBrasiliaCalendarDaysEndExclusive(): void {
        [$start, $end] = PixRefundService::window('2026-12-18', '2026-12-19', self::NOW, self::bank());
        $this->assertSame('2026-12-18T00:00:00-03:00', $start->format('c'));
        $this->assertSame('2026-12-20T00:00:00-03:00', $end->format('c'));
    }

    /** @return list<array{0:string,1:string}> */
    public static function badWindows(): array {
        return [['2026-12-20', '2026-12-20'], ['2026-12-19', '2026-12-18'], ['2026-12-12', '2026-12-19'],
            ['2026-02-30', '2026-03-01'], ['19/12/2026', '2026-12-19'], ['', '']];
    }

    /** @dataProvider badWindows */
    #[\PHPUnit\Framework\Attributes\DataProvider('badWindows')]
    public function testWindowRejectsFutureReversedLongOrMalformed(string $from, string $to): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('pix_window_invalid');
        PixRefundService::window($from, $to, self::NOW, self::bank());
    }

    public function testSevenDaysIsTheLongestWindow(): void {
        [$start, $end] = PixRefundService::window('2026-12-13', '2026-12-19', self::NOW, self::bank());
        $this->assertSame(7, (int)$start->diff($end)->format('%a'));
    }

    public function testRefundableCountsEveryRefundThatIsNotFailed(): void {
        $pix = new ReceivedPix(self::E2E, 1000, self::NOW, null, 'Payer', [
            new PixRefund('A1', 300, PixRefund::REFUNDED),
            new PixRefund('A2', 200, PixRefund::PROCESSING),
            new PixRefund('A3', 400, PixRefund::FAILED),
        ]);
        $this->assertSame(500, $pix->refundableCents());
    }

    public function testLocalRequestsTheBankDoesNotListYetHoldMoneyBack(): void {
        $pix = new ReceivedPix(self::E2E, 1000, self::NOW, null, null, [new PixRefund('A1', 300, PixRefund::REFUNDED)]);
        $rows = [
            self::row(1, 'A1', 300, PixRefund::REFUNDED),
            self::row(2, 'B1', 100, PixRefundService::REQUESTED),
            self::row(3, 'B2', 50, PixRefund::PROCESSING),
            self::row(4, 'B3', 999, PixRefund::FAILED),
        ];
        $this->assertSame(150, PixRefundService::pendingCents($pix, $rows));
        $shown = PixRefundService::present($pix, $rows);
        $this->assertSame(550, $shown['refundableCents']);
        $this->assertSame(['A1', 'B1', 'B2'], array_column($shown['refunds'], 'refundId'));
        $this->assertSame('alice', $shown['refunds'][0]['requestedBy']);
    }

    public function testReceivedPixRejectsMalformedData(): void {
        $this->expectException(InvalidArgumentException::class);
        new ReceivedPix('E123', 1000, self::NOW);
    }

    public function testRefundRejectsUnknownStatus(): void {
        $this->expectException(InvalidArgumentException::class);
        new PixRefund('A1', 100, 'DEVOLVIDO');
    }

    /** @return array<string,mixed> */
    private static function row(int $id, string $refundId, int $amount, string $status): array {
        return ['id' => $id, 'end_to_end_id' => self::E2E, 'refund_id' => $refundId, 'amount' => $amount,
            'description' => 'reason', 'status' => $status, 'failure_code' => null, 'return_id' => null,
            'requested_by' => 'alice', 'created_at' => self::NOW, 'updated_at' => self::NOW];
    }
}
