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
 * Pure statement of changes in equity (demonstração das mutações do
 * patrimônio líquido) of a period, from functional sums per account (debit
 * positive), shown as credit amounts.
 *
 * Every equity account goes from its opening to its closing balance through
 * what year-end closings brought to it and its other movements. The result
 * not closed yet is a line of its own: the result of the period enters it and
 * a closing takes it to the equity accounts. The totals therefore open and
 * close with the equity of the balance sheet at both dates.
 */
final class EquityChanges {
    private const COLUMNS = ['opening', 'closing', 'other'];

    /**
     * @param list<array{id:int,code:string,name:string,class:string,kind:string,parentId:?int,nature:?string,openingMinor:int,closingMinor:int,otherMinor:int}> $accounts
     *   in code order; closingMinor is the movement of year-end closings, otherMinor every other movement of the period
     * @return array{accounts:list<array{id:int,code:string,name:string,kind:string,parentId:?int,depth:int,openingMinor:int,resultMinor:int,transferredMinor:int,otherMinor:int,closingMinor:int}>,unclosedResult:array{openingMinor:int,resultMinor:int,transferredMinor:int,otherMinor:int,closingMinor:int},totals:array{openingMinor:int,resultMinor:int,transferredMinor:int,otherMinor:int,closingMinor:int}}
     */
    public static function build(array $accounts): array {
        $byId = [];
        $nature = [];
        foreach ($accounts as $account) {
            $byId[$account['id']] = $account;
            $nature[$account['id']] = AccountNature::effective($account['class'], $account['nature']);
        }
        $sums = [];
        $result = $total = array_fill_keys(self::COLUMNS, 0);
        foreach ($accounts as $account) {
            if ($account['kind'] !== AccountHierarchy::KIND_LEAF) {
                continue;
            }
            $own = $nature[$account['id']];
            foreach (self::COLUMNS as $column) {
                $value = -$account[$column . 'Minor'];
                if ($value === 0) {
                    continue;
                }
                if ($own === AccountNature::RESULT) {
                    $result[$column] += $value;
                } elseif ($own === AccountNature::EQUITY) {
                    $total[$column] += $value;
                    $id = $account['id'];
                    $guard = 0;
                    // Roll up through equity ancestors; another nature stops the rollup.
                    while ($id !== null && isset($byId[$id]) && $nature[$id] === $own && $guard++ <= AccountHierarchy::MAX_DEPTH + 1) {
                        $sums[$id] ??= array_fill_keys(self::COLUMNS, 0);
                        $sums[$id][$column] += $value;
                        $id = $byId[$id]['parentId'];
                    }
                }
            }
        }
        $lines = [];
        foreach ($accounts as $account) {
            $id = $account['id'];
            if (!isset($sums[$id])) {
                continue;
            }
            $depth = 0;
            $parent = $account['parentId'];
            while ($parent !== null && isset($byId[$parent]) && $nature[$parent] === AccountNature::EQUITY && $depth <= AccountHierarchy::MAX_DEPTH) {
                $depth++;
                $parent = $byId[$parent]['parentId'];
            }
            $lines[] = ['id' => $id, 'code' => $account['code'], 'name' => $account['name'], 'kind' => $account['kind'],
                'parentId' => $account['parentId'], 'depth' => $depth]
                + self::line($sums[$id]['opening'], 0, $sums[$id]['closing'], $sums[$id]['other']);
        }
        return [
            'accounts' => $lines,
            'unclosedResult' => self::line($result['opening'], $result['other'], $result['closing'], 0),
            'totals' => self::line($total['opening'] + $result['opening'], $result['other'],
                $total['closing'] + $result['closing'], $total['other']),
        ];
    }

    /** @return array{openingMinor:int,resultMinor:int,transferredMinor:int,otherMinor:int,closingMinor:int} */
    private static function line(int|float $opening, int|float $result, int|float $transferred, int|float $other): array {
        $closing = $opening + $result + $transferred + $other;
        if (!is_int($opening) || !is_int($result) || !is_int($transferred) || !is_int($other) || !is_int($closing)) {
            throw new DomainException('amount_out_of_range');
        }
        return ['openingMinor' => $opening, 'resultMinor' => $result, 'transferredMinor' => $transferred,
            'otherMinor' => $other, 'closingMinor' => $closing];
    }
}
