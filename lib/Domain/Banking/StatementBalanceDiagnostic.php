<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DomainException;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;

/**
 * Pure, read-only comparison of explicit statement balance evidence with an
 * independently supplied authoritative book balance at one common cutoff.
 *
 * Statement evidence uses the OfxStatementParser shapes (statementPeriod and
 * dated ledgerBalance/availableBalance). The statement date and the book's
 * accounting effective date are distinct inputs and both must equal the cutoff.
 * Missing, incomplete or date-mismatched evidence yields an unknown result,
 * never zero. Nothing is queried, persisted, posted, adjusted or certified.
 */
final class StatementBalanceDiagnostic {
    public const STATUS_UNKNOWN = 'unknown';
    public const STATUS_MATCHED = 'matched';
    public const STATUS_DIFFERENCE = 'difference';

    public const SIDE_STATEMENT_ONLY = 'statement_only';
    public const SIDE_LEDGER_ONLY = 'ledger_only';

    private const MAX_MINOR = 9000000000000;
    private const MAX_PENDING = 500;

    /**
     * @param array{account_id:string,currency:string,precision:int,cutoff:string,
     *     statementPeriod:?array{from:?string,through:?string},
     *     ledgerBalance:?array{date:string,amount_minor:int,currency:string},
     *     availableBalance?:?array{date:string,amount_minor:int,currency:string},
     *     openingBalance?:?array{date:string,amount_minor:int,currency:string}} $statement
     * @param array{account_id:string,currency:string,precision:int,cutoff:string,
     *     balance_minor:?int,opening_date?:?string,opening_minor?:?int} $book
     *     cutoff is the book's accounting effective date.
     * @param list<array{id:string,account_id:string,amount_minor:int,side:string,transfer_id?:?string}> $pending
     *     Signed evidence in this account's own units. statement_only items are
     *     on the statement but not in the ledger; ledger_only items are in the
     *     ledger but not on the statement.
     * @return array<string,mixed>
     */
    public static function compare(array $statement, array $book, array $pending = []): array {
        $accountId = self::text($statement['account_id'] ?? null);
        $currency = $statement['currency'] ?? null;
        $precision = $statement['precision'] ?? null;
        $cutoff = self::date($statement['cutoff'] ?? null);
        if (!is_string($currency) || !is_int($precision)
            || $precision !== CurrencyMetadata::precision($currency)) {
            throw new DomainException('invalid_statement_scope');
        }
        if (self::text($book['account_id'] ?? null) !== $accountId
            || ($book['currency'] ?? null) !== $currency
            || ($book['precision'] ?? null) !== $precision) {
            throw new DomainException('invalid_statement_scope');
        }
        $bookCutoff = self::date($book['cutoff'] ?? null);

        $ledger = self::balance($statement['ledgerBalance'] ?? null, $currency);
        $available = self::balance($statement['availableBalance'] ?? null, $currency);
        $opening = self::balance($statement['openingBalance'] ?? null, $currency);
        $period = self::period($statement['statementPeriod'] ?? null);
        $bookMinor = self::optionalMinor($book['balance_minor'] ?? null);
        $bookOpeningMinor = self::optionalMinor($book['opening_minor'] ?? null);
        $bookOpeningDate = isset($book['opening_date']) ? self::date($book['opening_date']) : null;

        [$items, $statementOnly, $ledgerOnly] = self::pending($pending, $accountId);

        $reasons = [];
        if ($ledger === null) {
            $reasons[] = 'missing_statement_balance';
        } elseif ($ledger['date'] !== $cutoff) {
            $reasons[] = 'statement_date_mismatch';
        }
        if ($period === null || $period['from'] === null || $period['through'] === null
            || $period['through'] !== $cutoff) {
            $reasons[] = 'incomplete_statement_coverage';
        }
        if ($bookMinor === null) {
            $reasons[] = 'missing_book_balance';
        }
        if ($bookCutoff !== $cutoff) {
            $reasons[] = 'book_effective_date_mismatch';
        }

        $statementMinor = $ledger !== null ? $ledger['amount_minor'] : null;
        $difference = null;
        $unresolved = null;
        $status = self::STATUS_UNKNOWN;
        if ($reasons === [] && $statementMinor !== null && $bookMinor !== null) {
            $difference = self::checked($statementMinor - $bookMinor);
            $unresolved = self::checked($difference - $statementOnly + $ledgerOnly);
            $status = $unresolved === 0 ? self::STATUS_MATCHED : self::STATUS_DIFFERENCE;
        }

        // Opening evidence is only compared when explicitly supplied on both
        // sides for the same date; it is never derived from closing minus rows.
        $openingDifference = null;
        if ($opening !== null && $bookOpeningMinor !== null && $bookOpeningDate !== null
            && $opening['date'] === $bookOpeningDate) {
            $openingDifference = self::checked($opening['amount_minor'] - $bookOpeningMinor);
        }

        return [
            'account_id' => $accountId,
            'currency' => $currency,
            'precision' => $precision,
            'cutoff' => $cutoff,
            'status' => $status,
            'unknown_reasons' => $reasons,
            'statement_balance_minor' => $statementMinor,
            'statement_balance_date' => $ledger['date'] ?? null,
            'statement_period' => $period,
            'available_balance' => $available,
            'ledger_balance_minor' => $bookMinor,
            'ledger_effective_date' => $bookCutoff,
            'opening' => [
                'statement_minor' => $opening['amount_minor'] ?? null,
                'ledger_minor' => $bookOpeningMinor,
                'difference_minor' => $openingDifference,
            ],
            'difference_minor' => $difference,
            'pending_statement_only_minor' => $statementOnly,
            'pending_ledger_only_minor' => $ledgerOnly,
            'unresolved_difference_minor' => $unresolved,
            'pending' => $items,
            'certified' => false,
            'period_closed' => false,
            'adjustment' => null,
        ];
    }

    private static function text(mixed $value): string {
        if (!is_string($value) || $value === '' || strlen($value) > 255) {
            throw new DomainException('invalid_statement_scope');
        }
        return $value;
    }

    private static function date(mixed $value): string {
        if (!is_string($value)
            || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m)
            || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            throw new DomainException('invalid_statement_date');
        }
        return $value;
    }

    private static function checked(int $minor): int {
        if (abs($minor) > self::MAX_MINOR) {
            throw new DomainException('invalid_statement_amount');
        }
        return $minor;
    }

    private static function optionalMinor(mixed $value): ?int {
        if ($value === null) {
            return null;
        }
        if (!is_int($value)) {
            throw new DomainException('invalid_statement_amount');
        }
        return self::checked($value);
    }

    /** @return ?array{date:string,amount_minor:int,currency:string} */
    private static function balance(mixed $value, string $currency): ?array {
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || ($value['currency'] ?? null) !== $currency
            || !is_int($value['amount_minor'] ?? null)) {
            throw new DomainException('invalid_statement_scope');
        }
        return [
            'date' => self::date($value['date'] ?? null),
            'amount_minor' => self::checked($value['amount_minor']),
            'currency' => $currency,
        ];
    }

    /** @return ?array{from:?string,through:?string} */
    private static function period(mixed $value): ?array {
        if ($value === null) {
            return null;
        }
        if (!is_array($value)) {
            throw new DomainException('invalid_statement_date');
        }
        $from = ($value['from'] ?? null) === null ? null : self::date($value['from']);
        $through = ($value['through'] ?? null) === null ? null : self::date($value['through']);
        if ($from !== null && $through !== null && $from > $through) {
            throw new DomainException('invalid_statement_date');
        }
        return ['from' => $from, 'through' => $through];
    }

    /**
     * @param list<array<string,mixed>> $pending
     * @return array{0:list<array<string,mixed>>,1:int,2:int}
     */
    private static function pending(array $pending, string $accountId): array {
        if (count($pending) > self::MAX_PENDING) {
            throw new DomainException('invalid_statement_pending');
        }
        $items = [];
        $ids = [];
        $transfers = [];
        $statementOnly = 0;
        $ledgerOnly = 0;
        foreach ($pending as $item) {
            if (!is_array($item) || self::text($item['account_id'] ?? null) !== $accountId) {
                throw new DomainException('invalid_statement_scope');
            }
            $id = self::text($item['id'] ?? null);
            $side = $item['side'] ?? null;
            if (isset($ids[$id]) || !is_int($item['amount_minor'] ?? null)
                || $item['amount_minor'] === 0
                || !in_array($side, [self::SIDE_STATEMENT_ONLY, self::SIDE_LEDGER_ONLY], true)) {
                throw new DomainException('invalid_statement_pending');
            }
            $ids[$id] = true;
            $transferId = $item['transfer_id'] ?? null;
            if ($transferId !== null) {
                // An internal transfer has one leg per account; a repeat would double count.
                $transferId = self::text($transferId);
                if (isset($transfers[$transferId])) {
                    throw new DomainException('invalid_statement_pending');
                }
                $transfers[$transferId] = true;
            }
            $amount = self::checked($item['amount_minor']);
            // Each movement is bounded; running sums are not (at most 500 items
            // of at most 9e12 cannot overflow int64). Only the signed final
            // totals are range-checked.
            if ($side === self::SIDE_STATEMENT_ONLY) {
                $statementOnly += $amount;
            } else {
                $ledgerOnly += $amount;
            }
            $items[] = ['id' => $id, 'amount_minor' => $amount, 'side' => $side,
                'transfer_id' => $transferId];
        }
        return [$items, self::checked($statementOnly), self::checked($ledgerOnly)];
    }
}
