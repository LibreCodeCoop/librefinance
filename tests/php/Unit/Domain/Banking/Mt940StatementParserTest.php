<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking;

use DomainException;
use OCA\LibreFinance\Domain\Banking\Mt940StatementParser;
use OCA\LibreFinance\Domain\Banking\StatementParseException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Every statement here is synthetic. */
final class Mt940StatementParserTest extends TestCase {
    private const BODY = ":20:STARTUMS\n:25:37040044/0532013000\n:28C:12/1\n:60F:C261130EUR100,00\n"
        . ":61:2612011201C25,50NTRFINV10//BANK-1\n:86:166?00SEPA CREDIT?20Invoice 10?21 thank you?32Sample?33 Client\n"
        . ":61:2612021202D10,NCHGNONREF\nMonthly fee\n"
        . ":62F:C261231EUR115,50\n:86:End of statement\n";

    private static function parse(string $text): array {
        return Mt940StatementParser::parse($text, 'EUR', 2);
    }

    public function testReadsAPlainStatement(): void {
        $statement = self::parse(self::BODY . "-\n");

        self::assertSame('37040044/0532013000', $statement['account']);
        self::assertSame([10000, 11550], [$statement['openingMinor'], $statement['closingMinor']]);
        self::assertSame(['2026-12-01', '2026-12-31'], [$statement['from'], $statement['through']]);
        self::assertSame([2550, -1000], array_column($statement['rows'], 'amount_minor'));
        self::assertSame(['Sample Client Invoice 10 thank you', 'Monthly fee'], array_column($statement['rows'], 'description'));
    }

    public function testReadsTheSwiftEnvelopeWithWindowsLineEnds(): void {
        $swift = '{1:F01TESTDEFFXXXX0000000000}{2:I940TESTDEFFXXXXN}{4:' . "\n" . self::BODY . "-}\n";
        self::assertSame(self::parse(self::BODY), self::parse(str_replace("\n", "\r\n", $swift)));
    }

    public function testReversalsAndDebitBalances(): void {
        $statement = self::parse(":20:R\n:25:1\n:60F:D261130EUR5,00\n:61:261201RD10,00NRTINONREF\n"
            . ":61:261201RC4,00NRTINONREF\n:61:261201CR1,00NTRFNONREF\n:62F:C261201EUR2,00\n");
        // RD gives a payment back, RC takes a receipt back, and the R in CR is the funds code.
        self::assertSame([1000, -400, 100], array_column($statement['rows'], 'amount_minor'));
        self::assertSame([-500, 200], [$statement['openingMinor'], $statement['closingMinor']]);
    }

    public function testJoinsPages(): void {
        $first = ":20:P\n:25:1\n:28C:7/1\n:60F:C261130EUR1,00\n:61:261201C2,00NTRFNONREF\n:62M:C261201EUR3,00\n-\n";
        $second = ":20:P\n:25:1\n:28C:7/2\n:60M:C261201EUR3,00\n:61:261201C2,00NTRFNONREF\n:62F:C261201EUR5,00\n-\n";
        $statement = self::parse($first . $second);
        self::assertSame([100, 500], [$statement['openingMinor'], $statement['closingMinor']]);
        self::assertCount(2, array_unique(array_column($statement['rows'], 'id')), 'two equal entries of a day stay two');

        // Alone, a page is still a whole range between two balances; its first entry is the one already read.
        self::assertSame($statement['rows'][0]['id'], self::parse($first)['rows'][0]['id']);

        $this->expectExceptionMessage('statement_pages_incomplete');
        self::parse($first . str_replace('3,00', '4,00', str_replace('5,00', '6,00', $second)));
    }

    public function testTheEntryDateTakesTheNearestYear(): void {
        $statement = self::parse(":20:Y\n:25:1\n:60F:C261231EUR0,00\n:61:2701021231C1,00NTRFA\n"
            . ":61:2612310102C1,00NTRFB\n:62F:C270102EUR2,00\n");
        self::assertSame(['2026-12-31', '2027-01-02'], array_column($statement['rows'], 'date'));
        self::assertSame(['2027-01-02', '2026-12-31'], array_column($statement['rows'], 'value_date'));
    }

    public function testReadsCodedAndFreeDescriptions(): void {
        $entry = static fn(string $text): string => self::parse(":20:D\n:25:1\n:60F:C261201EUR0,00\n:61:261201C1,00NTRFX\n"
            . ":86:$text\n:62F:C261201EUR1,00\n")['rows'][0]['description'];
        self::assertSame('Sample BV Invoice 7', $entry("/TRTP/SEPA/IBAN/NL00TEST/NAME/Sample\n BV/REMI/Invoice 7/EREF/X"));
        self::assertSame('Pix recebido São João', $entry("Pix recebido\nSão João"));
        self::assertSame('Pix recebido São João', $entry(mb_convert_encoding("Pix recebido\nSão João", 'Windows-1252', 'UTF-8')));
    }

    #[DataProvider('refused')]
    public function testRefuses(string $text, string $code): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($code);
        self::parse($text);
    }

    public static function refused(): array {
        return [
            'empty' => ['', 'invalid_statement_file'],
            'binary' => [self::BODY . "\0", 'invalid_statement_file'],
            'very large' => [str_repeat("x", Mt940StatementParser::MAX_BYTES + 1), 'statement_too_large'],
            'closing balance off' => [str_replace('115,50', '115,51', self::BODY), 'statement_balance_mismatch'],
            'a lost entry' => [str_replace(":61:2612021202D10,NCHGNONREF\nMonthly fee\n", '', self::BODY), 'statement_balance_mismatch'],
            'intraday MT942 has no balances' => [":20:X\n:25:1\n:34F:EUR0,\n:61:261201C1,00NTRFX\n", 'invalid_statement_file'],
            'no closing balance' => [substr(self::BODY, 0, (int)strpos(self::BODY, ':62F:')), 'statement_balance_missing'],
            'another currency' => [str_replace('EUR', 'USD', self::BODY), 'bank_import_currency_mismatch'],
            'no account' => [str_replace(":25:37040044/0532013000\n", '', self::BODY), 'statement_accounts'],
            'two accounts' => [self::BODY . "-\n" . str_replace(['3201', '100,00', '115,50'], ['3299', '115,50', '131,00'], self::BODY), 'statement_accounts'],
            'broken entry' => [str_replace('C25,50', 'X25,50', self::BODY), 'invalid_statement_row'],
            'impossible date' => [str_replace(':61:261201', ':61:261301', self::BODY), 'invalid_statement_date'],
            'text after the end' => [self::BODY . "-\nlost text", 'invalid_statement_file'],
        ];
    }

    public function testNamesTheBrokenEntry(): void {
        try {
            self::parse(str_replace('D10,NCHG', 'D10NCHG', self::BODY));
            self::fail('The second entry is broken');
        } catch (StatementParseException $e) {
            self::assertSame(2, $e->row);
        }
    }
}
