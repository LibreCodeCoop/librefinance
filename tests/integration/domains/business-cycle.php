<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

/*
 * One year of a small company, from the capital to the closed year, calculated by hand before it ran.
 * Every report must tell the same story. Amounts in cents:
 *
 *   capital 1000000
 *   purchase P1 120000, paid 50000 + 70000
 *   sale S1 200001 + 10% tax (20000) - 5% withheld (10000) = 210001, received 100000 + 110001
 *   purchase P2 30003, not paid
 *   sale S2 50000, received 12345
 *   sale S3 5000, not received
 *   bank fee 777
 *
 *   revenue 255001 - expense (120000 + 30003 + 777) 150780 = result 104221
 *   bank 1000000 - 120000 + 210001 + 12345 - 777 = 1101569
 *   receivable 37655 + 5000 = 42655; withheld 10000; payable 30003; tax owed 20000
 *   assets 1154224 = liabilities 50003 + capital 1000000 + result 104221
 */
$t = new TestHarness();
$a = 'lfmaintestA';
$inv = 'librefinance_invoicing';
$rep = 'librefinance_reports';
$tag = bin2hex(random_bytes(6));
$base = '/spaces/' . $t->check('create workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic cycle ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$ids = array_map('intval', array_column($t->check('read accounts', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'id', 'code'));
[$bank, $income, $expense] = [$ids['1000'], $ids['4000'], $ids['5000']];
$account = static fn(string $code, string $class): int => (int)$t->check('create account ' . $code, $a, 'POST',
    $base . '/accounts', ['code' => $code, 'name' => 'Synthetic ' . $code, 'class' => $class], 201)['id'];
[$receivable, $withheld, $payable, $taxOwed, $capital, $retained] = [$account('1200', 'asset'), $account('1210', 'asset'),
    $account('2100', 'liability'), $account('2200', 'liability'), $account('3100', 'equity'), $account('3200', 'equity')];
$category = static fn(string $kind, int $accountId): int => (int)$t->check('create category ' . $kind, $a, 'POST', $base . '/categories',
    ['code' => $kind . $tag, 'name' => 'Synthetic ' . $kind, 'kind' => $kind, 'accountId' => $accountId], 201)['id'];
$categories = ['invoice' => $category('income', $income), 'bill' => $category('expense', $expense)];
$contact = (int)$t->check('create contact', $a, 'POST', $base . '/contacts', ['name' => 'Synthetic partner', 'kind' => 'both'], 201)['id'];
$rule = static fn(string $kind, int $bps): int => (int)$t->check('create ' . $kind, $a, 'POST', $base . '/tax-rules',
    ['code' => $kind . $tag, 'label' => 'Synthetic ' . $kind, 'inclusive' => false, 'kind' => $kind, 'rateBps' => $bps,
        'validFrom' => '2026-01-01', 'sourceRef' => 'Synthetic rule', 'country' => 'BR'], 201)['id'];
[$vat, $withholding] = [$rule('vat', 1000), $rule('withholding', 500)];
$t->check('recognize at the issue from January', $a, 'PUT', $base . '/accruals/settings', ['startOn' => '2026-01-01',
    'receivableAccountId' => $receivable, 'payableAccountId' => $payable, 'salesTaxAccountId' => $taxOwed,
    'withheldAssetAccountId' => $withheld, 'expectedVersion' => 0], 200);

$post = static fn(string $key, int $debit, int $credit, int $amount, string $on): array => $t->check('post ' . $key, $a, 'POST', $base . '/journals',
    ['debitId' => $debit, 'creditId' => $credit, 'amountMinor' => $amount, 'date' => $on, 'memo' => 'Synthetic ' . $key,
        'externalKey' => 'cycle:' . $tag . ':' . $key], 201);
$document = static function (string $number, string $kind, int $amount, string $issueOn, string $dueOn, array $taxes = [])
    use ($t, $a, $inv, $base, $contact, $categories): int {
    $id = (int)$t->checkModule('draft ' . $number, $a, $inv, 'POST', $base . '/invoices', ['number' => $number, 'kind' => $kind,
        'contactId' => $contact, 'issueOn' => $issueOn, 'dueOn' => $dueOn, 'country' => 'BR',
        'lines' => [['description' => 'Synthetic', 'quantity' => 1, 'unitPriceMinor' => $amount] + ($taxes === [] ? [] : ['taxRuleIds' => $taxes])]], 201)['id'];
    $t->checkModule('classify ' . $number, $a, $inv, 'PUT', $base . '/invoices/' . $id . '/category',
        ['categoryId' => $categories[$kind], 'expectedVersion' => 0], 200);
    $t->checkModule('issue ' . $number, $a, $inv, 'POST', $base . '/invoices/' . $id . '/issue', [], 200);
    return $id;
};
$pay = static fn(int $id, string $kind, int $amount, string $on): array => $t->checkModule('pay ' . $amount, $a, $inv, 'POST',
    $base . '/invoices/' . $id . '/cash-payments', ['bankAccountId' => $bank, 'counterAccountId' => $kind === 'bill' ? $expense : $income,
        'amountMinor' => $amount, 'paidOn' => $on, 'operationKey' => 'cycle:' . $tag . ':' . $id . ':' . $on], 201);

$post('capital', $bank, $capital, 1000000, '2026-01-02');
$p1 = $document('P1', 'bill', 120000, '2026-01-10', '2026-02-10');
$s1 = $document('S1', 'invoice', 200001, '2026-01-15', '2026-02-15', [$vat, $withholding]);
$pay($s1, 'invoice', 100000, '2026-02-05');
$pay($p1, 'bill', 50000, '2026-02-10');
$pay($s1, 'invoice', 110001, '2026-03-05');
$pay($p1, 'bill', 70000, '2026-03-10');
$document('P2', 'bill', 30003, '2026-06-01', '2026-07-01');
$s2 = $document('S2', 'invoice', 50000, '2026-11-01', '2026-12-01');
$received = $pay($s2, 'invoice', 12345, '2026-12-10');
$s3 = $document('S3', 'invoice', 5000, '2026-12-01', '2027-01-15');
$post('fee', $expense, $bank, 777, '2026-12-15');

$read = static fn(string $path): array => $t->check('read ' . strtok($path, '?'), $a, 'GET', $base . $path, null, 200);
$report = static fn(string $path): array => $t->checkModule('report ' . strtok($path, '?'), $a, $rep, 'GET', $base . $path, null, 200);
/** Every account with a balance on a date, debit positive, from the trial balance. */
$trial = static function (string $on) use ($report): array {
    $balances = array_filter(array_map('intval', array_column($report('/trial-balance?through=' . $on)['accounts'], 'balanceMinor', 'id')));
    ksort($balances);
    return $balances;
};
$same = static function (string $label, mixed $expected, mixed $actual) use ($t): void {
    if (is_array($expected) && !array_is_list($expected)) {
        ksort($expected);
    }
    $t->record($label, $expected === $actual, 'hand-calculated', ['expected' => $expected, 'actual' => $actual]);
};
$sheet = static function (string $on) use ($read): array {
    $v = $read('/balance-sheet?date=' . $on);
    return [$v['sections']['asset']['totalMinor'], $v['sections']['liability']['totalMinor'], $v['sections']['equity']['totalMinor'],
        $v['unclosedResultMinor'], $v['differenceMinor']];
};
$result = static function () use ($read): array {
    $v = $read('/income-statement?from=2026-01-01&to=2026-12-31');
    return [$v['sections']['revenue']['totalMinor'], $v['sections']['expense']['totalMinor'], $v['netResultMinor']];
};
$open = static function (string $on) use ($report): array {
    $v = $report('/migration-control-totals?cutoff=' . $on . 'T00:00:00Z');
    return [array_map('intval', array_column($v['scopes'][0]['controls'], 'minor', 'name')), $v['diagnostics']];
};
$aged = static fn(string $direction, string $on): string =>
    $report('/ageing-report?direction=' . $direction . '&asOf=' . $on)['currencies'][0]['outstandingMinor'] ?? '0';
$cash = static function (string $through) use ($report): array {
    $v = $report('/cash-flow?from=2026-01-01&through=' . $through);
    return [$v['openingMinor'], $v['netMinor'], $v['closingMinor']];
};

// In the middle: on 28 February each document is half paid.
$same('February, by account', [$bank => 1050000, $receivable => 110001, $withheld => 10000, $payable => -70000, $taxOwed => -20000,
    $capital => -1000000, $income => -200001, $expense => 120000], $trial('2026-02-28'));
$same('February, still open', [['receivable_outstanding' => 110001, 'payable_outstanding' => 70000], []], $open('2026-02-28'));

// At the end of the year, every report.
$december = [$bank => 1101569, $receivable => 42655, $withheld => 10000, $payable => -30003, $taxOwed => -20000, $capital => -1000000,
    $income => -255001, $expense => 150780];
$same('December, by account', $december, $trial('2026-12-31'));
$same('the accounts add up to zero', 0, array_sum($trial('2026-12-31')));
$same('balance sheet', [1154224, 50003, 1000000, 104221, 0], $sheet('2026-12-31'));
$same('income statement', [255001, 150780, 104221], $result());
$same('cash flow ends with the bank balance', [0, 1101569, 1101569], $cash('2026-12-31'));
$same('open documents are the control accounts', [['receivable_outstanding' => 42655, 'payable_outstanding' => 30003], []], $open('2026-12-31'));
$same('ageing agrees', ['42655', '30003'], [$aged('receivable', '2026-12-31'), $aged('payable', '2026-12-31')]);
$summary = $report('/financial-summary?report=income_expense&source=ledger&basis=accrual&from=2026-01-01&through=2026-12-31')['currencies'][0];
$same('the summary by category agrees', [255001, 150780], [(int)$summary['incomeMinor'], (int)$summary['expenseMinor']]);
$audit = static fn(): array => $report('/audit-inconsistencies')['findings'];
$same('the audit finds nothing', [], $audit());

// Close the year: the result becomes equity and the accounts of the result start again from zero.
$year = $t->check('create the year', $a, 'POST', $base . '/fiscal-years', ['key' => 'y2026', 'label' => '2026', 'startsOn' => '2026-01-01', 'endsOn' => '2026-12-31'], 201)['year'];
$yearPath = $base . '/fiscal-years/' . $year['id'];
$year = $t->check('add its period', $a, 'POST', $yearPath . '/periods', ['key' => 'y2026-all', 'label' => '2026', 'startsOn' => '2026-01-01', 'endsOn' => '2026-12-31',
    'expectedRevision' => $year['revision']], 201)['year'];
$t->check('prepare it', $a, 'POST', $yearPath . '/prepare', ['expectedRevision' => $year['revision']], 200);
$plan = ['remainderAccountId' => $retained, 'rules' => []];
$preview = $t->check('preview the closing', $a, 'POST', $yearPath . '/closing/preview', $plan, 200);
$same('the closing takes the result of the year', 104221, $preview['netResultMinor']);
$t->check('close the year', $a, 'POST', $yearPath . '/closing/confirm', $plan + ['previewHash' => $preview['previewHash'], 'confirmed' => true], 201);
$closed = [$income => null, $expense => null, $retained => -104221] + $december;
$closed = array_filter($closed, static fn(?int $v): bool => $v !== null);
$same('only the result moved to equity', $closed, $trial('2026-12-31'));
$same('the balance sheet did not move', [1154224, 50003, 1104221, 0, 0], $sheet('2026-12-31'));
$same('the income statement of the closed year stays', [255001, 150780, 104221], $result());

// Later corrections belong to the day they are made; the closed year is never rewritten.
$version = (int)$t->checkModule('read S3', $a, $inv, 'GET', $base . '/invoices/' . $s3, null, 200)['invoice']['version'];
$t->checkModule('cancel the unpaid sale', $a, $inv, 'POST', $base . '/invoices/' . $s3 . '/cancel', ['expectedVersion' => $version, 'reason' => 'Synthetic'], 200);
$t->checkModule('reverse a payment', $a, $inv, 'POST', $base . '/invoices/' . $s2 . '/allocations/' . $received['id'] . '/reverse',
    ['reason' => 'Synthetic', 'operationKey' => 'cycle:' . $tag . ':undo'], 200);
$same('the closed year is the same', $closed, $trial('2026-12-31'));
$same('and so is its balance sheet', [1154224, 50003, 1104221, 0, 0], $sheet('2026-12-31'));
// The day after covers the time zones in which today has already changed.
$now = (new \DateTimeImmutable('now +1 day'))->format('Y-m-d');
$same('today, by account', [$bank => 1089224, $receivable => 50000, $withheld => 10000, $payable => -30003, $taxOwed => -20000, $capital => -1000000,
    $retained => -104221, $income => 5000], $trial($now));
$same('today the balance sheet still balances', [1149224, 50003, 1104221, -5000, 0], $sheet($now));
$same('today the bank agrees', [0, 1089224, 1089224], $cash($now));
$same('today the open documents agree', [['receivable_outstanding' => 50000, 'payable_outstanding' => 30003], []], $open($now));
$same('today the ageing agrees', ['50000', '30003'], [$aged('receivable', $now), $aged('payable', $now)]);
$same('the audit still finds nothing', [], $audit());
$t->finish();
