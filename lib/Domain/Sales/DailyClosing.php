<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Sales;

use DateTimeImmutable;
use DomainException;

/**
 * One day of sales of one store in the format librefinance.daily-sales.v1 (docs/DAILY-SALES.md).
 *
 * The format is closed: a field it does not know is refused, so a customer name or a card number
 * has nowhere to go. All amounts are integers in the smallest unit of the workspace currency.
 */
final class DailyClosing {
    public const FORMAT = 'librefinance.daily-sales.v1';
    /** Category of the sales of a closing that does not split them. */
    public const ALL_SALES = 'sales';
    /** Totals and the account role each one needs; sales, payments and fees are mapped by key. */
    public const ROLES = ['discounts', 'cancellations', 'refunds', 'taxes', 'tips', 'shipping', 'paymentFees', 'platformFees',
        'customerBalances', 'cashDifferences'];
    private const TOTALS = ['grossSalesMinor', 'discountsMinor', 'cancellationsMinor', 'refundsMinor', 'taxesMinor', 'tipsMinor', 'shippingMinor',
        'topUpsMinor', 'balanceRefundsMinor', 'paidWithBalanceMinor', 'cashDifferenceMinor'];
    private const FIELDS = ['format', 'store', 'closingId', 'revision', 'businessDate', 'currency', 'payments', 'categories', 'products'];
    private const CSV_HEADER = ['type', 'key', 'value', 'fee', 'platform_fee', 'deposit_on'];
    private const CSV_FIELDS = ['format' => 'format', 'store' => 'store', 'closing_id' => 'closingId', 'revision' => 'revision',
        'business_date' => 'businessDate', 'currency' => 'currency'];
    private const CSV_TOTALS = ['gross_sales' => 'grossSalesMinor', 'discounts' => 'discountsMinor', 'cancellations' => 'cancellationsMinor',
        'refunds' => 'refundsMinor', 'taxes' => 'taxesMinor', 'tips' => 'tipsMinor', 'shipping' => 'shippingMinor',
        'top_ups' => 'topUpsMinor', 'balance_refunds' => 'balanceRefundsMinor', 'paid_with_balance' => 'paidWithBalanceMinor',
        'cash_difference' => 'cashDifferenceMinor'];
    private const MAX_MINOR = 900_000_000_000_000;
    private const MAX_ROWS = ['payments' => 100, 'categories' => 200, 'products' => 5000];

    /**
     * Validate a closing and return it in canonical form, the same for the same content.
     *
     * @param array<array-key,mixed> $in
     * @return array<string,mixed>
     */
    public static function normalize(array $in): array {
        if (array_diff(array_map(strval(...), array_keys($in)), self::FIELDS, self::TOTALS) !== []) {
            throw new DomainException('closing_unknown_field');
        }
        if (($in['format'] ?? null) !== self::FORMAT) {
            throw new DomainException('closing_unknown_format');
        }
        $revision = $in['revision'] ?? 1;
        $currency = $in['currency'] ?? null;
        if (!is_int($revision) || $revision < 1 || $revision > 100_000
            || !is_string($currency) || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw new DomainException('invalid_closing');
        }
        $out = ['format' => self::FORMAT, 'store' => self::key($in['store'] ?? null),
            'closingId' => self::text($in['closingId'] ?? null, 80), 'revision' => $revision,
            'businessDate' => self::date($in['businessDate'] ?? null), 'currency' => $currency];
        foreach (self::TOTALS as $name) {
            // Only the cash counted at the end of the day may be more or less than expected.
            $out[$name] = self::amount($in[$name] ?? 0, $name === 'cashDifferenceMinor');
        }
        $out['payments'] = [];
        foreach (self::rows($in, 'payments', ['method', 'amountMinor', 'feeMinor', 'platformFeeMinor', 'depositOn']) as $row) {
            $depositOn = ($row['depositOn'] ?? null) === null ? null : self::date($row['depositOn']);
            $out['payments'][] = ['method' => self::key($row['method'] ?? null), 'amountMinor' => self::amount($row['amountMinor'] ?? null),
                'feeMinor' => self::amount($row['feeMinor'] ?? 0), 'platformFeeMinor' => self::amount($row['platformFeeMinor'] ?? 0),
                'depositOn' => $depositOn];
        }
        $out['categories'] = [];
        foreach (self::rows($in, 'categories', ['category', 'amountMinor']) as $row) {
            $out['categories'][] = ['category' => self::key($row['category'] ?? null), 'amountMinor' => self::amount($row['amountMinor'] ?? null, false)];
        }
        $out['products'] = [];
        foreach (self::rows($in, 'products', ['code', 'name', 'quantity']) as $row) {
            $quantity = (string)($row['quantity'] ?? '');
            if (preg_match('/^-?\d{1,9}(\.\d{1,3})?$/D', $quantity) !== 1) {
                throw new DomainException('invalid_closing');
            }
            $out['products'][] = ['code' => self::text($row['code'] ?? null, 60),
                'name' => ($row['name'] ?? null) === null ? null : self::text($row['name'], 200), 'quantity' => $quantity];
        }
        self::balance($out);
        return $out;
    }

    /**
     * Read a closing from its CSV form: one line per value, amounts with a decimal point.
     *
     * @return array<string,mixed> canonical closing
     */
    public static function fromCsv(string $csv, int $scale): array {
        if (!mb_check_encoding($csv, 'UTF-8')) {
            throw new DomainException('closing_invalid_file');
        }
        $lines = preg_split('/\r\n|\r|\n/', trim(preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? ''));
        $rows = array_map(static fn(string $line): array => array_map(static fn(?string $v): string => trim((string)$v),
            str_getcsv($line, ',', '"', '')), $lines === false ? [] : $lines);
        if (array_shift($rows) !== self::CSV_HEADER || $rows === [] || count($rows) > 6000) {
            throw new DomainException('closing_invalid_file');
        }
        $in = ['payments' => [], 'categories' => [], 'products' => []];
        foreach ($rows as $row) {
            if (count($row) > 6 || count($row) < 3) {
                throw new DomainException('closing_invalid_file');
            }
            [$type, $key, $value, $fee, $platformFee, $depositOn] = array_pad($row, 6, '');
            $name = ['field' => self::CSV_FIELDS, 'total' => self::CSV_TOTALS][$type][$key] ?? null;
            if ($name !== null && isset($in[$name]) || ($type !== 'payment' && $fee . $platformFee . $depositOn !== '')) {
                throw new DomainException('closing_invalid_file');
            }
            match (true) {
                $type === 'field' && $name !== null => $in[$name] = $name === 'revision' && ctype_digit($value) ? (int)$value : $value,
                $type === 'total' && $name !== null => $in[$name] = self::decimal($value, $scale),
                $type === 'payment' => $in['payments'][] = ['method' => $key, 'amountMinor' => self::decimal($value, $scale),
                    'feeMinor' => self::decimal($fee === '' ? '0' : $fee, $scale),
                    'platformFeeMinor' => self::decimal($platformFee === '' ? '0' : $platformFee, $scale),
                    'depositOn' => $depositOn === '' ? null : $depositOn],
                $type === 'category' => $in['categories'][] = ['category' => $key, 'amountMinor' => self::decimal($value, $scale)],
                $type === 'product' => $in['products'][] = ['code' => $key, 'quantity' => $value],
                default => throw new DomainException('closing_invalid_file'),
            };
        }
        return self::normalize($in);
    }

    /** @param array<string,mixed> $closing */
    public static function hash(array $closing): string {
        return hash('sha256', json_encode($closing, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * What a closing needs from the account mapping of its store, skipping what is zero.
     *
     * @param array<string,mixed> $closing
     * @return array{roles:list<string>,methods:list<string>,categories:list<string>}
     */
    public static function needs(array $closing): array {
        $roles = array_keys(array_filter(self::roleAmounts($closing)));
        // PHP turns a name made of digits into an integer key.
        return ['roles' => $roles, 'methods' => array_values(array_unique(array_column($closing['payments'], 'method'))),
            'categories' => array_map(strval(...), array_keys(self::sales($closing)))];
    }

    /**
     * The balanced entry of a closing: debit positive, credit negative, one amount per account.
     *
     * @param array<string,mixed> $closing
     * @param array{roles:array<string,int>,methods:array<string,int>,categories:array<string,int>} $mapping complete for needs()
     * @return array<int,int>
     */
    public static function ledger(array $closing, array $mapping): array {
        $ledger = [];
        $add = static function (int $account, int $minor) use (&$ledger): void {
            $ledger[$account] = ($ledger[$account] ?? 0) + $minor;
        };
        foreach ($closing['payments'] as $row) {
            $add($mapping['methods'][$row['method']], self::net($row));
        }
        foreach (array_filter(self::roleAmounts($closing)) as $role => $minor) {
            $add($mapping['roles'][$role], $minor);
        }
        foreach (self::sales($closing) as $category => $minor) {
            $add($mapping['categories'][$category], -$minor);
        }
        ksort($ledger);
        if (array_sum($ledger) !== 0) {
            throw new DomainException('closing_unbalanced');
        }
        return array_filter($ledger);
    }

    /**
     * Money still to arrive per method and date, net of fees.
     *
     * @param array<string,mixed> $closing
     * @return array<string,array{method:string,expectedOn:?string,amountMinor:int}>
     */
    public static function deposits(array $closing): array {
        $deposits = [];
        foreach ($closing['payments'] as $row) {
            $key = $row['method'] . '|' . $row['depositOn'];
            $deposits[$key] ??= ['method' => $row['method'], 'expectedOn' => $row['depositOn'], 'amountMinor' => 0];
            $deposits[$key]['amountMinor'] += self::net($row);
        }
        return $deposits;
    }

    /**
     * What a corrected closing changes in what was already posted.
     *
     * @param array<array-key,int> $new
     * @param array<array-key,int> $posted
     * @return array<array-key,int>
     */
    public static function difference(array $new, array $posted): array {
        $difference = [];
        foreach (array_keys($new + $posted) as $key) {
            $difference[$key] = ($new[$key] ?? 0) - ($posted[$key] ?? 0);
        }
        return array_filter($difference);
    }

    /** @param array<string,mixed> $row */
    private static function net(array $row): int {
        return $row['amountMinor'] - $row['feeMinor'] - $row['platformFeeMinor'];
    }

    /**
     * @param array<string,mixed> $closing
     * @return array<string,int> by role, debit positive
     */
    private static function roleAmounts(array $closing): array {
        return ['discounts' => $closing['discountsMinor'], 'cancellations' => $closing['cancellationsMinor'],
            'refunds' => $closing['refundsMinor'], 'taxes' => -$closing['taxesMinor'], 'tips' => -$closing['tipsMinor'],
            'shipping' => -$closing['shippingMinor'],
            'paymentFees' => array_sum(array_column($closing['payments'], 'feeMinor')),
            'platformFees' => array_sum(array_column($closing['payments'], 'platformFeeMinor')),
            // Money kept for customers is owed to them until they spend it or take it back.
            'customerBalances' => $closing['balanceRefundsMinor'] + $closing['paidWithBalanceMinor'] - $closing['topUpsMinor'],
            'cashDifferences' => -$closing['cashDifferenceMinor']];
    }

    /**
     * @param array<string,mixed> $closing
     * @return array<string,int>
     */
    private static function sales(array $closing): array {
        if ($closing['categories'] === []) {
            return array_filter([self::ALL_SALES => $closing['grossSalesMinor']]);
        }
        $sales = [];
        foreach ($closing['categories'] as $row) {
            $sales[$row['category']] = ($sales[$row['category']] ?? 0) + $row['amountMinor'];
        }
        return array_filter($sales);
    }

    /** @param array<string,mixed> $c */
    private static function balance(array $c): void {
        $charged = $c['grossSalesMinor'] - $c['discountsMinor'] - $c['cancellationsMinor'] - $c['refundsMinor']
            + $c['taxesMinor'] + $c['tipsMinor'] + $c['shippingMinor']
            + $c['topUpsMinor'] - $c['balanceRefundsMinor'] - $c['paidWithBalanceMinor'] + $c['cashDifferenceMinor'];
        if ($charged !== array_sum(array_column($c['payments'], 'amountMinor'))) {
            throw new DomainException('closing_payments_mismatch');
        }
        if ($c['categories'] !== [] && array_sum(array_column($c['categories'], 'amountMinor')) !== $c['grossSalesMinor']) {
            throw new DomainException('closing_categories_mismatch');
        }
    }

    /**
     * @param array<array-key,mixed> $in
     * @param list<string> $fields
     * @return list<array<string,mixed>>
     */
    private static function rows(array $in, string $name, array $fields): array {
        $rows = $in[$name] ?? [];
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > self::MAX_ROWS[$name]) {
            throw new DomainException('invalid_closing');
        }
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new DomainException('invalid_closing');
            }
            if (array_diff(array_map(strval(...), array_keys($row)), $fields) !== []) {
                throw new DomainException('closing_unknown_field');
            }
        }
        return $rows;
    }

    /** Stable name of a method, category or store, as the external system writes it. */
    private static function key(mixed $value): string {
        $value = self::text($value, 40);
        if (preg_match('/^[\p{L}\p{N}][\p{L}\p{N} ._\/&+-]*$/uD', $value) !== 1) {
            throw new DomainException('invalid_closing');
        }
        return $value;
    }

    private static function text(mixed $value, int $max): string {
        $value = is_string($value) ? trim($value) : '';
        if ($value === '' || mb_strlen($value) > $max || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new DomainException('invalid_closing');
        }
        // A run this long is a card or a personal document, not a code of the shop.
        if (preg_match('/(?:\d[ .-]?){13,}/', $value) === 1 && self::luhn($value)) {
            throw new DomainException('closing_sensitive_data');
        }
        return $value;
    }

    private static function luhn(string $value): bool {
        $digits = strrev(preg_replace('/\D/', '', $value) ?? '');
        $sum = 0;
        foreach (str_split($digits) as $i => $digit) {
            $n = (int)$digit * ($i % 2 === 1 ? 2 : 1);
            $sum += $n > 9 ? $n - 9 : $n;
        }
        return strlen($digits) <= 19 && $sum % 10 === 0;
    }

    private static function date(mixed $value): string {
        $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new DomainException('invalid_closing_date');
        }
        return $value;
    }

    private static function amount(mixed $value, bool $signed = true): int {
        if (!is_int($value) || abs($value) > self::MAX_MINOR || (!$signed && $value < 0)) {
            throw new DomainException('invalid_closing_amount');
        }
        return $value;
    }

    private static function decimal(string $value, int $scale): int {
        if (preg_match('/^(-?)(\d{1,12})(?:\.(\d{1,' . max(1, $scale) . '}))?$/D', $value, $m) !== 1 || ($scale === 0 && isset($m[3]))) {
            throw new DomainException('invalid_closing_amount');
        }
        $minor = (int)($m[2] . str_pad($m[3] ?? '', $scale, '0'));
        return $m[1] === '-' ? -$minor : $minor;
    }
}
