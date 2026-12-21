<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use DomainException;
use OCA\LibreFinance\PublicAPI\FiscalDocument;
use OCA\LibreFinance\Service\FiscalDocumentService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FiscalDocumentServiceTest extends TestCase {
    private static function doc(string $key, string $competence = '2026-12-10'): FiscalDocument {
        return new FiscalDocument($key, 'nfse', 'outbound', 'authorized', '1', 1766300000, $competence, '11222333000181', null, 100, 'BRL');
    }

    public function testAcceptsAValidRange(): void {
        FiscalDocumentService::assertRange('2026-01-01', '2026-12-31');
        FiscalDocumentService::assertRange('2026-12-01', '2026-12-01');
        $this->addToAssertionCount(2);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function badRanges(): iterable {
        yield 'empty' => ['', '2026-12-31', 'invalid_date'];
        yield 'not a date' => ['2026-02-30', '2026-03-01', 'invalid_date'];
        yield 'reversed' => ['2026-12-31', '2026-12-01', 'invalid_fiscal_document_range'];
        yield 'too long' => ['2024-01-01', '2025-01-01', 'invalid_fiscal_document_range'];
    }

    #[DataProvider('badRanges')]
    public function testRejectsBadRanges(string $from, string $to, string $error): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($error);
        FiscalDocumentService::assertRange($from, $to);
    }

    public function testAcceptsAnOrderedPageInsideTheRange(): void {
        FiscalDocumentService::assertPage([self::doc('A1'), self::doc('A2', '2026-12-31')], '2026-12-01', '2026-12-31', '');
        FiscalDocumentService::assertPage([self::doc('B')], '2026-12-01', '2026-12-31', 'A9');
        FiscalDocumentService::assertPage([], '2026-12-01', '2026-12-31', '');
        $this->addToAssertionCount(3);
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function badPages(): iterable {
        yield 'not a list' => [['x' => null], ''];
        yield 'not documents' => [['A'], ''];
        yield 'unordered' => [[self::doc('B'), self::doc('A')], ''];
        yield 'duplicated' => [[self::doc('A'), self::doc('A')], ''];
        yield 'not after cursor' => [[self::doc('A')], 'A'];
        yield 'out of range' => [[self::doc('A', '2026-11-30')], ''];
    }

    #[DataProvider('badPages')]
    public function testRejectsInvalidPages(mixed $page, string $after): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('fiscal_source_invalid');
        FiscalDocumentService::assertPage($page, '2026-12-01', '2026-12-31', $after);
    }

    public function testRejectsOversizedPages(): void {
        $page = [];
        for ($i = 0; $i < FiscalDocumentService::PAGE_SIZE + 2; $i++) {
            $page[] = self::doc(sprintf('K%05d', $i));
        }
        $this->expectExceptionMessage('fiscal_source_invalid');
        FiscalDocumentService::assertPage($page, '2026-12-01', '2026-12-31', '');
    }
}
