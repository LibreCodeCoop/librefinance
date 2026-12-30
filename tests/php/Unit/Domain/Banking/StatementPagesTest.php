<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking;

use DomainException;
use OCA\LibreFinance\Domain\Banking\StatementPages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StatementPagesTest extends TestCase {
    private static function entry(int $amount, string $reference = '', string $description = 'Sample'): array {
        return ['date' => '2026-12-01', 'valueDate' => null, 'amountMinor' => $amount,
            'reference' => $reference, 'description' => $description];
    }

    private static function page(int $opening, int $closing, array $entries, string $account = 'A', string $currency = 'BRL'): array {
        return ['account' => $account, 'currency' => $currency, 'openingMinor' => $opening, 'closingMinor' => $closing,
            'from' => null, 'through' => '2026-12-02', 'entries' => $entries];
    }

    public function testDetectsTheFormatFromTheContent(): void {
        self::assertSame('camt053', StatementPages::detect('<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02">'));
        self::assertSame('camt053', StatementPages::detect(mb_convert_encoding('<D xmlns="camt.053.001.08">', 'UTF-16LE', 'UTF-8')));
        self::assertSame('mt940', StatementPages::detect("\r\n:20:REF\r\n:25:1"));
        self::assertSame('mt940', StatementPages::detect('{1:F01X}{4:' . "\n:20:REF"));
        self::assertNull(StatementPages::detect('<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.052.001.02">'));
        self::assertNull(StatementPages::detect('id,date,amount,description'));
        self::assertNull(StatementPages::detect(''));
    }

    public function testJoinsPagesAndKeepsEqualEntriesApart(): void {
        $statement = StatementPages::assemble('mt940', [
            self::page(100, 80, [self::entry(-10), self::entry(-10)]),
            self::page(80, 85, [self::entry(5, 'REF'), self::entry(0)]),
        ]);

        self::assertSame([100, 85], [$statement['openingMinor'], $statement['closingMinor']]);
        self::assertSame(['2026-12-01', '2026-12-02'], [$statement['from'], $statement['through']]);
        self::assertSame([-10, -10, 5], array_column($statement['rows'], 'amount_minor'));
        self::assertCount(3, array_unique(array_column($statement['rows'], 'id')));
    }

    public function testTheSameEntryKeepsItsIdentifierInAnotherStatement(): void {
        $first = StatementPages::assemble('camt', [self::page(0, -15, [self::entry(-10), self::entry(-5, 'REF', 'One')])]);
        $overlap = StatementPages::assemble('camt', [self::page(-10, -8, [self::entry(-5, 'REF', 'Two'), self::entry(7)])]);

        self::assertSame($first['rows'][1]['id'], $overlap['rows'][0]['id'], 'a bank reference identifies the entry');
        self::assertStringStartsWith('camt-', $first['rows'][0]['id']);
    }

    #[DataProvider('brokenPages')]
    public function testRefusesWhatDoesNotAddUp(array $pages, string $code): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($code);
        StatementPages::assemble('camt', $pages);
    }

    public static function brokenPages(): array {
        return [
            'nothing' => [[], 'invalid_statement_file'],
            'one cent off' => [[self::page(0, 11, [self::entry(10)])], 'statement_balance_mismatch'],
            'lost page' => [[self::page(0, 10, [self::entry(10)]), self::page(12, 12, [])], 'statement_pages_incomplete'],
            'two accounts' => [[self::page(0, 0, []), self::page(0, 0, [], 'B')], 'statement_accounts'],
            'two currencies' => [[self::page(0, 0, []), self::page(0, 0, [], 'A', 'USD')], 'statement_accounts'],
            'too many rows' => [[self::page(0, 501, array_fill(0, 501, self::entry(1)))], 'statement_too_many_rows'],
        ];
    }

    public function testReadsExactAmounts(): void {
        self::assertSame(123450, StatementPages::minor('1234.5', 2));
        self::assertSame(5, StatementPages::minor('0,05', 2));
        self::assertSame(700, StatementPages::minor('7,', 2));
        self::assertSame(1000, StatementPages::minor('10.00000', 2));
        self::assertSame(12, StatementPages::minor('12', 0));
        self::assertSame(1234567, StatementPages::minor('1234.567', 3));
        self::assertSame(9000000000000, StatementPages::minor('90000000000.00', 2));
    }

    #[DataProvider('badAmounts')]
    public function testRefusesAmountsItCannotKeepExactly(string $value): void {
        $this->expectExceptionMessage('invalid_statement_amount');
        StatementPages::minor($value, 2);
    }

    public static function badAmounts(): array {
        return [['1.005'], ['-1'], ['1.234,50'], ['1e3'], [''], [',5'], ['90000000000.01'], ['999999999999999']];
    }

    public function testCleansText(): void {
        self::assertSame('a b c', StatementPages::text(" a\n b\t\u{202E}c "));
        self::assertSame(255, mb_strlen(StatementPages::text(str_repeat('é', 400))));
    }

    public function testComparesTheDeclaredAccountWithTheSavedDetails(): void {
        $iban = 'DE89370400440532013000';
        self::assertTrue(StatementPages::sameAccount('DE89 3704 0044 0532 0130 00', $iban, null, null));
        self::assertFalse(StatementPages::sameAccount('GB82WEST12345698765432', $iban, null, null));
        self::assertTrue(StatementPages::sameAccount('0001/12345-6', null, '0001', '12345-6'));
        self::assertTrue(StatementPages::sameAccount($iban, null, null, '0532013000'));
        self::assertTrue(StatementPages::sameAccount('0532013000', $iban, null, null));
        self::assertFalse(StatementPages::sameAccount('0001/99999-9', null, '0001', '12345-6'));
        self::assertNull(StatementPages::sameAccount('0001/12345-6', null, null, null), 'nothing saved to compare');
        self::assertNull(StatementPages::sameAccount('123', $iban, null, null), 'too short to tell');
        self::assertTrue(StatementPages::sameAccount('0012', null, null, '12'));
        self::assertNull(StatementPages::sameAccount('99912', null, null, '12'));
    }
}
