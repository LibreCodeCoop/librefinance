<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Budgets;

/**
 * Budget beside actual amounts, by category (and dimension value) and month. Integer minor units only.
 *
 * A month without a budget stays null: it has no difference and no percentage, and its actual amount is
 * still counted in the actual total. So the actual totals are always those of the report they come from.
 */
final class BudgetComparison {
    /**
     * @param list<string> $months the twelve months, Y-m
     * @param list<array{direction:string,categoryId:int,valueId:?int,month:string,amountMinor:int}> $lines
     * @param list<array{direction:string,categoryId:int,valueId:?int,month:string,amountMinor:int}> $actuals
     * @return array{rows:list<array<string,mixed>>,totals:array{income:array<string,mixed>,expense:array<string,mixed>}}
     */
    public static function build(array $months, array $lines, array $actuals, int $warnPercent): array {
        $budget = [];
        $actual = [];
        $keys = [];
        foreach ([[$lines, &$budget], [$actuals, &$actual]] as [$source, &$target]) {
            foreach ($source as $item) {
                $key = $item['direction'] . '|' . $item['categoryId'] . '|' . ($item['valueId'] ?? 0);
                $keys[$key] = ['direction' => $item['direction'], 'categoryId' => $item['categoryId'], 'valueId' => $item['valueId']];
                $target[$key][$item['month']] = ($target[$key][$item['month']] ?? 0) + $item['amountMinor'];
            }
        }
        unset($target);
        $rows = [];
        $sums = ['income' => [], 'expense' => []];
        foreach ($keys as $key => $identity) {
            $cells = [];
            foreach ($months as $month) {
                $planned = $budget[$key][$month] ?? null;
                $spent = $actual[$key][$month] ?? 0;
                $cells[] = ['month' => $month] + self::cell($planned, $spent, $planned === null ? 0 : $spent,
                    $identity['direction'], $warnPercent);
            }
            $rows[] = $identity + ['months' => $cells, 'total' => self::total($cells, $identity['direction'], $warnPercent)];
            array_push($sums[$identity['direction']], ...$cells);
        }
        usort($rows, static fn(array $a, array $b): int => [$b['direction'], $a['categoryId'], $a['valueId'] ?? 0]
            <=> [$a['direction'], $b['categoryId'], $b['valueId'] ?? 0]);
        return ['rows' => $rows, 'totals' => [
            'income' => self::total($sums['income'], 'income', $warnPercent),
            'expense' => self::total($sums['expense'], 'expense', $warnPercent)]];
    }

    /**
     * @param list<array<string,mixed>> $cells
     * @return array<string,mixed>
     */
    private static function total(array $cells, string $direction, int $warnPercent): array {
        $planned = null;
        $actual = 0;
        $comparable = 0;
        foreach ($cells as $cell) {
            $actual += $cell['actualMinor'];
            if ($cell['budgetMinor'] !== null) {
                $planned = ($planned ?? 0) + $cell['budgetMinor'];
                $comparable += $cell['comparableMinor'];
            }
        }
        return self::cell($planned, $actual, $comparable, $direction, $warnPercent);
    }

    /**
     * @param int $comparable actual amount of what has a budget
     * @return array{budgetMinor:?int,actualMinor:int,comparableMinor:int,differenceMinor:?int,usedPercent:?int,state:string}
     */
    private static function cell(?int $budget, int $actual, int $comparable, string $direction, int $warnPercent): array {
        $used = $budget === null || $budget === 0 ? null : intdiv($comparable * 100, $budget);
        $state = match (true) {
            $budget === null => 'no_budget',
            // Receiving more than planned is not a problem to warn about.
            $direction === 'income' => 'ok',
            $comparable > $budget => 'over',
            $budget > 0 && $comparable * 100 >= $budget * $warnPercent => 'warning',
            default => 'ok',
        };
        return ['budgetMinor' => $budget, 'actualMinor' => $actual, 'comparableMinor' => $comparable,
            'differenceMinor' => $budget === null ? null : $budget - $comparable, 'usedPercent' => $used, 'state' => $state];
    }
}
