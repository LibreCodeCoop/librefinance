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
if (!isset($t, $bcService, $bcServiceOff, $bcThirdResumed, $bcId, $bcBase, $bcBank, $fxDb)) {
    throw new \LogicException('banking-provider-staging.php must be required by banking.php');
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

// ---- provider supplied identity is ignored: another session user changes nothing ----
$bcActAs($b);
$psOther = $psIngest->accept($bcId, $psConn, "batch-actor-$psTag",
    [new PsEntry("ps-3-$psTag", '2026-11-23', 100, 'Another session user')], 'BRL');
$bcActAs($a);
$t->record('a different session user cannot become the row actor',
    array_unique(array_column($psRows($psOther['transactionIds']), 'created_by')) === [PsIngest::SERVICE_ACTOR],
    'service actor');
$t->record('a statement entry has no actor field a provider could set',
    array_keys(get_object_vars($psE1)) === ['externalId', 'date', 'amountMinor', 'description'], 'entry fields');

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
    $psCount('lfb_provider_batches') === $psBatchesBefore + 5, 'five accepted batches');
