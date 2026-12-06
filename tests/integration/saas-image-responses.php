<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Service\EnvironmentService;
use OCA\LibreFinance\Service\GovernanceService;
use OCP\Group\ISubAdmin;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\IUserSession;

if (getenv('LF_SYNTHETIC_SAAS_IMAGES') !== 'yes') {
    throw new RuntimeException('SaaS image test requires disposable CI opt-in');
}
$t = new TestHarness();
$fixture = file_get_contents(__DIR__ . '/fixtures/logo-valid.b64');
$imageBase64 = $fixture === false ? '' : trim($fixture);
$png = base64_decode($imageBase64, true);
if ($png === false || !str_starts_with($png, "\x89PNG\r\n\x1a\n")) {
    throw new RuntimeException('Missing synthetic PNG fixture');
}

require_once dirname(__DIR__, 4) . '/lib/base.php';
\OC_App::loadApp('librefinance');
$groups = \OC::$server->get(IGroupManager::class);
$users = \OC::$server->get(IUserManager::class);
$session = \OC::$server->get(IUserSession::class);
$subAdmins = \OC::$server->get(ISubAdmin::class);
$governance = \OC::$server->get(GovernanceService::class);
$environments = \OC::$server->get(EnvironmentService::class);
$owner = $users->get('lfmaintestA');
$viewer = $users->get('lfmaintestB');
$admin = $users->get('synthetictestadmin');
if ($admin === null || $owner === null || $viewer === null) {
    throw new RuntimeException('Synthetic Nextcloud identities are required');
}
$ownerUid = $owner->getUID();
$viewerUid = $viewer->getUID();
$gid = 'lf_synth_images_' . bin2hex(random_bytes(6));
if ($groups->get($gid) !== null) {
    throw new RuntimeException('Refusing to reuse an existing group');
}
$session->setUser($admin);
$wasManaged = $governance->enabled();
$group = null;
// A failed fixture cleanup is reported after the group and governance teardown completed.
$evidenceCleanupFailure = null;
$transactionCleanupFailure = null;
try {
    $governance->configure(true);
    $group = $groups->createGroup($gid);
    if ($group === null) {
        throw new RuntimeException('Could not create the synthetic group');
    }
    $group->addUser($owner);
    $group->addUser($viewer);
    $subAdmins->createSubAdmin($viewer, $group);
    $environment = $environments->enableGroup($gid);
    $environmentPath = '/saas/v1/environments/' . $environment['id'];
    $t->check('provision synthetic image environment', $viewerUid, 'POST',
        $environmentPath . '/provision', null, 200);
    $workspace = $t->check('create synthetic workspace with a legal company', $viewerUid, 'POST',
        $environmentPath . '/workspaces', [
            'name' => 'Synthetic image workspace',
            'ownerUid' => $ownerUid,
            'idempotencyKey' => 'synthetic-images-001',
            'legalName' => 'Synthetic image company',
            'companyCountry' => 'PT',
        ], 201);
    $spacePath = '/spaces/' . (int)$workspace['id'];
    $bank = $t->check('create synthetic bank account', $ownerUid, 'POST', $spacePath . '/accounts', [
        'code' => 'BANK-IMAGE', 'name' => 'Synthetic image account', 'class' => 'asset', 'isBank' => true,
    ], 201);
    $routes = [
        'company' => $spacePath . '/companies/' . (int)$workspace['companyId'] . '/logo',
        'bank' => $spacePath . '/accounts/' . (int)$bank['id'] . '/logo',
    ];

    $t->check('grant an explicit financial viewer role', $ownerUid, 'POST', $spacePath . '/members',
        ['uid' => $viewerUid, 'role' => 'viewer', 'expectedRevision' => 0], 200);
    $imageUrls = [];
    foreach ($routes as $kind => $route) {
        $upload = $t->check("store the synthetic $kind PNG", $ownerUid, 'POST', $route,
            ['imageBase64' => $imageBase64], 200,
            static fn(array $r): bool => is_int($r['logoVersion'] ?? null));
        $imageUrl = $route . '?v=' . $upload['logoVersion'];
        $imageUrls[$kind] = $imageUrl;
        $response = $t->requestImage($viewerUid, $imageUrl);
        $t->record("viewer receives the exact $kind PNG", $response['code'] === 200 && $response['body'] === $png,
            'HTTP ' . $response['code'] . ', ' . strlen($response['body']) . ' response bytes');
        $t->record("$kind image uses PNG content type", strtolower($response['contentType']) === 'image/png',
            $response['contentType']);
        $directives = array_map('trim', explode(',', strtolower(implode(',', $response['cacheControl']))));
        $t->record("$kind image is private and cannot be stored by caches",
            in_array('private', $directives, true) && in_array('no-store', $directives, true),
            implode(', ', $response['cacheControl']));
    }

    $t->check('revoke the financial role while retaining group administration', $ownerUid, 'DELETE',
        $spacePath . '/members/' . $viewerUid . '?expectedRevision=1', null, 200);
    foreach ($imageUrls as $kind => $imageUrl) {
        $response = $t->requestImage($viewerUid, $imageUrl);
        $mime = strtolower(trim(explode(';', $response['contentType'], 2)[0]));
        $t->record("revoked viewer receives only a JSON error for the same $kind URL",
            $response['code'] === 404 && $mime === 'application/json'
                && json_decode($response['body'], true) === ['error' => 'space_not_found'],
            'HTTP ' . $response['code'] . ', ' . $response['contentType']);
        $response = $t->requestImage($ownerUid, $imageUrl);
        $t->record("owner still receives the exact $kind PNG", $response['code'] === 200 && $response['body'] === $png,
            'HTTP ' . $response['code'] . ', ' . strlen($response['body']) . ' response bytes');
    }

    // ---- Financial evidence (#189): deterministic database and Files seams ----
    // Real installed Nextcloud, synthetic bytes. The HTTP lifecycle lives in
    // company-logo.php; these cases need a direct database or storage seam.
    $evidence = \OC::$server->get(\OCA\LibreFinance\Service\EvidenceService::class);
    $db = \OC::$server->get(\OCP\IDBConnection::class);
    $rootFolder = \OC::$server->get(\OCP\Files\IRootFolder::class);
    $evSpace = (int)$workspace['id'];
    $session->setUser($owner);
    $evName = 'lf-evidence-seam-' . bin2hex(random_bytes(4)) . '.txt';
    $evBytes = 'synthetic seam evidence ' . bin2hex(random_bytes(4));
    // Create-only PUT: the opaque OC-FileId of the response must equal oc:id of the path before the
    // internal ID is recorded (the same pattern as company-logo.php).
    // Unresolved until the PUT answers definitively (201, or a 4xx proving nothing was created):
    // a thrown request, a timeout or a 5xx may still be committed after teardown.
    $evPutUnresolved = true;
    $put = $t->davPut($ownerUid, $evName, $evBytes, null, true);
    if ($put['code'] === 201 || ($put['code'] >= 400 && $put['code'] < 500 && $put['code'] !== 408 && $put['code'] !== 423)) {
        $evPutUnresolved = false;
    }
    $t->record('seam file created through native WebDAV', $put['code'] === 201, 'HTTP ' . $put['code']);
    // Saved before the first identity lookup so teardown can still prove ownership if it fails.
    $evPutOcId = $put['code'] === 201 ? (string)$put['ocId'] : '';
    // A confirmed creation is tracked apart from the returned opaque ID (it can be absent).
    $evPutCreated = $put['code'] === 201;
    $putIdentity = $put['code'] === 201 && $put['ocId'] !== ''
        ? $t->davIdentity($ownerUid, $evName) : ['fileId' => 0, 'etag' => '', 'ocId' => ''];
    $evFileId = $putIdentity['ocId'] === $put['ocId'] ? $putIdentity['fileId'] : 0;
    $t->record('seam native file ID confirmed against the PUT identity', $evFileId > 0, 'file ' . $evFileId);
    $thrown = static function (callable $call): string {
        try {
            $call();
            return '';
        } catch (\DomainException $e) {
            return $e->getMessage();
        }
    };
    $evidenceRow = static function (string $evidenceId) use ($db, $evSpace): int {
        $q = $db->getQueryBuilder();
        return (int)$q->select('id')->from('lf_evidence')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($evSpace, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('evidence_id', $q->createNamedParameter($evidenceId)))
            ->executeQuery()->fetchOne();
    };
    $auditCount = static function (string $action, int $rowId) use ($db, $evSpace): int {
        $q = $db->getQueryBuilder();
        return (int)$q->select($q->func()->count('*'))->from('lf_audit')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($evSpace, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('action', $q->createNamedParameter($action)))
            ->andWhere($q->expr()->eq('entity', $q->createNamedParameter('evidence')))
            ->andWhere($q->expr()->eq('entity_id', $q->createNamedParameter($rowId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->executeQuery()->fetchOne();
    };
    $setColumn = static function (string $evidenceId, string $column, string $value) use ($db, $evSpace): void {
        $q = $db->getQueryBuilder();
        $q->update('lf_evidence')->set($column, $q->createNamedParameter($value))
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($evSpace, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('evidence_id', $q->createNamedParameter($evidenceId)))
            ->executeStatement();
    };

    // Link writes the row and exactly one audit record; the bytes hash exactly.
    $linked = $evidence->link($evSpace, $evFileId, 'commercial.invoice', 'seam-' . $evFileId);
    $linkedRow = $evidenceRow($linked['evidenceId']);
    $t->record('seam link is available with the exact SHA-256',
        $linked['status'] === 'available' && $linked['sha256'] === hash('sha256', $evBytes),
        (string)$linked['status']);
    // The version identity is bound to the hashed bytes, so it can never name other content.
    $t->record('version identity carries the hash of the observed bytes',
        str_contains((string)$linked['versionId'], '-h' . substr(hash('sha256', $evBytes), 0, 16)),
        (string)$linked['versionId']);
    $t->record('seam link wrote exactly one audit record', $auditCount('evidence.linked', $linkedRow) === 1, 'audit');

    // Download audit over real HTTP (moved here from company-logo.php, which is HTTP-only and
    // cannot read the audit table): exactly one row per successful GET, none for a refused HEAD.
    $evDownloadUrl = '/evidence/v1/spaces/' . $evSpace . '/evidence/' . $linked['evidenceId'] . '/download';
    $auditBeforeGet = $auditCount('evidence.downloaded', $linkedRow);
    $httpDownload = $t->requestImage($ownerUid, $evDownloadUrl);
    $auditAfterGet = $auditCount('evidence.downloaded', $linkedRow);
    $t->record('the successful GET download wrote exactly one evidence.downloaded audit row',
        $httpDownload['code'] === 200 && $httpDownload['body'] === $evBytes && $auditAfterGet === $auditBeforeGet + 1,
        'HTTP ' . $httpDownload['code'] . ', audit ' . $auditBeforeGet . '->' . $auditAfterGet);
    $httpHead = $t->requestHead($ownerUid, $evDownloadUrl);
    $t->record('the refused HEAD wrote no evidence.downloaded audit row',
        $httpHead['code'] === 405 && $auditCount('evidence.downloaded', $linkedRow) === $auditAfterGet,
        'HTTP ' . $httpHead['code']);
    $afterHead = $t->requestImage($ownerUid, $evDownloadUrl);
    $t->record('GET download after a refused HEAD adds exactly one audit row',
        $afterHead['code'] === 200 && $afterHead['body'] === $evBytes
            && $auditCount('evidence.downloaded', $linkedRow) === $auditAfterGet + 1,
        'HTTP ' . $afterHead['code']);

    // The raw fileId literal is parsed by exact decimal arithmetic, observable only in process:
    // an HTTP check cannot tell 9007199254740993 from its rounded float 9007199254740992.
    $parser = new \ReflectionMethod(\OCA\LibreFinance\Controller\EvidenceController::class, 'parseFileIdLiteral');
    $controller = \OC::$server->get(\OCA\LibreFinance\Controller\EvidenceController::class);
    $parse = static fn(string $literal): ?int => $parser->invoke($controller, '{"fileId":' . $literal . '}');
    $t->record('exact parser keeps 9007199254740993.0 exact, not rounded to ...992',
        $parse('9007199254740993.0') === 9007199254740993 && $parse('9007199254740993') === 9007199254740993,
        var_export($parse('9007199254740993.0'), true));
    $t->record('exact parser keeps 9223372036854775807.0 exact, not rounded to 2**63 or rejected',
        $parse('9223372036854775807.0') === PHP_INT_MAX && $parse('9223372036854775807') === PHP_INT_MAX,
        var_export($parse('9223372036854775807.0'), true));
    $t->record('exact parser rejects fractional and out-of-range literals',
        $parse('9007199254740992.0000000000000001') === null && $parse('7.0000000000000001') === null
            && $parse('9223372036854775808') === null && $parse('9223372036854775807') === PHP_INT_MAX
            && $parse('7' . str_repeat('0', 1000) . 'e-1000') === 7, 'controls');

    // The revision suffix is provenance only: it never changes the comparison identity.
    $baseVersion = (string)$linked['versionId']; // original stored ID, restored unchanged below
    $plainVersion = preg_replace('/-r\d+$/D', '', $baseVersion) ?? $baseVersion;
    $setColumn($linked['evidenceId'], 'version_id', $plainVersion . '-r1767000000');
    $withRevision = $evidence->read($evSpace, $linked['evidenceId']);
    $t->record('stored revision suffix keeps unchanged evidence available',
        $withRevision['status'] === 'available' && $withRevision['versionId'] === $plainVersion . '-r1767000000',
        (string)$withRevision['status']);
    $t->record('stored revision suffix still downloads the exact bytes',
        $evidence->download($evSpace, $linked['evidenceId'])['content'] === $evBytes, 'download');
    $setColumn($linked['evidenceId'], 'version_id', 'v1-0000000000000000');
    $t->record('a different base version is unavailable and refused',
        $evidence->read($evSpace, $linked['evidenceId'])['status'] === 'unavailable'
            && $thrown(static fn() => $evidence->download($evSpace, $linked['evidenceId'])) === 'evidence_unavailable',
        'control');
    $setColumn($linked['evidenceId'], 'version_id', $baseVersion);

    // Revocation audits once, only for the request that changed the row.
    $revoked = $evidence->revoke($evSpace, $linked['evidenceId']);
    $evidence->revoke($evSpace, $linked['evidenceId']);
    $t->record('revocation is recorded once and stays idempotent',
        $revoked['state'] === 'revoked' && $revoked['status'] === 'unavailable'
            && $auditCount('evidence.revoked', $linkedRow) === 1, 'audit');
    $second = $evidence->link($evSpace, $evFileId, 'commercial.invoice', 'seam-second-' . $evFileId);
    $secondRow = $evidenceRow($second['evidenceId']);
    // Lost transition: a competing request revokes the row after revoke() observed it as
    // active but before its guarded update. The seam fires at the transaction start, which
    // is exactly between those two steps, on the native connection adapter.
    $adapter = \OCP\Server::get(\OCP\IDBConnection::class);
    $seamCanDecorate = $adapter instanceof \OC\DB\ConnectionAdapter && !(new \ReflectionClass($adapter))->isFinal();
    $t->record('lost-revoke seam can decorate the native connection', $seamCanDecorate, get_class($adapter));
    if ($seamCanDecorate) {
        $competeOnce = true;
        $competing = new class($adapter->getInner(), $setColumn, $second['evidenceId'], $competeOnce)
            extends \OC\DB\ConnectionAdapter {
            public function __construct(\OC\DB\Connection $inner, private \Closure $compete,
                private string $evidenceId, private bool &$armed) {
                parent::__construct($inner);
            }
            /** @var int query builders handed out before and after the transaction started */
            public int $buildersBefore = 0;
            public int $buildersAfter = 0;
            private bool $began = false;
            /** @var list<int> affected-row counts of every executed UPDATE on the evidence table */
            public array $updates = [];
            public function getQueryBuilder(): \OCP\DB\QueryBuilder\IQueryBuilder {
                $this->began ? $this->buildersAfter++ : $this->buildersBefore++;
                // The native QueryBuilder is reused (constructor arguments resolved by type) and
                // only records the affected-row count of the statements it really executes.
                $args = [];
                foreach ((new \ReflectionClass(\OC\DB\QueryBuilder\QueryBuilder::class))->getConstructor()->getParameters() as $parameter) {
                    $type = ltrim((string)$parameter->getType(), '?');
                    $args[] = is_a($this, $type) ? $this : \OC::$server->get($type);
                }
                return new class($this->updates, ...$args) extends \OC\DB\QueryBuilder\QueryBuilder {
                    public function __construct(private array &$sink, ...$rest) {
                        parent::__construct(...$rest);
                    }
                    public function executeStatement(...$arguments): int {
                        $affected = parent::executeStatement(...$arguments);
                        $sql = $this->getSQL();
                        if (stripos($sql, 'UPDATE') === 0 && str_contains($sql, 'lf_evidence')) {
                            $this->sink[] = (int)$affected;
                        }
                        return $affected;
                    }
                };
            }
            public function beginTransaction(): void {
                if ($this->armed) {
                    $this->armed = false;
                    $this->began = true;
                    ($this->compete)($this->evidenceId, 'state', 'revoked');
                }
                parent::beginTransaction();
            }
        };
        $lostEvidence = new \OCA\LibreFinance\Service\EvidenceService($competing,
            \OC::$server->get(\OCA\LibreFinance\Service\AccessService::class),
            \OC::$server->get(\OCA\LibreFinance\Service\WriteService::class),
            $rootFolder, $users, \OC::$server);
        $lost = $lostEvidence->revoke($evSpace, $second['evidenceId']);
        $t->record('the lost-transition seam fired after the row was observed active', !$competeOnce, 'fired');
        // The first lookup ran before the transaction (it saw the row active, the only way to reach
        // the transaction), and inside it the guarded update plus the re-read were attempted; the
        // competitor wrote only state, so an untouched revoked_at shows the update changed no row.
        $rq = $db->getQueryBuilder();
        $lostRevokedAt = $rq->select('revoked_at')->from('lf_evidence')
            ->where($rq->expr()->eq('space_id', $rq->createNamedParameter($evSpace, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($rq->expr()->eq('evidence_id', $rq->createNamedParameter($second['evidenceId'])))
            ->executeQuery()->fetchOne();
        $t->record('the lost revoke saw the row active, attempted the guarded update and changed no row',
            $competing->updates !== [] && array_sum($competing->updates) === 0
                && ($lostRevokedAt === null || $lostRevokedAt === false),
            'executed updates: ' . json_encode($competing->updates));
        $t->record('a revocation that lost the race writes no audit event and stays unavailable',
            $lost['status'] === 'unavailable' && $lost['state'] === 'revoked'
                && $auditCount('evidence.revoked', $secondRow) === 0, 'audit');
        $t->record('control: the winning transition is the only writer, a retry stays silent',
            $evidence->revoke($evSpace, $second['evidenceId'])['status'] === 'unavailable'
                && $auditCount('evidence.revoked', $secondRow) === 0, 'audit');
    }
    // Object store without a metadata interface (Swift-like): the final probe is the full
    // comparison of the bytes, never a weaker trailing existence check. The stub node serves
    // synthetic bytes per read; its storage claims to be an object store but exposes no
    // object store, so emptyObjectConfirmed() would fail closed if it were (wrongly) called.
    $probe = new \ReflectionMethod(\OCA\LibreFinance\Service\EvidenceService::class, 'finalObjectProbe');
    $stubNode = static function (string $served): \OCP\Files\File {
        $storage = new class([]) extends \OC\Files\Storage\Temporary {
            /** Live object size the stub reports before any stream is opened. */
            public string $served = '';
            public function instanceOfStorage($class): bool {
                return $class === 'OC\\Files\\ObjectStore\\ObjectStoreStorage' || parent::instanceOfStorage($class);
            }
            public function filesize($path): int|false {
                return strlen($this->served);
            }
        };
        $storage->served = $served;
        return new class($storage, $served) extends \OC\Files\Node\File {
            public function __construct(private $store, private string $served) {}
            public function getStorage(): \OCP\Files\Storage\IStorage { return $this->store; }
            public function getId(): int { return 1; }
            public function getInternalPath(): string { return 'stub'; }
            public function getSize($includeMounts = true): int { return strlen($this->served); }
            public function fopen($mode) {
                $h = fopen('php://memory', 'r+');
                fwrite($h, $this->served);
                rewind($h);
                return $h;
            }
        };
    };
    $probeResult = static fn(string $buffered, string $served): bool =>
        (bool)$probe->invoke($evidence, $stubNode($served), $buffered === '', null, $buffered);
    $t->record('object-store fallback: an unchanged nonempty object passes on the full comparison alone',
        $probeResult('synthetic-AAAA', 'synthetic-AAAA') === true, 'control');
    $t->record('object-store fallback: a same-size replacement fails the final probe',
        $probeResult('synthetic-AAAA', 'synthetic-BBBB') === false, 'replacement');
    $t->record('object-store fallback: an empty buffer against a nonempty object fails',
        $probeResult('', 'synthetic-BBBB') === false, 'grown');
    // Bounded open: the live size is asked from the storage before any stream is opened, so an
    // oversized object is never opened (control above: a small object opens and compares).
    $opened = 0;
    $sizedStorage = new class([]) extends \OC\Files\Storage\Temporary {
        /** @var int live size reported by the storage; sizeCalls counts the live-size questions */
        public int $liveSize = 0;
        public int $sizeCalls = 0;
        public function filesize($path): int|false {
            $this->sizeCalls++;
            return $this->liveSize;
        }
    };
    $sizedBytes = 'synthetic in-range bytes';
    $sizedNode = new class($sizedStorage, $opened, $sizedBytes) extends \OC\Files\Node\File {
        public function __construct(private $store, private int &$opened, private string $bytes) {}
        public function getStorage(): \OCP\Files\Storage\IStorage { return $this->store; }
        public function getInternalPath(): string { return 'stub'; }
        public function getId(): int { return 1; }
        public function getSize($includeMounts = true): int { return strlen($this->bytes); }
        public function fopen($mode) {
            $this->opened++;
            $h = fopen('php://memory', 'r+');
            fwrite($h, $this->bytes);
            rewind($h);
            return $h;
        }
    };
    $readAll = new \ReflectionMethod(\OCA\LibreFinance\Service\EvidenceService::class, 'readAll');
    // Oversized live size with a small stale cached size: the storage is asked, nothing is opened.
    $sizedStorage->liveSize = \OCA\LibreFinance\Service\EvidenceService::MAX_BYTES + 1;
    $t->record('an oversized live object is rejected by size and never opened',
        $readAll->invoke($evidence, $sizedNode) === null && $opened === 0 && $sizedStorage->sizeCalls === 1,
        'opened ' . $opened . ' size calls ' . $sizedStorage->sizeCalls);
    // Control on the same stub: an in-range live size opens the stream and returns the exact bytes.
    $sizedStorage->liveSize = strlen($sizedBytes);
    $t->record('control: an in-range live object is opened and read exactly',
        $readAll->invoke($evidence, $sizedNode) === $sizedBytes && $opened === 1 && $sizedStorage->sizeCalls === 2,
        'opened ' . $opened . ' size calls ' . $sizedStorage->sizeCalls);

    // Control: an uncontested revoke of a fresh active row audits exactly once.
    $third = $evidence->link($evSpace, $evFileId, 'commercial.invoice', 'seam-third-' . $evFileId);
    $thirdRow = $evidenceRow($third['evidenceId']);
    $evidence->revoke($evSpace, $third['evidenceId']);
    $t->record('control: the winning revoke writes exactly one audit event',
        $auditCount('evidence.revoked', $thirdRow) === 1, 'audit');

    // Link is atomic with its audit record. Seam: a one-shot native Files read listener
    // ends the session while the bytes are read, so the audit write (which needs the
    // acting user) fails after the evidence row was inserted inside the transaction.
    $rollbackSubject = 'seam-rollback-' . $evFileId;
    $rowsForSubject = static function () use ($db, $evSpace, $rollbackSubject): int {
        $q = $db->getQueryBuilder();
        return (int)$q->select($q->func()->count('*'))->from('lf_evidence')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($evSpace, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('subject_id', $q->createNamedParameter($rollbackSubject)))
            ->executeQuery()->fetchOne();
    };
    // Seam at the audit boundary: a decorating session whose user lookup fails only once the
    // evidence row for this subject is visible inside the open transaction, i.e. exactly at
    // the audit write that follows the insert. Earlier lookups (capability, file checks) pass.
    $armed = true;
    $fired = false;
    $inTransactionAtFire = null;
    $failingSession = new class($session, $rowsForSubject, $armed, $fired,
        static function () use ($db): bool { return $db->inTransaction(); }, $inTransactionAtFire) implements IUserSession {
        public function __construct(private IUserSession $inner, private \Closure $rows,
            private bool &$armed, private bool &$fired, private \Closure $inTx,
            private ?bool &$txAtFire) {}
        public function login($user, $password) { return $this->inner->login($user, $password); }
        public function logout() { $this->inner->logout(); }
        public function setUser($user) { $this->inner->setUser($user); }
        public function getUser() {
            if ($this->armed && ($this->rows)() > 0) {
                $this->armed = false;
                $this->fired = true;
                $this->txAtFire = ($this->inTx)();
                return null;
            }
            return $this->inner->getUser();
        }
        public function isLoggedIn() { return $this->inner->isLoggedIn(); }
        public function setVolatileActiveUser(?\OCP\IUser $user): void { $this->inner->setVolatileActiveUser($user); }
        public function isIncognitoMode(): bool { return $this->inner->isIncognitoMode(); }
        public function setIncognitoMode(bool $incognitoMode): void { $this->inner->setIncognitoMode($incognitoMode); }
        public function getImpersonatingUserID(): ?string { return $this->inner->getImpersonatingUserID(); }
        public function setImpersonatingUserID(bool $useCurrentUser = true): void {
            $this->inner->setImpersonatingUserID($useCurrentUser);
        }
    };
    $seamEvidence = new \OCA\LibreFinance\Service\EvidenceService($db,
        new \OCA\LibreFinance\Service\AccessService($db, $failingSession, $groups,
            $governance, \OC::$server->get(\OCA\LibreFinance\Service\SaasPolicyRuntimeGate::class),
            \OC::$server->get(\OCP\IRequest::class)),
        \OC::$server->get(\OCA\LibreFinance\Service\WriteService::class),
        $rootFolder, $users, \OC::$server);
    $failure = $thrown(static fn() => $seamEvidence->link($evSpace, $evFileId, 'commercial.invoice', $rollbackSubject));
    $armed = false;
    $t->record('audit-failure seam fired with the evidence row present in the transaction', $fired, $fired ? 'fired' : 'not fired');
    $t->record('the failure is the audit write after the evidence insert',
        $fired && $failure === 'authentication_required', $failure);
    $t->record('the audit failure happened inside the open link transaction', $inTransactionAtFire === true,
        var_export($inTransactionAtFire, true));
    $t->record('failed audit rolls the evidence row back', $rowsForSubject() === 0, 'rows ' . $rowsForSubject());
    $t->record('the failed link leaves the shared connection outside any transaction',
        $db->inTransaction() === false, var_export($db->inTransaction(), true));
    $retry = $evidence->link($evSpace, $evFileId, 'commercial.invoice', $rollbackSubject);
    $t->record('the retried link committed and left no open transaction',
        $db->inTransaction() === false, var_export($db->inTransaction(), true));
    $t->record('retry after rollback yields exactly one available reference',
        $retry['status'] === 'available' && $rowsForSubject() === 1
            && $auditCount('evidence.linked', $evidenceRow($retry['evidenceId'])) === 1, 'rows ' . $rowsForSubject());

    // Revocation committing while the file is observed must not release metadata or bytes.
    $raceTarget = $evidence->link($evSpace, $evFileId, 'reporting.snapshot', 'seam-race-' . $evFileId);
    $control = $evidence->read($evSpace, $raceTarget['evidenceId']);
    $t->record('control: an unraced active reference reads with full metadata',
        $control['status'] === 'available' && ($control['sha256'] ?? null) === hash('sha256', $evBytes), 'control');
    $raceArmed = true;
    \OC::$server->get(\OCP\EventDispatcher\IEventDispatcher::class)->addListener(
        \OCP\Files\Events\Node\BeforeNodeReadEvent::class,
        static function () use (&$raceArmed, $setColumn, $raceTarget): void {
            if ($raceArmed) {
                $raceArmed = false;
                $setColumn($raceTarget['evidenceId'], 'state', 'revoked');
            }
        });
    $raced = $evidence->read($evSpace, $raceTarget['evidenceId']);
    $raceArmed = false;
    $t->record('revocation during observation yields the redacted unavailable view',
        $raced['state'] === 'revoked' && $raced['status'] === 'unavailable'
            && !array_key_exists('sha256', $raced) && !array_key_exists('fileId', $raced)
            && array_keys($raced) !== [] && (function () use ($raced): bool {
                $keys = array_keys($raced);
                sort($keys);
                return $keys === ['contractVersion', 'evidenceId', 'spaceId', 'state', 'status'];
            })(), (string)$raced['state']);
    $t->record('a revoked reference never downloads bytes',
        $thrown(static fn() => $evidence->download($evSpace, $raceTarget['evidenceId'])) === 'evidence_unavailable',
        'download');
    // Revocation committing during the download's own observation: a second active reference.
    $dlTarget = $evidence->link($evSpace, $evFileId, 'reporting.snapshot', 'seam-dlrace-' . $evFileId);
    $dlControl = $evidence->download($evSpace, $dlTarget['evidenceId']);
    $t->record('control: an unraced active reference downloads the exact bytes',
        $dlControl['content'] === $evBytes, 'control');
    $dlArmed = true;
    \OC::$server->get(\OCP\EventDispatcher\IEventDispatcher::class)->addListener(
        \OCP\Files\Events\Node\BeforeNodeReadEvent::class,
        static function () use (&$dlArmed, $setColumn, $dlTarget): void {
            if ($dlArmed) {
                $dlArmed = false;
                $setColumn($dlTarget['evidenceId'], 'state', 'revoked');
            }
        });
    $dlResult = $thrown(static fn() => $evidence->download($evSpace, $dlTarget['evidenceId']));
    $t->record('revocation during the download observation releases no bytes',
        !$dlArmed && $dlResult === 'evidence_unavailable', (string)$dlResult);
    $dlArmed = false;

    // Revocation committing after the link transaction but before its final check: the
    // committed ID is still returned, with the refreshed state and no file/version/hash.
    $linkRaceSubject = 'seam-linkrace-' . $evFileId;
    $linkRaceControl = $evidence->link($evSpace, $evFileId, 'reporting.snapshot', 'seam-linkctl-' . $evFileId);
    $t->record('control: an unraced link returns the full active view',
        $linkRaceControl['state'] === 'active' && ($linkRaceControl['sha256'] ?? null) === hash('sha256', $evBytes)
            && ($linkRaceControl['fileId'] ?? null) === $evFileId, 'control');
    $linkRaceArmed = true;
    $linkRaceRevokedId = null;
    \OC::$server->get(\OCP\EventDispatcher\IEventDispatcher::class)->addListener(
        \OCP\Files\Events\Node\BeforeNodeReadEvent::class,
        static function () use (&$linkRaceArmed, &$linkRaceRevokedId, $db, $evSpace, $linkRaceSubject): void {
            // Only after the link transaction committed: inside it the row is visible on this
            // connection, but revoking there would not be the post-commit race under test.
            if (!$linkRaceArmed || $db->inTransaction()) {
                return;
            }
            $q = $db->getQueryBuilder();
            $id = $q->select('evidence_id')->from('lf_evidence')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($evSpace, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('subject_id', $q->createNamedParameter($linkRaceSubject)))
                ->executeQuery()->fetchOne();
            if ($id !== false) {
                $linkRaceArmed = false;
                $linkRaceRevokedId = (string)$id;
                $u = $db->getQueryBuilder();
                $u->update('lf_evidence')->set('state', $u->createNamedParameter('revoked'))
                    ->where($u->expr()->eq('space_id', $u->createNamedParameter($evSpace, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                    ->andWhere($u->expr()->eq('evidence_id', $u->createNamedParameter((string)$id)))
                    ->executeStatement();
            }
        });
    $linkRaced = $evidence->link($evSpace, $evFileId, 'reporting.snapshot', $linkRaceSubject);
    $t->record('link racing a revocation returns the committed ID, refreshed state and no file data',
        !$linkRaceArmed && $linkRaceRevokedId !== null && ($linkRaced['evidenceId'] ?? '') === $linkRaceRevokedId
            && $linkRaced['state'] === 'revoked'
            && $linkRaced['status'] === 'unavailable' && !array_key_exists('sha256', $linkRaced)
            && !array_key_exists('fileId', $linkRaced) && !array_key_exists('versionId', $linkRaced)
            && (function () use ($linkRaced): bool {
                // The complete redacted key set (as in the read race): no subject, kind or creator either.
                $keys = array_keys($linkRaced);
                sort($keys);
                return $keys === ['contractVersion', 'evidenceId', 'spaceId', 'state', 'status'];
            })(),
        (string)($linkRaced['state'] ?? ''));
    $linkRaceArmed = false;

    // A stale filecache (backend changed behind Nextcloud) is never trusted.
    $current = $evidence->link($evSpace, $evFileId, 'statement.line', 'seam-stale-' . $evFileId);
    // Control for the object-generation marker: this local-storage lab reports no object
    // generation, so the identity carries the hash part only and an unchanged file keeps the
    // same identity and stays available (an object store would add a stable -g part).
    $t->record('local storage identity has no object generation part and stays stable when unchanged',
        preg_match('/-h[0-9a-f]{16}(-r\d+)?$/D', (string)$current['versionId']) === 1
            && !str_contains((string)$current['versionId'], '-g')
            && ($stableRead = $evidence->read($evSpace, $current['evidenceId']))['status'] === 'available'
            && $stableRead['versionId'] === $current['versionId'], 'control');
    // The exact integer the link lookup receives: HTTP alone cannot tell 2**53+1 from its rounded
    // neighbor (both are an unknown file), so the controller's pure literal parser is asserted directly.
    $literalParser = new \ReflectionMethod(\OCA\LibreFinance\Controller\EvidenceController::class,
        'parseFileIdLiteral');
    $literalController = (new \ReflectionClass(\OCA\LibreFinance\Controller\EvidenceController::class))
        ->newInstanceWithoutConstructor();
    $parseLiteral = static fn(string $body): ?int => $literalParser->invoke($literalController, $body);
    $literalTail = ',"subjectType":"commercial.invoice","subjectId":"x"}';
    $t->record('the integer above 2**53 written with .0 is parsed exactly, not rounded',
        $parseLiteral('{"fileId":9007199254740993.0' . $literalTail) === 9007199254740993
            && $parseLiteral('{"fileId":9007199254740993' . $literalTail) === 9007199254740993, 'parser');
    $t->record('control: its rounded neighbor is a different exact integer',
        $parseLiteral('{"fileId":9007199254740992.0' . $literalTail) === 9007199254740992
            && $parseLiteral('{"fileId":9007199254740993.0' . $literalTail)
                !== $parseLiteral('{"fileId":9007199254740992.0' . $literalTail), 'parser');
    $t->record('a fractional literal that only rounds to that float has no exact integer',
        $parseLiteral('{"fileId":9007199254740992.0000000000000001' . $literalTail) === null, 'parser');
    $node = $rootFolder->getUserFolder($ownerUid)->getById($evFileId)[0] ?? null;
    $local = $node === null ? false : $node->getStorage()->getLocalFile($node->getInternalPath());
    $t->record('seam file has a local backend path', is_string($local) && is_writable($local), 'storage');
    if (is_string($local) && $node !== null) {
        $tampered = 'synthetic backend change ' . bin2hex(random_bytes(4));
        // The fixture itself is verified before EvidenceService is called, so a setup failure is
        // reported as such and never as an evidence defect.
        $written = file_put_contents($local, $tampered);
        $touched = $written === strlen($tampered) && touch($local, time() + 60);
        $t->record('stale-cache fixture written to the local backend', $written === strlen($tampered) && $touched,
            'fixture setup');
        if ($written !== strlen($tampered) || !$touched) {
            throw new RuntimeException('Stale-cache fixture setup failed (write or touch)');
        }
        $t->record('stale cache makes link fail with file_not_found',
            $thrown(static fn() => $evidence->link($evSpace, $evFileId, 'statement.line', 'seam-stale-new')) === 'file_not_found',
            'link');
        $t->record('stale cache makes existing evidence unavailable and not downloadable',
            $evidence->read($evSpace, $current['evidenceId'])['status'] === 'unavailable'
                && $thrown(static fn() => $evidence->download($evSpace, $current['evidenceId'])) === 'evidence_unavailable',
            'read');
        // Control: after a native rescan the new bytes are linkable, the old reference stays unavailable.
        $node->getStorage()->getScanner()->scanFile($node->getInternalPath());
        $fresh = $evidence->link($evSpace, $evFileId, 'statement.line', 'seam-fresh-' . $evFileId);
        $t->record('after a native rescan the new version links with its own hash',
            $fresh['status'] === 'available' && $fresh['sha256'] === hash('sha256', $tampered)
                && $fresh['versionId'] !== $current['versionId']
                && str_contains((string)$fresh['versionId'], '-h' . substr(hash('sha256', $tampered), 0, 16)),
            (string)$fresh['status']);
        $historical = $evidence->read($evSpace, $current['evidenceId']);
        $t->record('the historical reference is never reinterpreted as the new version',
            $historical['status'] === 'unavailable' && $historical['sha256'] === hash('sha256', $evBytes)
                && $historical['sha256'] !== $fresh['sha256']
                && $historical['versionId'] === $current['versionId'], (string)$historical['status']);
    }

    // ---- Alternate download grant: locked re-check seam (#189) ----
    // B resolves the file through a view-only direct share AND a downloadable folder share. The
    // approval relies on the folder share; a one-shot native mutation of that grant fires at the
    // start of the evidence transaction, i.e. after approval and before the locked re-check.
    $session->setUser($owner);
    $altMembers = $t->check('read the grant revision for the alternate-grant seam', $ownerUid, 'GET',
        $spacePath . '/members', null, 200);
    $t->check('grant B an operator role for the alternate-grant seam', $ownerUid, 'POST',
        $spacePath . '/members',
        ['uid' => $viewerUid, 'role' => 'operator', 'expectedRevision' => (int)($altMembers['grantRevision'] ?? -1)], 200);
    $shareManager = \OC::$server->get(\OCP\Share\IManager::class);
    $seamCanDecorateAlt = $adapter instanceof \OC\DB\ConnectionAdapter && !(new \ReflectionClass($adapter))->isFinal();
    $t->record('alternate-grant seam can decorate the native connection', $seamCanDecorateAlt, get_class($adapter));
    if ($seamCanDecorateAlt) {
        $newUserShare = static function (\OCP\Files\Node $node, bool $downloadable) use ($shareManager, $ownerUid, $viewerUid) {
            $share = $shareManager->newShare();
            $share->setNode($node)->setShareType(\OCP\Share\IShare::TYPE_USER)->setSharedWith($viewerUid)
                ->setSharedBy($ownerUid)->setShareOwner($ownerUid)->setPermissions(\OCP\Constants::PERMISSION_READ);
            if (!$downloadable) {
                $attributes = $share->newAttributes();
                $attributes->setAttribute('permissions', 'download', false);
                $share->setAttributes($attributes);
            }
            $share = $shareManager->createShare($share);
            if ($share->getStatus() !== \OCP\Share\IShare::STATUS_ACCEPTED) {
                $share = $shareManager->acceptShare($share, $viewerUid);
            }
            return $share;
        };
        $rowsForSubjectOf = static function (string $subject) use ($db, $evSpace): int {
            $q = $db->getQueryBuilder();
            return (int)$q->select($q->func()->count('*'))->from('lf_evidence')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($evSpace, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('subject_id', $q->createNamedParameter($subject)))
                ->executeQuery()->fetchOne();
        };
        $runAlt = function (string $mutation, string $op) use ($rootFolder, $ownerUid, $owner, $viewer, $session, $db,
            $adapter, $newUserShare, $shareManager, $evSpace, $users, $rowsForSubjectOf, $evidenceRow, $auditCount): array {
            $tag = bin2hex(random_bytes(4));
            $uf = $rootFolder->getUserFolder($ownerUid);
            $bytes = 'synthetic alternate grant ' . $tag;
            $subject = 'alt-' . $tag;
            $nodeIds = [];
            $armed = false;
            $fired = false;
            $outcome = ['fired' => false, 'threw' => '', 'out' => null, 'rowsBefore' => 0, 'rowsAfter' => 0,
                'downloaded' => 0, 'refused' => 0, 'bytes' => $bytes];
            try {
                $session->setUser($owner);
                $folder = $uf->newFolder('lf-alt-' . $tag);
                $nodeIds[] = $folder->getId();
                $file = $folder->newFile('original.txt', $bytes);
                $fileId = $file->getId();
                $folderShare = $newUserShare($folder, true);
                $newUserShare($file, false);
                $derivativeFileId = 0;
                if ($op === 'derivative') {
                    $derivativeFile = $uf->newFile('lf-alt-d-' . $tag . '.txt', 'synthetic derivative ' . $tag);
                    $derivativeFileId = $derivativeFile->getId();
                    $nodeIds[] = $derivativeFileId;
                    $newUserShare($derivativeFile, true);
                }
                $mutate = function () use (&$armed, &$fired, $mutation, $session, $owner, $viewer, $shareManager,
                    $folderShare, $rootFolder, $ownerUid, $fileId, $tag, &$nodeIds): void {
                    if (!$armed) {
                        return;
                    }
                    $armed = false;
                    $fired = true;
                    $session->setUser($owner);
                    try {
                        if ($mutation === 'revoke') {
                            $shareManager->deleteShare($folderShare);
                        } elseif ($mutation === 'viewonly') {
                            $current = $shareManager->getShareById($folderShare->getFullId());
                            $attributes = $current->newAttributes();
                            $attributes->setAttribute('permissions', 'download', false);
                            $current->setAttributes($attributes);
                            $shareManager->updateShare($current);
                        } elseif ($mutation === 'moveout') {
                            $home = $rootFolder->getUserFolder($ownerUid);
                            $moved = $home->getById($fileId)[0] ?? null;
                            if ($moved !== null) {
                                $moved->move($home->getPath() . '/lf-alt-moved-' . $tag . '.txt');
                            }
                        }
                    } finally {
                        $session->setUser($viewer);
                    }
                };
                $decorated = new class($adapter->getInner(), $mutate) extends \OC\DB\ConnectionAdapter {
                    public function __construct(\OC\DB\Connection $inner, private \Closure $onBegin) {
                        parent::__construct($inner);
                    }
                    public function beginTransaction(): void {
                        ($this->onBegin)();
                        parent::beginTransaction();
                    }
                };
                $service = new \OCA\LibreFinance\Service\EvidenceService($decorated,
                    \OC::$server->get(\OCA\LibreFinance\Service\AccessService::class),
                    \OC::$server->get(\OCA\LibreFinance\Service\WriteService::class),
                    $rootFolder, $users, \OC::$server);
                // The viewer's mounts were loaded by an earlier run; rebuild them so the shares
                // created for this run are mounted (native setup manager, no custom mechanism).
                if (class_exists(\OC\Files\SetupManager::class)) {
                    \OC::$server->get(\OC\Files\SetupManager::class)->tearDown();
                }
                $session->setUser($viewer);
                $parent = $op === 'link' ? null : $service->link($evSpace, $fileId, 'commercial.invoice', $subject);
                $parentRow = $parent === null ? 0 : $evidenceRow($parent['evidenceId']);
                $outcome['rowsBefore'] = $rowsForSubjectOf($subject);
                $armed = $mutation !== 'none';
                try {
                    if ($op === 'download') {
                        $outcome['out'] = $service->download($evSpace, $parent['evidenceId']);
                    } elseif ($op === 'link') {
                        $outcome['out'] = $service->link($evSpace, $fileId, 'commercial.invoice', $subject);
                    } else {
                        $outcome['out'] = $service->link($evSpace, $derivativeFileId, 'commercial.invoice', $subject,
                            'derivative', $parent['evidenceId']);
                    }
                } catch (\DomainException $e) {
                    $outcome['threw'] = $e->getMessage();
                }
                $outcome['fired'] = $fired;
                $outcome['rowsAfter'] = $rowsForSubjectOf($subject);
                if ($parentRow > 0) {
                    $outcome['downloaded'] = $auditCount('evidence.downloaded', $parentRow);
                    $outcome['refused'] = $auditCount('evidence.refused', $parentRow);
                }
            } finally {
                $armed = false;
                $session->setUser($owner);
                $home = $rootFolder->getUserFolder($ownerUid);
                $nodeIds[] = $fileId ?? 0;
                foreach (array_unique($nodeIds) as $nodeId) {
                    try {
                        foreach ($nodeId > 0 ? $home->getById($nodeId) : [] as $stale) {
                            $stale->delete();
                        }
                    } catch (\Throwable $cleanup) {
                        fwrite(STDERR, 'Alternate-grant fixture cleanup failed: ' . $cleanup->getMessage() . PHP_EOL);
                    }
                }
            }
            return $outcome;
        };
        foreach (['none', 'revoke', 'viewonly', 'moveout'] as $mutation) {
            foreach (['download', 'link', 'derivative'] as $op) {
                $r = $runAlt($mutation, $op);
                $label = "alternate grant [$mutation/$op]";
                if ($mutation === 'none') {
                    $ok = $r['fired'] === false && $r['threw'] === '' && match ($op) {
                        'download' => ($r['out']['content'] ?? null) === $r['bytes'] && $r['downloaded'] === 1,
                        'link' => ($r['out']['status'] ?? '') === 'available' && $r['rowsAfter'] === $r['rowsBefore'] + 1,
                        default => ($r['out']['status'] ?? '') === 'available' && ($r['out']['kind'] ?? '') === 'derivative'
                            && $r['rowsAfter'] === $r['rowsBefore'] + 1,
                    };
                    $t->record("$label control: a view-only mount beside a downloadable folder share is still approved",
                        $ok, json_encode(['threw' => $r['threw'], 'rows' => [$r['rowsBefore'], $r['rowsAfter']], 'downloaded' => $r['downloaded']]));
                    continue;
                }
                $expected = match ($op) {
                    'download' => 'evidence_unavailable',
                    'link' => 'file_not_found',
                    default => 'evidence_not_found',
                };
                $ok = $r['fired'] === true && $r['threw'] === $expected && $r['out'] === null
                    && $r['rowsAfter'] === $r['rowsBefore']
                    && ($op !== 'download' || ($r['downloaded'] === 0 && $r['refused'] >= 1));
                $t->record("$label the lost alternate grant is refused with no bytes, row or downloaded audit",
                    $ok, json_encode(['fired' => $r['fired'], 'threw' => $r['threw'],
                        'rows' => [$r['rowsBefore'], $r['rowsAfter']], 'downloaded' => $r['downloaded'], 'refused' => $r['refused']]));
            }
        }
    }
    $session->setUser($admin);
} finally {
    // A failed assertion can leave a transaction opened by the evidence test. It is closed first,
    // so the separate DAV request below is not blocked by a held write lock (nothing changes when
    // the transaction is already closed).
    if (isset($db)) {
        for ($open = 0; $open < 8 && $db->inTransaction(); $open++) {
            try {
                $db->rollBack();
            } catch (\Throwable $rollbackFailure) {
                fwrite(STDERR, 'Evidence transaction rollback failed: ' . $rollbackFailure->getMessage() . PHP_EOL);
                $transactionCleanupFailure = 'rollback exception';
                break;
            }
        }
        // Reported after teardown, separately from the DAV result.
        if ($transactionCleanupFailure === null && $db->inTransaction()) {
            fwrite(STDERR, 'Evidence transaction is still open after rollback' . PHP_EOL);
            $transactionCleanupFailure = 'transaction still open';
        }
    }
    // The synthetic file is removed even when an assertion failed; a failing DAV delete
    // must not prevent the group cleanup or the governance restoration below.
    if (isset($evName)) {
        try {
            if ((!isset($evFileId) || $evFileId <= 0) && ($evPutOcId ?? '') !== '') {
                // The first identity lookup failed: retry it and adopt the file only when its opaque
                // ID equals the one the create-only PUT returned.
                try {
                    $retry = $t->davIdentity($ownerUid, $evName);
                    if ($retry['fileId'] > 0 && $retry['ocId'] === $evPutOcId) {
                        $evFileId = $retry['fileId'];
                    }
                } catch (\Throwable) {
                    // still unverified: reported below
                }
            }
            if (!isset($evFileId) || $evFileId <= 0) {
                // No recorded identity (the upload outcome is unknown): never delete by name; an
                // existing file at the path is reported as unresolved cleanup.
                // A confirmed PUT (opaque ID returned) whose identity could not be recovered is
                // unresolved even when the old path is empty: the file may have moved.
                $deleteStatus = ($t->davFileId($ownerUid, $evName) > 0 || ($evPutOcId ?? '') !== ''
                    || ($evPutCreated ?? false) || ($evPutUnresolved ?? false)) ? -1 : 404;
            } else {
                // Bound to the recorded file ID and ETag with a server-side If-Match precondition.
                $deleteStatus = null;
                try {
                    $deleteStatus = $t->davDeleteBound($ownerUid, $evName, (int)$evFileId);
                } catch (\Throwable) {
                    // transient lookup failure: retried once below
                }
                if ($deleteStatus === null || !in_array($deleteStatus, [200, 202, 204, 404], true)) {
                    // A transient failure (for example a lock still held) is retried once; the retry
                    // is the same bound delete, so the file ID and ETag checks still apply.
                    usleep(500000);
                    $deleteStatus = $t->davDeleteBound($ownerUid, $evName, (int)$evFileId);
                }
                if ($deleteStatus === 404) {
                    // An empty path does not prove the recorded ID is gone (the file may have moved);
                    // nothing here deleted it, so it stays reported and any replacement untouched.
                    $deleteStatus = -404;
                }
            }
            // Success or an already absent file are fine. Anything else is remembered and
            // raised as a failed check after the teardown below, because record() throws on a
            // failure and would skip the group and governance restoration.
            if (!in_array($deleteStatus, [200, 202, 204, 404], true)) {
                fwrite(STDERR, 'Synthetic evidence file cleanup returned HTTP ' . $deleteStatus . PHP_EOL);
                $evidenceCleanupFailure = 'HTTP ' . $deleteStatus;
            }
        } catch (\Throwable $cleanupFailure) {
            fwrite(STDERR, 'Synthetic evidence file cleanup failed: ' . $cleanupFailure->getMessage() . PHP_EOL);
            $evidenceCleanupFailure = 'exception';
        }
    }
    try {
        // A failed evidence assertion may leave the owner session active; cleanup needs the admin.
        $session->setUser($admin);
        if ($group !== null) {
            foreach ($subAdmins->getGroupsSubAdmins($group) as $subAdmin) {
                $subAdmins->deleteSubAdmin($subAdmin, $group);
            }
            if (!$group->delete()) {
                throw new RuntimeException('Could not delete the synthetic group');
            }
        }
    } finally {
        $governance->configure($wasManaged);
        $session->setUser(null);
    }
}
// Teardown has completed: now a failed fixture cleanup fails the suite before the final marker.
// Both outcomes are evaluated in one check before anything can throw, so a failure of one never
// hides the other.
$cleanupFailures = [];
if ($evidenceCleanupFailure !== null) {
    $cleanupFailures[] = 'evidence file: ' . (string)$evidenceCleanupFailure;
}
if ($transactionCleanupFailure !== null) {
    $cleanupFailures[] = 'evidence transaction: ' . (string)$transactionCleanupFailure;
}
$t->record('synthetic evidence file and transaction cleanup succeeded', $cleanupFailures === [],
    $cleanupFailures === [] ? 'ok' : implode('; ', $cleanupFailures));
$t->finish();
