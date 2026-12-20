<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking\Providers;

use DateTimeImmutable;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPayment;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentException;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentResult;
use OCA\LibreFinance\Domain\Banking\Providers\PaymentDestination;
use OCA\LibreFinance\Domain\Banking\Providers\PixKeyOwner;
use OCA\LibreFinance\Domain\Banking\Providers\ReceivedPix;
use PHPUnit\Framework\TestCase;

final class FakeOutboundPaymentProviderTest extends TestCase {
    private const CPF = '52998224725';

    private BankConnectionContext $context;
    private FakeOutboundPaymentProvider $bank;

    protected function setUp(): void {
        $this->context = new BankConnectionContext(1, 2, 'fake', 'BRL', 'fake/space-1/account-2');
        $owner = new PixKeyOwner('cpf', self::CPF, 'Ana Souza', '***.982.247-**', '02038232', '1', 'checking');
        $this->bank = new FakeOutboundPaymentProvider(keys: ['cpf:' . self::CPF => $owner]);
    }

    private static function pix(string $key, int $cents = 1000): OutboundPayment {
        return new OutboundPayment($key, $cents, PaymentDestination::pixKey('cpf', self::CPF), 'Produção');
    }

    private static function ted(string $key, ?DateTimeImmutable $when = null): OutboundPayment {
        return new OutboundPayment($key, 2500, new PaymentDestination('ted', ispb: '02038232', bankCode: '756',
            branch: '1', account: '123', accountType: 'checking', holderName: 'Ana', holderTaxId: self::CPF), '', null, $when);
    }

    public function testLookup(): void {
        $owner = $this->bank->lookupPixKey($this->context, 'cpf', self::CPF);
        $this->assertTrue($owner->matchesTaxId(self::CPF));
        $this->expectExceptionObject(new OutboundPaymentException('pix_key_not_found'));
        $this->bank->lookupPixKey($this->context, 'cpf', '11144477735');
    }

    public function testPixIsPaidOnceAndRepeatsAreIdempotent(): void {
        $first = $this->bank->sendPayment($this->context, self::pix('LOTE1A'));
        $this->assertSame(OutboundPaymentResult::PAID, $first->status);
        $this->assertMatchesRegularExpression(ReceivedPix::END_TO_END_PATTERN, (string)$first->bankReference);
        $this->assertNotNull($first->paidAt);
        $again = $this->bank->sendPayment($this->context, self::pix('LOTE1A'));
        $this->assertEquals($first, $again);
        $this->assertSame(2, $this->bank->sendCalls);
        $this->assertSame(1, $this->bank->acceptedCount());
        $this->assertSame(1, $this->bank->paidCount());
        $this->assertEquals($first, $this->bank->paymentStatus($this->context, 'LOTE1A', null));
        $other = $this->bank->sendPayment($this->context, self::pix('LOTE1B'));
        $this->assertNotSame($first->bankReference, $other->bankReference);
        $this->assertSame(2, $this->bank->paidCount());
    }

    public function testDeterministicReferences(): void {
        $other = new FakeOutboundPaymentProvider(keys: ['cpf:' . self::CPF => $this->bank->lookupPixKey($this->context, 'cpf', self::CPF)]);
        $this->assertSame($this->bank->sendPayment($this->context, self::pix('K1'))->bankReference,
            $other->sendPayment($this->context, self::pix('K1'))->bankReference);
    }

    public function testTedSettlesLaterWithReceipt(): void {
        $sent = $this->bank->sendPayment($this->context, self::ted('TED1'));
        $this->assertSame(OutboundPaymentResult::SENT, $sent->status);
        $this->assertNull($this->bank->receipt($this->context, (string)$sent->bankReference));
        $this->bank->settle('TED1');
        $paid = $this->bank->paymentStatus($this->context, 'TED1', $sent->bankReference);
        $this->assertSame(OutboundPaymentResult::PAID, $paid->status);
        $receipt = $this->bank->receipt($this->context, (string)$sent->bankReference);
        $this->assertNotNull($receipt);
        $this->assertSame('text/plain', $receipt->mimeType);
        $this->assertStringContainsString('756 ag 1 cc ****3', $receipt->content);
        $this->assertNull($this->bank->receipt($this->context, 'UNKNOWN'));
    }

    public function testScheduledPaymentIsProcessing(): void {
        $result = $this->bank->sendPayment($this->context, self::ted('S1', new DateTimeImmutable('2026-12-24T09:00:00-03:00')));
        $this->assertSame(OutboundPaymentResult::PROCESSING, $result->status);
        $this->assertFalse($result->isFinal());
    }

    public function testUnsupportedCapabilitiesNeverReachTheBank(): void {
        $bank = new FakeOutboundPaymentProvider(['pix_key']);
        foreach ([self::ted('T1'), self::ted('T2', new DateTimeImmutable('2026-12-24'))] as $payment) {
            try {
                $bank->sendPayment($this->context, $payment);
                $this->fail('expected payment_capability_unsupported');
            } catch (OutboundPaymentException $e) {
                $this->assertSame('payment_capability_unsupported', $e->getMessage());
            }
        }
        $this->assertSame(0, $bank->acceptedCount());
    }

    public function testPaymentAwaitsSignatureInTheBank(): void {
        $owner = $this->bank->lookupPixKey($this->context, 'cpf', self::CPF);
        $bank = new FakeOutboundPaymentProvider(keys: ['cpf:' . self::CPF => $owner], requiresBankSignature: true);
        $sent = $bank->sendPayment($this->context, self::pix('SIG1'));
        $this->assertSame(OutboundPaymentResult::AWAITING_BANK_SIGNATURE, $sent->status);
        $this->assertFalse($sent->isFinal());
        $this->assertSame(0, $bank->paidCount());
        $this->assertNull($bank->receipt($this->context, (string)$sent->bankReference));
        $this->assertEquals($sent, $bank->sendPayment($this->context, self::pix('SIG1')));
        $this->assertEquals($sent, $bank->paymentStatus($this->context, 'SIG1', $sent->bankReference));
        $bank->signInBank('SIG1');
        $paid = $bank->paymentStatus($this->context, 'SIG1', $sent->bankReference);
        $this->assertSame(OutboundPaymentResult::PAID, $paid->status);
        $this->assertSame($sent->bankReference, $paid->bankReference);
        $this->assertSame(1, $bank->paidCount());
        $ted = $bank->sendPayment($this->context, self::ted('SIG2'));
        $this->assertSame(OutboundPaymentResult::AWAITING_BANK_SIGNATURE, $ted->status);
        $bank->signInBank('SIG2');
        $this->assertSame(OutboundPaymentResult::SENT, $bank->paymentStatus($this->context, 'SIG2', null)->status);
    }

    public function testWithoutLookupAndReceiptCapabilities(): void {
        $owner = $this->bank->lookupPixKey($this->context, 'cpf', self::CPF);
        $bank = new FakeOutboundPaymentProvider(['pix_key'], ['cpf:' . self::CPF => $owner]);
        try {
            $bank->lookupPixKey($this->context, 'cpf', self::CPF);
            $this->fail('expected payment_capability_unsupported');
        } catch (OutboundPaymentException $e) {
            $this->assertSame('payment_capability_unsupported', $e->getMessage());
        }
        $paid = $bank->sendPayment($this->context, self::pix('NR1'));
        $this->assertSame(OutboundPaymentResult::PAID, $paid->status);
        $this->assertNull($bank->receipt($this->context, (string)$paid->bankReference));
        $this->assertNotNull($this->bank->receipt($this->context,
            (string)$this->bank->sendPayment($this->context, self::pix('NR1'))->bankReference));
    }

    public function testUnknownKeyIsNotPaid(): void {
        $bank = new FakeOutboundPaymentProvider();
        $this->expectExceptionObject(new OutboundPaymentException('pix_key_not_found'));
        try {
            $bank->sendPayment($this->context, self::pix('K1'));
        } finally {
            $this->assertSame(0, $bank->acceptedCount());
        }
    }

    public function testNotSentFailureCanBeRetriedWithTheSameKey(): void {
        $this->bank->failNextSend(OutboundPaymentException::PAYMENT_NOT_SENT);
        try {
            $this->bank->sendPayment($this->context, self::pix('R1'));
            $this->fail('expected payment_not_sent');
        } catch (OutboundPaymentException $e) {
            $this->assertSame('payment_not_sent', $e->getMessage());
        }
        try {
            $this->bank->paymentStatus($this->context, 'R1', null);
            $this->fail('expected payment_not_sent');
        } catch (OutboundPaymentException $e) {
            $this->assertSame('payment_not_sent', $e->getMessage());
        }
        $this->assertSame(OutboundPaymentResult::PAID, $this->bank->sendPayment($this->context, self::pix('R1'))->status);
        $this->assertSame(1, $this->bank->paidCount());
    }

    public function testUnknownOutcomeIsRecoveredByStatusNotByResending(): void {
        $this->bank->failNextSend(OutboundPaymentException::PAYMENT_UNKNOWN, reachedBank: true);
        try {
            $this->bank->sendPayment($this->context, self::pix('U1'));
            $this->fail('expected payment_unknown');
        } catch (OutboundPaymentException $e) {
            $this->assertTrue($e->outcomeUnknown());
        }
        $status = $this->bank->paymentStatus($this->context, 'U1', null);
        $this->assertSame(OutboundPaymentResult::PAID, $status->status);
        $this->assertEquals($status, $this->bank->sendPayment($this->context, self::pix('U1')));
        $this->assertSame(1, $this->bank->paidCount());
        $this->assertSame(self::pix('U1')->fingerprint(), $this->bank->sentPayment('U1')?->fingerprint());
    }
}
