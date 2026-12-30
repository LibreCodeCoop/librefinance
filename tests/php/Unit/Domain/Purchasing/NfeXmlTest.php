<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Purchasing;

use DomainException;
use OCA\LibreFinance\Domain\Purchasing\NfeXml;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NfeXmlTest extends TestCase {
    private const KEY = '35261298765432000198550010000001231876543213';

    private static function fixture(string $name): string {
        return (string)file_get_contents(dirname(__DIR__, 4) . '/fixtures/supplier-invoices/' . $name . '.xml');
    }

    public function testReadsWhatTheInvoiceSays(): void {
        $invoice = NfeXml::parse(self::fixture('invoice'));
        self::assertSame(['invoice', self::KEY, '55', 1, 123, '2026-12-10', 29050],
            [$invoice['type'], $invoice['key'], $invoice['model'], $invoice['series'], $invoice['number'], $invoice['issuedOn'], $invoice['totalMinor']]);
        self::assertSame(['taxId' => '98765432000198', 'name' => 'Synthetic Paper Supplier'], $invoice['issuer']);
        self::assertSame('99999999000191', $invoice['recipientTaxId']);
        self::assertSame(['code' => 'P-1', 'description' => 'Synthetic paper & envelopes', 'unit' => 'CX', 'quantity' => '10', 'netMinor' => 25000], $invoice['items'][0]);
        self::assertSame(['2.5', 1000], [$invoice['items'][1]['quantity'], $invoice['items'][1]['netMinor']]);
        self::assertSame(1000, $invoice['items'][2]['netMinor'], 'the discount of the item is taken off');
        self::assertSame([['dueOn' => '2027-01-10', 'minor' => 14525], ['dueOn' => '2027-02-10', 'minor' => 14525]], $invoice['installments']);
    }

    public function testReadsACancellation(): void {
        self::assertSame(['type' => 'cancellation', 'key' => self::KEY], NfeXml::parse(self::fixture('cancellation')));
    }

    public function testAnItemOutsideTheTotalIsLeftOut(): void {
        $bytes = preg_replace('/<indTot>1<\/indTot>/', '<indTot>0</indTot>', self::fixture('invoice'), 1);
        self::assertCount(2, NfeXml::parse((string)$bytes)['items']);
    }

    public function testInvisibleCharactersDoNotReachANameOrADescription(): void {
        $bytes = str_replace('Synthetic cable', "Synthetic\u{202E}\u{200B} \n cable", self::fixture('invoice'));
        self::assertSame('Synthetic cable', NfeXml::parse($bytes)['items'][1]['description']);
    }

    /** @return iterable<string,array{string,string,string,string}> */
    public static function refused(): iterable {
        yield 'another number than the key' => ['invoice', '<nNF>123</nNF>', '<nNF>124</nNF>', 'supplier_invoice_inconsistent'];
        yield 'another series than the key' => ['invoice', '<serie>1</serie>', '<serie>2</serie>', 'supplier_invoice_inconsistent'];
        yield 'another model than the key' => ['invoice', '<mod>55</mod>', '<mod>65</mod>', 'supplier_invoice_inconsistent'];
        yield 'a wrong check digit' => ['invoice', self::KEY, substr(self::KEY, 0, 43) . ((int)self::KEY[43] + 1) % 10, 'supplier_invoice_inconsistent'];
        yield 'an authorization of another invoice' => ['invoice', '<chNFe>' . self::KEY, '<chNFe>' . strrev(self::KEY), 'supplier_invoice_inconsistent'];
        yield 'denied by the tax authority' => ['invoice', '<cStat>100<', '<cStat>302<', 'supplier_invoice_not_authorized'];
        yield 'the test environment' => ['invoice', '<tpAmb>1</tpAmb><finNFe>', '<tpAmb>2</tpAmb><finNFe>', 'supplier_invoice_test'];
        yield 'an invoice of entry' => ['invoice', '<tpNF>1<', '<tpNF>0<', 'supplier_invoice_kind'];
        yield 'a return of goods' => ['invoice', '<finNFe>1<', '<finNFe>4<', 'supplier_invoice_kind'];
        yield 'nothing to pay' => ['invoice', '<vNF>290.50<', '<vNF>0.00<', 'supplier_invoice_kind'];
        yield 'a negative amount' => ['invoice', '<vProd>10.00<', '<vProd>-10.00<', 'supplier_invoice_format'];
        yield 'an exponent' => ['invoice', '<vProd>10.00<', '<vProd>1e3<', 'supplier_invoice_format'];
        yield 'three decimals' => ['invoice', '<vNF>290.50<', '<vNF>290.505<', 'supplier_invoice_format'];
        yield 'an impossible day' => ['invoice', '2026-12-10T', '2026-02-30T', 'supplier_invoice_format'];
        yield 'an invalid tax identifier' => ['invoice', '<emit><CNPJ>', '<emit><CNPJ>x', 'supplier_invoice_format'];
        yield 'no name' => ['invoice', '<xNome>Synthetic Paper Supplier</xNome>', '', 'supplier_invoice_format'];
        yield 'another namespace' => ['invoice', 'http://www.portalfiscal.inf.br/nfe', 'urn:other', 'supplier_invoice_format'];
        yield 'not closed' => ['invoice', '</nfeProc>', '', 'supplier_invoice_format'];
        yield 'another event' => ['cancellation', '<tpEvento>110111</tpEvento><nSeq', '<tpEvento>110110</tpEvento><nSeq', 'supplier_invoice_event'];
        yield 'an event not registered' => ['cancellation', '<cStat>135<', '<cStat>573<', 'supplier_invoice_not_authorized'];
        yield 'an answer about another invoice' => ['cancellation', '<cStat>135</cStat><chNFe>', '<cStat>135</cStat><chNFe>1', 'supplier_invoice_inconsistent'];
        yield 'a test event' => ['cancellation', '<cOrgao>35</cOrgao><tpAmb>1<', '<cOrgao>35</cOrgao><tpAmb>2<', 'supplier_invoice_test'];
        yield 'a document type' => ['invoice', '<nfeProc', '<!DOCTYPE nfeProc [<!ENTITY x SYSTEM "file:///etc/passwd">]><nfeProc', 'supplier_invoice_format'];
    }

    #[DataProvider('refused')]
    public function testRefuses(string $fixture, string $search, string $replace, string $code): void {
        $bytes = self::fixture($fixture);
        $changed = str_replace($search, $replace, $bytes);
        self::assertNotSame($bytes, $changed);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($code);
        NfeXml::parse($changed);
    }

    /** @return iterable<string,array{string,string}> */
    public static function files(): iterable {
        yield 'empty' => ['', 'supplier_invoice_format'];
        yield 'not XML' => ['%PDF-1.7', 'supplier_invoice_format'];
        yield 'too large' => [str_repeat(' ', NfeXml::MAX_BYTES + 1), 'supplier_invoice_too_large'];
        yield 'a DTD in UTF-16' => [mb_convert_encoding("\u{FEFF}<?xml version=\"1.0\" encoding=\"UTF-16\"?><!DOCTYPE a [<!ENTITY x \"y\">]><a>&x;</a>", 'UTF-16LE', 'UTF-8'), 'supplier_invoice_format'];
        yield 'without its authorization' => ['<NFe xmlns="http://www.portalfiscal.inf.br/nfe"/>', 'supplier_invoice_not_authorized'];
        yield 'another document' => ['<cteProc xmlns="http://www.portalfiscal.inf.br/nfe"/>', 'supplier_invoice_format'];
    }

    #[DataProvider('files')]
    public function testRefusesFiles(string $bytes, string $code): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($code);
        NfeXml::parse($bytes);
    }

    public function testAKeyMayHoldACompanyIdentifierWithLetters(): void {
        // 35 2612 12ABC34501DE35 55 001 000000123 1 87654321 and its check digit.
        self::assertTrue(NfeXml::validKey('35261212ABC34501DE35550010000001231876543215'));
        self::assertFalse(NfeXml::validKey(strtolower('35261212ABC34501DE35550010000001231876543215')));
        self::assertFalse(NfeXml::validKey(''));
    }
}
