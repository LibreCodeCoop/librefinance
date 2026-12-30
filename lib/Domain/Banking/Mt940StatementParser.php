<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DateTimeImmutable;
use DomainException;

/**
 * Strict, bounded reader of SWIFT MT940 customer statements, with or without the SWIFT envelope.
 *
 * Each message is one page (:28C:); intermediate balances (:60M:/:62M:) join the pages. MT942 has no opening
 * balance and is refused.
 */
final class Mt940StatementParser {
    public const MAX_BYTES = 1048576;

    /**
     * @return array{account:string,currency:string,openingMinor:int,closingMinor:int,from:?string,through:?string,
     *     rows:list<array{id:string,date:string,value_date:?string,amount_minor:int,description:string}>}
     */
    public static function parse(string $bytes, string $currency, int $precision): array {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new DomainException('statement_too_large');
        }
        $pages = [];
        $page = null;
        $entryNumber = 0;
        foreach (self::fields(self::decode($bytes)) as [$tag, $value]) {
            if ($tag === '20') {
                if ($page !== null) {
                    $pages[] = self::finish($page);
                }
                $page = ['account' => null, 'opening' => null, 'closing' => null, 'entries' => []];
                continue;
            }
            if ($page === null) {
                throw new DomainException('invalid_statement_file');
            }
            switch ($tag) {
                case '25': case '25P':
                    $page['account'] = StatementPages::text(explode("\n", $value)[0]);
                    break;
                case '60F': case '60M':
                    $page['opening'] = self::balance($value, $currency, $precision, $page['opening'] !== null);
                    break;
                case '62F': case '62M':
                    $page['closing'] = self::balance($value, $currency, $precision, $page['closing'] !== null);
                    break;
                case '61':
                    ++$entryNumber;
                    // An entry outside its balances belongs to nothing that can be checked.
                    if ($page['opening'] === null || $page['closing'] !== null) {
                        throw new DomainException('invalid_statement_file');
                    }
                    try {
                        $page['entries'][] = self::entry($value, $precision);
                    } catch (DomainException $e) {
                        throw new StatementParseException($e, $entryNumber);
                    }
                    break;
                case '86':
                    // After the closing balance it describes the statement, not an entry.
                    $last = count($page['entries']) - 1;
                    if ($page['closing'] === null && $last >= 0) {
                        $description = self::describe($value);
                        if ($description !== '') {
                            $page['entries'][$last]['description'] = $description;
                        }
                    }
                    break;
            }
        }
        if ($page !== null) {
            $pages[] = self::finish($page);
        }
        return StatementPages::assemble('mt940', $pages);
    }

    /** Valid UTF-8 is kept; other bytes are read as Windows-1252, which also covers ISO-8859-1 letters. */
    private static function decode(string $bytes): string {
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
        }
        if ($bytes === '' || str_contains($bytes, "\0")) {
            throw new DomainException('invalid_statement_file');
        }
        $text = mb_check_encoding($bytes, 'UTF-8') ? $bytes
            : mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    /** @return list<array{0:string,1:string}> Tag and value; envelope blocks and page ends are dropped. */
    private static function fields(string $text): array {
        $fields = [];
        $open = false;
        foreach (explode("\n", $text) as $line) {
            $line = rtrim((string)preg_replace('/^(?:\{[1235]:.*?\})*\{4:\s*/', '', $line));
            if (preg_match('/^:(\d{2}[A-Z]?):(.*)$/D', $line, $m) === 1) {
                $fields[] = [$m[1], $m[2]];
                $open = true;
            } elseif ($line === '-' || str_starts_with($line, '-}') || preg_match('/^\{[1235]:/', $line) === 1) {
                $open = false;
            } elseif ($open && $line !== '') {
                $fields[count($fields) - 1][1] .= "\n" . $line;
            } elseif (!$open && $line !== '' && $fields !== []) {
                // Text after a page end that is not a new field: a damaged file.
                throw new DomainException('invalid_statement_file');
            }
        }
        return $fields;
    }

    /** @return array<string,mixed> */
    private static function finish(array $page): array {
        if ($page['account'] === null || $page['account'] === '') {
            throw new DomainException('statement_accounts');
        }
        if ($page['opening'] === null || $page['closing'] === null) {
            throw new DomainException('statement_balance_missing');
        }
        return ['account' => $page['account'], 'currency' => $page['opening']['currency'],
            'openingMinor' => $page['opening']['minor'], 'closingMinor' => $page['closing']['minor'],
            // The opening balance is dated the day before or the first day, depending on the bank.
            'from' => null, 'through' => $page['closing']['date'], 'entries' => $page['entries']];
    }

    /** @return array{minor:int,date:string,currency:string} */
    private static function balance(string $value, string $currency, int $precision, bool $repeated): array {
        if ($repeated || preg_match('/^([CD])(\d{6})([A-Z]{3})(\d{1,15},\d{0,3})$/D', trim($value), $m) !== 1) {
            throw new DomainException('statement_balance_missing');
        }
        if ($m[3] !== $currency) {
            throw new DomainException('bank_import_currency_mismatch');
        }
        $minor = StatementPages::minor($m[4], $precision);
        return ['minor' => $m[1] === 'D' ? -$minor : $minor, 'date' => self::day($m[2]), 'currency' => $m[3]];
    }

    /** @return array{date:string,valueDate:?string,amountMinor:int,reference:string,description:string} */
    private static function entry(string $value, int $precision): array {
        [$first, $extra] = explode("\n", $value, 2) + [1 => ''];
        if (preg_match('/^(\d{6})(\d{4})?(R?[CD])([A-Z])?(\d{1,15},\d{0,3})([A-Z][A-Z0-9]{3})(.*)$/Du', $first, $m) !== 1) {
            throw new DomainException('invalid_statement_row');
        }
        $valueDate = self::day($m[1]);
        $minor = StatementPages::minor($m[5], $precision);
        // RC reverses a credit, so money leaves; RD reverses a debit, so money comes back.
        $amount = in_array($m[3], ['C', 'RD'], true) ? $minor : -$minor;
        [$own, $bank] = explode('//', $m[7], 2) + [1 => ''];
        $own = trim($own) === 'NONREF' ? '' : trim($own);
        $description = StatementPages::text($extra);
        if ($description === '') {
            $description = StatementPages::text($own !== '' ? $own : $bank);
        }
        return ['date' => $m[2] === '' ? $valueDate : self::entryDay($valueDate, $m[2]), 'valueDate' => $valueDate,
            'amountMinor' => $amount, 'reference' => trim($bank),
            'description' => $description !== '' ? $description : $m[6]];
    }

    /** The entry date has no year: it is the one closest to the value date (31 December against 2 January). */
    private static function entryDay(string $valueDate, string $monthDay): string {
        $value = new DateTimeImmutable($valueDate);
        $best = null;
        foreach ([-1, 0, 1] as $shift) {
            $year = (int)$value->format('Y') + $shift;
            if (!checkdate((int)substr($monthDay, 0, 2), (int)substr($monthDay, 2), $year)) {
                continue;
            }
            $day = sprintf('%04d-%s-%s', $year, substr($monthDay, 0, 2), substr($monthDay, 2));
            $distance = (int)$value->diff(new DateTimeImmutable($day))->days;
            if ($best === null || $distance < $best[0]) {
                $best = [$distance, $day];
            }
        }
        return $best[1] ?? throw new DomainException('invalid_statement_date');
    }

    private static function day(string $short): string {
        $year = 2000 + (int)substr($short, 0, 2);
        if (!checkdate((int)substr($short, 2, 2), (int)substr($short, 4, 2), $year)) {
            throw new DomainException('invalid_statement_date');
        }
        return $year . '-' . substr($short, 2, 2) . '-' . substr($short, 4, 2);
    }

    /** Name and purpose of :86:, from its numbered (?20), coded (/REMI/) or free form. */
    private static function describe(string $value): string {
        $joined = str_replace("\n", '', $value);
        if (preg_match('/^\d{3}\?\d{2}/', $joined) === 1) {
            preg_match_all('/\?(\d{2})([^?]*)/', $joined, $m, PREG_SET_ORDER);
            $name = $purpose = $kind = '';
            foreach ($m as [, $code, $text]) {
                if ($code === '32' || $code === '33') {
                    $name .= $text;
                } elseif (($code >= '20' && $code <= '29') || ($code >= '60' && $code <= '63')) {
                    $purpose .= $text;
                } elseif ($code === '00') {
                    $kind = $text;
                }
            }
            $text = StatementPages::text($name . ' ' . $purpose);
            return $text !== '' ? $text : StatementPages::text($kind);
        }
        if (preg_match('#^/[A-Z]{2,4}/#', $joined) === 1) {
            $parts = [];
            foreach (['NAME', 'REMI'] as $code) {
                if (preg_match('#/' . $code . '/(.*?)(?=/(?:[A-Z]{4}|[A-Z]{2,3})/|$)#', $joined, $m) === 1) {
                    $parts[] = trim($m[1], '/ ');
                }
            }
            if ($parts !== []) {
                return StatementPages::text(implode(' ', $parts));
            }
        }
        return StatementPages::text($value);
    }
}
