<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Accounting;

use DomainException;

/**
 * Activity of a ledger account in the cash flow statement. Pure: no
 * persistence. An account is operating until a manager says otherwise.
 */
final class CashFlowActivity {
    public const OPERATING = 'operating';
    public const INVESTING = 'investing';
    public const FINANCING = 'financing';
    public const ALL = [self::OPERATING, self::INVESTING, self::FINANCING];

    /** Effective activity of a stored value. */
    public static function effective(?string $stored): string {
        return $stored === null || $stored === '' ? self::OPERATING : self::assertValid($stored);
    }

    /** Value to store: null for operating, the default. */
    public static function stored(string $activity): ?string {
        return self::assertValid($activity) === self::OPERATING ? null : $activity;
    }

    private static function assertValid(string $activity): string {
        if (!in_array($activity, self::ALL, true)) {
            throw new DomainException('invalid_cash_flow_activity');
        }
        return $activity;
    }
}
