<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking\Providers;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OutboundPaymentResultTest extends TestCase {
    public static function statusProvider(): array {
        return [
            'sent' => ['sent', false],
            'processing' => ['processing', false],
            'awaiting bank signature' => ['awaiting_bank_signature', false],
            'paid' => ['paid', true],
            'failed' => ['failed', true],
            'cancelled' => ['cancelled', true],
        ];
    }

    #[DataProvider('statusProvider')]
    public function testStatuses(string $status, bool $final): void {
        $result = new OutboundPaymentResult('k1', $status, 'E12345678202612191200ABCDEFGHIJK');
        $this->assertSame($final, $result->isFinal());
        $this->assertNull($result->bankMessage);
    }

    public function testPaidWithDate(): void {
        $at = new DateTimeImmutable('2026-12-19T12:00:00-03:00');
        $result = new OutboundPaymentResult('k1', OutboundPaymentResult::PAID, 'TED123', paidAt: $at);
        $this->assertSame($at, $result->paidAt);
    }

    public function testFailureCodeOnFailedAndCancelled(): void {
        $this->assertSame('insufficient_funds', (new OutboundPaymentResult('k1', 'failed', null, 'insufficient_funds'))->failureCode);
        $this->assertSame('cancelled_by_user', (new OutboundPaymentResult('k1', 'cancelled', null, 'cancelled_by_user'))->failureCode);
    }

    public function testBankMessageIsCleanedAndTruncated(): void {
        $result = new OutboundPaymentResult('k1', 'failed', null, 'payment_rejected', "  Conta\x00 encerrada\n" . str_repeat('é', 300));
        $this->assertSame(255, mb_strlen((string)$result->bankMessage));
        $this->assertStringStartsWith('Conta encerrada é', (string)$result->bankMessage);
        $this->assertNull((new OutboundPaymentResult('k1', 'sent', null, null, " \n "))->bankMessage);
        $this->assertNull((new OutboundPaymentResult('k1', 'sent', null, null, "\xff"))->bankMessage);
    }

    public static function invalidProvider(): array {
        $at = new DateTimeImmutable('2026-12-19T12:00:00Z');
        return [
            'bad request key' => ['k-1', 'paid', null, null, null],
            'unknown status' => ['k1', 'scheduled', null, null, null],
            'reference with dash' => ['k1', 'paid', 'E-1', null, null],
            'reference too long' => ['k1', 'paid', str_repeat('A', 41), null, null],
            'failure code on paid' => ['k1', 'paid', null, 'payment_rejected', null],
            'failure code with uppercase' => ['k1', 'failed', null, 'Rejected', null],
            'paid date on sent' => ['k1', 'sent', null, null, $at],
            'paid date on failed' => ['k1', 'failed', null, null, $at],
            'paid date awaiting signature' => ['k1', 'awaiting_bank_signature', null, null, $at],
            'failure code awaiting signature' => ['k1', 'awaiting_bank_signature', null, 'payment_rejected', null],
        ];
    }

    #[DataProvider('invalidProvider')]
    public function testInvalid(string $key, string $status, ?string $reference, ?string $failure, ?DateTimeImmutable $paidAt): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_outbound_payment_result');
        new OutboundPaymentResult($key, $status, $reference, $failure, null, $paidAt);
    }
}
