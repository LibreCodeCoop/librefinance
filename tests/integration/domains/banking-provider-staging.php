<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Provider statement staging (#351). This file is required by
// tests/integration/domains/banking.php right after the bank connection
// lifecycle checks and shares its scope ($t, $a, $b, $fxDb, $bcId, $bcBase,
// $bcBank, $bcService, $bcServiceOff, $bcThirdResumed, $bcActAs, $bcExpect).
// The harness is finished by banking.php. It runs unchanged on SQLite,
// MariaDB and PostgreSQL because it only uses the query builder.
// Synthetic overlapping worker (a separate PHP process with its own database
// connection), started by the concurrency checks at the end of this file with
// proc_open, like tests/ci/check-bank-preview-policy-race.php. Protocol:
// print READY, wait for GO on stdin, run one operation, print RESULT or ERROR.
if (PHP_SAPI === 'cli' && ($argv[1] ?? '') === '--worker') {
    if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
        throw new \LogicException('the provider staging worker must be started directly');
    }
    require_once '/var/www/html/lib/base.php';
    \OC_App::loadApp('librefinance');
    [, , $wMode, $wSpace, $wConn, $wKey, $wCount, $wVersion] = array_pad($argv, 8, '0');
    $wStub = new class('lfsynthbank', 'librefinance_synthbank')
        implements \OCA\LibreFinance\Domain\Banking\Providers\BankProviderInterface {
        public function __construct(private string $id, public string $app) {}
        public function appId(): string { return $this->app; }
        public function id(): string { return $this->id; }
        public function name(): string { return 'Synthetic bank'; }
        public function fetch(\OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext $context,
            \DateTimeImmutable $from, \DateTimeImmutable $through): iterable {
            throw new \LogicException('no remote bank request is allowed in this slice');
        }
    };
    \OC::$server->get(\OCP\EventDispatcher\IEventDispatcher::class)->addListener(
        \OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent::class,
        static function (\OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent $event) use ($wStub): void {
            $event->register($wStub);
        });
    $wSession = \OC::$server->get(\OCP\IUserSession::class);
    $wSession->setUser(\OC::$server->get(\OCP\IUserManager::class)->get('lfmaintestA'));
    $wDb = \OC::$server->get(\OCP\IDBConnection::class);
    $wGuard = \OC::$server->get(\OCA\LibreFinance\Service\AccountReferenceGuard::class);
    $wConnections = new \OCA\LibreFinance\Domain\Banking\BankConnectionService(
        \OC::$server->get(\OCA\LibreFinance\PublicAPI\FinanceApi::class), $wDb, $wSession,
        \OC::$server->get(\OCA\LibreFinance\Domain\Banking\Providers\BankProviderRegistry::class)
            ->withEnabledApps(['librefinance_synthbank']), $wGuard,
        \OC::$server->get(\OCA\LibreFinance\Service\SaasPolicyRuntimeGate::class),
        \OC::$server->get(\OCA\LibreFinance\Service\GovernanceService::class));
    $wIngest = new \OCA\LibreFinance\Domain\Banking\ProviderStatementIngestionService($wDb, $wConnections,
        \OC::$server->get(\OCA\LibreFinance\Service\SaasPolicyRuntimeGate::class),
        \OC::$server->get(\OCA\LibreFinance\Domain\Banking\StatementIdentifierEquivalence::class), $wGuard);
    echo "READY\n";
    fflush(STDOUT);
    if (trim((string)fgets(STDIN)) !== 'GO') {
        exit(2);
    }
    try {
        if ($wMode === 'accept') {
            $wEntries = [];
            for ($i = 0; $i < (int)$wCount; ++$i) {
                $wEntries[] = new \OCA\LibreFinance\Domain\Banking\Providers\BankStatementEntry(
                    "ps-par-$wKey-$i", '2026-12-01', 100 + $i, "Parallel entry $i");
            }
            echo 'RESULT ' . json_encode($wIngest->accept((int)$wSpace, (int)$wConn, $wKey, $wEntries, 'BRL'),
                JSON_THROW_ON_ERROR) . "\n";
        } elseif ($wMode === 'pause') {
            $wPaused = $wConnections->pause((int)$wSpace, (int)$wConn, (int)$wVersion);
            echo 'RESULT ' . json_encode(['status' => $wPaused['status']], JSON_THROW_ON_ERROR) . "\n";
        } else {
            echo "ERROR unknown_mode\n";
        }
    } catch (\Throwable $e) {
        echo 'ERROR ' . get_class($e) . ':' . $e->getMessage() . "\n";
    }
    exit(0);
}

if (!isset($t, $bcService, $bcServiceOff, $bcThirdResumed, $bcId, $bcBase, $bcBank, $fxDb)) {
    // The CI runner executes every domain file directly. This suite needs the
    // banking.php fixtures, so run it through banking.php, which requires this
    // file at its end (with the scope set) and finishes the harness.
    if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
        throw new \LogicException('banking-provider-staging.php must be required by banking.php');
    }
    require __DIR__ . '/banking.php';
    exit(0);
}

use OCA\LibreFinance\Domain\Banking\ProviderStatementIngestionService as PsIngest;
use OCA\LibreFinance\Domain\Banking\Providers\BankStatementEntry as PsEntry;
use OCP\DB\QueryBuilder\IQueryBuilder as PsQb;

$psMake = static fn(\OCA\LibreFinance\Domain\Banking\BankConnectionService $connections): PsIngest =>
    new PsIngest($fxDb, $connections,
        \OC::$server->get(\OCA\LibreFinance\Service\SaasPolicyRuntimeGate::class),
        \OC::$server->get(\OCA\LibreFinance\Domain\Banking\StatementIdentifierEquivalence::class),
        \OC::$server->get(\OCA\LibreFinance\Service\AccountReferenceGuard::class));
$psIngest = $psMake($bcService);
$psIngestOff = $psMake($bcServiceOff);
$psConn = (int)$bcThirdResumed['id'];
$psTag = bin2hex(random_bytes(5));
$bcActAs($a);

$psCount = static function (string $table) use ($fxDb, $bcId): int {
    $q = $fxDb->getQueryBuilder();
    $q->select($q->func()->count('*', 'n'))->from($table)
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($bcId, PsQb::PARAM_INT)));
    return (int)$q->executeQuery()->fetchOne();
};
$psRows = static function (array $ids) use ($fxDb): array {
    $q = $fxDb->getQueryBuilder();
    $q->select('*')->from('lfb_transactions')
        ->where($q->expr()->in('id', $q->createNamedParameter($ids, PsQb::PARAM_INT_ARRAY)))
        ->orderBy('id', 'ASC');
    return $q->executeQuery()->fetchAllAssociative();
};
$psLedger = static function () use ($t, $a, $bcBase): array {
    $journals = $t->check('provider staging reads journals', $a, 'GET', $bcBase . '/journals', null, 200);
    $accounts = $t->check('provider staging reads accounts', $a, 'GET', $bcBase . '/accounts', null, 200);
    return [$journals, $accounts];
};
[$psJournalsBefore, $psAccountsBefore] = $psLedger();
$psBatchesBefore = $psCount('lfb_provider_batches');

$psE1 = new PsEntry("ps-1-$psTag", '2026-11-21', 12345, 'Provider credit');
$psE2 = new PsEntry("ps-2-$psTag", '2026-11-22', -987, 'Provider debit');

// ---- accepted batch: pending evidence attributed to the core service actor ----
$psTxBefore = $psCount('lfb_transactions');
$psOk = $psIngest->accept($bcId, $psConn, "batch-1-$psTag", [$psE1, $psE2], 'BRL');
$psSaved = $psRows($psOk['transactionIds']);
$t->record('provider batch is accepted as pending evidence with exact amounts',
    $psOk['replayed'] === false && $psOk['created'] === 2 && $psOk['skipped'] === 0
        && $psOk['currency'] === 'BRL' && count($psSaved) === 2
        && array_column($psSaved, 'status') === ['pending', 'pending']
        && array_map('intval', array_column($psSaved, 'amount_minor')) === [12345, -987]
        && array_column($psSaved, 'booking_date') === ['2026-11-21', '2026-11-22']
        && array_filter(array_column($psSaved, 'matched_journal_id'), static fn($v) => $v !== null) === []
        && (int)$bcBank === (int)$psSaved[0]['bank_account_id']
        && $psCount('lfb_transactions') === $psTxBefore + 2, 'accepted', $psOk);
$t->record('provider rows and audit use the reserved service actor, never the session user',
    array_unique(array_column($psSaved, 'created_by')) === [PsIngest::SERVICE_ACTOR]
        && PsIngest::SERVICE_ACTOR !== $a && str_contains(PsIngest::SERVICE_ACTOR, ':'), 'actor', $psSaved);
$psAudit = $fxDb->getQueryBuilder();
$psAudit->select('actor_uid', 'action')->from('lfb_audit')
    ->where($psAudit->expr()->in('transaction_id', $psAudit->createNamedParameter($psOk['transactionIds'], PsQb::PARAM_INT_ARRAY)));
$psAuditRows = $psAudit->executeQuery()->fetchAllAssociative();
$t->record('audit provenance names the service actor and provider import action',
    count($psAuditRows) === 2 && array_unique(array_column($psAuditRows, 'actor_uid')) === [PsIngest::SERVICE_ACTOR]
        && array_unique(array_column($psAuditRows, 'action')) === ['bank_transaction.provider_imported'], 'audit', $psAuditRows);
$psBatch = $fxDb->getQueryBuilder();
$psBatch->select('*')->from('lfb_provider_batches')
    ->where($psBatch->expr()->eq('space_id', $psBatch->createNamedParameter($bcId, PsQb::PARAM_INT)))
    ->andWhere($psBatch->expr()->eq('batch_key', $psBatch->createNamedParameter("batch-1-$psTag")));
$psBatchRow = $psBatch->executeQuery()->fetchAssociative();
$t->record('replay ledger stores provenance and hash',
    $psBatchRow !== false && (int)$psBatchRow['connection_id'] === $psConn
        && (string)$psBatchRow['actor_uid'] === PsIngest::SERVICE_ACTOR
        && strlen((string)$psBatchRow['payload_hash']) === 64
        && json_decode((string)$psBatchRow['transaction_ids'], true) === $psOk['transactionIds'], 'batch row');

// ---- counterparty: completes stored lines, is searchable and never conflicts ----
$psNamed = [new PsEntry("ps-1-$psTag", '2026-11-21', 12345, 'Provider credit', "Payee One $psTag"),
    new PsEntry("ps-2-$psTag", '2026-11-22', -987, 'Provider debit', "Payee Two $psTag")];
$psReplay = $psIngest->accept($bcId, $psConn, "batch-1-$psTag", $psNamed, 'BRL');
$t->record('a replay that now tells the counterparty completes the stored lines',
    $psReplay['replayed'] === true && $psReplay['created'] === 0
        && array_column($psRows($psOk['transactionIds']), 'counterparty') === ["Payee One $psTag", "Payee Two $psTag"],
    'same lines, names completed', $psReplay);
$psOther = [new PsEntry("ps-1-$psTag", '2026-11-21', 12345, 'Provider credit', 'Other name'),
    new PsEntry("ps-unknown-$psTag", '2026-11-21', 5, 'Unknown', 'Unknown name')];
$t->record('a stored counterparty is kept and unknown entries are ignored',
    $psIngest->fillCounterparties($bcId, $psConn, $psOther) === 0
        && $psRows([$psOk['transactionIds'][0]])[0]['counterparty'] === "Payee One $psTag"
        && $psCount('lfb_transactions') === $psTxBefore + 2, 'nothing changed');
$t->check('statement lines are found by counterparty', $a, 'GET',
    $bcBase . '/activity?search=' . rawurlencode("payee two $psTag"), null, 200,
    static fn(array $v): bool => count($v['items'] ?? []) === 1 && $v['items'][0]['source'] === 'statement'
        && $v['items'][0]['counterparty'] === "Payee Two $psTag" && $v['items'][0]['description'] === 'Provider debit');

// ---- provider supplied identity is ignored: another session user changes nothing ----
$bcActAs($b);
$psOther = $psIngest->accept($bcId, $psConn, "batch-actor-$psTag",
    [new PsEntry("ps-3-$psTag", '2026-11-23', 100, 'Another session user')], 'BRL');
$bcActAs($a);
$t->record('a different session user cannot become the row actor',
    array_unique(array_column($psRows($psOther['transactionIds']), 'created_by')) === [PsIngest::SERVICE_ACTOR],
    'service actor');
$t->record('a statement entry has no actor field a provider could set',
    array_keys(get_object_vars($psE1)) === ['externalId', 'date', 'amountMinor', 'description', 'counterparty'], 'entry fields');

// ---- replay and conflicting reuse of the key ----
$psTxMid = $psCount('lfb_transactions');
$psAuditMid = $psCount('lfb_audit');
$psReplay = $psIngest->accept($bcId, $psConn, "batch-1-$psTag", [$psE1, $psE2], 'BRL');
$t->record('replaying the same key and payload creates no duplicate',
    $psReplay['replayed'] === true && $psReplay['created'] === 0
        && $psReplay['transactionIds'] === $psOk['transactionIds']
        && $psCount('lfb_transactions') === $psTxMid && $psCount('lfb_audit') === $psAuditMid, 'replayed', $psReplay);
$bcExpect('the same key with a different payload is rejected', static fn() => $psIngest->accept($bcId, $psConn,
    "batch-1-$psTag", [$psE1], 'BRL'), 'provider_batch_conflict');
$psAgain = $psIngest->accept($bcId, $psConn, "batch-again-$psTag", [$psE1, $psE2], 'BRL');
$t->record('a new key with already staged identical entries stages nothing new',
    $psAgain['replayed'] === false && $psAgain['created'] === 0 && $psAgain['skipped'] === 2
        && $psAgain['transactionIds'] === $psOk['transactionIds'] && $psCount('lfb_transactions') === $psTxMid, 'dedup', $psAgain);
$psDup = false;
try {
    $raw = $fxDb->getQueryBuilder();
    $raw->insert('lfb_provider_batches')->values([
        'space_id' => $raw->createNamedParameter($bcId, PsQb::PARAM_INT),
        'connection_id' => $raw->createNamedParameter($psConn, PsQb::PARAM_INT),
        'bank_account_id' => $raw->createNamedParameter($bcBank, PsQb::PARAM_INT),
        'provider_id' => $raw->createNamedParameter('lfsynthbank'),
        'batch_key' => $raw->createNamedParameter("batch-1-$psTag"),
        'payload_hash' => $raw->createNamedParameter(str_repeat('a', 64)),
        'entry_count' => $raw->createNamedParameter(1, PsQb::PARAM_INT),
        'created_count' => $raw->createNamedParameter(1, PsQb::PARAM_INT),
        'transaction_ids' => $raw->createNamedParameter('[]'),
        'actor_uid' => $raw->createNamedParameter(PsIngest::SERVICE_ACTOR),
        'created_at' => $raw->createNamedParameter(time(), PsQb::PARAM_INT),
    ])->executeStatement();
} catch (\OCP\DB\Exception $e) {
    $psDup = $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION;
}
$t->record('the unique batch key makes a concurrent duplicate submission lose', $psDup, 'unique constraint');

// ---- a conflicting entry rejects the whole batch atomically ----
$psTxConflict = $psCount('lfb_transactions');
$psAuditConflict = $psCount('lfb_audit');
$psBatchesConflict = $psCount('lfb_provider_batches');
$bcExpect('a conflicting entry rejects the whole batch', static fn() => $psIngest->accept($bcId, $psConn,
    "batch-conflict-$psTag", [
        new PsEntry("ps-new-$psTag", '2026-11-24', 5000, 'Valid sibling'),
        new PsEntry("ps-1-$psTag", '2026-11-21', 12346, 'Provider credit'),
    ], 'BRL'), 'bank_import_conflict');
$t->record('the rejected batch left no row, audit event or replay record',
    $psCount('lfb_transactions') === $psTxConflict && $psCount('lfb_audit') === $psAuditConflict
        && $psCount('lfb_provider_batches') === $psBatchesConflict, 'atomic');
$bcExpect('a duplicate entry inside one batch is rejected', static fn() => $psIngest->accept($bcId, $psConn,
    "batch-dupe-$psTag", [$psE1, $psE1], 'BRL'), 'invalid_import_transaction');
$bcExpect('an empty batch is rejected', static fn() => $psIngest->accept($bcId, $psConn,
    "batch-empty-$psTag", [], 'BRL'), 'invalid_import_batch');
$bcExpect('an invalid batch key is rejected', static fn() => $psIngest->accept($bcId, $psConn,
    'bad key', [$psE1], 'BRL'), 'invalid_import_batch');

// ---- a bank entry already imported another way adopts that line instead of duplicating it ----
$psLine = static function (string $date, int $amount, string $actor, string $description) use ($fxDb, $bcId, $bcBank): int {
    $q = $fxDb->getQueryBuilder();
    $q->insert('lfb_transactions')->values([
        'space_id' => $q->createNamedParameter($bcId, PsQb::PARAM_INT),
        'bank_account_id' => $q->createNamedParameter($bcBank, PsQb::PARAM_INT),
        'external_id' => $q->createNamedParameter('lfm:' . bin2hex(random_bytes(16))),
        'booking_date' => $q->createNamedParameter($date), 'amount_minor' => $q->createNamedParameter($amount, PsQb::PARAM_INT),
        'description' => $q->createNamedParameter($description), 'status' => $q->createNamedParameter('pending'),
        'created_by' => $q->createNamedParameter($actor), 'created_at' => $q->createNamedParameter(time(), PsQb::PARAM_INT),
    ])->executeStatement();
    return (int)$fxDb->lastInsertId('*PREFIX*lfb_transactions');
};
$psAdoptAmount = random_int(100000, 999999);
$psImported = $psLine('2026-11-26', $psAdoptAmount, $a, 'Imported history line');
$psTxAdopt = $psCount('lfb_transactions');
$psAdopt = $psIngest->accept($bcId, $psConn, "batch-adopt-$psTag", [new PsEntry("ps-adopt-$psTag", '2026-11-26', $psAdoptAmount, 'BANK TEXT')], 'BRL');
$psAdoptAudit = $fxDb->getQueryBuilder();
$psAdoptAudit->select('action')->from('lfb_audit')
    ->where($psAdoptAudit->expr()->eq('transaction_id', $psAdoptAudit->createNamedParameter($psImported, PsQb::PARAM_INT)));
$t->record('a bank entry already imported another way adopts that line and inserts nothing',
    $psAdopt['created'] === 0 && $psAdopt['transactionIds'] === [$psImported] && $psCount('lfb_transactions') === $psTxAdopt
        && in_array('bank_transaction.provider_adopted', $psAdoptAudit->executeQuery()->fetchFirstColumn(), true), 'adopted', $psAdopt);
$psAdoptAgain = $psIngest->accept($bcId, $psConn, "batch-adopt-again-$psTag", [new PsEntry("ps-adopt-$psTag", '2026-11-26', $psAdoptAmount, 'BANK TEXT', 'Adopted Payee')], 'BRL');
$t->record('the adopted identity keeps resolving to the imported line', $psAdoptAgain['created'] === 0
    && $psAdoptAgain['transactionIds'] === [$psImported] && $psCount('lfb_transactions') === $psTxAdopt
    && $psRows([$psImported])[0]['counterparty'] === 'Adopted Payee' && $psRows([$psImported])[0]['description'] === 'Imported history line',
    'adopted replay, counterparty completed', $psAdoptAgain);
$bcExpect('an adopted identity with another amount is a conflict', static fn() => $psIngest->accept($bcId, $psConn,
    "batch-adopt-conflict-$psTag", [new PsEntry("ps-adopt-$psTag", '2026-11-26', $psAdoptAmount + 1, 'BANK TEXT')], 'BRL'), 'bank_import_conflict');
$psSecond = $psIngest->accept($bcId, $psConn, "batch-adopt-second-$psTag", [new PsEntry("ps-adopt2-$psTag", '2026-11-26', $psAdoptAmount, 'BANK TEXT')], 'BRL');
$t->record('a second movement with the same date and amount is inserted (one adoption per line)',
    $psSecond['created'] === 1 && $psSecond['transactionIds'] !== [$psImported], 'second', $psSecond);

// ---- repair: lines staged before adoption existed are folded into the imported line ----
$psRepair = \OC::$server->get(\OCA\LibreFinance\Domain\Banking\ProviderDuplicateRepair::class);
$psFoldAmount = random_int(100000, 999999);
$psFoldImported = $psLine('2026-11-27', $psFoldAmount, $a, 'Imported history line');
$psFoldStaged = $psLine('2026-11-27', $psFoldAmount, PsIngest::SERVICE_ACTOR, 'BANK TEXT');
$psFoldName = $fxDb->getQueryBuilder();
$psFoldName->update('lfb_transactions')->set('counterparty', $psFoldName->createNamedParameter('Folded Payee'))
    ->where($psFoldName->expr()->eq('id', $psFoldName->createNamedParameter($psFoldStaged, PsQb::PARAM_INT)))->executeStatement();
$psDry = array_values(array_filter($psRepair->run($bcId, (int)$bcBank, false), static fn(array $p): bool => $p['line'] === $psFoldStaged));
$t->record('the repair dry run lists the duplicate and writes nothing', count($psDry) === 1 && $psDry[0]['adopts'] === $psFoldImported
    && count($psRows([$psFoldStaged])) === 1, 'dry run', $psDry);
$psRepair->run($bcId, (int)$bcBank, true);
$psFoldAdoption = $fxDb->getQueryBuilder();
$psFoldAdoption->select('transaction_id')->from('lfb_provider_adoptions')
    ->where($psFoldAdoption->expr()->eq('transaction_id', $psFoldAdoption->createNamedParameter($psFoldImported, PsQb::PARAM_INT)));
$t->record('applying the repair removes the staged duplicate and adopts the imported line',
    $psRows([$psFoldStaged]) === [] && array_column($psRows([$psFoldImported]), 'counterparty') === ['Folded Payee']
        && (int)$psFoldAdoption->executeQuery()->fetchOne() === $psFoldImported, 'folded');
$psBig = [];
for ($i = 0; $i <= PsIngest::MAX_ENTRIES; ++$i) {
    $psBig[] = new PsEntry("big-$i-$psTag", '2026-11-25', 1, 'Bounded');
}
$bcExpect('an oversized batch is rejected', static fn() => $psIngest->accept($bcId, $psConn,
    "batch-big-$psTag", $psBig, 'BRL'), 'invalid_import_batch');

// ---- currency, authorization and connection state ----
$bcExpect('a currency different from the account and connection is rejected', static fn() => $psIngest->accept($bcId,
    $psConn, "batch-usd-$psTag", [$psE1], 'USD'), 'import_currency_mismatch');
$bcExpect('another workspace cannot use the connection', static fn() => $psIngest->accept((int)$boId, $psConn,
    "batch-foreign-$psTag", [$psE1], 'BRL'), 'connection_unavailable');
$bcExpect('an unknown connection is rejected', static fn() => $psIngest->accept($bcId, 999999999,
    "batch-unknown-$psTag", [$psE1], 'BRL'), 'connection_unavailable');
$bcExpect('a disabled owning app is rejected', static fn() => $psIngestOff->accept($bcId, $psConn,
    "batch-off-$psTag", [$psE1], 'BRL'), 'connection_unavailable');
$psPaused = $bcService->pause($bcId, $psConn, (int)$bcThirdResumed['version']);
$bcExpect('a paused connection is rejected', static fn() => $psIngest->accept($bcId, $psConn,
    "batch-paused-$psTag", [$psE1], 'BRL'), 'connection_unavailable');
$bcExpect('a paused connection cannot replay an accepted batch either', static fn() => $psIngest->accept($bcId,
    $psConn, "batch-1-$psTag", [$psE1, $psE2], 'BRL'), 'connection_unavailable');
$psResumed = $bcService->resume($bcId, $psConn, (int)$psPaused['version']);
$t->record('a resumed connection accepts a new batch',
    $psIngest->accept($bcId, $psConn, "batch-resumed-$psTag",
        [new PsEntry("ps-4-$psTag", '2026-11-26', 700, 'After resume')], 'BRL')['created'] === 1, 'resumed');
$psRevoked = $bcService->revoke($bcId, $psConn, (int)$psResumed['version']);
$bcExpect('a revoked connection is rejected', static fn() => $psIngest->accept($bcId, $psConn,
    "batch-revoked-$psTag", [$psE1], 'BRL'), 'connection_unavailable');

// ---- workspace imports policy (a fresh active connection is needed after revoke) ----
$psConn2 = $bcService->create($bcId, $bcBank, 'lfsynthbank', 'BRL', $bcRef($bcId, $bcBank));
// ---- reconnect (#437): the identity ignores the connection, so the recreated one dedupes ----
$psRcTx = $psCount('lfb_transactions');
$psRcAudit = $psCount('lfb_audit');
$psRcReplay = $psIngest->accept($bcId, (int)$psConn2['id'], "batch-reconnect-$psTag", [$psE1, $psE2], 'BRL');
$t->record('a recreated connection for the same account reuses the earlier rows and ids',
    $psRcReplay['replayed'] === false && $psRcReplay['created'] === 0 && $psRcReplay['skipped'] === 2
    && $psRcReplay['transactionIds'] === $psOk['transactionIds']
    && $psCount('lfb_transactions') === $psRcTx && $psCount('lfb_audit') === $psRcAudit, 'reconnect dedup', $psRcReplay);
foreach ([
    'amount' => new PsEntry("ps-1-$psTag", '2026-11-21', 12346, 'Provider credit'),
    'date' => new PsEntry("ps-1-$psTag", '2026-11-20', 12345, 'Provider credit'),
    'description' => new PsEntry("ps-1-$psTag", '2026-11-21', 12345, 'Provider credit changed'),
] as $psWhat => $psChanged) {
    $bcExpect("a conflicting $psWhat after reconnect rejects the whole batch", static fn() => $psIngest->accept($bcId,
        (int)$psConn2['id'], "batch-reconnect-$psWhat-$psTag",
        [new PsEntry("ps-new-$psWhat-$psTag", '2026-11-27', 1, 'Never staged'), $psChanged], 'BRL'), 'bank_import_conflict');
}
$t->record('rejected reconnect conflicts staged nothing and the ledger is unchanged',
    $psCount('lfb_transactions') === $psRcTx && $psCount('lfb_audit') === $psRcAudit
    && $psLedger() === [$psJournalsBefore, $psAccountsBefore], 'reconnect conflicts');
$bcExpect('the revoked connection still cannot stage after reconnect', static fn() => $psIngest->accept($bcId, $psConn,
    "batch-revoked-again-$psTag", [$psE1], 'BRL'), 'connection_unavailable');
// This workspace is not bound to a SaaS environment, so the workspace policy route reports
// unsupported_scope and only the instance layer applies. Persist the real instance-scope
// policy row (the same storage the admin route writes), remove it in finally, never leave it.
$psTxPolicy = $psCount('lfb_transactions');
$psPolicyScope = static function () use ($fxDb): void {
    $q = $fxDb->getQueryBuilder();
    $q->delete('lf_saas_policy_values')
        ->where($q->expr()->eq('scope_key', $q->createNamedParameter('instance')))
        ->andWhere($q->expr()->eq('policy_key', $q->createNamedParameter('imports.enabled')))
        ->executeStatement();
};
$psPolicyScope();
$psInsertPolicy = $fxDb->getQueryBuilder();
$psInsertPolicy->insert('lf_saas_policy_values')->values([
    'scope_key' => $psInsertPolicy->createNamedParameter('instance'),
    'scope_type' => $psInsertPolicy->createNamedParameter('instance'),
    'policy_key' => $psInsertPolicy->createNamedParameter('imports.enabled'),
    'value_json' => $psInsertPolicy->createNamedParameter('false'),
    'is_cleared' => $psInsertPolicy->createNamedParameter(false, PsQb::PARAM_BOOL),
    'revision' => $psInsertPolicy->createNamedParameter(1, PsQb::PARAM_INT),
    'updated_by' => $psInsertPolicy->createNamedParameter('synthetic'),
    'updated_at' => $psInsertPolicy->createNamedParameter(time(), PsQb::PARAM_INT),
])->executeStatement();
try {
    $bcExpect('disabled imports policy rejects the provider batch', static fn() => $psIngest->accept($bcId,
        (int)$psConn2['id'], "batch-policy-$psTag", [$psE1], 'BRL'), 'module_disabled');
} finally {
    $psPolicyScope();
}
$t->record('the rejected batch under the policy wrote nothing', $psCount('lfb_transactions') === $psTxPolicy, 'no rows');
$psPolicyOk = $psIngest->accept($bcId, (int)$psConn2['id'], "batch-policy-$psTag",
    [new PsEntry("ps-5-$psTag", '2026-11-27', 1, 'Policy restored')], 'BRL');
$t->record('the same key is accepted once imports are enabled again', $psPolicyOk['created'] === 1 && $psPolicyOk['replayed'] === false,
    'accepted', $psPolicyOk);

// ---- an archived workspace receives no provider evidence; restoring it accepts again ----
$psSetArchived = static function (bool $archived) use ($fxDb, $bcId): void {
    $q = $fxDb->getQueryBuilder();
    $q->update('lf_spaces')->set('archived', $q->createNamedParameter($archived, PsQb::PARAM_BOOL))
        ->where($q->expr()->eq('id', $q->createNamedParameter($bcId, PsQb::PARAM_INT)))->executeStatement();
};
$psArchTx = $psCount('lfb_transactions');
$psArchAudit = $psCount('lfb_audit');
$psArchBatches = $psCount('lfb_provider_batches');
$psSetArchived(true);
try {
    $bcExpect('an archived workspace rejects the provider batch', static fn() => $psIngest->accept($bcId,
        (int)$psConn2['id'], "batch-archived-$psTag",
        [new PsEntry("ps-6-$psTag", '2026-11-29', 9, 'Archived workspace')], 'BRL'), 'space_not_found');
} finally {
    $psSetArchived(false);
}
$t->record('the archived workspace wrote no transaction, audit or batch row',
    $psCount('lfb_transactions') === $psArchTx && $psCount('lfb_audit') === $psArchAudit
        && $psCount('lfb_provider_batches') === $psArchBatches, 'archived atomic');
$psRestored = $psIngest->accept($bcId, (int)$psConn2['id'], "batch-archived-$psTag",
    [new PsEntry("ps-6-$psTag", '2026-11-29', 9, 'Archived workspace')], 'BRL');
$t->record('the restored workspace accepts the same batch key', $psRestored['created'] === 1 && $psRestored['replayed'] === false,
    'restored', $psRestored);

// ---- loser of a same-key race: it already passed the pre-check, so it enters store() after the
// winner committed. The harness reaches the service only in-process (no HTTP route), so the
// interleaving is reproduced deterministically by calling store() directly, exactly as accept()
// does after its pre-check miss. A moved read above the reservation or a lost replay branch fails here.
$psCtx2 = $bcService->executionContext($bcId, (int)$psConn2['id']);
$psRaceEntry = new PsEntry("ps-5-$psTag", '2026-11-27', 1, 'Policy restored');
$psRaceRows = (new \ReflectionMethod(PsIngest::class, 'rows'))->invoke($psIngest, $psCtx2, [$psRaceEntry]);
$psRaceHash = hash('sha256', json_encode(['v' => 1, 'connectionId' => (int)$psConn2['id'],
    'accountId' => $psCtx2->bankAccountId, 'currency' => $psCtx2->currency, 'rows' => $psRaceRows], JSON_THROW_ON_ERROR));
$psStore = new \ReflectionMethod(PsIngest::class, 'store');
$psRaceTx = $psCount('lfb_transactions');
$psRaceAudit = $psCount('lfb_audit');
$psRaceBatches = $psCount('lfb_provider_batches');
$psLoser = $psStore->invoke($psIngest, $bcId, (int)$psConn2['id'], $psCtx2->bankAccountId, "batch-policy-$psTag",
    'BRL', $psRaceRows, $psRaceHash);
$t->record('the loser of a same-key race replays the winner without error or duplicates',
    $psLoser['replayed'] === true && $psLoser['created'] === 0
        && $psLoser['transactionIds'] === $psPolicyOk['transactionIds']
        && $psCount('lfb_transactions') === $psRaceTx && $psCount('lfb_audit') === $psRaceAudit
        && $psCount('lfb_provider_batches') === $psRaceBatches, 'race replay', $psLoser);
$bcExpect('the loser with a different payload under the same key is rejected', static fn() => $psStore->invoke(
    $psIngest, $bcId, (int)$psConn2['id'], $psCtx2->bankAccountId, "batch-policy-$psTag", 'BRL', $psRaceRows,
    str_repeat('b', 64)), 'provider_batch_conflict');
$psDifferent = $psIngest->accept($bcId, (int)$psConn2['id'], "batch-other-key-$psTag",
    [new PsEntry("ps-7-$psTag", '2026-11-30', 11, 'Different key, same account')], 'BRL');
$t->record('a different batch key on the same account still stages normally',
    $psDifferent['created'] === 1 && $psDifferent['replayed'] === false, 'different key', $psDifferent);

// ---- nothing but pending evidence changed; manual imports keep their session actor ----
[$psJournalsAfter, $psAccountsAfter] = $psLedger();
$t->record('provider staging does not change journals', $psJournalsAfter === $psJournalsBefore, 'journals unchanged');
$t->record('provider staging does not change account balances', $psAccountsAfter === $psAccountsBefore, 'balances unchanged');
$psPendingOnly = $fxDb->getQueryBuilder();
$psPendingOnly->select($psPendingOnly->func()->count('*', 'n'))->from('lfb_transactions')
    ->where($psPendingOnly->expr()->eq('created_by', $psPendingOnly->createNamedParameter(PsIngest::SERVICE_ACTOR)))
    ->andWhere($psPendingOnly->expr()->orX(
        $psPendingOnly->expr()->neq('status', $psPendingOnly->createNamedParameter('pending')),
        $psPendingOnly->expr()->isNotNull('matched_journal_id')));
$t->record('every provider row is pending and unmatched', (int)$psPendingOnly->executeQuery()->fetchOne() === 0, 'pending only');
$psManual = $t->checkModule('manual CSV import still records the session user', $a, $app, 'POST', $bcBase . '/imports',
    ['bankAccountId' => $bcBank, 'csv' => "id,date,amount,description\nps-manual-$psTag,2026-11-28,3.50,Synthetic manual after provider\n"], 201,
    static fn(array $v): bool => $v['imported'] === 1);
$psManualRow = $fxDb->getQueryBuilder();
$psManualRow->select('created_by')->from('lfb_transactions')
    ->where($psManualRow->expr()->eq('space_id', $psManualRow->createNamedParameter($bcId, PsQb::PARAM_INT)))
    ->andWhere($psManualRow->expr()->eq('description', $psManualRow->createNamedParameter('Synthetic manual after provider')));
$t->record('the manual import actor is the session user', $psManualRow->executeQuery()->fetchOne() === $a, 'session actor');
$t->record('provider batches accumulated only the accepted keys',
    $psCount('lfb_provider_batches') === $psBatchesBefore + 7 + 3 + 1, 'seven accepted batches, three adoption batches and the reconnect batch (#437)');

// ---- #417: a window above 100 entries is staged in several batches; identities are stable ----
// Snapshot after the manual import above: only the multi-batch staging may happen between the two reads.
[$psJournalsPreChunks, $psAccountsPreChunks] = $psLedger();
$psChunkEntries = [];
for ($i = 0; $i < 201; ++$i) {
    $psChunkEntries[] = new PsEntry(sprintf('ps-chunk-%03d-%s', $i, $psTag), '2026-11-26', 100 + $i, 'Chunked window');
}
$psTxBeforeChunks = $psCount('lfb_transactions');
$psChunkCreated = 0;
foreach (array_chunk($psChunkEntries, 100) as $psIdx => $psChunk) {
    $psRes = $psIngest->accept($bcId, (int)$psConn2['id'], "batch-chunk-a$psIdx-$psTag", $psChunk, 'BRL');
    $psChunkCreated += $psRes['created'];
}
$t->record('three batches (100, 100, 1) stage every entry once',
    $psChunkCreated === 201 && $psCount('lfb_transactions') === $psTxBeforeChunks + 201, 'chunks');
// Retry with different boundaries (50-entry chunks): same identities, every entry skipped.
$psSkipped = 0;
foreach (array_chunk($psChunkEntries, 50) as $psIdx => $psChunk) {
    $psRes = $psIngest->accept($bcId, (int)$psConn2['id'], "batch-chunk-b$psIdx-$psTag", $psChunk, 'BRL');
    $psSkipped += $psRes['skipped'] + $psRes['created'] * 1000;
}
$t->record('a retry with different batch boundaries keeps identities and creates nothing',
    $psSkipped === 201 && $psCount('lfb_transactions') === $psTxBeforeChunks + 201, 'different boundaries');
// Conflicting evidence in a later batch rejects only that batch; earlier batches stay staged.
$psConflictChunk = $psChunkEntries;
$psConflictChunk[150] = new PsEntry(sprintf('ps-chunk-%03d-%s', 150, $psTag), '2026-11-26', 999999, 'Chunked window');
$psTxBeforeConflict = $psCount('lfb_transactions');
$bcExpect('conflicting evidence in a later batch is rejected', static fn() => $psIngest->accept($bcId, (int)$psConn2['id'],
    "batch-chunk-c-$psTag", array_slice($psConflictChunk, 100, 100), 'BRL'), 'bank_import_conflict');
$t->record('the rejected later batch left the staged evidence unchanged',
    $psCount('lfb_transactions') === $psTxBeforeConflict, 'later conflict');
[$psJournalsChunks, $psAccountsChunks] = $psLedger();
$t->record('multi-batch staging does not change journals or account balances',
    $psJournalsChunks === $psJournalsPreChunks && $psAccountsChunks === $psAccountsPreChunks
    && $psJournalsChunks === $psJournalsBefore, 'chunk ledger');

// ---- real overlap: separate PHP processes with their own database connections ----
// $psRun starts the workers, waits (bounded by stream timeouts) until every one is READY,
// releases them together with GO and collects one RESULT/ERROR line each.
$psRun = static function (array $jobs) use ($psTag): array {
    $running = [];
    foreach ($jobs as $i => $job) {
        $pipes = [];
        $process = proc_open([PHP_BINARY, __FILE__, '--worker', ...array_map('strval', $job)],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('Unable to start the synthetic provider worker');
        }
        stream_set_timeout($pipes[1], 60);
        $running[$i] = [$process, $pipes];
    }
    $outputs = [];
    try {
        foreach ($running as $i => [, $pipes]) {
            $ready = fgets($pipes[1]);
            if (!is_string($ready) || trim($ready) !== 'READY') {
                throw new \RuntimeException('Worker not ready: ' . (string)stream_get_contents($pipes[2]));
            }
        }
        foreach ($running as [, $pipes]) {
            fwrite($pipes[0], "GO\n");
            fflush($pipes[0]);
        }
        foreach ($running as $i => [, $pipes]) {
            $line = fgets($pipes[1]);
            $outputs[$i] = is_string($line) ? trim($line) : 'ERROR no_output ' . (string)stream_get_contents($pipes[2]);
        }
    } finally {
        foreach ($running as [$process, $pipes]) {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
        }
    }
    return $outputs;
};
$psDecode = static fn(string $line): ?array => str_starts_with($line, 'RESULT ')
    ? json_decode(substr($line, 7), true, 8, JSON_THROW_ON_ERROR) : null;

// N parallel submissions of the same key and payload: one creates, the rest replay it.
for ($psRound = 1; $psRound <= 3; ++$psRound) {
    $psKey = "par-$psRound-$psTag";
    $psTx0 = $psCount('lfb_transactions');
    $psAu0 = $psCount('lfb_audit');
    $psBa0 = $psCount('lfb_provider_batches');
    $psLines = $psRun(array_fill(0, 4, ['accept', $bcId, (int)$psConn2['id'], $psKey, 3]));
    $psResults = array_map($psDecode, $psLines);
    $psAllOk = !in_array(null, $psResults, true);
    $psCreators = $psAllOk ? array_filter($psResults, static fn(array $r): bool => $r['replayed'] === false) : [];
    $psIds = $psAllOk ? array_unique(array_map(static fn(array $r): string => json_encode($r['transactionIds']), $psResults)) : [];
    $t->record("parallel same-key submissions round $psRound: every worker succeeds, exactly one creates",
        $psAllOk && count($psCreators) === 1 && array_values($psCreators)[0]['created'] === 3
            && count($psIds) === 1 && count(array_unique(array_column($psResults, 'batchKey'))) === 1,
        'one creator, the rest replayed', $psLines);
    $t->record("parallel same-key submissions round $psRound: no duplicate transaction, audit or batch row",
        $psCount('lfb_transactions') === $psTx0 + 3 && $psCount('lfb_audit') === $psAu0 + 3
            && $psCount('lfb_provider_batches') === $psBa0 + 1, 'exact row deltas');
}

// A pause overlapping an in-flight batch ends in one of two consistent orders: the batch
// commits (and the pause follows it) or it is refused with connection_unavailable and writes nothing.
$psKey = "par-pause-$psTag";
$psVersionQ = $fxDb->getQueryBuilder();
$psVersionQ->select('version')->from('lfb_connections')
    ->where($psVersionQ->expr()->eq('id', $psVersionQ->createNamedParameter((int)$psConn2['id'], PsQb::PARAM_INT)));
$psVersion = (int)$psVersionQ->executeQuery()->fetchOne();
$psTx0 = $psCount('lfb_transactions');
$psBa0 = $psCount('lfb_provider_batches');
[$psAcceptLine, $psPauseLine] = $psRun([
    ['accept', $bcId, (int)$psConn2['id'], $psKey, 100],
    ['pause', $bcId, (int)$psConn2['id'], $psKey, 0, $psVersion],
]);
$psPauseResult = $psDecode($psPauseLine);
$psAcceptResult = $psDecode($psAcceptLine);
$psBatchWon = $psAcceptResult !== null && $psAcceptResult['created'] === 100
    && $psCount('lfb_transactions') === $psTx0 + 100 && $psCount('lfb_provider_batches') === $psBa0 + 1;
$psBatchRefused = str_contains($psAcceptLine, 'connection_unavailable')
    && $psCount('lfb_transactions') === $psTx0 && $psCount('lfb_provider_batches') === $psBa0;
$t->record('a pause overlapping a batch is ordered consistently with it',
    $psPauseResult !== null && $psPauseResult['status'] === 'paused' && ($psBatchWon || $psBatchRefused),
    'batch before stop, or refused with nothing written', [$psAcceptLine, $psPauseLine]);
$bcExpect('after the stop returned a new batch is refused', static fn() => $psIngest->accept($bcId,
    (int)$psConn2['id'], "par-after-pause-$psTag", [new PsEntry("ps-8-$psTag", '2026-12-02', 5, 'After stop')], 'BRL'),
    'connection_unavailable');
$t->record('the refused batch after the stop wrote nothing',
    $psCount('lfb_provider_batches') === $psBa0 + ($psBatchWon ? 1 : 0), 'no batch row after the stop');
