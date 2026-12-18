<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Files;

use DomainException;

/**
 * Path templates for files written to Nextcloud: literal text and placeholders, each "/" a folder and
 * the last segment the file name (the caller appends the file's own extension). No template language:
 * {name}, {name:N} (digits are zero padded to N, text is cut to N characters) and {name?default} (used
 * when the value is empty; without it an empty value vanishes and the separators left over are cleaned).
 *
 * Values never create folders or leave the root: / \ : * ? " < > | and control characters are removed,
 * invisible format characters are removed, repeated spaces collapse, and a segment made only of dots never
 * appears. Nothing here touches files.
 */
final class PathTemplate {
    public const MAX_TEMPLATE = 255;
    /** Bytes per rendered segment (UTF-8), below the 255-byte name limit with room for extension and suffix. */
    public const MAX_SEGMENT = 200;
    public const DATE_PLACEHOLDERS = ['year', 'yy', 'month', 'month_name', 'month_short', 'day', 'yyyymm',
        'yyyymmdd'];
    public const FIELD_PLACEHOLDERS = ['number', 'document_number', 'description', 'category', 'contact',
        'contact_tax_id', 'bank_account', 'kind', 'space', 'cnpj', 'nfse_number', 'chave_acesso', 'rps_number',
        'customer_name', 'customer_tax_id'];
    private const TOKEN = '/\{([a-z_]+)(?::([1-9][0-9]?))?(?:\?([^{}\/]{1,40}))?\}/u';
    private const FORBIDDEN = '/[\\\\:*?"<>|\p{Cc}\p{Cf}]/u';
    private const MONTHS = [
        'pt' => ['Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro',
            'Outubro', 'Novembro', 'Dezembro'],
        'en' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September',
            'October', 'November', 'December'],
    ];

    /** @return list<string> every placeholder name */
    public static function placeholders(): array {
        return [...self::DATE_PLACEHOLDERS, ...self::FIELD_PLACEHOLDERS];
    }

    /** Refuse anything but known placeholders, safe literal text and segments that are not only dots. */
    public static function validate(string $template): void {
        if ($template === '' || !mb_check_encoding($template, 'UTF-8') || mb_strlen($template) > self::MAX_TEMPLATE
            || str_starts_with($template, '/') || str_ends_with($template, '/')) {
            throw new DomainException('invalid_file_template');
        }
        foreach (explode('/', $template) as $segment) {
            $literal = preg_replace_callback(self::TOKEN, static function (array $m): string {
                if (!in_array($m[1], self::placeholders(), true)) {
                    throw new DomainException('unknown_file_placeholder');
                }
                if (isset($m[3]) && $m[3] !== '' && preg_match(self::FORBIDDEN, $m[3]) === 1) {
                    throw new DomainException('invalid_file_template');
                }
                return 'x';
            }, $segment);
            if ($literal === null || str_contains($literal, '{') || str_contains($literal, '}')
                || preg_match(self::FORBIDDEN, $literal) === 1 || preg_match('/\A[\s.]*\z/u', $literal) === 1) {
                throw new DomainException('invalid_file_template');
            }
        }
    }

    /**
     * Render a template into path segments (folders, then the file name without extension).
     *
     * @param array<string,?string> $values field placeholders by name, and 'date' (YYYY-MM-DD) for the date ones
     * @param string $language month names: pt (default) or en
     * @return list<string>
     */
    public static function render(string $template, array $values, string $language = 'pt'): array {
        self::validate($template);
        $months = self::MONTHS[$language] ?? self::MONTHS['pt'];
        $resolved = [];
        foreach (self::FIELD_PLACEHOLDERS as $name) {
            $resolved[$name] = self::clean((string)($values[$name] ?? ''));
        }
        $date = self::date($values['date'] ?? null);
        if ($date !== null) {
            [$y, $m, $d] = $date;
            $month = $months[(int)$m - 1];
            $resolved += ['year' => $y, 'yy' => substr($y, 2), 'month' => $m, 'month_name' => $month,
                'month_short' => mb_substr($month, 0, 3), 'day' => $d, 'yyyymm' => $y . $m, 'yyyymmdd' => $y . $m . $d];
        }
        $segments = [];
        $parts = explode('/', $template);
        foreach ($parts as $index => $segment) {
            $text = preg_replace_callback(self::TOKEN, static function (array $m) use ($resolved): string {
                if (!array_key_exists($m[1], $resolved) && !(isset($m[3]) && $m[3] !== '')) {
                    throw new DomainException('file_date_required');
                }
                $value = $resolved[$m[1]] ?? '';
                if ($value === '' && isset($m[3]) && $m[3] !== '') {
                    $value = self::clean($m[3]);
                }
                $width = isset($m[2]) && $m[2] !== '' ? (int)$m[2] : null;
                if ($width !== null && $value !== '') {
                    $value = ctype_digit($value) ? str_pad($value, $width, '0', STR_PAD_LEFT)
                        : rtrim(mb_substr($value, 0, $width));
                }
                return $value;
            }, $segment);
            $text = self::tidy((string)$text);
            if (strlen($text) > self::MAX_SEGMENT) {
                // Bytes, not characters: names are limited in bytes, and the extension and a " (2)" come later.
                $text = self::tidy(mb_strcut($text, 0, self::MAX_SEGMENT, 'UTF-8'));
            }
            if ($text === '') {
                if ($index === count($parts) - 1) {
                    throw new DomainException('file_name_empty');
                }
                continue; // an empty folder level vanishes
            }
            $segments[] = $text;
        }
        return $segments;
    }

    /** A value is text inside one segment: no separators, reserved or control characters. */
    private static function clean(string $value): string {
        $value = (string)preg_replace(self::FORBIDDEN, '', str_replace('/', ' ', $value));
        return trim((string)preg_replace('/\s+/u', ' ', $value));
    }

    /** Clean what an empty value leaves behind: repeated separators, and separators or dots at the edges. */
    private static function tidy(string $text): string {
        $text = (string)preg_replace('/\s+/u', ' ', $text);
        $text = (string)preg_replace('/(?:\s*-\s*){2,}/u', ' - ', $text);
        $text = (string)preg_replace('/\s*-\s*_|_\s*-\s*/u', '_', $text);
        $text = (string)preg_replace('/_{2,}/u', '_', $text);
        $text = (string)preg_replace('/\(\s*\)|\[\s*\]/u', '', $text);
        return (string)preg_replace('/\A[\s\-_.]+|[\s\-_.]+\z/u', '', $text);
    }

    /** @return ?array{string,string,string} year, month, day */
    private static function date(?string $date): ?array {
        if ($date === null || $date === '') {
            return null;
        }
        if (preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/D', $date, $m) !== 1
            || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            throw new DomainException('invalid_file_date');
        }
        return [$m[1], $m[2], $m[3]];
    }
}
