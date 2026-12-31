<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Documents;

use DateTimeImmutable;
use DomainException;

/** Exact text of amounts, dates and fixed words of a customer document, in the document's language. */
final class DocumentText {
    public const LANGUAGES = ['pt_BR', 'en'];

    /** Dates are written with the month's name in English, so nobody abroad swaps day and month. */
    private const MONTHS_EN = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    public static function requireLanguage(string $language): string {
        if (!in_array($language, self::LANGUAGES, true)) {
            throw new DomainException('invalid_document_language');
        }
        return $language;
    }

    /**
     * Integer arithmetic on the minor units, never a float: "BRL 1.234,56" or "BRL 1,234.56". The currency
     * code is written instead of its symbol, which other countries may share.
     */
    public static function money(int $minor, string $currency, int $precision, string $language): string {
        [$group, $decimal] = $language === 'pt_BR' ? ['.', ','] : [',', '.'];
        $digits = str_pad(ltrim((string)$minor, '-'), $precision + 1, '0', STR_PAD_LEFT);
        $whole = $precision === 0 ? $digits : substr($digits, 0, -$precision);
        $text = (string)preg_replace('/\B(?=(\d{3})+(?!\d))/', $group, $whole);
        if ($precision > 0) {
            $text .= $decimal . substr($digits, -$precision);
        }
        return $currency . ' ' . ($minor < 0 ? '-' : '') . $text;
    }

    public static function integer(int $value, string $language): string {
        $text = (string)preg_replace('/\B(?=(\d{3})+(?!\d))/', $language === 'pt_BR' ? '.' : ',', ltrim((string)$value, '-'));
        return ($value < 0 ? '-' : '') . $text;
    }

    /** A YYYY-MM-DD date: 31/12/2026 or 31 Dec 2026. */
    public static function date(string $date, string $language): string {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new DomainException('invalid_date');
        }
        return $language === 'pt_BR' ? $parsed->format('d/m/Y')
            : $parsed->format('j') . ' ' . self::MONTHS_EN[(int)$parsed->format('n') - 1] . ' ' . $parsed->format('Y');
    }

    /** User text as HTML text: no markup survives, line breaks are kept. */
    public static function html(?string $text): string {
        return str_replace(["\r\n", "\r", "\n"], '<br>',
            htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'));
    }
}
