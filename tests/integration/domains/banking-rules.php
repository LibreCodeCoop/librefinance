<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Classification rules: they suggest, name themselves, stay in their workspace and never touch what was reviewed.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$bank = 'librefinance_banking';
$tag = bin2hex(random_bytes(5));
$setup = static function (string $user, string $label) use ($t, $tag): array {
    $space = $t->check('create space ' . $label, $user, 'POST', '/spaces',
        ['name' => 'Rules ' . $label . ' ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
    $base = '/spaces/' . (int)$space['id'];
    $codes = array_column($t->check('accounts of ' . $label, $user, 'GET', $base . '/accounts', null, 200)['accounts'], 'id', 'code');
    $category = $t->check('category of ' . $label, $user, 'POST', $base . '/categories', ['code' => 'RENT-' . $tag,
        'name' => 'Rent ' . $label, 'kind' => 'expense', 'accountId' => (int)$codes['5000']], 201);
    $contact = $t->check('supplier of ' . $label, $user, 'POST', $base . '/contacts',
        ['name' => 'Landlord ' . $label, 'kind' => 'vendor'], 201);
    return ['base' => $base, 'id' => (int)$space['id'], 'bank' => (int)$codes['1000'],
        'category' => (int)$category['id'], 'contact' => (int)$contact['id']];
};
$one = $setup($a, 'one');
$two = $setup($a, 'two');
$base = $one['base'];
$call = static fn(string $name, string $method, string $path, ?array $data, int $status, ?callable $check = null,
    string $user = 'lfmaintestA', ?string $in = null): array =>
    $t->checkModule($name, $user, $bank, $method, ($in ?? $base) . $path, $data, $status, $check);

$csv = "id,date,amount,description\n"
    . "l1-$tag,2026-10-05,-1500.00,PIX ENVIADO IMOBILIÁRIA SÃO JOÃO\n"
    . "l2-$tag,2026-11-05,-1500.00,PIX ENVIADO IMOBILIARIA SAO JOAO\n"
    . "l3-$tag,2026-11-06,-12.90,TARIFA MENSAL\n"
    . "l4-$tag,2026-11-07,1500.00,PIX RECEBIDO IMOBILIARIA SAO JOAO\n";
$call('import synthetic lines', 'POST', '/imports', ['bankAccountId' => $one['bank'], 'csv' => $csv], 201);
$lines = array_column($call('read the lines', 'GET', '/transactions', null, 200)['transactions'], 'id', 'external_id');
$line = static fn(string $name): int => (int)$lines[$name . '-' . $tag];

$t->check('no rule, no suggestion: member', $a, 'GET', $base . '/bank-rules', null, 200,
    static fn(array $v): bool => $v === ['rules' => []]);
$call('a line without a rule has no suggestion', 'GET', '/transactions/' . $line('l1') . '/suggestion', null, 200,
    static fn(array $v): bool => $v === ['suggestion' => null]);

$rent = ['name' => 'Rent', 'text' => 'imobiliaria são joão', 'direction' => 'out', 'categoryId' => $one['category'],
    'contactId' => $one['contact'], 'position' => 10];
$rule = $call('create a rule', 'POST', '/bank-rules', $rent, 201, static fn(array $v): bool => $v['name'] === 'Rent'
    && $v['text'] === 'imobiliaria são joão' && $v['active'] === true && $v['bankAccountId'] === null
    && $v['categoryId'] === $one['category'] && $v['contactId'] === $one['contact']);
$rulePath = '/bank-rules/' . $rule['id'];
$call('the suggestion names its rule', 'GET', '/transactions/' . $line('l1') . '/suggestion', null, 200,
    static fn(array $v): bool => $v['suggestion'] === ['ruleId' => $rule['id'], 'ruleName' => 'Rent',
        'categoryId' => $one['category'], 'categoryName' => 'Rent one',
        'contactId' => $one['contact'], 'contactName' => 'Landlord one', 'obligationId' => null]);
$call('the other direction has none', 'GET', '/transactions/' . $line('l4') . '/suggestion', null, 200,
    static fn(array $v): bool => $v['suggestion'] === null);

// The matching document: the only open bill of the contact with exactly this amount left.
$bill = static fn(string $label, int $amount): int => (int)$t->checkModule($label, $a, 'librefinance_obligations', 'POST',
    $base . '/obligations', ['kind' => 'payable', 'description' => $label, 'contactId' => $one['contact'],
        'amountMinor' => $amount, 'issuedOn' => '2026-11-01', 'dueOn' => '2026-11-10', 'reference' => bin2hex(random_bytes(6))], 201)['id'];
$bill('other amount', 140000);
$first = $bill('November rent', 150000);
$call('one bill fits and is suggested', 'GET', '/transactions/' . $line('l2') . '/suggestion', null, 200,
    static fn(array $v): bool => $v['suggestion']['obligationId'] === $first);
$bill('December rent', 150000);
$call('two bills fit: the person chooses', 'GET', '/transactions/' . $line('l2') . '/suggestion', null, 200,
    static fn(array $v): bool => $v['suggestion']['obligationId'] === null && $v['suggestion']['ruleName'] === 'Rent');

// Test on past movements: read-only, before saving.
$conditions = ['text' => 'IMOBILIARIA', 'direction' => 'any'];
$call('a draft is tried on past lines', 'POST', '/bank-rules/test', $conditions, 200,
    static fn(array $v): bool => $v['scanned'] === 4 && $v['matched'] === 3 && count($v['lines']) === 3
        && $v['lines'][0]['id'] === $line('l4') && $v['lines'][0]['reviewed'] === false);
$call('an amount range narrows it', 'POST', '/bank-rules/test', ['amountMin' => 1000, 'amountMax' => 2000], 200,
    static fn(array $v): bool => array_column($v['lines'], 'id') === [$line('l3')]);

// A person records with the suggestion; the rule changes later and the record does not.
$recorded = $call('record the line with the suggested category', 'POST', '/transactions/' . $line('l1') . '/record',
    ['kind' => 'entry', 'operationKey' => 'rule:' . $tag . '-one', 'categoryId' => $one['category'],
        'description' => 'October rent'], 201);
$facts = static fn(): array => [
    $t->check('journals snapshot', $a, 'GET', $base . '/journals', null, 200),
    $call('lines snapshot', 'GET', '/transactions', null, 200)['transactions'],
];
$before = $facts();
$call('a reviewed line gets no suggestion', 'GET', '/transactions/' . $line('l1') . '/suggestion', null, 200,
    static fn(array $v): bool => $v['suggestion'] === null);
$call('the test shows the category the line really got', 'POST', '/bank-rules/test', $conditions, 200,
    static fn(array $v): bool => ($v['lines'][2]['reviewed'] ?? null) === true && $v['lines'][2]['category'] === 'Rent one');
$call('change the rule', 'PUT', $rulePath, ['name' => 'Fees', 'text' => 'tarifa', 'contactId' => $one['contact']], 200,
    static fn(array $v): bool => $v['name'] === 'Fees' && $v['categoryId'] === null && $v['direction'] === 'any');
$t->record('changing a rule changes nothing recorded', $facts() === $before, 'same journals and lines');
$call('later suggestions follow the new rule', 'GET', '/transactions/' . $line('l3') . '/suggestion', null, 200,
    static fn(array $v): bool => $v['suggestion']['ruleName'] === 'Fees');

// Order and inactive rules.
$front = $call('a second rule tried first', 'POST', '/bank-rules', ['name' => 'First', 'amountMax' => 5000,
    'categoryId' => $one['category'], 'position' => 0], 201);
$call('give the first one a later place', 'PUT', $rulePath, ['name' => 'Fees', 'text' => 'tarifa',
    'contactId' => $one['contact'], 'position' => 5], 200);
$call('the first rule that fits wins', 'GET', '/transactions/' . $line('l3') . '/suggestion', null, 200,
    static fn(array $v): bool => $v['suggestion']['ruleName'] === 'First');
$call('pause it', 'PUT', '/bank-rules/' . $front['id'], ['name' => 'First', 'amountMax' => 5000,
    'categoryId' => $one['category'], 'active' => false], 200);
$call('an inactive rule suggests nothing', 'GET', '/transactions/' . $line('l3') . '/suggestion', null, 200,
    static fn(array $v): bool => $v['suggestion']['ruleName'] === 'Fees');

// Refusals.
$error = static fn(string $code): callable => static fn(array $v): bool => $v === ['error' => $code];
$call('a rule needs a condition', 'POST', '/bank-rules', ['name' => 'x', 'categoryId' => $one['category']], 422, $error('bank_rule_too_broad'));
$call('a rule needs a suggestion', 'POST', '/bank-rules', ['name' => 'x', 'text' => 'abc'], 422, $error('bank_rule_without_suggestion'));
$call('a rule needs a name', 'POST', '/bank-rules', ['text' => 'abc', 'categoryId' => $one['category']], 422, $error('invalid_bank_rule'));

// Another workspace of the same person: no reference crosses.
foreach (['categoryId' => $two['category'], 'contactId' => $two['contact']] as $field => $id) {
    $call('a rule cannot suggest the ' . $field . ' of another workspace', 'POST', '/bank-rules',
        ['name' => 'x', 'text' => 'abc', $field => $id], 404);
}
$call('a rule cannot watch the account of another workspace', 'POST', '/bank-rules',
    ['name' => 'x', 'text' => 'abc', 'categoryId' => $one['category'], 'bankAccountId' => $two['bank']], 404);
$call('another workspace lists none of these rules', 'GET', '/bank-rules', null, 200,
    static fn(array $v): bool => $v['rules'] === [], $a, $two['base']);
$call('a rule cannot be changed through another workspace', 'PUT', $rulePath,
    ['name' => 'x', 'text' => 'abc', 'categoryId' => $two['category']], 404, $error('bank_rule_not_found'), $a, $two['base']);
$call('nor deleted', 'DELETE', $rulePath, null, 404, $error('bank_rule_not_found'), $a, $two['base']);
$call('a line is not read through another workspace', 'GET', '/transactions/' . $line('l3') . '/suggestion', null, 404,
    null, $a, $two['base']);

// Someone outside, then a viewer.
foreach ([['GET', '/bank-rules', null], ['POST', '/bank-rules', $rent], ['PUT', $rulePath, $rent], ['DELETE', $rulePath, null],
    ['POST', '/bank-rules/test', $conditions], ['GET', '/transactions/' . $line('l3') . '/suggestion', null]] as [$method, $path, $data]) {
    $call('outsider: ' . $method . ' ' . preg_replace('/\d+/', 'N', $path), $method, $path, $data, 404, $error('space_not_found'), $b);
}
$t->check('add a viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$call('a viewer reads the rules', 'GET', '/bank-rules', null, 200, static fn(array $v): bool => count($v['rules']) === 2, $b);
$call('a viewer cannot create one', 'POST', '/bank-rules', $rent, 403, null, $b);
$call('a viewer cannot delete one', 'DELETE', $rulePath, null, 403, null, $b);

$before = $facts();
$call('delete a rule', 'DELETE', $rulePath, null, 200, static fn(array $v): bool => $v['deleted'] === true);
$call('it suggests nothing any more', 'GET', '/transactions/' . $line('l3') . '/suggestion', null, 200,
    static fn(array $v): bool => $v['suggestion'] === null);
$t->record('deleting a rule changes nothing recorded', $facts() === $before, 'same journals and lines');
$t->finish();
