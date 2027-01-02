<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Quotes;

use DateTimeImmutable;
use DomainException;

/** What a quote may do in each state, and the shape of what a person writes in it. Pure. */
final class QuoteRules {
    /** A quote is shorter than an invoice may be: it is read whole on one page. */
    public const MAX_LINES = 200;
    private const TRANSITIONS = [
        'edit' => ['draft'],
        'send' => ['draft'],
        'answer' => ['sent'],
        'link' => ['sent'],
        // A correction starts a new version; an accepted quote is a deal and is cancelled instead.
        'revise' => ['sent', 'declined', 'expired'],
        'cancel' => ['draft', 'sent', 'accepted', 'declined', 'expired'],
        'convert' => ['accepted'],
    ];

    /** The state people see: a sent quote expires the day after its validity. */
    public static function state(string $status, string $validUntil, string $today): string {
        return $status === 'sent' && $validUntil < $today ? 'expired' : $status;
    }

    public static function assertAllowed(string $action, string $state): void {
        if (!in_array($state, self::TRANSITIONS[$action], true)) {
            throw new DomainException($state === 'expired' ? 'quote_expired' : 'quote_state_conflict');
        }
    }

    /** @return list<string> */
    public static function actions(string $state): array {
        return array_keys(array_filter(self::TRANSITIONS, static fn(array $states): bool => in_array($state, $states, true)));
    }

    /**
     * Lines as an invoice takes them, nothing else. The invoice calculator validates their values; the text is bounded here,
     * because the line is stored as it is returned.
     *
     * @param array<mixed> $lines
     * @return list<array<string,mixed>>
     */
    public static function lines(array $lines): array {
        if ($lines === [] || count($lines) > self::MAX_LINES || !array_is_list($lines)) {
            throw new DomainException('invalid_invoice_lines');
        }
        foreach ($lines as $index => $line) {
            if (!is_array($line) || array_diff(array_keys($line), ['description', 'quantity', 'unitPriceMinor', 'taxRuleId', 'taxRuleIds', 'discountMinor']) !== []) {
                throw new DomainException('invalid_invoice_lines');
            }
            $description = is_string($line['description'] ?? null) ? trim($line['description']) : '';
            if ($description === '' || mb_strlen($description) > 255) {
                throw new DomainException('invalid_invoice_lines');
            }
            $lines[$index]['description'] = $description;
        }
        return $lines;
    }

    /** Trimmed text or null; line breaks are allowed only where asked for. */
    public static function text(?string $text, int $limit, bool $breaks = false): ?string {
        $text = trim(str_replace("\r\n", "\n", $text ?? ''));
        if (mb_strlen($text) > $limit || preg_match($breaks ? '/[^\P{Cc}\n\t]/u' : '/\p{Cc}/u', $text) !== 0) {
            throw new DomainException('invalid_quote_text');
        }
        return $text === '' ? null : $text;
    }

    public static function date(string $date): string {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new DomainException('invalid_date');
        }
        return $date;
    }
}
