<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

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

$t->finish();
