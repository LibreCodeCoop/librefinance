<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking\Connector;

use DomainException;
use OCA\LibreFinance\Domain\Banking\Connector\Money;
use OCA\LibreFinance\Domain\Banking\Connector\Pix\BacenPix;
use OCA\LibreFinance\Domain\Banking\Providers\ChargePayer;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRequest;
use OCA\LibreFinance\Domain\Banking\Providers\PixRefund;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderCharge;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Payload shapes follow the BACEN Pix API 2.x and the public examples of PSPs that
 * implement it (Sicoob, PagBank "API Pix" collection); values are synthetic.
 */
final class BacenPixTest extends TestCase {
    private const E2E = 'E08561701202011202103DLBG8NQRK2H';

    public function testReceivedPixWithRefundsAndPayer(): void {
        $pix = BacenPix::receivedFrom([
            'endToEndId' => self::E2E, 'txid' => 'LFABCDEFGHIJKLMNOPQRSTUVWXYZ', 'valor' => '1.04',
            'horario' => '2021-03-23T18:06:37Z', 'pagador' => ['nome' => '  Maria  '],
            'devolucoes' => [['id' => '258746', 'rtrId' => 'D08561701202103231815NKZ0HONQCVE', 'valor' => '1.04',
                'horario' => ['solicitacao' => '2021-03-23T18:15:59Z'], 'status' => 'DEVOLVIDO']],
        ]);
        $this->assertSame(self::E2E, $pix->endToEndId);
        $this->assertSame(104, $pix->amountCents);
        $this->assertSame(1616522797, $pix->receivedAt);
        $this->assertSame('LFABCDEFGHIJKLMNOPQRSTUVWXYZ', $pix->txid);
        $this->assertSame('Maria', $pix->payerName);
        $this->assertSame(PixRefund::REFUNDED, $pix->refunds[0]->status);
        $this->assertSame(0, $pix->refundableCents());
    }

    public function testTxIdSpellingOfPagBankCallbacksIsAccepted(): void {
        $pix = BacenPix::receivedFrom(['endToEndId' => self::E2E, 'txId' => 'ABC123', 'valor' => '12.00', 'horario' => '2020-11-20T21:03:48-03:00']);
        $this->assertSame('ABC123', $pix->txid);
        $this->assertSame(1605917028, $pix->receivedAt);
    }

    public static function invalidReceived(): array {
        return [
            'not an array' => ['x'],
            'non standard end to end id' => [['endToEndId' => '727f79e2dfbe410ab4356be6a49b3e53', 'valor' => '1.02', 'horario' => '2021-03-23T17:02:51Z']],
            'amount without two places' => [['endToEndId' => self::E2E, 'valor' => '1200', 'horario' => '2021-03-23T17:02:51Z']],
            'instant without offset' => [['endToEndId' => self::E2E, 'valor' => '1.00', 'horario' => '2020-12-28T09:37:59.899261']],
            'impossible date' => [['endToEndId' => self::E2E, 'valor' => '1.00', 'horario' => '2021-02-30T10:00:00Z']],
            'refunds not a list' => [['endToEndId' => self::E2E, 'valor' => '1.00', 'horario' => '2021-03-23T17:02:51Z', 'devolucoes' => ['a' => 1]]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidReceived')]
    public function testInvalidReceivedFailsClosed(mixed $payload): void {
        $this->expectExceptionObject(new RuntimeException('bank_api_response_invalid'));
        BacenPix::receivedFrom($payload);
    }

    public function testRefundStatuses(): void {
        $this->assertSame(PixRefund::PROCESSING, BacenPix::refundFrom(['id' => '123', 'valor' => '7.89', 'status' => 'EM_PROCESSAMENTO'])->status);
        $this->assertSame(PixRefund::FAILED, BacenPix::refundFrom(['id' => '1458', 'valor' => '1.11', 'status' => 'NAO_REALIZADO'])->status);
        $this->assertSame(PixRefund::PROCESSING, BacenPix::refundFrom(['id' => '9', 'valor' => '1.11', 'status' => 'NOVO'])->status);
        $this->assertNull(BacenPix::refundFrom(['id' => '9', 'valor' => '1.11', 'rtrId' => 'bad id!'])->returnId);
    }

    public function testImmediateChargeBodyAndAnswer(): void {
        $request = self::request(null, '12345678909');
        $body = BacenPix::chargeBody($request, 'b5fe91c3-6dd1-4bd8-9466-ca3a29a77a26');
        $this->assertSame(['expiracao' => 3600], $body['calendario']);
        $this->assertSame(['cpf' => '12345678909', 'nome' => 'Francisco da Silva'], $body['devedor']);
        $this->assertSame(['original' => '123.45'], $body['valor']);
        $this->assertSame('Fatura 7', $body['solicitacaoPagador']);
        $this->assertSame('cob', BacenPix::chargeKind($request));
        $open = BacenPix::chargeFrom(['txid' => $request->chargeId, 'status' => 'ATIVA', 'valor' => ['original' => '123.45'],
            'calendario' => ['criacao' => '2026-12-01T10:00:00Z', 'expiracao' => '3600'], 'pixCopiaECola' => '000201...'], $request,
            (new \DateTimeImmutable('2026-12-01T10:30:00Z'))->getTimestamp());
        $this->assertSame(ProviderCharge::OPEN, $open->status);
        $this->assertSame('000201...', $open->pixCopyPaste);
        $expired = BacenPix::chargeFrom(['txid' => $request->chargeId, 'status' => 'ATIVA', 'valor' => ['original' => '123.45'],
            'calendario' => ['criacao' => '2026-12-01T10:00:00Z', 'expiracao' => 3600]], $request,
            (new \DateTimeImmutable('2026-12-01T11:00:00Z'))->getTimestamp());
        $this->assertSame(ProviderCharge::EXPIRED, $expired->status);
        $paid = BacenPix::chargeFrom(['txid' => $request->chargeId, 'status' => 'CONCLUIDA', 'valor' => ['original' => '123.45'],
            'pix' => [['endToEndId' => self::E2E, 'valor' => '123.45', 'horario' => '2026-12-01T10:05:00Z']]], $request, 0);
        $this->assertSame([ProviderCharge::PAID, 12345, self::E2E], [$paid->status, $paid->paidCents, $paid->paymentRef]);
        $removed = BacenPix::chargeFrom(['txid' => $request->chargeId, 'status' => 'REMOVIDA_PELO_USUARIO_RECEBEDOR',
            'valor' => ['original' => '123.45']], $request, 0);
        $this->assertSame(ProviderCharge::CANCELLED, $removed->status);
    }

    public function testDueDateChargeNeedsDebtor(): void {
        $request = self::request('2026-12-20', '12345678000195');
        $body = BacenPix::chargeBody($request, 'chave');
        $this->assertSame(['dataDeVencimento' => '2026-12-20', 'validadeAposVencimento' => 30], $body['calendario']);
        $this->assertSame('12345678000195', $body['devedor']['cnpj']);
        $this->assertSame('cobv', BacenPix::chargeKind($request));
        $this->expectExceptionObject(new DomainException('charge_payer_invalid'));
        BacenPix::chargeBody(self::request('2026-12-20', null), 'chave');
    }

    public function testChargeAnswerForAnotherTxidFailsClosed(): void {
        $this->expectExceptionObject(new RuntimeException('bank_api_response_invalid'));
        BacenPix::chargeFrom(['txid' => 'OTHER', 'status' => 'ATIVA', 'valor' => ['original' => '1.00']], self::request(null, null), 0);
    }

    public function testMoney(): void {
        $this->assertSame(12345, Money::centsFromDecimal('123.45'));
        $this->assertSame(1230, Money::centsFromNumber('12.3'));
        $this->assertSame(1200, Money::centsFromNumber(12));
        $this->assertSame(1234, Money::centsFromNumber(12.34));
        $this->assertSame(10534, Money::centsFromMinor(10534));
        $this->assertSame('0.05', Money::decimal(5));
        $this->assertSame('1500.99', Money::decimal(150099));
        foreach (['1,00', '1.234', '-1.00', ''] as $bad) {
            try {
                Money::centsFromDecimal($bad);
                $this->fail('accepted ' . $bad);
            } catch (RuntimeException $e) {
                $this->assertSame('bank_api_response_invalid', $e->getMessage());
            }
        }
        $this->expectException(RuntimeException::class);
        Money::centsFromNumber(1.234);
    }

    private static function request(?string $due, ?string $taxId): ChargeRequest {
        return new ChargeRequest($due === null ? ChargeRequest::PIX : ChargeRequest::PIX, 'LF' . str_repeat('A', 24), 'INV7', 12345,
            $due, 3600, 'Fatura 7', new ChargePayer('Francisco da Silva', $taxId), '2026-12-01');
    }
}
