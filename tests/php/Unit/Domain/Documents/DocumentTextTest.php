<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Documents;

use DomainException;
use OCA\LibreFinance\Domain\Documents\DocumentText;
use PHPUnit\Framework\TestCase;

final class DocumentTextTest extends TestCase {
    public function testMoneyIsExactInBothLanguagesAndScales(): void {
        self::assertSame('BRL 1.234.567,89', DocumentText::money(123456789, 'BRL', 2, 'pt_BR'));
        self::assertSame('EUR 1,234,567.89', DocumentText::money(123456789, 'EUR', 2, 'en'));
        self::assertSame('JPY 1,234', DocumentText::money(1234, 'JPY', 0, 'en'));
        self::assertSame('KWD 0,005', DocumentText::money(5, 'KWD', 3, 'pt_BR'));
        self::assertSame('BRL -0,05', DocumentText::money(-5, 'BRL', 2, 'pt_BR'));
        self::assertSame('BRL 92.233.720.368.547.758,07', DocumentText::money(PHP_INT_MAX, 'BRL', 2, 'pt_BR'));
        self::assertSame('1.000', DocumentText::integer(1000, 'pt_BR'));
    }

    public function testDatesNameTheMonthInEnglish(): void {
        self::assertSame('03/04/2026', DocumentText::date('2026-04-03', 'pt_BR'));
        self::assertSame('3 Apr 2026', DocumentText::date('2026-04-03', 'en'));
        $this->expectExceptionMessage('invalid_date');
        DocumentText::date('2026-02-30', 'en');
    }

    public function testUserTextNeverBecomesMarkup(): void {
        self::assertSame('&lt;img src=&quot;x&quot;&gt; &amp;<br>b', DocumentText::html("<img src=\"x\"> &\r\nb"));
        self::assertSame('', DocumentText::html(null));
    }

    public function testOnlyKnownLanguages(): void {
        self::assertSame('en', DocumentText::requireLanguage('en'));
        $this->expectException(DomainException::class);
        DocumentText::requireLanguage('fr');
    }
}
