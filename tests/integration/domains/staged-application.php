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
// ---------------------------------------------------------------------------
// Independent-review regressions, in a separate test-owned workspace so the
// assertions and the retained-capture list of the workspace above are untouched.
// 1. A legacy NULL origin written by the real unbound public ImportService is
//    never reused by a staged application, including referenced dependencies.
// 2. A retained tax rule mapped from one revision is never silently reused by a
//    document captured against a changed revision of the same source tax rule.
// ---------------------------------------------------------------------------
$session->setUser($users->get($a));
$rvSpace = (int)$t->check('create staged-provenance regression workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic staged provenance regression', 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$rvImport = Server::get(\OCA\LibreFinance\Service\ImportService::class);
$rvRuns = [];
try {
    $rvMoney = static fn(string $role, string $minor): array =>
        ['role' => $role, 'minor' => $minor, 'currency' => 'BRL', 'scale' => 2];
    $rvRef = static fn(string $ws, string $resource, string $rid, string $role, string $type = 'reference'): array =>
        ['workspaceId' => $ws, 'resource' => $resource, 'id' => $rid, 'role' => $role, 'type' => $type];
    $rvRecord = static function (string $resource, string $rid, array $fields, array $refs = [], array $money = []): array {
        $layout = \OCA\LibreFinance\Import\Interchange\NeutralRecordLayout::forResource($resource);
        return ['id' => $rid, 'version' => 'v1', 'kind' => $layout['kind'], 'state' => 'active',
            'createdAt' => null, 'updatedAt' => null, 'money' => $money, 'references' => $refs, 'artifacts' => [],
            'fields' => ['layout' => $layout['id']] + $fields];
    };
    // A positive base of 900 minor units: 10.00% and 10.01% both round to 90 minor units
    // tax, so the rounded document totals are identical for either revision.
    $rvRound = static fn(int $base, int $bps): int => intdiv($base * $bps + 5000, 10000);
    $rvFixture = static function (string $ws, int $rateBps, bool $categories, ?string $bill)
        use ($rvRecord, $rvRef, $rvMoney): array {
        $suffix = strtoupper(substr(hash('sha256', $ws), 0, 8));
        $out = ['contacts' => [$rvRecord('contacts', 'supplier',
            ['name' => 'Synthetic supplier', 'contact_kind' => 'vendor'])]];
        if ($categories) {
            $out['categories'] = [
                $rvRecord('categories', 'rv-child', ['code' => 'RV-CHILD' . '-' . $suffix, 'name' => 'Synthetic child',
                    'category_kind' => 'expense'], [$rvRef($ws, 'categories', 'rv-parent', 'parent_category')]),
                $rvRecord('categories', 'rv-parent', ['code' => 'RV-PARENT' . '-' . $suffix, 'name' => 'Synthetic parent',
                    'category_kind' => 'expense']),
            ];
        }
        $out['tax_rules'] = [$rvRecord('tax_rules', 'tax-valid', ['code' => 'RV-TAX' . '-' . $suffix, 'valid_from' => '2026-01-01',
            'valid_through' => '2026-12-31', 'label' => 'Synthetic tax', 'country' => 'BR', 'tax_kind' => 'vat',
            'rate_bps' => $rateBps, 'inclusive' => false, 'source_ref' => 'synthetic-test-evidence'])];
        if ($bill !== null) {
            $out['bills'] = [$rvRecord('bills', $bill, ['number' => 'RV ' . strtoupper($bill), 'issue_on' => '2026-03-01',
                'due_on' => '2026-03-31', 'status' => 'open', 'country' => 'BR'],
                [$rvRef($ws, 'contacts', 'supplier', 'supplier')],
                [$rvMoney('total', '990'), $rvMoney('subtotal', '900'), $rvMoney('tax', '90'), $rvMoney('paid', '0')])];
            $out['bill_lines'] = [$rvRecord('bill_lines', $bill . '-line', ['description' => 'Synthetic two-unit service',
                'quantity' => '2', 'tax_evidence' => 'rules'],
                [$rvRef($ws, 'bills', $bill, 'bill', 'parent'), $rvRef($ws, 'tax_rules', 'tax-valid', 'tax_rule')],
                [$rvMoney('unit_price', '500'), $rvMoney('discount', '100')])];
        }
        return $out;
    };
    $rvSeal = function (string $ws, string $instance, array $records) use (&$rvRuns, $stage, $rvSpace, $cutoff): array {
        $run = $stage->start($rvSpace, 'akaunting', $instance, $ws, $cutoff, array_keys($records));
        $cid = $run['id'];
        $rvRuns[] = $cid;
        $seq = 0;
        $counts = [];
        foreach ($records as $resource => $entries) {
            $counts[$resource] = count($entries);
            $chunk = 'rv-' . $seq;
            $bytes = json_encode(['format' => BundleValidator::CHUNK_FORMAT, 'id' => $chunk, 'workspaceId' => $ws,
                'resource' => $resource, 'records' => $entries],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $run = $stage->append($rvSpace, $cid, $seq++, ['id' => $chunk, 'workspaceId' => $ws,
                'resource' => $resource, 'count' => count($entries), 'bytes' => strlen($bytes),
                'sha256' => hash('sha256', $bytes)], $bytes);
        }
        $run = $stage->finishCapture($rvSpace, $cid, $seq, $run['chainSha256'], $counts);
        while ($run['state'] === 'verifying') $run = $stage->verifyNext($rvSpace, $cid);
        return [$cid, $run];
    };
    $rvBindRetain = function (string $cid, array $run) use ($bindings, $stage, $rvSpace): void {
        $bindings->confirmCapture($rvSpace, $cid, $bindings->inspectCaptureEvidence($rvSpace, $cid)['evidenceDigest']);
        $stage->retain($rvSpace, $cid, $run['chainSha256'], true);
    };
    $rvApplyAll = function (string $cid, array $resources) use ($apply, $rvSpace): array {
        $created = [];
        foreach ($resources as $resource) {
            $created[$resource] = 0;
            $cursor = 0;
            do {
                $review = $apply->review($rvSpace, $cid, $resource, $cursor);
                if ($review['mapped'] > 0) {
                    $planned = $apply->plan($rvSpace, $cid, $resource, $cursor, $review['mappingHash']);
                    if (!$planned['plan']['ready']) {
                        throw new RuntimeException('regression plan blocked for ' . $resource);
                    }
                    $created[$resource] += $apply->apply($rvSpace, $cid, $resource, $cursor,
                        $review['mappingHash'], $planned['plan']['planHash'], true)['created'];
                }
                if ($review['nextAfter'] !== null && $review['nextAfter'] <= $cursor) {
                    throw new RuntimeException('invalid regression continuation');
                }
                $cursor = $review['nextAfter'];
            } while ($cursor !== null);
        }
        return $created;
    };
    $rvCount = static function (string $table) use ($db, $rvSpace): int {
        $q = $db->getQueryBuilder();
        $q->selectAlias($q->func()->count('*'), 'n')->from($table)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($rvSpace, IQueryBuilder::PARAM_INT)));
        $r = $q->executeQuery();
        try { return (int)$r->fetchOne(); } finally { $r->closeCursor(); }
    };
    $rvOrigins = static function (string $ws) use ($db, $rvSpace): array {
        $q = $db->getQueryBuilder();
        $q->select('record_kind', 'source_record_id', 'target_id', 'payload_hash', 'created_at', 'created_by', 'source_instance_id')
            ->from('lfm_records')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($rvSpace, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('source_company_id', $q->createNamedParameter($ws)))
            ->andWhere($q->expr()->eq('source_system', $q->createNamedParameter('akaunting')))
            ->orderBy('record_kind')->addOrderBy('source_record_id');
        return $q->executeQuery()->fetchAllAssociative();
    };
    $rvDestination = static fn(): array => [$rvCount('lf_contacts'), $rvCount('lf_categories'),
        $rvCount('lfi_tax_rules'), $rvCount('lfi_invoices'), $rvCount('lfi_invoice_lines')];

    // --- 1. NULL origin from the real unbound public writer -----------------
    $ws1 = 'synthetic-null-origin:1';
    $inst1 = 'synthetic-null-origin';
    $suffix = strtoupper(substr(hash('sha256', $ws1), 0, 8));
    $publicJson = json_encode(['format' => 'librefinance.normalized.v1',
        'source' => ['system' => 'akaunting', 'companyId' => $ws1],
        'contacts' => [['sourceId' => 'supplier', 'name' => 'Synthetic supplier', 'kind' => 'vendor']],
        'categories' => [['sourceId' => 'rv-parent', 'code' => 'RV-PARENT' . '-' . $suffix, 'name' => 'Synthetic parent', 'kind' => 'expense']],
        'taxRules' => [['sourceId' => 'tax-valid', 'code' => 'RV-TAX' . '-' . $suffix, 'label' => 'Synthetic tax', 'country' => 'BR',
            'kind' => 'vat', 'rateBps' => 1000, 'inclusive' => false, 'validFrom' => '2026-01-01',
            'validThrough' => '2026-12-31', 'sourceRef' => 'synthetic-test-evidence']]],
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $publicPreview = $rvImport->preview($rvSpace, $publicJson);
    $publicResult = $rvImport->apply($rvSpace, $publicJson, $publicPreview['previewHash'], true);
    $nullOrigins = $rvOrigins($ws1);
    $t->record('real unbound public import stores NULL source_instance_id for contact, category and tax rule origins',
        $publicResult['created'] === 3 && $publicResult['complete'] && count($nullOrigins) === 3
        && array_column($nullOrigins, 'record_kind') === ['category', 'contact', 'taxRule']
        && count(array_filter($nullOrigins, static fn(array $r): bool => $r['source_instance_id'] === null)) === 3,
        'unbound origin evidence');
    [$nullCapture, $nullRun] = $rvSeal($ws1, $inst1, $rvFixture($ws1, 1000, true, 'bill-null'));
    $t->record('sealing the capture before binding does not alter the NULL origins',
        $rvOrigins($ws1) === $nullOrigins, 'origins before binding');
    $rvBindRetain($nullCapture, $nullRun);
    $beforeNull = [$rvOrigins($ws1), $rvDestination(), $rvCount('lfm_records')];
    $nullPlan = [];
    $nullApply = [];
    $nullMapped = [];
    $nullDiagnostics = [];
    foreach (['contacts', 'categories', 'tax_rules', 'bills'] as $resource) {
        $cursor = 0;
        do {
            $review = $apply->review($rvSpace, $nullCapture, $resource, $cursor);
            $nullDiagnostics[$resource][] = $review['diagnostics'];
            if ($review['mapped'] > 0) {
                $nullMapped[$resource] = ($nullMapped[$resource] ?? 0) + $review['mapped'];
                try {
                    $apply->plan($rvSpace, $nullCapture, $resource, $cursor, $review['mappingHash']);
                    $nullPlan[$resource][] = 'accepted';
                } catch (DomainException $e) {
                    $nullPlan[$resource][] = $e->getMessage();
                }
                try {
                    // The origin check precedes plan-hash comparison, so any well-formed hash reaches it.
                    $apply->apply($rvSpace, $nullCapture, $resource, $cursor, $review['mappingHash'], str_repeat('a', 64), true);
                    $nullApply[$resource][] = 'accepted';
                } catch (DomainException $e) {
                    $nullApply[$resource][] = $e->getMessage();
                }
            }
            $cursor = $review['nextAfter'];
        } while ($cursor !== null);
    }
    foreach (['contacts', 'categories', 'tax_rules', 'bills'] as $resource) {
        $t->record('unbound NULL origin is rejected by staged plan for ' . $resource
            . ($resource === 'bills' ? ' through its referenced contact and tax rule dependencies' : ''),
            ($nullMapped[$resource] ?? 0) > 0
            && count(array_unique($nullPlan[$resource] ?? [])) === 1 && ($nullPlan[$resource][0] ?? '') === 'source_origin_unproven',
            json_encode([$nullPlan[$resource] ?? null, $nullDiagnostics[$resource] ?? []]));
        $t->record('unbound NULL origin is rejected by staged apply for ' . $resource,
            count(array_unique($nullApply[$resource] ?? [])) === 1 && ($nullApply[$resource][0] ?? '') === 'source_origin_unproven',
            json_encode($nullApply[$resource] ?? null));
    }
    $t->record('rejected NULL-origin staged plan and apply preserve full origin rows and destination counts',
        [$rvOrigins($ws1), $rvDestination(), $rvCount('lfm_records')] === $beforeNull
        && count(array_filter($rvOrigins($ws1), static fn(array $r): bool => $r['source_instance_id'] === null)) === 3,
        'no writes');
    // Control: the identical records written through a verified staged binding are reusable.
    $ws1c = 'synthetic-verified-origin:1';
    $inst1c = 'synthetic-verified-origin';
    [$okCapture, $okRun] = $rvSeal($ws1c, $inst1c, $rvFixture($ws1c, 1000, true, 'bill-verified'));
    $rvBindRetain($okCapture, $okRun);
    $invoicesBefore = $rvCount('lfi_invoices');
    $okCreated = $rvApplyAll($okCapture, ['contacts', 'categories', 'tax_rules', 'bills']);
    $okOrigins = $rvOrigins($ws1c);
    $t->record('verified-instance control writes instance-bearing origins and its dependent bill is planned and created',
        $okCreated['contacts'] === 1 && $okCreated['categories'] === 2 && $okCreated['tax_rules'] === 1
        && $okCreated['bills'] === 1 && $rvCount('lfi_invoices') === $invoicesBefore + 1
        && array_column($okOrigins, 'record_kind') === ['bill', 'category', 'category', 'contact', 'taxRule']
        && count(array_filter($okOrigins, static fn(array $r): bool => $r['source_instance_id'] === $inst1c)) === count($okOrigins),
        json_encode($okCreated));

    // --- 2. Changed tax rule revision with identical rounded totals ---------
    $ws2 = 'synthetic-tax-revision:1';
    $inst2 = 'synthetic-tax-revision';
    [$revA, $revARun] = $rvSeal($ws2, $inst2, $rvFixture($ws2, 1000, false, null));
    $rvBindRetain($revA, $revARun);
    $revCreated = $rvApplyAll($revA, ['contacts', 'tax_rules']);
    $taxOrigin = array_values(array_filter($rvOrigins($ws2), static fn(array $r): bool => $r['record_kind'] === 'taxRule'));
    $t->record('original tax rule revision and source contact are retained and mapped under the verified instance',
        $revCreated === ['contacts' => 1, 'tax_rules' => 1] && count($taxOrigin) === 1
        && $taxOrigin[0]['source_instance_id'] === $inst2, 'original revision');
    $changedFixture = $rvFixture($ws2, 1001, false, 'bill-changed');
    $t->record('changed and original rates produce identical independently rounded totals from source evidence',
        $rvRound(900, 1000) === 90 && $rvRound(900, 1001) === 90 && 1000 !== 1001
        && $changedFixture['tax_rules'][0]['fields']['rate_bps'] === 1001
        && array_column($changedFixture['bills'][0]['money'], 'minor', 'role')
            === ['total' => (string)(900 + $rvRound(900, 1001)), 'subtotal' => '900', 'tax' => (string)$rvRound(900, 1001), 'paid' => '0'],
        'subtotal 900, tax 90, total 990 for both revisions');
    // Recapture of the same source instance and source tax rule id, changed rate.
    [$revB, $revBRun] = $rvSeal($ws2, $inst2, $changedFixture);
    $rvBindRetain($revB, $revBRun);
    $changedReview = $apply->review($rvSpace, $revB, 'bills', 0);
    $changedPlan = $apply->plan($rvSpace, $revB, 'bills', 0, $changedReview['mappingHash']);
    $billPlan = array_values(array_filter($changedPlan['plan']['records'],
        static fn(array $r): bool => $r['kind'] === 'bill' && $r['sourceId'] === 'bill-changed'));
    $t->record('new bill against changed tax rule revision reaches the staged plan as conflict tax_rule_revision_mismatch',
        $changedReview['mapped'] === 1 && count($billPlan) === 1 && $billPlan[0]['state'] === 'conflict'
        && $billPlan[0]['reasons'] === ['tax_rule_revision_mismatch'] && $changedPlan['plan']['ready'] === false
        && $changedPlan['plan']['writes'] === false, json_encode($billPlan));
    $beforeRev = [$rvOrigins($ws2), $rvDestination(), $rvCount('lfm_records')];
    $reject('apply with the conflicting plan hash is rejected as import_conflict', 'import_conflict',
        fn() => $apply->apply($rvSpace, $revB, 'bills', 0, $changedReview['mappingHash'], $changedPlan['plan']['planHash'], true));
    $t->record('rejected changed-revision apply leaves origins and destination rows untouched',
        [$rvOrigins($ws2), $rvDestination(), $rvCount('lfm_records')] === $beforeRev, 'no writes');
    // Control: an unchanged revision of the same source tax rule creates a new document.
    [$revC, $revCRun] = $rvSeal($ws2, $inst2, $rvFixture($ws2, 1000, false, 'bill-control'));
    $rvBindRetain($revC, $revCRun);
    $controlReview = $apply->review($rvSpace, $revC, 'bills', 0);
    $controlPlan = $apply->plan($rvSpace, $revC, 'bills', 0, $controlReview['mappingHash']);
    $controlRecords = array_values(array_filter($controlPlan['plan']['records'],
        static fn(array $r): bool => $r['kind'] === 'bill'));
    $invoicesBefore = $rvCount('lfi_invoices');
    $controlResult = $apply->apply($rvSpace, $revC, 'bills', 0, $controlReview['mappingHash'],
        $controlPlan['plan']['planHash'], true);
    $q = $db->getQueryBuilder();
    $q->select('subtotal_minor', 'tax_minor', 'total_minor')->from('lfi_invoices')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($rvSpace, IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->eq('number', $q->createNamedParameter('RV BILL-CONTROL')));
    $controlDoc = $q->executeQuery()->fetchAssociative();
    $t->record('unchanged tax rule revision control is ready, creates a new document and stores the identical rounded totals',
        $controlPlan['plan']['ready'] === true && count($controlRecords) === 1
        && $controlRecords[0]['state'] === 'create_candidate' && $controlRecords[0]['reasons'] === []
        && $controlResult['created'] === 1 && $rvCount('lfi_invoices') === $invoicesBefore + 1
        && is_array($controlDoc) && (int)$controlDoc['subtotal_minor'] === 900
        && (int)$controlDoc['tax_minor'] === $rvRound(900, 1000) && (int)$controlDoc['total_minor'] === 990,
        json_encode([$controlRecords, $controlDoc]));
} finally {
    $session->setUser($users->get($a));
    foreach ($rvRuns as $runId) {
        try {
            if ($stage->status($rvSpace, $runId)['state'] === 'retained') continue;
            $discard = $stage->discardNext($rvSpace, $runId);
            while ($discard['state'] === 'discarding') $discard = $stage->discardNext($rvSpace, $runId);
        } catch (DomainException $e) {
            if ($e->getMessage() !== 'capture_not_found') throw $e;
        }
    }
    $session->setUser($previous);
}

// Staged financial effects: qualified movements and same-currency transfer pairs (synthetic only).
$session->setUser($users->get($a));
$fxSource = 'synthetic-effects-stage:1';
$fxCount = static function (string $table) use ($db, $space): int {
    $q = $db->getQueryBuilder();
    $q->selectAlias($q->func()->count('*'), 'n')->from($table)
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)));
    $r = $q->executeQuery();
    try { return (int)$r->fetchOne(); } finally { $r->closeCursor(); }
};
$fxOrigins = static function (string $kind) use ($db, $space, $fxSource): int {
    $q = $db->getQueryBuilder();
    $q->selectAlias($q->func()->count('*'), 'n')->from('lfm_records')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->eq('source_company_id', $q->createNamedParameter($fxSource)))
        ->andWhere($q->expr()->eq('record_kind', $q->createNamedParameter($kind)));
    $r = $q->executeQuery();
    try { return (int)$r->fetchOne(); } finally { $r->closeCursor(); }
};
$fxMoney = static fn(string $role, string $minor, string $currency = 'BRL'): array =>
    ['role' => $role, 'minor' => $minor, 'currency' => $currency, 'scale' => 2];
$fxRef = static fn(string $resource, string $rid, string $role): array =>
    ['workspaceId' => $fxSource, 'resource' => $resource, 'id' => $rid, 'role' => $role, 'type' => 'reference'];
$fxRecord = static function (string $resource, string $rid, array $fields, array $refs = [], array $money = []): array {
    $layout = \OCA\LibreFinance\Import\Interchange\NeutralRecordLayout::forResource($resource);
    return ['id' => $rid, 'version' => 'v1', 'kind' => $layout['kind'], 'state' => 'active',
        'createdAt' => null, 'updatedAt' => null, 'money' => $money, 'references' => $refs, 'artifacts' => [],
        'fields' => ['layout' => $layout['id']] + $fields];
};
$fxLeg = static fn(string $rid, string $direction, string $account, string $peer, string $minor): array =>
    $fxRecord('transfer_legs', $rid, ['origin_id' => $rid, 'date' => '2026-03-01', 'direction' => $direction,
        'description' => 'Synthetic transfer leg'], [$fxRef('accounts', $account, 'account'),
        $fxRef('transfer_legs', $peer, 'counterpart')], [$fxMoney('amount', $minor)]);
$fxMovement = static fn(string $rid, string $direction, string $minor, string $currency = 'BRL'): array =>
    $fxRecord('movements', $rid, ['origin_id' => $rid, 'date' => '2026-03-02', 'direction' => $direction,
        'description' => 'Synthetic movement'], [$fxRef('accounts', 'bank-a', 'account')],
        [$fxMoney('amount', $minor, $currency)]);
$fxAccount = ['account_kind' => 'bank', 'enabled' => true, 'balance_as_of' => '2026-12-01'];
$fxRecords = ['accounts' => [
    $fxRecord('accounts', 'bank-a', ['code' => 'EFFECT-A', 'name' => 'Synthetic effects A'] + $fxAccount, [],
        [$fxMoney('opening_balance', '0'), $fxMoney('current_balance', '0')]),
    $fxRecord('accounts', 'bank-b', ['code' => 'EFFECT-B', 'name' => 'Synthetic effects B'] + $fxAccount, [],
        [$fxMoney('opening_balance', '0'), $fxMoney('current_balance', '0')]),
], 'movements' => [$fxMovement('mv-in', 'in', '1000'), $fxMovement('mv-out', 'out', '250'),
    $fxMovement('mv-usd', 'in', '300', 'USD')], 'transfer_legs' => []];
// Leg ordinals 1..20 end with f9-out and t1-out: their counterparts open the second review page.
for ($n = 0; $n < 9; ++$n) {
    $fxRecords['transfer_legs'][] = $fxLeg("f$n-out", 'out', 'bank-a', "f$n-in", (string)(100 + $n));
    $fxRecords['transfer_legs'][] = $fxLeg("f$n-in", 'in', 'bank-b', "f$n-out", (string)(100 + $n));
}
$fxRecords['transfer_legs'][] = $fxLeg('f9-out', 'out', 'bank-a', 'f9-in', '109');
$fxRecords['transfer_legs'][] = $fxLeg('t1-out', 'out', 'bank-a', 't1-in', '500');
$fxRecords['transfer_legs'][] = $fxLeg('t1-in', 'in', 'bank-b', 't1-out', '500');
$fxRecords['transfer_legs'][] = $fxLeg('f9-in', 'in', 'bank-b', 'f9-out', '109');
// Reciprocal legs with different amounts; and an inbound leg also claimed by a third leg.
$fxRecords['transfer_legs'][] = $fxLeg('bad-out', 'out', 'bank-a', 'bad-in', '700');
$fxRecords['transfer_legs'][] = $fxLeg('bad-in', 'in', 'bank-b', 'bad-out', '701');
$fxRecords['transfer_legs'][] = $fxLeg('dup-out', 'out', 'bank-a', 'dup-in', '800');
$fxRecords['transfer_legs'][] = $fxLeg('dup-in', 'in', 'bank-b', 'dup-out', '800');
$fxRecords['transfer_legs'][] = $fxLeg('thief-out', 'out', 'bank-a', 'dup-in', '800');
$fxId = null;
try {
    $fxRun = $stage->start($space, 'akaunting', 'synthetic-effects-stage', $fxSource, $cutoff, array_keys($fxRecords));
    $fxId = $fxRun['id'];
    $fxSeq = 0;
    $fxCounts = [];
    foreach ($fxRecords as $fxResource => $fxEntries) {
        $fxCounts[$fxResource] = count($fxEntries);
        foreach ($fxEntries as $fxEntry) {
            $chunk = 'page-' . $fxSeq;
            $bytes = json_encode(['format' => BundleValidator::CHUNK_FORMAT, 'id' => $chunk, 'workspaceId' => $fxSource,
                'resource' => $fxResource, 'records' => [$fxEntry]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
            $fxRun = $stage->append($space, $fxId, $fxSeq++, ['id' => $chunk, 'workspaceId' => $fxSource,
                'resource' => $fxResource, 'count' => 1, 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)], $bytes);
        }
    }
    $fxRun = $stage->finishCapture($space, $fxId, $fxSeq, $fxRun['chainSha256'], $fxCounts);
    while ($fxRun['state'] === 'verifying') $fxRun = $stage->verifyNext($space, $fxId);
    $t->record('synthetic effects capture seals', $fxRun['state'] === 'sealed', $fxRun['state']);
    $reject('unbound source cannot be reviewed for effects', 'source_binding_required',
        fn() => $apply->effectsReview($space, $fxId, 'movements'));
    $bindings->confirmCapture($space, $fxId, $bindings->inspectCaptureEvidence($space, $fxId)['evidenceDigest']);
    $reject('unsupported effect resources are refused', 'capture_mapping_resource_unsupported',
        fn() => $apply->effectsReview($space, $fxId, 'settlements'));
    $reject('negative effects cursor is refused', 'capture_mapping_resource_unsupported',
        fn() => $apply->effectsReview($space, $fxId, 'movements', -1));
    $session->setUser($users->get($b));
    $reject('another workspace cannot read the capture effects', 'capture_not_found',
        fn() => $apply->effectsReview($other, $fxId, 'movements'));
    $session->setUser($users->get($a));
    $reject('effects apply requires durable retention', 'capture_retention_required',
        fn() => $apply->effectsApply($space, $fxId, 'movements', 0, str_repeat('a', 64), str_repeat('b', 64), true));
    $stage->retain($space, $fxId, $fxRun['chainSha256'], true);
    // Accounts go through the existing entity pages first.
    $fxAcc = $apply->review($space, $fxId, 'accounts', 0);
    $fxAccPlan = $apply->plan($space, $fxId, 'accounts', 0, $fxAcc['mappingHash']);
    $apply->apply($space, $fxId, 'accounts', 0, $fxAcc['mappingHash'], $fxAccPlan['plan']['planHash'], true);

    $txBefore = $fxCount('lfb_transactions');
    $mv = $apply->effectsReview($space, $fxId, 'movements', 0);
    $t->record('movement review is bounded, read-only and counts qualified effects',
        $mv['verified'] === 3 && $mv['mapped'] === 3 && $mv['withheld'] === 0 && $mv['counts']['movements'] === 3
        && $mv['nextAfter'] === null && !$mv['writes'] && !$mv['applyAuthorized'] && !$mv['sourceAttested']
        && $fxCount('lfb_transactions') === $txBefore && $fxOrigins('transaction') === 0
        && $mv === $apply->effectsReview($space, $fxId, 'movements', 0), 'movement review');
    $reject('effects plan requires the exact mapping hash', 'import_mapping_stale',
        fn() => $apply->effectsPlan($space, $fxId, 'movements', 0, str_repeat('0', 64)));
    $reject('effects plan refuses a malformed binding', 'invalid_import_plan_binding',
        fn() => $apply->effectsPlan($space, $fxId, 'movements', 0, 'nope'));
    $mp = $apply->effectsPlan($space, $fxId, 'movements', 0, $mv['mappingHash']);
    $reject('effects apply requires explicit confirmation', 'import_confirmation_required',
        fn() => $apply->effectsApply($space, $fxId, 'movements', 0, $mv['mappingHash'], $mp['plan']['effectsHash'], false));
    $reject('stale effects hash cannot authorize the page', 'import_mapping_stale',
        fn() => $apply->effectsApply($space, $fxId, 'movements', 0, $mv['mappingHash'], str_repeat('0', 64), true));
    $t->record('refused movement applies wrote nothing',
        $fxCount('lfb_transactions') === $txBefore && $fxOrigins('transaction') === 0, 'no write');
    $m1 = $apply->effectsApply($space, $fxId, 'movements', 0, $mv['mappingHash'], $mp['plan']['effectsHash'], true);
    $txAfter = $fxCount('lfb_transactions');
    $m2 = $apply->effectsApply($space, $fxId, 'movements', 0, $mv['mappingHash'], $mp['plan']['effectsHash'], true);
    $t->record('movements apply once; the wrong-currency movement stays unresolved; replay adds nothing',
        $m1['result']['movements']['created'] === 2 && !$m1['complete']
        && array_column($m1['result']['movements']['unresolved'], 'reason', 'sourceId') === ['mv-usd' => 'currency_mismatch']
        && $m2['result']['movements']['created'] === 0 && $m2['result']['movements']['skipped'] === 2
        && $fxCount('lfb_transactions') === $txAfter && $txAfter === $txBefore + 2 && $fxOrigins('transaction') === 2,
        'movement apply');

    // Pairs of t1 and f9 straddle the two review pages.
    $page1 = $apply->effectsReview($space, $fxId, 'transfer_legs', 0);
    $t->record('first leg page plans eleven complete pairs and a forward cursor',
        $page1['verified'] === 20 && $page1['mapped'] === 20 && $page1['counts']['transfers'] === 11
        && $page1['nextAfter'] !== null && $page1['nextAfter'] > 0, 'transfer page one');
    $p1 = $apply->effectsPlan($space, $fxId, 'transfer_legs', 0, $page1['mappingHash']);
    $page2 = $apply->effectsReview($space, $fxId, 'transfer_legs', $page1['nextAfter']);
    $fxDiag = array_column($page2['diagnostics'], 'detail');
    $t->record('second leg page maps the inbound legs and withholds the partial groups',
        $page2['verified'] === 7 && $page2['mapped'] === 2 && $page2['withheld'] === 5
        && $page2['nextAfter'] === null && $page2['counts']['transfers'] === 2
        && in_array('transfer_pair_conflict', $fxDiag, true) && in_array('transfer_leg_multiply_claimed', $fxDiag, true),
        json_encode($fxDiag, JSON_THROW_ON_ERROR));
    $p2 = $apply->effectsPlan($space, $fxId, 'transfer_legs', $page1['nextAfter'], $page2['mappingHash']);
    $reject('another page effects hash cannot authorize this page', 'import_mapping_stale',
        fn() => $apply->effectsApply($space, $fxId, 'transfer_legs', 0, $page1['mappingHash'], $p2['plan']['effectsHash'], true));
    $reject('unconfirmed transfer apply is refused', 'import_confirmation_required',
        fn() => $apply->effectsApply($space, $fxId, 'transfer_legs', 0, $page1['mappingHash'], $p1['plan']['effectsHash'], false));
    $t->record('refused transfer applies wrote nothing',
        $fxOrigins('transfer') === 0 && $fxCount('lfb_transactions') === $txAfter, 'no transfer write');
    $a1 = $apply->effectsApply($space, $fxId, 'transfer_legs', 0, $page1['mappingHash'], $p1['plan']['effectsHash'], true);
    $txTransfers = $fxCount('lfb_transactions');
    $ledger = $t->request($a, 'GET', '/spaces/' . $space . '/journals');
    $a1Replay = $apply->effectsApply($space, $fxId, 'transfer_legs', 0, $page1['mappingHash'], $p1['plan']['effectsHash'], true);
    $a2 = $apply->effectsApply($space, $fxId, 'transfer_legs', $page1['nextAfter'], $page2['mappingHash'],
        $p2['plan']['effectsHash'], true);
    $t->record('pairs apply once across pages; replay and the second page add no movement or ledger entry',
        $a1['result']['transfers']['created'] === 11 && $a1['complete'] && $fxOrigins('transfer') === 11
        && $a1Replay['result']['transfers']['created'] === 0 && $a1Replay['result']['transfers']['skipped'] === 11
        && $a2['result']['transfers']['created'] === 0 && $a2['result']['transfers']['skipped'] === 2
        && !$a2['complete'] && $a2['withheld'] === 5 && $fxCount('lfb_transactions') === $txTransfers
        && $ledger['code'] === 200
        && $t->request($a, 'GET', '/spaces/' . $space . '/journals')['body'] === $ledger['body'], 'transfer apply');

    // Actual HTTP routes over the same retained capture: server recomputes everything, no client rows.
    $httpBase = '/spaces/' . $space . '/staged-captures/' . $fxId;
    $httpQuery = static fn(string $resource, int $after): string => '?resource=' . $resource . '&after=' . $after;
    $httpReview = $t->request($a, 'GET', $httpBase . '/effects-review' . $httpQuery('movements', 0));
    $t->record('HTTP effects review returns the service shape and writes nothing',
        $httpReview['code'] === 200 && $httpReview['body'] === $mv && $httpReview['body']['writes'] === false
        && $httpReview['body']['applyAuthorized'] === false && $fxCount('lfb_transactions') === $txTransfers,
        (string)$httpReview['code']);
    $httpDenied = $t->request($b, 'GET', $httpBase . '/effects-review' . $httpQuery('movements', 0));
    $t->record('HTTP effects review is denied to an actor outside the workspace',
        in_array($httpDenied['code'], [403, 404], true) && isset($httpDenied['body']['error']), (string)$httpDenied['code']);
    $httpOther = $t->request($a, 'GET', '/spaces/' . $other . '/staged-captures/' . $fxId . '/effects-review'
        . $httpQuery('movements', 0));
    $t->record('HTTP effects review does not cross workspaces',
        in_array($httpOther['code'], [403, 404], true), (string)$httpOther['code']);
    $httpBadResource = $t->request($a, 'GET', $httpBase . '/effects-review' . $httpQuery('settlements', 0));
    $t->record('HTTP effects review refuses settlements with the error envelope',
        $httpBadResource['code'] === 422 && $httpBadResource['body'] === ['error' => 'capture_mapping_resource_unsupported'],
        (string)$httpBadResource['code']);
    $httpMissing = $t->request($a, 'GET', '/spaces/' . $space . '/staged-captures/' . str_repeat('0', 32)
        . '/effects-review' . $httpQuery('movements', 0));
    $t->record('HTTP effects review of an unknown capture is not found',
        $httpMissing['code'] === 404 && $httpMissing['body'] === ['error' => 'capture_not_found'], (string)$httpMissing['code']);
    $httpPlan = $t->request($a, 'POST', $httpBase . '/effects-plan',
        ['resource' => 'movements', 'after' => 0, 'mappingHash' => $mv['mappingHash']]);
    $t->record('HTTP effects plan returns the server effects hash',
        $httpPlan['code'] === 200 && $httpPlan['body']['plan']['effectsHash'] === $mp['plan']['effectsHash'],
        (string)$httpPlan['code']);
    $httpStalePlan = $t->request($a, 'POST', $httpBase . '/effects-plan',
        ['resource' => 'movements', 'after' => 0, 'mappingHash' => str_repeat('0', 64)]);
    $t->record('HTTP effects plan with a stale mapping hash is a conflict',
        $httpStalePlan['code'] === 409 && $httpStalePlan['body'] === ['error' => 'import_mapping_stale'],
        (string)$httpStalePlan['code']);
    $httpApply = static fn(string $user, array $over = []): array => $t->request($user, 'POST', $httpBase . '/effects-apply',
        $over + ['resource' => 'movements', 'after' => 0, 'mappingHash' => $mv['mappingHash'],
            'effectsHash' => $mp['plan']['effectsHash'], 'confirmed' => true]);
    $txHttp = $fxCount('lfb_transactions');
    $httpUnconfirmed = $httpApply($a, ['confirmed' => false]);
    $httpStaleApply = $httpApply($a, ['effectsHash' => str_repeat('0', 64)]);
    $httpDeniedApply = $httpApply($b);
    $t->record('HTTP effects apply refuses missing confirmation, stale hash and foreign actor without writing',
        $httpUnconfirmed['code'] === 422 && $httpUnconfirmed['body'] === ['error' => 'import_confirmation_required']
        && $httpStaleApply['code'] === 409 && $httpStaleApply['body'] === ['error' => 'import_mapping_stale']
        && in_array($httpDeniedApply['code'], [403, 404], true) && $fxCount('lfb_transactions') === $txHttp,
        $httpUnconfirmed['code'] . '/' . $httpStaleApply['code'] . '/' . $httpDeniedApply['code']);
    $httpReplay = $httpApply($a);
    $t->record('HTTP effects apply replay is a no-op that keeps the unresolved record and the ledger',
        $httpReplay['code'] === 200 && $httpReplay['body']['result']['movements']['created'] === 0
        && $httpReplay['body']['result']['movements']['skipped'] === 2 && $httpReplay['body']['complete'] === false
        && array_column($httpReplay['body']['result']['movements']['unresolved'], 'reason', 'sourceId')
            === ['mv-usd' => 'currency_mismatch']
        && $fxCount('lfb_transactions') === $txHttp
        && $t->request($a, 'GET', '/spaces/' . $space . '/journals')['body'] === $ledger['body'],
        (string)$httpReplay['code']);
} finally {
    if ($fxId !== null) {
        try {
            if ($stage->status($space, $fxId)['state'] !== 'retained') {
                $discard = $stage->discardNext($space, $fxId);
                while ($discard['state'] === 'discarding') $discard = $stage->discardNext($space, $fxId);
            }
        } catch (DomainException $e) {
            if ($e->getMessage() !== 'capture_not_found') throw $e;
        }
    }
    $session->setUser($previous);
}
$t->finish();
