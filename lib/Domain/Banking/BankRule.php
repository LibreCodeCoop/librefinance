<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DomainException;

/**
 * Conditions a statement line must meet, all of them, for a rule to suggest something. Pure: it reads nothing
 * and decides nothing else.
 */
final class BankRule {
    public const DIRECTIONS = ['any', 'in', 'out'];
    private const MAX_MINOR = 9000000000000;

    public readonly string $text;
    private readonly string $needle;

    /** Amounts are absolute values in minor units, both bounds included. */
    public function __construct(
        string $text,
        public readonly string $direction,
        public readonly ?int $accountId,
        public readonly ?int $amountMin,
        public readonly ?int $amountMax,
    ) {
        $this->text = trim($text);
        $this->needle = self::normalize($text);
        if (mb_strlen($this->text) > 160 || preg_match('/\p{Cc}/u', $this->text) !== 0
            || ($this->text !== '' && mb_strlen($this->needle) < 2)
            || !in_array($direction, self::DIRECTIONS, true) || ($accountId !== null && $accountId < 1)) {
            throw new DomainException('invalid_bank_rule');
        }
        foreach ([$amountMin, $amountMax] as $bound) {
            if ($bound !== null && ($bound < 1 || $bound > self::MAX_MINOR)) {
                throw new DomainException('invalid_bank_rule');
            }
        }
        if ($amountMin !== null && $amountMax !== null && $amountMin > $amountMax) {
            throw new DomainException('invalid_bank_rule');
        }
        // An account or a direction alone fits almost every line: it would suggest noise.
        if ($this->needle === '' && $amountMin === null && $amountMax === null) {
            throw new DomainException('bank_rule_too_broad');
        }
    }

    public function matches(int $accountId, int $amountMinor, string $description, string $counterparty = ''): bool {
        $amount = abs($amountMinor);
        return ($this->accountId === null || $this->accountId === $accountId)
            && ($this->direction === 'any' || ($this->direction === 'in') === ($amountMinor > 0))
            && ($this->amountMin === null || $amount >= $this->amountMin)
            && ($this->amountMax === null || $amount <= $this->amountMax)
            // The two fields are searched apart, so a text never matches across them.
            && ($this->needle === '' || str_contains(self::normalize($description), $this->needle)
                || str_contains(self::normalize($counterparty), $this->needle));
    }

    /** Case, accents and repeated spaces never decide a match: banks write the same name in many ways. */
    public static function normalize(string $text): string {
        $plain = \Normalizer::normalize($text, \Normalizer::FORM_KD);
        $plain = preg_replace(['/\p{Mn}+/u', '/\s+/u'], ['', ' '], $plain === false ? $text : $plain);
        return trim(mb_strtolower((string)$plain));
    }
}
