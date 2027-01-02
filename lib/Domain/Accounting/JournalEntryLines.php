<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Accounting;

use DomainException;

/** Lines of an entry typed by a person: an account with a debit or a credit, in minor units. */
final class JournalEntryLines {
    public const MAX_LINES = 50;
    public const MAX_MINOR = 9000000000000;

    /**
     * Signed legs of a complete entry: debits are positive, and they equal the credits.
     *
     * @param array<array-key,mixed> $lines
     * @return list<array{accountId:int,functionalMinor:int,kind:string}>
     */
    public static function legs(array $lines): array {
        $legs = [];
        $balance = 0;
        foreach (self::parse($lines) as $line) {
            $amount = $line['debitMinor'] - $line['creditMinor'];
            if ($amount === 0) {
                throw new DomainException('invalid_entry_line');
            }
            $balance += $amount;
            $legs[] = ['accountId' => $line['accountId'], 'functionalMinor' => $amount, 'kind' => 'conversion'];
        }
        if ($balance !== 0) {
            throw new DomainException('entry_not_balanced');
        }
        return $legs;
    }

    /**
     * Lines of a template, where an amount may still be missing: both sides are zero then.
     *
     * @param array<array-key,mixed> $lines
     * @return list<array{accountId:int,side:string,amountMinor:int}>
     */
    public static function template(array $lines): array {
        $parsed = [];
        foreach ($lines as $line) {
            if (!is_array($line) || !in_array($line['side'] ?? null, ['debit', 'credit'], true)) {
                throw new DomainException('invalid_entry_line');
            }
            $amount = $line['amountMinor'] ?? 0;
            $other = $line['side'] === 'debit' ? 'creditMinor' : 'debitMinor';
            $parsed[] = ['accountId' => $line['accountId'] ?? null, $line['side'] . 'Minor' => $amount, $other => 0, 'side' => $line['side']];
        }
        $checked = self::parse($parsed);
        return array_map(static fn(array $line, array $typed): array => ['accountId' => $line['accountId'], 'side' => $typed['side'],
            'amountMinor' => $line['debitMinor'] + $line['creditMinor']], $checked, $parsed);
    }

    /**
     * @param array<array-key,mixed> $lines
     * @return list<array{accountId:int,debitMinor:int,creditMinor:int}>
     */
    private static function parse(array $lines): array {
        if (!array_is_list($lines) || count($lines) < 2 || count($lines) > self::MAX_LINES) {
            throw new DomainException('invalid_entry_lines');
        }
        $parsed = [];
        foreach ($lines as $line) {
            $account = is_array($line) ? $line['accountId'] ?? null : null;
            if (!is_int($account) || $account < 1) {
                throw new DomainException('invalid_entry_line');
            }
            $amounts = [];
            foreach (['debitMinor', 'creditMinor'] as $side) {
                $amount = $line[$side] ?? 0;
                if (!is_int($amount) || $amount < 0 || $amount > self::MAX_MINOR) {
                    throw new DomainException('invalid_entry_line');
                }
                $amounts[$side] = $amount;
            }
            if ($amounts['debitMinor'] > 0 && $amounts['creditMinor'] > 0) {
                throw new DomainException('invalid_entry_line');
            }
            $parsed[] = ['accountId' => $account] + $amounts;
        }
        return $parsed;
    }
}
