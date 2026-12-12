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
$empty = $t->checkModule('audit lists every check and marks unsupported evidence explicitly', $a, $app, 'GET', $path, null, 200, $shape);
// Read-only proof: a digest of every financial and audit table of the space (lf_ledger_budget is
// the read-budget bookkeeping and is intentionally excluded) must not move across audit reads.
$auditDb = \OC::$server->get(\OCP\IDBConnection::class);
$stateTables = ['lf_audit', 'lf_journals', 'lf_postings', 'lf_journal_claims', 'lf_categories', 'lf_accounts',
    'lf_fiscal_periods', 'lfi_invoices', 'lfi_invoice_lines', 'lfi_allocations', 'lfob_obligations',
    'lfob_settlements', 'lfb_transactions'];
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
$t->checkModule('repeated audit reads are identical and write nothing', $a, $app, 'GET', $path, null, 200,
    static fn(array $v): bool => $v === $empty);
$t->checkModule('a snapshot read is identical too', $a, $app, 'GET', $path . '?snapshot=' . $empty['fingerprint'], null, 200,
    static fn(array $v): bool => $v === $empty);
$t->check('audit reads left every financial and audit table untouched', $a, 'GET', $base . '/accounts', null, 200,
    static fn(array $v): bool => $stateDigest((int)$space['id']) === $stateBefore);
$t->checkModule('the current fingerprint is accepted as a snapshot', $a, $app, 'GET',
    $path . '?snapshot=' . $empty['fingerprint'], null, 200,
    static fn(array $v): bool => $v['fingerprint'] === $empty['fingerprint']);
$t->checkModule('a malformed snapshot is rejected', $a, $app, 'GET', $path . '?snapshot=not-a-digest', null, 422);

$t->check('post synthetic journal', $a, 'POST', $base . '/journals',
    ['debitId' => $cash, 'creditId' => $income, 'amountMinor' => 1250, 'date' => '2026-01-01',
     'memo' => 'Synthetic audit', 'externalKey' => 'audit:' . $tag], 201);
$t->checkModule('a snapshot of the previous ledger is stale after a posting (409)', $a, $app, 'GET',
    $path . '?snapshot=' . $empty['fingerprint'], null, 409);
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
$t->finish();
