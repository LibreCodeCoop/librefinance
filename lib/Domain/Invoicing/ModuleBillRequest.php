<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinance\Domain\Invoicing;

use DomainException;

/**
 * Pure validation and canonical form of a module bill request (FinanceApi::createModuleBills). It reads
 * nothing and writes nothing: contacts, categories, periods, numbers and permissions are decided by the
 * native invoicing path inside the write transaction. The request hash is computed over the canonical
 * form, so an exact retry replays and any other payload under the same key is idempotency_conflict.
 */
final class ModuleBillRequest {
    /** Technical ceilings against malformed or abusive payloads, not business rules. */
    public const MAX_BILLS = 200;
    public const MAX_LINES = 100;
    public const NOTES_MAX_LENGTH = 2000;
    public const REFERENCE_MAX_LENGTH = 80;
    private const BILL_KEYS = ['contactId', 'number', 'issueOn', 'dueOn', 'categoryId', 'country', 'currency',
        'lines', 'notes', 'reference'];
    private const LINE_KEYS = ['description', 'amountMinor', 'withholdings'];
    private const WITHHOLDING_KEYS = ['code', 'label', 'amountMinor', 'rateBps'];

    public static function assertKey(string $key): void {
        if (preg_match('/^[A-Za-z0-9_.:-]{12,64}$/D', $key) !== 1) {
            throw new DomainException('invalid_idempotency_key');
        }
    }

    /**
     * @param array<mixed> $bills
     * @return array{bills:list<array<string,mixed>>,hash:string}
     */
    public static function normalize(array $bills, string $bookCurrency): array {
        if (!array_is_list($bills) || $bills === [] || count($bills) > self::MAX_BILLS) {
            throw new DomainException('invalid_module_bills');
        }
        $out = [];
        $numbers = [];
        foreach ($bills as $bill) {
            $bill = self::bill($bill, $bookCurrency);
            if (isset($numbers[$bill['number']])) {
                throw new DomainException('duplicate_bill_number');
            }
            $numbers[$bill['number']] = true;
            $out[] = $bill;
        }
        $hash = hash('sha256', json_encode(['v' => 1, 'currency' => $bookCurrency, 'bills' => $out],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return ['bills' => $out, 'hash' => $hash];
    }

    /**
     * Native lines of one canonical bill: a positive line is one unit at its amount (with its recorded
     * withholdings, if any); a negative line is a signed adjustment with no tax or discount.
     *
     * @param array<string,mixed> $bill
     * @return list<array<string,mixed>>
     */
    public static function nativeLines(array $bill): array {
        $lines = [];
        foreach ($bill['lines'] as $index => $line) {
            $amount = $line['amountMinor'];
            if ($amount < 0) {
                $lines[] = ['description' => $line['description'], 'quantity' => -1, 'unitPriceMinor' => -$amount,
                    'taxRuleIds' => [], 'discountMinor' => 0];
                continue;
            }
            if ($line['withholdings'] === []) {
                $lines[] = ['description' => $line['description'], 'quantity' => 1, 'unitPriceMinor' => $amount,
                    'taxRuleId' => null];
                continue;
            }
            $components = [];
            foreach ($line['withholdings'] as $w) {
                // Component ids are unique per document: the line number scopes the module's code.
                $components[] = ['source_id' => 'L' . ($index + 1) . ':' . $w['code'], 'tax_id' => $w['code'],
                    'label' => $w['label'], 'rate_bps' => $w['rateBps'], 'amount_minor' => $w['amountMinor']];
            }
            $lines[] = ['description' => $line['description'], 'quantity' => 1, 'unitPriceMinor' => $amount,
                'discountMinor' => 0, 'recordedWithholdings' => $components];
        }
        return $lines;
    }

    /** @return array<string,mixed> */
    private static function bill(mixed $bill, string $bookCurrency): array {
        if (!is_array($bill) || array_is_list($bill) || array_diff(array_keys($bill), self::BILL_KEYS) !== []) {
            throw new DomainException('invalid_module_bill');
        }
        $contactId = $bill['contactId'] ?? null;
        if (!is_int($contactId) || $contactId <= 0) {
            throw new DomainException('contact_required');
        }
        $categoryId = $bill['categoryId'] ?? null;
        if (!is_int($categoryId) || $categoryId <= 0) {
            throw new DomainException('category_required');
        }
        $currency = $bill['currency'] ?? $bookCurrency;
        if ($currency !== $bookCurrency) {
            // Only the functional (book) currency: no rate or conversion is implied.
            throw new DomainException('bill_currency_mismatch');
        }
        $number = $bill['number'] ?? null;
        $number = is_string($number) ? strtoupper(trim($number, ' ')) : '';
        if (preg_match('~^[A-Z0-9_./: -]{2,80}$~D', $number) !== 1) {
            throw new DomainException('invalid_invoice_number');
        }
        $issueOn = self::date($bill['issueOn'] ?? null);
        $dueOn = self::date($bill['dueOn'] ?? null);
        if ($dueOn < $issueOn) {
            throw new DomainException('invalid_invoice_period');
        }
        $country = $bill['country'] ?? null;
        $country = is_string($country) ? strtoupper(trim($country)) : '';
        if (preg_match('/^[A-Z]{2}$/D', $country) !== 1) {
            throw new DomainException('invalid_invoice_jurisdiction');
        }
        $reference = $bill['reference'] ?? null;
        if ($reference !== null && (!is_string($reference) || trim($reference) === ''
            || mb_strlen($reference) > self::REFERENCE_MAX_LENGTH || preg_match('//u', $reference) !== 1
            || preg_match('/[\x00-\x1F\x7F]/', $reference) === 1)) {
            throw new DomainException('invalid_module_reference');
        }
        $notes = $bill['notes'] ?? null;
        if ($notes !== null && (!is_string($notes) || trim($notes) === '' || preg_match('//u', $notes) !== 1
            || mb_strlen($notes) > self::NOTES_MAX_LENGTH
            || preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $notes) === 1)) {
            throw new DomainException('invalid_module_notes');
        }
        $lines = $bill['lines'] ?? null;
        if (!is_array($lines) || !array_is_list($lines) || $lines === [] || count($lines) > self::MAX_LINES) {
            throw new DomainException('invalid_invoice_lines');
        }
        $total = 0;
        $canonical = [];
        foreach ($lines as $line) {
            $line = self::line($line);
            $total += $line['amountMinor'] - array_sum(array_column($line['withholdings'], 'amountMinor'));
            $canonical[] = $line;
        }
        if ($total <= 0) {
            // A payable is never zero or negative; the native calculation re-checks the exact totals.
            throw new DomainException('invalid_invoice_total');
        }
        return ['number' => $number, 'contactId' => $contactId, 'categoryId' => $categoryId,
            'issueOn' => $issueOn, 'dueOn' => $dueOn, 'country' => $country, 'currency' => $bookCurrency,
            'reference' => $reference, 'notes' => $notes, 'lines' => $canonical];
    }

    /** @return array{description:string,amountMinor:int,withholdings:list<array<string,mixed>>} */
    private static function line(mixed $line): array {
        if (!is_array($line) || array_is_list($line) || array_diff(array_keys($line), self::LINE_KEYS) !== []) {
            throw new DomainException('invalid_invoice_lines');
        }
        $description = $line['description'] ?? null;
        $description = is_string($description) ? trim($description) : '';
        if ($description === '' || mb_strlen($description) > 255 || preg_match('//u', $description) !== 1
            || preg_match('/[\x00-\x1F\x7F]/', $description) === 1) {
            throw new DomainException('invalid_invoice_lines');
        }
        $amount = $line['amountMinor'] ?? null;
        if (!is_int($amount) || $amount === 0 || abs($amount) > TaxCalculator::MAX_MINOR) {
            throw new DomainException('invalid_line_amount');
        }
        $withholdings = $line['withholdings'] ?? [];
        if (!is_array($withholdings) || !array_is_list($withholdings)
            || count($withholdings) > TaxCalculator::MAX_COMPONENTS || ($withholdings !== [] && $amount < 0)) {
            throw new DomainException('invalid_module_withholding');
        }
        $codes = [];
        $withheld = 0;
        $canonical = [];
        foreach ($withholdings as $w) {
            if (!is_array($w) || array_is_list($w) || array_diff(array_keys($w), self::WITHHOLDING_KEYS) !== []) {
                throw new DomainException('invalid_module_withholding');
            }
            $code = $w['code'] ?? null;
            $label = $w['label'] ?? null;
            $minor = $w['amountMinor'] ?? null;
            $rate = $w['rateBps'] ?? 0;
            if (!is_string($code) || preg_match('/^[A-Za-z0-9_.:-]{1,40}$/D', $code) !== 1 || isset($codes[$code])
                || !is_string($label) || trim($label) === '' || strlen(trim($label)) > 255
                || preg_match('//u', $label) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $label) === 1
                || !is_int($minor) || $minor <= 0 || !is_int($rate) || $rate < 0 || $rate > 100000) {
                throw new DomainException('invalid_module_withholding');
            }
            $codes[$code] = true;
            $withheld += $minor;
            if ($withheld > $amount) {
                throw new DomainException('invalid_module_withholding');
            }
            $canonical[] = ['code' => $code, 'label' => trim($label), 'amountMinor' => $minor, 'rateBps' => $rate];
        }
        return ['description' => $description, 'amountMinor' => $amount, 'withholdings' => $canonical];
    }

    private static function date(mixed $value): string {
        $parsed = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw new DomainException('invalid_date');
        }
        return $value;
    }
}
