<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/lib/base.php';
require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(4));
$space = $t->check('create isolated closing ledger', $a, 'POST', '/spaces',
    ['name' => 'Synthetic closing ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$other = $t->check('create separate ledger', $b, 'POST', '/spaces',
    ['name' => 'Synthetic closing sibling ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$root = '/spaces/' . (int)$space['id'];
$otherRoot = '/spaces/' . (int)$other['id'];

$acc = [];
foreach ($t->check('read chart', $a, 'GET', $root . '/accounts', null, 200)['accounts'] as $row) {
    $acc[$row['code']] = (int)$row['id'];
}
foreach (['EQREM' => 'Synthetic surplus at disposal', 'EQRES' => 'Synthetic legal reserve', 'EQFAT' => 'Synthetic assistance fund'] as $code => $name) {
    $acc[$code] = (int)$t->check('create equity ' . $code, $a, 'POST', $root . '/accounts',
        ['code' => $code, 'name' => $name, 'class' => 'equity'], 201)['id'];
}
$foreignEquity = (int)$t->check('create sibling equity', $b, 'POST', $otherRoot . '/accounts',
    ['code' => 'EQX', 'name' => 'Sibling equity', 'class' => 'equity'], 201)['id'];

$post = static fn (string $key, int $debit, int $credit, int $amount, string $date): array => $t->check(
    'post ' . $key, $a, 'POST', $root . '/journals',
    ['debitId' => $debit, 'creditId' => $credit, 'amountMinor' => $amount, 'date' => $date,
        'memo' => 'Synthetic ' . $key, 'externalKey' => 'yec:' . $tag . ':' . $key], 201);
$post('revenue', $acc['1000'], $acc['4000'], 1000000, '2030-06-01');
$post('expense', $acc['5000'], $acc['1000'], 700001, '2030-07-01');
$post('next-year-revenue', $acc['1000'], $acc['4000'], 5000, '2031-01-10');

$year = $t->check('create year 2030', $a, 'POST', $root . '/fiscal-years',
    ['key' => 'y2030', 'label' => '2030', 'startsOn' => '2030-01-01', 'endsOn' => '2030-12-31'], 201)['year'];
$yearRoot = $root . '/fiscal-years/' . (int)$year['id'];
$rules = [['accountId' => $acc['EQRES'], 'basisPoints' => 1000], ['accountId' => $acc['EQFAT'], 'basisPoints' => 500]];
$body = ['remainderAccountId' => $acc['EQREM'], 'rules' => $rules];

$t->check('draft year cannot be closed', $a, 'POST', $yearRoot . '/closing/preview', $body, 409,
    static fn (array $r): bool => $r['error'] === 'fiscal_year_not_prepared');
$withPeriod = $t->check('create period', $a, 'POST', $yearRoot . '/periods',
    ['key' => 'y2030-all', 'label' => 'Year', 'startsOn' => '2030-01-01', 'endsOn' => '2030-12-31',
        'expectedRevision' => $year['revision']], 201)['year'];
$t->check('prepare year', $a, 'POST', $yearRoot . '/prepare', ['expectedRevision' => $withPeriod['revision']], 200);

// --- Validation and authorization ----------------------------------------------
$t->check('outsider cannot preview', $b, 'POST', $yearRoot . '/closing/preview', $body, 404);
$t->check('unknown year is 404', $a, 'POST', $root . '/fiscal-years/999999999/closing/preview', $body, 404,
    static fn (array $r): bool => $r['error'] === 'fiscal_year_not_found');
$t->check('rules above 100% are refused', $a, 'POST', $yearRoot . '/closing/preview',
    ['remainderAccountId' => $acc['EQREM'], 'rules' => [['accountId' => $acc['EQRES'], 'basisPoints' => 10001]]], 422,
    static fn (array $r): bool => $r['error'] === 'invalid_closing_rule');
$t->check('a revenue remainder is refused', $a, 'POST', $yearRoot . '/closing/preview',
    ['remainderAccountId' => $acc['4000'], 'rules' => []], 422,
    static fn (array $r): bool => $r['error'] === 'invalid_closing_account');
$t->check('another workspace account is not found', $a, 'POST', $yearRoot . '/closing/preview',
    ['remainderAccountId' => $foreignEquity, 'rules' => []], 404);
$t->check('the closing key prefix is reserved', $a, 'POST', $root . '/journals',
    ['debitId' => $acc['5000'], 'creditId' => $acc['1000'], 'amountMinor' => 1, 'date' => '2030-08-01',
        'memo' => 'Synthetic squatter', 'externalKey' => 'year-close:' . (int)$year['id'] . ':' . $tag], 422,
    static fn (array $r): bool => $r['error'] === 'reserved_journal_key');

// --- First closing ----------------------------------------------------------------
$preview = $t->check('preview closing with allocation', $a, 'POST', $yearRoot . '/closing/preview', $body, 200,
    static function (array $r) use ($acc): bool {
        $lines = array_column($r['lines'], 'amountMinor', 'accountId');
        return $r['netResultMinor'] === 299999 && $r['endsOn'] === '2030-12-31'
            && $lines === [$acc['4000'] => 1000000, $acc['5000'] => -700001]
            && array_column($r['shares'], 'amountMinor') === [-29999, -14999]
            && $r['remainder']['amountMinor'] === -255001
            && $r['canConfirm'] === true && $r['finalStep'] === true && $r['unresolved'] === [];
    });
$confirm = $body + ['previewHash' => $preview['previewHash']];
$t->check('confirmation must be the literal true', $a, 'POST', $yearRoot . '/closing/confirm', $confirm + ['confirmed' => 'true'], 422,
    static fn (array $r): bool => $r['error'] === 'confirmation_required');
$t->check('a different plan is stale', $a, 'POST', $yearRoot . '/closing/confirm',
    ['remainderAccountId' => $acc['EQREM'], 'rules' => [], 'previewHash' => $preview['previewHash'], 'confirmed' => true], 422,
    static fn (array $r): bool => $r['error'] === 'preview_stale');
$first = $t->check('confirm closing', $a, 'POST', $yearRoot . '/closing/confirm', $confirm + ['confirmed' => true], 201,
    static fn (array $r): bool => $r['replayed'] === false && $r['journalId'] > 0);
$t->check('confirm again replays', $a, 'POST', $yearRoot . '/closing/confirm', $confirm + ['confirmed' => true], 201,
    static fn (array $r): bool => $r['replayed'] === true && $r['journalId'] === $first['journalId']);
$t->check('nothing left to close', $a, 'POST', $yearRoot . '/closing/preview', $body, 200,
    static fn (array $r): bool => $r['lines'] === [] && $r['canConfirm'] === false && $r['netResultMinor'] === 299999
        && array_column($r['shares'], 'amountMinor') === [0, 0] && $r['remainder']['amountMinor'] === 0);
$t->check('next year revenue stays open', $a, 'GET', $root . '/accounts', null, 200,
    static function (array $r) use ($acc): bool {
        $balances = array_column($r['accounts'], 'balance_minor', 'id');
        return (int)$balances[$acc['5000']] === 0 && abs((int)$balances[$acc['4000']]) === 5000
            && abs((int)$balances[$acc['EQRES']]) === 29999 && abs((int)$balances[$acc['EQFAT']]) === 14999
            && abs((int)$balances[$acc['EQREM']]) === 255001;
    });

// --- Complementary closing after a late posting -----------------------------------
$post('late-expense', $acc['5000'], $acc['1000'], 9999, '2030-12-31');
$late = $t->check('preview complementary closing', $a, 'POST', $yearRoot . '/closing/preview', $body, 200,
    static fn (array $r): bool => $r['netResultMinor'] === 290000
        && array_column($r['lines'], 'amountMinor') === [-9999]
        && array_column($r['shares'], 'amountMinor') === [999, 499]
        && $r['remainder']['amountMinor'] === 8501 && $r['canConfirm'] === true);
$second = $t->check('confirm complementary closing', $a, 'POST', $yearRoot . '/closing/confirm',
    $body + ['previewHash' => $late['previewHash'], 'confirmed' => true], 201,
    static fn (array $r): bool => $r['replayed'] === false && $r['journalId'] !== $first['journalId']);

// --- A reversed closing is closed again, never replayed -----------------------------
$t->check('reverse the complementary closing', $a, 'POST', $root . '/journals/' . (int)$second['journalId'] . '/reverse', null, 200);
$again = $t->check('preview after reversal', $a, 'POST', $yearRoot . '/closing/preview', $body, 200,
    static fn (array $r): bool => array_column($r['lines'], 'amountMinor') === [-9999]
        && array_column($r['shares'], 'amountMinor') === [999, 499] && $r['canConfirm'] === true);
if ($again['previewHash'] === $late['previewHash']) {
    fwrite(STDERR, "FAIL: preview after reversal reuses the reversed step hash\n");
    exit(1);
}
$t->check('confirm after reversal posts a new journal', $a, 'POST', $yearRoot . '/closing/confirm',
    $body + ['previewHash' => $again['previewHash'], 'confirmed' => true], 201,
    static fn (array $r): bool => $r['replayed'] === false && $r['journalId'] !== $second['journalId']);

// --- The result of an earlier year must be closed first --------------------------------
// The closing takes the whole balance of the result accounts, so an open 2020 would enter the 2030 result.
$earlierOpen = static fn (array $r): bool => $r['canConfirm'] === false && $r['blockerCount'] === 1
    && $r['blockers'] === [['kind' => 'year', 'id' => 0, 'reference' => '', 'date' => '2029-12-31', 'reason' => 'earlier_result_open']];

// --- A past year: undoing the closing must give the result back to that year ----------
$post('past-revenue', $acc['1000'], $acc['4000'], 80000, '2020-05-01');
$post('past-expense', $acc['5000'], $acc['1000'], 30000, '2020-06-01');
$blocked2030 = $t->check('an open earlier result is listed', $a, 'POST', $yearRoot . '/closing/preview', $body, 200, $earlierOpen);
$t->check('and refuses the closing of 2030', $a, 'POST', $yearRoot . '/closing/confirm',
    $body + ['previewHash' => $blocked2030['previewHash'], 'confirmed' => true], 422,
    static fn (array $r): bool => $r['error'] === 'closing_blocked');
$past = $t->check('create year 2020', $a, 'POST', $root . '/fiscal-years',
    ['key' => 'y2020', 'label' => '2020', 'startsOn' => '2020-01-01', 'endsOn' => '2020-12-31'], 201)['year'];
$pastRoot = $root . '/fiscal-years/' . (int)$past['id'];
$past = $t->check('create 2020 period', $a, 'POST', $pastRoot . '/periods',
    ['key' => 'y2020-all', 'label' => 'Year', 'startsOn' => '2020-01-01', 'endsOn' => '2020-12-31',
        'expectedRevision' => $past['revision']], 201)['year'];
$past = $t->check('prepare 2020', $a, 'POST', $pastRoot . '/prepare', ['expectedRevision' => $past['revision']], 200)['year'];
$pastBody = ['remainderAccountId' => $acc['EQREM'], 'rules' => []];
$open = static fn (array $r): bool => $r['netResultMinor'] === 50000 && $r['canConfirm'] === true
    && array_column($r['lines'], 'amountMinor', 'accountId') === [$acc['4000'] => 80000, $acc['5000'] => -30000];
$pastPreview = $t->check('preview 2020', $a, 'POST', $pastRoot . '/closing/preview', $pastBody, 200, $open);
$pastClosing = $t->check('close 2020', $a, 'POST', $pastRoot . '/closing/confirm',
    $pastBody + ['previewHash' => $pastPreview['previewHash'], 'confirmed' => true], 201);
// 2030 was closed before 2020: closing 2020 leaves nothing open in either year.
$t->check('2030 has nothing left once 2020 is closed', $a, 'POST', $yearRoot . '/closing/preview', $body, 200,
    static fn (array $r): bool => $r['blockerCount'] === 0 && $r['lines'] === [] && $r['netResultMinor'] === 290000);
$t->check('reverse the 2020 closing', $a, 'POST', $root . '/journals/' . (int)$pastClosing['journalId'] . '/reverse', null, 200);
$again = $t->check('the 2020 result is open again', $a, 'POST', $pastRoot . '/closing/preview', $pastBody, 200, $open);
$t->check('and 2030 waits for it again', $a, 'POST', $yearRoot . '/closing/preview', $body, 200, $earlierOpen);

// --- Returning the year to draft reverses the closing in effect -----------------------
$reclosed = $t->check('close 2020 again', $a, 'POST', $pastRoot . '/closing/confirm',
    $pastBody + ['previewHash' => $again['previewHash'], 'confirmed' => true], 201,
    static fn (array $r): bool => $r['replayed'] === false && $r['journalId'] !== $pastClosing['journalId']);
$t->check('a stale revision does not undo the closing', $a, 'POST', $pastRoot . '/reopen',
    ['expectedRevision' => $past['revision'] - 1], 409, static fn (array $r): bool => $r['error'] === 'revision_conflict');
$t->check('the closing is still in effect', $a, 'POST', $pastRoot . '/closing/preview', $pastBody, 200,
    static fn (array $r): bool => $r['lines'] === []);
$draft = $t->check('return 2020 to draft', $a, 'POST', $pastRoot . '/reopen', ['expectedRevision' => $past['revision']], 200,
    static fn (array $r): bool => $r['year']['status'] === 'draft')['year'];
$t->check('the closing has one reversal on its own date', $a, 'GET', $root . '/journals', null, 200,
    static function (array $r) use ($reclosed): bool {
        $reversals = array_values(array_filter($r['journals'],
            static fn (array $j): bool => (int)($j['reversed_journal_id'] ?? 0) === (int)$reclosed['journalId']));
        return count($reversals) === 1 && $reversals[0]['effective_on'] === '2020-12-31';
    });
$past = $t->check('prepare 2020 again', $a, 'POST', $pastRoot . '/prepare', ['expectedRevision' => $draft['revision']], 200)['year'];
$t->check('the whole 2020 result can be closed again', $a, 'POST', $pastRoot . '/closing/preview', $pastBody, 200, $open);
$past = $t->check('a year without a closing returns to draft', $a, 'POST', $pastRoot . '/reopen',
    ['expectedRevision' => $past['revision']], 200)['year'];
$past = $t->check('prepare 2020 for the blocking items', $a, 'POST', $pastRoot . '/prepare',
    ['expectedRevision' => $past['revision']], 200)['year'];

// --- A journal that does not balance blocks the closing ----------------------------------
// The API cannot create one, so a stored posting is changed and restored.
$db = Server::get(IDBConnection::class);
$q = $db->getQueryBuilder();
$q->select('p.id', 'p.amount_minor', 'p.journal_id')->from('lf_postings', 'p')
    ->innerJoin('p', 'lf_journals', 'j', $q->expr()->eq('j.id', 'p.journal_id'))
    ->where($q->expr()->eq('p.space_id', $q->createNamedParameter((int)$space['id'], IQueryBuilder::PARAM_INT)))
    ->andWhere($q->expr()->eq('j.external_key', $q->createNamedParameter('yec:' . $tag . ':past-revenue')))
    ->andWhere($q->expr()->eq('p.account_id', $q->createNamedParameter($acc['1000'], IQueryBuilder::PARAM_INT)));
$posting = $q->executeQuery()->fetchAssociative();
$setAmount = static function (int $amount) use ($db, $posting): void {
    $u = $db->getQueryBuilder();
    $u->update('lf_postings')->set('amount_minor', $u->createNamedParameter($amount, IQueryBuilder::PARAM_INT))
        ->where($u->expr()->eq('id', $u->createNamedParameter((int)$posting['id'], IQueryBuilder::PARAM_INT)))->executeStatement();
};
$setAmount((int)$posting['amount_minor'] + 1);
try {
    $broken = $t->request($a, 'POST', $pastRoot . '/closing/preview', $pastBody);
    $refused = $t->request($a, 'POST', $pastRoot . '/closing/confirm',
        $pastBody + ['previewHash' => $broken['body']['previewHash'] ?? '', 'confirmed' => true]);
} finally {
    $setAmount((int)$posting['amount_minor']);
}
$t->record('an unbalanced journal is listed', $broken['code'] === 200 && $broken['body']['canConfirm'] === false
    && $broken['body']['blockerCount'] === 1 && $broken['body']['blockers'] === [['kind' => 'journal',
        'id' => (int)$posting['journal_id'], 'reference' => 'Synthetic past-revenue', 'date' => '2020-05-01', 'reason' => 'unbalanced']],
    'HTTP ' . $broken['code'], $broken['body']);
$t->record('and refuses the closing', $refused['code'] === 422 && $refused['body']['error'] === 'closing_blocked',
    'HTTP ' . $refused['code'], $refused['body']);

// --- Documents that wait to be posted block the closing ----------------------------------
$account = static fn (string $code, string $class): int => (int)$t->check('create ' . $code, $a, 'POST', $root . '/accounts',
    ['code' => $code, 'name' => 'Synthetic ' . $code, 'class' => $class], 201)['id'];
$t->check('start the accrual basis', $a, 'PUT', $root . '/accruals/settings', ['startOn' => '2020-01-01',
    'receivableAccountId' => $account('YRCV', 'asset'), 'payableAccountId' => $account('YPAY', 'liability'), 'expectedVersion' => 0], 200);
$customer = (int)$t->check('create customer', $a, 'POST', $root . '/contacts', ['name' => 'Synthetic customer', 'kind' => 'customer'], 201)['id'];
$sales = (int)$t->check('create category', $a, 'POST', $root . '/categories',
    ['code' => 'yec' . $tag, 'name' => 'Synthetic sales', 'kind' => 'income', 'accountId' => $acc['4000']], 201)['id'];
$module = 'librefinance_invoicing';
$issue = static function (string $number, string $date) use ($t, $a, $module, $root, $customer, $tag): int {
    $id = (int)$t->checkModule('create ' . $number, $a, $module, 'POST', $root . '/invoices', ['contactId' => $customer,
        'issueOn' => $date, 'dueOn' => $date, 'country' => 'BR', 'number' => $number . '-' . $tag, 'kind' => 'invoice',
        'lines' => [['description' => 'Synthetic line', 'quantity' => 1, 'unitPriceMinor' => 7000]]], 201)['id'];
    $t->checkModule('issue ' . $number, $a, $module, 'POST', $root . '/invoices/' . $id . '/issue', [], 200);
    return $id;
};
$waiting = $issue('IN2020', '2020-12-31');
$issue('IN2021', '2021-01-01');
$blocked = $t->check('a document of the year that waits is listed', $a, 'POST', $pastRoot . '/closing/preview', $pastBody, 200,
    static fn (array $r): bool => $r['canConfirm'] === false && $r['blockerCount'] === 1 && $r['blockers'] === [['kind' => 'accrual',
        'id' => $waiting, 'reference' => 'IN2020-' . strtoupper($tag), 'date' => '2020-12-31', 'reason' => 'category_missing']]);
$t->check('and refuses the closing', $a, 'POST', $pastRoot . '/closing/confirm',
    $pastBody + ['previewHash' => $blocked['previewHash'], 'confirmed' => true], 422,
    static fn (array $r): bool => $r['error'] === 'closing_blocked');
$version = (int)$t->checkModule('read the document', $a, $module, 'GET', $root . '/invoices/' . $waiting, null, 200)['invoice']['version'];
$t->checkModule('classify the document', $a, $module, 'PUT', $root . '/invoices/' . $waiting . '/category',
    ['categoryId' => $sales, 'expectedVersion' => $version], 200);
$ready = $t->check('once posted it is part of the result', $a, 'POST', $pastRoot . '/closing/preview', $pastBody, 200,
    static fn (array $r): bool => $r['blockerCount'] === 0 && $r['blockers'] === [] && $r['canConfirm'] === true
        && $r['netResultMinor'] === 57000);
$t->check('and the year closes', $a, 'POST', $pastRoot . '/closing/confirm',
    $pastBody + ['previewHash' => $ready['previewHash'], 'confirmed' => true], 201);

$t->finish();
