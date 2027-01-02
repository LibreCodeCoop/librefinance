<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking;

use InvalidArgumentException;
use OCA\LibreFinance\Domain\Banking\ChargeService;
use OCA\LibreFinance\Domain\Banking\Providers\ChargePayer;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRequest;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderCharge;
use PHPUnit\Framework\TestCase;

final class ChargeValueObjectsTest extends TestCase {
    private const CHARGE_ID = 'LFabcdefghijklmnopqrstuvwxyz1234';

    private static function payer(): ChargePayer {
        return new ChargePayer('Cliente Sintético', '11144477735', null, 'Rua A, 1', 'Centro', 'Rio de Janeiro', 'RJ', '20000000');
    }

    public function testPixWithoutDueDateIsAccepted(): void {
        $r = new ChargeRequest(ChargeRequest::PIX, self::CHARGE_ID, 'LFabcdefghijklmnop', 12345, null, 3600, 'Fatura 1', self::payer(), '2026-12-19');
        $this->assertNull($r->dueOn);
        $this->assertSame(12345, $r->amountCents);
    }

    /** @return list<array{0:string,1:string,2:string,3:int,4:?string,5:int,6:string}> */
    public static function badRequests(): array {
        return [
            ['card', self::CHARGE_ID, 'LF1', 100, null, 3600, 'x'],
            [ChargeRequest::BOLETO, self::CHARGE_ID, 'LF1', 100, null, 3600, 'x'],
            [ChargeRequest::PIX, 'short', 'LF1', 100, null, 3600, 'x'],
            [ChargeRequest::PIX, self::CHARGE_ID, 'LF-1', 100, null, 3600, 'x'],
            [ChargeRequest::PIX, self::CHARGE_ID, 'LF1', 0, null, 3600, 'x'],
            [ChargeRequest::PIX, self::CHARGE_ID, 'LF1', 100, '2026-02-30', 3600, 'x'],
            [ChargeRequest::PIX, self::CHARGE_ID, 'LF1', 100, null, 10, 'x'],
            [ChargeRequest::PIX, self::CHARGE_ID, 'LF1', 100, null, 3600, "line\nbreak"],
        ];
    }

    /** @dataProvider badRequests */
    #[\PHPUnit\Framework\Attributes\DataProvider('badRequests')]
    public function testInvalidRequestsAreRejected(string $method, string $id, string $ref, int $cents, ?string $due, int $ttl, string $text): void {
        $this->expectException(InvalidArgumentException::class);
        new ChargeRequest($method, $id, $ref, $cents, $due, $ttl, $text, self::payer(), '2026-12-19');
    }

    public function testPayerTaxIdMustBeCpfOrCnpjDigits(): void {
        $this->assertSame('12345678000195', (new ChargePayer('Empresa', '12345678000195'))->taxId);
        $this->expectException(InvalidArgumentException::class);
        new ChargePayer('Empresa', '123.456.789-09');
    }

    public function testPaidChargeNeedsAmountAndTime(): void {
        $paid = new ProviderCharge(ProviderCharge::PAID, 100, null, null, null, null, 100, 1797681600, 'E000');
        $this->assertSame(100, $paid->paidCents);
        $this->expectException(InvalidArgumentException::class);
        new ProviderCharge(ProviderCharge::PAID, 100);
    }

    public function testBoletoLineAndBarcodeAreDigitsOnly(): void {
        $ok = new ProviderCharge(ProviderCharge::OPEN, 100, '123', null, str_repeat('7', 47), str_repeat('5', 44));
        $this->assertSame(str_repeat('5', 44), $ok->barcode);
        $this->expectException(InvalidArgumentException::class);
        new ProviderCharge(ProviderCharge::OPEN, 100, '123', null, '75691.234');
    }

    public function testRowExposesNoProviderPayload(): void {
        $row = ChargeService::row(['id' => '7', 'connection_id' => '3', 'invoice_id' => '9', 'method' => 'pix',
            'charge_id' => self::CHARGE_ID, 'reference' => 'LFabcdefghijklmnop', 'amount' => '12345', 'issued_on' => '2026-12-19',
            'due_on' => null, 'expires_in' => '604800', 'counter_account_id' => '4', 'status' => 'paid', 'failure_code' => null,
            'provider_ref' => null, 'pix_copy_paste' => '000201', 'boleto_line' => null, 'barcode' => null,
            'paid_amount' => '12345', 'paid_at' => '1797681600', 'payment_ref' => 'E000', 'settlement' => 'settled',
            'settlement_code' => null, 'journal_id' => '55', 'requested_by' => 'alice', 'created_at' => '1', 'updated_at' => '2']);
        $this->assertSame(7, $row['id']);
        $this->assertSame(12345, $row['paidCents']);
        $this->assertSame(55, $row['journalId']);
        $this->assertNull($row['dueOn']);
        $this->assertSame(['id', 'connectionId', 'invoiceId', 'method', 'chargeId', 'reference', 'amountCents', 'issuedOn', 'dueOn',
            'expiresInSeconds', 'counterAccountId', 'status', 'failureCode', 'providerRef', 'pixCopyPaste', 'boletoLine', 'barcode',
            'paidCents', 'paidAt', 'paymentRef', 'settlement', 'settlementCode', 'journalId', 'refundedCents', 'dispute', 'disputedCents', 'needsReview', 'requestedBy', 'createdAt', 'updatedAt'],
            array_keys($row));
    }

    public function testReviewIsAskedOnlyWhileTheReceiptIsInTheBooks(): void {
        $row = static fn (array $with): bool => ChargeService::row($with + array_fill_keys(['id', 'connection_id', 'invoice_id', 'method',
            'charge_id', 'reference', 'amount', 'issued_on', 'due_on', 'expires_in', 'counter_account_id', 'status', 'failure_code',
            'provider_ref', 'pix_copy_paste', 'boleto_line', 'barcode', 'paid_amount', 'paid_at', 'payment_ref', 'settlement_code',
            'journal_id', 'requested_by', 'created_at', 'updated_at'], null) + ['settlement' => 'settled'])['needsReview'];
        $this->assertFalse($row([]));
        $this->assertTrue($row(['refunded_amount' => '1']));
        $this->assertTrue($row(['dispute' => 'open']));
        $this->assertTrue($row(['dispute' => 'lost']));
        $this->assertFalse($row(['dispute' => 'won']));
        $this->assertFalse($row(['refunded_amount' => '1', 'settlement' => 'reversed']));
    }
}
