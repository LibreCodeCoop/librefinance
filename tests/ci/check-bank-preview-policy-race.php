<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

if (getenv('LF_SYNTHETIC_BANK_POLICY_RACE') !== 'yes') {
    throw new RuntimeException('Bank policy race test requires disposable lab opt-in');
}
require_once dirname(__DIR__) . '/integration/TestHarness.php';
require_once '/var/www/html/lib/base.php';
\OC_App::loadApp('librefinance');

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Domain\Banking\BankingService;
use OCA\LibreFinance\Service\AccountReferenceGuard;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;

$t = new TestHarness();
$db = \OC::$server->get(IDBConnection::class);
if ($db->getDatabaseProvider() !== IDBConnection::PLATFORM_MYSQL) {
    throw new RuntimeException('The repeatable-read regression requires MariaDB/MySQL');
}
if (($argv[1] ?? '') === '--confirm') {
    $space = filter_var($argv[2] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $account = filter_var($argv[3] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $payload = json_decode((string)fgets(STDIN), true, 16, JSON_THROW_ON_ERROR);
    if ($space === false || $account === false || !is_string($payload['csv'] ?? null)
        || !is_string($payload['previewHash'] ?? null)) {
        throw new RuntimeException('Invalid synthetic confirmation input');
    }
    $user = \OC::$server->get(IUserManager::class)->get('lfmaintestA');
    if ($user === null) {
        throw new RuntimeException('Missing synthetic actor');
    }
    \OC::$server->get(IUserSession::class)->setUser($user);
    // Exercise the engine isolation explicitly, even when Nextcloud's default
    // primary connection normally uses READ COMMITTED.
    $db->executeStatement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $connection = (int)$db->executeQuery('SELECT CONNECTION_ID()')->fetchOne();
    echo "CONNECTION $connection\n";
    fflush(STDOUT);
    try {
        \OC::$server->get(BankingService::class)->import($space, $account,
            $payload['csv'], 'csv', '', $payload['previewHash']);
        echo "RESULT allowed\n";
    } catch (DomainException $e) {
        echo 'RESULT ' . $e->getMessage() . "\n";
    }
    exit(0);
}

// Real admin API calls; no direct mutation of policy rows.
function instancePolicy(string $method, ?array $data = null, ?int $revision = null): array {
    $url = rtrim((string)getenv('LF_BASE_URL'), '/') . '/saas/v1/admin/policies/banking.allowedImportFormats';
    if ($revision !== null) {
        $url .= '?expectedRevision=' . $revision;
    }
    $password = (string)getenv('LF_TEST_ADMIN_PASSWORD');
    if ($password === '') {
        throw new RuntimeException('Missing synthetic admin password');
    }
    $handle = curl_init($url);
    $headers = ['OCS-APIREQUEST: true', 'Accept: application/json'];
    if ($data !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($data, JSON_THROW_ON_ERROR));
    }
    curl_setopt_array($handle, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC, CURLOPT_USERPWD => 'synthetictestadmin:' . $password,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 10]);
    $body = curl_exec($handle);
    if (!is_string($body) || curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200) {
        throw new RuntimeException('Synthetic admin policy request failed');
    }
    return json_decode($body, true, 16, JSON_THROW_ON_ERROR);
}

$tag = bin2hex(random_bytes(6));
$actor = 'lfmaintestA';
$space = $t->check('create synthetic race workspace', $actor, 'POST', '/spaces',
    ['name' => 'Synthetic bank policy race ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$spaceId = (int)$space['id'];
$base = '/spaces/' . $spaceId;
$accounts = $t->check('read synthetic bank account', $actor, 'GET', $base . '/accounts', null, 200);
$account = (int)(array_column($accounts['accounts'], 'id', 'code')['1000'] ?? 0);
if ($account <= 0) {
    throw new RuntimeException('Missing synthetic cash account');
}
$csv = "id,date,amount,description\npolicy-race-$tag,2026-11-20,1.23,Synthetic policy race\n";
$payload = ['bankAccountId' => $account, 'csv' => $csv, 'format' => 'csv'];
$original = instancePolicy('GET');
if (!in_array('csv', $original['effectiveValue'], true)) {
    throw new RuntimeException('Synthetic lab must initially allow CSV');
}
$preview = $t->check('preview while CSV policy allows import', $actor, 'POST', $base . '/imports/preview',
    $payload, 200, static fn(array $r): bool => $r['ready'] === true && $r['counts']['new'] === 1
        && is_string($r['previewHash'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $r['previewHash']) === 1);
$process = null;
$pipes = [];
$updateAttempted = false;
try {
    $db->beginTransaction();
    \OC::$server->get(AccountReferenceGuard::class)->reserve($spaceId, $account, true);
    $process = proc_open([PHP_BINARY, __FILE__, '--confirm', (string)$spaceId, (string)$account],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start synthetic confirmation worker');
    }
    fwrite($pipes[0], json_encode($payload + ['previewHash' => $preview['previewHash']], JSON_THROW_ON_ERROR) . "\n");
    fflush($pipes[0]);
    stream_set_timeout($pipes[1], 15);
    $line = fgets($pipes[1]);
    if (!is_string($line) || preg_match('/^CONNECTION ([0-9]+)$/D', trim($line), $match) !== 1) {
        throw new RuntimeException('Synthetic confirmation did not start');
    }
    $connection = (int)$match[1];
    // The held row lock guarantees that an observed UPDATE cannot complete.
    // Poll the server's process list for the exact worker, not elapsed time.
    $deadline = microtime(true) + 8;
    $waiting = false;
    do {
        foreach ($db->executeQuery('SHOW FULL PROCESSLIST')->fetchAllAssociative() as $row) {
            if ((int)$row['Id'] === $connection && preg_match('/\bUPDATE\b.*lf_accounts\b/is', (string)$row['Info'])) {
                $waiting = true;
                break;
            }
        }
        if (!$waiting) {
            usleep(25_000);
        }
    } while (!$waiting && microtime(true) < $deadline);
    $t->record('confirmation is blocked at account reservation', $waiting, 'database process barrier');
    $updateAttempted = true;
    $changed = instancePolicy('PUT', ['valueJson' => '["ofx"]', 'expectedRevision' => $original['revision']]);
    $t->record('tightened policy committed while confirmation waited',
        $changed['effectiveValue'] === ['ofx'] && $changed['revision'] === $original['revision'] + 1
            && $changed['inherited'] === false, 'admin policy revision');
    $db->commit();
    $result = fgets($pipes[1]);
    $t->record('guarded confirmation rechecks current policy after account lock',
        is_string($result) && trim($result) === 'RESULT module_disabled', trim((string)$result));
    $t->check('denied confirmation leaves no pending rows', $actor, 'GET', $base . '/transactions', null, 200,
        static fn(array $r): bool => count($r['transactions']) === 0);
} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    if (is_resource($process)) {
        proc_terminate($process);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($process);
    }
    if ($updateAttempted) {
        // A timed-out PUT can have committed. Read the actual state even
        // when the response was lost; use optimistic revision checks so
        // cleanup never overwrites a subsequent administrator update.
        $current = instancePolicy('GET');
        if ($current['revision'] === $original['revision'] + 1
            && $current['effectiveValue'] === ['ofx'] && $current['inherited'] === false) {
            if ($original['inherited']) {
                instancePolicy('DELETE', null, $current['revision']);
            } else {
                instancePolicy('PUT', ['valueJson' => json_encode($original['effectiveValue'], JSON_THROW_ON_ERROR),
                    'expectedRevision' => $current['revision']]);
            }
        }
    }
}
$fresh = $t->check('fresh preview after policy restoration', $actor, 'POST', $base . '/imports/preview',
    $payload, 200, static fn(array $r): bool => $r['ready'] === true
        && is_string($r['previewHash'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $r['previewHash']) === 1);
$t->check('authorized fresh confirmation succeeds', $actor, 'POST', $base . '/imports',
    $payload + ['previewHash' => $fresh['previewHash']], 201,
    static fn(array $r): bool => $r['imported'] === 1);
$t->finish();
