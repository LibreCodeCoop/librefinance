<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Neutral attachment relationships linked as Nextcloud Files evidence (#443): permissions,
// cross-workspace refusal, deleted or foreign files, no write on preview and replay without a
// second link. Real synthetic files through native WebDAV; no binary extraction, no upload by
// the app and no financial effect. Runs against the same supported databases as the other suites.
require_once dirname(__DIR__, 4) . '/lib/base.php';
require_once __DIR__ . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance';
$tag = bin2hex(random_bytes(5));
$space = $t->check('create the attachment workspace', $a, 'POST', '/spaces',
    ['name' => 'Attachment links ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$other = $t->check('create a second workspace', $a, 'POST', '/spaces',
    ['name' => 'Attachment links other ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . (int)$space['id'];
$otherBase = '/spaces/' . (int)$other['id'];
$ws = 'ev-' . $tag;
$name = 'lf-evlink-' . $tag . '.txt';
$bytes = 'synthetic attachment evidence ' . $tag;
$cleanup = static function () use ($t, $a, $name): void {
    try {
        $t->davDelete($a, $name);
    } catch (\Throwable) {
        // Best effort: the synthetic fixture may already be gone.
    }
};
register_shutdown_function($cleanup);
$t->record('the synthetic file is uploaded', $t->davPut($a, $name, $bytes)['code'] === 201, 'native WebDAV');
$fileId = $t->davFileId($a, $name);
$encode = static fn(mixed $v): string => json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$ref = static fn(string $resource, string $id, string $role): array => ['workspaceId' => $ws,
    'resource' => $resource, 'id' => $id, 'role' => $role, 'type' => 'reference'];
$record = static fn(string $id, string $kind, array $money, array $refs, array $fields): array => [
    'id' => $id, 'version' => 'v1', 'kind' => $kind, 'state' => 'active', 'createdAt' => null,
    'updatedAt' => null, 'money' => $money, 'references' => $refs, 'artifacts' => [], 'fields' => $fields];
$groups = [
    'contacts' => [$record('vendor-1', 'master_data', [], [], ['observed' => ['name' => 'Synthetic vendor', 'kind' => 'vendor']])],
    'bills' => [$record('bill-1', 'commercial_document',
        [['role' => 'total', 'minor' => '1000', 'currency' => 'BRL', 'scale' => 2],
            ['role' => 'paid', 'minor' => '0', 'currency' => 'BRL', 'scale' => 2]],
        [$ref('contacts', 'vendor-1', 'contact')],
        ['observed' => ['number' => 'EV-' . strtoupper(substr(md5($ws), 0, 6)), 'issue_on' => '2026-01-05',
            'due_on' => '2026-02-05', 'status' => 'open', 'country' => 'BR']])],
    'attachments' => [$record('att-1', 'source_only', [], [$ref('bills', 'bill-1', 'subject')],
        ['layout' => 'librefinance.neutral.attachment.v1', 'origin_id' => 'att-1', 'subject_type' => 'bill',
            'role' => 'original', 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)])],
];
$resources = [];
$descriptors = [];
$texts = [];
foreach ($groups as $resource => $records) {
    $resources[] = ['resource' => $resource, 'status' => 'complete', 'count' => count($records)];
    $id = 'ev-c' . (count($descriptors) + 1);
    $text = $encode(['format' => 'librefinance.interchange.chunk.v1', 'id' => $id, 'workspaceId' => $ws,
        'resource' => $resource, 'records' => $records]);
    $texts[$id] = $text;
    $descriptors[] = ['id' => $id, 'workspaceId' => $ws, 'resource' => $resource, 'count' => count($records),
        'bytes' => strlen($text), 'sha256' => hash('sha256', $text)];
}
$manifest = $encode(['format' => 'librefinance.interchange.v1',
    'source' => ['system' => 'generic', 'instanceId' => 'ev-inst', 'version' => '1'], 'snapshotId' => 'ev-snap',
    'cutoff' => '2026-01-31T00:00:00Z', 'workspaces' => [['id' => $ws, 'resources' => $resources]],
    'chunks' => $descriptors, 'artifacts' => []]);
$req = ['bundleJson' => $encode(['manifest' => $manifest, 'chunks' => $texts]), 'sourceWorkspaceId' => $ws];
$maps = [['recordId' => 'att-1', 'fileId' => $fileId, 'subjectId' => 'bill-dest-1']];
$plan = $base . '/neutral-import/attachments-plan';
$link = $base . '/neutral-import/attachments-link';
$count = static function () use ($t, $a, $space): int {
    $v = $t->check('count the persisted attachment evidence', $a, 'GET', '/evidence/v1/spaces/' . (int)$space['id']
        . '/evidence?subjectType=bill&subjectId=bill-dest-1', null, 200, static fn(array $r): bool => is_array($r['evidence'] ?? null));
    return count($v['evidence']);
};

$t->checkModule('the preview of an unbound source company is refused', $a, $app, 'POST', $plan,
    $req + ['mappings' => $maps], 422);
$t->checkModule('the source instance is bound explicitly', $a, $app, 'POST', $base . '/source-bindings',
    $req + ['sourceCompanyId' => $ws, 'evidenceDigest' => hash('sha256', $manifest), 'expectedRevision' => 0], 200);
$t->checkModule('the binding of one workspace never serves another (cross-workspace)', $a, $app, 'POST',
    $otherBase . '/neutral-import/attachments-plan', $req + ['mappings' => $maps], 422);
$t->checkModule('a user outside the workspace cannot preview', $b, $app, 'POST', $plan, $req + ['mappings' => $maps], 404);
$prev = $t->checkModule('the preview verifies the exact live size and SHA-256', $a, $app, 'POST', $plan,
    $req + ['mappings' => $maps], 200, static fn(array $v): bool => $v['writes'] === false
        && $v['summary'] === ['verified' => 1, 'missing' => 0, 'mismatch' => 0, 'unsupported' => 0]
        && $v['entries'][0]['observedSha256'] === hash('sha256', $bytes)
        && $v['entries'][0]['observedSize'] === strlen($bytes));
$t->record('the preview wrote nothing', $count() === 0, 'count ' . $count());
$body = $req + ['mappings' => $maps, 'digest' => $prev['digest'], 'workspaceRevision' => $prev['workspaceRevision'],
    'confirmed' => true];

// Native file access of another member: a workspace role never grants file access.
$t->check('B is granted the operator role', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$foreign = $t->requestModule($b, $app, 'POST', $plan, $req + ['mappings' => $maps]);
$t->record('a member without native file access never verifies the owner file',
    $foreign['code'] === 403 || ($foreign['code'] === 200 && ($foreign['body']['summary']['verified'] ?? 1) === 0),
    'HTTP ' . $foreign['code']);
$t->check('B is removed again', $a, 'DELETE', $base . '/members/' . $b, null, 200);

// A file deleted after the preview refuses the confirmation and writes nothing.
$t->davDelete($a, $name);
$t->checkModule('a deleted file makes the preview digest stale and writes nothing', $a, $app, 'POST', $link, $body, 409);
$t->record('no reference exists after the refused link', $count() === 0, 'count ' . $count());
$t->record('the synthetic file is uploaded again', $t->davPut($a, $name, $bytes)['code'] === 201, 'native WebDAV');
$fileId = $t->davFileId($a, $name);
$maps = [['recordId' => 'att-1', 'fileId' => $fileId, 'subjectId' => 'bill-dest-1']];
$prev = $t->checkModule('the preview of the restored file is verified again', $a, $app, 'POST', $plan,
    $req + ['mappings' => $maps], 200, static fn(array $v): bool => $v['summary']['verified'] === 1);
$body = $req + ['mappings' => $maps, 'digest' => $prev['digest'], 'workspaceRevision' => $prev['workspaceRevision'],
    'confirmed' => true];
$t->checkModule('the confirmed link creates exactly one reference', $a, $app, 'POST', $link, $body, 200,
    static fn(array $v): bool => $v['linked'] === 1 && $v['results'][0]['result'] === 'linked');
$t->record('one reference is persisted', $count() === 1, 'count ' . $count());
$t->checkModule('a replay reports linked without a second row', $a, $app, 'POST', $link, $body, 200,
    static fn(array $v): bool => $v['linked'] === 1 && $v['results'][0]['result'] === 'linked');
$t->record('the replay persisted no duplicate', $count() === 1, 'count ' . $count());

// The same source identity with a different destination subject is refused atomically: no second
// evidence row, no reassignment of the bound origin (evidence_origin_conflict, 409, nothing written).
$countOf = static function (string $subject) use ($t, $a, $space): int {
    $v = $t->check('count the evidence of ' . $subject, $a, 'GET', '/evidence/v1/spaces/' . (int)$space['id']
        . '/evidence?subjectType=bill&subjectId=' . $subject, null, 200, static fn(array $r): bool => is_array($r['evidence'] ?? null));
    return count($v['evidence']);
};
$mapsOther = [['recordId' => 'att-1', 'fileId' => $fileId, 'subjectId' => 'bill-dest-2']];
$prevOther = $t->checkModule('the preview of the same source at another subject is verified', $a, $app, 'POST', $plan,
    $req + ['mappings' => $mapsOther], 200, static fn(array $v): bool => $v['summary']['verified'] === 1);
$bodyOther = $req + ['mappings' => $mapsOther, 'digest' => $prevOther['digest'],
    'workspaceRevision' => $prevOther['workspaceRevision'], 'confirmed' => true];
$t->checkModule('the same source identity at another subject is refused as a conflict', $a, $app, 'POST', $link,
    $bodyOther, 409);
$t->record('no second evidence row exists for the other subject', $countOf('bill-dest-2') === 0,
    'count ' . $countOf('bill-dest-2'));
$t->record('the bound reference is unchanged', $count() === 1, 'count ' . $count());
$t->checkModule('the original pair still replays as linked', $a, $app, 'POST', $link, $body, 200,
    static fn(array $v): bool => $v['linked'] === 1 && $v['results'][0]['result'] === 'linked');
$t->record('the replay after the refusal persisted no duplicate', $count() === 1, 'count ' . $count());
$cleanup();

// Legacy evidence rows (#443): rows written by an older release have no source_origin column at all.
// The index and column are dropped, the legacy rows are written as that release wrote them, and the
// real migration step then upgrades the populated table: it must report a schema change, leave the
// rows byte-identical with a NULL origin and the unique (space_id, source_origin) key must treat
// NULLs as distinct on SQLite, MySQL, MariaDB and PostgreSQL.
\OC_App::loadApp('librefinance');
$evDb = \OC::$server->get(\OCP\IDBConnection::class);
$legacy = [];
foreach ([1, 2, 3] as $n) {
    $legacy[$n] = ['space_id' => (int)$space['id'], 'evidence_id' => 'legacy-' . $tag . '-' . $n,
        'subject_type' => 'bill', 'subject_id' => 'legacy-bill-' . $n, 'file_id' => 900000 + $n,
        'version_id' => 'legacy-v' . $n, 'sha256' => hash('sha256', 'legacy ' . $tag . $n), 'kind' => 'original',
        'state' => 'active', 'created_by' => $a, 'created_at' => time()];
}
$legacyRows = static function (bool $withOrigin) use ($evDb, $space, $tag): array {
    $q = $evDb->getQueryBuilder();
    $cols = ['evidence_id', 'file_id', 'version_id', 'sha256'];
    if ($withOrigin) {
        $cols[] = 'source_origin';
    }
    $q->select(...$cols)->from('lf_evidence')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter((int)$space['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->like('evidence_id', $q->createNamedParameter('legacy-' . $tag . '-%')))
        ->orderBy('evidence_id', 'ASC');
    return $q->executeQuery()->fetchAllAssociative();
};
$insertLegacy = static function (array $row) use ($evDb): void {
    $q = $evDb->getQueryBuilder();
    $values = [];
    foreach ($row as $column => $value) {
        $values[$column] = $q->createNamedParameter($value,
            is_int($value) ? \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT : \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR);
    }
    $q->insert('lf_evidence')->values($values)->executeStatement();
};
$step = new \OCA\LibreFinance\Migration\Version005200Date20261214025255();
$output = new \OC\Migration\SimpleOutput(\OC::$server->get(\Psr\Log\LoggerInterface::class), 'librefinance');
// SchemaWrapper and migrateToSchema need the core connection, not the IDBConnection adapter.
$schemaDb = \OC::$server->get(\OC\DB\Connection::class);
$wrapper = static fn() => new \OC\DB\SchemaWrapper($schemaDb);
$upgrade = static function () use ($step, $output, $wrapper, $schemaDb): bool {
    $schema = $step->changeSchema($output, $wrapper, []);
    if ($schema === null) {
        return false;
    }
    $schemaDb->migrateToSchema($schema->getWrappedSchema());
    return true;
};
$downgraded = false;
try {
    $old = $wrapper();
    $table = $old->getTable('lf_evidence');
    if ($table->hasIndex('lf_ev_origin')) {
        $table->dropIndex('lf_ev_origin');
    }
    if ($table->hasColumn('source_origin')) {
        $table->dropColumn('source_origin');
    }
    $schemaDb->migrateToSchema($old->getWrappedSchema());
    $downgraded = true;
    foreach ([1, 2] as $n) {
        $insertLegacy($legacy[$n]);
    }
    $before = $legacyRows(false);
    $t->record('two legacy rows exist in the table without the origin column', count($before) === 2,
        'rows ' . count($before));
    $applied = $upgrade();
    $t->record('the migration step upgrades the populated legacy table', $applied === true, 'schema changed');
    $after = $legacyRows(true);
    $t->record('legacy rows keep identical evidence, file, version and hash and a NULL origin',
        count($after) === 2 && $after[0]['source_origin'] === null && $after[1]['source_origin'] === null
        && array_map(static fn(array $r): array => array_diff_key($r, ['source_origin' => 1]), $after) === $before
        && (int)$after[0]['file_id'] === 900001 && $after[0]['sha256'] === $legacy[1]['sha256'],
        'rows ' . count($after));
    $insertLegacy($legacy[3]);
    $third = $legacyRows(true);
    $t->record('a further NULL origin in the same workspace is accepted (NULLs are distinct)',
        count($third) === 3 && $third[2]['source_origin'] === null, 'rows ' . count($third));
    $t->record('re-running the migration schema step is idempotent', $upgrade() === false, 'schema step');
} catch (\Throwable $e) {
    $t->record('the legacy evidence upgrade checks complete', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    if ($downgraded) {
        try {
            $upgrade();
        } catch (\Throwable) {
            // Best effort: the schema is restored on the next migration run.
        }
    }
}
$purge = $evDb->getQueryBuilder();
$purge->delete('lf_evidence')
    ->where($purge->expr()->eq('space_id', $purge->createNamedParameter((int)$space['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->andWhere($purge->expr()->like('evidence_id', $purge->createNamedParameter('legacy-' . $tag . '-%')))
    ->executeStatement();
$t->finish();
