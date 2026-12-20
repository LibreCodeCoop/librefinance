<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking;

use DateTimeImmutable;
use OCA\LibreFinance\Domain\Banking\PaymentBatchExecutor as Executor;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPayment;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentException as E;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentResult as R;
use OCA\LibreFinance\Domain\Banking\Providers\PaymentDestination;
use OCA\LibreFinance\Domain\Banking\Providers\PixKeyOwner;
use OCA\LibreFinance\Tests\Unit\Domain\Banking\Providers\FakeOutboundPaymentProvider as Fake;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every provider outcome of one send and one status read, against the
 * in-memory fake bank: no network, no real bank.
 */
final class PaymentBatchExecutorTest extends TestCase {
    private const KEY = 'LFPabc123';
    private const CPF = '52998224725';

    private static function context(): BankConnectionContext {
        return new BankConnectionContext(1, 2, 'fakebank', 'BRL', 'fakebank/space-1/account-2');
    }

    private static function fake(array $capabilities = ['pix_key', 'pix_account', 'ted', 'internal', 'bank_scheduling',
        'pix_key_lookup', 'bank_receipt'], bool $signature = false): Fake {
        return new Fake($capabilities, ['cpf:' . self::CPF => new PixKeyOwner('cpf', self::CPF, 'Cooperada Exemplo',
            '***.982.247-**', '00000000')], requiresBankSignature: $signature);
    }

    private static function payment(?PaymentDestination $destination = null, ?DateTimeImmutable $scheduledFor = null): OutboundPayment {
        return new OutboundPayment(self::KEY, 12345, $destination ?? PaymentDestination::pixKey('cpf', self::CPF),
            'Producao dezembro', null, $scheduledFor);
    }

    private static function ted(): PaymentDestination {
        return new PaymentDestination('ted', null, null, '00000000', '001', '1234', '567890', '1', 'checking',
            'Fornecedor Exemplo', self::CPF);
    }

    public function testAPixIsPaidAndRepeatingTheKeyNeverPaysTwice(): void {
        $bank = self::fake();
        $first = Executor::sendOne($bank, self::context(), self::payment());
        $this->assertSame('result', $first['action']);
        $this->assertSame(R::PAID, $first['result']->status);
        $again = Executor::sendOne($bank, self::context(), self::payment());
        $this->assertSame($first['result']->bankReference, $again['result']->bankReference);
        $this->assertSame(1, $bank->paidCount());
    }

    public function testATedIsSentThenPaidWhenTheBankSettlesIt(): void {
        $bank = self::fake();
        $sent = Executor::sendOne($bank, self::context(), self::payment(self::ted()));
        $this->assertSame(R::SENT, $sent['result']->status);
        $this->assertSame(R::SENT, Executor::pollOne($bank, self::context(), self::KEY, null)['result']->status);
        $bank->settle(self::KEY);
        $polled = Executor::pollOne($bank, self::context(), self::KEY, $sent['result']->bankReference);
        $this->assertSame(R::PAID, $polled['result']->status);
        $this->assertNotNull($polled['result']->paidAt);
    }

    public function testAPaymentAwaitingTheBankSignatureIsPolledUntilSigned(): void {
        $bank = self::fake(signature: true);
        $sent = Executor::sendOne($bank, self::context(), self::payment());
        $this->assertSame(R::AWAITING_BANK_SIGNATURE, $sent['result']->status);
        $this->assertFalse($sent['result']->isFinal());
        $bank->signInBank(self::KEY);
        $this->assertSame(R::PAID, Executor::pollOne($bank, self::context(), self::KEY, null)['result']->status);
    }

    public function testABankScheduledPaymentStaysProcessing(): void {
        $bank = self::fake();
        $sent = Executor::sendOne($bank, self::context(), self::payment(null, new DateTimeImmutable('2026-12-24T09:00:00-03:00')));
        $this->assertSame(R::PROCESSING, $sent['result']->status);
        $bank->settle(self::KEY);
        $this->assertSame(R::PAID, Executor::pollOne($bank, self::context(), self::KEY, null)['result']->status);
    }

    public function testBankSchedulingWithoutTheCapabilityIsNotSent(): void {
        $bank = self::fake(['pix_key']);
        $sent = Executor::sendOne($bank, self::context(), self::payment(null, new DateTimeImmutable('2026-12-24')));
        $this->assertSame('failed', $sent['action']);
        $this->assertSame(E::PAYMENT_CAPABILITY_UNSUPPORTED, $sent['code']);
        $this->assertSame(0, $bank->acceptedCount());
    }

    /** @return iterable<string,array{0:string,1:string}> */
    public static function failures(): iterable {
        yield 'never reached the bank' => [E::PAYMENT_NOT_SENT, 'retry'];
        yield 'rate limited' => [E::PAYMENT_RATE_LIMITED, 'stop'];
        yield 'access rejected' => [E::PAYMENT_ACCESS_REJECTED, 'stop'];
        yield 'rejected' => [E::PAYMENT_REJECTED, 'failed'];
        yield 'unknown' => [E::PAYMENT_UNKNOWN, 'unknown'];
    }

    #[DataProvider('failures')]
    public function testEveryFailureOfASend(string $code, string $action): void {
        $bank = self::fake();
        $bank->failNextSend($code);
        $outcome = Executor::sendOne($bank, self::context(), self::payment());
        $this->assertSame($action, $outcome['action']);
        $this->assertSame($code, $outcome['code']);
        $this->assertNull($outcome['result']);
        $this->assertSame(0, $bank->acceptedCount());
    }

    public function testAnUnknownOutcomeIsResolvedByTheStatusNeverByASecondSend(): void {
        $bank = self::fake();
        $bank->failNextSend(E::PAYMENT_UNKNOWN, true);
        $this->assertSame('unknown', Executor::sendOne($bank, self::context(), self::payment())['action']);
        $this->assertSame(1, $bank->paidCount());
        $polled = Executor::pollOne($bank, self::context(), self::KEY, null);
        $this->assertSame(R::PAID, $polled['result']->status);
        $this->assertSame(1, $bank->sendCalls);
    }

    public function testAnUnknownOutcomeThatNeverReachedTheBankMayBeSentAgainWithTheSameKey(): void {
        $bank = self::fake();
        $bank->failNextSend(E::PAYMENT_UNKNOWN);
        $this->assertSame('unknown', Executor::sendOne($bank, self::context(), self::payment())['action']);
        $polled = Executor::pollOne($bank, self::context(), self::KEY, null);
        $this->assertSame('retry', $polled['action']);
        $this->assertSame(R::PAID, Executor::sendOne($bank, self::context(), self::payment())['result']->status);
        $this->assertSame(1, $bank->paidCount());
    }

    public function testAnyOtherThrowableFromASendIsUnknown(): void {
        $bank = new class(self::fake()) implements \OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentProviderInterface {
            public function __construct(private Fake $inner) {}
            public function outboundCapabilities(BankConnectionContext $c): array { return $this->inner->outboundCapabilities($c); }
            public function lookupPixKey(BankConnectionContext $c, string $t, string $k): PixKeyOwner { throw new \RuntimeException('dns'); }
            public function sendPayment(BankConnectionContext $c, OutboundPayment $p): R { throw new \RuntimeException('socket closed'); }
            public function paymentStatus(BankConnectionContext $c, string $k, ?string $r): R { throw new \RuntimeException('down'); }
            public function receipt(BankConnectionContext $c, string $r): ?\OCA\LibreFinance\Domain\Banking\Providers\PaymentReceipt { return null; }
        };
        $this->assertSame(['action' => 'unknown', 'result' => null, 'code' => E::PAYMENT_UNKNOWN],
            Executor::sendOne($bank, self::context(), self::payment()));
        $this->assertSame(['action' => 'keep', 'result' => null, 'code' => E::PAYMENT_PROVIDER_UNAVAILABLE],
            Executor::pollOne($bank, self::context(), self::KEY, null));
        $this->assertSame('stop', Executor::payeeCheck($bank, self::context(), PaymentDestination::pixKey('cpf', self::CPF),
            self::CPF, ['pix_key', 'pix_key_lookup'])['action']);
    }

    public function testAStatusReadNeverClaimsAPaymentForAnotherKey(): void {
        $bank = self::fake();
        Executor::sendOne($bank, self::context(), self::payment());
        $this->assertSame('retry', Executor::pollOne($bank, self::context(), 'LFPother', null)['action']);
    }

    public function testThePayeeOfAPixKeyIsCheckedWhenTheBankCanLookItUp(): void {
        $bank = self::fake();
        $key = PaymentDestination::pixKey('cpf', self::CPF);
        $caps = $bank->outboundCapabilities(self::context());
        $this->assertSame('ok', Executor::payeeCheck($bank, self::context(), $key, self::CPF, $caps)['action']);
        $this->assertSame(['action' => 'failed', 'code' => 'payment_payee_mismatch'],
            Executor::payeeCheck($bank, self::context(), $key, '11144477735', $caps));
        $this->assertSame(['action' => 'failed', 'code' => E::PIX_KEY_NOT_FOUND],
            Executor::payeeCheck($bank, self::context(), PaymentDestination::pixKey('email', 'x@example.org'), self::CPF, $caps));
        // Without a payee, without lookup, or for bank data there is nothing to ask.
        $this->assertSame('ok', Executor::payeeCheck($bank, self::context(), $key, null, $caps)['action']);
        $this->assertSame('ok', Executor::payeeCheck($bank, self::context(), $key, '11144477735', ['pix_key'])['action']);
        $this->assertSame('ok', Executor::payeeCheck($bank, self::context(), self::ted(), self::CPF, $caps)['action']);
    }

    public function testSettlementKeyIsDerivedFromTheRequestKeyOnly(): void {
        $key = Executor::operationKey('LFP' . str_repeat('a', 32));
        $this->assertSame($key, Executor::operationKey('LFP' . str_repeat('a', 32)));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_.:-]{12,55}$/D', $key);
    }
}
