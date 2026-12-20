<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking\Providers;

use DomainException;
use InvalidArgumentException;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class OutboundPaymentExceptionTest extends TestCase {
    public function testCodesAreTheMessage(): void {
        $this->assertSame([
            'payment_not_sent', 'payment_unknown', 'payment_rejected', 'payment_access_rejected',
            'payment_rate_limited', 'payment_capability_unsupported', 'pix_key_not_found',
            'payment_provider_unavailable',
        ], OutboundPaymentException::CODES);
        foreach (OutboundPaymentException::CODES as $code) {
            $e = new OutboundPaymentException($code);
            $this->assertInstanceOf(DomainException::class, $e);
            $this->assertSame($code, $e->getMessage());
            $this->assertSame($code, $e->code());
            $this->assertSame($code === 'payment_unknown', $e->outcomeUnknown());
        }
    }

    public function testUnknownCodeIsRefused(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_outbound_payment_code');
        new OutboundPaymentException('Saldo insuficiente');
    }

    public function testNormalizeKeepsContractCodes(): void {
        $rejected = new OutboundPaymentException(OutboundPaymentException::PAYMENT_REJECTED);
        $this->assertSame($rejected, OutboundPaymentException::normalize($rejected, true));
        $this->assertSame($rejected, OutboundPaymentException::normalize($rejected, false));
        $unknown = new OutboundPaymentException(OutboundPaymentException::PAYMENT_UNKNOWN);
        $this->assertSame($unknown, OutboundPaymentException::normalize($unknown, true));
    }

    public function testNormalizeForeignThrowables(): void {
        $timeout = new RuntimeException('cURL error 28: secret payload');
        $send = OutboundPaymentException::normalize($timeout, true);
        $this->assertSame('payment_unknown', $send->getMessage());
        $this->assertSame($timeout, $send->getPrevious());
        $this->assertSame('payment_provider_unavailable', OutboundPaymentException::normalize($timeout, false)->getMessage());
        $this->assertSame('payment_unknown', OutboundPaymentException::normalize(new DomainException('pix_refund_not_sent'), true)->getMessage());
        $readUnknown = new OutboundPaymentException(OutboundPaymentException::PAYMENT_UNKNOWN);
        $this->assertSame('payment_provider_unavailable', OutboundPaymentException::normalize($readUnknown, false)->getMessage());
        $sendUnavailable = new OutboundPaymentException(OutboundPaymentException::PAYMENT_PROVIDER_UNAVAILABLE);
        $normalized = OutboundPaymentException::normalize($sendUnavailable, true);
        $this->assertSame('payment_unknown', $normalized->getMessage());
        $this->assertSame($sendUnavailable, $normalized->getPrevious());
        $this->assertSame($sendUnavailable, OutboundPaymentException::normalize($sendUnavailable, false));
    }
}
