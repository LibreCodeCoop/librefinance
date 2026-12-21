<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\PublicAPI;

use InvalidArgumentException;
use OCA\LibreFinance\PublicAPI\FiscalDocument;
use OCA\LibreFinance\PublicAPI\FiscalDocumentTax;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FiscalDocumentTest extends TestCase {
    /** @param array<string, mixed> $override */
    private static function make(array $override = []): FiscalDocument {
        $args = array_merge([
            'key' => 'NFS33033022290000000000000000000000000000001',
            'model' => 'nfse',
            'direction' => 'outbound',
            'status' => 'authorized',
            'number' => '163',
            'issuedAt' => 1766300000,
            'competence' => '2026-12-19',
            'issuerTaxId' => '11222333000181',
            'counterpartyTaxId' => '12345678909',
            'totalMinor' => 100000,
            'currency' => 'BRL',
            'taxes' => [new FiscalDocumentTax('CBS', 100000, 900, '0.9000')],
            'invoiceId' => 7,
        ], $override);
        return new FiscalDocument(...$args);
    }

    public function testExportsEveryField(): void {
        $data = self::make()->toArray();
        self::assertSame('nfse', $data['model']);
        self::assertSame('2026-12-19', $data['competence']);
        self::assertSame(7, $data['invoiceId']);
        self::assertSame([['tax' => 'CBS', 'baseMinor' => 100000, 'amountMinor' => 900, 'rate' => '0.9000', 'withheld' => false, 'situation' => null, 'classification' => null]], $data['taxes']);
    }

    public function testCounterpartyAndInvoiceAreOptional(): void {
        $data = self::make(['counterpartyTaxId' => null, 'invoiceId' => null, 'taxes' => []])->toArray();
        self::assertNull($data['counterpartyTaxId']);
        self::assertNull($data['invoiceId']);
        self::assertSame([], $data['taxes']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalid(): iterable {
        yield 'empty key' => [['key' => ''], 'invalid_fiscal_document_key'];
        yield 'key with space' => [['key' => 'a b'], 'invalid_fiscal_document_key'];
        yield 'upper model' => [['model' => 'NFSE'], 'invalid_fiscal_document_model'];
        yield 'direction' => [['direction' => 'both'], 'invalid_fiscal_document_state'];
        yield 'status' => [['status' => 'draft'], 'invalid_fiscal_document_state'];
        yield 'empty number' => [['number' => ''], 'invalid_fiscal_document_number'];
        yield 'control number' => [['number' => "1\n2"], 'invalid_fiscal_document_number'];
        yield 'issued at' => [['issuedAt' => 0], 'invalid_fiscal_document_issued_at'];
        yield 'competence' => [['competence' => '2026-02-30'], 'invalid_fiscal_document_competence'];
        yield 'issuer tax id' => [['issuerTaxId' => '11.222.333/0001-81'], 'invalid_fiscal_document_tax_id'];
        yield 'counterparty tax id' => [['counterpartyTaxId' => '123'], 'invalid_fiscal_document_tax_id'];
        yield 'negative total' => [['totalMinor' => -1], 'invalid_fiscal_document_total'];
        yield 'currency' => [['currency' => 'brl'], 'invalid_fiscal_document_total'];
        yield 'tax type' => [['taxes' => ['CBS']], 'invalid_fiscal_document_taxes'];
        yield 'tax map' => [['taxes' => ['a' => new FiscalDocumentTax('CBS', 1, 1)]], 'invalid_fiscal_document_taxes'];
        yield 'invoice id' => [['invoiceId' => 0], 'invalid_fiscal_document_invoice'];
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('invalid')]
    public function testRejectsInvalidDocuments(array $override, string $error): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($error);
        self::make($override);
    }

    public function testRejectsTooManyTaxes(): void {
        $this->expectExceptionMessage('invalid_fiscal_document_taxes');
        self::make(['taxes' => array_fill(0, FiscalDocument::MAX_TAXES + 1, new FiscalDocumentTax('CBS', 1, 1))]);
    }
}
