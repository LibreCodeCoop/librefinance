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
$tag = bin2hex(random_bytes(6));
$space = $t->check('create isolated contact profile workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic contact profile ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . $space['id'];
$name = 'Synthetic buyer ' . $tag;
$payload = ['name' => $name, 'kind' => 'both'];
$profile = [
    'contactPerson' => 'Synthetic person', 'phone' => '+55 21 0000-0000',
    'website' => 'https://example.invalid/',
    'billingAddress' => ['line1' => 'Rua Exemplo, 10', 'line2' => '  Sala  3',
        'city' => 'São José', 'region' => 'RJ', 'postalCode' => '00123-000', 'country' => 'BR'],
    'shippingAddress' => ['line1' => 'Synthetic street', 'line2' => null,
        'city' => 'Lisboa', 'region' => null, 'postalCode' => '0000-000', 'country' => 'PT'],
];
$contact = $t->check('create separate billing and shipping profile', $a, 'POST', $base . '/contacts',
    [...$payload, 'profile' => $profile], 201, static fn(array $v): bool => $v['profile'] === $profile);
$id = (int)$contact['id'];
$path = $base . '/contacts/' . $id;
$legacy = $t->check('similar name with distinct stable identity and missing profile', $a, 'POST', $base . '/contacts',
    $payload, 201, static fn(array $v): bool => $v['id'] !== $id && $v['profile']['phone'] === null
        && $v['profile']['billingAddress']['country'] === null && $v['profile']['shippingAddress']['line1'] === null);
$read = static function() use ($t, $a, $base, $id): array {
    $result = $t->request($a, 'GET', $base . '/contacts');
    return array_values(array_filter($result['body']['contacts'], static fn(array $v): bool => $v['id'] === $id))[0];
};
$t->record('authorized read preserves original profile', $read()['profile'] === $profile, 'same nested data');
$app = 'librefinance_invoicing';
$inv = $t->checkModule('create invoice using stable party ID', $a, $app, 'POST', $base . '/invoices',
    ['number' => 'PROFILE-' . strtoupper($tag), 'kind' => 'invoice', 'contactId' => $id,
        'issueOn' => '2026-11-20', 'dueOn' => '2026-12-20', 'country' => 'BR',
        'lines' => [['description' => 'Synthetic service', 'quantity' => 1, 'unitPriceMinor' => 10000]]], 201);
$invoicePath = $base . '/invoices/' . $inv['id'];
$t->checkModule('issue before modifying the party profile', $a, $app, 'POST', $invoicePath . '/issue', null, 200);
$issued = $t->requestModule($a, $app, 'GET', $invoicePath);
$t->check('legacy update omits profile and retains existing fields', $a, 'PUT', $path, $payload, 200,
    static fn(array $v): bool => $v['profile'] === $profile);
$before = $read();
foreach ([
    ['phone' => 4], ['website' => 'javascript:alert(1)'], ['billingAddress' => ['country' => 'ZZ']],
    ['shippingAddress' => ['line1' => str_repeat('á', 256)]], ['unexpected' => 'x'],
] as $i => $invalid) {
    $t->check('invalid profile ' . $i . ' rejected', $a, 'PUT', $path,
        [...$payload, 'profile' => $invalid], 422,
        static fn(array $v): bool => $v['error'] === 'invalid_contact_profile');
}
$t->record('rejected edits preserve contact data', $before === $read(), 'unchanged record');
$t->check('cross-workspace read denied', $b, 'GET', $base . '/contacts', null, 404);
$t->check('cross-workspace write denied', $b, 'PUT', $path, [...$payload, 'profile' => ['phone' => '123']], 404);
$other = $t->check('create different workspace', $b, 'POST', '/spaces',
    ['name' => 'Synthetic unrelated profile', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$t->check('foreign contact cannot be updated from own workspace', $b, 'PUT',
    '/spaces/' . $other['id'] . '/contacts/' . $id, [...$payload, 'profile' => ['phone' => '123']], 404);
$changed = $profile;
$changed['billingAddress']['city'] = 'Rio de Janeiro';
$changed['phone'] = null;
$t->check('partial nested edit does not overwrite other fields', $a, 'PUT', $path,
    [...$payload, 'profile' => ['phone' => null, 'billingAddress' => ['city' => 'Rio de Janeiro']]], 200,
    static fn(array $v): bool => $v['profile'] === $changed);
$t->check('archive with unchanged historical party reference', $a, 'PUT', $path, [...$payload, 'active' => false], 200,
    static fn(array $v): bool => $v['active'] === false && $v['profile'] === $changed);
$t->check('profile edit without active does not restore archived record', $a, 'PUT', $path,
    [...$payload, 'profile' => ['phone' => null]], 200,
    static fn(array $v): bool => $v['active'] === false && $v['profile'] === $changed);
$t->record('archive state persists in list after profile edit', $read()['active'] === false, 'unchanged lifecycle');
$t->record('issued evidence and financial facts unchanged', $issued === $t->requestModule($a, $app, 'GET', $invoicePath),
    'exact issued invoice response');
$t->check('a contact starts without a Nextcloud account', $a, 'GET', $base . '/contacts', null, 200,
    static fn(array $v): bool => array_key_exists('user_id', $v['contacts'][0]) && $v['contacts'][0]['user_id'] === null);
$t->check('an unknown Nextcloud account is refused', $a, 'PUT', $path, [...$payload, 'userId' => 'missing-' . $tag], 404,
    static fn(array $v): bool => ($v['error'] ?? null) === 'user_not_found');
$t->check('link the contact to its Nextcloud account', $a, 'PUT', $path, [...$payload, 'userId' => $b, 'active' => true], 200,
    static fn(array $v): bool => $v['user_id'] === $b);
$t->check('the linked account sees the contact in the portal', $b, 'GET', '/portal', null, 200,
    static fn(array $v): bool => in_array($id, array_column($v['grants'], 'contactId'), true));
$t->check('the linked account still cannot read the workspace', $b, 'GET', $base . '/contacts', null, 404);
$grants = $t->check('the access is listed in the portal settings', $a, 'GET', $base . '/portal-grants', null, 200,
    static fn(array $v): bool => array_column($v['grants'], 'uid') === [$b] && $v['grants'][0]['accountEnabled'] === true
        && $v['grants'][0]['contactActive'] === true && $v['grants'][0]['contactKind'] === $payload['kind']);
$t->check('revoke the access only', $a, 'DELETE', $base . '/portal-grants/' . $grants['grants'][0]['id'], null, 200);
$t->check('saving the same account keeps the access revoked', $a, 'PUT', $path, [...$payload, 'userId' => $b], 200);
$t->check('no access came back', $a, 'GET', $base . '/portal-grants', null, 200,
    static fn(array $v): bool => $v['grants'] === []);
$t->check('change the account', $a, 'PUT', $path, [...$payload, 'userId' => $a], 200);
$t->check('change the account back', $a, 'PUT', $path, [...$payload, 'userId' => $b], 200);
$t->check('only the current account has access', $a, 'GET', $base . '/portal-grants', null, 200,
    static fn(array $v): bool => array_column($v['grants'], 'uid') === [$b]);
$t->check('an update without the account keeps the link', $a, 'PUT', $path, $payload, 200,
    static fn(array $v): bool => $v['user_id'] === $b);
$t->check('the list brings the linked account', $a, 'GET', $base . '/contacts', null, 200,
    static fn(array $v): bool => $v['contacts'][0]['user_id'] === $b);
$t->check('an empty account removes the link', $a, 'PUT', $path, [...$payload, 'userId' => '', 'active' => false], 200,
    static fn(array $v): bool => $v['user_id'] === null);
$t->check('the account without a contact leaves the portal', $b, 'GET', '/portal', null, 200,
    static fn(array $v): bool => !in_array($id, array_column($v['grants'], 'contactId'), true));
$t->check('viewer access', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('viewer reads archived profile', $b, 'GET', $base . '/contacts', null, 200,
    static fn(array $v): bool => $v['contacts'][0]['id'] === $id && !$v['contacts'][0]['active']
        && $v['contacts'][0]['profile'] === $changed);
$t->check('viewer cannot modify profile', $b, 'PUT', $path, [...$payload, 'profile' => ['phone' => '123']], 403);
$t->check('restore and clear shipping explicitly', $a, 'PUT', $path,
    [...$payload, 'active' => true, 'profile' => ['shippingAddress' => null]], 200,
    static fn(array $v): bool => $v['active'] && $v['profile']['billingAddress'] === $changed['billingAddress']
        && count(array_filter($v['profile']['shippingAddress'], static fn($v) => $v !== null)) === 0);
$t->check('revoke viewer', $a, 'DELETE', $base . '/members/' . $b, null, 200);
$t->check('revoked viewer cannot read profiles', $b, 'GET', $base . '/contacts', null, 404);
// List filters: kind, status, linked account, complete address and CPF/CNPJ.
$filterSpace = $t->check('create isolated contact filter workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic contact filters ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$fBase = '/spaces/' . $filterSpace['id'] . '/contacts';
$full = ['line1' => 'Rua Exemplo, 1', 'city' => 'Rio de Janeiro', 'region' => 'RJ', 'postalCode' => '20000-000'];
$made = [];
foreach ([
    'customer-cpf' => ['kind' => 'customer', 'taxId' => '000.000.000-00', 'profile' => ['billingAddress' => $full]],
    'vendor-cnpj' => ['kind' => 'vendor', 'taxId' => '00000000000000'],
    'both-cnpj' => ['kind' => 'both', 'taxId' => '00.000.000/0000-00', 'userId' => $b],
    'payee-cpf' => ['kind' => 'payee', 'taxId' => '00000000000',
        'profile' => ['billingAddress' => [...$full, 'postalCode' => null]]],
    'customer-other' => ['kind' => 'customer', 'taxId' => 'PT-000000000'],
] as $key => $fields) {
    $made[$key] = (int)$t->check('create filter contact ' . $key, $a, 'POST', $fBase,
        ['name' => 'Synthetic ' . $key . ' ' . $tag, ...$fields], 201)['id'];
}
// A new contact is always active; archiving is an edit.
$t->check('archive filter contact payee-cpf', $a, 'PUT', $fBase . '/' . $made['payee-cpf'],
    ['name' => 'Synthetic payee-cpf ' . $tag, 'kind' => 'payee', 'taxId' => '00000000000', 'active' => false], 200,
    static fn(array $v): bool => $v['active'] === false);
$filtered = static function(string $label, string $query, array $expected) use ($t, $a, $fBase, $made): void {
    $want = array_map(static fn(string $key): int => $made[$key], $expected);
    sort($want);
    $t->check('filter ' . $label, $a, 'GET', $fBase . '?' . $query, null, 200,
        static function(array $v) use ($want): bool {
            $ids = array_column($v['contacts'], 'id');
            sort($ids);
            return $ids === $want;
        });
};
$filtered('without filters lists everyone', 'kind=all&status=all', array_keys($made));
$filtered('customers include customer and supplier', 'kind=customer', ['customer-cpf', 'both-cnpj', 'customer-other']);
$filtered('suppliers include customer and supplier', 'kind=vendor', ['vendor-cnpj', 'both-cnpj']);
$filtered('payees', 'kind=payee', ['payee-cpf']);
$filtered('archived', 'status=archived', ['payee-cpf']);
$filtered('active', 'status=active', ['customer-cpf', 'vendor-cnpj', 'both-cnpj', 'customer-other']);
$filtered('linked account', 'account=linked', ['both-cnpj']);
$filtered('without account', 'account=unlinked', ['customer-cpf', 'vendor-cnpj', 'payee-cpf', 'customer-other']);
$filtered('complete address', 'address=complete', ['customer-cpf']);
$filtered('incomplete address', 'address=incomplete', ['vendor-cnpj', 'both-cnpj', 'payee-cpf', 'customer-other']);
$filtered('CPF, plain or punctuated', 'document=cpf', ['customer-cpf', 'payee-cpf']);
$filtered('CNPJ, plain or punctuated', 'document=cnpj', ['vendor-cnpj', 'both-cnpj']);
$filtered('filters combine with each other and the search', 'kind=customer&document=cnpj&search=both', ['both-cnpj']);
$filtered('type is not customer', 'kind=customer&exclude=kind', ['vendor-cnpj', 'payee-cpf']);
$t->check('only the type filter can be inverted', $a, 'GET', $fBase . '?status=active&exclude=status', null, 422,
    static fn(array $v): bool => ($v['error'] ?? '') === 'invalid_contact_filter');
// Server-side order: the whole list sorted, and a later page from (key, id).
$ordered = static function(string $label, string $query, array $expected) use ($t, $a, $fBase, $made): void {
    $want = array_map(static fn(string $key): int => $made[$key], $expected);
    $t->check('order ' . $label, $a, 'GET', $fBase . '?' . $query, null, 200,
        static fn(array $v): bool => array_column($v['contacts'], 'id') === $want);
};
$byName = ['both-cnpj', 'customer-cpf', 'customer-other', 'payee-cpf', 'vendor-cnpj'];
$ordered('by name', 'order=name_asc', $byName);
$ordered('by name, descending', 'order=name_desc', array_reverse($byName));
$ordered('by name after a cursor', 'order=name_asc&afterId=' . $made['customer-cpf'] . '&afterKey='
    . rawurlencode(strtolower('Synthetic customer-cpf ' . $tag)), ['customer-other', 'payee-cpf', 'vendor-cnpj']);
$ordered('by type, then id', 'order=kind_asc', ['both-cnpj', 'customer-cpf', 'customer-other', 'payee-cpf', 'vendor-cnpj']);
// Archived contacts first when ascending, then by id.
$ordered('by status', 'order=active_asc', ['payee-cpf', 'customer-cpf', 'vendor-cnpj', 'both-cnpj', 'customer-other']);
$ordered('by status, descending', 'order=active_desc',
    ['customer-other', 'both-cnpj', 'vendor-cnpj', 'customer-cpf', 'payee-cpf']);
$ordered('by status after a cursor', 'order=active_asc&afterId=' . $made['payee-cpf'] . '&afterKey=0',
    ['customer-cpf', 'vendor-cnpj', 'both-cnpj', 'customer-other']);
// Contacts without a billing city come first.
$ordered('by city', 'order=city_asc', ['vendor-cnpj', 'both-cnpj', 'customer-other', 'customer-cpf', 'payee-cpf']);
$t->check('order by email lists every contact', $a, 'GET', $fBase . '?order=email_desc', null, 200,
    static fn(array $v): bool => count($v['contacts']) === 5 && $v['nextAfterKey'] === null);
$t->check('order by identification lists every contact', $a, 'GET', $fBase . '?order=tax_id_asc', null, 200,
    static fn(array $v): bool => count($v['contacts']) === 5 && $v['nextAfterKey'] === null);
$t->check('a status cursor is 0 or 1', $a, 'GET', $fBase . '?order=active_asc&afterId=1&afterKey=2', null, 422,
    static fn(array $v): bool => ($v['error'] ?? '') === 'invalid_cursor');
$t->check('an unknown order is refused', $a, 'GET', $fBase . '?order=phone_asc', null, 422,
    static fn(array $v): bool => ($v['error'] ?? '') === 'invalid_contact_filter');
$t->check('an unknown filter value is refused', $a, 'GET', $fBase . '?document=passport', null, 422,
    static fn(array $v): bool => ($v['error'] ?? '') === 'invalid_contact_filter');
$t->finish();
