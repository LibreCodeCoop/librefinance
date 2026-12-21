<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Module bill write API (synthetic only): FinanceApi::createModuleBills creates the bills of one module
// request (net production per member with recorded INSS/IRPF withholdings and signed adjustments, a
// reserve bill and tax bills to a government contact) as normal open native bills with their payables,
// all or nothing; an exact retry replays, another payload under the key is idempotency_conflict; live
// rules (active contact, active leaf expense category, unique number, book currency, closed period) are
// enforced; voidModuleBills cancels only the module's own unpaid bills of one key. Manager-only.

if (PHP_SAPI !== 'cli' || !is_string(getenv('LF_TEST_USER_PASS')) || getenv('LF_TEST_USER_PASS') === '') {
    fwrite(STDERR, "BLOCKED: requires the disposable integration lab\n");
    exit(2);
}
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$inv = 'librefinance_invoicing';
$module = 'librefinance_import';
$tag = bin2hex(random_bytes(5));
$qInt = IQueryBuilder::PARAM_INT;
$db = Server::get(IDBConnection::class);
$session = Server::get(IUserSession::class);
$users = Server::get(IUserManager::class);
$api = Server::get(FinanceApi::class);

$space = (int)$t->check('create module bill workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic module bills ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = '/spaces/' . $space;
$chart = [];
foreach ($t->check('read chart', $a, 'GET', $base . '/accounts', null, 200)['accounts'] as $acc) {
    $chart[(string)$acc['code']] = (int)$acc['id'];
}
$t->check('enable the calling module in the space', $a, 'PUT', $base . '/modules/' . $module, ['enabled' => true], 200);

$costRoot = (int)$t->check('expense parent category', $a, 'POST', $base . '/categories',
    ['code' => 'MB_ROOT_' . $tag, 'name' => 'Synthetic production costs', 'kind' => 'expense',
        'accountId' => $chart['5000']], 201)['id'];
$pdcCat = (int)$t->check('production leaf category', $a, 'POST', $base . '/categories',
    ['code' => 'MB_PDC_' . $tag, 'name' => 'Synthetic member production', 'kind' => 'expense', 'parentId' => $costRoot], 201)['id'];
$frraCat = (int)$t->check('reserve leaf category', $a, 'POST', $base . '/categories',
    ['code' => 'MB_FRRA_' . $tag, 'name' => 'Synthetic reserve', 'kind' => 'expense', 'parentId' => $costRoot], 201)['id'];
$taxCat = (int)$t->check('withheld tax leaf category', $a, 'POST', $base . '/categories',
    ['code' => 'MB_TAX_' . $tag, 'name' => 'Synthetic withheld taxes', 'kind' => 'expense', 'parentId' => $costRoot], 201)['id'];
$oldCat = (int)$t->check('archived leaf category', $a, 'POST', $base . '/categories',
    ['code' => 'MB_OLD_' . $tag, 'name' => 'Synthetic archived', 'kind' => 'expense', 'parentId' => $costRoot], 201)['id'];
$incomeCat = (int)$t->check('income leaf category', $a, 'POST', $base . '/categories',
    ['code' => 'MB_IN_' . $tag, 'name' => 'Synthetic income', 'kind' => 'income', 'accountId' => $chart['4000']], 201)['id'];
$q = $db->getQueryBuilder();
$q->update('lf_categories')->set('active', $q->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))
    ->where($q->expr()->eq('id', $q->createNamedParameter($oldCat, $qInt)))->executeStatement();

$member1 = (int)$t->check('member one', $a, 'POST', $base . '/contacts', ['name' => 'Synthetic member one', 'kind' => 'vendor'], 201)['id'];
$member2 = (int)$t->check('member two', $a, 'POST', $base . '/contacts', ['name' => 'Synthetic member two', 'kind' => 'vendor'], 201)['id'];
$gov = (int)$t->check('government contact', $a, 'POST', $base . '/contacts', ['name' => 'Synthetic tax authority', 'kind' => 'vendor'], 201)['id'];
$gone = (int)$t->check('archived contact', $a, 'POST', $base . '/contacts', ['name' => 'Synthetic former member', 'kind' => 'vendor'], 201)['id'];
$q = $db->getQueryBuilder();
$q->update('lf_contacts')->set('active', $q->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))
    ->where($q->expr()->eq('id', $q->createNamedParameter($gone, $qInt)))->executeStatement();

$as = static function (string $uid, callable $fn) use ($session, $users): mixed {
    $previous = $session->getUser();
    $session->setUser($users->get($uid));
    try {
        return $fn();
    } finally {
        $session->setUser($previous);
    }
};
$code = static function (string $uid, callable $fn) use ($as): string {
    try {
        $as($uid, $fn);
        return 'ok';
    } catch (\DomainException $e) {
        return $e->getMessage();
    }
};
$count = static function (string $table) use ($db, $space): int {
    $r = $db->executeQuery('SELECT COUNT(*) FROM `*PREFIX*' . $table . '` WHERE `space_id` = ?', [$space]);
    try { return (int)$r->fetchOne(); } finally { $r->closeCursor(); }
};
$state = static fn(): array => [$count('lfi_invoices'), $count('lfi_invoice_lines'), $count('lfob_obligations'),
    $count('lfi_module_docs'), $count('lfi_audit'), $count('lf_journals')];

$run = 'R' . $tag;
$pdc = static fn(int $member, string $suffix, array $lines, ?int $category = null): array => [
    'contactId' => $member, 'number' => 'PDC_2026-03_' . $suffix . '_' . $tag, 'issueOn' => '2026-04-01',
    'dueOn' => '2026-04-10', 'categoryId' => $category ?? $pdcCat, 'country' => 'BR', 'currency' => 'BRL',
    'reference' => 'run:' . $run, 'notes' => "Produção realizada no mês: 2026-03\nCompetência: 2026-04",
    'lines' => $lines];
$bills = [
    $pdc($member1, 'M1', [
        ['description' => 'Bruto produção', 'amountMinor' => 100000, 'withholdings' => [
            ['code' => 'INSS', 'label' => 'INSS retido', 'amountMinor' => 11000, 'rateBps' => 1100],
            ['code' => 'IRPF', 'label' => 'IRPF retido', 'amountMinor' => 5000]]],
        ['description' => 'Ajuda de custo', 'amountMinor' => 2000],
        ['description' => 'Adiantamento', 'amountMinor' => -3000]]),
    $pdc($member2, 'M2', [['description' => 'Bruto produção', 'amountMinor' => 50000]]),
    ['contactId' => $member1, 'number' => 'FRRA_2026-03_M1_' . $tag, 'issueOn' => '2026-04-01', 'dueOn' => '2026-12-20',
        'categoryId' => $frraCat, 'country' => 'BR', 'reference' => 'run:' . $run,
        'lines' => [['description' => 'FRRA 2026-03', 'amountMinor' => 8333]]],
    ['contactId' => $gov, 'number' => 'INSS_2026-03_' . $tag, 'issueOn' => '2026-04-01', 'dueOn' => '2026-04-20',
        'categoryId' => $taxCat, 'country' => 'BR', 'reference' => 'run:' . $run,
        'lines' => [['description' => 'INSS retido 2026-03', 'amountMinor' => 11000]]],
    ['contactId' => $gov, 'number' => 'IRPF_2026-03_' . $tag, 'issueOn' => '2026-04-01', 'dueOn' => '2026-04-20',
        'categoryId' => $taxCat, 'country' => 'BR', 'reference' => 'run:' . $run,
        'lines' => [['description' => 'IRPF retido 2026-03', 'amountMinor' => 5000]]],
];
$key = 'prod:' . $run . ':v1';
$before = $state();
$created = $as($a, fn() => $api->createModuleBills($space, $module, $key, $bills));
$ids = array_column($created['bills'], 'id');
$byNumber = array_column($created['bills'], null, 'number');
$m1 = $byNumber['PDC_2026-03_M1_' . strtoupper($tag)] ?? null;
$t->record('one call creates every bill of the run as an open payable', $created['replayed'] === false
    && $created['currency'] === 'BRL' && count($ids) === 5 && count(array_unique($ids)) === 5
    && array_unique(array_column($created['bills'], 'status')) === ['issued']
    && count(array_filter(array_column($created['bills'], 'obligationId'))) === 5
    && array_sum(array_column($created['bills'], 'paidMinor')) === 0, 'created',
    ['bills' => $created['bills']]);
$t->record('the member bill nets recorded withholdings and adjustments exactly', $m1 !== null
    && $m1['subtotalMinor'] === 99000 && $m1['withheldMinor'] === 16000 && $m1['totalMinor'] === 83000
    && $m1['categoryId'] === $pdcCat && $m1['contactId'] === $member1 && $m1['reference'] === 'run:' . $run, 'net', $m1 ?? []);
$after = $state();
$t->record('five documents, seven lines, five payables, five mappings and no journal', $after[0] - $before[0] === 5
    && $after[1] - $before[1] === 7 && $after[2] - $before[2] === 5 && $after[3] - $before[3] === 5
    && $after[5] === $before[5], 'counts', ['before' => $before, 'after' => $after]);

$docs = $as($a, fn() => $api->documents($space, $module, $ids));
$doc = array_column($docs['documents'], null, 'id');
$t->record('documents() returns the notes the module wrote on its bill',
    ($doc[$m1['id']]['notes'] ?? null) === "Produção realizada no mês: 2026-03\nCompetência: 2026-04", 'notes');
$t->record('documents() marks each bill with its module and reference', count($doc) === 5
    && ($doc[$m1['id']]['createdByModule'] ?? null) === ['moduleId' => $module, 'reference' => 'run:' . $run]
    && $doc[$m1['id']]['kind'] === 'bill' && $doc[$m1['id']]['status'] === 'issued'
    && $doc[$m1['id']]['withheldMinor'] === 16000 && count($doc[$m1['id']]['lines']) === 3
    && $doc[$m1['id']]['lines'][0]['withheldMinor'] === 16000 && $doc[$m1['id']]['lines'][2]['totalMinor'] === -3000
    && $doc[$m1['id']]['historical'] === false, 'marker', $doc[$m1['id']] ?? []);
$m1Lines = $doc[$m1['id']]['lines'] ?? [];
$recordedComponents = $m1Lines[0]['taxComponents'] ?? null;
$t->record('documents() exposes recorded withholdings as evidence components without a core rule',
    is_array($recordedComponents) && count($recordedComponents) === 2
    && array_column($recordedComponents, 'sourceTaxId') === ['INSS', 'IRPF']
    && array_column($recordedComponents, 'withheldMinor') === [11000, 5000]
    && array_column($recordedComponents, 'taxMinor') === [0, 0]
    && array_column($recordedComponents, 'recorded') === [true, true]
    && array_column($recordedComponents, 'taxRuleId') === [null, null]
    && $recordedComponents[0]['kind'] === 'withholding' && $recordedComponents[0]['rateBps'] === 1100
    && $recordedComponents[0]['baseMinor'] === 100000 && $m1Lines[0]['taxRuleId'] === null
    && ($m1Lines[1]['taxComponents'] ?? null) === [] && ($m1Lines[2]['taxComponents'] ?? null) === [],
    'recorded components', ['lines' => $m1Lines]);
$native = $t->checkModule('a module bill is a normal native bill in the core API', $a, $inv, 'GET',
    $base . '/invoices/' . $m1['id'], null, 200, static fn(array $r): bool => ($r['invoice']['status'] ?? null) === 'issued'
        && (int)$r['invoice']['category_id'] === $pdcCat && (int)$r['invoice']['total_minor'] === 83000
        && ($r['obligationId'] ?? null) === $m1['obligationId']);
$audit = $db->executeQuery('SELECT `action`, `reason` FROM `*PREFIX*lfi_audit` WHERE `space_id` = ? AND `invoice_id` = ? ORDER BY `id`',
    [$space, $m1['id']])->fetchAllAssociative();
$t->record('the audit trail names the module and the run', in_array(['action' => 'invoice.module_bill_created',
    'reason' => $module . ' run:' . $run], $audit, true) && in_array('invoice.issued', array_column($audit, 'action'), true),
    'audit', ['audit' => $audit]);

// Exact replay and conflicting payload.
$replay = $as($a, fn() => $api->createModuleBills($space, $module, $key, $bills));
$t->record('an exact retry returns the same documents and writes nothing', $replay['replayed'] === true
    && array_column($replay['bills'], 'id') === $ids && $state() === $after, 'replay');
$changed = $bills;
$changed[1]['lines'][0]['amountMinor'] = 50001;
$t->record('another payload under the same key is idempotency_conflict', $code($a, fn() => $api->createModuleBills(
    $space, $module, $key, $changed)) === 'idempotency_conflict' && $state() === $after, 'conflict');
$t->record('the key is namespaced by module: another module may not replay it', $code($a, fn() => $api->createModuleBills(
    $space, 'librefinance_reports', $key, $bills)) === 'invoice_number_conflict' && $state() === $after, 'module namespace');

// All or nothing: a later bill that breaks a live rule leaves no trace of the earlier ones.
$fresh = static fn(string $suffix, array $override = []): array => array_replace($pdc($member2, $suffix,
    [['description' => 'Bruto produção', 'amountMinor' => 1000]]), $override);
$refusals = [
    'a parent category' => [['categoryId' => $costRoot], 'category_not_leaf'],
    'an inactive category' => [['categoryId' => $oldCat], 'category_not_found'],
    'an income category' => [['categoryId' => $incomeCat], 'category_kind_mismatch'],
    'an archived contact' => [['contactId' => $gone], 'contact_not_found'],
    'an unknown contact' => [['contactId' => 999999999], 'contact_not_found'],
    'a number already used' => [['number' => 'PDC_2026-03_M1_' . $tag], 'invoice_number_conflict'],
    'another currency' => [['currency' => 'USD'], 'bill_currency_mismatch'],
];
$n = 0;
foreach ($refusals as $label => [$override, $expected]) {
    $n++;
    $got = $code($a, fn() => $api->createModuleBills($space, $module, 'prod:' . $run . ':bad' . $n,
        [$fresh('OK' . $n), $fresh('BAD' . $n, $override)]));
    $t->record('a run with ' . $label . ' is refused whole', $got === $expected && $state() === $after, $got);
}
$t->record('an invalid key is refused', $code($a, fn() => $api->createModuleBills($space, $module, 'short', $bills))
    === 'invalid_idempotency_key', 'key');
$t->record('the refused runs left their numbers free', $code($a, fn() => $api->createModuleBills($space, $module,
    'prod:' . $run . ':ok1', [$fresh('OK1')])) === 'ok', 'numbers free');
$afterOk = $state();

// Closed period: a new run dated in it is refused, an exact replay of an earlier run is not.
$now = time();
$y = $db->getQueryBuilder();
$y->insert('lf_fiscal_years')->values(['space_id' => $y->createNamedParameter($space, $qInt),
    'public_key' => $y->createNamedParameter('mb-year-' . $tag), 'label' => $y->createNamedParameter('Synthetic 2026'),
    'starts_on' => $y->createNamedParameter('2026-01-01'), 'ends_on' => $y->createNamedParameter('2026-12-31'),
    'created_by' => $y->createNamedParameter($a), 'created_at' => $y->createNamedParameter($now, $qInt),
    'updated_by' => $y->createNamedParameter($a), 'updated_at' => $y->createNamedParameter($now, $qInt)])->executeStatement();
$yearId = (int)$db->lastInsertId('*PREFIX*lf_fiscal_years');
$p = $db->getQueryBuilder();
$p->insert('lf_fiscal_periods')->values(['space_id' => $p->createNamedParameter($space, $qInt),
    'year_id' => $p->createNamedParameter($yearId, $qInt), 'public_key' => $p->createNamedParameter('mb-apr-' . $tag),
    'label' => $p->createNamedParameter('Synthetic April'), 'starts_on' => $p->createNamedParameter('2026-04-01'),
    'ends_on' => $p->createNamedParameter('2026-04-30'), 'status' => $p->createNamedParameter('closed'),
    'created_by' => $p->createNamedParameter($a), 'created_at' => $p->createNamedParameter($now, $qInt),
    'updated_by' => $p->createNamedParameter($a), 'updated_at' => $p->createNamedParameter($now, $qInt)])->executeStatement();
$periodId = (int)$db->lastInsertId('*PREFIX*lf_fiscal_periods');
$t->record('a new run dated in a closed period is fiscal_period_closed', $code($a, fn() => $api->createModuleBills(
    $space, $module, 'prod:' . $run . ':closed', [$fresh('CLOSED')])) === 'fiscal_period_closed' && $state() === $afterOk,
    'closed period');
$t->record('an exact replay is decided before the closed period', ($as($a, fn() => $api->createModuleBills($space, $module,
    $key, $bills))['replayed'] ?? false) === true, 'replay before period');
$t->record('a run dated after the closed period is accepted', $code($a, fn() => $api->createModuleBills($space, $module,
    'prod:' . $run . ':may', [$fresh('MAY', ['issueOn' => '2026-05-02', 'dueOn' => '2026-05-10'])])) === 'ok', 'open period');
$d = $db->getQueryBuilder();
$d->delete('lf_fiscal_periods')->where($d->expr()->eq('id', $d->createNamedParameter($periodId, $qInt)))->executeStatement();
$d = $db->getQueryBuilder();
$d->delete('lf_fiscal_years')->where($d->expr()->eq('id', $d->createNamedParameter($yearId, $qInt)))->executeStatement();

// Authorization: manager-only writes through an enabled module.
$t->record('a non-member is refused', $code($b, fn() => $api->createModuleBills($space, $module, 'prod:' . $run . ':b0',
    [$fresh('B0')])) !== 'ok', 'non-member');
$t->check('grant B operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->record('an operator is refused', $code($b, fn() => $api->createModuleBills($space, $module, 'prod:' . $run . ':b1',
    [$fresh('B1')])) === 'permission_denied' && $code($b, fn() => $api->voidModuleBills($space, $module, $key,
    'Synthetic')) === 'permission_denied', 'operator');
$t->check('revoke B', $a, 'DELETE', $base . '/members/' . $b, null, 200);
$t->check('grant B manager', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'manager'], 200);
$t->record('a manager may create bills', $code($b, fn() => $api->createModuleBills($space, $module, 'prod:' . $run . ':b2',
    [$fresh('B2')])) === 'ok', 'manager');
$t->check('revoke B again', $a, 'DELETE', $base . '/members/' . $b, null, 200);
$t->record('an unknown module is refused', $code($a, fn() => $api->createModuleBills($space, 'librefinance_unknown_' . $tag,
    'prod:' . $run . ':u', [$fresh('U')])) === 'module_not_found', 'module_not_found');
$t->check('disable the calling module', $a, 'PUT', $base . '/modules/' . $module, ['enabled' => false], 200);
$t->record('a disabled module is refused', $code($a, fn() => $api->createModuleBills($space, $module, 'prod:' . $run . ':off',
    [$fresh('OFF')])) === 'module_disabled', 'module_disabled');
$t->check('re-enable the calling module', $a, 'PUT', $base . '/modules/' . $module, ['enabled' => true], 200);

// Void: only unpaid bills of the module's own key, all or nothing.
$second = $as($a, fn() => $api->createModuleBills($space, $module, 'prod:' . $run . ':v2',
    [$fresh('V2A'), $fresh('V2B')]));
$paidId = (int)$second['bills'][1]['id'];
$journal = (int)$t->check('post a partial bill payment', $a, 'POST', $base . '/journals', ['debitId' => $chart['5000'],
    'creditId' => $chart['1000'], 'amountMinor' => 400, 'date' => '2026-04-15', 'memo' => 'Synthetic partial payment',
    'externalKey' => 'mb:pay:' . $tag], 201)['id'];
$t->checkModule('allocate the partial payment', $a, $inv, 'POST', $base . '/invoices/' . $paidId . '/allocations',
    ['journalId' => $journal, 'bankAccountId' => $chart['1000'], 'amountMinor' => 400], 201);
$beforeVoid = $state();
$refused = $code($a, fn() => $api->voidModuleBills($space, $module, 'prod:' . $run . ':v2', 'Synthetic superseded run'));
$still = array_column($as($a, fn() => $api->documents($space, $module, array_column($second['bills'], 'id')))['documents'],
    'status');
$t->record('a run with a paid bill cannot be voided and nothing changes', $refused === 'invoice_not_cancellable'
    && $still === ['issued', 'partially_paid'] && $state() === $beforeVoid, $refused, ['statuses' => $still]);
$t->record('another module cannot void this key', $code($a, fn() => $api->voidModuleBills($space, 'librefinance_reports', $key,
    'Synthetic')) === 'module_bills_not_found', 'foreign module');
$t->record('an unused key is module_bills_not_found', $code($a, fn() => $api->voidModuleBills($space, $module,
    'prod:' . $run . ':never', 'Synthetic')) === 'module_bills_not_found', 'unknown key');
$voided = $as($a, fn() => $api->voidModuleBills($space, $module, $key, 'Synthetic superseded run'));
$obligations = $db->executeQuery('SELECT o.`status` FROM `*PREFIX*lfob_obligations` o JOIN `*PREFIX*lf_invoice_obligation_links` l'
    . ' ON l.`obligation_id` = o.`id` WHERE l.`space_id` = ? AND l.`invoice_id` IN (' . implode(',', $ids) . ')', [$space])
    ->fetchFirstColumn();
$t->record('voiding a superseded run cancels each bill and its payable', array_column($voided['bills'], 'id') === $ids
    && array_unique(array_column($voided['bills'], 'status')) === ['cancelled'] && count($obligations) === 5
    && array_unique($obligations) === ['cancelled'], 'void', ['obligations' => $obligations]);
$voidAudit = static fn(): array => $db->executeQuery('SELECT `invoice_id`, `reason` FROM `*PREFIX*lfi_audit` WHERE `space_id` = ?'
    . ' AND `action` = ? ORDER BY `invoice_id`', [$space, 'invoice.module_bill_voided'])->fetchAllAssociative();
$voidRows = $voidAudit();
$t->record('each voided bill has an audit row naming the module and the key', array_map('intval',
    array_column($voidRows, 'invoice_id')) === $ids && array_unique(array_column($voidRows, 'reason')) === [$module . ' ' . $key],
    'void audit', ['audit' => $voidRows]);
$afterVoid = $state();
$again = $as($a, fn() => $api->voidModuleBills($space, $module, $key, 'Synthetic superseded run'));
$t->record('voiding again is a no-op', array_column($again['bills'], 'status') === array_column($voided['bills'], 'status')
    && $state() === $afterVoid && $voidAudit() === $voidRows, 'void retry');
$t->record('a replay after the void reports the cancelled bills, never recreates them', ($r = $as($a,
    fn() => $api->createModuleBills($space, $module, $key, $bills)))['replayed'] === true
    && array_unique(array_column($r['bills'], 'status')) === ['cancelled'] && $state() === $afterVoid, 'replay after void');
$t->record('a superseding run under a new key may reuse no number of the cancelled run', $code($a,
    fn() => $api->createModuleBills($space, $module, 'prod:' . $run . ':v3', [$bills[1]])) === 'invoice_number_conflict',
    'numbers stay reserved');


// Inside a caller's open transaction a failure is surfaced as is (never re-read or replayed) and the
// caller's transaction stays the caller's to roll back.
$db->beginTransaction();
$nestedCode = $code($a, fn() => $api->createModuleBills($space, $module, 'prod:' . $run . ':nested',
    [$fresh('NESTED', ['categoryId' => $costRoot])]));
$stillOpen = $db->inTransaction();
$db->rollBack();
$t->record('a failure inside a caller transaction is surfaced and leaves it open', $nestedCode === 'category_not_leaf'
    && $stillOpen && $state() === $afterVoid, $nestedCode);

$t->finish();
