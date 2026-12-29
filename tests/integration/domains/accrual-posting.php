<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Revenue and expense recognized when a document is issued; payments clear receivables and payables.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$inv = 'librefinance_invoicing';
$tag = bin2hex(random_bytes(6));
$space = $t->check('create synthetic workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic accrual ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . $space['id'];
$error = static fn(string $code): \Closure => static fn(array $v): bool => ($v['error'] ?? null) === $code;
$ids = array_column($t->check('read accounts', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'id', 'code');
[$bank, $income, $expense] = [(int)$ids['1000'], (int)$ids['4000'], (int)$ids['5000']];
$account = static fn(string $code, string $name, string $class): int => (int)$t->check('create account ' . $code, $a, 'POST',
    $base . '/accounts', ['code' => $code, 'name' => $name, 'class' => $class], 201)['id'];
$receivable = $account('1200', 'Synthetic receivables', 'asset');
$withheld = $account('1210', 'Synthetic withheld by customers', 'asset');
$payable = $account('2100', 'Synthetic payables', 'liability');
$taxDebt = $account('2200', 'Synthetic sales tax', 'liability');
$services = $account('4100', 'Synthetic services', 'revenue');
$category = static fn(string $code, string $kind, ?int $accountId): int => (int)$t->check('create category ' . $code, $a, 'POST',
    $base . '/categories', ['code' => $code . $tag, 'name' => 'Synthetic ' . $code, 'kind' => $kind, 'accountId' => $accountId], 201)['id'];
$sales = $category('sales', 'income', $income);
$other = $category('other', 'income', $services);
$costs = $category('costs', 'expense', $expense);
$loose = $category('loose', 'income', null);
$customer = (int)$t->check('create customer', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic customer', 'kind' => 'both'], 201)['id'];
$withholding = (int)$t->check('create withholding', $a, 'POST', $base . '/tax-rules', ['code' => 'WH' . $tag,
    'label' => 'Synthetic withholding', 'inclusive' => false, 'kind' => 'withholding', 'rateBps' => 500, 'validFrom' => '2026-01-01', 'sourceRef' => 'Synthetic rule', 'country' => 'BR'], 201)['id'];
$vat = (int)$t->check('create sales tax', $a, 'POST', $base . '/tax-rules', ['code' => 'VT' . $tag,
    'label' => 'Synthetic sales tax', 'inclusive' => false, 'kind' => 'vat', 'rateBps' => 1000, 'validFrom' => '2026-01-01', 'sourceRef' => 'Synthetic rule', 'country' => 'BR'], 201)['id'];

$document = static function (string $number, string $issueOn, int $minor, ?int $categoryId, string $kind = 'invoice', ?int $tax = null)
    use ($t, $a, $inv, $base, $customer, $tag): int {
    $id = (int)$t->checkModule('create ' . $number, $a, $inv, 'POST', $base . '/invoices', ['contactId' => $customer,
        'issueOn' => $issueOn, 'dueOn' => $issueOn, 'country' => 'BR', 'number' => $number . '-' . $tag, 'kind' => $kind,
        'lines' => [['description' => 'Synthetic line', 'quantity' => 1, 'unitPriceMinor' => $minor, 'taxRuleId' => $tax]]], 201)['id'];
    if ($categoryId !== null) {
        $t->checkModule('classify ' . $number, $a, $inv, 'PUT', $base . '/invoices/' . $id . '/category',
            ['categoryId' => $categoryId, 'expectedVersion' => 0], 200);
    }
    $t->checkModule('issue ' . $number, $a, $inv, 'POST', $base . '/invoices/' . $id . '/issue', [], 200);
    return $id;
};
$balances = static fn(): array => array_map('intval', array_column($t->check('read balances', $a, 'GET',
    $base . '/accounts', null, 200)['accounts'], 'balance_minor', 'id'));
$expect = static function (string $label, array $expected) use ($t, $balances): void {
    $now = array_intersect_key($balances(), $expected);
    ksort($now);
    ksort($expected);
    $t->record($label, $now === $expected, 'balances', ['expected' => $expected, 'actual' => $now]);
};
$show = static fn(int $id): array => $t->checkModule('read document', $a, $inv, 'GET', $base . '/invoices/' . $id, null, 200);
$pay = static fn(int $id, int $minor, string $on, string $key, ?int $counter = null): array => $t->checkModule('pay ' . $key, $a, $inv,
    'POST', $base . '/invoices/' . $id . '/cash-payments', ['bankAccountId' => $bank, 'counterAccountId' => $counter ?? $income,
        'amountMinor' => $minor, 'paidOn' => $on, 'operationKey' => 'accr:' . $tag . ':' . $key], 201);
$cash = static function (string $through) use ($t, $a, $base): array {
    $v = $t->checkModule('cash basis summary', $a, 'librefinance_reports', 'GET', $base
        . '/financial-summary?report=income_expense&source=ledger&basis=cash&from=2026-11-01&through=' . $through, null, 200);
    return [(int)($v['currencies'][0]['incomeMinor'] ?? 0), (int)($v['currencies'][0]['expenseMinor'] ?? 0)];
};

// Without settings nothing changes: revenue at the payment.
$settings = $t->check('no settings yet', $a, 'GET', $base . '/accruals/settings', null, 200,
    static fn(array $v): bool => $v['enabled'] === false && $v['version'] === 0 && $v['pending'] === 0);
$old = $document('old', '2026-11-10', 10000, $sales);
$expect('issuing alone posts nothing', [$income => 0, $receivable => 0]);

// Settings: only compatible accounts, only managers of accounts, one writer.
$values = ['startOn' => '2026-12-01', 'receivableAccountId' => $receivable, 'payableAccountId' => $payable, 'expectedVersion' => 0];
$t->check('another user cannot configure', $b, 'PUT', $base . '/accruals/settings', $values, 404);
$t->check('the receivable account is required', $a, 'PUT', $base . '/accruals/settings', ['receivableAccountId' => 0] + $values, 422);
$t->check('a bank account is refused', $a, 'PUT', $base . '/accruals/settings', ['receivableAccountId' => $bank] + $values, 422,
    $error('accrual_account_incompatible'));
$t->check('a liability is not a receivable', $a, 'PUT', $base . '/accruals/settings', ['receivableAccountId' => $payable] + $values, 422,
    $error('accrual_account_incompatible'));
$t->check('invalid date', $a, 'PUT', $base . '/accruals/settings', ['startOn' => '2026-13-01'] + $values, 422, $error('invalid_date'));
$t->check('configure', $a, 'PUT', $base . '/accruals/settings', $values, 200,
    static fn(array $v): bool => $v['enabled'] === true && $v['version'] === 1 && $v['pending'] === 0);
$t->check('a stale change is refused', $a, 'PUT', $base . '/accruals/settings', $values, 409, $error('concurrent_change'));
$t->check('a configured account cannot be deleted', $a, 'DELETE', $base . '/accounts/' . $receivable, null, 409, $error('account_in_use'));

// A document issued before the start keeps the cash basis.
$pay($old, 10000, '2026-12-02', 'old');
$expect('the older invoice is revenue at the payment', [$income => -10000, $receivable => 0, $bank => 10000]);

// Sale: recognized at the issue, cleared by the payments.
$sale = $document('sale', '2026-12-03', 10001, $sales);
$expect('the sale is recognized', [$income => -20001, $receivable => 10001, $bank => 10000]);
$t->record('the document shows its journal', is_int($show($sale)['accrual']['journalId'] ?? null)
    && $show($sale)['accrual']['reason'] === null, 'accrual', $show($sale)['accrual'] ?? []);
$t->record('cash basis has only what was received', $cash('2026-12-31') === [10000, 0], 'cash');
$first = $pay($sale, 3333, '2026-12-05', 'sale-1');
$expect('a partial payment clears the receivable', [$income => -20001, $receivable => 6668, $bank => 13333]);
$t->record('cash basis follows the partial payment', $cash('2026-12-31') === [13333, 0], 'cash');
$t->checkModule('payment retry is replayed', $a, $inv, 'POST', $base . '/invoices/' . $sale . '/cash-payments', ['bankAccountId' => $bank,
    'counterAccountId' => $income, 'amountMinor' => 3333, 'paidOn' => '2026-12-05', 'operationKey' => 'accr:' . $tag . ':sale-1'], 201,
    static fn(array $v): bool => $v['replayed'] === true);
$pay($sale, 6668, '2026-12-06', 'sale-2');
$expect('the payments together clear it', [$income => -20001, $receivable => 0, $bank => 20001]);
$t->record('cash basis equals the accrual once paid', $cash('2026-12-31') === [20001, 0], 'cash');
$report = $t->checkModule('cash basis rows', $a, 'librefinance_reports', 'GET', $base
    . '/financial-summary/detail?report=income_expense&source=ledger&basis=cash&from=2026-11-01&through=2026-12-31', null, 200);
$t->record('each payment is one row of the report', array_column($report['rows'], 'amountMinor') === ['10000', '3333', '6668'],
    'rows', $report['rows']);
$t->check('the start date is fixed once used', $a, 'PUT', $base . '/accruals/settings', ['startOn' => '2026-12-15', 'expectedVersion' => 1] + $values,
    409, $error('accrual_start_in_use'));
$t->check('and so are the settings', $a, 'DELETE', $base . '/accruals/settings', null, 409, $error('accrual_start_in_use'));

// The accrual journal is not undone by itself.
$t->check('the journal alone cannot be reversed', $a, 'POST', $base . '/journals/' . $show($sale)['accrual']['journalId'] . '/reverse', [], 409);

// Reversed payment: the receivable is open again, on both bases.
$reversal = $t->checkModule('reverse the first payment', $a, $inv, 'POST', $base . '/invoices/' . $sale . '/allocations/' . $first['id'] . '/reverse',
    ['reason' => 'Synthetic refund', 'operationKey' => 'accr:' . $tag . ':undo-1'], 200);
$expect('the reversal reopens the receivable', [$income => -20001, $receivable => 3333, $bank => 16668]);
$today = (new \DateTimeImmutable('now +1 day'))->format('Y-m-d');
$t->record('cash basis takes it back', $cash(max('2026-12-31', $today)) === [16668, 0], 'cash');

// Bill.
$bill = $document('bill', '2026-12-04', 5000, $costs, 'bill');
$expect('the bill is recognized', [$expense => 5000, $payable => -5000]);
$pay($bill, 5000, '2026-12-08', 'bill', $expense);
$expect('its payment clears the payable', [$expense => 5000, $payable => 0, $bank => 11668]);
$t->record('cash basis has the expense', $cash(max('2026-12-31', $today))[1] === 5000, 'cash');

// Taxes: refused until they have an account, then split.
$taxed = $document('withheld', '2026-12-09', 20000, $sales, 'invoice', $withholding);
$charged = $document('charged', '2026-12-09', 1000, $sales, 'invoice', $vat);
$pending = $t->check('documents waiting', $a, 'GET', $base . '/accruals/pending', null, 200);
$t->record('they wait for a tax account', array_column($pending['items'], 'reason', 'invoiceId')
    === [$taxed => 'accrual_tax_account_missing', $charged => 'accrual_tax_account_missing'], 'pending', $pending['items']);
$t->check('name the tax accounts', $a, 'PUT', $base . '/accruals/settings', ['expectedVersion' => 1, 'salesTaxAccountId' => $taxDebt,
    'withheldAssetAccountId' => $withheld] + $values, 200, static fn(array $v): bool => $v['pending'] === 2);
$t->check('another user cannot post', $b, 'POST', $base . '/accruals/post', [], 404);
$t->check('post what waits', $a, 'POST', $base . '/accruals/post', [], 200,
    static fn(array $v): bool => $v['posted'] === 2 && $v['failed'] === [] && $v['nextAfterId'] === null);
$expect('taxes are split', [$income => -41001, $receivable => 3333 + 19000 + 1100, $withheld => 1000, $taxDebt => -100]);
$pay($taxed, 19000, '2026-12-10', 'withheld');
$expect('a taxed document can be paid', [$receivable => 3333 + 1100, $bank => 30668]);
$t->record('cash basis has the revenue before the withholding', $cash(max('2026-12-31', $today))[0] === 36668, 'cash');

// Without a usable category the document is issued and waits.
$loose1 = $document('nocategory', '2026-12-11', 700, null);
$loose2 = $document('noaccount', '2026-12-11', 800, $loose);
$pending = $t->check('documents waiting for a category', $a, 'GET', $base . '/accruals/pending', null, 200);
$t->record('with the reason', array_column($pending['items'], 'reason', 'invoiceId')
    === [$loose1 => 'category_missing', $loose2 => 'category_account_unresolved'], 'pending', $pending['items']);
// Paid while it waits: revenue at the payment, moved to the receivable when the document is posted.
$pay($loose1, 700, '2026-12-12', 'early', $services);
$expect('paid before the accrual', [$services => -700]);
$t->checkModule('give it a category', $a, $inv, 'PUT', $base . '/invoices/' . $loose1 . '/category',
    ['categoryId' => $sales, 'expectedVersion' => $show($loose1)['invoice']['version']], 200);
$expect('recognized once', [$services => 0, $income => -41701, $receivable => 3333 + 1100]);
$t->record('and once on the cash basis', $cash(max('2026-12-31', $today))[0] === 37368, 'cash');

// Another category moves the revenue, in the ledger and on the cash basis.
$t->checkModule('change the category of a paid sale', $a, $inv, 'PUT', $base . '/invoices/' . $sale . '/category',
    ['categoryId' => $other, 'expectedVersion' => $show($sale)['invoice']['version']], 200);
$expect('the revenue moved', [$services => -10001, $income => -31700, $receivable => 3333 + 1100]);
$t->record('cash total unchanged', $cash(max('2026-12-31', $today))[0] === 37368, 'cash');

// Cancelled: the accrual is undone, with the category change included.
$void = $document('void', '2026-12-13', 900, $sales);
$t->checkModule('reclassify it', $a, $inv, 'PUT', $base . '/invoices/' . $void . '/category',
    ['categoryId' => $other, 'expectedVersion' => $show($void)['invoice']['version']], 200);
$expect('recognized in the new category', [$services => -10901, $receivable => 3333 + 1100 + 900]);
$t->checkModule('cancel it', $a, $inv, 'POST', $base . '/invoices/' . $void . '/cancel',
    ['expectedVersion' => $show($void)['invoice']['version'], 'reason' => 'Synthetic cancellation'], 200);
$expect('undone', [$services => -10001, $income => -31700, $receivable => 3333 + 1100]);

// Linked and unlinked movements: the transfer comes and goes with the link, the movement stays as it was recorded.
$cashBefore = $cash(max('2026-12-31', $today));
$linkA = $document('link-a', '2026-12-14', 1500, $sales);
$linkB = $document('link-b', '2026-12-14', 1500, $sales);
$received = (int)$t->check('record a receipt', $a, 'POST', $base . '/journals', ['debitId' => $bank, 'creditId' => $services,
    'amountMinor' => 1500, 'date' => '2026-12-15', 'memo' => 'Synthetic receipt', 'externalKey' => 'accr:' . $tag . ':received'], 201)['id'];
$ref = $balances();
$delta = static fn(array $changes): array => array_map(static fn(int $id): int => $ref[$id] + ($changes[$id] ?? 0),
    array_combine([$receivable, $services, $income, $bank], [$receivable, $services, $income, $bank]));
$link = static fn(int $id, string $key): int => (int)$t->checkModule('link ' . $key, $a, $inv, 'POST', $base . '/invoices/' . $id . '/allocations',
    ['bankAccountId' => $bank, 'journalId' => $received, 'amountMinor' => 1500, 'operationKey' => 'accr:' . $tag . ':' . $key], 201)['id'];
$unlink = static fn(int $id, int $allocation, string $key, int $status = 200): array => $t->checkModule('unlink ' . $key, $a, $inv, 'POST',
    $base . '/invoices/' . $id . '/allocations/' . $allocation . '/unlink', ['operationKey' => 'accr:' . $tag . ':' . $key], $status);
$alloc = $link($linkA, 'link-1');
$expect('the linked receipt clears the receivable', $delta([$receivable => -1500, $services => 1500]));
$t->check('grant operator access', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->checkModule('an operator cannot undo what was posted by accrual', $b, $inv, 'POST', $base . '/invoices/' . $linkA . '/allocations/' . $alloc . '/unlink',
    ['operationKey' => 'accr:' . $tag . ':unlink-1'], 403);
$t->check('revoke operator access', $a, 'DELETE', $base . '/members/' . $b, null, 200);
$expect('and nothing changed', $delta([$receivable => -1500, $services => 1500]));
$unlink($linkA, $alloc, 'unlink-1');
$expect('unlinked, it is revenue again', $delta([]));
$alloc = $link($linkA, 'link-2');
$expect('linked again to the same document', $delta([$receivable => -1500, $services => 1500]));
$unlink($linkA, $alloc, 'unlink-2');
$expect('and unlinked again', $delta([]));
$link($linkB, 'link-3');
$expect('it clears the right document', $delta([$receivable => -1500, $services => 1500]));
$t->record('the cash basis counts the receipt once', $cash(max('2026-12-31', $today))[0] === $cashBefore[0] + 1500, 'cash',
    [$cashBefore, $cash(max('2026-12-31', $today))]);
$direct = $document('direct', '2026-12-16', 600, $sales);
$paid = $pay($direct, 600, '2026-12-17', 'direct');
$unlink($direct, (int)$paid['id'], 'unlink-direct', 409);
$t->record('a payment posted straight to the receivable is refused and stays', $show($direct)['invoice']['status'] === 'paid', 'paid');

// Closed period: issued, waiting, and posted after reopening.
$year = $t->check('define a year', $a, 'POST', $base . '/fiscal-years', ['key' => 'fy-accr', 'label' => 'Synthetic',
    'startsOn' => '2027-01-01', 'endsOn' => '2027-01-31'], 201)['year'];
$year = $t->check('define its period', $a, 'POST', $base . '/fiscal-years/' . $year['id'] . '/periods', ['key' => 'fy-accr-p',
    'label' => 'Synthetic', 'startsOn' => '2027-01-01', 'endsOn' => '2027-01-31', 'expectedRevision' => $year['revision']], 201)['year'];
$year = $t->check('prepare it', $a, 'POST', $base . '/fiscal-years/' . $year['id'] . '/prepare', ['expectedRevision' => $year['revision']], 200)['year'];
$t->check('close it', $a, 'POST', $base . '/fiscal-periods/' . $year['periods'][0]['id'] . '/close',
    ['expectedRevision' => $year['periods'][0]['revision'], 'reason' => 'Synthetic close'], 200);
$closed = $document('closed', '2027-01-15', 1300, $sales);
$t->record('it waits for the period', ($show($closed)['accrual']['reason'] ?? null) === 'fiscal_period_closed'
    && $show($closed)['accrual']['journalId'] === null, 'reason', $show($closed)['accrual'] ?? []);
$expect('nothing in the closed period', [$receivable => 3333 + 1100 + 1500]);

// The consistency report accepts all of it: payments, reversals, transfers and a cancelled document.
$audit = $t->check('consistency report', $a, 'GET', $base . '/audit-inconsistencies', null, 200);
$t->record('no finding about these documents', $audit['findings'] === [], 'no findings', $audit['findings']);
$t->finish();
