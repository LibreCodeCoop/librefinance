<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Contracts;

use DomainException;
use OCA\LibreFinance\Domain\Invoicing\RecurringInvoiceTemplateService;
use OCA\LibreFinance\Domain\Obligations\RecurrenceRule;

/** Pure validation and arithmetic of a contract. Amounts are integers in minor units. */
final class ContractTerms {
    public const KINDS = ['customer' => 'invoice', 'supplier' => 'bill'];
    public const RENEWALS = ['none', 'manual', 'automatic'];
    public const MAX_NOTICE_DAYS = 730;
    private const PREFIX = 'CTR';

    /** The document each kind of contract bills: a sales invoice or a purchase bill. */
    public static function documentKind(string $kind): string {
        return self::KINDS[$kind] ?? throw new DomainException('invalid_contract');
    }

    /**
     * @param array<string,mixed> $in
     * @return array{kind:string,number:string,contactId:int,title:string,notes:?string,responsible:?string,startsOn:string,endsOn:?string,renewal:string,noticeDays:int}
     */
    public static function details(array $in): array {
        $kind = (string)($in['kind'] ?? '');
        self::documentKind($kind);
        $number = trim((string)($in['number'] ?? ''));
        $title = trim((string)($in['title'] ?? ''));
        $notes = trim((string)($in['notes'] ?? ''));
        $responsible = trim((string)($in['responsible'] ?? ''));
        $renewal = (string)($in['renewal'] ?? 'none');
        $notice = (int)($in['noticeDays'] ?? 0);
        if ($number === '' || mb_strlen($number) > 60 || preg_match('/[\x00-\x1F\x7F]/', $number) === 1
            || $title === '' || mb_strlen($title) > 200
            || mb_strlen($notes) > 10000 || mb_strlen($responsible) > 120
            || !in_array($renewal, self::RENEWALS, true)
            || $notice < 0 || $notice > self::MAX_NOTICE_DAYS) {
            throw new DomainException('invalid_contract');
        }
        [$startsOn, $endsOn] = self::period((string)($in['startsOn'] ?? ''), $in['endsOn'] ?? null);
        return ['kind' => $kind, 'number' => $number, 'contactId' => (int)($in['contactId'] ?? 0),
            'title' => $title, 'notes' => $notes === '' ? null : $notes,
            'responsible' => $responsible === '' ? null : $responsible,
            'startsOn' => $startsOn, 'endsOn' => $endsOn, 'renewal' => $renewal, 'noticeDays' => $notice];
    }

    /** @return array{0:string,1:?string} */
    public static function period(string $startsOn, mixed $endsOn): array {
        $endsOn = $endsOn === null || $endsOn === '' ? null : (string)$endsOn;
        self::assertDate($startsOn);
        if ($endsOn !== null) {
            self::assertDate($endsOn);
            if ($endsOn < $startsOn) {
                throw new DomainException('invalid_contract_period');
            }
        }
        return [$startsOn, $endsOn];
    }

    /**
     * Billing terms as agreed; null for a contract without recurring billing. The first billing
     * date may be later than the start of a contract registered after it began.
     *
     * @param array<string,mixed>|null $in
     * @return array{country:string,region:?string,lines:list<array<string,mixed>>,firstIssueOn:string,frequency:string,interval:int,endOfMonth:string,dueDays:int,leadDays:int,autoIssue:bool}|null
     */
    public static function billing(?array $in, string $startsOn, ?string $endsOn): ?array {
        if ($in === null || $in === []) {
            return null;
        }
        $first = (string)($in['firstIssueOn'] ?? '') ?: $startsOn;
        self::assertDate($first);
        if ($first < $startsOn || ($endsOn !== null && $first > $endsOn)) {
            throw new DomainException('invalid_contract_period');
        }
        $spec = RecurringInvoiceTemplateService::normalize(['kind' => 'invoice', 'startOn' => $first,
            'limitBy' => 'never', 'frequency' => (string)($in['frequency'] ?? 'monthly'),
            'interval' => (int)($in['interval'] ?? 1), 'endOfMonth' => (string)($in['endOfMonth'] ?? 'clamp'),
            'leadDays' => (int)($in['leadDays'] ?? 0), 'dueDays' => (int)($in['dueDays'] ?? 0),
            'country' => $in['country'] ?? '', 'region' => $in['region'] ?? null, 'lines' => $in['lines'] ?? []]);
        if ($spec['lines'] === []) {
            throw new DomainException('invalid_invoice_lines');
        }
        return ['country' => $spec['country'], 'region' => $spec['region'], 'lines' => $spec['lines'],
            'firstIssueOn' => $first, 'frequency' => $spec['rule']->frequency, 'interval' => $spec['rule']->interval,
            'endOfMonth' => $spec['rule']->endOfMonth, 'dueDays' => $spec['dueDays'],
            'leadDays' => $spec['rule']->leadDays,
            'autoIssue' => filter_var($in['autoIssue'] ?? false, FILTER_VALIDATE_BOOLEAN)];
    }

    /**
     * The specification of the recurring template that bills a contract.
     *
     * @param array<string,mixed> $details
     * @param array<string,mixed> $terms
     * @return array<string,mixed>
     */
    public static function recurrence(array $details, array $terms): array {
        $end = $details['endsOn'] === null ? ['limitBy' => 'never'] : ['limitBy' => 'until', 'untilOn' => $details['endsOn']];
        return ['kind' => self::documentKind((string)$details['kind']), 'contactId' => $details['contactId'],
            'numberPrefix' => self::PREFIX, 'startOn' => $terms['firstIssueOn']] + $end + $terms;
    }

    /**
     * Unit prices changed by a percentage, each rounded half away from zero to the minor unit with
     * integers only. The percentage is what the user read in the index, up to four decimal places.
     *
     * @param list<array<string,mixed>> $lines
     * @return list<array<string,mixed>>
     */
    public static function adjust(array $lines, string $percent): array {
        $scaled = self::scaledPercent($percent);
        $factor = 1_000_000 + $scaled;
        foreach ($lines as &$line) {
            foreach (['unitPriceMinor', 'discountMinor'] as $key) {
                if (!isset($line[$key])) {
                    continue;
                }
                $value = (int)$line[$key];
                if (abs($value) > intdiv(PHP_INT_MAX, 100_000_000)) {
                    throw new DomainException('money_overflow');
                }
                $product = abs($value) * $factor;
                $rounded = intdiv($product + 500_000, 1_000_000);
                $line[$key] = $value < 0 ? -$rounded : $rounded;
            }
        }
        unset($line);
        return $lines;
    }

    /** "4.62" (percent) as ten-thousandths of a percent: 46200. Between -99.9999 and 1000. */
    public static function scaledPercent(string $percent): int {
        if (preg_match('/^(-?)(\d{1,4})(?:\.(\d{1,4}))?$/D', trim($percent), $m) !== 1) {
            throw new DomainException('invalid_contract_percent');
        }
        $value = (int)$m[2] * 10_000 + (int)str_pad($m[3] ?? '', 4, '0');
        $value = $m[1] === '-' ? -$value : $value;
        if ($value === 0 || $value <= -1_000_000 || $value > 10_000_000) {
            throw new DomainException('invalid_contract_percent');
        }
        return $value;
    }

    /** First day an active contract needs a decision: its end minus the notice period. */
    public static function noticeOn(?string $endsOn, int $noticeDays): ?string {
        return $endsOn === null ? null : RecurrenceRule::minusDays($endsOn, $noticeDays);
    }

    public static function assertDate(string $value): void {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$parsed || $parsed->format('Y-m-d') !== $value) {
            throw new DomainException('invalid_date');
        }
    }
}
