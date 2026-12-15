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

    // Staged tax revision overlap sweep: bounded, resumable, keyset ordered, sealed only when complete.
    $taxLayout = \OCA\LibreFinance\Import\Interchange\NeutralRecordLayout::forResource('tax_rules');
    $taxFields = ['label' => 'Synthetic tax', 'country' => 'BR', 'tax_kind' => 'vat', 'rate_bps' => 1000,
        'inclusive' => false, 'source_ref' => 'synthetic-test-evidence'];
    $tax = static fn(string $id, string $code, string $from, ?string $through): array => [
        'id' => $id, 'version' => 'v1', 'kind' => $taxLayout['kind'], 'state' => 'active', 'createdAt' => null,
        'updatedAt' => null, 'money' => [], 'references' => [], 'artifacts' => [],
        'fields' => ['layout' => $taxLayout['id'], 'code' => $code, 'valid_from' => $from]
            + ($through === null ? [] : ['valid_through' => $through]) + $taxFields];
    $taxCapture = static function (array $records) use ($service, $spaceId, $workspace, $cutoff, $encode, &$runIds): array {
        $run = $service->start($spaceId, 'akaunting', 'synthetic-stage', $workspace, $cutoff, ['tax_rules']);
        $runIds[] = $run['id'];
        foreach (array_values($records) as $sequence => $record) {
            $pageId = 'tax-' . $sequence;
            $bytes = $encode(['format' => BundleValidator::CHUNK_FORMAT, 'id' => $pageId, 'workspaceId' => $workspace,
                'resource' => 'tax_rules', 'records' => [$record]]);
            $run = $service->append($spaceId, $run['id'], $sequence, ['id' => $pageId, 'workspaceId' => $workspace,
                'resource' => 'tax_rules', 'count' => 1, 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)], $bytes);
        }
        return $service->finishCapture($spaceId, $run['id'], count($records), $run['chainSha256'], ['tax_rules' => count($records)]);
    };
    $conflictsOf = static function (string $captureId) use ($service, $spaceId): array {
        $entries = [];
        $after = 0;
        do {
            $page = $service->read($spaceId, $captureId, 'tax_rules', $after);
            foreach ($page['records'] as $entry) $entries[] = $entry;
            $after = $page['nextAfter'];
        } while ($after !== null);
        $found = [];
        foreach (array_chunk($entries, 100) as $batch) {
            foreach ($service->mappingConflicts($spaceId, $captureId, 'tax_rules', $batch) as $source) $found[] = $source;
        }
        sort($found, SORT_STRING);
        return $found;
    };
    $taxRecords = [];
    $expected = [];
    for ($n = 0; $n < 120; ++$n) {       // disjoint revisions of one key spanning several sweep pages
        $year = 1900 + $n;
        $taxRecords[] = $tax('disjoint-' . $n, 'SWEEP-DISJOINT', $year . '-01-01', $year . '-12-31');
    }
    for ($n = 0; $n <= 130; ++$n) {      // one long revision held as representative across pages
        $taxRecords[] = $n === 0 ? $tax('long-0', 'SWEEP-LONG', '2000-01-01', '2099-12-31')
            : $tax('long-' . $n, 'SWEEP-LONG', '2001-01-01', '2001-01-02');
        $expected[] = 'long-' . $n;
    }
    array_push($taxRecords, $tax('chain-a', 'SWEEP-CHAIN', '2020-01-01', '2020-06-30'),
        $tax('chain-b', 'SWEEP-CHAIN', '2020-06-30', '2020-12-31'),
        $tax('chain-c', 'SWEEP-CHAIN', '2021-01-01', '2021-03-31'),
        $tax('chain-d', 'SWEEP-CHAIN', '2020-03-01', '2020-03-02'),
        $tax('adjacent-1', 'SWEEP-ADJACENT', '2022-01-01', '2022-01-31'),
        $tax('adjacent-2', 'SWEEP-ADJACENT', '2022-02-01', '2022-02-28'),
        $tax('bad-1', 'SWEEP-BAD', '2026-06-01', '2026-01-01'),
        $tax('bad-2', 'SWEEP-BAD', '2026-01-01', '2026-01-31'),
        $tax('bad3-1', 'SWEEP-BAD3', '2026-06-01', '2026-01-01'),
        $tax('bad3-2', 'SWEEP-BAD3', '2027-06-01', '2027-01-01'),
        $tax('bad3-3', 'SWEEP-BAD3', '2026-01-01', '2026-01-31'),
        $tax('bad3-4', 'SWEEP-BAD3', '2030-01-01', null),
        $tax('lone-bad', 'SWEEP-LONE', '2026-06-01', '2026-01-01'),
        $tax('control', 'SWEEP-CONTROL', '2026-01-01', null));
    array_push($expected, 'chain-a', 'chain-b', 'chain-d', 'bad-1', 'bad-2', 'bad3-1', 'bad3-2', 'bad3-3', 'bad3-4');
    sort($expected, SORT_STRING);
    $taxRun = $taxCapture(array_reverse($taxRecords));
    $taxId = $taxRun['id'];
    $reject('mapping needs a sealed capture before the sweep completes', 'capture_state_conflict',
        fn() => $service->mappingConflicts($spaceId, $taxId, 'tax_rules', []));
    $steps = 0;
    $unsealedAfterVerification = false;
    $service = new StagedSnapshotService($db, Server::get(\OCA\LibreFinance\PublicAPI\FinanceApi::class), $session,
        Server::get(\OCA\LibreFinance\Service\AccessService::class));
    while ($taxRun['state'] === 'verifying') {
        $taxRun = $service->verifyNext($spaceId, $taxId);
        if (++$steps > 20) throw new RuntimeException('tax sweep did not terminate');
        if ($taxRun['state'] === 'verifying' && $taxRun['verifiedThrough'] === $taxRun['rowCount']) {
            $unsealedAfterVerification = true;
            $reject('a fully verified capture is not mapping-ready until the sweep ends', 'capture_state_conflict',
                fn() => $service->mappingConflicts($spaceId, $taxId, 'tax_rules', []));
        }
    }
    $t->record('tax sweep resumes through bounded steps and seals only after completion',
        $taxRun['state'] === 'sealed' && $taxRun['keyVersion'] === 3 && $unsealedAfterVerification
        && $taxRun['rowCount'] === count($taxRecords), 'sweep completion');
    $t->record('disjoint, adjacent, single-malformed and control revisions are clear; overlaps and malformed peers are marked on both sides',
        $conflictsOf($taxId) === $expected, 'sweep markers');
    $q = $db->getQueryBuilder();
    $marked = (int)$q->select($q->func()->count('*'))->from('lfm_stage_rows')
        ->where($q->expr()->eq('run_id', $q->createNamedParameter($taxId)))
        ->andWhere($q->expr()->eq('native_conflict', $q->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
        ->executeQuery()->fetchOne();
    $t->record('persisted markers are exactly the computed conflicts', $marked === count($expected), 'marker count');

    // Older projections keep verifying read-only, but cannot be used for mapping.
    $old = $taxCapture([$tax('old-1', 'SWEEP-OLD', '2026-01-01', '2026-12-31'), $tax('old-2', 'SWEEP-OLD', '2026-06-01', null)]);
    $q = $db->getQueryBuilder();
    $q->update('lfm_stage_runs')->set('key_version', $q->createNamedParameter(2, IQueryBuilder::PARAM_INT))
        ->where($q->expr()->eq('id', $q->createNamedParameter($old['id'])))->executeStatement();
    // A genuine legacy capture has no sweep columns: clear them from the v3 projection.
    $q = $db->getQueryBuilder();
    $q->update('lfm_stage_rows')->set('native_order', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
        ->set('native_conflict', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
        ->where($q->expr()->eq('run_id', $q->createNamedParameter($old['id'])))->executeStatement();
    $guard = 0;
    while ($old['state'] === 'verifying') {
        if (++$guard > 20) throw new RuntimeException('legacy verification did not terminate');
        $old = $service->verifyNext($spaceId, $old['id']);
    }
    $t->record('version 2 capture still verifies and reads without a sweep',
        $old['state'] === 'sealed' && $old['keyVersion'] === 2 && count($service->read($spaceId, $old['id'], 'tax_rules')['records']) === 2,
        'old projection');
    $reject('version 2 capture requires recapture for mapping', 'capture_mapping_index_required',
        fn() => $service->mappingConflicts($spaceId, $old['id'], 'tax_rules', []));

    // A discard during the sweep fences the cursor; the capture never becomes sealed.
    $racing = $taxCapture(array_reverse($taxRecords));
    $guard = 0;
    while ($racing['state'] === 'verifying' && $racing['verifiedThrough'] < $racing['rowCount']) {
        if (++$guard > 20) throw new RuntimeException('row verification did not terminate');
        $racing = $service->verifyNext($spaceId, $racing['id']);
    }
    $t->record('discard race starts only after every row verified, inside the sweep',
        $racing['state'] === 'verifying' && $racing['verifiedThrough'] === $racing['rowCount'], 'sweep reached');
    $service->discardNext($spaceId, $racing['id']);
    $reject('discard fences a capture in the middle of verification or sweep', 'capture_state_conflict',
        fn() => $service->verifyNext($spaceId, $racing['id']));

    // Page-level staged currency inventory (#436): bounded, read-only, pinned to the capture chain.
    $session->setUser($users->get($a));
    $otherSpaceId = (int)$t->check('create second workspace for inventory isolation', $a, 'POST', '/spaces',
        ['name' => 'Synthetic inventory other workspace', 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
    $money = static fn(string $role, string $currency, int $scale): array =>
        ['role' => $role, 'minor' => '1000', 'currency' => $currency, 'scale' => $scale];
    $item = static fn(string $id, array $rows, string $state = 'active'): array =>
        ['money' => $rows, 'state' => $state] + $make($id);
    $big = static function (string $id, array $rows) use ($item): array {
        $record = $item($id, $rows);
        $record['fields']['padding'] = array_fill(0, 3, array_fill(0, 50, str_repeat('z', 4096)));
        return $record;
    };
    $itemChunk = static function (string $id, array $records) use ($encode, $workspace): array {
        $bytes = $encode(['format' => BundleValidator::CHUNK_FORMAT, 'id' => $id,
            'workspaceId' => $workspace, 'resource' => 'items', 'records' => $records]);
        return [['id' => $id, 'workspaceId' => $workspace, 'resource' => 'items', 'count' => count($records),
            'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)], $bytes];
    };
    $small = [
        $item('inv-brl', [$money('total', 'BRL', 2)]),
        $item('inv-jpy', [$money('total', 'JPY', 0)]),
        $item('inv-kwd', [$money('total', 'KWD', 3)]),
        $item('inv-brl3', [$money('total', 'BRL', 3)]),
        $item('inv-zzz', [$money('total', 'ZZZ', 2)]),
        $item('inv-mixed-currency', [$money('total', 'BRL', 2), $money('tax', 'USD', 2)]),
        $item('inv-mixed-scale', [$money('total', 'BRL', 2), $money('tax', 'BRL', 3)]),
        $item('inv-none-archived', [], 'archived'),
        $item('inv-none-deleted', [], 'deleted'),
        $item('inv-scale9', [$money('total', 'BRL', 9)]),
        $item('inv-brl-b', [$money('total', 'BRL', 2), $money('tax', 'BRL', 2)]),
    ];
    $inv = $service->start($spaceId, 'generic', 'synthetic-stage', $workspace, $cutoff, ['items', 'empty'], ['bank_statements']);
    $invId = $inv['id'];
    $runIds[] = $invId;
    $inv = $service->append($spaceId, $invId, 0, ...$itemChunk('inv-0', $small));
    $reject('a capturing run has no inventory', 'capture_state_conflict',
        fn() => $service->currencyInventory($spaceId, $invId, 'items'));
    foreach ([1 => $big('inv-big-1', [$money('total', 'BRL', 2)]), 2 => $big('inv-big-2', []),
        3 => $big('inv-big-3', [$money('total', 'JPY', 2)])] as $sequence => $record) {
        $inv = $service->append($spaceId, $invId, $sequence, ...$itemChunk('inv-' . $sequence, [$record]));
    }
    $inv = $service->finishCapture($spaceId, $invId, 4, $inv['chainSha256'], ['items' => 14, 'empty' => 0]);
    $reject('an unsealed (verifying) run has no inventory', 'capture_state_conflict',
        fn() => $service->currencyInventory($spaceId, $invId, 'items'));
    while ($inv['state'] === 'verifying') $inv = $service->verifyNext($spaceId, $invId);
    $chain = $inv['chainSha256'];

    $stageTables = ['lfm_stage_runs', 'lfm_stage_rows', 'lfm_stage_pages', 'lfm_stage_refs'];
    $tableCounts = static function () use ($db, $stageTables): array {
        $out = [];
        foreach ($stageTables as $table) {
            $q = $db->getQueryBuilder();
            $out[$table] = (int)$q->select($q->func()->count('*'))->from($table)->executeQuery()->fetchOne();
        }
        return $out;
    };
    $before = $tableCounts();
    $statusBefore = $service->status($spaceId, $invId);

    $walk = static function (bool $retained) use ($service, $spaceId, $invId, $chain): array {
        $pages = [];
        $after = 0;
        do {
            $pages[] = $page = $service->currencyInventory($spaceId, $invId, 'items', $after, $chain, $retained);
            $after = $page['nextAfter'];
        } while ($after !== null);
        return $pages;
    };
    $pages = $walk(false);
    $returned = array_map(static fn(array $p): int => $p['returned'], $pages);
    // Exact page boundaries depend on the byte budget: assert complete, bounded, contiguous cursor coverage.
    $ordinals = [];
    foreach ($pages as $p) foreach ($p['rows'] as $row) $ordinals[] = $row['ordinal'];
    $contiguous = true;
    foreach ($pages as $i => $p) {
        $last = $i === count($pages) - 1;
        $contiguous = $contiguous && $p['after'] === ($i === 0 ? 0 : $pages[$i - 1]['nextAfter'])
            && $p['returned'] >= 1 && $p['returned'] <= 100 && count($p['rows']) === $p['returned']
            && ($last ? $p['nextAfter'] === null && $p['resourceExhausted']
                : $p['nextAfter'] === $p['lastOrdinal'] && !$p['resourceExhausted']);
    }
    $t->record('the bounded cursor walk covers every verified record exactly once and reconciles with the verified count',
        count($pages) >= 2 && $contiguous && array_sum($returned) === 14 && count($ordinals) === 14
        && $ordinals === array_values(array_unique($ordinals)) && $ordinals === range(1, 14)
        && $pages[0]['firstOrdinal'] === 1 && $pages[count($pages) - 1]['lastOrdinal'] === 14
        && $pages[0]['resourceCount'] === 14 && $pages[0]['resourceCounts'] === ['empty' => 0, 'items' => 14]
        && $pages[0]['unavailableResources'] === ['bank_statements'], 'page coverage');
    $t->record('no page claims an aggregate, source attestation, apply authority or a write',
        array_reduce($pages, static fn(bool $ok, array $p): bool => $ok && $p['aggregateComplete'] === false
            && $p['scope'] === 'page' && $p['writes'] === false && $p['sourceAttested'] === false
            && $p['applyAuthorized'] === false && $p['authority'] === 'owner_imports_read'
            && $p['capture']['chainSha256'] === $chain && $p['capture']['state'] === 'sealed', true), 'page scope');
    $classes = [];
    foreach ($pages as $p) {
        foreach ($p['classes'] as $name => $n) $classes[$name] = ($classes[$name] ?? 0) + $n;
    }
    $t->record('mixed currencies and scales are classified by CurrencyMetadata, with no-money records kept',
        $classes === ['supported_creatable' => 5, 'supported_rate_only' => 0, 'unsupported_currency' => 1,
            'scale_mismatch' => 3, 'inconsistent' => 2, 'unresolved' => 0, 'no_money' => 3]
        && array_sum(array_map(static fn(array $p): int => $p['totals']['records'], $pages)) === 14
        && array_sum(array_map(static fn(array $p): int => $p['totals']['entries'], $pages)) === 14, 'classification');
    // Counts are merged across the walked pages so the checks do not depend on page boundaries.
    $find = static function (array $pages, ?string $currency, ?int $scale, string $class): ?array {
        $merged = null;
        foreach ($pages as $page) {
            foreach ($page['counts'] as $count) {
                if ($count['currency'] === $currency && $count['scale'] === $scale && $count['classification'] === $class) {
                    $merged ??= ['resource' => $count['resource'], 'records' => 0, 'entries' => 0];
                    $merged['records'] += $count['records'];
                    $merged['entries'] += $count['entries'];
                }
            }
        }
        return $merged;
    };
    $brl = $find($pages, 'BRL', 2, 'supported_creatable');
    $usd = $find($pages, 'USD', 2, 'inconsistent');
    $t->record('counts are kept by resource, currency, declared scale and classification',
        $brl !== null && $brl['resource'] === 'items' && $brl['records'] === 3 && $brl['entries'] === 4
        && $find($pages, 'JPY', 0, 'supported_creatable')['records'] === 1
        && $find($pages, 'KWD', 3, 'supported_creatable')['records'] === 1
        && $find($pages, 'BRL', 3, 'scale_mismatch')['records'] === 1
        && $find($pages, 'BRL', 9, 'scale_mismatch')['records'] === 1
        && $find($pages, 'ZZZ', 2, 'unsupported_currency')['records'] === 1
        && $usd !== null && $usd['records'] === 1
        && $find($pages, 'JPY', 2, 'scale_mismatch')['records'] === 1, 'counts');
    $rowsById = [];
    foreach ($pages as $p) foreach ($p['rows'] as $row) $rowsById[$row['recordId']] = $row;
    $t->record('every original state, including archived and deleted records without money, has exact evidence',
        count($rowsById) === 14
        && $rowsById['inv-none-archived']['state'] === 'archived' && $rowsById['inv-none-archived']['classification'] === 'no_money'
        && $rowsById['inv-none-archived']['entries'] === 0 && $rowsById['inv-none-archived']['currency'] === null
        && $rowsById['inv-none-deleted']['state'] === 'deleted' && $rowsById['inv-none-deleted']['classification'] === 'no_money'
        && $rowsById['inv-big-2']['classification'] === 'no_money'
        && $rowsById['inv-mixed-currency']['classification'] === 'inconsistent'
        && $rowsById['inv-mixed-currency']['detail'] === 'multiple_currencies' && $rowsById['inv-mixed-currency']['currency'] === null
        && $rowsById['inv-mixed-scale']['detail'] === 'multiple_scales' && $rowsById['inv-mixed-scale']['scale'] === null
        && $rowsById['inv-jpy']['currency'] === 'JPY' && $rowsById['inv-jpy']['scale'] === 0, 'row evidence');
    $read = $service->read($spaceId, $invId, 'items', 0);
    $t->record('inventory rows carry the ordinals and body hashes of the verified reader',
        array_column($read['records'], 'sha256') === array_column($pages[0]['rows'], 'sha256')
        && array_map(static fn(array $e): int => $e['ordinal'], $read['records']) === array_column($pages[0]['rows'], 'ordinal'), 'reader parity');
    $empty = $service->currencyInventory($spaceId, $invId, 'empty', 0, $chain);
    $t->record('a declared empty resource is an exhausted page with a zero verified count, never an aggregate',
        $empty['returned'] === 0 && $empty['resourceCount'] === 0 && $empty['nextAfter'] === null
        && $empty['resourceExhausted'] && !$empty['aggregateComplete'] && $empty['rows'] === [], 'empty resource');
    $reject('an undeclared resource is refused', 'invalid_capture_scope',
        fn() => $service->currencyInventory($spaceId, $invId, 'bank_statements', 0, $chain));
    $reject('a negative cursor is refused', 'invalid_capture_scope',
        fn() => $service->currencyInventory($spaceId, $invId, 'items', -1, $chain));
    $reject('a malformed chain pin is refused', 'invalid_capture_scope',
        fn() => $service->currencyInventory($spaceId, $invId, 'items', 0, 'not-a-chain'));
    $reject('a different chain pin is refused', 'capture_retention_evidence_mismatch',
        fn() => $service->currencyInventory($spaceId, $invId, 'items', 0, str_repeat('0', 64)));
    $replay = $walk(false);
    $t->record('an exact replay returns identical pages and hashes', $replay === $pages
        && $service->currencyInventory($spaceId, $invId, 'items', 0) === $pages[0], 'replay');
    $t->record('inventory reads wrote nothing to staging and left the capture unchanged',
        $tableCounts() === $before && $service->status($spaceId, $invId) === $statusBefore, 'no staging writes');
    $t->check('inventory created no destination contacts', $a, 'GET', $base . '/contacts',
        null, 200, static fn(array $r): bool => $r['contacts'] === []);

    $reject('the same capture is not visible through another workspace', 'capture_not_found',
        fn() => $service->currencyInventory($otherSpaceId, $invId, 'items', 0, $chain));
    $reject('the retained audit path needs a retained capture', 'capture_not_found',
        fn() => $service->currencyInventory($spaceId, $invId, 'items', 0, $chain, true));
    $t->check('grant a second actor manager access', $a, 'POST', '/spaces/' . $spaceId . '/members',
        ['uid' => $b, 'role' => 'manager'], 200);
    $session->setUser($users->get($b));
    $reject('a manager who did not capture cannot use the owner path', 'capture_not_found',
        fn() => $service->currencyInventory($spaceId, $invId, 'items', 0, $chain));
    $session->setUser($users->get($a));
    $service->retain($spaceId, $invId, $chain, true);
    $t->check('make the second actor an auditor', $a, 'POST', '/spaces/' . $spaceId . '/members',
        ['uid' => $b, 'role' => 'auditor'], 200);
    $session->setUser($users->get($b));
    $audit = $walk(true);
    $t->record('retained audit.read reads the same page evidence under its own authority',
        count($audit) === count($pages) && $audit[0]['authority'] === 'retained_audit_read'
        && array_column($audit, 'rows') === array_column($pages, 'rows')
        && array_column($audit, 'counts') === array_column($pages, 'counts')
        && $audit[0]['capture']['state'] === 'retained', 'audit authority');
    $reject('audit.read does not grant the owner imports.read path', 'permission_denied',
        fn() => $service->currencyInventory($spaceId, $invId, 'items', 0, $chain));
    $reject('a foreign workspace without a grant does not disclose capture evidence', 'space_not_found',
        fn() => $service->currencyInventory($otherSpaceId, $invId, 'items', 0, $chain, true));
    $session->setUser($users->get($a));
    $t->check('grant independent audit access in the other workspace', $a, 'POST', '/spaces/' . $otherSpaceId . '/members',
        ['uid' => $b, 'role' => 'auditor'], 200);
    $session->setUser($users->get($b));
    $reject('the audit path stays bound to its workspace despite independent audit access', 'capture_not_found',
        fn() => $service->currencyInventory($otherSpaceId, $invId, 'items', 0, $chain, true));
    $session->setUser($users->get($a));
    $t->check('revoke the independent audit grant', $a, 'DELETE', '/spaces/' . $otherSpaceId . '/members/' . $b, null, 200);
    $t->check('downgrade the second actor to viewer', $a, 'POST', '/spaces/' . $spaceId . '/members',
        ['uid' => $b, 'role' => 'viewer'], 200);
    $session->setUser($users->get($b));
    $reject('a viewer cannot read the retained inventory', 'permission_denied',
        fn() => $service->currencyInventory($spaceId, $invId, 'items', 0, $chain, true));
    $session->setUser($users->get($a));
    $t->check('revoke the inventory fixture membership', $a, 'DELETE', '/spaces/' . $spaceId . '/members/' . $b, null, 200);
    $t->record('retained reads still wrote nothing', $tableCounts() === $before, 'no writes after retention');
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
