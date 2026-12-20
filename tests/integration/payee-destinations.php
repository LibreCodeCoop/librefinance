<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Payment destinations of contacts over HTTP (synthetic only): validation and normalization, the single
// preferred destination, archive, masking without payees.read, role gates, workspace isolation, the audit
// trail and the optional bank check without a capable provider. No bank is ever called.
require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(4));
$space = $t->check('payee destinations isolated space', $a, 'POST', '/spaces',
    ['name' => 'Payee test ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . (int)$space['id'];
$contact = $t->check('create synthetic member', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic member ' . $tag, 'kind' => 'vendor', 'taxId' => '529.982.247-25'], 201);
$cid = (int)$contact['id'];
$url = $base . '/contacts/' . $cid . '/payment-destinations';
$account = ['method' => 'ted', 'bankCode' => '756', 'ispb' => '02038232', 'branch' => '0001',
    'account' => '12345678', 'accountDigit' => '9', 'accountType' => 'checking',
    'holderName' => 'Synthetic member', 'holderTaxId' => '529.982.247-25'];

$t->check('a new contact has no destination', $a, 'GET', $url, null, 200,
    static fn(array $v): bool => $v['destinations'] === [] && $v['full'] === true && $v['canManage'] === true);
$t->check('invalid Pix key is rejected', $a, 'POST', $url,
    ['method' => 'pix_key', 'keyType' => 'cpf', 'pixKey' => '529.982.247-24'], 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_pix_key');
$t->check('bank account without holder tax id is rejected', $a, 'POST', $url,
    array_replace($account, ['holderTaxId' => null]), 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_payment_destination');
$t->check('unknown method is rejected', $a, 'POST', $url, ['method' => 'boleto'], 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_payment_destination');
$key = $t->check('first destination: Pix key typed with punctuation', $a, 'POST', $url,
    ['method' => 'pix_key', 'keyType' => 'cpf', 'pixKey' => '529.982.247-25'], 201,
    static fn(array $v): bool => $v['pixKey'] === '52998224725' && $v['preferred'] === true
        && $v['masked'] === '***.982.247-**' && $v['source'] === 'manual' && $v['verification'] === null
        && $v['createdBy'] === 'lfmaintestA' && $v['archivedAt'] === null);
$kid = (int)$key['id'];
$t->check('the same key again is a duplicate', $a, 'POST', $url,
    ['method' => 'pix_key', 'keyType' => 'cpf', 'pixKey' => '52998224725'], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'payee_destination_duplicate');
$ted = $t->check('second destination: bank account, not preferred', $a, 'POST', $url, $account, 201,
    static fn(array $v): bool => $v['preferred'] === false && $v['account'] === '12345678'
        && $v['holderTaxId'] === '52998224725' && $v['masked'] === '756 ag 0001 cc ****5678-9');
$tid = (int)$ted['id'];
$t->check('preferring the account', $a, 'POST', $url . '/' . $tid . '/preferred', null, 200,
    static fn(array $v): bool => $v['preferred'] === true);
$t->check('exactly one preferred destination, listed first', $a, 'GET', $url, null, 200,
    static fn(array $v): bool => count($v['destinations']) === 2 && $v['destinations'][0]['id'] === $tid
        && count(array_filter(array_column($v['destinations'], 'preferred'))) === 1);
$t->check('a third destination created as preferred takes over', $a, 'POST', $url,
    ['method' => 'pix_key', 'keyType' => 'email', 'pixKey' => 'Member.' . $tag . '@Example.org', 'preferred' => true], 201,
    static fn(array $v): bool => $v['preferred'] === true && $v['pixKey'] === 'member.' . $tag . '@example.org');
$t->check('still exactly one preferred', $a, 'GET', $url, null, 200,
    static fn(array $v): bool => count($v['destinations']) === 3
        && count(array_filter(array_column($v['destinations'], 'preferred'))) === 1);
$t->check('changing the account keeps it and updates the number', $a, 'PUT', $url . '/' . $tid,
    array_replace($account, ['account' => '87654321']), 200,
    static fn(array $v): bool => $v['account'] === '87654321' && $v['verification'] === null);
$t->check('an update cannot turn it into a duplicate', $a, 'PUT', $url . '/' . $tid,
    ['method' => 'pix_key', 'keyType' => 'cpf', 'pixKey' => '52998224725'], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'payee_destination_duplicate');
$t->check('an account cannot be verified by a bank', $a, 'POST', $url . '/' . $tid . '/verify', null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'payment_capability_unsupported');
$t->check('without a bank that can look keys up, verification is unsupported', $a, 'POST',
    $url . '/' . $kid . '/verify', null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'payment_capability_unsupported');
$t->check('archiving the account', $a, 'DELETE', $url . '/' . $tid, null, 200,
    static fn(array $v): bool => $v['archivedAt'] !== null && $v['preferred'] === false);
$t->check('archiving twice changes nothing', $a, 'DELETE', $url . '/' . $tid, null, 200);
$t->check('an archived destination cannot be preferred', $a, 'POST', $url . '/' . $tid . '/preferred', null, 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'payee_destination_archived');
$t->check('an archived destination cannot be changed', $a, 'PUT', $url . '/' . $tid, $account, 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'payee_destination_archived');
$t->check('archived destinations are hidden by default', $a, 'GET', $url, null, 200,
    static fn(array $v): bool => count($v['destinations']) === 2 && !in_array($tid, array_column($v['destinations'], 'id'), true));
$t->check('and listed on request, preferred first and archived last', $a, 'GET', $url . '?includeArchived=1', null, 200,
    static fn(array $v): bool => count($v['destinations']) === 3 && $v['destinations'][0]['preferred'] === true
        && $v['destinations'][2]['id'] === $tid && $v['destinations'][2]['archivedAt'] !== null);
$t->check('an unknown destination is not found', $a, 'POST', $url . '/999999999/preferred', null, 404,
    static fn(array $v): bool => ($v['error'] ?? null) === 'payee_destination_not_found');
$t->check('an unknown contact is not found', $a, 'GET', $base . '/contacts/999999999/payment-destinations', null, 404,
    static fn(array $v): bool => ($v['error'] ?? null) === 'contact_not_found');

// Workspace isolation: a destination is reached only through its own workspace and contact.
$other = $t->check('second isolated space', $a, 'POST', '/spaces',
    ['name' => 'Payee isolation ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$otherBase = '/spaces/' . (int)$other['id'];
$t->check('the contact is not visible from another workspace', $a, 'GET',
    $otherBase . '/contacts/' . $cid . '/payment-destinations', null, 404);
$otherContact = (int)$t->check('contact of the other space', $a, 'POST', $otherBase . '/contacts',
    ['name' => 'Other member ' . $tag, 'kind' => 'vendor'], 201)['id'];
$t->check('a destination is not reachable through another contact', $a, 'POST',
    $otherBase . '/contacts/' . $otherContact . '/payment-destinations/' . $kid . '/preferred', null, 404);
$t->check('stranger cannot list destinations', $b, 'GET', $url, null, 404);
$t->check('stranger cannot add destinations', $b, 'POST', $url, ['method' => 'pix_key', 'keyType' => 'cpf', 'pixKey' => '52998224725'], 404);

// Roles: a viewer sees masked values only and changes nothing; an operator sees everything.
$t->check('grant viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('viewer sees masked destinations', $b, 'GET', $url, null, 200,
    static function (array $v): bool {
        $json = json_encode($v);
        return $v['full'] === false && $v['canManage'] === false && count($v['destinations']) === 2
            && array_unique(array_column($v['destinations'], 'pixKey')) === [null]
            && !str_contains((string)$json, '52998224725') && str_contains((string)$json, '***.982.247-**');
    });
$t->check('viewer cannot add', $b, 'POST', $url, ['method' => 'pix_key', 'keyType' => 'evp',
    'pixKey' => '123e4567-e89b-42d3-a456-426614174000'], 403,
    static fn(array $v): bool => ($v['error'] ?? null) === 'permission_denied');
$t->check('viewer cannot prefer', $b, 'POST', $url . '/' . $kid . '/preferred', null, 403);
$t->check('viewer cannot archive', $b, 'DELETE', $url . '/' . $kid, null, 403);
$t->check('viewer cannot verify', $b, 'POST', $url . '/' . $kid . '/verify', null, 403);
$t->check('make operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->check('operator sees full destinations but cannot manage', $b, 'GET', $url, null, 200,
    static fn(array $v): bool => $v['full'] === true && $v['canManage'] === false
        && in_array('52998224725', array_column($v['destinations'], 'pixKey'), true));
$t->check('operator cannot change a destination', $b, 'PUT', $url . '/' . $kid,
    ['method' => 'pix_key', 'keyType' => 'cpf', 'pixKey' => '11144477735'], 403);
$t->check('revoke member', $a, 'DELETE', $base . '/members/' . $b, null, 200);

// The audit rows and the bank check itself are covered by domains/banking-payee-verify.php.
$t->check('a key change stores the normalized key', $a, 'PUT', $url . '/' . $kid,
    ['method' => 'pix_key', 'keyType' => 'cpf', 'pixKey' => '111.444.777-35'], 200,
    static fn(array $v): bool => $v['pixKey'] === '11144477735' && $v['verification'] === null);
$t->finish();
