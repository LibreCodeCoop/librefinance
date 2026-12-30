<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking;

use DomainException;
use OCA\LibreFinance\Domain\Banking\CamtStatementParser;
use OCA\LibreFinance\Domain\Banking\StatementParseException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Every statement here is synthetic. */
final class CamtStatementParserTest extends TestCase {
    private const ACCOUNT = '<Acct><Id><IBAN>DE89370400440532013000</IBAN></Id><Ccy>EUR</Ccy></Acct>';

    private static function balance(string $code, string $amount, string $side = 'CRDT', string $day = '2026-12-01'): string {
        return "<Bal><Tp><CdOrPrtry><Cd>$code</Cd></CdOrPrtry></Tp><Amt Ccy=\"EUR\">$amount</Amt>"
            . "<CdtDbtInd>$side</CdtDbtInd><Dt><Dt>$day</Dt></Dt></Bal>";
    }

    private static function entry(string $amount, string $side, string $extra = '', string $status = '<Sts>BOOK</Sts>',
        string $details = ''): string {
        return "<Ntry><Amt Ccy=\"EUR\">$amount</Amt><CdtDbtInd>$side</CdtDbtInd>$extra$status"
            . '<BookgDt><Dt>2026-12-01</Dt></BookgDt><ValDt><Dt>2026-12-02</Dt></ValDt>' . $details . '</Ntry>';
    }

    private static function statement(string $body, string $account = self::ACCOUNT): string {
        return '<Stmt><Id>S1</Id>' . $account . $body . '</Stmt>';
    }

    private static function file(string $statements, string $version = '02', string $encoding = 'UTF-8'): string {
        return "<?xml version=\"1.0\" encoding=\"$encoding\"?>\n"
            . "<Document xmlns=\"urn:iso:std:iso:20022:tech:xsd:camt.053.001.$version\"><BkToCstmrStmt>"
            . '<GrpHdr><MsgId>M1</MsgId></GrpHdr>' . $statements . '</BkToCstmrStmt></Document>';
    }

    private static function parse(string $xml): array {
        return CamtStatementParser::parse($xml, 'EUR', 2);
    }

    public function testReadsVersion02(): void {
        $statement = self::parse(self::file(self::statement(
            self::balance('OPBD', '100.00') . self::balance('CLBD', '115.50', 'CRDT', '2026-12-31')
            . self::balance('CLAV', '999.00')
            . self::entry('25.50', 'CRDT', '', '<Sts>BOOK</Sts><AcctSvcrRef>BANK-1</AcctSvcrRef>',
                '<NtryDtls><TxDtls><RltdPties><Dbtr><Nm>Sample Client</Nm></Dbtr><Cdtr><Nm>Us</Nm></Cdtr></RltdPties>'
                . '<RmtInf><Ustrd>Invoice 10</Ustrd><Ustrd>Thank you</Ustrd></RmtInf></TxDtls></NtryDtls>')
            . self::entry('10.00', 'DBIT', '', '<Sts>BOOK</Sts>', '<AddtlNtryInf>Monthly fee</AddtlNtryInf>')
            . self::entry('77.00', 'DBIT', '', '<Sts>PDNG</Sts>'))));

        self::assertSame('DE89370400440532013000', $statement['account']);
        self::assertSame([10000, 11550], [$statement['openingMinor'], $statement['closingMinor']]);
        self::assertSame(['2026-12-01', '2026-12-31'], [$statement['from'], $statement['through']]);
        self::assertSame([2550, -1000], array_column($statement['rows'], 'amount_minor'));
        self::assertSame(['Sample Client Invoice 10 Thank you', 'Monthly fee'], array_column($statement['rows'], 'description'));
        self::assertSame('2026-12-01', $statement['rows'][0]['date']);
        self::assertSame('2026-12-02', $statement['rows'][0]['value_date']);
    }

    public function testReadsVersion08WithCodedStatusAndParty(): void {
        $statement = self::parse(self::file(self::statement(
            '<FrToDt><FrDtTm>2026-12-01T00:00:00+01:00</FrDtTm><ToDtTm>2026-12-03T23:59:59Z</ToDtTm></FrToDt>'
            . self::balance('PRCD', '5.00', 'DBIT', '2026-11-30') . self::balance('CLBD', '1.25', 'DBIT')
            . self::entry('3.75', 'CRDT', '', '<Sts><Cd>BOOK</Cd></Sts>',
                '<NtryDtls><TxDtls><RltdPties><Dbtr><Pty><Nm>Ana</Nm></Pty></Dbtr></RltdPties></TxDtls></NtryDtls>')), '08'));

        self::assertSame([-500, -125], [$statement['openingMinor'], $statement['closingMinor']]);
        self::assertSame(['2026-12-01', '2026-12-03'], [$statement['from'], $statement['through']]);
        self::assertSame('Ana', $statement['rows'][0]['description']);
    }

    public function testAReversalKeepsTheDirectionTheBankStates(): void {
        $statement = self::parse(self::file(self::statement(
            self::balance('OPBD', '0') . self::balance('CLBD', '6.00')
            // A returned payment comes back (credit) and a returned receipt leaves (debit).
            . self::entry('10.00', 'CRDT', '<RvslInd>true</RvslInd>') . self::entry('4.00', 'DBIT', '<RvslInd>true</RvslInd>'))));

        self::assertSame([1000, -400], array_column($statement['rows'], 'amount_minor'));
    }

    public function testABatchIsOneRow(): void {
        $two = '<NtryDtls><Btch><NbOfTxs>2</NbOfTxs></Btch><TxDtls><RmtInf><Ustrd>A</Ustrd></RmtInf></TxDtls>'
            . '<TxDtls><RmtInf><Ustrd>B</Ustrd></RmtInf></TxDtls></NtryDtls><AddtlNtryInf>Payroll</AddtlNtryInf>';
        $collapsed = '<NtryDtls><Btch><NbOfTxs>40</NbOfTxs></Btch></NtryDtls>';
        $statement = self::parse(self::file(self::statement(self::balance('OPBD', '100') . self::balance('CLBD', '20')
            . self::entry('30', 'DBIT', '', '<Sts>BOOK</Sts>', $two)
            . self::entry('50', 'DBIT', '', '<Sts>BOOK</Sts><AcctSvcrRef>R9</AcctSvcrRef>', $collapsed))));

        self::assertSame([-3000, -5000], array_column($statement['rows'], 'amount_minor'));
        self::assertSame(['Payroll (2x)', 'R9 (40x)'], array_column($statement['rows'], 'description'));
    }

    public function testJoinsPagesWithInterimBalances(): void {
        $first = self::statement(self::balance('OPBD', '10') . self::balance('ITBD', '15') . self::entry('5', 'CRDT'));
        $middle = self::statement(self::balance('ITBD', '15') . self::balance('ITBD', '14') . self::entry('1', 'DBIT'));
        $last = self::statement(self::balance('ITBD', '14') . self::balance('CLBD', '13') . self::entry('1', 'DBIT'));

        $statement = self::parse(self::file($first . $middle . $last));
        self::assertSame([500, -100, -100], array_column($statement['rows'], 'amount_minor'));
        self::assertCount(3, array_unique(array_column($statement['rows'], 'id')));

        $this->expectExceptionMessage('statement_pages_incomplete');
        self::parse(self::file($first . $last));
    }

    public function testReadsOtherEncodings(): void {
        $body = self::statement(self::balance('OPBD', '0') . self::balance('CLBD', '1')
            . self::entry('1', 'CRDT', '', '<Sts>BOOK</Sts>', '<AddtlNtryInf>Devolução São João</AddtlNtryInf>'));
        foreach (['ISO-8859-1', 'Windows-1252', 'UTF-16'] as $encoding) {
            $bytes = mb_convert_encoding(self::file($body, '02', $encoding), $encoding === 'UTF-16' ? 'UTF-16BE' : $encoding, 'UTF-8');
            $statement = self::parse(($encoding === 'UTF-16' ? "\xFE\xFF" : '') . $bytes);
            self::assertSame('Devolução São João', $statement['rows'][0]['description'], $encoding);
        }
    }

    #[DataProvider('refused')]
    public function testRefuses(string $xml, string $code): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($code);
        self::parse($xml);
    }

    public static function refused(): array {
        $good = self::balance('OPBD', '0') . self::balance('CLBD', '1') . self::entry('1', 'CRDT');
        $file = self::file(self::statement($good));
        $dtd = '<!DOCTYPE Document [<!ENTITY x SYSTEM "file:///etc/passwd">]>';
        return [
            'external entity' => [str_replace('<Document', $dtd . '<Document', $file), 'invalid_statement_file'],
            'DTD in UTF-16' => ["\xFE\xFF" . mb_convert_encoding(str_replace(['UTF-8', '<Document'], ['UTF-16', $dtd . '<Document'], $file),
                'UTF-16BE', 'UTF-8'), 'invalid_statement_file'],
            'entity bomb' => ['<!DOCTYPE a [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;">]>' . $file, 'invalid_statement_file'],
            'cut file' => [substr($file, 0, 300), 'invalid_statement_file'],
            'very deep' => [str_repeat('<a>', 400) . str_repeat('</a>', 400), 'invalid_statement_file'],
            'very large' => [str_repeat(' ', CamtStatementParser::MAX_BYTES + 1), 'statement_too_large'],
            'intraday report' => [str_replace('camt.053', 'camt.052', $file), 'unsupported_bank_import_format'],
            'another document' => ['<Document xmlns="urn:x"/>', 'unsupported_bank_import_format'],
            'no closing balance' => [self::file(self::statement(self::balance('OPBD', '0') . self::entry('1', 'CRDT'))), 'statement_balance_missing'],
            'closing balance off' => [str_replace('>1<', '>2<', self::file(self::statement(self::balance('OPBD', '0')
                . self::balance('CLBD', '1') . self::entry('7', 'CRDT')))), 'statement_balance_mismatch'],
            'opening balances disagree' => [self::file(self::statement(self::balance('PRCD', '3') . $good)), 'statement_balance_mismatch'],
            'another currency' => [str_replace('EUR', 'USD', $file), 'bank_import_currency_mismatch'],
            'one entry in another currency' => [self::file(self::statement($good
                . str_replace('EUR', 'USD', self::entry('1', 'CRDT')))), 'bank_import_currency_mismatch'],
            'no account' => [self::file(self::statement($good, '')), 'statement_accounts'],
            'no direction' => [self::file(self::statement($good . self::entry('1', ''))), 'invalid_statement_row'],
            'unknown status' => [self::file(self::statement($good . self::entry('1', 'CRDT', '', ''))), 'invalid_statement_row'],
            'fraction of a cent' => [self::file(self::statement($good . self::entry('1.001', 'CRDT'))), 'invalid_statement_amount'],
            'impossible date' => [self::file(self::statement($good
                . str_replace('2026-12-01', '2026-02-30', self::entry('1', 'CRDT')))), 'invalid_statement_date'],
            'empty' => ['', 'invalid_statement_file'],
        ];
    }

    public function testNamesTheBrokenEntry(): void {
        try {
            self::parse(self::file(self::statement(self::balance('OPBD', '0') . self::balance('CLBD', '1')
                . self::entry('1', 'CRDT') . self::entry('x', 'CRDT'))));
            self::fail('The second entry has no amount');
        } catch (StatementParseException $e) {
            self::assertSame(2, $e->row);
        }
    }
}
