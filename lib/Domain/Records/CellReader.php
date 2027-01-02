<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Records;

use DomainException;

/** Reads numbers, dates and yes/no as people type them. Exact: an amount never becomes a float, and a doubt is an error. */
final class CellReader {
    private const YES = ['1', 'yes', 'y', 'true', 'sim', 's', 'verdadeiro', 'active', 'ativo', 'ativa'];
    private const NO = ['0', 'no', 'n', 'false', 'nao', 'falso', 'inactive', 'inativo', 'inativa', 'archived', 'arquivado'];

    /**
     * @param string $decimal ',' or '.'
     * @param string $dates 'dmy' or 'mdy': how 03/04/2026 is read
     */
    public function __construct(private string $decimal, private string $dates) {
        if (!in_array($decimal, [',', '.'], true) || !in_array($dates, ['dmy', 'mdy'], true)) {
            throw new DomainException('invalid_sheet_options');
        }
    }

    /** Canonical decimal text ("1234.5"): thousands only in whole groups of three, so 10.50 is never read as 1050. */
    public function decimal(string $cell, string $code): string {
        $group = $this->decimal === ',' ? '\.' : ',';
        $point = $this->decimal === ',' ? ',' : '\.';
        $cell = (string)preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $cell);
        if (!preg_match('/^(-?)(\d{1,3}(?:' . $group . '\d{3})+|\d{1,15})(?:' . $point . '(\d+))?$/D', $cell, $m)) {
            throw new DomainException($code);
        }
        $whole = ltrim((string)preg_replace('/\D/', '', $m[2]), '0');
        return $m[1] . ($whole === '' ? '0' : $whole) . (isset($m[3]) ? '.' . $m[3] : '');
    }

    /** Amount in minor units. The currency sign or code in front is accepted, more decimals than the currency has are not. */
    public function money(string $cell, string $currency, int $precision, string $code): int {
        $cell = (string)preg_replace('/^(?:R\$|\$|€|£|' . preg_quote($currency, '/') . ')\s*/iu', '', trim($cell));
        $text = $this->decimal($cell, $code);
        [$whole, $fraction] = [...explode('.', $text, 2), ''];
        $fraction = rtrim($fraction, '0');
        if (strlen($fraction) > $precision || strlen($whole) > 15 || str_starts_with($whole, '-')) {
            throw new DomainException($code);
        }
        $minor = ltrim($whole . str_pad($fraction, $precision, '0'), '0');
        if (strlen($minor) > 15) {
            throw new DomainException($code);
        }
        return (int)$minor;
    }

    /** Amount in minor units back to the text the same options read. */
    public function amount(int $minor, int $precision): string {
        $digits = str_pad((string)$minor, $precision + 1, '0', STR_PAD_LEFT);
        return $precision === 0 ? $digits
            : substr($digits, 0, -$precision) . $this->decimal . substr($digits, -$precision);
    }

    public function number(string $canonical): string {
        return str_replace('.', $this->decimal, $canonical);
    }

    /** @return string YYYY-MM-DD */
    public function date(string $cell, string $code): string {
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T]00:00(?::00)?)?$/D', $cell, $m)) {
            [, $year, $month, $day] = $m;
        } elseif (preg_match('/^(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{4})$/D', $cell, $m)) {
            [, $day, $month, $year] = $m;
            if ($this->dates === 'mdy') {
                [$day, $month] = [$month, $day];
            }
        } else {
            throw new DomainException($code);
        }
        if (!checkdate((int)$month, (int)$day, (int)$year)) {
            throw new DomainException($code);
        }
        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    public function boolean(string $cell, string $code): bool {
        $word = self::fold($cell);
        return in_array($word, self::YES, true) || (in_array($word, self::NO, true) ? false : throw new DomainException($code));
    }

    /** Comparable text: no case, accents, or repeated spaces. */
    public static function fold(string $text): string {
        $text = (string)preg_replace('/\p{Mn}+/u', '', (string)\Normalizer::normalize($text, \Normalizer::FORM_D));
        return trim((string)preg_replace('/\s+/u', ' ', mb_strtolower($text)));
    }
}
