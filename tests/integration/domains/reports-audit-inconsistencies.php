<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_reports';
$tag = bin2hex(random_bytes(7));
$space = $t->check('create audit space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic audit ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . $space['id'];
$other = $t->check('create isolated foreign audit space', $b, 'POST', '/spaces',
    ['name' => 'Synthetic foreign audit ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$chart = $t->check('read chart', $a, 'GET', $base . '/accounts', null, 200);
$accounts = array_column($chart['accounts'], 'id', 'code');
$cash = (int)$accounts['1000'];
$income = (int)$accounts['4000'];
$path = $base . '/audit-inconsistencies';
$unsupported = ['fiscal_tax_postings' => 'no_tax_posting_policy',
    'bank_statement_balance' => 'no_persisted_statement_balance',
    'member_capital' => 'no_member_capital_source',
    'annual_reserve' => 'no_annual_reserve_source'];
$shape = static function(array $v) use ($unsupported): bool {
    $statuses = array_column($v['checks'], 'status', 'check');
    foreach ($unsupported as $check => $reason) {
        $row = array_values(array_filter($v['checks'], static fn(array $c): bool => $c['check'] === $check))[0] ?? null;
        if ($row === null || $row['status'] !== 'unsupported' || $row['reason'] !== $reason) {
            return false;
        }
    }
    return $v['basis'] === 'authoritative_records' && $v['currency'] === 'BRL'
        && count($v['checks']) === 9 && count($statuses) === 9
        && preg_match('/^[0-9a-f]{64}$/D', $v['fingerprint']) === 1
        && is_array($v['findings']) && is_bool($v['findingsTruncated'])
        && array_keys($v['summary']) === ['error', 'warning', 'info'];
};
// Read-only proof: a digest of every financial and audit table the report reads (lf_ledger_budget is
// the read-budget bookkeeping and is intentionally excluded) is taken BEFORE the first audit request
// and must not move across any audit read.
$auditDb = \OC::$server->get(\OCP\IDBConnection::class);
$stateTables = ['lf_audit', 'lf_journals', 'lf_postings', 'lf_journal_claims', 'lf_categories', 'lf_accounts',
    'lf_fiscal_periods', 'lf_invoice_obligation_links', 'lfi_invoices', 'lfi_invoice_lines', 'lfi_allocations',
    'lfi_bill_origins', 'lfob_obligations', 'lfob_settlements', 'lfb_transactions',
    'lfi_audit', 'lfob_audit', 'lfb_audit'];
$stateDigest = static function (int $spaceId) use ($auditDb, $stateTables): array {
    $digest = [];
    foreach ($stateTables as $table) {
        $q = $auditDb->getQueryBuilder();
        $q->select('*')->from($table)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC');
        $digest[$table] = hash('sha256', json_encode($q->executeQuery()->fetchAllAssociative(), JSON_THROW_ON_ERROR));
    }
    return $digest;
};
$stateBefore = $stateDigest((int)$space['id']);
$unchanged = static fn(): bool => $stateDigest((int)$space['id']) === $stateBefore;
$empty = $t->checkModule('audit lists every check and marks unsupported evidence explicitly', $a, $app, 'GET', $path, null, 200,
    static fn(array $v): bool => $shape($v) && $unchanged());
$t->checkModule('repeated audit reads are identical and write nothing', $a, $app, 'GET', $path, null, 200,
    static fn(array $v): bool => $v === $empty && $unchanged());
$t->checkModule('a snapshot read is identical too and writes nothing', $a, $app, 'GET', $path . '?snapshot=' . $empty['fingerprint'], null, 200,
    static fn(array $v): bool => $v === $empty && $unchanged());
$t->checkModule('the current fingerprint is accepted as a snapshot', $a, $app, 'GET',
    $path . '?snapshot=' . $empty['fingerprint'], null, 200,
    static fn(array $v): bool => $v['fingerprint'] === $empty['fingerprint']);
$t->checkModule('a malformed snapshot is rejected', $a, $app, 'GET', $path . '?snapshot=not-a-digest', null, 422);

$t->check('post synthetic journal', $a, 'POST', $base . '/journals',
    ['debitId' => $cash, 'creditId' => $income, 'amountMinor' => 1250, 'date' => '2026-01-01',
     'memo' => 'Synthetic audit', 'externalKey' => 'audit:' . $tag], 201);
$t->check('control: a journal post changes the state digest', $a, 'GET', $base . '/accounts', null, 200,
    static fn(array $v): bool => !$unchanged());
$stateAfterPost = $stateDigest((int)$space['id']);
$t->checkModule('a snapshot of the previous ledger is stale after a posting (409)', $a, $app, 'GET',
    $path . '?snapshot=' . $empty['fingerprint'], null, 409);
$t->check('the 409 read wrote nothing', $a, 'GET', $base . '/accounts', null, 200,
    static fn(array $v): bool => $stateDigest((int)$space['id']) === $stateAfterPost);
$fresh = $t->checkModule('fresh audit reflects the new ledger state', $a, $app, 'GET', $path, null, 200,
    static fn(array $v): bool => $v['fingerprint'] !== $empty['fingerprint']
        && $v['ledger']['postedPostings'] === '2' && $shape($v));

// Cross-space isolation: the foreign space keeps its own empty ledger and fingerprint.
$t->checkModule('foreign space audit is its own isolated ledger', $b, $app, 'GET',
    '/spaces/' . $other['id'] . '/audit-inconsistencies', null, 200,
    static fn(array $v): bool => $v['ledger']['postedPostings'] === '0' && $v['fingerprint'] !== $fresh['fingerprint']);
$t->checkModule('foreign space cannot use a snapshot of another space', $b, $app, 'GET',
    '/spaces/' . $other['id'] . '/audit-inconsistencies?snapshot=' . $fresh['fingerprint'], null, 409);
$t->checkModule('outside user cannot read the audit of a space (404)', $b, $app, 'GET', $path, null, 404);

// A member without a usable reports capability is a member of a workspace whose
// reports module is disabled: 403 (404 is for outsiders).
$capSpace = $t->check('create workspace for the member without reports.read', $a, 'POST', '/spaces',
    ['name' => 'Synthetic no-capability audit ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$capBase = '/spaces/' . $capSpace['id'];
$t->check('add a member to the no-capability workspace', $a, 'POST', $capBase . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('member with reports.read can read the audit', $b, $app, 'GET',
    $capBase . '/audit-inconsistencies', null, 200);
$t->check('disable reports for the no-capability workspace', $a, 'PUT', $capBase . '/modules/' . $app, ['enabled' => false], 200);
$t->checkModule('member without reports.read is denied the audit with 403', $b, $app, 'GET',
    $capBase . '/audit-inconsistencies', null, 403);
$t->checkModule('member without reports.read is denied a snapshot read with 403', $b, $app, 'GET',
    $capBase . '/audit-inconsistencies?snapshot=not-a-digest', null, 403);
// Seeded corruption: an orphan journal claim (no journal row) in an isolated synthetic space must
// surface with its stable code, severity and an unavailable drill-down; a clean control space must not.
$bad = $t->check('create workspace with seeded corruption', $a, 'POST', '/spaces',
    ['name' => 'Synthetic corrupt audit ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$ins = $auditDb->getQueryBuilder();
$ins->insert('lf_journal_claims')->values([
    'space_id' => $ins->createNamedParameter((int)$bad['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
    'journal_id' => $ins->createNamedParameter(2000000000, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
    'module_id' => $ins->createNamedParameter('librefinance_invoicing'),
    'reference' => $ins->createNamedParameter('invoice:1'),
    'claimed_by' => $ins->createNamedParameter($a),
    'claimed_at' => $ins->createNamedParameter(time(), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
])->executeStatement();
$int = \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT;
$seed = static function (string $table, array $row) use ($auditDb, $int): int {
    $q = $auditDb->getQueryBuilder();
    $values = [];
    foreach ($row as $column => $value) {
        $values[$column] = $q->createNamedParameter($value, is_int($value) ? $int : \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR);
    }
    $q->insert($table)->values($values)->executeStatement();
    return (int)$auditDb->lastInsertId('*PREFIX*' . $table);
};
$obligation = static fn(string $ref, int $paid): array => ['space_id' => (int)$bad['id'], 'kind' => 'payable',
    'description' => 'Synthetic', 'reference' => $ref . $tag, 'currency' => 'BRL', 'amount_minor' => 1000,
    'paid_minor' => $paid, 'issued_on' => '2026-01-01', 'due_on' => '2026-02-01', 'status' => 'open',
    'version' => 0, 'created_by' => $a, 'created_at' => time()];
$settlement = static fn(int $obligationId, string $key): array => ['space_id' => (int)$bad['id'],
    'obligation_id' => $obligationId, 'operation_key' => $key . $tag, 'request_hash' => str_repeat('a', 64),
    'amount_minor' => 200, 'paid_on' => '2026-01-02', 'created_by' => $a, 'created_at' => time()];
$wrongPaid = $seed('lfob_obligations', $obligation('bad', 100));
$seed('lfob_settlements', $settlement($wrongPaid, 'bad'));
$rightPaid = $seed('lfob_obligations', $obligation('ok', 200));
$seed('lfob_settlements', $settlement($rightPaid, 'ok'));
$lineId = $seed('lfb_transactions', ['space_id' => (int)$bad['id'], 'bank_account_id' => 1,
    'external_id' => 'ext' . $tag, 'booking_date' => '2026-01-03', 'amount_minor' => 500,
    'description' => 'Synthetic', 'status' => 'matched', 'matched_journal_id' => 2000000001,
    'created_by' => $a, 'created_at' => time()]);
$hasFinding = static fn(array $v, string $code, string $type, int $id): bool => count(array_filter($v['findings'],
    static fn(array $f): bool => $f['code'] === $code && $f['entity'] === ['type' => $type, 'id' => $id])) === 1;
$badBefore = $stateDigest((int)$bad['id']);
$t->checkModule('seeded settlement and bank defects appear; the valid settlement control does not', $a, $app, 'GET',
    '/spaces/' . $bad['id'] . '/audit-inconsistencies', null, 200,
    static fn(array $v): bool => $hasFinding($v, 'obligation_paid_settlement_mismatch', 'obligation', $wrongPaid)
        && !$hasFinding($v, 'obligation_paid_settlement_mismatch', 'obligation', $rightPaid)
        && $hasFinding($v, 'bank_line_journal_missing', 'bank_transaction', $lineId)
        && $stateDigest((int)$bad['id']) === $badBefore);
$orphan = static fn(array $v): bool => count(array_filter($v['findings'], static fn(array $f): bool =>
    $f['code'] === 'claim_journal_missing' && $f['severity'] === 'error'
    && $f['entity'] === ['type' => 'journal', 'id' => 2000000000]
    && ($f['drilldown']['available'] ?? true) === false)) === 1;
$t->checkModule('a seeded orphan claim is reported as an error without a drill-down', $a, $app, 'GET',
    '/spaces/' . $bad['id'] . '/audit-inconsistencies', null, 200,
    static fn(array $v): bool => $orphan($v) && $stateDigest((int)$bad['id']) === $badBefore);
$t->checkModule('the clean control space reports no orphan claim', $a, $app, 'GET', $path, null, 200,
    static fn(array $v): bool => !$orphan($v));
$t->finish();
