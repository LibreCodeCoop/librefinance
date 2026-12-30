<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Catalog;

use DomainException;
use OCA\LibreFinance\Domain\Catalog\PublicPageRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublicPageRulesTest extends TestCase {
    /** A row with everything the table and its neighbours know about an item. */
    private const ROW = ['public_ref' => 'abc', 'id' => 7, 'space_id' => 3, 'sku' => 'SECRET-SKU', 'name' => 'Paper', 'kind' => 'product',
        'description' => " Two lines\nof text ", 'unit_code' => 'KG', 'unit_label' => 'kg', 'unit_price_minor' => 111, 'sale_price_minor' => 990,
        'purchase_price_minor' => 222, 'currency' => 'BRL', 'active' => 1, 'logo_version' => 5, 'created_by' => 'someone', 'custom_fields' => ['x' => 'y'], 'quantity' => 40];

    public function testOnlyThePublishedFieldsLeave(): void {
        self::assertSame(['ref' => 'abc', 'name' => 'Paper', 'kind' => 'product', 'description' => "Two lines\nof text", 'unit' => 'kg',
            'priceMinor' => 990, 'currency' => 'BRL', 'hasImage' => true], PublicPageRules::item(self::ROW, true));
    }

    public function testNoPriceUnlessItIsShownAndSetForSale(): void {
        self::assertNull(PublicPageRules::item(self::ROW, false)['priceMinor']);
        self::assertNull(PublicPageRules::item(['sale_price_minor' => null] + self::ROW, true)['priceMinor']);
        self::assertSame(0, PublicPageRules::item(['sale_price_minor' => 0] + self::ROW, true)['priceMinor']);
    }

    /** @return iterable<string,array{string,string,?string}> */
    public static function contacts(): iterable {
        yield 'none ignores the text' => ['none', 'x', null];
        yield 'e-mail' => ['email', ' sales@example.org ', 'mailto:sales@example.org'];
        yield 'phone' => ['phone', '+55 (11) 5555-0100', 'tel:+551155550100'];
        yield 'website' => ['website', 'https://example.org/shop?a=1', 'https://example.org/shop?a=1'];
    }

    #[DataProvider('contacts')]
    public function testContactsBecomeLinks(string $kind, string $value, ?string $link): void {
        $contact = PublicPageRules::contact($kind, $value);
        self::assertSame($link, $contact === null ? null : PublicPageRules::contactLink($kind, $contact));
    }

    /** @return iterable<string,array{string,string}> */
    public static function refusedContacts(): iterable {
        yield 'unknown kind' => ['fax', '1'];
        yield 'empty e-mail' => ['email', ''];
        yield 'not an e-mail' => ['email', 'a b@example.org'];
        yield 'short phone' => ['phone', '12'];
        yield 'script in a phone' => ['phone', 'javascript:1'];
        yield 'script' => ['website', 'javascript:alert(1)'];
        yield 'without encryption' => ['website', 'http://example.org'];
        yield 'with a password' => ['website', 'https://user:pass@example.org'];
        yield 'quotes' => ['website', 'https://example.org/"onclick'];
        yield 'too long' => ['website', 'https://example.org/' . 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'];
    }

    #[DataProvider('refusedContacts')]
    public function testRefusesAContactThatIsNotOne(string $kind, string $value): void {
        $this->expectExceptionMessage('invalid_catalog_contact');
        PublicPageRules::contact($kind, $value);
    }

    public function testTheTitleIsOneVisibleLine(): void {
        self::assertSame('My shop', PublicPageRules::title('  My shop '));
        foreach (['', '  ', "a\nb", "a\u{202E}b", str_repeat('a', 121)] as $title) {
            try {
                PublicPageRules::title($title);
                self::fail(json_encode($title));
            } catch (DomainException $e) {
                self::assertSame('invalid_catalog_title', $e->getMessage());
            }
        }
    }

    public function testASearchIsShortAndNeverAnError(): void {
        self::assertSame('blue paper', PublicPageRules::search(" blue\npaper "));
        self::assertSame(80, mb_strlen(PublicPageRules::search(str_repeat('é', 200))));
        self::assertSame('', PublicPageRules::search("\xff\xfe"));
    }

    public function testPricesFollowTheCurrencyAndTheLanguage(): void {
        self::assertSame('R$ 1.234,50', str_replace("\u{A0}", ' ', PublicPageRules::price(123450, 'BRL', 'pt_BR')));
        self::assertSame('¥1,234', PublicPageRules::price(1234, 'JPY', 'en_US'));
        self::assertStringContainsString('90,000,000,000.01', PublicPageRules::price(9000000000001, 'BRL', 'en_US'));
    }
}
