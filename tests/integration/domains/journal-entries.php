<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Entries of several lines: exact, final, posted once, and the templates that only fill them in.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(5));
$error = static fn(string $code): \Closure => static fn(array $v): bool => ($v['error'] ?? null) === $code;
$base = '/spaces/' . $t->check('create workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic entries ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$other = '/spaces/' . $t->check('create another workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic entries b' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$chart = static fn(string $base): array => array_map('intval', array_column($t->check('read accounts', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'id', 'code'));
$ids = $chart($base);
[$bank, $expense] = [$ids['1000'], $ids['5000']];
$tax = (int)$t->check('create a liability', $a, 'POST', $base . '/accounts', ['code' => '2150', 'name' => 'Synthetic withheld', 'class' => 'liability'], 201)['id'];
$group = (int)$t->check('create a group', $a, 'POST', $base . '/accounts', ['code' => '5800', 'name' => 'Synthetic group', 'class' => 'expense', 'kind' => 'group'], 201)['id'];
$line = static fn(int $account, int $debit, int $credit = 0): array => ['accountId' => $account, 'debitMinor' => $debit, 'creditMinor' => $credit];
$post = static fn(array $lines, string $key, int $status = 201, ?\Closure $test = null, array $changes = [], string $who = 'lfmaintestA'): array
    => $t->check('post ' . $key, $who, 'POST', $base . '/journal-entries', $changes + ['date' => '2026-11-10', 'memo' => 'Synthetic payroll',
        'lines' => $lines, 'operationKey' => 'entry-test:' . $tag . ':' . $key], $status, $test);
$count = static fn(): int => count($t->check('count entries', $a, 'GET', $base . '/journals', null, 200)['journals']);
$salary = [$line($expense, 100000), $line($tax, 0, 11000), $line($bank, 0, 89000)];

$post($salary, 'stranger', 404, null, [], $b);
$t->check('a stranger sees no templates', $b, 'GET', $base . '/journal-templates', null, 404);
$t->check('let B read', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$post($salary, 'reader', 403, null, [], $b);
$post([$line($expense, 100), $line($bank, 0, 99)], 'one-cent', 422, $error('entry_not_balanced'));
$post([$line($expense, 100)], 'one-line', 422, $error('invalid_entry_lines'));
$post([$line($expense, 100, 100), $line($bank, 0, 0)], 'both-sides', 422, $error('invalid_entry_line'));
$post([$line($expense, 100), $line($bank, 0, 100), $line($tax, 0)], 'empty-line', 422, $error('invalid_entry_line'));
$post([$line($expense, 100), $line($chart($other)['1000'], 0, 100)], 'foreign-account', 404);
$post([$line($group, 100), $line($bank, 0, 100)], 'group-account', 422, $error('account_not_postable'));
$post($salary, 'no-memo', 422, $error('invalid_memo'), ['memo' => ' ']);
$t->record('refused entries post nothing', $count() === 0, 'no entry');

$first = $post($salary, 'payroll', 201, static fn(array $v): bool => $v['replayed'] === false);
$post($salary, 'payroll', 201, static fn(array $v): bool => $v['replayed'] === true && $v['id'] === $first['id']);
$post([$line($expense, 5), $line($bank, 0, 5)], 'payroll', 409, $error('idempotency_conflict'));
$postings = $t->check('read the entry', $a, 'GET', $base . '/journals/' . $first['id'], null, 200)['postings'];
$amounts = array_column($postings, 'amount_minor', 'account_id');
ksort($amounts);
$expected = [$expense => 100000, $tax => -11000, $bank => -89000];
ksort($expected);
$t->record('each line is one posting', array_map('intval', $amounts) === $expected && $count() === 1, json_encode($amounts));
$t->check('it is corrected by reversing', $a, 'POST', $base . '/journals/' . $first['id'] . '/reverse', [], 200);
$balances = array_column($t->check('read balances', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'balance_minor', 'id');
$t->record('the reversal covers every line', [(int)$balances[$expense], (int)$balances[$tax], (int)$balances[$bank]] === [0, 0, 0], json_encode($balances));

$year = $t->check('define a year', $a, 'POST', $base . '/fiscal-years', ['key' => 'fy-entry', 'label' => 'Synthetic', 'startsOn' => '2026-10-01', 'endsOn' => '2026-10-31'], 201)['year'];
$year = $t->check('define its period', $a, 'POST', $base . '/fiscal-years/' . $year['id'] . '/periods', ['key' => 'fy-entry-p', 'label' => 'Synthetic',
    'startsOn' => '2026-10-01', 'endsOn' => '2026-10-31', 'expectedRevision' => $year['revision']], 201)['year'];
$year = $t->check('prepare it', $a, 'POST', $base . '/fiscal-years/' . $year['id'] . '/prepare', ['expectedRevision' => $year['revision']], 200)['year'];
$t->check('close it', $a, 'POST', $base . '/fiscal-periods/' . $year['periods'][0]['id'] . '/close',
    ['expectedRevision' => $year['periods'][0]['revision'], 'reason' => 'Synthetic close'], 200);
$post($salary, 'closed', 409, $error('fiscal_period_closed'), ['date' => '2026-10-15']);

// Templates.
$entries = $count();
$model = ['name' => 'Synthetic payroll', 'memo' => 'Payroll of the month', 'lines' => [['accountId' => $expense, 'side' => 'debit', 'amountMinor' => 100000],
    ['accountId' => $tax, 'side' => 'credit'], ['accountId' => $bank, 'side' => 'credit']]];
$path = $base . '/journal-templates';
$t->check('a reader saves no template', $b, 'POST', $path, $model, 403);
$saved = $t->check('save a template', $a, 'POST', $path, $model, 201, static fn(array $v): bool => $v['revision'] === 1
    && array_column($v['lines'], 'amountMinor') === [100000, 0, 0] && array_column($v['lines'], 'side') === ['debit', 'credit', 'credit']);
$t->check('a template needs a name', $a, 'POST', $path, ['name' => ' '] + $model, 422, $error('invalid_name'));
$t->check('and accounts of its workspace', $a, 'POST', $other . '/journal-templates', $model, 404, $error('account_not_found'));
$t->check('a reader sees it', $b, 'GET', $path, null, 200, static fn(array $v): bool => $v['templates'] === [$saved]);
$t->check('another workspace does not', $a, 'GET', $other . '/journal-templates', null, 200, static fn(array $v): bool => $v['templates'] === []);
$t->check('nor changes it', $a, 'PUT', $other . '/journal-templates/' . $saved['id'], ['expectedRevision' => 1] + $model, 404, $error('entry_template_not_found'));
$t->check('change it', $a, 'PUT', $path . '/' . $saved['id'], ['expectedRevision' => 1, 'memo' => 'Changed'] + $model, 200,
    static fn(array $v): bool => $v['revision'] === 2 && $v['memo'] === 'Changed');
$t->check('an old copy does not overwrite it', $a, 'PUT', $path . '/' . $saved['id'], ['expectedRevision' => 1] + $model, 409, $error('concurrent_change'));
$t->check('a reader deletes nothing', $b, 'DELETE', $path . '/' . $saved['id'] . '?expectedRevision=2', null, 403);
$t->check('delete it', $a, 'DELETE', $path . '/' . $saved['id'] . '?expectedRevision=2', null, 200);
$t->check('it is gone', $a, 'GET', $path, null, 200, static fn(array $v): bool => $v['templates'] === []);
$t->record('templates post nothing', $count() === $entries, 'entries');
$t->finish();
