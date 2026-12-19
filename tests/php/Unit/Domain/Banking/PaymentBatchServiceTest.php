<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking;

use DomainException;
use OCA\LibreFinance\Domain\Banking\PaymentBatchService;
use PHPUnit\Framework\TestCase;

final class PaymentBatchServiceTest extends TestCase {
    public function testADestinationPayloadBecomesTheCanonicalValueObject(): void {
        $destination = PaymentBatchService::destination(['method' => 'pix_key', 'keyType' => 'cpf',
            'key' => '52998224725', 'ispb' => '', 'branch' => null]);
        $this->assertSame('pix_key', $destination->method);
        $this->assertSame('***.982.247-**', $destination->masked());
        $account = PaymentBatchService::destination(['method' => 'pix_account', 'ispb' => '00000000',
            'branch' => '1', 'account' => 1234567, 'accountType' => 'checking', 'holderName' => 'Fornecedor Exemplo',
            'holderTaxId' => '52998224725']);
        $this->assertSame('1234567', $account->account);
    }

    public function testAnInvalidDestinationIsADomainErrorWithTheContractCode(): void {
        foreach ([[null, 'invalid_payment_destination'], [['method' => 'pix_key', 'keyType' => 'cpf', 'key' => '123'], 'invalid_pix_key'],
            [['method' => 'boleto'], 'invalid_payment_destination'], [['method' => ['x']], 'invalid_payment_destination']] as [$input, $code]) {
            try {
                PaymentBatchService::destination($input);
                $this->fail('accepted an invalid destination');
            } catch (DomainException $e) {
                $this->assertSame($code, $e->getMessage());
            }
        }
    }

    public function testAnItemShowsItsDestinationMasked(): void {
        $item = PaymentBatchService::presentItem(['id' => '5', 'position' => '0', 'contact_id' => null,
            'destination_ref' => '12', 'destination' => json_encode(['method' => 'pix_key', 'keyType' => 'email',
                'key' => 'cooperada@example.org']), 'payee_tax_id' => null, 'amount_cents' => '150000',
            'description' => null, 'obligation_id' => '9', 'invoice_id' => null, 'counter_account_id' => '3',
            'request_key' => 'LFPx', 'status' => 'pending', 'bank_reference' => null, 'failure_code' => null,
            'bank_message' => null, 'paid_at' => null, 'settled_journal_id' => null, 'receipt_number' => null,
            'settlement_error' => null, 'attempts' => '0', 'updated_at' => '1']);
        $this->assertSame('c***@example.org', $item['destinationMasked']);
        $this->assertSame(150000, $item['amountCents']);
        $this->assertSame('', $item['description']);
        $this->assertSame(12, $item['destinationRef']);
        $this->assertSame(9, $item['obligationId']);
    }
}
