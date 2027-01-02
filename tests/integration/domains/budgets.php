<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Budgets: drafts and versions, copies of the year before and the comparison with the financial summary.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(5));
$error = static fn(string $code): \Closure => static fn(array $v): bool => ($v['error'] ?? null) === $code;
$space = $t->check('create workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic budgets ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . $space['id'];
$ids = array_map('intval', array_column($t->check('read accounts', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'id', 'code'));
[$bank, $income, $expense] = [$ids['1000'], $ids['4000'], $ids['5000']];
$category = static fn(string $code, string $kind, int $account, ?int $parent = null): int => (int)$t->check('create category ' . $code, $a, 'POST',
    $base . '/categories', ['code' => $code . $tag, 'name' => 'Synthetic ' . $code, 'kind' => $kind, 'accountId' => $account, 'parentId' => $parent], 201)['id'];
$sales = $category('sales', 'income', $income);
$rent = $category('rent', 'expense', $expense);
$travel = $category('travel', 'expense', $expense);
$capital = $category('capital', 'income', (int)$t->check('create equity', $a, 'POST', $base . '/accounts',
    ['code' => '3100', 'name' => 'Synthetic capital', 'class' => 'equity'], 201)['id']);
$dimension = (int)$t->check('create dimension', $a, 'POST', $base . '/dimensions', ['code' => 'site', 'label' => 'Synthetic site'], 201)['id'];
$value = static fn(string $code): int => (int)$t->check('create value ' . $code, $a, 'POST', $base . '/dimensions/' . $dimension . '/values',
    ['code' => $code, 'label' => 'Synthetic ' . $code, 'effectiveFrom' => '2025-01-01'], 201)['id'];
[$north, $south] = [$value('north'), $value('south')];
$entry = static function (int $debit, int $credit, int $amount, string $on, ?int $categoryId, array $allocations = []) use ($t, $a, $base, $tag): int {
    static $n = 0;
    return (int)$t->check('post entry ' . ++$n, $a, 'POST', $base . '/journals', ['debitId' => $debit, 'creditId' => $credit,
        'amountMinor' => $amount, 'date' => $on, 'memo' => 'Synthetic', 'externalKey' => 'budget-entry:' . $tag . ':' . $n,
        'categoryId' => $categoryId, 'allocations' => $allocations], 201)['id'];
};
$legs = static fn(array $parts): array => array_map(static fn(int $id): array => ['legIndex' => 0, 'definitionId' => $dimension,
    'valueId' => $id, 'amountMinor' => $parts[$id]], array_keys($parts));
$entry($expense, $bank, 70000, '2025-01-10', $rent);
$entry($expense, $bank, 5000, '2025-02-10', $travel);
$entry($bank, $income, 90000, '2025-03-10', $sales);
$entry($expense, $bank, 80000, '2026-01-10', $rent, $legs([$north => 33333, $south => 46667]));
$entry($expense, $bank, 100001, '2026-02-10', $rent);
$entry($expense, $bank, 1234, '2026-02-11', $travel, $legs([$north => 1234]));
$entry($bank, $income, 200000, '2026-02-12', $sales);
$wrong = $entry($expense, $bank, 999, '2026-03-01', $travel);
$entry($expense, $bank, 77, '2026-04-01', null);
$t->check('reverse one entry', $a, 'POST', $base . '/journals/' . $wrong . '/reverse', [], 200);

$new = static fn(array $data, int $status = 201, ?\Closure $test = null, string $who = 'lfmaintestA'): array => $t->check('new budget ' . json_encode($data),
    $who, 'POST', $base . '/budgets', $data + ['firstMonth' => '2026-01', 'label' => 'Synthetic plan'], $status, $test);
$save = static fn(array $budget, array $lines, int $status = 200, ?\Closure $test = null, int $warn = 80): array => $t->check('save lines', $a, 'PUT',
    $base . '/budgets/' . $budget['id'], ['expectedRevision' => $budget['revision'], 'label' => $budget['label'], 'warnPercent' => $warn,
        'lines' => $lines], $status, $test);
$line = static fn(int $categoryId, string $month, ?int $amount, ?int $valueId = null): array => ['categoryId' => $categoryId,
    'month' => $month, 'amountMinor' => $amount] + ($valueId === null ? [] : ['valueId' => $valueId]);

$t->check('another user sees no budgets', $b, 'GET', $base . '/budgets', null, 404);
$new([], 404, null, $b);
$t->check('grant operator access', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$new([], 403, null, $b);
$new(['firstMonth' => '2026-13'], 422, $error('invalid_budget_month'));
$new(['warnPercent' => 0], 422, $error('invalid_budget_warning'));
$new(['dimensionId' => 999999999], 404, $error('dimension_definition_not_found'));
$new(['copyFrom' => 'previous_budget'], 422, $error('budget_copy_empty'));
$draft = $new([]);
$new([], 409, $error('budget_draft_exists'));
$t->check('an operator cannot save', $b, 'PUT', $base . '/budgets/' . $draft['id'], ['expectedRevision' => 1, 'label' => 'x', 'warnPercent' => 80], 403);
$t->check('an empty budget is not approved', $a, 'POST', $base . '/budgets/' . $draft['id'] . '/approve', ['expectedRevision' => 1], 422, $error('budget_empty'));
foreach ([[$line($rent, '2027-01', 1)], [$line($rent, '2026-01', -1)], [$line($rent, '2026-01', 1), $line($rent, '2026-01', 2)]] as $bad) {
    $save($draft, $bad, 422, $error('invalid_budget_line'));
}
$save($draft, [$line($capital, '2026-01', 1)], 422, $error('budget_category_incompatible'));
$save($draft, [$line(999999999, '2026-01', 1)], 422, $error('budget_category_incompatible'));
$save($draft, [$line($rent, '2026-01', 1, $north)], 422, $error('budget_value_incompatible'));
$draft = $save($draft, [$line($rent, '2026-01', 100000), $line($rent, '2026-02', 100000), $line($travel, '2026-02', 0),
    $line($travel, '2026-03', 500), $line($sales, '2026-02', 150000)]);
$save(['revision' => 1] + $draft, [], 409, $error('concurrent_change'));
$draft = $save($draft, [$line($travel, '2026-03', null)]);
$t->record('the removed month has no budget', count($draft['lines']) === 4, 'lines', $draft['lines']);

$compare = static fn(int $id, string $basis = 'accrual', int $status = 200, ?\Closure $test = null): array => $t->check('compare', $a, 'GET',
    $base . '/budgets/' . $id . '/comparison?basis=' . $basis, null, $status, $test);
$row = static function (array $comparison, int $categoryId, ?int $valueId = null): array {
    foreach ($comparison['rows'] as $row) {
        if ($row['categoryId'] === $categoryId && $row['valueId'] === $valueId) {
            return $row;
        }
    }
    return [];
};
$cell = static fn(array $row, int $month): array => array_values(array_intersect_key($row['months'][$month - 1],
    ['budgetMinor' => 1, 'actualMinor' => 1, 'differenceMinor' => 1, 'usedPercent' => 1, 'state' => 1]));
$result = $compare($draft['id']);
$t->record('january is at the warning', $cell($row($result, $rent), 1) === [100000, 80000, 20000, 80, 'warning'], 'cell', $row($result, $rent));
$t->record('february is one cent over', $cell($row($result, $rent), 2) === [100000, 100001, -1, 100, 'over'], 'cell', $row($result, $rent));
$t->record('zero is a budget', $cell($row($result, $travel), 2) === [0, 1234, -1234, null, 'over'], 'cell', $row($result, $travel));
$t->record('a month without a budget is not', $cell($row($result, $travel), 3) === [null, 999, null, null, 'no_budget']
    || $cell($row($result, $travel), 3) === [null, 0, null, null, 'no_budget'], 'cell', $row($result, $travel));
$t->record('more income is no warning', $cell($row($result, $sales), 2) === [150000, 200000, -50000, 133, 'ok'], 'cell', $row($result, $sales));
$report = static function (string $basis) use ($t, $a, $base): array {
    $v = $t->check('financial summary', $a, 'GET', '/spaces/' . explode('/', $base)[2]
        . '/financial-summary?report=income_expense&source=ledger&basis=' . $basis . '&from=2026-01-01&through=2026-12-31', null, 200);
    return [(int)$v['currencies'][0]['incomeMinor'], (int)$v['currencies'][0]['expenseMinor']];
};
foreach (['accrual', 'cash'] as $basis) {
    $totals = $compare($draft['id'], $basis)['totals'];
    $t->record('the actual amounts are those of the report, ' . $basis, [$totals['income']['actualMinor'], $totals['expense']['actualMinor']]
        === $report($basis), 'totals', [$totals, $report($basis)]);
}
$compare($draft['id'], 'other', 422, $error('invalid_basis'));
$t->check('an operator reads it', $b, 'GET', $base . '/budgets/' . $draft['id'] . '/comparison', null, 200);

// Open bills: apart from the actual amounts, and moving there when they are paid. A budget of the current year.
$today = (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
$year = (int)substr($today, 0, 4);
$future = ($year + 1) . '-03';
$open = $t->check('create a workspace for open bills', $a, 'POST', '/spaces', ['name' => 'Synthetic open ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$openBase = '/spaces/' . $open['id'];
$openIds = array_map('intval', array_column($t->check('read its accounts', $a, 'GET', $openBase . '/accounts', null, 200)['accounts'], 'id', 'code'));
$goods = (int)$t->check('create its category', $a, 'POST', $openBase . '/categories', ['code' => 'goods' . $tag, 'name' => 'Synthetic goods', 'kind' => 'expense', 'accountId' => $openIds['5000']], 201)['id'];
$supplier = (int)$t->check('create a supplier', $a, 'POST', $openBase . '/contacts', ['name' => 'Synthetic supplier', 'kind' => 'vendor'], 201)['id'];
$bill = static function (string $number, int $amount, string $due) use ($t, $a, $openBase, $supplier, $goods): array {
    $bill = $t->check('create bill ' . $number, $a, 'POST', $openBase . '/invoices', ['number' => $number, 'kind' => 'bill', 'contactId' => $supplier,
        'issueOn' => '2025-01-02', 'dueOn' => $due, 'country' => 'BR', 'lines' => [['description' => 'Synthetic', 'quantity' => 1, 'unitPriceMinor' => $amount]]], 201);
    $t->check('classify it', $a, 'PUT', $openBase . '/invoices/' . $bill['id'] . '/category', ['categoryId' => $goods, 'expectedVersion' => $bill['version'] ?? 0], 200);
    return $bill;
};
$issue = static fn(array $bill): array => $t->check('issue it', $a, 'POST', $openBase . '/invoices/' . $bill['id'] . '/issue', [], 200);
$due = $bill('B-1', 30000, $future . '-10');
$issue($due);
$bill('B-draft', 1111, $future . '-11');
$late = $bill('B-late', 700, '2025-02-01');
$issue($late);
$t->check('a bill without a category', $a, 'POST', $openBase . '/obligations', ['kind' => 'payable', 'description' => 'Synthetic loose', 'amountMinor' => 50,
    'issuedOn' => '2025-01-02', 'dueOn' => $future . '-31'], 201);
$planned = static function (int $year, int $month) use ($t, $a, $openBase, $goods): array {
    $v = $t->check('budget ' . $year, $a, 'POST', $openBase . '/budgets', ['firstMonth' => $year . '-01', 'label' => 'Synthetic ' . $year], 201);
    return $t->check('plan it', $a, 'PUT', $openBase . '/budgets/' . $v['id'], ['expectedRevision' => $v['revision'], 'label' => $v['label'], 'warnPercent' => 80,
        'lines' => [['categoryId' => $goods, 'month' => sprintf('%d-%02d', $year, $month), 'amountMinor' => 40000]]], 200);
};
[$thisYear, $nextYear] = [$planned($year, (int)substr($today, 5, 2)), $planned($year + 1, 3)];
$openCells = static function (array $budget, int $month, string $basis = 'cash', string $who = 'lfmaintestA') use ($t, $openBase, $goods, $row): array {
    $v = $t->check('compare open bills', $who, 'GET', $openBase . '/budgets/' . $budget['id'] . '/comparison?basis=' . $basis, null, 200);
    $cell = $row($v, $goods)['months'][$month - 1];
    return [$cell['actualMinor'], $cell['committedMinor'], $cell['availableMinor'], $v['totals']['expense']['committedMinor']];
};
$found = $openCells($nextYear, 3);
$t->record('an issued bill is committed, a draft is not', $found === [0, 30000, 10000, 30050], 'cells', $found);
$found = $openCells($thisYear, (int)substr($today, 5, 2));
$t->record('an overdue bill counts now', $found === [0, 700, 39300, 700], 'cells', $found);
$found = $openCells($nextYear, 3, 'accrual');
$t->record('the accrual basis does not tell them apart', array_slice($found, 1) === [null, null, null], 'cells', $found);
$t->check('pay part of the late bill', $a, 'POST', $openBase . '/invoices/' . $late['id'] . '/cash-payments', ['bankAccountId' => $openIds['1000'],
    'counterAccountId' => $openIds['5000'], 'amountMinor' => 200, 'paidOn' => $today, 'operationKey' => 'budget-open:' . $tag], 201);
$found = $openCells($thisYear, (int)substr($today, 5, 2));
$t->record('what was paid moves to the actual amount and is not counted twice', $found === [200, 500, 39300, 500], 'cells', $found);

// Before a bill is confirmed: what it does to the approved budget. 30000 of 40000 are already open in that month.
$effect = static fn(array $bill, string $who = 'lfmaintestA', int $status = 200, ?\Closure $test = null): array => $t->check('effect on the budget', $who, 'GET',
    $openBase . '/budgets/bill-effect/' . $bill['id'], null, $status, $test);
$small = $bill('B-small', 1000, $future . '-20');
$t->record('a draft budget is not compared', $effect($small)['effect'] === null, 'draft');
$t->check('approve it', $a, 'POST', $openBase . '/budgets/' . $nextYear['id'] . '/approve', ['expectedRevision' => $nextYear['revision']], 200);
$found = $effect($small)['effect'];
$t->record('what was open is counted once, without this bill', [$found['budgetId'], $found['month'], $found['budgetMinor'], $found['actualMinor'], $found['committedMinor'],
    $found['availableMinor'], $found['documentMinor'], $found['remainingMinor'], $found['state']] === [$nextYear['id'], $future, 40000, 0, 30000, 10000, 1000, 9000, 'ok'], 'effect', $found);
$large = $bill('B-large', 10001, $future . '-21');
$found = $effect($large)['effect'];
$t->record('one cent above is over', [$found['remainingMinor'], $found['state']] === [-1, 'over'], 'effect', $found);
$found = $effect($bill('B-other-month', 1, ($year + 1) . '-04-01'))['effect'];
$t->record('a month without a budget has no limit', [$found['budgetMinor'], $found['remainingMinor'], $found['state']] === [null, null, 'no_budget'], 'effect', $found);
$t->record('a year without an approved budget is not compared', $effect($bill('B-later', 1, ($year + 2) . '-01-01'))['effect'] === null, 'later');
$loose = $t->check('create a bill without a category', $a, 'POST', $openBase . '/invoices', ['number' => 'B-loose', 'kind' => 'bill', 'contactId' => $supplier,
    'issueOn' => '2025-01-02', 'dueOn' => $future . '-22', 'country' => 'BR', 'lines' => [['description' => 'Synthetic', 'quantity' => 1, 'unitPriceMinor' => 5]]], 201);
$t->record('nor is a bill without a category', $effect($loose)['effect'] === null, 'loose');
$effect($small, $b, 404);
$t->check('a bill of another workspace is not found', $a, 'GET', $base . '/budgets/bill-effect/' . $small['id'], null, 404, $error('invoice_not_found'));
$issue($large);
$t->record('it warns and does not block', $effect($large)['effect'] === null, 'issued');
$found = $effect($small)['effect'];
$t->record('the confirmed bill is now open for the others', [$found['committedMinor'], $found['remainingMinor']] === [40001, -1001], 'effect', $found);

$approve = static fn(array $budget, int $status = 200, ?\Closure $test = null): array => $t->check('approve', $a, 'POST',
    $base . '/budgets/' . $budget['id'] . '/approve', ['expectedRevision' => $budget['revision']], $status, $test);
$t->check('an operator cannot approve', $b, 'POST', $base . '/budgets/' . $draft['id'] . '/approve', ['expectedRevision' => $draft['revision']], 403);
$first = $approve($draft);
$save($first, [$line($rent, '2026-01', 1)], 409, $error('budget_approved'));
$approve($first, 409, $error('budget_approved'));
$t->check('approved budgets are kept', $a, 'DELETE', $base . '/budgets/' . $first['id'] . '?expectedRevision=' . $first['revision'], null, 409, $error('budget_approved'));
$t->check('a planned category is not deleted', $a, 'DELETE', $base . '/categories/' . $travel, null, 409, $error('category_in_use'));
$second = $new(['copyFrom' => 'current', 'label' => 'Synthetic revision']);
$t->record('the next version starts as the approved one', $second['version'] === 2 && $second['lines'] === $first['lines'], 'copy', $second);
$second = $approve($save($second, [$line($rent, '2026-01', 120000)]));
$old = $t->check('read the first version', $a, 'GET', $base . '/budgets/' . $first['id'], null, 200);
$t->record('it is kept as it was approved', $old['status'] === 'replaced' && $old['lines'] === $first['lines']
    && $old['approvedAt'] === $first['approvedAt'], 'old', $old);
$list = $t->check('list', $b, 'GET', $base . '/budgets', null, 200)['budgets'];
$t->record('one approved version', array_column($list, 'status', 'version') === [2 => 'approved', 1 => 'replaced'], 'list', $list);

$next = $new(['firstMonth' => '2027-01', 'copyFrom' => 'previous_budget']);
$t->record('the budget of the year before moves one year', array_column($next['lines'], 'month') === ['2027-02', '2027-01', '2027-02', '2027-02']
    && array_sum(array_column($next['lines'], 'amountMinor')) === 370000, 'copy', $next);
$t->check('delete the draft', $a, 'DELETE', $base . '/budgets/' . $next['id'] . '?expectedRevision=1', null, 200);
$t->check('it is gone', $a, 'GET', $base . '/budgets/' . $next['id'], null, 404, $error('budget_not_found'));

// By dimension.
$places = $new(['dimensionId' => $dimension, 'label' => 'Synthetic places']);
$places = $save($places, [$line($rent, '2026-01', 30000, $north), $line($rent, '2026-01', 50000, $south)]);
$save($places, [$line($rent, '2026-01', 1)], 422, $error('budget_value_incompatible'));
$compare($places['id'], 'cash', 422, $error('budget_dimension_basis'));
$result = $compare($places['id']);
$t->record('each value has its own amounts', $cell($row($result, $rent, $north), 1) === [30000, 33333, -3333, 111, 'over']
    && $cell($row($result, $rent, $south), 1) === [50000, 46667, 3333, 93, 'warning'], 'values', $result['rows']);
$t->record('what has no value stays apart', $cell($row($result, $rent), 2) === [null, 100001, null, null, 'no_budget'], 'unallocated', $row($result, $rent));
$t->record('values and the rest are the report', [$result['totals']['income']['actualMinor'], $result['totals']['expense']['actualMinor']]
    === $report('accrual'), 'totals', $result['totals']);

// From the actual amounts of the year before; entries without a category cannot be planned.
$other = $t->check('create another workspace', $a, 'POST', '/spaces', ['name' => 'Synthetic budgets b' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$t->check('a budget of another workspace is not found', $a, 'GET', '/spaces/' . $other['id'] . '/budgets/' . $first['id'], null, 404, $error('budget_not_found'));
$t->check('nor compared', $a, 'GET', '/spaces/' . $other['id'] . '/budgets/' . $first['id'] . '/comparison', null, 404, $error('budget_not_found'));
$again = $new(['copyFrom' => 'previous_actual', 'label' => 'Synthetic history']);
$t->record('the amounts of the year before', $again['lines'] === [
    ['categoryId' => $sales, 'valueId' => null, 'month' => '2026-03', 'amountMinor' => 90000],
    ['categoryId' => $rent, 'valueId' => null, 'month' => '2026-01', 'amountMinor' => 70000],
    ['categoryId' => $travel, 'valueId' => null, 'month' => '2026-02', 'amountMinor' => 5000]], 'copy', $again);
$t->finish();
