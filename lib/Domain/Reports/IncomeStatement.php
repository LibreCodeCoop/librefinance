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
 * Pure income statement (demonstração do resultado) from the period movement
 * of result-nature accounts (functional minor units, debit positive).
 *
 * Revenue reads as credit movement and expenses as debit movement (a
 * negative amount is the opposite movement). A group's amount is the sum of
 * its descendants of the same class. Accounts whose nature is overridden
 * (memorandum, other) are not part of the result.
 */
final class IncomeStatement {
    public const SECTIONS = ['revenue', 'expense'];

    /**
     * @param list<array{id:int,code:string,name:string,class:string,kind:string,parentId:?int,nature:?string,movementMinor:int}> $accounts in code order
     * @return array{sections:array<string,array{totalMinor:int,accounts:list<array{id:int,code:string,name:string,kind:string,parentId:?int,depth:int,amountMinor:int}>}>,netResultMinor:int}
     */
    public static function build(array $accounts): array {
        $byId = [];
        foreach ($accounts as $account) {
            $byId[$account['id']] = $account;
        }
        $inResult = static fn (array $a): bool => in_array($a['class'], self::SECTIONS, true)
            && AccountNature::effective($a['class'], $a['nature']) === AccountNature::RESULT;
        $amount = [];
        foreach ($accounts as $account) {
            if ($account['kind'] !== AccountHierarchy::KIND_LEAF || $account['movementMinor'] === 0 || !$inResult($account)) {
                continue;
            }
            $natural = $account['class'] === 'revenue' ? -$account['movementMinor'] : $account['movementMinor'];
            $id = $account['id'];
            $guard = 0;
            while ($id !== null && isset($byId[$id]) && $byId[$id]['class'] === $account['class'] && $inResult($byId[$id])
                && $guard++ <= AccountHierarchy::MAX_DEPTH + 1) {
                $amount[$id] = ($amount[$id] ?? 0) + $natural;
                $id = $byId[$id]['parentId'];
            }
        }
        $sections = ['revenue' => ['totalMinor' => 0, 'accounts' => []], 'expense' => ['totalMinor' => 0, 'accounts' => []]];
        foreach ($accounts as $account) {
            $id = $account['id'];
            if (!isset($amount[$id]) || $amount[$id] === 0) {
                continue;
            }
            $depth = 0;
            $parent = $account['parentId'];
            while ($parent !== null && isset($byId[$parent]) && $byId[$parent]['class'] === $account['class']
                && $inResult($byId[$parent]) && $depth <= AccountHierarchy::MAX_DEPTH) {
                $depth++;
                $parent = $byId[$parent]['parentId'];
            }
            if ($depth === 0) {
                $sections[$account['class']]['totalMinor'] += $amount[$id];
            }
            $sections[$account['class']]['accounts'][] = [
                'id' => $id, 'code' => $account['code'], 'name' => $account['name'], 'kind' => $account['kind'],
                'parentId' => $account['parentId'], 'depth' => $depth, 'amountMinor' => $amount[$id],
            ];
        }
        $net = $sections['revenue']['totalMinor'] - $sections['expense']['totalMinor'];
        if (!is_int($net)) {
            throw new DomainException('amount_out_of_range');
        }
        return ['sections' => $sections, 'netResultMinor' => $net];
    }
}
