<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Statements;

use OCA\LibreFinance\Domain\Statements\StatementTemplate;
use PHPUnit\Framework\TestCase;

final class StatementTemplateTest extends TestCase {
    /** @return array<string,mixed> */
    private static function statement(): array {
        $entry = ['type' => 'document', 'date' => '2027-01-02', 'documentId' => 1, 'number' => 'F<1>', 'description' => '', 'dueOn' => '2027-01-20',
            'amountMinor' => 12345, 'balanceMinor' => 12345];
        $account = ['currency' => 'BRL', 'currencyPrecision' => 2, 'openingMinor' => 0, 'billedMinor' => 12345, 'paidMinor' => 0, 'closingMinor' => 12345,
            'overdueMinor' => 0, 'entries' => [$entry], 'open' => []];
        return ['contactId' => 1, 'contactName' => 'Ana <b>', 'direction' => 'receivable', 'from' => '2027-01-01', 'through' => '2027-01-31',
            'accounts' => [$account, ['currency' => 'JPY', 'currencyPrecision' => 0, 'closingMinor' => 0] + $account]];
    }

    public function testEscapesAndNamesThePeriod(): void {
        $html = StatementTemplate::html(self::statement(), ['name' => 'E & F', 'address' => [], 'contact' => []], null, 'pt_BR');
        self::assertStringContainsString('Ana &lt;b&gt;', $html);
        self::assertStringContainsString('F&lt;1&gt;', $html);
        self::assertStringContainsString('E &amp; F', $html);
        self::assertStringContainsString('01/01/2027 a 31/01/2027', $html);
        self::assertStringContainsString('BRL 123,45', $html);
        self::assertStringContainsString('JPY 12.345', $html);
    }

    public function testTheMessageNamesEachOpenBalance(): void {
        $message = StatementTemplate::message(self::statement(), "E\r\nBcc: x", 'en');
        self::assertSame('Statement of account from E Bcc: x', $message['subject']);
        self::assertStringContainsString('Balance on 31 Jan 2027: BRL 123.45', $message['body']);
        self::assertStringNotContainsString('JPY', $message['body']);
    }

    public function testBothLanguagesHaveTheSameWords(): void {
        $words = (new \ReflectionClass(StatementTemplate::class))->getConstant('WORDS');
        self::assertSame(array_keys($words['pt_BR']), array_keys($words['en']));
    }
}
