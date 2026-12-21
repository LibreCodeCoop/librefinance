<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// "Meus dados de pagamento" (synthetic only): a portal account keeps the payment details of the one contact it
// was granted, masked, and the finance team confirms or rejects them. Scoping: another contact, another
// workspace, an unknown contact, a member without a grant and a revoked grant are all refused. No bank is called.
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(4));
$cpf = '52998224725';
$other = '11144477735';
$db = \OC::$server->get(\OCP\IDBConnection::class);
$code = static fn(string $expected): \Closure => static fn(array $r): bool => ($r['error'] ?? null) === $expected;

$space = $t->check('portal payee space', $a, 'POST', '/spaces',
    ['name' => 'Portal payees ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$id = (int)$space['id'];
$base = '/spaces/' . $id;
$member = (int)$t->check('a cooperative member', $a, 'POST', $base . '/contacts',
    ['name' => 'Cooperada sintetica ' . $tag, 'kind' => 'vendor', 'taxId' => '529.982.247-25'], 201)['id'];
$neighbour = (int)$t->check('another member of the same workspace', $a, 'POST', $base . '/contacts',
    ['name' => 'Outro cooperado ' . $tag, 'kind' => 'vendor', 'taxId' => '111.444.777-35'], 201)['id'];
$staff = $base . '/contacts/' . $member . '/payment-destinations';
$mine = '/portal/spaces/' . $id . '/contacts/' . $member . '/payment-destinations';
$theirs = '/portal/spaces/' . $id . '/contacts/' . $neighbour . '/payment-destinations';
$finance = (int)$t->check('the finance team enters a Pix key', $a, 'POST', $staff,
    ['method' => 'pix_key', 'keyType' => 'cpf', 'pixKey' => $cpf], 201,
    static fn(array $r): bool => $r['preferred'] === true && $r['status'] === 'confirmed')['id'];
$neighbourKey = (int)$t->check('and a Pix key of the other member', $a, 'POST', $base . '/contacts/' . $neighbour
    . '/payment-destinations', ['method' => 'pix_key', 'keyType' => 'cpf', 'pixKey' => $other], 201)['id'];
$account = ['method' => 'ted', 'bankCode' => '756', 'ispb' => '02038232', 'branch' => '0001', 'account' => '98765432',
    'accountDigit' => '1', 'accountType' => 'checking', 'holderName' => 'Cooperada sintetica', 'holderTaxId' => '529.982.247-25'];

// --- scoping ---
$t->check('without a grant the payment details are not found', $b, 'GET', $mine, null, 404, $code('portal_grant_not_found'));
$t->check('without a grant nothing can be sent', $b, 'POST', $mine, $account, 404, $code('portal_grant_not_found'));
$t->check('a workspace member without a grant gets no portal view either', $a, 'GET', $mine, null, 404,
    $code('portal_grant_not_found'));
$t->check('grant the portal of one member', $a, 'POST', $base . '/portal-grants', ['uid' => $b, 'contactId' => $member], 201);
$t->check('another contact of the workspace stays out of reach', $b, 'GET', $theirs, null, 404, $code('portal_grant_not_found'));
$t->check('nothing can be sent for another contact', $b, 'POST', $theirs,
    array_replace($account, ['holderTaxId' => $other]), 404, $code('portal_grant_not_found'));
$t->check('another contact\'s destination cannot be preferred', $b, 'POST', $theirs . '/' . $neighbourKey . '/preferred', null,
    404, $code('portal_grant_not_found'));
$t->check('another contact\'s destination cannot be preferred through the granted contact', $b, 'POST',
    $mine . '/' . $neighbourKey . '/preferred', null, 404, $code('payee_destination_not_found'));
$t->check('another contact\'s destination cannot be archived through the granted contact', $b, 'DELETE',
    $mine . '/' . $neighbourKey, null, 404, $code('payee_destination_not_found'));
$t->check('an unknown contact is not found', $b, 'GET', '/portal/spaces/' . $id . '/contacts/999999999/payment-destinations',
    null, 404, $code('portal_grant_not_found'));
$foreign = $t->check('a second workspace', $a, 'POST', '/spaces',
    ['name' => 'Portal payees foreign ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$t->check('the granted contact is not reachable through another workspace', $b, 'GET',
    '/portal/spaces/' . (int)$foreign['id'] . '/contacts/' . $member . '/payment-destinations', null, 404,
    $code('portal_grant_not_found'));
$t->check('the grant opens no workspace endpoint', $b, 'GET', $staff, null, 404, $code('space_not_found'));
$t->check('nor the confirmation list', $b, 'GET', $base . '/payment-destinations/pending', null, 404, $code('space_not_found'));

// --- the member's view: masked, with status ---
$t->check('the member sees the finance team\'s key masked and confirmed', $b, 'GET', $mine, null, 200,
    static function (array $r) use ($finance, $cpf): bool {
        $d = $r['destinations'][0] ?? [];
        return count($r['destinations']) === 1 && $d['id'] === $finance && $d['masked'] === '***.982.247-**'
            && $d['status'] === 'confirmed' && $d['preferred'] === true && $d['sentByMember'] === false
            && !array_key_exists('pixKey', $d) && !str_contains((string)json_encode($r), $cpf) && $r['maxPending'] === 5;
    });

// --- sending ---
$t->check('an account of someone else is refused', $b, 'POST', $mine, array_replace($account, ['holderTaxId' => $other]), 422,
    $code('payee_holder_tax_id_mismatch'));
$t->check('a CPF key of someone else is refused', $b, 'POST', $mine,
    ['method' => 'pix_key', 'keyType' => 'cpf', 'pixKey' => $other], 422, $code('payee_holder_tax_id_mismatch'));
$t->check('invalid bank data is refused', $b, 'POST', $mine, array_replace($account, ['branch' => 'abc']), 422,
    $code('invalid_payment_destination'));
$t->check('the key the finance team already has is a duplicate', $b, 'POST', $mine,
    ['method' => 'pix_key', 'keyType' => 'cpf', 'pixKey' => '529.982.247-25'], 409, $code('payee_destination_duplicate'));
$sent = $t->check('the member sends an account to be paid with', $b, 'POST', $mine, $account + ['preferred' => true], 201,
    static fn(array $r): bool => $r['status'] === 'pending' && $r['preferred'] === false && $r['preferenceRequested'] === true
        && $r['sentByMember'] === true && $r['masked'] === '756 ag 0001 cc ****5432-1'
        && !str_contains((string)json_encode($r), '98765432') && !str_contains((string)json_encode($r), '52998224725'));
$sentId = (int)$sent['id'];
$t->check('the same account again is a duplicate', $b, 'POST', $mine, $account, 409, $code('payee_destination_duplicate'));
$email = (int)$t->check('and an e-mail key', $b, 'POST', $mine,
    ['method' => 'pix_key', 'keyType' => 'email', 'pixKey' => 'Cooperada.' . $tag . '@Example.org'], 201,
    static fn(array $r): bool => $r['status'] === 'pending' && $r['preferenceRequested'] === false)['id'];
$t->check('the finance key stays preferred while nothing is confirmed', $b, 'GET', $mine, null, 200,
    static fn(array $r): bool => $r['destinations'][0]['id'] === $finance && count($r['destinations']) === 3
        && count(array_filter(array_column($r['destinations'], 'preferred'))) === 1);
$t->check('the finance team\'s details are not the member\'s to archive', $b, 'DELETE', $mine . '/' . $finance, null, 409,
    $code('portal_destination_read_only'));
$audit = static function (int $destinationId, string $action) use ($db, $id): ?string {
    $q = $db->getQueryBuilder();
    $q->select('actor_uid')->from('lf_audit')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->eq('entity', $q->createNamedParameter('payee_destination')))
        ->andWhere($q->expr()->eq('entity_id', $q->createNamedParameter($destinationId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->eq('action', $q->createNamedParameter($action)));
    $uid = $q->executeQuery()->fetchOne();
    return $uid === false ? null : (string)$uid;
};
$t->record('sending is audited in the name of the portal account', $audit($sentId, 'payee_destination.portal_created') === $b
    && $audit($sentId, 'payee_destination.preference_requested') === $b, 'audit');

// --- the finance team ---
$t->check('the contact screen shows the member\'s details waiting, in full', $a, 'GET', $staff, null, 200,
    static function (array $r) use ($sentId, $b): bool {
        foreach ($r['destinations'] as $d) {
            if ($d['id'] === $sentId) {
                return $d['status'] === 'pending' && $d['source'] === 'portal' && $d['createdBy'] === $b
                    && $d['account'] === '98765432' && $d['preferenceRequested'] === true && $d['confirmedAt'] === null;
            }
        }
        return false;
    });
$t->check('the confirmation list shows both, oldest first', $a, 'GET', $base . '/payment-destinations/pending', null, 200,
    static fn(array $r): bool => array_column(array_column($r['destinations'], 'destination'), 'id') === [$sentId, $email]
        && $r['destinations'][0]['contactName'] === 'Cooperada sintetica ' . $tag && $r['canManage'] === true);
$t->check('unconfirmed details cannot be preferred by the finance team', $a, 'POST', $staff . '/' . $sentId . '/preferred', null,
    409, $code('payee_destination_unconfirmed'));
$t->check('a rejection needs a reason', $a, 'POST', $staff . '/' . $email . '/reject', ['reason' => '  '], 422,
    $code('payee_rejection_reason_invalid'));
$t->check('make the portal account a viewer of the workspace', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('a viewer cannot read the confirmation list', $b, 'GET', $base . '/payment-destinations/pending', null, 403,
    $code('permission_denied'));
$t->check('a viewer cannot confirm', $b, 'POST', $staff . '/' . $sentId . '/confirm', null, 403, $code('permission_denied'));
$t->check('a viewer cannot reject', $b, 'POST', $staff . '/' . $sentId . '/reject', ['reason' => 'x'], 403, $code('permission_denied'));
$t->check('make the portal account an operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->check('an operator reads the confirmation list but cannot manage it', $b, 'GET', $base . '/payment-destinations/pending',
    null, 200, static fn(array $r): bool => count($r['destinations']) === 2 && $r['canManage'] === false);
$t->check('an operator cannot confirm', $b, 'POST', $staff . '/' . $sentId . '/confirm', null, 403, $code('permission_denied'));
$t->check('remove the membership again', $a, 'DELETE', $base . '/members/' . $b, null, 200);
$t->check('a non-member cannot confirm', $b, 'POST', $staff . '/' . $sentId . '/confirm', null, 404, $code('space_not_found'));
$t->check('the finance team rejects the e-mail key', $a, 'POST', $staff . '/' . $email . '/reject',
    ['reason' => 'Chave nao encontrada'], 200, static fn(array $r): bool => $r['status'] === 'rejected'
        && $r['archivedAt'] !== null && $r['rejectedBy'] === $a && $r['rejectionReason'] === 'Chave nao encontrada');
$t->check('a rejected key cannot be rejected again', $a, 'POST', $staff . '/' . $email . '/reject', ['reason' => 'x'], 409,
    $code('payee_destination_archived'));
$t->check('the finance team\'s own details are not rejected', $a, 'POST', $staff . '/' . $finance . '/reject', ['reason' => 'x'],
    409, $code('payee_destination_not_pending'));
$t->check('the finance team confirms the account', $a, 'POST', $staff . '/' . $sentId . '/confirm', null, 200,
    static fn(array $r): bool => $r['status'] === 'confirmed' && $r['confirmedBy'] === $a && $r['preferred'] === true
        && $r['preferenceRequested'] === false);
$t->check('confirming again changes nothing', $a, 'POST', $staff . '/' . $sentId . '/confirm', null, 200,
    static fn(array $r): bool => $r['confirmedBy'] === $a && $r['preferred'] === true);
$t->record('confirming and rejecting are audited in the name of the finance team',
    $audit($sentId, 'payee_destination.confirmed') === $a && $audit($email, 'payee_destination.rejected') === $a, 'audit');
$t->check('nothing waits any more', $a, 'GET', $base . '/payment-destinations/pending', null, 200,
    static fn(array $r): bool => $r['destinations'] === []);
$t->check('the member sees the account confirmed and preferred, the rejected key gone', $b, 'GET', $mine, null, 200,
    static fn(array $r): bool => $r['destinations'][0]['id'] === $sentId && $r['destinations'][0]['status'] === 'confirmed'
        && $r['destinations'][0]['preferred'] === true && count($r['destinations']) === 2
        && !in_array($email, array_column($r['destinations'], 'id'), true)
        && !str_contains((string)json_encode($r), 'Chave nao encontrada'));

// --- preferring and archiving ---
$t->check('a confirmed destination is preferred at once', $b, 'POST', $mine . '/' . $finance . '/preferred', null, 200,
    static fn(array $r): bool => $r['preferred'] === true && $r['status'] === 'confirmed');
$waiting = (int)$t->check('a new key waits for confirmation', $b, 'POST', $mine,
    ['method' => 'pix_key', 'keyType' => 'evp', 'pixKey' => '123e4567-e89b-42d3-a456-4266141740' . substr($tag, 0, 2)], 201)['id'];
$t->check('asking to prefer it only marks the request', $b, 'POST', $mine . '/' . $waiting . '/preferred', null, 200,
    static fn(array $r): bool => $r['preferred'] === false && $r['preferenceRequested'] === true);
$t->check('and the finance key stays preferred', $b, 'GET', $mine, null, 200,
    static fn(array $r): bool => $r['destinations'][0]['id'] === $finance && $r['destinations'][0]['preferred'] === true);
$t->check('the member archives the key still waiting', $b, 'DELETE', $mine . '/' . $waiting, null, 200,
    static fn(array $r): bool => $r['preferenceRequested'] === false);
$t->check('archiving it again is a conflict', $b, 'DELETE', $mine . '/' . $waiting, null, 409, $code('payee_destination_archived'));
$t->check('the member archives the confirmed account', $b, 'DELETE', $mine . '/' . $sentId, null, 200);
$t->record('the member\'s archive is audited in their name', $audit($sentId, 'payee_destination.portal_archived') === $b, 'audit');
$t->check('only the finance key is left', $b, 'GET', $mine, null, 200,
    static fn(array $r): bool => array_column($r['destinations'], 'id') === [$finance]);

// --- at most five details wait at once ---
for ($i = 1; $i <= 5; $i++) {
    $t->check('waiting key ' . $i, $b, 'POST', $mine,
        ['method' => 'pix_key', 'keyType' => 'email', 'pixKey' => 'espera' . $i . '.' . $tag . '@example.org'], 201);
}
$t->check('a sixth waiting key is refused', $b, 'POST', $mine,
    ['method' => 'pix_key', 'keyType' => 'email', 'pixKey' => 'espera6.' . $tag . '@example.org'], 409,
    $code('portal_destination_limit'));

// --- a corrected portal destination is the finance team's ---
$pending = $t->check('the confirmation list has the five keys', $a, 'GET', $base . '/payment-destinations/pending', null, 200,
    static fn(array $r): bool => count($r['destinations']) === 5);
$fix = (int)$pending['destinations'][0]['destination']['id'];
$t->check('a key the finance team corrects is confirmed by them', $a, 'PUT', $staff . '/' . $fix,
    ['method' => 'pix_key', 'keyType' => 'email', 'pixKey' => 'corrigida.' . $tag . '@example.org'], 200,
    static fn(array $r): bool => $r['status'] === 'confirmed' && $r['confirmedBy'] === $a);

// --- a revoked grant ends the view ---
$grants = $t->check('list the grants', $a, 'GET', $base . '/portal-grants', null, 200)['grants'];
foreach ($grants as $g) {
    if ($g['uid'] === $b) {
        $t->check('revoke the grant', $a, 'DELETE', $base . '/portal-grants/' . $g['id'], null, 200);
    }
}
$t->check('after the revocation the details are not found', $b, 'GET', $mine, null, 404, $code('portal_grant_not_found'));
$t->check('and nothing can be archived', $b, 'DELETE', $mine . '/' . $fix, null, 404, $code('portal_grant_not_found'));
$t->finish();
