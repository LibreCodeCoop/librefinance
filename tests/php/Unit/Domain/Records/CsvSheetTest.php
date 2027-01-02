<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Records;

use DomainException;
use OCA\LibreFinance\Domain\Records\CsvSheet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CsvSheetTest extends TestCase {
    #[DataProvider('encodings')]
    public function testAccentsInEveryUsualEncoding(string $bytes): void {
        $sheet = CsvSheet::parse($bytes);
        self::assertSame(['Nome', 'Código'], $sheet->header);
        self::assertSame([2 => ['São João', '007']], $sheet->rows);
        self::assertSame(';', $sheet->delimiter);
    }

    public static function encodings(): array {
        $text = "Nome;Código\r\nSão João;007\r\n";
        return [
            'UTF-8' => [$text],
            'UTF-8 with BOM' => ["\u{FEFF}" . $text],
            'Windows-1252' => [mb_convert_encoding($text, 'Windows-1252', 'UTF-8')],
            'UTF-16' => ["\xFF\xFE" . mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')],
        ];
    }

    public function testKeepsLineNumbersQuotesAndMissingCells(): void {
        $sheet = CsvSheet::parse("name,note,extra\n\"A \"\"B\"\", C\",\"two\nlines\"\n\nD,x,y,z\n");
        self::assertSame(['A "B", C', "two\nlines", ''], $sheet->rows[2]);
        self::assertSame(['D', 'x', 'y', 'z'], $sheet->rows[4], 'the blank line keeps its number');
    }

    public function testDelimiterIgnoresTextInQuotes(): void {
        self::assertSame("\t", CsvSheet::parse("\"a;b;c\"\tb\n1\t2\n")->delimiter);
        self::assertSame(',', CsvSheet::parse("name\nA\n")->delimiter);
    }

    public function testWhatIsWrittenCannotRunAndReadsBackTheSame(): void {
        $cells = ['=1+1', '+55 21 0000-0000', '-5', '@x', ' =2', 'plain', "it's", '007', 'a;"b"'];
        $csv = CsvSheet::write([array_fill(0, count($cells), 'h'), $cells], ';');
        self::assertStringStartsWith("\u{FEFF}", $csv);
        foreach (["\"'=1+1\"", "\"'+55 21 0000-0000\"", "\"'-5\"", "\"'@x\"", "\"' =2\""] as $safe) {
            self::assertStringContainsString($safe, $csv);
        }
        self::assertSame(array_map(trim(...), $cells), CsvSheet::parse($csv)->rows[2]);
    }

    #[DataProvider('refused')]
    public function testRefuses(string $bytes, string $code): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($code);
        CsvSheet::parse($bytes);
    }

    public static function refused(): array {
        return [
            'xlsx or ods' => ["PK\x03\x04rest", 'sheet_not_csv'],
            'xls' => ["\xD0\xCF\x11\xE0rest", 'sheet_not_csv'],
            'binary' => ["a,b\n\x00\x01,c\n", 'sheet_not_csv'],
            'empty' => ["\r\n \r\n", 'sheet_empty'],
            'heading only' => ["name,kind\n", 'sheet_empty'],
            'bytes' => [str_repeat('a', CsvSheet::MAX_BYTES + 1), 'sheet_too_large'],
            'rows' => ["n\n" . str_repeat("a\n", CsvSheet::MAX_ROWS + 1), 'sheet_too_many_rows'],
            'columns' => [str_repeat('a,', CsvSheet::MAX_COLUMNS) . "a\n1\n", 'sheet_too_many_columns'],
            'cell' => ["n\n" . str_repeat('a', 5001) . "\n", 'sheet_cell_too_long'],
        ];
    }
}
