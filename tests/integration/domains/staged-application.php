<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || !is_string(getenv('LF_TEST_USER_PASS')) || getenv('LF_TEST_USER_PASS') === '') {
    fwrite(STDERR, "BLOCKED: requires the disposable integration lab\n");
    exit(2);
}
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Import\Interchange\BundleValidator;
use OCA\LibreFinance\Service\SourceInstanceBindingService;
use OCA\LibreFinance\Service\StagedImportService;
use OCA\LibreFinance\Service\StagedSnapshotService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$space = (int)$t->check('create staged-application workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic staged application', 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$other = (int)$t->check('create unrelated staged-application workspace', $b, 'POST', '/spaces',
    ['name' => 'Unrelated synthetic workspace', 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$session = Server::get(IUserSession::class);
$users = Server::get(IUserManager::class);
$previous = $session->getUser();
$session->setUser($users->get($a));
$stage = Server::get(StagedSnapshotService::class);
$bindings = Server::get(SourceInstanceBindingService::class);
$apply = Server::get(StagedImportService::class);
$db = Server::get(IDBConnection::class);
$source = 'synthetic-staged-apply:1';
$cutoff = '2026-12-01T00:00:00Z';
$reject = static function (string $name, string|array $codes, callable $fn) use ($t): void {
    try {
        $fn();
        $t->record($name, false, 'unexpected acceptance');
    } catch (DomainException $e) {
        $t->record($name, in_array($e->getMessage(), (array)$codes, true), $e->getMessage());
    }
};
$countOrigins = static function () use ($db, $space, $source): int {
    $q = $db->getQueryBuilder();
    $q->selectAlias($q->func()->count('*'), 'n')->from('lfm_records')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->eq('source_company_id', $q->createNamedParameter($source)))
        ->andWhere($q->expr()->eq('source_system', $q->createNamedParameter('akaunting')))
        ->andWhere($q->expr()->eq('record_kind', $q->createNamedParameter('contact')));
    $r = $q->executeQuery();
    try { return (int)$r->fetchOne(); } finally { $r->closeCursor(); }
};
$make = static function (int $n): array {
    $id = sprintf('contact-%04d', $n);
    $fields = ['layout' => 'librefinance.neutral.contact.v1',
        'name' => 'Synthetic source ' . $n, 'contact_kind' => 'vendor',
        'email' => 'contact' . $n . '@example.invalid',
        'observed' => ['name' => 'Original synthetic contact ' . $n]];
    $state = 'active';
    $kind = 'master_data';
    if ($n === 151) {
        $state = 'deleted';
        $fields['observed']['deleted_at'] = '2026-11-01 12:00:00';
    }
    if ($n === 152) $fields['email'] = 'invalid';
    if ($n === 153) { unset($fields['layout']); $kind = 'source_only'; }
    return ['id' => $id, 'version' => 'v1', 'kind' => $kind, 'state' => $state,
        'createdAt' => null, 'updatedAt' => null, 'money' => [], 'references' => [],
        'artifacts' => [], 'fields' => $fields];
};
$payload = static function (string $id, array $records) use ($source): array {
    $bytes = json_encode(['format' => BundleValidator::CHUNK_FORMAT, 'id' => $id,
        'workspaceId' => $source, 'resource' => 'contacts', 'records' => $records],
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return [['id' => $id, 'workspaceId' => $source, 'resource' => 'contacts',
        'count' => count($records), 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)], $bytes];
};
$runs = [];
try {
    $run = $stage->start($space, 'akaunting', 'synthetic-staged-apply', $source, $cutoff,
        ['contacts'], ['invoices']);
    $id = $run['id']; $runs[] = $id;
    $reject('unsealed capture cannot supply binding evidence', 'capture_state_conflict',
        fn() => $bindings->inspectCaptureEvidence($space, $id));
    $reject('unsealed capture cannot be reviewed', 'capture_state_conflict',
        fn() => $apply->review($space, $id, 'contacts'));
    $reject('incomplete capture cannot be retained', 'capture_state_conflict',
        fn() => $stage->retain($space, $id, $run['chainSha256'], true));
    $sequence = 0;
    for ($from = 1; $from <= 153; $from += 75) {
        $records = [];
        for ($n = $from; $n <= min(153, $from + 74); ++$n) $records[] = $make($n);
        $run = $stage->append($space, $id, $sequence, ...$payload('page-' . $sequence, $records));
        ++$sequence;
    }
    $run = $stage->finishCapture($space, $id, $sequence, $run['chainSha256'], ['contacts' => 153]);
    $reject('verifying capture cannot be bound', 'capture_state_conflict',
        fn() => $bindings->confirmCapture($space, $id, str_repeat('a', 64)));
    while ($run['state'] === 'verifying') $run = $stage->verifyNext($space, $id);
    $evidence = $bindings->inspectCaptureEvidence($space, $id);
    $digest = $evidence['evidenceDigest'];
    $t->record('sealed evidence is stable and does not attest financial completeness',
        $evidence['capture']['rowCount'] === 153 && !$evidence['sourceAttested']
        && !$evidence['applyAuthorized']
        && hash_equals($digest, $bindings->inspectCaptureEvidence($space, $id)['evidenceDigest']), 'binding evidence');
    $reject('sealed source requires explicit instance binding', 'source_binding_required',
        fn() => $apply->review($space, $id, 'contacts'));
    $reject('wrong evidence digest cannot bind source', 'source_binding_evidence_mismatch',
        fn() => $bindings->confirmCapture($space, $id, str_repeat('f', 64)));
    $session->setUser($users->get($b));
    $reject('another workspace cannot read capture binding evidence', 'capture_not_found',
        fn() => $bindings->inspectCaptureEvidence($other, $id));
    $session->setUser($users->get($a));
    $bound = $bindings->confirmCapture($space, $id, $digest);
    $repeat = $bindings->confirmCapture($space, $id, $digest);
    $t->record('confirmed source namespace binding is idempotent',
        $bound['created'] && !$repeat['created'] && $repeat['revision'] === 1
        && $repeat['evidenceDigest'] === $digest && $countOrigins() === 0, 'binding only');
    $otherCapture = $stage->start($space, 'akaunting', 'different-instance', $source, $cutoff, ['contacts']);
    $runs[] = $otherCapture['id'];
    $otherCapture = $stage->finishCapture($space, $otherCapture['id'], 0,
        $otherCapture['chainSha256'], ['contacts' => 0]);
    $otherCapture = $stage->verifyNext($space, $otherCapture['id']);
    $otherEvidence = $bindings->inspectCaptureEvidence($space, $otherCapture['id']);
    $reject('different instance cannot reuse an existing source namespace', 'source_binding_conflict',
        fn() => $bindings->confirmCapture($space, $otherCapture['id'], $otherEvidence['evidenceDigest']));
    $reject('another instance cannot map against the binding', 'source_binding_conflict',
        fn() => $apply->review($space, $otherCapture['id'], 'contacts'));
    $reject('unavailable resource cannot be mistaken for an empty mapping', 'capture_mapping_resource_unavailable',
        fn() => $apply->review($space, $id, 'invoices'));
    $reject('unsupported resource is not an empty mapping', 'capture_mapping_resource_unsupported',
        fn() => $apply->review($space, $id, 'settlements'));

    $after = 0; $seen = 0; $mapped = 0; $withheld = 0; $created = 0; $pages = 0;
    $firstPlanHash = null;
    $diag = [];
    do {
        $review = $apply->review($space, $id, 'contacts', $after);
        $seen += $review['verified']; $mapped += $review['mapped']; $withheld += $review['withheld'];
        ++$pages;
        foreach ($review['diagnostics'] as $finding) $diag[$finding['recordId']][] = $finding['code'];
        $t->record('page ' . $pages . ' review is bounded and read-only',
            $review['verified'] <= 50 && !$review['writes'] && !$review['applyAuthorized']
            && $review['mapped'] + $review['withheld'] === $review['verified']
            && $countOrigins() === $created, 'review');
        if ($review['mapped'] > 0) {
            $mh = $review['mappingHash'];
            $plan = $apply->plan($space, $id, 'contacts', $after, $mh);
            $ph = $plan['plan']['planHash'];
            $t->record('page ' . $pages . ' plan is exact and nonmutating',
                $plan['plan']['ready'] && $plan['plan']['total'] === $review['mapped']
                && $countOrigins() === $created, 'native plan');
            if ($firstPlanHash === null) {
                $firstPlanHash = $ph;
                $reject('staged apply requires explicit confirmation', 'import_confirmation_required',
                    fn() => $apply->apply($space, $id, 'contacts', $after, $mh, $ph, false));
                $reject('stale mapping cannot be planned', 'import_mapping_stale',
                    fn() => $apply->plan($space, $id, 'contacts', $after, str_repeat('0', 64)));
                $reject('native application requires durable retention of original evidence', 'capture_retention_required',
                    fn() => $apply->apply($space, $id, 'contacts', $after, $mh, $ph, true));
                $reject('retention requires explicit confirmation', 'import_confirmation_required',
                    fn() => $stage->retain($space, $id, $run['chainSha256'], false));
                $reject('retention requires exact capture evidence', 'capture_retention_evidence_mismatch',
                    fn() => $stage->retain($space, $id, str_repeat('0', 64), true));
                $retained = $stage->retain($space, $id, $run['chainSha256'], true);
                $t->record('retention is immutable, idempotent and preserves the reviewed binding and plan',
                    $retained['state'] === 'retained' && $retained['retainedAt'] > 0
                    && $retained === $stage->retain($space, $id, $run['chainSha256'], true)
                    && $bindings->inspectCaptureEvidence($space, $id)['evidenceDigest'] === $digest
                    && $apply->plan($space, $id, 'contacts', $after, $mh)['plan']['planHash'] === $ph
                    && $countOrigins() === 0, 'retention');
            } else {
                $reject('another page plan hash cannot authorize this page', 'import_mapping_stale',
                    fn() => $apply->apply($space, $id, 'contacts', $after, $mh, $firstPlanHash, true));
            }
            $result = $apply->apply($space, $id, 'contacts', $after, $mh, $ph, true);
            $created += $result['created'];
            $replay = $apply->apply($space, $id, 'contacts', $after, $mh, $ph, true);
            $t->record('page ' . $pages . ' application and exact-plan replay have no duplicate effect',
                $result['complete'] && $result['created'] === $review['mapped']
                && $replay['created'] === 0 && $replay['complete'] && $countOrigins() === $created, 'native apply');
        } else {
            $reject('withheld-only page cannot be applied', 'capture_page_no_mapping',
                fn() => $apply->plan($space, $id, 'contacts', $after, $review['mappingHash']));
        }
        if ($review['nextAfter'] !== null && $review['nextAfter'] <= $after) {
            throw new RuntimeException('invalid staged application continuation');
        }
        $after = $review['nextAfter'];
    } while ($after !== null);
    $t->record('all 153 source contacts reviewed; exactly 150 applied and 3 individually withheld',
        $seen === 153 && $mapped === 150 && $withheld === 3 && $created === 150 && $pages === 4
        && isset($diag['contact-0151'], $diag['contact-0152'], $diag['contact-0153'])
        && $countOrigins() === 150, 'complete scoped review');
    $q = $db->getQueryBuilder();
    $q->select('m.source_record_id', 'c.name')->from('lfm_records', 'm')
        ->innerJoin('m', 'lf_contacts', 'c', $q->expr()->eq('m.target_id', 'c.id'))
        ->where($q->expr()->eq('m.space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->eq('c.space_id', 'm.space_id'))
        ->andWhere($q->expr()->eq('m.source_company_id', $q->createNamedParameter($source)))
        ->andWhere($q->expr()->eq('m.record_kind', $q->createNamedParameter('contact')));
    $rows = $q->executeQuery()->fetchAllAssociative();
    $expected = [];
    for ($n = 1; $n <= 150; ++$n) $expected[sprintf('contact-%04d', $n)] = 'Synthetic source ' . $n;
    $actual = array_column($rows, 'name', 'source_record_id');
    ksort($actual, SORT_STRING);
    $t->record('destination names and durable source identities match independently expected records',
        $actual === $expected, 'destination equivalence');
    // Provenance: a reused origin must carry the verified instance. A legacy NULL
    // origin (pre-binding or public normalized import) and a different instance
    // fail closed in plan and apply with no partial writes; the verified replay
    // is idempotent. Nothing is inferred from timestamps or amounts.
    $originRows = static function () use ($db, $space, $source): array {
        $q = $db->getQueryBuilder();
        $q->select('source_record_id', 'target_id', 'payload_hash', 'created_at', 'created_by', 'source_instance_id')
            ->from('lfm_records')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('source_company_id', $q->createNamedParameter($source)))
            ->andWhere($q->expr()->eq('source_system', $q->createNamedParameter('akaunting')))
            ->andWhere($q->expr()->eq('record_kind', $q->createNamedParameter('contact')))
            ->orderBy('source_record_id');
        return $q->executeQuery()->fetchAllAssociative();
    };
    $setOrigin = static function (?string $instance) use ($db, $space, $source): void {
        $q = $db->getQueryBuilder();
        $q->update('lfm_records')->set('source_instance_id', $q->createNamedParameter($instance, $instance === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR))
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('source_company_id', $q->createNamedParameter($source)))
            ->andWhere($q->expr()->eq('source_system', $q->createNamedParameter('akaunting')))
            ->andWhere($q->expr()->eq('record_kind', $q->createNamedParameter('contact')))
            ->executeStatement();
    };
    $contactCount = static function () use ($db, $space): int {
        $q = $db->getQueryBuilder();
        $q->selectAlias($q->func()->count('*'), 'n')->from('lf_contacts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)));
        $r = $q->executeQuery();
        try { return (int)$r->fetchOne(); } finally { $r->closeCursor(); }
    };
    $provReview = $apply->review($space, $id, 'contacts', 0);
    $provMh = $provReview['mappingHash'];
    $provPlan = $apply->plan($space, $id, 'contacts', 0, $provMh)['plan']['planHash'];
    $provBefore = $originRows();
    $provContacts = $contactCount();
    $verifiedInstance = 'synthetic-staged-apply';
    $t->record('applied origins carry the verified source instance',
        is_string($verifiedInstance) && $verifiedInstance !== '' && $provBefore !== []
        && count(array_filter($provBefore, static fn(array $r): bool => $r['source_instance_id'] === $verifiedInstance)) === count($provBefore),
        'origin provenance');
    foreach ([null, 'different-source-instance'] as $badOrigin) {
        $label = $badOrigin === null ? 'legacy NULL origin' : 'different-instance origin';
        $setOrigin($badOrigin);
        $mutated = $originRows();
        $reject($label . ' is not reused by plan', 'source_origin_unproven',
            fn() => $apply->plan($space, $id, 'contacts', 0, $provMh));
        $reject($label . ' is not reused by apply', 'source_origin_unproven',
            fn() => $apply->apply($space, $id, 'contacts', 0, $provMh, $provPlan, true));
        $t->record($label . ' leaves origins, timestamps and destination rows untouched',
            $originRows() === $mutated && $contactCount() === $provContacts, 'no partial writes');
    }
    $setOrigin($verifiedInstance);
    $verifiedReplay = $apply->apply($space, $id, 'contacts', 0, $provMh, $provPlan, true);
    $t->record('same verified source replay is idempotent with identical origins and timestamps',
        $verifiedReplay['created'] === 0 && $verifiedReplay['complete'] && $originRows() === $provBefore
        && $contactCount() === $provContacts, 'verified replay');
    $reject('ordinary cleanup cannot remove retained source history', 'capture_retained',
        fn() => $stage->discardNext($space, $id));
    $t->record('all original source identities remain discoverable after native application',
        $stage->listRetained($space)['captures'][0]['id'] === $id
        && $stage->status($space, $id)['rowCount'] === 153
        && $countOrigins() === 150, 'retained coverage');
    // Audit uses the existing audit.read capability, independently of capture
    // ownership. Viewers and unrelated workspaces must not see source bodies.
    $t->check('grant the second actor audit access', $a, 'POST', '/spaces/' . $space . '/members',
        ['uid' => $b, 'role' => 'auditor'], 200);
    $session->setUser($users->get($b));
    $listed = $stage->listRetained($space);
    $count = 0;
    $after = 0;
    $deleted = null;
    do {
        $history = $stage->readRetained($space, $id, 'contacts', $after, 7);
        foreach ($history['records'] as $entry) {
            ++$count;
            if ($entry['record']->id === 'contact-0151') $deleted = $entry;
        }
        $after = $history['nextAfter'];
    } while ($after !== null);
    $t->record('authorized auditor reads every original record including the deleted contact and its deletion timestamp',
        count($listed['captures']) === 1 && $listed['captures'][0]['id'] === $id
        && $count === 153 && $deleted['record']->state === 'deleted'
        && $deleted['record']->fields->observed->deleted_at === '2026-11-01 12:00:00'
        && $deleted['record']->fields->observed->name === 'Original synthetic contact 151'
        && preg_match('/^[a-f0-9]{64}$/D', $deleted['sha256']) === 1, 'retained original body');
    $reject('auditor cannot use historical data to apply native records', 'permission_denied',
        fn() => $apply->review($space, $id, 'contacts'));
    $reject('auditor cannot discard retained source', 'permission_denied',
        fn() => $stage->discardNext($space, $id));
    $reject('an auditor in another workspace cannot read the retained capture', 'capture_not_found',
        fn() => $stage->readRetained($other, $id, 'contacts'));
    $t->record('other workspace lists no retained capture', $stage->listRetained($other)['captures'] === [], 'workspace isolation');
    $session->setUser($users->get($a));
    $t->check('downgrade second actor to viewer', $a, 'POST', '/spaces/' . $space . '/members',
        ['uid' => $b, 'role' => 'viewer'], 200);
    $session->setUser($users->get($b));
    $reject('viewer cannot read audit source data', 'permission_denied',
        fn() => $stage->readRetained($space, $id, 'contacts'));
    $reject('viewer cannot discover retained captures', 'permission_denied',
        fn() => $stage->listRetained($space));
    $session->setUser($users->get($a));
    $t->check('revoke audit fixture membership', $a, 'DELETE', '/spaces/' . $space . '/members/' . $b, null, 200);
} finally {
    // Retained fixtures deliberately survive stage cleanup until the owned
    // disposable integration database is removed. Other captures are cleaned.
    $session->setUser($users->get($a));
    foreach ($runs as $runId) {
        try {
            if ($stage->status($space, $runId)['state'] === 'retained') continue;
            $discard = $stage->discardNext($space, $runId);
            while ($discard['state'] === 'discarding') $discard = $stage->discardNext($space, $runId);
        } catch (DomainException $e) {
            if ($e->getMessage() !== 'capture_not_found') throw $e;
        }
    }
    $session->setUser($previous);
}
$t->finish();
