<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Projects: divided documents, allocated entries, unknown costs, and totals equal to the income and expense summary.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(5));
$error = static fn(string $code): \Closure => static fn(array $v): bool => ($v['error'] ?? null) === $code;
$space = static fn(string $name): string => '/spaces/' . $t->check('create workspace ' . $name, $a, 'POST', '/spaces',
    ['name' => 'Synthetic projects ' . $name . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = $space('a');
$ids = array_map('intval', array_column($t->check('read accounts', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'id', 'code'));
[$bank, $income, $expense] = [$ids['1000'], $ids['4000'], $ids['5000']];
$account = static fn(string $code, string $class): int => (int)$t->check('create account ' . $code, $a, 'POST', $base . '/accounts',
    ['code' => $code, 'name' => 'Synthetic ' . $code, 'class' => $class], 201)['id'];
$category = static fn(string $code, string $kind, int $accountId): int => (int)$t->check('create category ' . $code, $a, 'POST',
    $base . '/categories', ['code' => $code . $tag, 'name' => 'Synthetic ' . $code, 'kind' => $kind, 'accountId' => $accountId], 201)['id'];
$sales = $category('sales', 'income', $income);
$costs = $category('costs', 'expense', $expense);
$contact = (int)$t->check('create contact', $a, 'POST', $base . '/contacts', ['name' => 'Synthetic contact', 'kind' => 'both'], 201)['id'];
$dimension = static fn(string $code): int => (int)$t->check('create dimension ' . $code, $a, 'POST', $base . '/dimensions',
    ['code' => $code, 'label' => 'Synthetic ' . $code], 201)['id'];
$project = $dimension('project');
$region = $dimension('region');
$value = static fn(int $definition, string $code, ?int $parent = null, ?string $from = null): int => (int)$t->check('create value ' . $code, $a, 'POST',
    $base . '/dimensions/' . $definition . '/values', ['code' => $code, 'label' => 'Synthetic ' . $code, 'parentId' => $parent, 'effectiveFrom' => $from], 201)['id'];
$one = $value($project, 'one');
$two = $value($project, 'two');
$three = $value($project, 'three');
$inside = $value($project, 'inside', $one);
$future = $value($project, 'future', null, '2027-06-01');
$north = $value($region, 'north');
$t->check('recognize at the issue', $a, 'PUT', $base . '/accruals/settings', ['startOn' => '2026-12-01',
    'receivableAccountId' => $account('1200', 'asset'), 'payableAccountId' => $account('2100', 'liability'), 'expectedVersion' => 0], 200);
$draft = static function (string $number, string $kind, int $amount) use ($t, $a, $base, $contact, $tag, $sales, $costs): int {
    $id = (int)$t->check('create ' . $number, $a, 'POST', $base . '/invoices', ['contactId' => $contact, 'issueOn' => '2026-12-02',
        'dueOn' => '2026-12-02', 'country' => 'BR', 'number' => $number . '-' . $tag, 'kind' => $kind,
        'lines' => [['description' => 'Synthetic line', 'quantity' => 1, 'unitPriceMinor' => $amount]]], 201)['id'];
    $t->check('classify ' . $number, $a, 'PUT', $base . '/invoices/' . $id . '/category',
        ['categoryId' => $kind === 'bill' ? $costs : $sales, 'expectedVersion' => 0], 200);
    return $id;
};
$issue = static fn(int $id): array => $t->check('issue', $a, 'POST', $base . '/invoices/' . $id . '/issue', [], 200);
$read = static fn(int $id): array => $t->check('read the division', $a, 'GET', $base . '/invoices/' . $id . '/split', null, 200);
$split = static fn(int $id, array $parts, int $status = 200, ?\Closure $test = null, ?int $definition = null, ?int $version = null): array => $t->check(
    'divide ' . json_encode($parts), $a, 'PUT', $base . '/invoices/' . $id . '/split', ['definitionId' => $definition ?? $project,
        'expectedVersion' => $version ?? $read($id)['version'],
        'parts' => array_map(static fn(int $v): array => ['valueId' => $v, 'amountMinor' => $parts[$v]], array_keys($parts))], $status, $test);

$sale = $draft('sale', 'invoice', 10000);
$split($sale, [$one => 10000], 409, $error('invoice_not_issued'));
$issue($sale);
$t->check('another user cannot read it', $b, 'GET', $base . '/invoices/' . $sale . '/split', null, 404);
$t->check('nor divide it', $b, 'PUT', $base . '/invoices/' . $sale . '/split', ['definitionId' => $project, 'expectedVersion' => 2, 'parts' => []], 404);
$t->check('nor see the margins', $b, 'GET', $base . '/dimensions/' . $project . '/margins?from=2026-12-01&through=2027-12-31', null, 404);
$t->check('grant viewer access', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('a viewer cannot divide', $b, 'PUT', $base . '/invoices/' . $sale . '/split', ['definitionId' => $project, 'expectedVersion' => 2, 'parts' => []], 403);
$split($sale, [$one => 3333, $two => 6666], 422, $error('document_split_unbalanced'));
$split($sale, [$one => 0, $two => 10000], 422, $error('document_split_invalid'));
$split($sale, [$one => 5000, $inside => 5000], 422, $error('document_split_invalid'));
$split($sale, [$future => 10000], 409, $error('dimension_value_not_effective'));
$split($sale, [$north => 10000], 404, $error('dimension_value_not_found'));
$split($sale, [999999999 => 10000], 404);
$version = $read($sale)['version'];
$split($sale, [$one => 10000]);
$split($sale, [$two => 10000], 409, $error('invoice_concurrent_change'), null, $version);
$saved = $split($sale, [$one => 3333, $two => 6667]);
$t->record('the parts add up', array_sum(array_column($saved['parts'], 'amountMinor')) === 10000 && count($saved['parts']) === 2, 'parts', $saved);
$saved = $split($sale, [$north => 10000], 200, null, $region);
$t->record('each dimension has its own division', count($saved['parts']) === 3, 'parts', $saved);
$other = $space('b');
$t->check('a document of another workspace is not found', $a, 'GET', $other . '/invoices/' . $sale . '/split', null, 404, $error('invoice_not_found'));
$t->check('nor its dimension', $a, 'GET', $other . '/dimensions/' . $project . '/margins?from=2026-12-01&through=2027-12-31', null, 404,
    $error('dimension_definition_not_found'));

$bill = $draft('bill', 'bill', 5001);
$issue($bill);
$split($bill, [$one => 2500, $two => 2501]);
$issue($draft('loose', 'invoice', 700));
$only = $draft('only', 'invoice', 900);
$issue($only);
$split($only, [$three => 900]);
$entry = static function (int $amount, array $allocations = []) use ($t, $a, $base, $expense, $bank, $costs, $tag): void {
    static $n = 0;
    $t->check('post cost ' . ++$n, $a, 'POST', $base . '/journals', ['debitId' => $expense, 'creditId' => $bank, 'amountMinor' => $amount,
        'date' => '2026-12-04', 'memo' => 'Synthetic', 'externalKey' => 'project-cost:' . $tag . ':' . $n, 'categoryId' => $costs, 'allocations' => $allocations], 201);
};
$entry(301, [['legIndex' => 0, 'definitionId' => $project, 'valueId' => $one, 'amountMinor' => 301]]);
$entry(77);
$pay = static fn(int $id, int $minor, string $on): array => $t->check('receive', $a, 'POST', $base . '/invoices/' . $id . '/cash-payments',
    ['bankAccountId' => $bank, 'counterAccountId' => $income, 'amountMinor' => $minor, 'paidOn' => $on, 'operationKey' => 'project-pay:' . $tag . ':' . $id . ':' . $on], 201);
$pay($sale, 5000, '2026-12-05');
$pay($sale, 5000, '2027-01-05');

$margins = static fn(string $from, string $through): array => $t->check('margins', $a, 'GET',
    $base . '/dimensions/' . $project . '/margins?from=' . $from . '&through=' . $through, null, 200);
$of = static function (array $data, int $id): array {
    $row = array_column($data['values'], null, 'valueId')[$id] ?? [];
    return [$row['invoicedMinor'] ?? null, $row['receivedMinor'] ?? null, $row['revenueMinor'] ?? null, $row['expenseMinor'] ?? null, $row['marginMinor'] ?? null];
};
$consistent = static function (string $label, string $from, string $through) use ($t, $a, $base, $margins): array {
    $data = $margins($from, $through);
    $report = $t->check('income and expense summary', $a, 'GET', $base . '/financial-summary?report=income_expense&source=ledger&basis=accrual&from='
        . $from . '&through=' . $through, null, 200)['currencies'][0] ?? ['incomeMinor' => 0, 'expenseMinor' => 0];
    $t->record($label . ': the total is the report', [$data['total']['revenueMinor'], (int)$data['total']['expenseMinor']]
        === [(int)$report['incomeMinor'], (int)$report['expenseMinor']], 'total', [$data['total'], $report]);
    foreach (['invoicedMinor', 'receivedMinor', 'revenueMinor', 'expenseMinor'] as $column) {
        $t->record($label . ': values and the rest add up, ' . $column, array_sum(array_column($data['values'], $column))
            + (int)$data['unassigned'][$column] === (int)$data['total'][$column], 'sum', $data);
    }
    return $data;
};
$all = $consistent('whole period', '2026-12-01', '2027-12-31');
$t->record('project one', $of($all, $one) === [3333, 3333, 3333, 2801, 532], 'one', $all);
$t->record('project two', $of($all, $two) === [6667, 6667, 6667, 2501, 4166], 'two', $all);
$t->record('no cost is unknown, not zero', $of($all, $three) === [900, 0, 900, null, null], 'three', $all);
$t->record('the rest is unassigned', $all['unassigned'] === ['invoicedMinor' => 700, 'receivedMinor' => 0, 'revenueMinor' => 700,
    'expenseMinor' => 77, 'marginMinor' => 623], 'unassigned', $all['unassigned']);
$december = $consistent('december', '2026-12-01', '2026-12-31');
$january = $consistent('january', '2027-01-01', '2027-12-31');
$t->record('the receipts of two periods add up to the division', $of($december, $one)[1] + $of($january, $one)[1] === 3333
    && $of($december, $two)[1] + $of($january, $two)[1] === 6667, 'received', [$december, $january]);
$t->check('a viewer reads the margins', $b, 'GET', $base . '/dimensions/' . $project . '/margins?from=2026-12-01&through=2027-12-31', null, 200);
$t->check('an invalid period', $a, 'GET', $base . '/dimensions/' . $project . '/margins?from=2026-12-31&through=2026-12-01', null, 422);

// A cancelled sale leaves the project as it entered it.
$t->check('cancel the sale without cost', $a, 'POST', $base . '/invoices/' . $only . '/cancel', ['expectedVersion' => $read($only)['version'], 'reason' => 'Synthetic'], 200);
$after = $consistent('after cancelling', '2026-12-01', '2027-12-31');
$t->record('nothing remains of it', in_array($of($after, $three), [[0, 0, 0, null, null], [null, null, null, null, null]], true), 'three', $after);
$split($sale, []);
$after = $consistent('without the division', '2026-12-01', '2027-12-31');
$t->record('it is unassigned again', $of($after, $two) === [0, 0, 0, 2501, -2501], 'two', $after);
$t->finish();
