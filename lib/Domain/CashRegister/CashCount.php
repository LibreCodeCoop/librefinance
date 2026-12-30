<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\CashRegister;

use DomainException;

/** The arithmetic of a cash count, in minor units. */
final class CashCount {
    public const MAX_MINOR = 9000000000000;

    /**
     * @param int $bookMinor what the drawer should have held when it was opened
     * @param int $openingMinor what was counted at opening
     * @param int $inMinor money that came in during the session, positive
     * @param int $outMinor money that went out during the session, positive
     * @param null|int $countedMinor what was counted at closing; null while the session is open
     * @return array{openingDifferenceMinor:int,expectedMinor:int,countDifferenceMinor:?int,differenceMinor:?int}
     *         differenceMinor joins both differences: it brings the ledger to what was counted
     */
    public static function result(int $bookMinor, int $openingMinor, int $inMinor, int $outMinor, ?int $countedMinor): array {
        self::counted($openingMinor);
        if ($countedMinor !== null) {
            self::counted($countedMinor);
        }
        if ($inMinor < 0 || $outMinor < 0) {
            throw new DomainException('invalid_cash_amount');
        }
        $expected = $openingMinor + $inMinor - $outMinor;
        return ['openingDifferenceMinor' => $openingMinor - $bookMinor, 'expectedMinor' => $expected,
            'countDifferenceMinor' => $countedMinor === null ? null : $countedMinor - $expected,
            'differenceMinor' => $countedMinor === null ? null : $openingMinor - $bookMinor + $countedMinor - $expected];
    }

    /** Money in a drawer is never negative. */
    public static function counted(int $minor): int {
        return $minor >= 0 && $minor <= self::MAX_MINOR ? $minor : throw new DomainException('invalid_cash_amount');
    }
}
