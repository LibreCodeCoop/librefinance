<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Records;

use DomainException;

/** One CSV sheet as text: every cell stays a string, so leading zeros survive. Nothing is evaluated. */
final class CsvSheet {
    public const MAX_BYTES = 1048576;
    public const MAX_ROWS = 2000;
    public const MAX_COLUMNS = 80;
    private const MAX_CELL = 5000;
    private const BOM = "\u{FEFF}";

    /**
     * @param list<string> $header
     * @param array<int,list<string>> $rows by line number of the sheet: the first row under the header is 2
     */
    private function __construct(public readonly array $header, public readonly array $rows,
        public readonly string $delimiter) {}

    public static function parse(string $bytes): self {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new DomainException('sheet_too_large');
        }
        // XLSX and ODS are ZIP archives, old XLS files a compound document.
        if (str_starts_with($bytes, "PK\x03\x04") || str_starts_with($bytes, "\xD0\xCF\x11\xE0")) {
            throw new DomainException('sheet_not_csv');
        }
        $text = self::utf8($bytes);
        if (trim($text) === '') {
            throw new DomainException('sheet_empty');
        }
        $delimiter = self::delimiter($text);
        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, $text);
        rewind($stream);
        $header = null;
        $rows = [];
        $line = 0;
        try {
            while (($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
                $line++;
                $cells = array_map(static fn(?string $cell): string => self::cell((string)$cell), $cells);
                if (implode('', $cells) === '') {
                    continue; // blank lines keep their number, so a message points at the right row
                }
                if (count($cells) > self::MAX_COLUMNS) {
                    throw new DomainException('sheet_too_many_columns');
                }
                if ($header === null) {
                    $header = $cells;
                    continue;
                }
                if (count($rows) === self::MAX_ROWS) {
                    throw new DomainException('sheet_too_many_rows');
                }
                $rows[$line] = array_pad($cells, count($header), '');
            }
        } finally {
            fclose($stream);
        }
        if ($rows === []) {
            throw new DomainException('sheet_empty');
        }
        return new self($header, $rows, $delimiter);
    }

    /**
     * CSV that opens in a spreadsheet: BOM for the accents, and no cell can start a formula.
     *
     * @param iterable<list<string>> $rows
     */
    public static function write(iterable $rows, string $delimiter): string {
        $out = self::BOM;
        foreach ($rows as $cells) {
            $out .= implode($delimiter, array_map(static fn(string $cell): string =>
                '"' . str_replace('"', '""', self::neutralize($cell)) . '"', $cells)) . "\r\n";
        }
        return $out;
    }

    /** A leading apostrophe makes spreadsheets show the cell as text instead of running it. */
    public static function neutralize(string $cell): string {
        return preg_match('/^\s*[=+\-@\t\r]/u', $cell) ? "'" . $cell : $cell;
    }

    private static function cell(string $cell): string {
        if (strlen($cell) > self::MAX_CELL * 4 || mb_strlen($cell) > self::MAX_CELL) {
            throw new DomainException('sheet_cell_too_long');
        }
        // The apostrophe an export added comes off, so "+55 21" returns as it was.
        return trim((string)preg_replace("/^'(?=\\s*[=+\\-@\\t\\r])/u", '', $cell));
    }

    private static function utf8(string $bytes): string {
        if (str_starts_with($bytes, "\xFF\xFE") || str_starts_with($bytes, "\xFE\xFF")) {
            $bytes = (string)mb_convert_encoding(substr($bytes, 2), 'UTF-8', $bytes[0] === "\xFF" ? 'UTF-16LE' : 'UTF-16BE');
        } elseif (!mb_check_encoding($bytes, 'UTF-8')) {
            // What spreadsheets write as plain "CSV" on Windows in Portuguese and other western languages.
            $bytes = (string)mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        }
        if (str_starts_with($bytes, self::BOM)) {
            $bytes = substr($bytes, strlen(self::BOM));
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $bytes)) {
            throw new DomainException('sheet_not_csv');
        }
        return $bytes;
    }

    /** The separator most used in the header row, outside quotes. */
    private static function delimiter(string $text): string {
        $first = (string)preg_replace('/"[^"]*"/', '', $text);
        $first = strtok(ltrim($first, "\r\n"), "\r\n") ?: '';
        $best = ',';
        foreach ([';', "\t"] as $candidate) {
            if (substr_count($first, $candidate) > substr_count($first, $best)) {
                $best = $candidate;
            }
        }
        return $best;
    }
}
