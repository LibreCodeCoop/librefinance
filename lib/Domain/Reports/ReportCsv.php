<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Reports;

/** A CSV file that a spreadsheet opens as data: text is never read as a formula. */
final class ReportCsv {
    /** @param list<list<string|int|null>> $rows */
    public static function build(array $rows): string {
        return "\u{FEFF}" . implode("\r\n", array_map(
            static fn(array $row): string => implode(',', array_map(self::cell(...), $row)), $rows)) . "\r\n";
    }

    private static function cell(string|int|null $value): string {
        $text = (string)$value;
        $amount = preg_match('/^-?\d+(\.\d+)?$/D', $text) === 1;
        if (!$amount && preg_match('/^\s*[=+\-@\t\r]/', $text) === 1) {
            $text = "'" . $text;
        }
        return preg_match('/[",\r\n]/', $text) === 1 ? '"' . str_replace('"', '""', $text) . '"' : $text;
    }
}
