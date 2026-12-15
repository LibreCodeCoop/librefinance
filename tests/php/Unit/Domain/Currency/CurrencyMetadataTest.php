<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Currency;

use DomainException;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CurrencyMetadataTest extends TestCase {

    public function testVersion(): void {
        $this->assertSame(1, CurrencyMetadata::VERSION);
    }

    public static function supportedCurrenciesProvider(): array {
        return [
            'AUD' => ['AUD', 2],
            'BRL' => ['BRL', 2],
            'CAD' => ['CAD', 2],
            'CHF' => ['CHF', 2],
            'CLP' => ['CLP', 0],
            'CNY' => ['CNY', 2],
            'EUR' => ['EUR', 2],
            'GBP' => ['GBP', 2],
            'JPY' => ['JPY', 0],
            'KWD' => ['KWD', 3],
            'USD' => ['USD', 2],
        ];
    }

    #[DataProvider('supportedCurrenciesProvider')]
    public function testPrecisionForSupportedCurrencies(string $currency, int $expectedScale): void {
        $this->assertSame($expectedScale, CurrencyMetadata::precision($currency));
        $this->assertSame([
            'currency' => $currency,
            'currencyPrecision' => $expectedScale,
            'currencyMetadataVersion' => 1,
        ], CurrencyMetadata::readMetadata($currency));
    }

    public function testSupportedReturnsExpectedMapping(): void {
        $expected = [
            'AUD' => 2, 'BRL' => 2, 'CAD' => 2, 'CHF' => 2,
            'CLP' => 0, 'CNY' => 2, 'EUR' => 2, 'GBP' => 2,
            'JPY' => 0, 'KWD' => 3, 'USD' => 2,
        ];
        $this->assertSame($expected, CurrencyMetadata::supported());
    }

    public function testCreatableCurrenciesAreAQualifiedSubsetOfTheRegistry(): void {
        $this->assertSame(['BRL' => 2, 'JPY' => 0, 'KWD' => 3], CurrencyMetadata::creatable());
        foreach (CurrencyMetadata::creatable() as $code => $precision) {
            $this->assertSame($precision, CurrencyMetadata::precision($code));
            $this->assertTrue(CurrencyMetadata::isCreatable($code));
        }
        $this->assertSame([
            ['code' => 'BRL', 'precision' => 2],
            ['code' => 'JPY', 'precision' => 0],
            ['code' => 'KWD', 'precision' => 3],
        ], CurrencyMetadata::creatableList());
    }

    #[DataProvider('unsupportedCurrenciesProvider')]
    public function testMalformedCodesAreNeverCreatable(string $currency): void {
        $this->assertFalse(CurrencyMetadata::isCreatable($currency));
    }

    public function testRegisteredButUnqualifiedCurrenciesAreNotCreatable(): void {
        foreach (['USD', 'EUR', 'CLP', 'GBP'] as $code) {
            $this->assertFalse(CurrencyMetadata::isCreatable($code));
        }
    }

    /** @return array<string,array{mixed,mixed,string}> */
    public static function classificationProvider(): array {
        return [
            'creatable BRL' => ['BRL', 2, 'supported_creatable'],
            'creatable JPY' => ['JPY', 0, 'supported_creatable'],
            'creatable KWD' => ['KWD', 3, 'supported_creatable'],
            'rate only USD' => ['USD', 2, 'supported_rate_only'],
            'rate only CLP' => ['CLP', 0, 'supported_rate_only'],
            'JPY at 2' => ['JPY', 2, 'scale_mismatch'],
            'KWD at 2' => ['KWD', 2, 'scale_mismatch'],
            'unknown code' => ['XYZ', 2, 'unsupported_currency'],
            'missing currency' => [null, 2, 'unresolved'],
            'lowercase currency' => ['usd', 2, 'unresolved'],
            'malformed currency' => ['US1', 2, 'unresolved'],
            'missing scale' => ['USD', null, 'unresolved'],
            'string scale' => ['USD', '2', 'unresolved'],
            'negative scale' => ['USD', -1, 'unresolved'],
            'oversized scale' => ['USD', 9, 'unresolved'],
        ];
    }

    #[DataProvider('classificationProvider')]
    public function testClassifyIsAPureReadOnlyRegistryClassification(mixed $currency, mixed $scale, string $expected): void {
        $this->assertSame($expected, CurrencyMetadata::classify($currency, $scale));
        $this->assertSame($expected, CurrencyMetadata::classify($currency, $scale));
    }

    public static function unsupportedCurrenciesProvider(): array {
        return [
            'lowercase_usd' => ['usd'],
            'lowercase_eur' => ['eur'],
            'with_whitespace' => [' USD '],
            'leading_whitespace' => [' USD'],
            'trailing_whitespace' => ['USD '],
            'unknown_code' => ['XYZ'],
            'empty_string' => [''],
            'malformed_code' => ['US1'],
        ];
    }

    #[DataProvider('unsupportedCurrenciesProvider')]
    public function testPrecisionRejectsUnknownLowercaseWhitespaceAndMalformedCodes(string $currency): void {
        $this->assertSame([
            'currency' => $currency,
            'currencyPrecision' => null,
            'currencyMetadataVersion' => 1,
        ], CurrencyMetadata::readMetadata($currency));
        $this->expectException(DomainException::class);
        $this->expectExceptionMessageMatches('/^unsupported_currency$/');
        CurrencyMetadata::precision($currency);
    }
}
