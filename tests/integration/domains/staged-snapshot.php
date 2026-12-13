<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Installed-only synthetic test. Run through the disposable domains lab after
 * app installation/migrations. No source connection or production fixture.
 */
if (PHP_SAPI !== 'cli' || !is_string(getenv('LF_TEST_USER_PASS')) || getenv('LF_TEST_USER_PASS') === '') {
    fwrite(STDERR, "BLOCKED: requires the disposable integration lab\n");
    exit(2);
}
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Import\Interchange\BundleValidator;
use OCA\LibreFinance\Service\StagedSnapshotService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$space = $t->check('create disposable staged-capture workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic large source capture', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$spaceId = (int)$space['id'];
$base = '/spaces/' . $spaceId;
$session = Server::get(IUserSession::class);
$users = Server::get(IUserManager::class);
$previous = $session->getUser();
$db = Server::get(IDBConnection::class);
$runIds = [];
$session->setUser($users->get($a));
$encode = static fn(mixed $v): string => json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
    | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS);
$cutoff = '2026-12-01T00:00:00Z';
$workspace = 'synthetic-stage:1';
$make = static fn(string $id, array $refs = [], string $note = ''): array => [
    'id' => $id, 'version' => 'v1', 'kind' => 'master_data', 'state' => 'active', 'createdAt' => null,
    'updatedAt' => null, 'money' => [], 'references' => $refs, 'artifacts' => [],
    'fields' => ['name' => 'Synthetic ' . $id, 'note' => $note],
];
$chunk = static function (string $id, array $records) use ($encode, $workspace): array {
    $bytes = $encode(['format' => BundleValidator::CHUNK_FORMAT, 'id' => $id,
        'workspaceId' => $workspace, 'resource' => 'contacts', 'records' => $records]);
    return [['id' => $id, 'workspaceId' => $workspace, 'resource' => 'contacts', 'count' => count($records),
        'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)], $bytes];
};
$reject = static function (string $message, string $code, callable $fn) use ($t): void {
    try {
        $fn();
        $t->record($message, false, 'unexpected acceptance');
    } catch (DomainException $e) {
        $t->record($message, $e->getMessage() === $code, 'expected stable error');
    }
};
try {
    $service = Server::get(StagedSnapshotService::class);
    $run = $service->start($spaceId, 'generic', 'synthetic-stage', $workspace, $cutoff, ['contacts', 'items']);
    $id = $run['id'];
    $runIds[] = $id;
    $first = $chunk('page-0', [$make('contact-1', [], str_repeat('x', 900))]);
    $run = $service->append($spaceId, $id, 0, ...$first);
    $t->record('one verified page is staged without apply authority', $run['rowCount'] === 1
        && $run['state'] === 'capturing' && !$run['applyAuthorized'] && !$run['sourceAttested'], 'capture');
    $replay = $service->append($spaceId, $id, 0, ...$first);
    $t->record('exact page replay does not add a second record', $replay['replayed'] && $replay['rowCount'] === 1, 'replay');
    $changed = $chunk('page-0', [$make('contact-1', [], 'different')]);
    $reject('changed page replay is rejected', 'capture_page_conflict',
        fn() => $service->append($spaceId, $id, 0, ...$changed));
    $duplicate = $chunk('duplicate-page', [$make('contact-1')]);
    $reject('duplicate identity across pages rolls back the page', 'capture_duplicate_identity',
        fn() => $service->append($spaceId, $id, 1, ...$duplicate));
    $t->record('duplicate did not advance the durable cursor',
        $service->status($spaceId, $id)['nextPage'] === 1 && $service->status($spaceId, $id)['rowCount'] === 1, 'rollback');
    $reject('capturing data is not readable as verified records', 'capture_state_conflict',
        fn() => $service->read($spaceId, $id, 'contacts'));
    $gap = $chunk('gap', [$make('other')]);
    $reject('page sequence cannot skip an earlier page', 'capture_page_conflict',
        fn() => $service->append($spaceId, $id, 2, ...$gap));

    $page = 1;
    $valueBytes = strlen($first[1]);
    // More than both former whole-envelope limits, with a target on a different page.
    for ($start = 2; $start <= 11200; $start += 100) {
        $records = [];
        for ($n = $start; $n <= min(11200, $start + 99); ++$n) {
            $refs = $n === 11200 ? [['workspaceId' => $workspace, 'resource' => 'contacts',
                'id' => 'contact-1', 'role' => 'contact', 'type' => 'reference']] : [];
            $records[] = $make('contact-' . $n, $refs, str_repeat('x', 900));
        }
        $payload = $chunk('page-' . $page, $records);
        $valueBytes += strlen($payload[1]);
        $run = $service->append($spaceId, $id, $page++, ...$payload);
    }
    $t->record('capture persists 11200 unique records and over 8 MiB of page bytes',
        $run['rowCount'] === 11200 && $valueBytes > 8388608 && $run['nextPage'] === $page, 'large source');
    $reject('an incomplete declared count cannot begin verification', 'capture_count_mismatch',
        fn() => $service->finishCapture($spaceId, $id, $page, $run['chainSha256'], ['contacts' => 11199, 'items' => 0]));
    $run = $service->finishCapture($spaceId, $id, $page, $run['chainSha256'], ['contacts' => 11200, 'items' => 0]);
    $t->record('capture is frozen before cross-page verification', $run['state'] === 'verifying'
        && $run['counts'] === ['contacts' => 11200, 'items' => 0], 'declared coverage');
    $reject('frozen capture cannot append', 'capture_page_conflict',
        fn() => $service->append($spaceId, $id, $page, ...$gap));
    $run = $service->verifyNext($spaceId, $id);
    $t->record('verification advances a bounded durable cursor', $run['verifiedThrough'] > 0
        && $run['verifiedThrough'] <= 100 && $run['state'] === 'verifying', 'verification checkpoint');

    // Reconstruct the service so continuation depends on the database, not object memory.
    $service = new StagedSnapshotService($db, Server::get(\OCA\LibreFinance\PublicAPI\FinanceApi::class), $session,
        Server::get(\OCA\LibreFinance\Service\AccessService::class));
    while ($run['state'] === 'verifying') {
        $before = $run['verifiedThrough'];
        $run = $service->verifyNext($spaceId, $id);
        if ($run['verifiedThrough'] <= $before || $run['verifiedThrough'] - $before > 100) {
            throw new RuntimeException('verification cursor did not advance within one page');
        }
    }
    $t->record('resumed verification seals only the full cross-page graph', $run['state'] === 'sealed'
        && $run['verifiedThrough'] === 11200 && !$run['applyAuthorized'] && !$run['sourceAttested'], 'sealed');
    $count = 0;
    $after = 0;
    do {
        $read = $service->read($spaceId, $id, 'contacts', $after);
        foreach ($read['records'] as $row) {
            ++$count;
            if ($row['record']->id !== 'contact-' . $count) throw new RuntimeException('missing or repeated identity');
        }
        $after = $read['nextAfter'];
    } while ($after !== null);
    $t->record('bounded reads return the complete source in keyset order', $count === 11200
        && $service->read($spaceId, $id, 'items')['records'] === [], 'read coverage');

    $missing = $service->start($spaceId, 'generic', 'synthetic-stage', $workspace, $cutoff, ['contacts']);
    $runIds[] = $missing['id'];
    $p = $chunk('missing-target', [$make('dangling', [['workspaceId' => $workspace, 'resource' => 'contacts',
        'id' => 'absent', 'role' => 'contact', 'type' => 'reference']])]);
    $missing = $service->append($spaceId, $missing['id'], 0, ...$p);
    $service->finishCapture($spaceId, $missing['id'], 1, $missing['chainSha256'], ['contacts' => 1]);
    $reject('a dangling cross-page reference cannot seal a capture', 'interchange_missing_reference',
        fn() => $service->verifyNext($spaceId, $missing['id']));
    $t->record('failed reference verification did not advance', $service->status($spaceId, $missing['id'])['verifiedThrough'] === 0
        && $service->status($spaceId, $missing['id'])['state'] === 'verifying', 'failed verification');

    $session->setUser($users->get($b));
    $denied = false;
    try {
        $service->status($spaceId, $id);
    } catch (\Throwable) {
        $denied = true;
    }
    $t->record('unrelated actor cannot read the captured source', $denied, 'workspace and actor scope');
    $session->setUser($users->get($a));
    $lookedUp = $service->lookup($spaceId, $id, 'contacts', ['contact-11200', 'contact-1']);
    $t->record('indexed lookup resolves distant records without loading the collection',
        count($lookedUp) === 2 && $lookedUp['contact-11200']['record']->id === 'contact-11200'
        && $lookedUp['contact-1']['record']->id === 'contact-1', 'indexed lookup');
    $t->record('sealed lookup returns ordinary absence for a nonexistent identity',
        $service->lookup($spaceId, $id, 'contacts', ['absent']) === []
        && $service->lookup($spaceId, $id, 'contacts', []) === [], 'lookup absence');
    $large = $service->start($spaceId, 'generic', 'synthetic-stage', $workspace, $cutoff, ['contacts']);
    $runIds[] = $large['id'];
    for ($n = 1; $n <= 2; ++$n) {
        $record = $make('large-' . $n);
        $record['fields']['padding'] = array_fill(0, 3, array_fill(0, 50, str_repeat('z', 4096)));
        $payload = $chunk('large-page-' . $n, [$record]);
        if (strlen($payload[1]) <= 524288 || strlen($payload[1]) >= 1048576) {
            throw new RuntimeException('invalid large lookup fixture');
        }
        $large = $service->append($spaceId, $large['id'], $n - 1, ...$payload);
    }
    $large = $service->finishCapture($spaceId, $large['id'], 2, $large['chainSha256'], ['contacts' => 2]);
    while ($large['state'] === 'verifying') $large = $service->verifyNext($spaceId, $large['id']);
    $reject('exact lookup refuses combined bodies above the page byte budget', 'capture_lookup_byte_limit',
        fn() => $service->lookup($spaceId, $large['id'], 'contacts', ['large-1', 'large-2']));
    $largeFirst = $service->lookup($spaceId, $large['id'], 'contacts', ['large-1']);
    $largeSecond = $service->lookup($spaceId, $large['id'], 'contacts', ['large-2']);
    $t->record('each individually bounded exact lookup preserves the entire record',
        count($largeFirst) === 1 && count($largeSecond) === 1
        && strlen($largeFirst['large-1']['record']->fields->padding[0][0]) === 4096
        && strlen($largeSecond['large-2']['record']->fields->padding[2][49]) === 4096, 'lookup byte budget');
    $firstPage = $service->read($spaceId, $large['id'], 'contacts');
    $secondPage = $service->read($spaceId, $large['id'], 'contacts', $firstPage['nextAfter']);
    $t->record('paged read stays byte bounded and complete',
        count($firstPage['records']) === 1 && count($secondPage['records']) === 1
        && $firstPage['nextAfter'] !== null && $secondPage['nextAfter'] === null, 'read byte budget');
    $large = $service->discardNext($spaceId, $large['id']);
    $reject('discarding capture cannot return an ordinary empty read', 'capture_state_conflict',
        fn() => $service->read($spaceId, $large['id'], 'contacts', PHP_INT_MAX));
    $reject('discarding capture cannot return an ordinary missing lookup', 'capture_state_conflict',
        fn() => $service->lookup($spaceId, $large['id'], 'contacts', ['absent']));
    $reject('discarding capture cannot return an ordinary empty lookup', 'capture_state_conflict',
        fn() => $service->lookup($spaceId, $large['id'], 'contacts', []));
    $discarded = $service->discardNext($spaceId, $missing['id']);
    $t->record('discard fences an incomplete capture before removing its pages',
        $discarded['state'] === 'discarding', 'discard');
    $reject('discarded capture cannot be resumed or sealed', 'capture_state_conflict',
        fn() => $service->verifyNext($spaceId, $missing['id']));
    while ($discarded['state'] === 'discarding') $discarded = $service->discardNext($spaceId, $missing['id']);
    $reject('discard removes only the interrupted capture', 'capture_not_found',
        fn() => $service->status($spaceId, $missing['id']));
    $t->record('the complete capture was not removed', $service->status($spaceId, $id)['state'] === 'sealed', 'scope');
    $t->check('staging has not created destination contacts', $a, 'GET', $base . '/contacts',
        null, 200, static fn(array $r): bool => $r['contacts'] === []);
} finally {
    // Only the opaque run IDs created in this disposable fixture are removed.
    $session->setUser($users->get($a));
    foreach ($runIds as $runId) {
        if (preg_match('/^[a-f0-9]{32}$/D', $runId) !== 1) throw new RuntimeException('invalid synthetic run identity');
        foreach (['lfm_stage_refs', 'lfm_stage_rows', 'lfm_stage_pages'] as $table) {
            $q = $db->getQueryBuilder();
            $q->delete($table)->where($q->expr()->eq('run_id', $q->createNamedParameter($runId)))->executeStatement();
        }
        $q = $db->getQueryBuilder();
        $q->delete('lfm_stage_runs')->where($q->expr()->eq('id', $q->createNamedParameter($runId)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('actor_uid', $q->createNamedParameter($a)))->executeStatement();
    }
    $session->setUser($previous);
}
$t->finish();
