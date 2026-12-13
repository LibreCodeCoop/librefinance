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
// Two distinct empty BRL workspaces: the snapshot binds to the workspace, not only to the ledger state.
$t->checkModule('a second empty BRL workspace has its own fingerprint', $a, $app, 'GET',
    $capBase . '/audit-inconsistencies', null, 200,
    static fn(array $v): bool => $v['ledger']['postedPostings'] === '0' && $v['fingerprint'] !== $empty['fingerprint']);
$t->checkModule('an empty snapshot of another empty workspace is stale (409)', $a, $app, 'GET',
    $capBase . '/audit-inconsistencies?snapshot=' . $empty['fingerprint'], null, 409);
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
// Fiscal: overlapping closed periods must report a late journal exactly once; controls cover a single
// period and a journal created before the lock. An orphan posting must not count as a posted posting.
$fis = $t->check('create workspace for fiscal audit cases', $a, 'POST', '/spaces',
    ['name' => 'Synthetic fiscal audit ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$fid = (int)$fis['id'];
$period = static fn(string $key, string $from, string $to): array => ['space_id' => $fid, 'year_id' => 1,
    'public_key' => $key . $tag, 'label' => $key, 'starts_on' => $from, 'ends_on' => $to, 'revision' => 1,
    'created_by' => $a, 'created_at' => 1, 'updated_by' => $a, 'updated_at' => 1, 'status' => 'closed',
    'closed_at' => 1000, 'closed_by' => $a, 'close_reason' => 'synthetic', 'close_revision' => 1, 'cutoff' => $to];
$seed('lf_fiscal_periods', $period('p1', '2024-01-01', '2024-06-30'));
$seed('lf_fiscal_periods', $period('p2', '2024-06-01', '2024-12-31'));
$journal = static fn(string $key, string $on, int $created): array => ['space_id' => $fid, 'effective_on' => $on,
    'memo' => 'Synthetic', 'external_key' => $key . $tag, 'request_hash' => str_repeat('b', 64),
    'status' => 'posted', 'created_by' => $a, 'created_at' => $created];
$overlap = $seed('lf_journals', $journal('overlap', '2024-06-15', 2000));
$early = $seed('lf_journals', $journal('early', '2024-06-16', 500));
$single = $seed('lf_journals', $journal('single', '2024-02-10', 2000));
// Non-posted control: the detail endpoint only serves posted journals, so a late draft is never reported.
$draft = $seed('lf_journals', ['status' => 'draft'] + $journal('draft', '2024-02-11', 2000));
$post = static fn(int $journalId, int $account, int $amount): array => ['space_id' => $fid,
    'journal_id' => $journalId, 'account_id' => $account, 'amount_minor' => $amount, 'currency' => 'BRL'];
foreach ([$overlap, $early, $single] as $journalId) {
    $seed('lf_postings', $post($journalId, $cash, 100));
    $seed('lf_postings', $post($journalId, $income, -100));
}
$orphanPosting = $seed('lf_postings', $post(2000000002, $cash, 7));
$fiscalCount = static fn(array $v, int $id): int => count(array_filter($v['findings'],
    static fn(array $f): bool => $f['code'] === 'journal_posted_into_closed_period'
        && $f['entity'] === ['type' => 'journal', 'id' => $id]));
$fiscalBefore = $stateDigest($fid);
$t->checkModule('late journals are reported once; locked-before journals are not; orphan postings are not counted', $a, $app,
    'GET', '/spaces/' . $fid . '/audit-inconsistencies', null, 200,
    static fn(array $v): bool => $fiscalCount($v, $overlap) === 1 && $fiscalCount($v, $single) === 1
        && $fiscalCount($v, $early) === 0 && $fiscalCount($v, $draft) === 0
        && $v['ledger']['postedPostings'] === '6' && (int)$v['ledger']['maxPostingId'] < $orphanPosting
        && count(array_filter($v['findings'], static fn(array $f): bool => $f['code'] === 'posting_journal_missing'
            && $f['entity'] === ['type' => 'journal', 'id' => 2000000002])) === 1
        && $stateDigest($fid) === $fiscalBefore);
// Currency: a zero-sum journal mixing BRL and JPY postings is reported; a same-currency balanced control is not.
$cur = $t->check('create workspace for currency audit cases', $a, 'POST', '/spaces',
    ['name' => 'Synthetic currency audit ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$cid = (int)$cur['id'];
$curChart = $t->check('read currency chart', $a, 'GET', '/spaces/' . $cid . '/accounts', null, 200);
$curAccounts = array_column($curChart['accounts'], 'id', 'code');
$curJournal = static fn(string $key): array => ['space_id' => $cid, 'effective_on' => '2026-03-01',
    'memo' => 'Synthetic', 'external_key' => $key . $tag, 'request_hash' => str_repeat('c', 64),
    'status' => 'posted', 'created_by' => $a, 'created_at' => 100];
$mixed = $seed('lf_journals', $curJournal('mixed'));
$sameCur = $seed('lf_journals', $curJournal('same'));
$curPost = static fn(int $journalId, int $account, int $amount, string $currency): array => ['space_id' => $cid,
    'journal_id' => $journalId, 'account_id' => $account, 'amount_minor' => $amount, 'currency' => $currency];
$seed('lf_postings', $curPost($mixed, (int)$curAccounts['1000'], 100, 'BRL'));
$seed('lf_postings', $curPost($mixed, (int)$curAccounts['4000'], -100, 'JPY'));
$seed('lf_postings', $curPost($sameCur, (int)$curAccounts['1000'], 100, 'BRL'));
$seed('lf_postings', $curPost($sameCur, (int)$curAccounts['4000'], -100, 'BRL'));
// Missing category: a posted journal is reported with a working drill-down; a non-posted one is not
// reported at all, because the ledger detail endpoint would refuse to open it.
$catPosted = $seed('lf_journals', ['category_id' => 987654] + $curJournal('catposted'));
$catDraft = $seed('lf_journals', ['category_id' => 987654, 'status' => 'draft'] + $curJournal('catdraft'));
$curCount = static fn(array $v, string $code, int $id): int => count(array_filter($v['findings'],
    static fn(array $f): bool => $f['code'] === $code && $f['entity'] === ['type' => 'journal', 'id' => $id]));
$t->checkModule('a missing journal category is reported only for posted journals', $a, $app, 'GET',
    '/spaces/' . $cid . '/audit-inconsistencies', null, 200,
    static fn(array $v): bool => $curCount($v, 'journal_category_missing', $catPosted) === 1
        && $curCount($v, 'journal_category_missing', $catDraft) === 0
        && count(array_filter($v['findings'], static fn(array $f): bool => $f['entity'] === ['type' => 'journal', 'id' => $catPosted]
            && ($f['drilldown']['available'] ?? true) === false)) === 0);
$t->checkModule('a zero-sum mixed-currency journal is reported; the same-currency control is not', $a, $app, 'GET',
    '/spaces/' . $cid . '/audit-inconsistencies', null, 200,
    static fn(array $v): bool => $curCount($v, 'journal_currency_mismatch', $mixed) === 1
        && $curCount($v, 'journal_unbalanced', $mixed) === 0
        && $curCount($v, 'journal_currency_mismatch', $sameCur) === 0
        && $curCount($v, 'journal_unbalanced', $sameCur) === 0);

// Hidden claim owners: with invoicing disabled, invoicing claims must not change findings, check status
// or fingerprint. With invoicing readable, the same claims are visible evidence (control).
$hid = $t->check('create workspace for hidden claim owner cases', $a, 'POST', '/spaces',
    ['name' => 'Synthetic hidden claims ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$hidId = (int)$hid['id'];
$hidPath = '/spaces/' . $hidId . '/audit-inconsistencies';
$seedClaim = static fn(string $module, string $ref, int $journalId) => $seed('lf_journal_claims', ['space_id' => $hidId,
    'journal_id' => $journalId, 'module_id' => $module, 'reference' => $ref, 'claimed_by' => $a, 'claimed_at' => time()]);
$bankStatus = static fn(array $v): array => array_values(array_filter($v['checks'],
    static fn(array $c): bool => $c['check'] === 'bank_lines'))[0];
$visibleBefore = $t->checkModule('baseline audit before hidden claims', $a, $app, 'GET', $hidPath, null, 200);
$visibleClaim = $seedClaim('librefinance_invoicing', 'invoice:1', 2000000100);
$t->checkModule('control: with invoicing readable an invoicing claim is visible evidence', $a, $app, 'GET', $hidPath, null, 200,
    static fn(array $v): bool => $v['fingerprint'] !== $visibleBefore['fingerprint']);
$q = $auditDb->getQueryBuilder();
$q->delete('lf_journal_claims')->where($q->expr()->eq('id', $q->createNamedParameter($visibleClaim, $int)))->executeStatement();
$t->check('disable invoicing for the hidden-claims workspace', $a, 'PUT', '/spaces/' . $hidId . '/modules/librefinance_invoicing',
    ['enabled' => false], 200);
// Positive control: a readable banking defect must still be evaluated while invoicing is hidden.
$hidLine = $seed('lfb_transactions', ['space_id' => $hidId, 'bank_account_id' => 1,
    'external_id' => 'hid' . $tag, 'booking_date' => '2026-01-03', 'amount_minor' => 500,
    'description' => 'Synthetic', 'status' => 'matched', 'matched_journal_id' => 2000000200,
    'created_by' => $a, 'created_at' => time()]);
$hiddenBase = $t->checkModule('baseline audit with invoicing hidden still evaluates the readable bank defect', $a, $app, 'GET',
    $hidPath, null, 200,
    static fn(array $v): bool => $hasFinding($v, 'bank_line_journal_missing', 'bank_transaction', $hidLine)
        && $bankStatus($v)['status'] === 'checked');
// More than the 5,000-row claim cap of hidden invoicing claims: only a SQL owner filter keeps them
// from consuming the shared cap (a build()-level redaction would still see the scan truncated).
$auditDb->beginTransaction();
for ($n = 1; $n <= 5001; $n++) {
    $seedClaim('librefinance_invoicing', 'invoice:' . $n, 2100000000 + $n);
}
$auditDb->commit();
$t->checkModule('5001 hidden invoicing claims change neither findings, bank_lines status nor fingerprint', $a, $app, 'GET', $hidPath, null, 200,
    static fn(array $v): bool => $v['fingerprint'] === $hiddenBase['fingerprint']
        && $v['findings'] === $hiddenBase['findings']
        && $bankStatus($v) === $bankStatus($hiddenBase)
        && $bankStatus($v)['status'] === 'checked'
        && $hasFinding($v, 'bank_line_journal_missing', 'bank_transaction', $hidLine));
// Line-sum overflow: one invoice whose line totals overflow int64 must not hide an independent header
// finding of another invoice; the line evidence becomes unverified. Control: without overflow the
// header-versus-lines comparison still reports a differing invoice.
$ovf = $t->check('create workspace for line-sum overflow cases', $a, 'POST', '/spaces',
    ['name' => 'Synthetic overflow audit ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$ovfId = (int)$ovf['id'];
$ctl = $t->check('create control workspace without overflow', $a, 'POST', '/spaces',
    ['name' => 'Synthetic no-overflow audit ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$ctlId = (int)$ctl['id'];
$inv = static fn(int $sid, string $number, int $total, int $paid): array => ['space_id' => $sid, 'number' => $number . $tag,
    'kind' => 'invoice', 'status' => 'issued', 'currency' => 'BRL', 'issue_on' => '2026-01-01', 'due_on' => '2026-02-01',
    'subtotal_minor' => $total, 'tax_minor' => 0, 'withheld_minor' => 0, 'total_minor' => $total, 'paid_minor' => $paid,
    'version' => 0, 'created_by' => $a, 'created_at' => time()];
$invLine = static fn(int $sid, int $invoiceId, int $no, int $amount): array => ['space_id' => $sid, 'invoice_id' => $invoiceId,
    'line_no' => $no, 'description' => 'Synthetic', 'quantity' => 1, 'unit_price_minor' => $amount, 'base_minor' => $amount,
    'tax_minor' => 0, 'withheld_minor' => 0, 'total_minor' => $amount];
$overflowing = $seed('lfi_invoices', $inv($ovfId, 'OVF', PHP_INT_MAX, 0));
$seed('lfi_invoice_lines', $invLine($ovfId, $overflowing, 1, PHP_INT_MAX));
$seed('lfi_invoice_lines', $invLine($ovfId, $overflowing, 2, 1));
$overSettled = $seed('lfi_invoices', $inv($ovfId, 'OVS', 1000, 2000));
$mismatchCtl = $seed('lfi_invoices', $inv($ctlId, 'MIS', 100, 0));
$seed('lfi_invoice_lines', $invLine($ctlId, $mismatchCtl, 1, 200));
$docCheck = static fn(array $v): array => array_values(array_filter($v['checks'],
    static fn(array $c): bool => $c['check'] === 'documents'))[0];
$invFinding = static fn(array $v, string $code, int $id): int => count(array_filter($v['findings'],
    static fn(array $f): bool => $f['code'] === $code && $f['entity'] === ['type' => 'invoice', 'id' => $id]));
// SQLite raises on an int64 SUM overflow (line evidence becomes unverified); PostgreSQL and MariaDB return
// the exact sum, so the exact header-versus-lines difference is reported instead. The header
// over-settlement finding must survive on every backend.
$sqliteBackend = $auditDb->getDatabaseProvider() === \OCP\IDBConnection::PLATFORM_SQLITE;
$t->checkModule('a line-sum overflow keeps the header over-settlement finding and never reads as clean', $a, $app,
    'GET', '/spaces/' . $ovfId . '/audit-inconsistencies', null, 200,
    static fn(array $v): bool => $invFinding($v, 'invoice_over_settled', $overSettled) === 1
        && ($sqliteBackend
            ? $invFinding($v, 'document_total_mismatch', $overflowing) === 0
                && $docCheck($v)['status'] === 'unverified' && $docCheck($v)['reason'] === 'money_overflow'
            : $invFinding($v, 'document_total_mismatch', $overflowing) === 1
                && $docCheck($v)['reason'] !== 'money_overflow'));
$t->checkModule('control: without overflow a header/lines difference is reported and lines are verified', $a, $app,
    'GET', '/spaces/' . $ctlId . '/audit-inconsistencies', null, 200,
    static fn(array $v): bool => $invFinding($v, 'document_total_mismatch', $mismatchCtl) === 1
        && $docCheck($v)['reason'] !== 'money_overflow');
$t->finish();
