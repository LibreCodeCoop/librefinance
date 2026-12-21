<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Accounting;

use DomainException;

/**
 * Pure arithmetic of a year-end result closing (exact integers, functional
 * minor units, debit positive).
 *
 * Every result account is brought to zero against a remainder equity account
 * (for example "retained earnings" or a cooperative's surplus account). When
 * the year's net result is a surplus, allocation rules move a share of it
 * (basis points, rounded down, the rounding stays in the remainder) to other
 * equity accounts, for example legal reserves. A loss goes entirely to the
 * remainder account.
 *
 * The year's net result is computed from base balances, that is, without the
 * closing journals of this year (and their reversals), so a closing done in
 * several steps or completed later (after late postings) never counts an
 * earlier closing twice; shares already allocated are subtracted.
 */
final class YearEndClosingPlan {
    public const MAX_RULES = 10;
    public const FULL = 10000;

    /**
     * @param list<array{accountId:int,currentMinor:int,baseMinor:int}> $results result accounts in report order
     * @param list<array{accountId:int,basisPoints:int,postedMinor:int}> $rules allocation rules with what earlier closing journals already moved to each
     * @return array{netResultMinor:int,resultLegs:list<array{accountId:int,amountMinor:int}>,remaining:int,shares:list<array{accountId:int,basisPoints:int,targetMinor:int,postedMinor:int,amountMinor:int}>,final:bool,remainderMinor:int}
     */
    public static function compute(array $results, array $rules, int $maxResultLegs): array {
        if ($maxResultLegs < 1) {
            throw new DomainException('invalid_closing_plan');
        }
        $net = 0;
        $open = [];
        foreach ($results as $row) {
            $net -= $row['baseMinor'];
            if ($row['currentMinor'] !== 0) {
                $open[] = ['accountId' => $row['accountId'], 'amountMinor' => -$row['currentMinor']];
            }
        }
        if (!is_int($net)) {
            throw new DomainException('amount_out_of_range');
        }
        $legs = array_slice($open, 0, $maxResultLegs);
        $remaining = count($open) - count($legs);
        $final = $remaining === 0;
        $shares = [];
        $sum = 0;
        foreach ($legs as $leg) {
            $sum += $leg['amountMinor'];
        }
        if ($final) {
            foreach ($rules as $rule) {
                $target = self::share($net, $rule['basisPoints']);
                // Equity is credited: the leg still needed is the target credit minus what earlier closings posted.
                $amount = -$target - $rule['postedMinor'];
                $shares[] = ['accountId' => $rule['accountId'], 'basisPoints' => $rule['basisPoints'],
                    'targetMinor' => $target, 'postedMinor' => -$rule['postedMinor'], 'amountMinor' => $amount];
                $sum += $amount;
            }
        }
        if (!is_int($sum)) {
            throw new DomainException('amount_out_of_range');
        }
        return ['netResultMinor' => $net, 'resultLegs' => $legs, 'remaining' => $remaining, 'shares' => $shares,
            'final' => $final, 'remainderMinor' => -$sum];
    }

    /** Share of a surplus in basis points, rounded down; a loss or zero has no share. */
    public static function share(int $net, int $basisPoints): int {
        if ($basisPoints < 1 || $basisPoints > self::FULL) {
            throw new DomainException('invalid_closing_rule');
        }
        if ($net <= 0) {
            return 0;
        }
        return intdiv($net, self::FULL) * $basisPoints + intdiv(($net % self::FULL) * $basisPoints, self::FULL);
    }
}
