<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking;

use DomainException;
use OCA\LibreFinance\Domain\Banking\BankingService;
use OCA\LibreFinance\Domain\Banking\OfxStatementParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OfxStatementParserTest extends TestCase {
    private const SGML = <<<'OFX'
OFXHEADER:100
DATA:OFXSGML
VERSION:102
ENCODING:USASCII
CHARSET:1252

<OFX><STMTRS><CURDEF>BRL
<BANKTRANLIST><DTSTART>20261120
<STMTTRN><DTPOSTED>20261120124500[-3:BRT]
<TRNAMT>-25.90
<FITID>ofx-id-one
<MEMO>Pagamento de energia
</STMTTRN>
<STMTTRN><DTPOSTED>20261122
<TRNAMT>150,00
<FITID>ofx-id-two
<NAME>Recebimento de cliente
</STMTTRN></BANKTRANLIST></STMTRS></OFX>
OFX;

    private const XML = <<<'OFX'
<?xml version="1.0" encoding="UTF-8"?>
<OFX><STMTRS><CURDEF>BRL</CURDEF><BANKTRANLIST>
<STMTTRN><DTPOSTED>20261122</DTPOSTED><TRNAMT>1.05</TRNAMT>
<FITID>id&lt;123</FITID><NAME>Loja &amp; Cia</NAME></STMTTRN>
</BANKTRANLIST></STMTRS></OFX>
OFX;

    public function testParsesSgml(): void {
        $statement = OfxStatementParser::parse(self::SGML);

        self::assertSame('BRL', $statement['currency']);
        self::assertCount(2, $statement['rows']);
        self::assertSame(-2590, $statement['rows'][0]['amount_minor']);
        self::assertSame(15000, $statement['rows'][1]['amount_minor']);
        self::assertSame('2026-11-20', $statement['rows'][0]['date']);
    }

    public function testParsesXml(): void {
        $statement = OfxStatementParser::parse(self::XML);

        self::assertSame(105, $statement['rows'][0]['amount_minor']);
        self::assertSame('Loja & Cia', $statement['rows'][0]['description']);
        self::assertStringStartsWith('ofx-', $statement['rows'][0]['id']);
    }

    public function testFractionalSecondsWithTimezone(): void {
        $statement = OfxStatementParser::parse(str_replace('20261120124500[-3:BRT]', '20261120124500.000[-3:BRT]', self::SGML));

        self::assertSame('2026-11-20', $statement['rows'][0]['date']);
    }

    public function testAdditionalZeroDecimalPlaces(): void {
        $statement = OfxStatementParser::parse(str_replace('-25.90', '-25.900000', self::SGML));

        self::assertSame(-2590, $statement['rows'][0]['amount_minor']);
    }

    public static function invalidStatements(): array {
        return [
            'fractional cent' => [str_replace('-25.90', '-25.900001', self::SGML)],
            'truncated time' => [str_replace('20261120124500[-3:BRT]', '202611201245[-3:BRT]', self::SGML)],
            'invalid time' => [str_replace('20261120124500[-3:BRT]', '20261120999999[-3:BRT]', self::SGML)],
            'invalid date' => [str_replace('20261120', '20260230', self::SGML)],
            'zero amount' => [str_replace('150,00', '0.00', self::SGML)],
            'duplicate FITID' => [str_replace('ofx-id-two', 'ofx-id-one', self::SGML)],
            'duplicate transaction list' => [str_replace('</BANKTRANLIST>', '</BANKTRANLIST><BANKTRANLIST></BANKTRANLIST>', self::SGML)],
            'external entity declaration' => ['<!DOCTYPE OFX [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>' . self::SGML],
            'oversized statement' => [str_repeat('x', 262145)],
        ];
    }

    public static function duplicateSingletonSgmlCases(): array {
        return [
            'duplicate CURDEF' => [str_replace('<CURDEF>BRL', '<CURDEF>BRL<CURDEF>USD', self::SGML)],
            'duplicate FITID within same transaction' => [str_replace('<FITID>ofx-id-one', '<FITID>ofx-id-one<FITID>ofx-id-one-dup', self::SGML)],
            'duplicate DTPOSTED' => [str_replace('<DTPOSTED>20261120124500[-3:BRT]', '<DTPOSTED>20261120124500[-3:BRT]<DTPOSTED>20261121', self::SGML)],
            'duplicate TRNAMT' => [str_replace('<TRNAMT>-25.90', '<TRNAMT>-25.90<TRNAMT>-10.00', self::SGML)],
            'duplicate MEMO' => [str_replace('<MEMO>Pagamento de energia', '<MEMO>Pagamento de energia<MEMO>Outro memo', self::SGML)],
            'duplicate NAME' => [str_replace('<STMTTRN><DTPOSTED>20261122', '<STMTTRN><DTPOSTED>20261122<NAME>Nome 1<NAME>Nome 2', self::SGML)],
            'duplicate NAME while MEMO exists' => [str_replace('<MEMO>Pagamento de energia', '<MEMO>Pagamento de energia<NAME>Nome 1<NAME>Nome 2', self::SGML)],
        ];
    }

    #[DataProvider('duplicateSingletonSgmlCases')]
    public function testRejectsDuplicateSingletonSgml(string $statement): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessageMatches('/\Ainvalid_ofx_row\z/');
        OfxStatementParser::parse($statement);
    }

    public static function duplicateXmlCases(): array {
        return [
            'duplicate TRNAMT in XML' => [str_replace('<TRNAMT>1.05</TRNAMT>', '<TRNAMT>1.05</TRNAMT><TRNAMT>2.00</TRNAMT>', self::XML)],
        ];
    }

    #[DataProvider('duplicateXmlCases')]
    public function testRejectsDuplicateXml(string $statement): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessageMatches('/\Ainvalid_ofx_row\z/');
        OfxStatementParser::parse($statement);
    }

    public function testMemoPreferenceWithExistingRowsAndAmounts(): void {
        $sgmlWithBoth = str_replace(
            '<MEMO>Pagamento de energia',
            '<MEMO>Pagamento de energia</MEMO><NAME>Recebimento Nome',
            self::SGML
        );
        $statement = OfxStatementParser::parse($sgmlWithBoth);

        self::assertSame('BRL', $statement['currency']);
        self::assertCount(2, $statement['rows']);
        self::assertSame(-2590, $statement['rows'][0]['amount_minor']);
        self::assertSame(15000, $statement['rows'][1]['amount_minor']);
        self::assertSame('Pagamento de energia', $statement['rows'][0]['description']);
    }

    #[DataProvider('invalidStatements')]
    public function testRejectsInvalidStatement(string $statement): void {
        $this->expectException(DomainException::class);
        OfxStatementParser::parse($statement);
    }

    public function testParsesStatementPeriodAndDistinctBalances(): void {
        $source = str_replace('<DTSTART>20261120', '<DTSTART>20261101<DTEND>20261130', self::SGML);
        $source = str_replace('</STMTRS>',
            '<LEDGERBAL><BALAMT>-1050.50<DTASOF>20261130</LEDGERBAL>'
            . '<AVAILBAL><BALAMT>5000.00<DTASOF>20261129</AVAILBAL></STMTRS>', $source);
        $statement = OfxStatementParser::parse($source);
        self::assertSame(['from' => '2026-11-01', 'through' => '2026-11-30'], $statement['statementPeriod']);
        self::assertSame(['date' => '2026-11-30', 'amount_minor' => -105050, 'currency' => 'BRL'], $statement['ledgerBalance']);
        self::assertSame(['date' => '2026-11-29', 'amount_minor' => 500000, 'currency' => 'BRL'], $statement['availableBalance']);
        self::assertSame(OfxStatementParser::parse(self::SGML)['rows'], $statement['rows']);
    }

    public function testMissingCheckpointsAndPartialPeriod(): void {
        $statement = OfxStatementParser::parse(self::SGML);
        self::assertSame(['from' => '2026-11-20', 'through' => null], $statement['statementPeriod']);
        self::assertNull($statement['ledgerBalance']);
        self::assertNull($statement['availableBalance']);
        self::assertNull(OfxStatementParser::parse(self::XML)['statementPeriod']);
    }

    public function testZeroMovementStatementIsOnlyAcceptedForDiagnostics(): void {
        $source = '<OFX><STMTRS><CURDEF>BRL</CURDEF><BANKTRANLIST><DTSTART>20261101</DTSTART><DTEND>20261130</DTEND>'
            . '</BANKTRANLIST><LEDGERBAL><BALAMT>10.00</BALAMT><DTASOF>20261130</DTASOF></LEDGERBAL></STMTRS></OFX>';
        $statement = OfxStatementParser::parse($source, 2, 'BRL', true);
        self::assertSame([], $statement['rows']);
        self::assertSame(1000, $statement['ledgerBalance']['amount_minor']);
        self::assertSame(['from' => '2026-11-01', 'through' => '2026-11-30'], $statement['statementPeriod']);
        try {
            OfxStatementParser::parse($source, 2, 'BRL');
            self::fail('Import parsing must still require a movement.');
        } catch (\DomainException $e) {
            self::assertSame('invalid_ofx_row', $e->getMessage());
        }
        // No movement and no period or balance is not evidence.
        try {
            OfxStatementParser::parse('<OFX><STMTRS><CURDEF>BRL</CURDEF><BANKTRANLIST></BANKTRANLIST></STMTRS></OFX>', 2, 'BRL', true);
            self::fail('An empty statement without evidence must be rejected.');
        } catch (\DomainException $e) {
            self::assertSame('invalid_ofx_row', $e->getMessage());
        }
    }

    public function testExplicitXmlStatementPeriodAndBalance(): void {
        $source = str_replace('<BANKTRANLIST>', '<BANKTRANLIST><DTSTART>20261101</DTSTART><DTEND>20261130</DTEND>', self::XML);
        $source = str_replace('</STMTRS>', '<LEDGERBAL><BALAMT>1.00</BALAMT><DTASOF>20261130</DTASOF></LEDGERBAL></STMTRS>', $source);
        $statement = OfxStatementParser::parse($source);
        self::assertSame(['from' => '2026-11-01', 'through' => '2026-11-30'], $statement['statementPeriod']);
        self::assertSame(['date' => '2026-11-30', 'amount_minor' => 100, 'currency' => 'BRL'], $statement['ledgerBalance']);
        self::assertSame(OfxStatementParser::parse(self::XML)['rows'], $statement['rows']);
    }

    public function testBalanceUsesStatementCurrencyBeforeBankAccountAggregate(): void {
        $source = str_replace('<CURDEF>BRL', '<CURDEF>BRL<BANKACCTFROM><BANKID>001<ACCTID>123<ACCTTYPE>CHECKING</BANKACCTFROM>', self::SGML);
        $source = str_replace('</STMTRS>', '<LEDGERBAL><BALAMT>100.00<DTASOF>20261130</LEDGERBAL></STMTRS>', $source);
        $statement = OfxStatementParser::parse($source);
        self::assertSame(['date' => '2026-11-30', 'amount_minor' => 10000, 'currency' => 'BRL'], $statement['ledgerBalance']);
        self::assertSame(OfxStatementParser::parse(self::SGML)['rows'], $statement['rows']);
    }

    public function testZeroXmlBalance(): void {
        $statement = OfxStatementParser::parse(str_replace('</STMTRS>',
            '<LEDGERBAL><BALAMT>0.00</BALAMT><DTASOF>20261122</DTASOF></LEDGERBAL></STMTRS>', self::XML));
        self::assertSame(['date' => '2026-11-22', 'amount_minor' => 0, 'currency' => 'BRL'], $statement['ledgerBalance']);
        self::assertNull($statement['availableBalance']);
        self::assertSame(105, $statement['rows'][0]['amount_minor']);
    }

    public function testParsesZeroAndThreeDecimalStoredPrecision(): void {
        $jpy = str_replace(['<CURDEF>BRL', '-25.90', '150,00'], ['<CURDEF>JPY', '-2590', '150'], self::SGML);
        $rows = OfxStatementParser::parse($jpy, 0)['rows'];
        self::assertSame([-2590, 150], array_column($rows, 'amount_minor'));

        $kwd = str_replace(['<CURDEF>BRL', '-25.90', '150,00'], ['<CURDEF>KWD', '-25.905', '150,5'], self::SGML);
        $rows = OfxStatementParser::parse($kwd, 3)['rows'];
        self::assertSame([-25905, 150500], array_column($rows, 'amount_minor'));
    }

    public function testCurrencyMismatchIsDiagnosedBeforeAmountScale(): void {
        $brl = str_replace('-25.90', '-9.35', self::SGML);
        try {
            OfxStatementParser::parse($brl, 0, 'JPY');
            self::fail('A BRL statement must not be accepted for a JPY account.');
        } catch (DomainException $e) {
            self::assertSame('bank_import_currency_mismatch', $e->getMessage());
        }
        // Control: a matching-currency scale violation stays a malformed amount.
        $jpy = str_replace(['<CURDEF>BRL', '-25.90'], ['<CURDEF>JPY', '-9.35'], self::SGML);
        try {
            OfxStatementParser::parse($jpy, 0, 'JPY');
            self::fail('A fractional JPY amount must be rejected.');
        } catch (DomainException $e) {
            self::assertSame('invalid_ofx_amount', $e->getPrevious()?->getMessage() ?? $e->getMessage());
        }
    }

    /** @return array<string,mixed> */
    private static function parseCsvStatement(string $csv, string $currency): array {
        $method = new \ReflectionMethod(BankingService::class, 'parseStatement');
        return $method->invoke(null, $csv, 'csv', '', $currency);
    }

    public function testCsvUsesStoredPrecisionForZeroTwoAndThreeDecimals(): void {
        $header = "id,date,amount,description\n";
        $cases = [
            'JPY' => ['-2590,150', [-2590, 150]],
            'BRL' => ['-25.90,150.5', [-2590, 15050]],
            'KWD' => ['-25.905,150.5', [-25905, 150500]],
        ];
        foreach ($cases as $currency => [$amounts, $expected]) {
            [$first, $second] = explode(',', $amounts, 2);
            $csv = $header . "a,2026-11-20,$first,Synthetic one\nb,2026-11-21,$second,Synthetic two\n";
            $rows = self::parseCsvStatement($csv, $currency)['rows'];
            self::assertSame($expected, array_column($rows, 'amount_minor'), $currency);
        }
    }

    public function testCsvAndOfxAcceptExactMaximumAtEveryScale(): void {
        $header = "id,date,amount,description\n";
        $cases = [
            'JPY' => [0, '10000000000', 10000000000],
            'JPY ' => [0, '9000000000000', 9000000000000],
            'BRL' => [2, '90000000000.00', 9000000000000],
            'KWD' => [3, '-9000000000.000', -9000000000000],
        ];
        foreach ($cases as $label => [$precision, $amount, $expected]) {
            $currency = trim($label);
            $csv = $header . "a,2026-11-20,$amount,Synthetic row\n";
            self::assertSame([$expected], array_column(self::parseCsvStatement($csv, $currency)['rows'], 'amount_minor'), $label);
            $ofx = str_replace(['<CURDEF>BRL', '-25.90', '150,00'], ['<CURDEF>' . $currency, $amount, '1'], self::SGML);
            self::assertSame($expected, OfxStatementParser::parse($ofx, $precision, $currency)['rows'][0]['amount_minor'], $label);
        }
    }

    public function testOfxRejectsOneMinorUnitAboveMaximum(): void {
        $ofx = str_replace(['<CURDEF>BRL', '-25.90', '150,00'], ['<CURDEF>JPY', '9000000000001', '1'], self::SGML);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_ofx_amount');
        OfxStatementParser::parse($ofx, 0, 'JPY');
    }

    public static function csvScaleViolations(): array {
        return [
            'zero-decimal fraction' => ['JPY', '25.5'],
            'two-decimal third digit' => ['BRL', '25.901'],
            'three-decimal fourth digit' => ['KWD', '25.9001'],
            'two-decimal overflow' => ['BRL', '100000000000.00'],
            'three-decimal overflow' => ['KWD', '9000000000.001'],
            'zero-decimal overflow' => ['JPY', '9000000000001'],
            'unsupported currency' => ['XXX', '1.00'],
        ];
    }

    #[DataProvider('csvScaleViolations')]
    public function testCsvRejectsScaleViolationsAndUnsupportedCurrency(string $currency, string $amount): void {
        $this->expectException(DomainException::class);
        self::parseCsvStatement("id,date,amount,description\na,2026-11-20,$amount,Synthetic row\n", $currency);
    }

    public static function scaleViolations(): array {
        return [
            'zero-decimal fraction' => [str_replace('-25.90', '-25.5', self::SGML), 0, 'invalid_ofx_amount'],
            'two-decimal third digit' => [str_replace('-25.90', '-25.901', self::SGML), 2, 'invalid_ofx_amount'],
            'three-decimal fourth digit' => [str_replace('-25.90', '-25.9001', self::SGML), 3, 'invalid_ofx_amount'],
            'unsupported scale' => [self::SGML, 4, 'unsupported_currency_precision'],
            'negative scale' => [self::SGML, -1, 'unsupported_currency_precision'],
            'three-decimal overflow' => [str_replace('-25.90', '9000000000.001', self::SGML), 3, 'invalid_ofx_amount'],
        ];
    }

    #[DataProvider('scaleViolations')]
    public function testRejectsScaleViolations(string $statement, int $precision, string $error): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessageMatches('/\A' . preg_quote($error, '/') . '\z/');
        OfxStatementParser::parse($statement, $precision);
    }

    public function testBalanceCurrencyMustMatchExplicitPrecision(): void {
        $balance = '<LEDGERBAL><BALAMT>100</BALAMT><DTASOF>20261130</DTASOF></LEDGERBAL></STMTRS>';
        $jpy = str_replace(['</STMTRS>', '<CURDEF>BRL'], [$balance, '<CURDEF>JPY'], self::XML);
        self::assertSame(100, OfxStatementParser::parse(str_replace('1.05', '105', $jpy), 0)['ledgerBalance']['amount_minor']);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_ofx_currency');
        OfxStatementParser::parse(str_replace('1.05', '105', $jpy), 2);
    }

    public static function invalidBalanceAndPeriodStatements(): array {
        $balance = '<LEDGERBAL><BALAMT>100.00<DTASOF>20261130</LEDGERBAL>';
        $withBalance = static fn (string $value): string => str_replace('</STMTRS>', $value . '</STMTRS>', self::SGML);
        return [
            'bad balance date' => [$withBalance(str_replace('20261130', '20260230', $balance)), 'invalid_ofx_date'],
            'bad balance time' => [$withBalance(str_replace('20261130', '20261130250000', $balance)), 'invalid_ofx_date'],
            'fractional cent balance' => [$withBalance(str_replace('100.00', '100.001', $balance)), 'invalid_ofx_amount'],
            'reversed period' => [str_replace('<DTSTART>20261120', '<DTSTART>20261130<DTEND>20261101', self::SGML), 'invalid_ofx_date'],
            'duplicate start date' => [str_replace('<DTSTART>20261120', '<DTSTART>20261120<DTSTART>20261121', self::SGML), 'invalid_ofx_row'],
            'empty period' => [str_replace('<DTSTART>20261120', '<DTSTART>', self::SGML), 'invalid_ofx_row'],
            'transaction period with attribute' => [str_replace('<FITID>ofx-id-one', '<DTEND bogus="yes">20261130<FITID>ofx-id-one', self::SGML), 'invalid_ofx_row'],
            'nested period' => [str_replace('<DTSTART>20261120', '<UNKNOWN><DTSTART>20261120</UNKNOWN>', self::SGML), 'invalid_ofx_row'],
            'mismatched period closing leaf' => [str_replace('<DTSTART>20261120', '<DTSTART>20261120</DTEND>', self::SGML), 'invalid_ofx_row'],
            'period with unsupported attribute' => [str_replace('<DTSTART>20261120', '<DTSTART bogus="yes">20261120', self::SGML), 'invalid_ofx_row'],
            'mismatched balance closing leaves' => [str_replace('</STMTRS>', '<LEDGERBAL><BALAMT>100.00</DTASOF><DTASOF>20261130</BALAMT></LEDGERBAL></STMTRS>', self::XML), 'invalid_ofx_row'],
            'duplicate ledger balance' => [$withBalance($balance . $balance), 'invalid_ofx_row'],
            'duplicate balance amount' => [$withBalance(str_replace('<BALAMT>100.00', '<BALAMT>100.00<BALAMT>200.00', $balance)), 'invalid_ofx_row'],
            'duplicate balance date' => [$withBalance(str_replace('<DTASOF>20261130', '<DTASOF>20261130<DTASOF>20261129', $balance)), 'invalid_ofx_row'],
            'unclosed aggregate' => [$withBalance(str_replace('</LEDGERBAL>', '', $balance)), 'invalid_ofx_row'],
            'nested balance' => [$withBalance('<UNKNOWN>' . $balance . '</UNKNOWN>'), 'invalid_ofx_row'],
            'orphan balance' => [str_replace('</OFX>', $balance . '</OFX>', self::SGML), 'invalid_ofx_row'],
            'transaction period spoof' => [str_replace('<FITID>ofx-id-one', '<DTEND>20261130<FITID>ofx-id-one', self::SGML), 'invalid_ofx_row'],
            'unsupported currency' => [str_replace('<CURDEF>BRL', '<CURDEF>ZZZ', $withBalance($balance)), 'unsupported_currency'],
            'non-two-decimal currency' => [str_replace('<CURDEF>BRL', '<CURDEF>JPY', $withBalance($balance)), 'invalid_ofx_currency'],
            'missing currency' => [str_replace('<CURDEF>BRL', '', $withBalance($balance)), 'invalid_ofx_currency'],
            'currency nested in unknown aggregate' => [str_replace('<CURDEF>BRL', '<UNKNOWN><CURDEF>USD</UNKNOWN>', $withBalance($balance)), 'invalid_ofx_row'],
            'duplicate currency with unsupported attribute' => [str_replace('<CURDEF>BRL', '<CURDEF>BRL<CURDEF bogus="yes">USD', $withBalance($balance)), 'invalid_ofx_row'],
            'mismatched currency closing leaf' => [str_replace('<CURDEF>BRL', '<CURDEF>BRL</UNKNOWN>', $withBalance($balance)), 'invalid_ofx_row'],
            'orphan currency outside statement' => [str_replace('<OFX><STMTRS><CURDEF>BRL', '<OFX><CURDEF>BRL<STMTRS>', $withBalance($balance)), 'invalid_ofx_row'],
        ];
    }

    #[DataProvider('invalidBalanceAndPeriodStatements')]
    public function testRejectsInvalidBalanceAndPeriod(string $statement, string $error): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessageMatches('/\A' . preg_quote($error, '/') . '\z/');
        OfxStatementParser::parse($statement);
    }

    /** @return list<array{external_id:string,booking_date:string,amount_minor:int,description:string}> */
    private static function exportRows(): array {
        return [
            ['external_id' => 'syn-1', 'booking_date' => '2026-11-20', 'amount_minor' => -2505,
                'description' => 'A & B <"synthetic"> ação'],
            ['external_id' => 'syn-2', 'booking_date' => '2026-11-21', 'amount_minor' => 9000000000000,
                'description' => 'Synthetic income'],
            ['external_id' => 'syn-3', 'booking_date' => '2026-11-30', 'amount_minor' => 1,
                'description' => 'One minor unit'],
        ];
    }

    public function testExportRoundTripsExactRowsThroughTheParser(): void {
        $rows = self::exportRows();
        $file = OfxStatementParser::export($rows, 'BRL', 2, '2026-11-01', '2026-11-30', '20261201000000');
        $parsed = OfxStatementParser::parse($file, 2, 'BRL');
        $this->assertSame('BRL', $parsed['currency']);
        $this->assertSame(['from' => '2026-11-01', 'through' => '2026-11-30'], $parsed['statementPeriod']);
        // Unknown checkpoints stay unknown: none is invented.
        $this->assertNull($parsed['ledgerBalance']);
        $this->assertNull($parsed['availableBalance']);
        $this->assertSame(array_map(static fn(array $r): array => [
            'id' => $r['external_id'], 'date' => $r['booking_date'],
            'amount_minor' => $r['amount_minor'], 'description' => $r['description'],
        ], $rows), $parsed['rows']);
        // Derived marker present; no bank identifier or balance aggregate.
        $this->assertStringContainsString('not issued by a bank', $file);
        $this->assertStringNotContainsString('BANKID', $file);
        $this->assertStringNotContainsString('ACCTID', $file);
        $this->assertStringNotContainsString('LEDGERBAL', $file);
        $this->assertSame($file, OfxStatementParser::export($rows, 'BRL', 2, '2026-11-01', '2026-11-30', '20261201000000'));
    }

    public function testExportRoundTripsOtherPrecisions(): void {
        foreach ([[0, 'JPY', '-5'], [3, 'KWD', '0.001']] as [$precision, $currency, $expected]) {
            $file = OfxStatementParser::export([
                ['external_id' => 'p1', 'booking_date' => '2026-11-20', 'amount_minor' => $precision === 0 ? -5 : 1,
                    'description' => 'Synthetic'],
            ], $currency, $precision, '2026-11-01', '2026-11-30', '20261201000000');
            $this->assertStringContainsString('<TRNAMT>' . $expected . '</TRNAMT>', $file);
            $parsed = OfxStatementParser::parse($file, $precision, $currency);
            $this->assertSame($precision === 0 ? -5 : 1, $parsed['rows'][0]['amount_minor']);
        }
    }

    /** @return array<string,array{0:list<array<string,mixed>>}> */
    public static function unrepresentableExportRows(): array {
        $row = ['external_id' => 'ok', 'booking_date' => '2026-11-20', 'amount_minor' => 100, 'description' => 'Synthetic'];
        return [
            'no rows' => [[]],
            'zero amount' => [[array_replace($row, ['amount_minor' => 0])]],
            'oversized amount' => [[array_replace($row, ['amount_minor' => 9000000000001])]],
            'empty id' => [[array_replace($row, ['external_id' => ''])]],
            'padded id' => [[array_replace($row, ['external_id' => ' ok'])]],
            'control character' => [[array_replace($row, ['description' => "bad\x01"])]],
            'invalid utf-8' => [[array_replace($row, ['description' => "bad\xC3\x28"])]],
            'long memo' => [[array_replace($row, ['description' => str_repeat('x', 256)])]],
            'bad date' => [[array_replace($row, ['booking_date' => '2026-02-30'])]],
            'duplicate id' => [[$row, $row]],
        ];
    }

    #[DataProvider('unrepresentableExportRows')]
    public function testExportRejectsUnrepresentableValuesWithoutLeakingThem(array $rows): void {
        try {
            OfxStatementParser::export($rows, 'BRL', 2, '2026-11-01', '2026-11-30', '20261201000000');
            $this->fail('expected rejection');
        } catch (DomainException $e) {
            $this->assertSame('export_unrepresentable', $e->getMessage());
        }
    }

    public function testExportRejectsInvalidScope(): void {
        $this->expectException(DomainException::class);
        OfxStatementParser::export(self::exportRows(), 'BRL', 2, '2026-13-01', '2026-11-30', '20261201000000');
    }

    public function testParsesDerivedExportWithProvenanceCommentWithoutFinancialInstitution(): void {
        $hash = str_repeat('ab', 32);
        $file = OfxStatementParser::export(self::exportRows(), 'BRL', 2, '2026-11-01', '2026-11-30', '20261201000000');
        // A leading comment (the provenance mark) must not change the parsed evidence.
        $commented = str_replace('<OFX>', '<!-- derived-by=LibreFinance; not issued by a bank; source=src1; original-sha256='
            . $hash . '; correction-version=1 -->' . "\n" . '<OFX>', $file);
        $this->assertNotSame($file, $commented);
        $this->assertSame(OfxStatementParser::parse($file, 2, 'BRL'), OfxStatementParser::parse($commented, 2, 'BRL'));
        $this->assertStringNotContainsString('<FI>', $file);
        $this->assertNull(OfxStatementParser::parse($commented, 2, 'BRL')['ledgerBalance']);
    }

    public function testParsesDerivedExportProfileWithoutInventedCheckpoints(): void {
        // Same shape as BankingService::exportOfx(): derived marker, no
        // bank identifiers and no statement balances.
        $derived = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<?OFX OFXHEADER="200" VERSION="220" SECURITY="NONE" OLDFILEUID="NONE" NEWFILEUID="NONE"?>' . "\n"
            . '<OFX><SIGNONMSGSRSV1><SONRS><STATUS><CODE>0</CODE><SEVERITY>INFO</SEVERITY>'
            . '<MESSAGE>Derived LibreFinance export of normalized evidence; not issued by a bank</MESSAGE></STATUS>'
            . '<DTSERVER>20261120000000</DTSERVER><FI><ORG>LibreFinance derived export</ORG></FI></SONRS></SIGNONMSGSRSV1>'
            . '<BANKMSGSRSV1><STMTTRNRS><TRNUID>0</TRNUID><STATUS><CODE>0</CODE><SEVERITY>INFO</SEVERITY></STATUS>'
            . '<STMTRS><CURDEF>BRL</CURDEF><BANKTRANLIST><DTSTART>20261101</DTSTART><DTEND>20261130</DTEND>'
            . '<STMTTRN><TRNTYPE>DEBIT</TRNTYPE><DTPOSTED>20261120</DTPOSTED><TRNAMT>-25.05</TRNAMT>'
            . '<FITID>syn-1</FITID><MEMO>A &amp; B &lt;synthetic&gt;</MEMO></STMTTRN>'
            . '<STMTTRN><TRNTYPE>CREDIT</TRNTYPE><DTPOSTED>20261121</DTPOSTED><TRNAMT>100.00</TRNAMT>'
            . '<FITID>syn-2</FITID><MEMO>Synthetic income</MEMO></STMTTRN>'
            . '</BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>' . "\n";
        $parsed = OfxStatementParser::parse($derived, 2, 'BRL');
        $this->assertSame('BRL', $parsed['currency']);
        $this->assertSame(['from' => '2026-11-01', 'through' => '2026-11-30'], $parsed['statementPeriod']);
        $this->assertNull($parsed['ledgerBalance']);
        $this->assertNull($parsed['availableBalance']);
        $this->assertSame([
            ['id' => 'syn-1', 'date' => '2026-11-20', 'amount_minor' => -2505, 'description' => 'A & B <synthetic>'],
            ['id' => 'syn-2', 'date' => '2026-11-21', 'amount_minor' => 10000, 'description' => 'Synthetic income'],
        ], $parsed['rows']);
    }
}
