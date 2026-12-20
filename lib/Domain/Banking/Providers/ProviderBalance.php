<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Domain\Banking\Providers;

use InvalidArgumentException;

/**
 * Current balance of the connection's account as the bank reports it, in the
 * account's minor units. $blockedMinor and $limitMinor are informative (amounts
 * held by the bank and the overdraft limit) when the bank reports them.
 */
final readonly class ProviderBalance {
    private const MAX_MINOR = 9000000000000;

    public function __construct(
        public int $balanceMinor,
        public int $asOf,
        public ?int $blockedMinor = null,
        public ?int $limitMinor = null,
    ) {
        foreach ([$balanceMinor, $blockedMinor, $limitMinor] as $value) {
            if ($value !== null && abs($value) > self::MAX_MINOR) {
                throw new InvalidArgumentException('invalid_provider_balance');
            }
        }
        if ($asOf < 1) {
            throw new InvalidArgumentException('invalid_provider_balance');
        }
    }
}
