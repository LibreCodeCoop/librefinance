<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// This file is exclusively executed by tests/ci/smoke.sh against a disposable
// freshly installed Nextcloud. Do not use with production administrator login.
if (getenv('LF_SYNTHETIC_SAAS_LIFECYCLE') !== 'yes') {
    throw new RuntimeException('Synthetic SaaS lifecycle test opt-in required');
}
$url = (string)getenv('LF_BASE_URL');
$parts = parse_url($url);
if (!is_array($parts) || !in_array($parts['host'] ?? null, ['localhost', '127.0.0.1'], true)
    || !str_ends_with((string)($parts['path'] ?? ''), '/apps/librefinance/api')) {
    throw new RuntimeException('SaaS lifecycle requires loopback app API');
}
$password = (string)getenv('LF_TEST_ADMIN_PASSWORD');
if ($password === '') {
    throw new RuntimeException('No synthetic CI admin password');
}
// Bootstrap before the first assertion prints output: Nextcloud config
// loading rejects an already-sent output stream in its CLI startup path.
require_once dirname(__DIR__, 4) . '/lib/base.php';
$t = new TestHarness();
$checks = 0;
/** @return array{status:int,data:array<string,mixed>} */
function adminCall(string $method, string $route, ?array $body = null): array {
    global $url, $password;
    if (!str_starts_with($route, '/') || str_contains($route, '..')) {
        throw new InvalidArgumentException('Invalid synthetic route');
    }
    $curl = curl_init($url . $route);
    if (!$curl instanceof CurlHandle) {
        throw new RuntimeException('Cannot initialize synthetic admin client');
    }
    $headers = ['OCS-APIREQUEST: true', 'Accept: application/json'];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    }
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_USERPWD => 'synthetictestadmin:' . $password,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    $raw = curl_exec($curl);
    if (!is_string($raw)) {
        throw new RuntimeException('Synthetic admin request failed: ' . curl_error($curl));
    }
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    $decoded = json_decode($raw, true);
    return ['status' => $status, 'data' => is_array($decoded) ? $decoded : ['invalid_response' => true]];
}
function adminCheck(string $name, string $method, string $route, ?array $body,
    int $expected, ?callable $test = null): array {
    global $checks;
    $response = adminCall($method, $route, $body);
    $good = $response['status'] === $expected
        && ($test === null || $test($response['data']));
    echo $good ? 'PASS: ' : 'FAIL: ', $name, ' (HTTP ', $response['status'], ')', PHP_EOL;
    if (!$good) {
        throw new RuntimeException('Failed synthetic SaaS test ' . $name
            . ': ' . json_encode($response['data']));
    }
    ++$checks;
    return $response['data'];
}
function syntheticCheck(string $name, bool $ok): void {
    global $checks;
    echo $ok ? 'PASS: ' : 'FAIL: ', $name, PHP_EOL;
    if (!$ok) {
        throw new RuntimeException('Failed synthetic SaaS test ' . $name);
    }
    ++$checks;
}
$gid = 'lf_synth_finance_group';
$a = 'lfmaintestA';
$b = 'lfmaintestB';
// Classification is a read-only administrative hint, never a new
// environment association or financial grant. Include an inactive legal
// identity: historical records cannot be made unambiguous by deactivation.
$legacy = $t->check('create legacy multi-company workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic legacy review', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$legacyId = (int)$legacy['id'];
$legacyPath = '/spaces/' . $legacyId;
$firstCompany = ['legalName' => 'Synthetic legacy first', 'country' => 'PT', 'taxId' => 'SYNTHETIC1'];
$t->check('register first historical legal identity', $a, 'POST',
    $legacyPath . '/companies', $firstCompany, 201);
$reviewState = static function (array $r, int $id): ?array {
    foreach ($r['contexts'] ?? [] as $context) {
        if ((int)$context['id'] === $id) {
            return $context;
        }
    }
    return null;
};
adminCheck('single-company legacy workspace is not marked mixed', 'GET', '/admin/contexts',
    null, 200, static fn(array $r): bool =>
        ($reviewState($r, $legacyId)['legacyReviewState'] ?? null) === 'not_required');
$secondCompany = ['legalName' => 'Synthetic legacy second', 'country' => 'PT', 'taxId' => 'SYNTHETIC2'];
$second = $t->check('register second historical legal identity', $a, 'POST',
    $legacyPath . '/companies', $secondCompany, 201);
$t->check('deactivate second identity without deleting it', $a, 'PUT',
    $legacyPath . '/companies/' . $second['id'], [...$secondCompany, 'active' => false], 200);
$accountsBefore = $t->check('read original chart', $a, 'GET', $legacyPath . '/accounts', null, 200);
$accountIds = array_column($accountsBefore['accounts'], 'id', 'code');
$t->check('post original synthetic ledger entry', $a, 'POST', $legacyPath . '/journals',
    ['debitId' => (int)$accountIds['1000'], 'creditId' => (int)$accountIds['4000'],
        'amountMinor' => 12345, 'date' => date('Y-m-d'), 'memo' => 'Synthetic legacy history',
        'externalKey' => 'legacy-review-' . $legacyId], 201);
$balances = $t->check('read posted legacy balances', $a, 'GET', $legacyPath . '/accounts', null, 200);
$journals = $t->check('read posted legacy journals', $a, 'GET', $legacyPath . '/journals', null, 200);
$companies = $t->check('read original legal identities', $a, 'GET', $legacyPath . '/companies', null, 200);
adminCheck('multiple historical legal identities require explicit review', 'GET', '/admin/contexts',
    null, 200, static function (array $r) use ($reviewState, $legacyId): bool {
        $row = $reviewState($r, $legacyId);
        return ($row['legacyReviewState'] ?? null) === 'pending_review'
            && ($row['governanceGroup'] ?? null) === null
            && !array_key_exists('companies', $row)
            && !array_key_exists('companyCount', $row);
    });
$t->check('ordinary user cannot inspect administrative legacy classification', $b,
    'GET', '/admin/contexts', null, 403);
$t->check('classification leaves exact legacy balances unchanged', $a, 'GET',
    $legacyPath . '/accounts', null, 200, static fn(array $r): bool => $r === $balances);
$t->check('classification leaves exact legacy postings unchanged', $a, 'GET',
    $legacyPath . '/journals', null, 200, static fn(array $r): bool => $r === $journals);
$t->check('classification leaves original legal identities unchanged', $a, 'GET',
    $legacyPath . '/companies', null, 200, static fn(array $r): bool => $r === $companies);

adminCheck('admin can enable managed governance only in disposable lab',
    'PUT', '/admin/governance', ['managed' => true], 200);
try {
    // The instance parent policy is an actual runtime gate for tenant
    // activation, with no implicit break-glass override by a group admin.
    $parent = adminCheck('read current environment enablement policy', 'GET',
        '/saas/v1/admin/policies/environments.enabled', null, 200);
    $revision = (int)$parent['revision'];
    adminCheck('instance policy forbids new environment enablement', 'PUT',
        '/saas/v1/admin/policies/environments.enabled',
        ['valueJson' => 'false', 'expectedRevision' => $revision], 200,
        static fn(array $r): bool => ($r['effectiveValue'] ?? null) === false);
    adminCheck('new environment cannot bypass instance policy', 'PUT',
        '/saas/v1/admin/groups/' . $gid . '/enablement',
        ['enabled' => true], 403,
        static fn(array $r): bool => ($r['error'] ?? '') === 'module_disabled');
    adminCheck('clear instance parent deny', 'DELETE',
        '/saas/v1/admin/policies/environments.enabled?expectedRevision=' . ($revision + 1),
        null, 200, static fn(array $r): bool =>
            ($r['effectiveValue'] ?? null) === true);
    $first = adminCheck('admin enables one group without ledger creation',
        'PUT', '/saas/v1/admin/groups/' . $gid . '/enablement', ['enabled' => true], 200,
        static fn(array $r): bool =>
            ($r['environment']['state'] ?? null) === 'enabled_pending_admin'
            && ($r['environment']['canManage'] ?? null) === false);
    $t->check('unknown active-governance environment has 404 without enumeration', $b,
        'POST', '/saas/v1/environments/123e4567-e89b-42d3-a456-426614174000/provision',
        null, 404);
    $t->check('ordinary group member cannot enumerate instance group enablement', $b,
        'GET', '/saas/v1/admin/groups', null, 403);
    $id = (string)$first['environment']['id'];
    adminCheck('instance group listing shows pending environment without ledger data',
        'GET', '/saas/v1/admin/groups?search=' . $gid, null, 200,
        static fn(array $r): bool => count(array_filter($r['groups'] ?? [],
            static fn(array $g): bool => ($g['id'] ?? '') === $gid
                && ($g['state'] ?? '') === 'enabled_pending_admin'
                && ($g['environmentId'] ?? '') === $id
                && !array_key_exists('spaces', $g)
                && !array_key_exists('balances', $g))) === 1);
    syntheticCheck('tenant has an opaque UUID', preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $id) === 1);
    adminCheck('enabling same group returns same durable ID',
        'PUT', '/saas/v1/admin/groups/' . $gid . '/enablement', ['enabled' => true], 200,
        static fn(array $r): bool => ($r['environment']['id'] ?? null) === $id);

    $t->check('ordinary member discovers the pending environment', $b, 'GET',
        '/saas/v1/environments', null, 200,
        static fn(array $r): bool => count(array_filter($r['environments'] ?? [],
            static fn(array $e): bool => ($e['id'] ?? '') === $id
                && ($e['canManage'] ?? null) === false)) === 1);
    $t->check('ordinary group member cannot activate financial environment', $b,
        'POST', '/saas/v1/environments/' . $id . '/provision', null, 404);

    adminCheck('instance admin explicitly delegates only group administration',
        'POST', '/admin/groups/' . $gid . '/delegates', ['uid' => $b], 201);
    $parallel = $t->parallel(
        ['user' => $b, 'method' => 'POST', 'path' => '/saas/v1/environments/' . $id . '/provision', 'data' => []],
        ['user' => $b, 'method' => 'POST', 'path' => '/saas/v1/environments/' . $id . '/provision', 'data' => []],
    );
    syntheticCheck('two parallel activation requests return identical tenant',
        count($parallel) === 2
        && $parallel[0]['code'] === 200 && $parallel[1]['code'] === 200
        && ($parallel[0]['body']['environment']['id'] ?? null) === $id
        && ($parallel[1]['body']['environment']['id'] ?? null) === $id);
    $pdb = \OC::$server->get(\OCP\IDBConnection::class);
    $countRows = static function (string $table) use ($pdb, $id): int {
        $cq = $pdb->getQueryBuilder();
        $cq->select($cq->func()->count('*', 'c'))
            ->from($table, 't')
            ->innerJoin('t', 'lf_environments', 'e', 'e.id = t.environment_id')
            ->where($cq->expr()->eq('e.public_id', $cq->createNamedParameter($id)));
        if ($table === 'lf_environment_audit') {
            $cq->andWhere($cq->expr()->eq('t.action', $cq->createNamedParameter('environment.activated')));
        }
        return (int)$cq->executeQuery()->fetchOne();
    };
    // Environment status lives on lf_environments.status; the group lifecycle
    // state lives on lf_environment_groups.state. Both must be active.
    $eq = $pdb->getQueryBuilder();
    $eq->select($eq->func()->count('*', 'c'))->from('lf_environments', 'e')
        ->innerJoin('e', 'lf_environment_groups', 'g', 'g.environment_id = e.id')
        ->where($eq->expr()->eq('e.public_id', $eq->createNamedParameter($id)))
        ->andWhere($eq->expr()->eq('e.status', $eq->createNamedParameter('active')))
        ->andWhere($eq->expr()->eq('g.state', $eq->createNamedParameter('active')));
    $activeEnvironments = (int)$eq->executeQuery()->fetchOne();
    // Activation only moves group state and environment status and writes one
    // audit row; lf_environment_spaces rows exist only after workspace creation
    // (SaasWorkspaceService), so parallel activation must create none.
    syntheticCheck('parallel provisioning leaves exactly one active environment, one environment.activated audit entry and no implicit environment-spaces row',
        $activeEnvironments === 1
        && $countRows('lf_environment_audit') === 1
        && $countRows('lf_environment_spaces') === 0);
    // Engine-tagged attribution marker; only reached when the assertion above passed
    // (syntheticCheck throws otherwise). Same RESULT|<case>|database=...|status=passed
    // shape as the other integration suites.
    echo 'RESULT|saas-lifecycle-provisioning-concurrency|database=', $pdb->getDatabaseProvider(true),
        '|status=passed', PHP_EOL;

    $t->check('delegated administrator can discover own active environment', $b,
        'GET', '/saas/v1/environments', null, 200,
        static fn(array $r): bool => count(array_filter($r['environments'] ?? [],
            static fn(array $e): bool => ($e['id'] ?? '') === $id
                && ($e['state'] ?? '') === 'active'
                && ($e['canManage'] ?? null) === true)) === 1);
    adminCheck('group listing reflects active environment state', 'GET',
        '/saas/v1/admin/groups?search=' . $gid, null, 200,
        static fn(array $r): bool => count(array_filter($r['groups'] ?? [],
            static fn(array $g): bool => ($g['id'] ?? '') === $gid
                && ($g['state'] ?? '') === 'active')) === 1);
    // Only qualified admins may change typed child policies. A parent
    // prohibition cannot be reopened at the environment level.
    $policyPrefix = '/saas/v1/environments/' . $id . '/policies';
    $t->check('ordinary group user cannot read environment policies', $a,
        'GET', $policyPrefix . '/effective', null, 404);
    $t->check('delegated admin reads inherited environment policy', $b,
        'GET', $policyPrefix . '/imports.enabled', null, 200,
        static fn(array $r): bool =>
            ($r['effectiveValue'] ?? null) === true
            && ($r['inherited'] ?? null) === true
            && ($r['editableByCurrentActor'] ?? null) === true);
    $t->check('child cannot override instance-only scope', $b, 'PUT',
        $policyPrefix . '/environments.enabled',
        ['valueJson' => 'true', 'expectedRevision' => 0], 422);
    $t->check('parent denial is not bypassed by child', $b, 'PUT',
        $policyPrefix . '/externalSharing.enabled',
        ['valueJson' => 'true', 'expectedRevision' => 0], 403);
    $t->check('delegated admin restricts environment imports', $b, 'PUT',
        $policyPrefix . '/imports.enabled',
        ['valueJson' => 'false', 'expectedRevision' => 0], 200,
        static fn(array $r): bool =>
            ($r['effectiveValue'] ?? null) === false
            && ($r['sourceScope'] ?? null) === 'environment'
            && ($r['revision'] ?? null) === 1);
    $t->check('stale environment policy update rejected', $b, 'PUT',
        $policyPrefix . '/imports.enabled',
        ['valueJson' => 'true', 'expectedRevision' => 0], 409);
    $t->check('delegated environment admin reads only current audit history',
        $b, 'GET', '/saas/v1/policy-audit/environments/' . $id, null, 200,
        static fn(array $r): bool =>
            count($r['events'] ?? []) === 1
            && ($r['events'][0]['actorUid'] ?? null) === $b
            && ($r['events'][0]['policyKey'] ?? null) === 'imports.enabled'
            && ($r['events'][0]['newValueJson'] ?? null) === 'false');
    $t->check('ordinary group member denied environment policy audit',
        $a, 'GET', '/saas/v1/policy-audit/environments/' . $id, null, 404);
    $t->check('clearing child policy restores instance inheritance', $b,
        'DELETE', $policyPrefix . '/imports.enabled?expectedRevision=1',
        null, 200, static fn(array $r): bool =>
            ($r['effectiveValue'] ?? null) === true
            && ($r['inherited'] ?? null) === true);
    adminCheck('instance admin suspends enabled group without deleting data',
        'PUT', '/saas/v1/admin/groups/' . $gid . '/enablement', ['enabled' => false], 200,
        static fn(array $r): bool => ($r['environment']['state'] ?? null) === 'suspended');
    adminCheck('group listing reflects suspension without ledger deletion',
        'GET', '/saas/v1/admin/groups?search=' . $gid, null, 200,
        static fn(array $r): bool => count(array_filter($r['groups'] ?? [],
            static fn(array $g): bool => ($g['id'] ?? '') === $gid
                && ($g['state'] ?? '') === 'suspended'
                && ($g['environmentId'] ?? '') === $id)) === 1);
    $t->check('suspended tenant cannot be activated', $b,
        'POST', '/saas/v1/environments/' . $id . '/provision', null, 423);
    // Attribution marker; reached only after the suspension assertions above passed.
    echo 'RESULT|saas-lifecycle-suspension|database=',
        \OC::$server->get(\OCP\IDBConnection::class)->getDatabaseProvider(true),
        '|status=passed', PHP_EOL;
    $t->check('delegated group administrator cannot recover suspended group', $b,
        'POST', '/saas/v1/admin/groups/' . $gid . '/recover',
        ['reasonCode' => 'group_admin_restored'], 403);
    adminCheck('recovery without typed reason is rejected', 'POST',
        '/saas/v1/admin/groups/' . $gid . '/recover',
        ['reasonCode' => 'arbitrary_unreviewed_reason'], 422,
        static fn(array $r): bool => ($r['error'] ?? '') === 'invalid_recovery_reason');
    adminCheck('audited recovery preserves immutable environment ID', 'POST',
        '/saas/v1/admin/groups/' . $gid . '/recover',
        ['reasonCode' => 'group_admin_restored'], 200,
        static fn(array $r): bool => ($r['environment']['state'] ?? '') === 'enabled_pending_admin'
            && ($r['environment']['id'] ?? '') === $id
            && ($r['environment']['canManage'] ?? null) === false);
    adminCheck('repeated recovery is rejected rather than self-activation', 'POST',
        '/saas/v1/admin/groups/' . $gid . '/recover',
        ['reasonCode' => 'group_admin_restored'], 409,
        static fn(array $r): bool => ($r['error'] ?? '') === 'environment_not_suspended');
    // Confirm persisted, attributable reason using Nextcloud's actual DB,
    // not only the HTTP payload or a UI success banner.
    $db = \OC::$server->get(\OCP\IDBConnection::class);
    $q = $db->getQueryBuilder();
    $q->select('a.actor_uid', 'a.action', 'a.subject_type', 'a.subject_id')
        ->from('lf_environment_audit', 'a')
        ->innerJoin('a', 'lf_environments', 'e', 'e.id = a.environment_id')
        ->where($q->expr()->eq('e.public_id', $q->createNamedParameter($id)))
        ->andWhere($q->expr()->eq('a.action',
            $q->createNamedParameter('environment.recovered')))
        ->orderBy('a.id', 'DESC')
        ->setMaxResults(1);
    $recoveryEvent = $q->executeQuery()->fetchAssociative();
    syntheticCheck('recovery actor and typed reason persisted in append-only audit',
        $recoveryEvent !== false
        && ($recoveryEvent['actor_uid'] ?? null) === 'synthetictestadmin'
        && ($recoveryEvent['subject_type'] ?? null) === 'recovery_reason'
        && ($recoveryEvent['subject_id'] ?? null) === 'group_admin_restored');
    // Attribution marker; reached only after the recovery assertions above passed.
    echo 'RESULT|saas-lifecycle-recovery|database=', $db->getDatabaseProvider(true),
        '|status=passed', PHP_EOL;
    $t->check('qualified delegated group admin reactivates recovered tenant', $b,
        'POST', '/saas/v1/environments/' . $id . '/provision', null, 200,
        static fn(array $r): bool => ($r['environment']['state'] ?? '') === 'active'
            && ($r['environment']['id'] ?? '') === $id);
    // Leave the synthetic environment suspended for subsequent Chromium
    // browser verification of the disabled management state.
    adminCheck('a second audited suspension preserves the same tenant', 'PUT',
        '/saas/v1/admin/groups/' . $gid . '/enablement', ['enabled' => false], 200,
        static fn(array $r): bool => ($r['environment']['state'] ?? '') === 'suspended'
            && ($r['environment']['id'] ?? '') === $id);
    adminCheck('instance admin can revoke the SaaS delegation',
        'DELETE', '/admin/groups/' . $gid . '/delegates/' . $b, null, 200);
    $t->check('revoked delegate cannot activate suspended environment', $b,
        'POST', '/saas/v1/environments/' . $id . '/provision', null, 404);
} finally {
    adminCheck('synthetic governance mode restored', 'PUT', '/admin/governance',
        ['managed' => false], 200);
}
echo 'PASS: synthetic admin lifecycle verified ', $checks, " privileged/consistency assertions\n";
echo 'ALL CHECKS PASSED: ', $checks, PHP_EOL;
