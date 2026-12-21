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

/**
 * Pure statement of financial position (balanço patrimonial) built from
 * functional account balances (debit positive) at a date.
 *
 * Accounts are grouped by effective nature. Amounts are shown with their
 * natural sign: assets as debit balances, liabilities and equity as credit
 * balances (a negative amount is an abnormal balance). A group's amount is
 * the sum of its descendants of the same nature. The result of a year not yet
 * closed (result-nature accounts) is a computed equity line, so the
 * statement balances before and after a year-end closing. Memorandum and
 * other accounts are listed apart and never enter the totals.
 */
final class BalanceSheet {
    public const SECTIONS = [AccountNature::ASSET, AccountNature::LIABILITY, AccountNature::EQUITY,
        AccountNature::MEMORANDUM, AccountNature::OTHER];

    /**
     * @param list<array{id:int,code:string,name:string,class:string,kind:string,parentId:?int,nature:?string,balanceMinor:int}> $accounts in code order
     * @return array{sections:array<string,array{totalMinor:int,accounts:list<array{id:int,code:string,name:string,kind:string,parentId:?int,depth:int,amountMinor:int}>}>,unclosedResultMinor:int,liabilitiesAndEquityMinor:int,differenceMinor:int,balanced:bool}
     */
    public static function build(array $accounts): array {
        $byId = [];
        $nature = [];
        foreach ($accounts as $account) {
            $byId[$account['id']] = $account;
            $nature[$account['id']] = AccountNature::effective($account['class'], $account['nature']);
        }
        $amount = [];
        $unclosed = 0;
        foreach ($accounts as $account) {
            if ($account['kind'] !== AccountHierarchy::KIND_LEAF || $account['balanceMinor'] === 0) {
                continue;
            }
            $own = $nature[$account['id']];
            if ($own === AccountNature::RESULT) {
                $unclosed -= $account['balanceMinor'];
                continue;
            }
            // Natural sign: only asset (and memorandum/other, kept as debit) read as debit balances.
            $natural = in_array($own, [AccountNature::LIABILITY, AccountNature::EQUITY], true)
                ? -$account['balanceMinor'] : $account['balanceMinor'];
            $id = $account['id'];
            $guard = 0;
            // Roll up through ancestors of the same nature; another nature stops the rollup.
            while ($id !== null && isset($byId[$id]) && $nature[$id] === $own && $guard++ <= AccountHierarchy::MAX_DEPTH + 1) {
                $amount[$id] = ($amount[$id] ?? 0) + $natural;
                $id = $byId[$id]['parentId'];
            }
        }
        $sections = [];
        foreach (self::SECTIONS as $section) {
            $sections[$section] = ['totalMinor' => 0, 'accounts' => []];
        }
        foreach ($accounts as $account) {
            $id = $account['id'];
            if (!isset($amount[$id]) || $amount[$id] === 0) {
                continue;
            }
            $own = $nature[$id];
            $parent = $account['parentId'];
            $isTop = $parent === null || !isset($byId[$parent]) || $nature[$parent] !== $own;
            if ($isTop) {
                $sections[$own]['totalMinor'] += $amount[$id];
            }
            $sections[$own]['accounts'][] = [
                'id' => $id, 'code' => $account['code'], 'name' => $account['name'], 'kind' => $account['kind'],
                'parentId' => $parent, 'depth' => self::depth($byId, $nature, $id), 'amountMinor' => $amount[$id],
            ];
        }
        $liabilitiesAndEquity = $sections[AccountNature::LIABILITY]['totalMinor']
            + $sections[AccountNature::EQUITY]['totalMinor'] + $unclosed;
        $difference = $sections[AccountNature::ASSET]['totalMinor'] - $liabilitiesAndEquity;
        if (!is_int($unclosed) || !is_int($difference)) {
            throw new DomainException('amount_out_of_range');
        }
        return [
            'sections' => $sections,
            'unclosedResultMinor' => $unclosed,
            'liabilitiesAndEquityMinor' => $liabilitiesAndEquity,
            'differenceMinor' => $difference,
            'balanced' => $difference === 0,
        ];
    }

    /**
     * Depth inside its section: 0 for a top account.
     *
     * @param array<int, array<string,mixed>> $byId
     * @param array<int, string> $nature
     */
    private static function depth(array $byId, array $nature, int $id): int {
        $depth = 0;
        $parent = $byId[$id]['parentId'];
        while ($parent !== null && isset($byId[$parent]) && $nature[$parent] === $nature[$id] && $depth <= AccountHierarchy::MAX_DEPTH) {
            $depth++;
            $parent = $byId[$parent]['parentId'];
        }
        return $depth;
    }
}
