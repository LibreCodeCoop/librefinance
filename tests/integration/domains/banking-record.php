<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Before any output: a line's counterparty is only written by a bank provider, so the test sets it.
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Recording the money of a statement line and reconciling it in one step.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_banking';
$tag = bin2hex(random_bytes(6));
$date = '2026-11-20';
$space = $t->check('create synthetic workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic statement record ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . $space['id'];
$ids = array_column($t->check('read accounts', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'id', 'code');
$bank = (int)$ids['1000'];
$income = (int)$ids['4000'];
$expense = (int)$ids['5000'];
$other = (int)$t->check('create another bank account', $a, 'POST', $base . '/accounts',
    ['code' => '1100', 'name' => 'Synthetic other bank', 'class' => 'asset', 'isBank' => true], 201)['id'];
$category = $t->check('create expense category', $a, 'POST', $base . '/categories',
    ['code' => 'REC' . $tag, 'name' => 'Synthetic fees', 'kind' => 'expense', 'accountId' => $expense], 201);
$csv = "id,date,amount,description\n";
foreach (['fee' => '-11.76', 'sale' => '30.00', 'move' => '-50.00', 'bill' => '-40.00', 'part' => '-10.00',
    'over' => '-99.00', 'capital' => '15.00', 'closed' => '-7.00'] as $id => $amount) {
    $on = $id === 'closed' ? '2026-10-10' : $date;
    $csv .= "$id-$tag,$on,$amount,Synthetic $id line\n";
}
$t->checkModule('import statement', $a, $app, 'POST', $base . '/imports', ['bankAccountId' => $bank, 'csv' => $csv], 201);
$lines = static fn(): array => array_column($t->checkModule('read statement', $a, $app, 'GET',
    $base . '/transactions', null, 200)['transactions'], null, 'external_id');
$statement = $lines();
$route = static function (string $id, string $action = 'record') use (&$statement, $base, $tag): string {
    return $base . '/transactions/' . $statement[$id . '-' . $tag]['id'] . '/' . $action;
};
$key = static fn(string $id): string => 'stmt:' . $tag . ':' . $id;
$journals = static fn(): array => $t->check('read journals', $a, 'GET', $base . '/journals', null, 200)['journals'];
$pending = static fn(string $id): bool => $lines()[$id . '-' . $tag]['status'] === 'pending';
$error = static fn(string $code): \Closure => static fn(array $v): bool => ($v['error'] ?? null) === $code;

// Refusals store nothing.
$t->checkModule('another user cannot record', $b, $app, 'POST', $route('fee'),
    ['kind' => 'entry', 'operationKey' => $key('fee-b'), 'categoryId' => $category['id']], 404);
$t->checkModule('unknown kind refused', $a, $app, 'POST', $route('fee'),
    ['kind' => 'refund', 'operationKey' => $key('fee')], 422, $error('invalid_record_kind'));
$t->checkModule('short key refused', $a, $app, 'POST', $route('fee'),
    ['kind' => 'entry', 'operationKey' => 'short', 'categoryId' => $category['id']], 422, $error('invalid_idempotency_key'));
$t->checkModule('an entry needs a classification', $a, $app, 'POST', $route('fee'),
    ['kind' => 'entry', 'operationKey' => $key('fee')], 422, $error('invalid_payment_counterpart'));
$t->checkModule('money out is not income', $a, $app, 'POST', $route('fee'),
    ['kind' => 'entry', 'operationKey' => $key('fee'), 'counterAccountId' => $income], 422, $error('invalid_payment_counterpart'));
$t->checkModule('another bank account is a transfer, not an entry', $a, $app, 'POST', $route('fee'),
    ['kind' => 'entry', 'operationKey' => $key('fee'), 'counterAccountId' => $other], 422, $error('invalid_payment_counterpart'));
$t->checkModule('an expense category does not classify money in', $a, $app, 'POST', $route('sale'),
    ['kind' => 'entry', 'operationKey' => $key('sale'), 'categoryId' => $category['id']], 422, $error('invalid_payment_counterpart'));
$t->record('refusals post nothing', $journals() === [] && $pending('fee') && $pending('sale'), 'ledger still empty');

// Entry by category: account, date and amount come from the statement.
$fee = $t->checkModule('record an expense by category', $a, $app, 'POST', $route('fee'),
    ['kind' => 'entry', 'operationKey' => $key('fee'), 'categoryId' => $category['id'], 'description' => 'Synthetic fee'], 201,
    static fn(array $v): bool => $v['status'] === 'matched' && $v['replayed'] === false);
$rows = array_column($journals(), null, 'id');
$legs = array_column($rows[$fee['journalId']]['postings'], 'amountMinor', 'accountId');
$t->record('entry has the statement data', $rows[$fee['journalId']]['effective_on'] === $date
    && $rows[$fee['journalId']]['memo'] === 'Synthetic fee'
    && (int)$rows[$fee['journalId']]['category_id'] === $category['id']
    && (int)$legs[$bank] === -1176 && (int)$legs[$expense] === 1176, 'date, category and legs', $rows[$fee['journalId']]);
$t->record('line reconciled with that entry', (int)$lines()['fee-' . $tag]['matched_journal_id'] === $fee['journalId'], 'matched');
$db = \OC::$server->get(\OCP\IDBConnection::class);
$name = $db->getQueryBuilder();
$name->update('lfb_transactions')->set('counterparty', $name->createNamedParameter('Synthetic Payee ' . $tag))
    ->where($name->expr()->eq('id', $name->createNamedParameter((int)$statement['fee-' . $tag]['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->executeStatement();
foreach (['', '&accountId=' . $bank . '&amountMin=1176&amountMax=1176&direction=out&categoryId=' . $category['id']] as $filters) {
    $t->check('a posted movement is found by the counterparty of its bank line' . $filters, $a, 'GET',
        $base . '/activity?search=' . rawurlencode('synthetic payee ' . $tag) . $filters, null, 200,
        static fn(array $v): bool => count($v['items'] ?? []) === 1 && $v['items'][0]['source'] === 'journal'
            && $v['items'][0]['sourceId'] === $fee['journalId'] && $v['items'][0]['description'] === 'Synthetic fee'
            && $v['items'][0]['counterparty'] === 'Synthetic Payee ' . $tag);
}
$t->checkModule('the bank statement is searched by counterparty too', $a, $app, 'GET',
    $base . '/transactions?search=' . rawurlencode('synthetic payee ' . $tag), null, 200,
    static fn(array $v): bool => count($v['transactions'] ?? []) === 1
        && $v['transactions'][0]['counterparty'] === 'Synthetic Payee ' . $tag);
$t->checkModule('an exact retry returns the recorded entry', $a, $app, 'POST', $route('fee'),
    ['kind' => 'entry', 'operationKey' => $key('fee'), 'categoryId' => $category['id'], 'description' => 'Synthetic fee'], 201,
    static fn(array $v): bool => $v['replayed'] === true && $v['journalId'] === $fee['journalId']);
$t->checkModule('a second recording of the line is refused', $a, $app, 'POST', $route('fee'),
    ['kind' => 'entry', 'operationKey' => $key('fee-again'), 'categoryId' => $category['id']], 409, $error('bank_transaction_matched'));
$t->record('still one entry', count($journals()) === 1, 'no duplicate');
$sale = $t->checkModule('record income by account, keeping the statement description', $a, $app, 'POST', $route('sale'),
    ['kind' => 'entry', 'operationKey' => $key('sale'), 'counterAccountId' => $income], 201);
$rows = array_column($journals(), null, 'id');
$t->record('statement description kept', $rows[$sale['journalId']]['memo'] === 'Synthetic sale line', 'memo');

// Money that is neither revenue nor expense: only its category may name the balance sheet account.
$equity = (int)$t->check('create capital account', $a, 'POST', $base . '/accounts',
    ['code' => '3100', 'name' => 'Synthetic member capital', 'class' => 'equity'], 201)['id'];
$capital = $t->check('create capital category', $a, 'POST', $base . '/categories',
    ['code' => 'CAP' . $tag, 'name' => 'Synthetic capital', 'kind' => 'income', 'accountId' => $equity], 201);
$t->checkModule('a balance sheet account alone is not a classification', $a, $app, 'POST', $route('capital'),
    ['kind' => 'entry', 'operationKey' => $key('capital'), 'counterAccountId' => $equity], 422, $error('invalid_payment_counterpart'));
$t->checkModule('a capital category does not classify money out', $a, $app, 'POST', $route('part'),
    ['kind' => 'entry', 'operationKey' => $key('part-capital'), 'categoryId' => $capital['id']], 422, $error('invalid_payment_counterpart'));
$paidIn = $t->checkModule('record member capital by category', $a, $app, 'POST', $route('capital'),
    ['kind' => 'entry', 'operationKey' => $key('capital'), 'categoryId' => $capital['id']], 201);
$rows = array_column($journals(), null, 'id');
$legs = array_column($rows[$paidIn['journalId']]['postings'], 'amountMinor', 'accountId');
$t->record('capital goes to equity', (int)$legs[$bank] === 1500 && (int)$legs[$equity] === -1500, 'legs', $legs);

// Transfer between own accounts, once for both statements.
$t->checkModule('a transfer needs another bank account', $a, $app, 'POST', $route('move'),
    ['kind' => 'transfer', 'operationKey' => $key('move'), 'counterAccountId' => $expense], 404);
$move = $t->checkModule('record a transfer', $a, $app, 'POST', $route('move'),
    ['kind' => 'transfer', 'operationKey' => $key('move'), 'counterAccountId' => $other], 201);
$rows = array_column($journals(), null, 'id');
$legs = array_column($rows[$move['journalId']]['postings'], 'amountMinor', 'accountId');
$t->record('transfer moves money between the accounts', (int)$legs[$bank] === -5000 && (int)$legs[$other] === 5000, 'legs', $legs);
$t->record('no other statement yet', $move['otherSideId'] === null, 'null');
$importOther = static function (string $rows) use ($t, $a, $app, $base, $other, $lines, &$statement): void {
    $t->checkModule('import the other statement', $a, $app, 'POST', $base . '/imports',
        ['bankAccountId' => $other, 'csv' => "id,date,amount,description\n" . $rows], 201);
    $statement = $lines();
};
$importOther("back-$tag,2026-11-21,50.00,Synthetic other side\n");
$t->checkModule('the other statement does not post the transfer again', $a, $app, 'POST', $route('back'),
    ['kind' => 'transfer', 'operationKey' => $key('back'), 'counterAccountId' => $bank], 409, $error('transfer_already_recorded'));
$count = count($journals());
$t->checkModule('nor counts it as income without a confirmation', $a, $app, 'POST', $route('back'),
    ['kind' => 'entry', 'operationKey' => $key('back'), 'counterAccountId' => $income], 409, $error('transfer_already_recorded'));
$t->record('the refused income is undone', count($journals()) === $count && $pending('back'), 'rolled back');
$t->checkModule('other money of the same amount is recorded once confirmed', $a, $app, 'POST', $route('back'),
    ['kind' => 'entry', 'operationKey' => $key('back'), 'counterAccountId' => $income, 'separateMoney' => true], 201);

// The two statements of one transfer are reconciled with its single entry.
$matched = static fn(string $id): ?int => $lines()[$id . '-' . $tag]['matched_journal_id'];
$candidates = static fn(string $id): array => $t->checkModule('candidates of ' . $id, $a, $app, 'GET',
    $route($id, 'reconciliation-candidates'), null, 200);
$importOther("late-$tag,2026-11-22,50.00,Synthetic late other side\n");
$t->record('the transfer is the candidate of a line that arrives later',
    array_column($candidates('late')['candidates'], 'journalId') === [$move['journalId']], 'one candidate');
$t->checkModule('the late line is reconciled with the same transfer', $a, $app, 'POST', $route('late', 'match'),
    ['journalId' => $move['journalId']], 200, static fn(array $v): bool => $v['status'] === 'matched' && $v['otherSideId'] === null);
$t->record('both lines point to one entry', $matched('late') === $move['journalId']
    && $matched('move') === $move['journalId'], 'same journal');
$importOther("extra-$tag,2026-11-22,50.00,Synthetic extra line\n");
$t->checkModule('a second line of the same account is refused', $a, $app, 'POST', $route('extra', 'match'),
    ['journalId' => $move['journalId']], 409, $error('journal_already_claimed'));
$report = $t->check('audit report', $a, 'GET', $base . '/audit-inconsistencies', null, 200);
$t->record('the audit report accepts both claims', !str_contains(json_encode($report, JSON_THROW_ON_ERROR), 'bank_line_claim_missing'), 'no finding');
$release = static fn(string $id): array => $t->checkModule('release ' . $id, $a, $app, 'POST', $route($id, 'release-match'),
    ['reason' => 'Synthetic release', 'expectedJournalId' => $move['journalId']], 200);
$release('move');
$t->record('releasing one side keeps the other', $pending('move') && $matched('late') === $move['journalId'], 'one side pending');
$t->check('an entry reconciled on one side is not reversed', $a, 'POST', $base . '/journals/' . $move['journalId'] . '/reverse', null, 409, $error('journal_claimed'));
$t->checkModule('the released side is reconciled again', $a, $app, 'POST', $route('move', 'match'),
    ['journalId' => $move['journalId']], 200);
$release('late');
$release('move');
// "extra" also fits, so with two possibilities the other statement stays for the user.
$t->checkModule('two possible lines leave the choice to the user', $a, $app, 'POST', $route('move', 'match'),
    ['journalId' => $move['journalId']], 200, static fn(array $v): bool => $v['otherSideId'] === null);
$t->record('none of them is reconciled', $pending('late') && $pending('extra'), 'both pending');

// One possibility: both lines at once, by recording and by matching.
$importOther("pair-$tag,2026-11-23,61.00,Synthetic pair\nfar-$tag,2026-11-26,62.00,Synthetic far\ntwin-$tag,2026-11-20,63.00,Synthetic twin\n");
$t->checkModule('import the first statement', $a, $app, 'POST', $base . '/imports', ['bankAccountId' => $bank,
    'csv' => "id,date,amount,description\npair-out-$tag,$date,-61.00,Synthetic\nfar-out-$tag,$date,-62.00,Synthetic\ntwin-out-$tag,$date,-63.00,Synthetic\n"], 201);
$statement = $lines();
$transfer = static fn(string $id): array => ['kind' => 'transfer', 'operationKey' => $key($id), 'counterAccountId' => $other];
$pair = $t->checkModule('recording a transfer reconciles both lines', $a, $app, 'POST', $route('pair-out'), $transfer('pair-out'), 201,
    static fn(array $v): bool => $v['otherSideId'] === (int)$statement['pair-' . $tag]['id']);
$t->record('the other line has the same entry', $matched('pair') === $pair['journalId'], 'same journal');
$t->checkModule('a line six days away is not touched', $a, $app, 'POST', $route('far-out'), $transfer('far-out'), 201,
    static fn(array $v): bool => $v['otherSideId'] === null);
$t->record('the distant line stays pending', $pending('far'), 'pending');
$manual = (int)$t->check('income that also fits the other line', $a, 'POST', $base . '/journals',
    ['debitId' => $other, 'creditId' => $income, 'amountMinor' => 6300, 'date' => $date,
        'memo' => 'Synthetic income', 'externalKey' => 'twin-' . $tag . '-journal'], 201)['id'];
$twin = $t->checkModule('another entry fits the line, so it is left alone', $a, $app, 'POST', $route('twin-out'), $transfer('twin-out'), 201,
    static fn(array $v): bool => $v['otherSideId'] === null);
$t->checkModule('the user decides', $a, $app, 'POST', $route('twin', 'match'), ['journalId' => $manual], 200);
$t->checkModule('undo the first line', $a, $app, 'POST', $route('twin-out', 'release-match'),
    ['reason' => 'Synthetic release', 'expectedJournalId' => $twin['journalId']], 200);
$t->checkModule('undo the other line', $a, $app, 'POST', $route('twin', 'release-match'),
    ['reason' => 'Synthetic release', 'expectedJournalId' => $manual], 200);
$t->check('remove the competing income', $a, 'POST', $base . '/journals/' . $manual . '/reverse', null, 200);
$t->checkModule('matching one line of an existing transfer reconciles both', $a, $app, 'POST', $route('twin-out', 'match'),
    ['journalId' => $twin['journalId']], 200, static fn(array $v): bool => $v['otherSideId'] === (int)$statement['twin-' . $tag]['id']);

$t->checkModule('a person undoes the other line', $a, $app, 'POST', $route('twin', 'release-match'),
    ['reason' => 'Synthetic release', 'expectedJournalId' => $twin['journalId']], 200);
$t->checkModule('and then the first one', $a, $app, 'POST', $route('twin-out', 'release-match'),
    ['reason' => 'Synthetic release', 'expectedJournalId' => $twin['journalId']], 200);
$t->checkModule('a match undone by a person is not made again by itself', $a, $app, 'POST', $route('twin-out', 'match'),
    ['journalId' => $twin['journalId']], 200, static fn(array $v): bool => $v['otherSideId'] === null);
$t->record('the undone line stays pending', $pending('twin'), 'pending');

// Payment of an open payable, whole and in part.
$bill = static fn(string $name, int $minor, string $kind = 'payable'): int => (int)$t->check('open ' . $name, $a, 'POST',
    $base . '/obligations', ['kind' => $kind, 'description' => 'Synthetic ' . $name, 'amountMinor' => $minor,
        'issuedOn' => '2026-11-01', 'dueOn' => '2026-11-25'], 201)['id'];
$exact = $bill('exact bill', 4000);
$large = $bill('large bill', 3000);
$receivable = $bill('receivable', 4000, 'receivable');
$pay = static fn(string $id, int $obligation, string $suffix = ''): array => ['kind' => 'payment',
    'operationKey' => $key($id . $suffix), 'obligationId' => $obligation, 'counterAccountId' => $expense];
$count = count($journals());
$t->checkModule('money out does not settle a receivable', $a, $app, 'POST', $route('bill'), $pay('bill', $receivable), 422,
    $error('invalid_payment'));
$t->checkModule('unknown payable', $a, $app, 'POST', $route('bill'), $pay('bill', 999999999), 404, $error('obligation_not_found'));
$t->checkModule('a payment above the balance is refused', $a, $app, 'POST', $route('over'), $pay('over', $large), 409,
    $error('amount_exceeds_balance'));
$t->record('refused payments post nothing', count($journals()) === $count && $pending('bill') && $pending('over'), 'rolled back');
$paid = $t->checkModule('settle a payable', $a, $app, 'POST', $route('bill'), $pay('bill', $exact), 201);
$t->check('payable settled', $a, 'GET', $base . '/obligations/' . $exact, null, 200,
    static fn(array $v): bool => $v['obligation']['status'] === 'settled' && (int)$v['obligation']['paid_minor'] === 4000);
$t->checkModule('payment retry is replayed', $a, $app, 'POST', $route('bill'), $pay('bill', $exact), 201,
    static fn(array $v): bool => $v['replayed'] === true && $v['journalId'] === $paid['journalId']);
$t->checkModule('settle in part', $a, $app, 'POST', $route('part'), $pay('part', $large), 201);
$t->check('partial balance kept', $a, 'GET', $base . '/obligations/' . $large, null, 200,
    static fn(array $v): bool => $v['obligation']['status'] === 'partial' && (int)$v['obligation']['paid_minor'] === 1000);

// A bill registered as an invoice is paid through its own document.
$vendor = (int)$t->check('create vendor', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic vendor', 'kind' => 'vendor'], 201)['id'];
$document = (int)$t->checkModule('create bill document', $a, 'librefinance_invoicing', 'POST', $base . '/invoices',
    ['contactId' => $vendor, 'issueOn' => $date, 'dueOn' => '2026-12-21', 'country' => 'BR', 'number' => 'BILL-' . $tag,
        'kind' => 'bill', 'lines' => [['description' => 'Synthetic services', 'quantity' => 1, 'unitPriceMinor' => 9900,
            'taxRuleId' => null]]], 201)['id'];
$t->checkModule('issue bill document', $a, 'librefinance_invoicing', 'POST', $base . '/invoices/' . $document . '/issue', [], 200);
$planned = $t->check('the open bill is found by amount', $a, 'GET',
    $base . '/activity?direction=out&state=planned&amountMin=9900&amountMax=9900', null, 200,
    static fn(array $v): bool => count($v['items']) === 1 && $v['items'][0]['invoiceId'] === $document);
$t->checkModule('pay the document from the statement', $a, $app, 'POST', $route('over'),
    $pay('over', (int)$planned['items'][0]['obligationId'], '-doc'), 201);
$t->checkModule('document paid', $a, 'librefinance_invoicing', 'GET', $base . '/invoices/' . $document, null, 200,
    static fn(array $v): bool => $v['invoice']['status'] === 'paid');

// One bank movement that paid several bills: all of them or none.
$passage = (int)$t->check('create the passage account', $a, 'POST', $base . '/accounts',
    ['code' => 'GROUPED', 'name' => 'Synthetic grouped payments', 'class' => 'asset', 'isBank' => true], 201)['id'];
$supplies = (int)$t->check('create a second expense account', $a, 'POST', $base . '/accounts',
    ['code' => '5100', 'name' => 'Synthetic supplies', 'class' => 'expense'], 201)['id'];
$t->checkModule('import the grouped movements', $a, $app, 'POST', $base . '/imports', ['bankAccountId' => $bank,
    'csv' => "id,date,amount,description\ngroup-$tag,$date,-100.00,Synthetic group\ngroupin-$tag,$date,55.00,Synthetic group in\n"], 201);
$statement = $lines();
$first = $bill('grouped first', 2500);
$second = $bill('grouped second', 9000);
$groupedDocument = (int)$t->checkModule('create a grouped bill document', $a, 'librefinance_invoicing', 'POST', $base . '/invoices',
    ['contactId' => $vendor, 'issueOn' => $date, 'dueOn' => '2026-12-22', 'country' => 'BR', 'number' => 'GROUP-' . $tag,
        'kind' => 'bill', 'lines' => [['description' => 'Synthetic parts', 'quantity' => 1, 'unitPriceMinor' => 3500,
            'taxRuleId' => null]]], 201)['id'];
$t->checkModule('issue the grouped bill document', $a, 'librefinance_invoicing', 'POST', $base . '/invoices/' . $groupedDocument . '/issue', [], 200);
$documentObligation = (int)$t->check('find its payable', $a, 'GET',
    $base . '/activity?direction=out&state=planned&amountMin=3500&amountMax=3500', null, 200)['items'][0]['obligationId'];
$part = static fn(int $obligation, int $minor, int $account): array =>
    ['obligationId' => $obligation, 'amountMinor' => $minor, 'counterAccountId' => $account];
$good = [$part($first, 2500, $expense), $part($second, 4000, $supplies), $part($documentObligation, 3500, $expense)];
$group = static fn(array $payments, string $suffix = '', ?int $through = null): array => ['kind' => 'payments',
    'operationKey' => $key('group' . $suffix), 'counterAccountId' => $through ?? $passage, 'payments' => $payments];
$count = count($journals());
$t->checkModule('another user cannot record a group', $b, $app, 'POST', $route('group'), $group($good), 404);
$t->checkModule('a group needs bills', $a, $app, 'POST', $route('group'), $group([]), 422, $error('invalid_payment'));
$t->checkModule('a bill is not listed twice', $a, $app, 'POST', $route('group'),
    $group([$part($first, 2500, $expense), $part($first, 7500, $expense)]), 422, $error('invalid_payment'));
$t->checkModule('a negative amount never balances the group', $a, $app, 'POST', $route('group'),
    $group([$part($first, 12500, $expense), $part($second, -2500, $expense)]), 422, $error('invalid_payment'));
$t->checkModule('the bills add up to the statement', $a, $app, 'POST', $route('group'),
    $group([$part($first, 2500, $expense), $part($second, 4000, $supplies)]), 422, $error('payments_total_mismatch'));
$t->checkModule('the passage account is another own account', $a, $app, 'POST', $route('group'), $group($good, '', $bank), 422,
    $error('invalid_postings'));
$t->checkModule('the passage account holds money', $a, $app, 'POST', $route('group'), $group($good, '', $expense), 404,
    $error('bank_account_not_found'));
$t->checkModule('one bill above its balance refuses the whole group', $a, $app, 'POST', $route('group'),
    $group([$part($first, 3000, $expense), $part($second, 7000, $supplies)]), 409, $error('amount_exceeds_balance'));
$t->checkModule('a receivable is not paid with money out', $a, $app, 'POST', $route('group'),
    $group([$part($first, 2500, $expense), $part($second, 3500, $supplies), $part($receivable, 4000, $expense)]), 422, $error('invalid_payment'));
$t->record('refused groups store nothing', count($journals()) === $count && $pending('group'), 'rolled back');
$t->check('no bill of a refused group is paid', $a, 'GET', $base . '/obligations/' . $first, null, 200,
    static fn(array $v): bool => (int)$v['obligation']['paid_minor'] === 0);
$grouped = $t->checkModule('one movement pays three bills', $a, $app, 'POST', $route('group'), $group($good), 201,
    static fn(array $v): bool => $v['status'] === 'matched' && $v['replayed'] === false && $v['otherSideId'] === null);
$rows = array_column($journals(), null, 'id');
$legs = array_column($rows[$grouped['journalId']]['postings'], 'amountMinor', 'accountId');
$t->record('the line has one entry with the statement amount', (int)$legs[$bank] === -10000 && (int)$legs[$passage] === 10000, 'legs', $legs);
$t->record('each bill has its own entry', count($rows) === $count + 4, 'three payments and the movement');
$t->check('first bill settled', $a, 'GET', $base . '/obligations/' . $first, null, 200,
    static fn(array $v): bool => $v['obligation']['status'] === 'settled');
$t->check('second bill paid in part', $a, 'GET', $base . '/obligations/' . $second, null, 200,
    static fn(array $v): bool => $v['obligation']['status'] === 'partial' && (int)$v['obligation']['paid_minor'] === 4000);
$t->checkModule('document of the group paid', $a, 'librefinance_invoicing', 'GET', $base . '/invoices/' . $groupedDocument, null, 200,
    static fn(array $v): bool => $v['invoice']['status'] === 'paid');
$balance = static fn(int $id): int => (int)array_column($t->check('read balances', $a, 'GET', $base . '/accounts', null, 200)['accounts'],
    'balance_minor', 'id')[$id];
$t->record('nothing stays in the passage account', $balance($passage) === 0 && $balance($supplies) === 4000, 'zero');
$t->checkModule('a group retry is replayed', $a, $app, 'POST', $route('group'), $group($good), 201,
    static fn(array $v): bool => $v['replayed'] === true && $v['journalId'] === $grouped['journalId']);
$t->record('the retry posts nothing', count($journals()) === $count + 4, 'no duplicate');
$allocation = (int)$t->checkModule('read the document payment', $a, 'librefinance_invoicing', 'GET', $base . '/invoices/' . $groupedDocument, null, 200)['allocations'][0]['id'];
$t->checkModule('one payment of the group is undone alone', $a, 'librefinance_invoicing', 'POST',
    $base . '/invoices/' . $groupedDocument . '/allocations/' . $allocation . '/reverse',
    ['reason' => 'Synthetic mistake', 'operationKey' => $key('group-undo')], 200);
$t->record('its money waits in the passage account', $balance($passage) === 3500, 'pending destination');
$t->check('the other bills stay paid', $a, 'GET', $base . '/obligations/' . $first, null, 200,
    static fn(array $v): bool => $v['obligation']['status'] === 'settled');
$incomeOne = $bill('grouped receivable one', 2000, 'receivable');
$incomeTwo = $bill('grouped receivable two', 3500, 'receivable');
$t->checkModule('one receipt settles two receivables', $a, $app, 'POST', $route('groupin'),
    $group([$part($incomeOne, 2000, $income), $part($incomeTwo, 3500, $income)], 'in'), 201);
$t->record('the receipt leaves the passage account as it was', $balance($passage) === 3500, 'unchanged');
$t->record('the audit report accepts the group', !str_contains(json_encode($t->check('audit after groups', $a, 'GET',
    $base . '/audit-inconsistencies', null, 200), JSON_THROW_ON_ERROR), 'bank_line_claim_missing'), 'no finding');

// Closed period: the reason reaches the user and nothing is stored, for entries and payments alike.
$year = $t->check('define a synthetic October', $a, 'POST', $base . '/fiscal-years',
    ['key' => 'fy-rec', 'label' => 'Synthetic October', 'startsOn' => '2026-10-01', 'endsOn' => '2026-10-31'], 201)['year'];
$year = $t->check('define its single period', $a, 'POST', $base . '/fiscal-years/' . $year['id'] . '/periods',
    ['key' => 'fy-rec-p', 'label' => 'Synthetic October', 'startsOn' => '2026-10-01', 'endsOn' => '2026-10-31',
        'expectedRevision' => $year['revision']], 201)['year'];
$year = $t->check('prepare it for closure', $a, 'POST', $base . '/fiscal-years/' . $year['id'] . '/prepare',
    ['expectedRevision' => $year['revision']], 200)['year'];
$t->check('close it', $a, 'POST', $base . '/fiscal-periods/' . $year['periods'][0]['id'] . '/close',
    ['expectedRevision' => $year['periods'][0]['revision'], 'reason' => 'Synthetic close'], 200);
$count = count($journals());
$t->checkModule('no entry in a closed period', $a, $app, 'POST', $route('closed'),
    ['kind' => 'entry', 'operationKey' => $key('closed'), 'categoryId' => $category['id']], 409, $error('fiscal_period_closed'));
$t->checkModule('no payment in a closed period', $a, $app, 'POST', $route('closed'), $pay('closed', $large, '-pay'), 409,
    $error('fiscal_period_closed'));
$t->checkModule('no group in a closed period', $a, $app, 'POST', $route('closed'), ['payments' => [$part($large, 700, $expense)]] + $group([], '-closed'), 409,
    $error('fiscal_period_closed'));
$t->record('closed period stores nothing', count($journals()) === $count && $pending('closed'), 'rolled back');
$t->finish();
