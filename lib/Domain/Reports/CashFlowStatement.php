<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Reports;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\AccountHierarchy;
use OCA\LibreFinance\Domain\Accounting\AccountNature;
use OCA\LibreFinance\Domain\Accounting\CashFlowActivity;

/**
 * Pure cash flow statement by the indirect method (demonstração dos fluxos
 * de caixa) from functional sums per account (debit positive).
 *
 * Cash is every bank or cash account. In a balanced ledger its change is the
 * opposite of the movement of all other accounts, so the statement starts
 * from the result of the period and adds the movement of every other balance
 * account to the activity of that account. A result account of another
 * activity leaves the operating one and enters its own. Memorandum and other
 * accounts stay out; if one is posted against a normal account, the
 * statement reports the difference instead of hiding it.
 */
final class CashFlowStatement {
    /**
     * @param list<array{id:int,code:string,name:string,class:string,kind:string,nature:?string,isCash:bool,activity:?string,openingMinor:int,movementMinor:int}> $accounts
     *   in code order; movementMinor is the movement of the period without year-end closings
     * @return array{openingCashMinor:int,netResultMinor:int,sections:array<string,array{totalMinor:int,lines:list<array{accountId:int,code:string,name:string,type:string,amountMinor:int}>}>,changeMinor:int,closingCashMinor:int,differenceMinor:int,balanced:bool}
     */
    public static function build(array $accounts): array {
        $opening = $change = $net = 0;
        $sections = array_fill_keys(CashFlowActivity::ALL, ['totalMinor' => 0, 'lines' => []]);
        $add = static function (string $activity, array $account, string $type, int|float $amount) use (&$sections): void {
            $sections[$activity]['totalMinor'] += $amount;
            $sections[$activity]['lines'][] = ['accountId' => $account['id'], 'code' => $account['code'],
                'name' => $account['name'], 'type' => $type, 'amountMinor' => $amount];
        };
        foreach ($accounts as $account) {
            if ($account['kind'] !== AccountHierarchy::KIND_LEAF) {
                continue;
            }
            if ($account['isCash']) {
                $opening += $account['openingMinor'];
                $change += $account['movementMinor'];
                continue;
            }
            $effect = -$account['movementMinor'];
            $nature = AccountNature::effective($account['class'], $account['nature']);
            if ($effect === 0 || in_array($nature, [AccountNature::MEMORANDUM, AccountNature::OTHER], true)) {
                continue;
            }
            $activity = CashFlowActivity::effective($account['activity']);
            if ($nature !== AccountNature::RESULT) {
                $add($activity, $account, 'balance', $effect);
                continue;
            }
            $net += $effect;
            if ($activity !== CashFlowActivity::OPERATING) {
                $add(CashFlowActivity::OPERATING, $account, 'reclassified', -$effect);
                $add($activity, $account, 'result', $effect);
            }
        }
        $sections[CashFlowActivity::OPERATING]['totalMinor'] += $net;
        $difference = $change;
        foreach ($sections as $section) {
            $difference -= $section['totalMinor'];
        }
        $closing = $opening + $change;
        foreach ([$opening, $change, $net, $closing, $difference, ...array_column($sections, 'totalMinor')] as $amount) {
            if (!is_int($amount)) {
                throw new DomainException('amount_out_of_range');
            }
        }
        return ['openingCashMinor' => $opening, 'netResultMinor' => $net, 'sections' => $sections,
            'changeMinor' => $change, 'closingCashMinor' => $closing,
            'differenceMinor' => $difference, 'balanced' => $difference === 0];
    }
}
