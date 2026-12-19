<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Files;

use DomainException;
use OCA\LibreFinance\Domain\Files\PathTemplate;
use OCA\LibreFinance\Service\FileLayoutService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PathTemplateTest extends TestCase {
    private const VALUES = ['date' => '2026-11-05', 'number' => '343', 'description' => 'Synthetic tax',
        'document_number' => 'NF 1234', 'contact' => 'Synthetic Vendor', 'kind' => 'comprovante',
        'bank_account' => 'Bank A'];

    public function testDefaultsRenderTodaysLayout(): void {
        self::assertSame(['2026_Comprovantes de Pagamento', '11 - Novembro', '343 - Synthetic tax_202611_CP'],
            PathTemplate::render(FileLayoutService::DEFAULTS['receipt'], self::VALUES));
        self::assertSame(['2026_Comprovantes de Pagamento', '11 - Novembro', '343 - Synthetic tax_202611'],
            PathTemplate::render(FileLayoutService::DEFAULTS['supplier_document'], self::VALUES));
        self::assertSame(['2026_Comprovantes de Pagamento', '11 - Novembro', 'NFSe', '2026000123'],
            PathTemplate::render(FileLayoutService::DEFAULTS['nfse'], ['nfse_number' => '2026000123'] + self::VALUES));
        self::assertSame(['2026_Comprovantes de Pagamento', '11 - Novembro', 'Portal', 'NF 1234 - Synthetic Vendor_20261105'],
            PathTemplate::render(FileLayoutService::DEFAULTS['portal_upload'], self::VALUES));
        self::assertSame(['2026_Comprovantes de Pagamento', '11 - Novembro', 'Portal', 'NF 1234 - cliente_20261105'],
            PathTemplate::render(FileLayoutService::DEFAULTS['portal_upload'], ['contact' => null] + self::VALUES));
        foreach (FileLayoutService::DEFAULTS as $template) {
            PathTemplate::validate($template);
        }
    }

    public function testModifiersPadCutAndDefault(): void {
        self::assertSame(['Bank A', '2026', '11', '0343 - Synth'],
            PathTemplate::render('{bank_account}/{year}/{month:2}/{number:4} - {description:5}', self::VALUES));
        self::assertSame(['Fornecedores', 'Synthetic Vendor', '2026', '20261105 - sem-numero_comprovante'],
            PathTemplate::render('Fornecedores/{contact}/{year}/{yyyymmdd} - {document_number?sem-numero}_{kind}',
                ['document_number' => ''] + self::VALUES));
        self::assertSame(['26-Nov-05'], PathTemplate::render('{yy}-{month_short}-{day}', self::VALUES));
        self::assertSame(['November'], PathTemplate::render('{month_name}', self::VALUES, 'en'));
    }

    public function testEmptyValuesVanishWithTheirSeparators(): void {
        self::assertSame(['2026_Comprovantes de Pagamento', '11 - Novembro', '343_202611_CP'],
            PathTemplate::render(FileLayoutService::DEFAULTS['receipt'], ['description' => ''] + self::VALUES));
        // An empty folder level vanishes; an empty file name is refused.
        self::assertSame(['2026', '343'], PathTemplate::render('{year}/{contact_tax_id}/{number}', self::VALUES));
        $this->expectExceptionMessage('file_name_empty');
        PathTemplate::render('{year}/{contact_tax_id}', self::VALUES);
    }

    public function testValuesNeverCreateFoldersOrLeaveTheRoot(): void {
        $hostile = ['description' => '../../etc/pass:wd*?"<>|' . "\x01\t  x", 'contact' => '..'] + self::VALUES;
        self::assertSame(['etc passwd x'], PathTemplate::render('{description}', $hostile));
        self::assertSame(['2026', '343'], PathTemplate::render('{year}/{contact}/{number}', $hostile));
        foreach (PathTemplate::render(FileLayoutService::DEFAULTS['receipt'], $hostile) as $segment) {
            self::assertStringNotContainsString('/', $segment);
            self::assertNotSame('..', $segment);
        }
        self::assertSame(200, mb_strlen(PathTemplate::render('{description}',
            ['description' => str_repeat('a', 500)] + self::VALUES)[0]));
    }

    /** @return array<string,array{string,string}> */
    public static function invalid(): array {
        return [
            'empty' => ['', 'invalid_file_template'],
            'absolute' => ['/{year}', 'invalid_file_template'],
            'trailing slash' => ['{year}/', 'invalid_file_template'],
            'empty folder' => ['{year}//{number}', 'invalid_file_template'],
            'dot dot' => ['{year}/../{number}', 'invalid_file_template'],
            'dot' => ['./{number}', 'invalid_file_template'],
            'reserved literal' => ['{year}:{number}', 'invalid_file_template'],
            'backslash' => ['{year}\\{number}', 'invalid_file_template'],
            'stray brace' => ['{year}/{number', 'invalid_file_template'],
            'unknown' => ['{year}/{password}', 'unknown_file_placeholder'],
            'bad default' => ['{number?a:b}', 'invalid_file_template'],
            'too long' => [str_repeat('a', 256), 'invalid_file_template'],
        ];
    }

    #[DataProvider('invalid')]
    public function testInvalidTemplatesAreRefused(string $template, string $code): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($code);
        PathTemplate::validate($template);
    }

    public function testDatePlaceholdersNeedADate(): void {
        $this->expectExceptionMessage('file_date_required');
        PathTemplate::render('{year}/{number}', ['number' => '1']);
    }

    public function testDatePlaceholderWithDefaultNeedsNoDate(): void {
        self::assertSame(['sem-data', '1'], PathTemplate::render('{year?sem-data}/{number}', ['number' => '1']));
    }

    public function testSegmentsAreCutInBytesAndInvisibleCharactersRemoved(): void {
        $segment = PathTemplate::render('{description}', ['description' => str_repeat('é', 300)] + self::VALUES)[0];
        self::assertLessThanOrEqual(PathTemplate::MAX_SEGMENT, strlen($segment));
        self::assertTrue(mb_check_encoding($segment, 'UTF-8'));
        self::assertSame(['abc'], PathTemplate::render('{description}', ['description' => "a\u{202E}b\u{200B}c"] + self::VALUES));
    }

    public function testInvalidDateIsRefused(): void {
        $this->expectExceptionMessage('invalid_file_date');
        PathTemplate::render('{year}/{number}', ['date' => '2026-02-30', 'number' => '1']);
    }
}
