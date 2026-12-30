<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Documents;

use OCA\LibreFinance\Domain\Documents\DocumentSettingsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocumentSettingsServiceTest extends TestCase {
    public function testNormalizesBankDetailsAndEmptyTexts(): void {
        $settings = DocumentSettingsService::normalize(['language' => 'en', 'companyId' => 7, 'bank' => ['holder' => ' Ana ',
            'iban' => 'de89 3704 0044 0532 0130 00', 'swift' => 'cobadeffxxx'], 'notes' => " a\r\nb ", 'footer' => '  ']);
        self::assertSame('DE89 3704 0044 0532 0130 00', $settings['bank']['iban']);
        self::assertSame('COBADEFFXXX', $settings['bank']['swift']);
        self::assertSame('Ana', $settings['bank']['holder']);
        self::assertNull($settings['bank']['account']);
        self::assertSame("a\nb", $settings['notes']);
        self::assertNull($settings['footer']);
    }

    /** @return array<string,array{array<string,mixed>,string}> */
    public static function invalid(): array {
        return [
            'one digit changed' => [['bank' => ['iban' => 'DE88370400440532013000']], 'invalid_document_iban'],
            'short SWIFT' => [['bank' => ['swift' => 'COBADE']], 'invalid_document_swift'],
            'unknown bank field' => [['bank' => ['password' => 'x']], 'invalid_document_settings'],
            'unknown field' => [['logo' => 'x'], 'invalid_document_settings'],
            'language' => [['language' => 'fr'], 'invalid_document_language'],
            'long notes' => [['notes' => str_repeat('x', 2001)], 'invalid_document_text'],
            'control character' => [['footer' => "a\0b"], 'invalid_document_text'],
            'line break in one line' => [['bank' => ['holder' => "a\nb"]], 'invalid_document_text'],
        ];
    }

    /** @param array<string,mixed> $input */
    #[DataProvider('invalid')]
    public function testRefusesInvalidInput(array $input, string $error): void {
        $this->expectExceptionMessage($error);
        DocumentSettingsService::normalize($input);
    }
}
