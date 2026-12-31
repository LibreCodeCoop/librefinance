<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace LibreFinance\Tests\Integration;

/** The text of a PDF made by the app, in content order: enough to check what a customer reads or copies. */
final class PdfText {
    public static function of(string $pdf): string {
        $text = '';
        // The compressed bytes may end with a carriage return: it belongs to them, not to the line break.
        preg_match_all('/stream\r?\n(.*?)\nendstream/s', $pdf, $streams);
        foreach ($streams[1] as $stream) {
            $plain = @gzuncompress($stream);
            if ($plain === false || !str_contains($plain, ' Tf')) {
                continue;
            }
            preg_match_all('/\((?:\\\\.|[^\\\\)])*\)|TJ|Tj/s', $plain, $parts);
            foreach ($parts[0] as $part) {
                if ($part === 'TJ' || $part === 'Tj') {
                    $text .= "\n";
                    continue;
                }
                $bytes = strtr(substr($part, 1, -1), ['\\(' => '(', '\\)' => ')', '\\\\' => '\\', '\\r' => "\r"]);
                $text .= mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE');
            }
        }
        // A wrapped sentence reads as one.
        return trim((string)preg_replace('/\s+/u', ' ', $text));
    }
}
