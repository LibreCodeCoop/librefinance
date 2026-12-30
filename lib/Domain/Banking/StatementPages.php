<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DomainException;

/**
 * Rules shared by the bank statements that declare their balances (CAMT.053 and MT940).
 *
 * A file holds one or more pages of ONE account in ONE currency. Every page must balance and start where the
 * previous one ended, so a lost page or an unread entry refuses the whole file instead of importing part of it.
 */
final class StatementPages {
    public const MAX_ROWS = 500;
    private const MAX_MINOR = 9000000000000;

    /** Format of the content, whatever the file name says: camt053, mt940 or null. */
    public static function detect(string $bytes): ?string {
        // UTF-16 files carry a NUL in each ASCII character; it says nothing about the format.
        $head = str_replace("\0", '', substr($bytes, 0, 4096));
        if (preg_match('/camt\.053\.001\.\d{2}/', $head) === 1) {
            return 'camt053';
        }
        return preg_match('/(?:^|\n|\{4:\s*)\s*:20:/', $head) === 1 ? 'mt940' : null;
    }

    /**
     * Identifiers are derived from what the bank states about each entry, so the same entry read again from an
     * overlapping statement gets the same one. Identical entries of a day are told apart by their order.
     *
     * @param list<array{account:string,currency:string,openingMinor:int,closingMinor:int,from:?string,through:?string,
     *     entries:list<array{date:string,valueDate:?string,amountMinor:int,reference:string,description:string}>}> $pages
     * @return array{account:string,currency:string,openingMinor:int,closingMinor:int,from:?string,through:?string,
     *     rows:list<array{id:string,date:string,value_date:?string,amount_minor:int,description:string}>}
     */
    public static function assemble(string $format, array $pages): array {
        if ($pages === []) {
            throw new DomainException('invalid_statement_file');
        }
        $first = $pages[0];
        $balance = $first['openingMinor'];
        $rows = [];
        $seen = [];
        $dates = [];
        foreach ($pages as $page) {
            if ($page['account'] !== $first['account'] || $page['currency'] !== $first['currency']) {
                throw new DomainException('statement_accounts');
            }
            if ($page['openingMinor'] !== $balance) {
                throw new DomainException('statement_pages_incomplete');
            }
            foreach ($page['entries'] as $entry) {
                $balance += $entry['amountMinor'];
                if (abs($balance) > self::MAX_MINOR) {
                    throw new DomainException('invalid_statement_amount');
                }
                $dates[] = $entry['date'];
                if ($entry['amountMinor'] === 0) {
                    continue; // Informative line: it moves nothing.
                }
                if (count($rows) >= self::MAX_ROWS) {
                    throw new DomainException('statement_too_many_rows');
                }
                // Without a bank reference only the text tells two entries of a day apart.
                $facts = $entry['date'] . '|' . $entry['amountMinor'] . '|'
                    . ($entry['reference'] !== '' ? 'r:' . $entry['reference'] : 't:' . $entry['description']);
                $seen[$facts] = ($seen[$facts] ?? 0) + 1;
                $rows[] = [
                    'id' => $format . '-' . hash('sha256', $facts . '|' . $seen[$facts]),
                    'date' => $entry['date'], 'value_date' => $entry['valueDate'],
                    'amount_minor' => $entry['amountMinor'], 'description' => $entry['description'],
                ];
            }
            if ($page['closingMinor'] !== $balance) {
                throw new DomainException('statement_balance_mismatch');
            }
        }
        $from = array_filter([...array_column($pages, 'from'), ...$dates]);
        $through = array_filter([...array_column($pages, 'through'), ...$dates]);
        return ['account' => $first['account'], 'currency' => $first['currency'],
            'openingMinor' => $first['openingMinor'], 'closingMinor' => $balance,
            'from' => $from === [] ? null : min($from), 'through' => $through === [] ? null : max($through),
            'rows' => $rows];
    }

    /** Exact unsigned decimal ("1234", "1234.5", "1234,50") in minor units; never rounded. */
    public static function minor(string $value, int $precision): int {
        if (preg_match('/^(\d{1,15})(?:[.,](\d{0,5}))?$/D', $value, $m) !== 1) {
            throw new DomainException('invalid_statement_amount');
        }
        $fraction = $m[2] ?? '';
        $minor = ltrim($m[1], '0') . str_pad(substr($fraction, 0, $precision), $precision, '0');
        if (trim(substr($fraction, $precision), '0') !== '' || strlen(ltrim($minor, '0')) > 13
            || (int)$minor > self::MAX_MINOR) {
            throw new DomainException('invalid_statement_amount');
        }
        return (int)$minor;
    }

    /** One printable line of at most 255 characters. */
    public static function text(string $value): string {
        $clean = preg_replace('/[\s\p{Cc}\p{Cf}]+/u', ' ', $value);
        return mb_substr(trim((string)$clean), 0, 255);
    }

    /**
     * Compare the account a file declares with the saved bank details: true (same), false (another account)
     * or null when there is nothing saved, or too little, to compare.
     */
    public static function sameAccount(string $declared, ?string $iban, ?string $branch, ?string $number): ?bool {
        $plain = static fn(?string $v): string => strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', (string)$v));
        $isIban = static fn(string $v): bool => preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/D', $v) === 1;
        $declared = $plain($declared);
        $iban = $plain($iban);
        $number = ltrim($plain($number), '0');
        if ($declared === '' || ($iban === '' && $number === '')) {
            return null;
        }
        if ($iban !== '' && $isIban($declared)) {
            return $declared === $iban;
        }
        if ($number !== '') {
            // The number may come alone, after its branch, or inside an IBAN.
            if (strlen($number) < 4) {
                return ltrim($declared, '0') === $number || $declared === $plain($branch) . $number ? true : null;
            }
            return str_contains($declared, $number);
        }
        $declared = ltrim($declared, '0');
        return strlen($declared) < 4 ? null : str_contains($iban, $declared);
    }
}
