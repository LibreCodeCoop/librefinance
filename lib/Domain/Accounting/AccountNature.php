<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Accounting;

use DomainException;

/**
 * Reporting nature of a ledger account, as statutory charts and their
 * electronic bookkeeping layouts classify it. Pure: no persistence.
 *
 * The nature is derived from the account class; a workspace manager may store
 * an explicit override (for example a memorandum account kept in an asset or
 * liability class). Revenue and expense accounts share the "result" nature.
 */
final class AccountNature {
    public const ASSET = 'asset';
    public const LIABILITY = 'liability';
    public const EQUITY = 'equity';
    public const RESULT = 'result';
    public const MEMORANDUM = 'memorandum';
    public const OTHER = 'other';
    public const ALL = [self::ASSET, self::LIABILITY, self::EQUITY, self::RESULT, self::MEMORANDUM, self::OTHER];

    private const BY_CLASS = [
        'asset' => self::ASSET,
        'liability' => self::LIABILITY,
        'equity' => self::EQUITY,
        'revenue' => self::RESULT,
        'expense' => self::RESULT,
    ];

    public static function derive(string $class): string {
        if (!isset(self::BY_CLASS[$class])) {
            throw new DomainException('invalid_account_class');
        }
        return self::BY_CLASS[$class];
    }

    /** Effective nature: the stored override when present, otherwise derived from the class. */
    public static function effective(string $class, ?string $override): string {
        if ($override === null || $override === '') {
            return self::derive($class);
        }
        return self::assertValid($override);
    }

    public static function assertValid(string $nature): string {
        if (!in_array($nature, self::ALL, true)) {
            throw new DomainException('invalid_account_nature');
        }
        return $nature;
    }
}
