<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Cash-basis ledger posting of a staged capture's history (synthetic only): every movement is one journal
// on its own date against its category's account and is matched to its statement row; every transfer pair
// is one journal bound to the pair; an inactive (archived) bank account receives its history without being
// reactivated; an uncategorized movement keeps its evidence and is reported; a re-apply only replays. Member
// capital positions (cota parte) post one attributed journal each.

if (PHP_SAPI !== 'cli' || !is_string(getenv('LF_TEST_USER_PASS')) || getenv('LF_TEST_USER_PASS') === '') {
    fwrite(STDERR, "BLOCKED: requires the disposable integration lab\n");
    exit(2);
}
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Import\Interchange\BundleValidator;
use OCA\LibreFinance\Import\Interchange\NeutralRecordLayout;
use OCA\LibreFinance\Service\HistoricalCashPostingService;
use OCA\LibreFinance\Service\LedgerService;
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
$space = (int)$t->check('create cash-basis workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic cash basis', 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = '/spaces/' . $space;
$revenue = (int)$t->check('create imported revenue account', $a, 'POST', $base . '/accounts',
    ['code' => 'AKA-RECEITAS', 'name' => 'Synthetic imported revenue', 'class' => 'revenue', 'isBank' => false], 201)['id'];
$expense = (int)$t->check('create imported expense account', $a, 'POST', $base . '/accounts',
    ['code' => 'AKA-DESPESAS', 'name' => 'Synthetic imported expense', 'class' => 'expense', 'isBank' => false], 201)['id'];
$transit = (int)$t->check('create transfers-in-transit account', $a, 'POST', $base . '/accounts',
    ['code' => 'AKA-TRANSITO', 'name' => 'Synthetic transfers in transit', 'class' => 'asset', 'isBank' => false], 201)['id'];
// Member capital (cota parte): subscribed capital, its unpaid contra account and the counter of the paid-in part.
$capSub = (int)$t->check('create subscribed capital account', $a, 'POST', $base . '/accounts',
    ['code' => 'CAP-SUB', 'name' => 'Synthetic subscribed capital', 'class' => 'equity', 'isBank' => false], 201)['id'];
$capUnpaid = (int)$t->check('create unpaid capital account', $a, 'POST', $base . '/accounts',
    ['code' => 'CAP-UNPAID', 'name' => 'Synthetic unpaid capital', 'class' => 'equity', 'isBank' => false], 201)['id'];
$capOpen = (int)$t->check('create paid-in counter account', $a, 'POST', $base . '/accounts',
    ['code' => 'CAP-OPEN', 'name' => 'Synthetic paid-in counter', 'class' => 'equity', 'isBank' => false], 201)['id'];
$session = Server::get(IUserSession::class);
$users = Server::get(IUserManager::class);
$previous = $session->getUser();
$session->setUser($users->get($a));
$stage = Server::get(StagedSnapshotService::class);
$bindings = Server::get(SourceInstanceBindingService::class);
$apply = Server::get(StagedImportService::class);
$db = Server::get(IDBConnection::class);
$cutoff = '2026-12-01T00:00:00Z';
$ws = 'synthetic-cash-basis:1';

$scalar = static function (string $sql, array $params = []) use ($db): mixed {
    $r = $db->executeQuery($sql, $params);
    try { return $r->fetchOne(); } finally { $r->closeCursor(); }
};
$balance = static fn(int $account): int => (int)$scalar('SELECT COALESCE(SUM(p.amount_minor), 0) FROM *PREFIX*lf_postings p'
    . ' JOIN *PREFIX*lf_journals j ON j.id = p.journal_id AND j.space_id = p.space_id'
    . ' WHERE p.space_id = ? AND p.account_id = ? AND j.status = ?', [$space, $account, 'posted']);
$journals = static fn(string $prefix): int => (int)$scalar('SELECT COUNT(*) FROM *PREFIX*lf_journals'
    . ' WHERE space_id = ? AND external_key LIKE ?', [$space, $prefix . '%']);
$target = static fn(string $kind, string $id): int => (int)$scalar('SELECT target_id FROM *PREFIX*lfm_records'
    . ' WHERE space_id = ? AND source_company_id = ? AND record_kind = ? AND source_record_id = ?',
    [$space, $ws, $kind, $id]);

$money = static fn(string $role, string $minor): array =>
    ['role' => $role, 'minor' => $minor, 'currency' => 'BRL', 'scale' => 2];
$ref = static fn(string $resource, string $rid, string $role): array =>
    ['workspaceId' => $ws, 'resource' => $resource, 'id' => $rid, 'role' => $role, 'type' => 'reference'];
$record = static function (string $resource, string $rid, array $fields, array $refs = [], array $m = []): array {
    $layout = NeutralRecordLayout::forResource($resource);
    return ['id' => $rid, 'version' => 'v1', 'kind' => $layout['kind'], 'state' => 'active',
        'createdAt' => null, 'updatedAt' => null, 'money' => $m, 'references' => $refs, 'artifacts' => [],
        'fields' => ['layout' => $layout['id']] + $fields];
};
$account = static fn(string $rid, string $code, bool $enabled, string $opening): array => $record('accounts', $rid,
    ['code' => $code, 'name' => 'Synthetic bank ' . $rid, 'account_kind' => 'bank', 'enabled' => $enabled,
        'balance_as_of' => '2026-12-01'], [], [$money('opening_balance', $opening), $money('current_balance', '0')]);
$movement = static fn(string $rid, string $direction, string $minor, string $bank, ?string $category,
    ?string $counter = null): array =>
    $record('movements', $rid, ['origin_id' => $rid, 'date' => '2026-03-0' . (strlen($rid) % 9 + 1),
        'direction' => $direction, 'description' => 'Synthetic cash movement ' . $rid]
        + ($counter === null ? [] : ['counter_account_code' => $counter]),
        array_merge([$ref('accounts', $bank, 'account')], $category === null ? [] : [$ref('categories', $category, 'category')]),
        [$money('amount', $minor)]);
$leg = static fn(string $rid, string $direction, string $bank, string $peer, string $minor): array =>
    $record('transfer_legs', $rid, ['origin_id' => $rid, 'date' => '2026-03-05', 'direction' => $direction,
        'description' => 'Synthetic cash transfer'], [$ref('accounts', $bank, 'account'),
        $ref('transfer_legs', $peer, 'counterpart')], [$money('amount', $minor)]);
$closing = static function (string $rid, string $bank, ?string $from, string $through, string $minor,
    bool $reconciled, ?string $deletedAt = null) use ($record, $ref, $money): array {
    $r = $record('statement_closings', $rid, ['origin_id' => $rid, 'period_through' => $through,
        'reconciled' => $reconciled] + ($from === null ? [] : ['period_from' => $from])
        + ($deletedAt === null ? [] : ['source_deleted_at' => $deletedAt]),
        [$ref('accounts', $bank, 'account')], [$money('closing', $minor)]);
    if ($deletedAt !== null) {
        $r['state'] = 'archived';
    }
    return $r;
};
$position = static fn(string $rid, string $member, string $subscribed, string $paid, string $unpaidCode = 'CAP-UNPAID'): array =>
    $record('member_capital_positions', $rid, ['origin_id' => $rid, 'as_of' => '2026-11-30',
        'subscribed_account_code' => 'CAP-SUB', 'unpaid_account_code' => $unpaidCode, 'counter_account_code' => 'CAP-OPEN'],
        [$ref('contacts', $member, 'member')], [$money('subscribed', $subscribed), $money('paid_in', $paid)]);
$records = [
    'contacts' => [
        $record('contacts', 'm1', ['name' => 'Synthetic member one', 'contact_kind' => 'customer']),
        $record('contacts', 'm2', ['name' => 'Synthetic member two', 'contact_kind' => 'customer']),
    ],
    'accounts' => [$account('bank-a', 'CASH-A', true, '5000'), $account('bank-z', 'CASH-Z', false, '0')],
    'categories' => [
        $record('categories', 'inc-root', ['code' => 'CASH-INC', 'name' => 'Synthetic income',
            'category_kind' => 'income', 'account_code' => 'AKA-RECEITAS']),
        $record('categories', 'inc-child', ['code' => 'CASH-INC-SUB', 'name' => 'Synthetic income child',
            'category_kind' => 'income', 'color' => '#1a2b3c'], [$ref('categories', 'inc-root', 'parent_category')]),
        $record('categories', 'exp-root', ['code' => 'CASH-EXP', 'name' => 'Synthetic expense',
            'category_kind' => 'expense', 'account_code' => 'AKA-DESPESAS']),
    ],
    'movements' => [
        $movement('mv1', 'in', '1000', 'bank-a', 'inc-child'),
        $movement('mv2', 'out', '250', 'bank-a', 'exp-root'),
        // History of an account archived at the source.
        $movement('mv3', 'out', '40', 'bank-z', 'exp-root'),
        // A refund: an outflow on an income category debits the revenue account.
        $movement('mv4', 'out', '15', 'bank-a', 'inc-root'),
        $movement('mv5', 'in', '70', 'bank-a', null),
        // No revenue/expense category: the source names the counter account (a one-sided transfer).
        $movement('mv6', 'in', '30', 'bank-a', null, 'AKA-TRANSITO'),
        $movement('mv7', 'in', '20', 'bank-a', null, 'AKA-MISSING'),
    ],
    'transfer_legs' => [$leg('t-out', 'out', 'bank-a', 't-in', '100'), $leg('t-in', 'in', 'bank-z', 't-out', '100')],
    // Source reconciliation closings: read-only statement history of each account.
    'statement_closings' => [
        $closing('rc1', 'bank-a', '2026-03-01', '2026-03-31', '665', true),
        $closing('rc2', 'bank-a', null, '2026-03-02', '7', true, '2026-04-01T10:00:00Z'),
        $closing('rc3', 'bank-z', '2026-03-01', '2026-03-31', '60', false),
    ],
    // Member capital positions: partly paid, unpaid, paid above subscribed, and a non-equity unpaid account.
    'member_capital_positions' => [
        $position('mc1', 'm1', '300000', '12000'),
        $position('mc2', 'm2', '300000', '0'),
        $position('mc3', 'm2', '100', '200'),
        $position('mc4', 'm1', '100', '0', 'AKA-RECEITAS'),
    ],
    // Custom fields: a journal value names its source cash transaction (posted, unposted, unknown).
    'custom_field_definitions' => [
        $record('custom_field_definitions', 'cfd-month', ['key' => 'transaction_of_month',
            'label' => 'Synthetic month', 'field_type' => 'text', 'entity_kind' => 'journal', 'required' => false]),
        $record('custom_field_definitions', 'cfd-code', ['key' => 'member_code', 'label' => 'Synthetic code',
            'field_type' => 'text', 'entity_kind' => 'contact', 'required' => false]),
    ],
    'custom_field_values' => [
        $record('custom_field_values', 'cfv-mv1', ['entity_kind' => 'journal', 'entity_id' => 'mv1',
            'definition_key' => 'transaction_of_month', 'value' => '2026-03']),
        $record('custom_field_values', 'cfv-mv5', ['entity_kind' => 'journal', 'entity_id' => 'mv5',
            'definition_key' => 'transaction_of_month', 'value' => '2026-03']),
        $record('custom_field_values', 'cfv-ghost', ['entity_kind' => 'journal', 'entity_id' => 'mv-ghost',
            'definition_key' => 'transaction_of_month', 'value' => '2026-02']),
        $record('custom_field_values', 'cfv-m1', ['entity_kind' => 'contact', 'entity_id' => 'm1',
            'definition_key' => 'member_code', 'value' => 'SYN-1']),
    ],
];
$id = null;
try {
    $run = $stage->start($space, 'akaunting', 'synthetic-cash-basis', $ws, $cutoff, array_keys($records));
    $id = $run['id'];
    $seq = 0;
    $counts = [];
    foreach ($records as $resource => $entries) {
        $counts[$resource] = count($entries);
        foreach ($entries as $entry) {
            $chunk = 'page-' . $seq;
            $bytes = json_encode(['format' => BundleValidator::CHUNK_FORMAT, 'id' => $chunk, 'workspaceId' => $ws,
                'resource' => $resource, 'records' => [$entry]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
            $run = $stage->append($space, $id, $seq++, ['id' => $chunk, 'workspaceId' => $ws, 'resource' => $resource,
                'count' => 1, 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)], $bytes);
        }
    }
    $run = $stage->finishCapture($space, $id, $seq, $run['chainSha256'], $counts);
    while ($run['state'] === 'verifying') $run = $stage->verifyNext($space, $id);
    $t->record('cash-basis capture seals', $run['state'] === 'sealed', $run['state']);
    $bindings->confirmCapture($space, $id, $bindings->inspectCaptureEvidence($space, $id)['evidenceDigest']);
    $stage->retain($space, $id, $run['chainSha256'], true);
    $applied = [];
    foreach (['accounts', 'contacts', 'categories'] as $resource) {
        $after = 0;
        do {
            $review = $apply->review($space, $id, $resource, $after);
            $plan = $apply->plan($space, $id, $resource, $after, $review['mappingHash']);
            $applied[$resource][] = $apply->apply($space, $id, $resource, $after, $review['mappingHash'],
                $plan['plan']['planHash'], true);
            $after = $review['nextAfter'];
        } while ($after !== null);
    }
    $bankA = $target('account', 'bank-a');
    $bankZ = $target('account', 'bank-z');
    $t->record('imported categories point at the cash counter accounts',
        (int)$scalar('SELECT account_id FROM *PREFIX*lf_categories WHERE space_id = ? AND id = ?',
            [$space, $target('category', 'exp-root')]) === $expense
        && $bankA > 0 && $bankZ > 0, substr(json_encode($applied['categories'] ?? null), 0, 1500));
    $t->record('an imported category keeps its source color and one without a color gets the default',
        $scalar('SELECT color FROM *PREFIX*lf_categories WHERE space_id = ? AND id = ?',
            [$space, $target('category', 'inc-child')]) === '#1A2B3C'
        && $scalar('SELECT color FROM *PREFIX*lf_categories WHERE space_id = ? AND id = ?',
            [$space, $target('category', 'exp-root')]) === '#64748B', 'color');

    // Every page of the resource; ledger and counts are summed over the pages.
    $effects = static function (string $resource) use ($apply, $space, &$id): array {
        $sum = ['result' => ['movements' => ['created' => 0], 'ledger' => ['posted' => 0, 'replayed' => 0, 'unresolved' => []]]];
        $after = 0;
        do {
            $review = $apply->effectsReview($space, $id, $resource, $after);
            if ($review['counts']['movements'] + $review['counts']['transfers'] > 0) {
                $plan = $apply->effectsPlan($space, $id, $resource, $after, $review['mappingHash']);
                $r = $apply->effectsApply($space, $id, $resource, $after, $review['mappingHash'],
                    $plan['plan']['effectsHash'], true)['result'];
                $sum['result']['movements']['created'] += $r['movements']['created'];
                foreach (['posted', 'replayed'] as $k) $sum['result']['ledger'][$k] += $r['ledger'][$k] ?? 0;
                array_push($sum['result']['ledger']['unresolved'], ...($r['ledger']['unresolved'] ?? []));
            }
            $after = $review['nextAfter'];
        } while ($after !== null);
        return $sum;
    };
    // Custom-field pages: every page reviewed, planned and applied; withheld values keep their reason.
    $customPages = static function (string $resource) use ($apply, $space, &$id): array {
        $out = ['mapped' => 0, 'withheld' => [], 'applied' => 0];
        $after = 0;
        do {
            $review = $apply->review($space, $id, $resource, $after);
            $out['mapped'] += $review['mapped'];
            foreach ($review['diagnostics'] as $d) {
                if ($d['code'] === 'capture_mapping_conflict') $out['withheld'][$d['recordId']] = $d['detail'];
            }
            if ($review['mapped'] > 0) {
                $plan = $apply->plan($space, $id, $resource, $after, $review['mappingHash']);
                $apply->apply($space, $id, $resource, $after, $review['mappingHash'], $plan['plan']['planHash'], true);
                ++$out['applied'];
            }
            $after = $review['nextAfter'];
        } while ($after !== null);
        ksort($out['withheld']);
        return $out;
    };
    $early = $apply->review($space, $id, 'custom_field_values', 0);
    $earlyWithheld = [];
    foreach ($early['diagnostics'] as $d) {
        if ($d['code'] === 'capture_mapping_conflict') $earlyWithheld[] = $d['recordId'];
    }
    sort($earlyWithheld);
    // Before the definitions page is applied the contact value is withheld too (its definition has no mapping).
    $t->record('before the cash effects a journal value is withheld, never guessed onto another entity',
        $early['mapped'] === 0 && $earlyWithheld === ['cfv-ghost', 'cfv-m1', 'cfv-mv1', 'cfv-mv5'], json_encode($early['diagnostics']));
    $m1 = $effects('movements');
    $t1 = $effects('transfer_legs');
    $ledger = $m1['result']['ledger'] ?? [];
    $unresolvedBySource = array_column($ledger['unresolved'] ?? [], 'reason', 'sourceId');
    ksort($unresolvedBySource);
    $t->record('each categorized movement posts one journal; the uncategorized one keeps its evidence',
        $m1['result']['movements']['created'] === 7 && ($ledger['posted'] ?? null) === 5
        && ($ledger['replayed'] ?? null) === 0
        && $unresolvedBySource === ['mv5' => 'category_missing', 'mv7' => 'counter_account_unmapped']
        && ($t1['result']['ledger']['posted'] ?? null) === 1 && ($t1['result']['ledger']['unresolved'] ?? null) === []
        && $journals('hctx:') === 5 && $journals('hctr:') === 1, json_encode([$ledger, $t1['result']['ledger'] ?? null]));
    $t->record('bank balances follow the source cash history, including the archived account',
        $balance($bankA) === 1000 - 250 - 15 - 100 + 30 && $balance($bankZ) === -40 + 100
        && $balance($revenue) === -1000 + 15 && $balance($expense) === 250 + 40 && $balance($transit) === -30,
        json_encode([$balance($bankA), $balance($bankZ), $balance($revenue), $balance($expense), $balance($transit)]));
    $t->record('the archived bank account is never reactivated',
        !(bool)$scalar('SELECT active FROM *PREFIX*lf_accounts WHERE space_id = ? AND id = ?', [$space, $bankZ]), 'inactive');
    $t->record('each journal keeps the source category and date',
        (int)$scalar('SELECT category_id FROM *PREFIX*lf_journals WHERE space_id = ? AND id = ('
            . 'SELECT matched_journal_id FROM *PREFIX*lfb_transactions WHERE space_id = ? AND id = ?)',
            [$space, $space, $target('transaction', 'mv1')]) === $target('category', 'inc-child'), 'category');
    $statuses = [];
    foreach (['mv1', 'mv2', 'mv3', 'mv4', 'mv5', 'mv6', 'mv7'] as $mv) {
        $statuses[$mv] = (string)$scalar('SELECT status FROM *PREFIX*lfb_transactions WHERE space_id = ? AND id = ?',
            [$space, $target('transaction', $mv)]);
    }
    $t->record('posted movements are matched to their journal; the uncategorized one stays pending',
        $statuses === ['mv1' => 'matched', 'mv2' => 'matched', 'mv3' => 'matched', 'mv4' => 'matched', 'mv5' => 'pending',
            'mv6' => 'matched', 'mv7' => 'pending'],
        json_encode($statuses));
    $t->record('the transfer pair is bound to its imported journal',
        (string)$scalar('SELECT status FROM *PREFIX*lfb_transfers WHERE space_id = ? AND id = ?',
            [$space, $target('transfer', 't-out')]) === 'posted_imported'
        && $scalar('SELECT journal_id FROM *PREFIX*lfb_transfers WHERE space_id = ? AND id = ?',
            [$space, $target('transfer', 't-out')]) !== null, 'transfer');
    $before = (int)$scalar('SELECT COUNT(*) FROM *PREFIX*lf_journals WHERE space_id = ?', [$space]);
    $m2 = $effects('movements');
    $t2 = $effects('transfer_legs');
    $t->record('an exact re-apply only replays: no new journal, same balances',
        ($m2['result']['ledger']['replayed'] ?? null) === 5 && ($m2['result']['ledger']['posted'] ?? null) === 0
        && ($t2['result']['ledger']['replayed'] ?? 0) >= 1 && ($t2['result']['ledger']['posted'] ?? null) === 0
        && (int)$scalar('SELECT COUNT(*) FROM *PREFIX*lf_journals WHERE space_id = ?', [$space]) === $before
        && $balance($bankA) === 665 && $balance($bankZ) === 60, json_encode([$m2['result']['ledger'] ?? null]));
    $customValue = static fn(string $kind, int $entity): mixed => $scalar('SELECT v.value_json FROM *PREFIX*lf_custom_values v'
        . ' JOIN *PREFIX*lf_custom_fields f ON f.id = v.field_id AND f.space_id = v.space_id'
        . ' WHERE v.space_id = ? AND v.entity_kind = ? AND v.entity_id = ?', [$space, $kind, $entity]);
    $journalOf = static fn(string $mv): int => (int)$scalar('SELECT matched_journal_id FROM *PREFIX*lfb_transactions'
        . ' WHERE space_id = ? AND id = ?', [$space, $target('transaction', $mv)]);
    $cfd = $customPages('custom_field_definitions');
    $cfv = $customPages('custom_field_values');
    $valueCount = (int)$scalar('SELECT COUNT(*) FROM *PREFIX*lf_custom_values WHERE space_id = ?', [$space]);
    $t->record('staged custom fields carry the journal of a posted cash transaction and the contact value',
        $cfd === ['mapped' => 2, 'withheld' => [], 'applied' => 1]
        && $cfv === ['mapped' => 2, 'withheld' => ['cfv-ghost' => 'custom_field_entity_not_imported',
            'cfv-mv5' => 'custom_field_entity_not_imported'], 'applied' => 1]
        && $journalOf('mv1') > 0 && $customValue('journal', $journalOf('mv1')) === '"2026-03"'
        && $customValue('contact', $target('contact', 'm1')) === '"SYN-1"' && $valueCount === 2,
        json_encode([$cfd, $cfv, $valueCount]));
    $cfv2 = $customPages('custom_field_values');
    $t->record('an exact re-apply of the custom-field values changes nothing',
        $cfv2 === $cfv && (int)$scalar('SELECT COUNT(*) FROM *PREFIX*lf_custom_values WHERE space_id = ?', [$space]) === 2
        && $customValue('journal', $journalOf('mv1')) === '"2026-03"', json_encode($cfv2));
    // Historical keys are reserved: an ordinary journal can never claim the 'hctx:' key of an unposted
    // source transaction (and so receive its custom-field value), nor an 'hctr:'/'hcop:' key.
    $claimKey = HistoricalCashPostingService::key(HistoricalCashPostingService::TRANSACTION, 'akaunting', $ws, 'mv5');
    $journalsBefore = (int)$scalar('SELECT COUNT(*) FROM *PREFIX*lf_journals WHERE space_id = ?', [$space]);
    $manual = [];
    foreach ([$claimKey, 'HCTR:' . str_repeat('a', 20), 'hcop:' . str_repeat('b', 20)] as $key) {
        $manual[] = $t->request($a, 'POST', $base . '/journals', ['debitId' => $bankA, 'creditId' => $revenue,
            'amountMinor' => 100, 'date' => '2026-03-10', 'memo' => 'Synthetic manual claim', 'externalKey' => $key]);
    }
    $serviceRefusal = null;
    try {
        Server::get(LedgerService::class)->postJournal($space, '2026-03-10', 'Synthetic manual claim', $claimKey, [
            ['accountId' => $bankA, 'functionalMinor' => 100, 'kind' => 'conversion'],
            ['accountId' => $revenue, 'functionalMinor' => -100, 'kind' => 'conversion'],
        ]);
    } catch (DomainException $e) {
        $serviceRefusal = $e->getMessage();
    }
    $afterClaim = $apply->review($space, $id, 'custom_field_values', 0);
    $t->record('a manual journal with a reserved historical key is refused and never receives a journal value',
        array_map(static fn(array $r): array => [$r['code'], $r['body']['error'] ?? null], $manual)
            === array_fill(0, 3, [422, 'reserved_journal_key'])
        && $serviceRefusal === 'reserved_journal_key'
        && (int)$scalar('SELECT COUNT(*) FROM *PREFIX*lf_journals WHERE space_id = ?', [$space]) === $journalsBefore
        && in_array(['cfv-mv5', 'custom_field_entity_not_imported'], array_map(static fn(array $d): array =>
            [$d['recordId'], $d['detail']], $afterClaim['diagnostics']), true),
        json_encode([$manual, $serviceRefusal]));
    // Statement closings: imported as read-only history (nothing posted), listed with the ledger balance.
    $closings = static function () use ($apply, $space, &$id): array {
        $sum = ['created' => 0, 'replayed' => 0, 'unresolved' => []];
        $after = 0;
        do {
            $review = $apply->effectsReview($space, $id, 'statement_closings', $after);
            if (($review['counts']['closings'] ?? 0) > 0) {
                $plan = $apply->effectsPlan($space, $id, 'statement_closings', $after, $review['mappingHash']);
                $r = $apply->effectsApply($space, $id, 'statement_closings', $after, $review['mappingHash'],
                    $plan['plan']['effectsHash'], true)['result']['closings'] ?? [];
                $sum['created'] += $r['created'] ?? 0;
                $sum['replayed'] += $r['replayed'] ?? 0;
                array_push($sum['unresolved'], ...($r['unresolved'] ?? []));
            }
            $after = $review['nextAfter'];
        } while ($after !== null);
        return $sum;
    };
    $journalsBefore = (int)$scalar('SELECT COUNT(*) FROM *PREFIX*lf_journals WHERE space_id = ?', [$space]);
    $c1 = $closings();
    $c2 = $closings();
    $t->record('statement closings are imported once, replay exactly and post nothing',
        $c1 === ['created' => 3, 'replayed' => 0, 'unresolved' => []]
        && $c2 === ['created' => 0, 'replayed' => 3, 'unresolved' => []]
        && (int)$scalar('SELECT COUNT(*) FROM *PREFIX*lf_journals WHERE space_id = ?', [$space]) === $journalsBefore
        && (int)$scalar('SELECT COUNT(*) FROM *PREFIX*lfb_statement_closings WHERE space_id = ?', [$space]) === 3,
        json_encode([$c1, $c2]));
    $listA = $t->request($a, 'GET', $base . '/bank-accounts/' . $bankA . '/statement-closings');
    $listZ = $t->request($a, 'GET', $base . '/bank-accounts/' . $bankZ . '/statement-closings');
    $shape = static fn(array $rows): array => array_map(static fn(array $r): array => [$r['periodFrom'],
        $r['periodThrough'], $r['closingMinor'], $r['ledgerMinor'], $r['differenceMinor'], $r['status'],
        $r['reconciled'], $r['archived']], $rows);
    $t->record('closings are listed oldest first with the ledger balance on each closing date',
        $listA['code'] === 200 && $listA['body']['currency'] === 'BRL' && $listA['body']['truncated'] === false
        && $shape($listA['body']['closings']) === [
            [null, '2026-03-02', 7, 0, -7, 'difference', true, true],
            ['2026-03-01', '2026-03-31', 665, 665, 0, 'matched', true, false]]
        && $listZ['code'] === 200 && $shape($listZ['body']['closings']) === [
            ['2026-03-01', '2026-03-31', 60, 60, 0, 'matched', false, false]],
        json_encode([$listA, $listZ]));
    $missing = $t->request($a, 'GET', $base . '/bank-accounts/' . $revenue . '/statement-closings');
    $t->record('a non-bank account has no statement closings', $missing['code'] === 404
        && $missing['body'] === ['error' => 'bank_account_not_found'], json_encode($missing));
    // Member capital positions: one journal each, attributed to the member; the report's capital is the paid in.
    $positions = static function () use ($apply, $space, &$id): array {
        $sum = ['created' => 0, 'replayed' => 0, 'unresolved' => []];
        $after = 0;
        do {
            $review = $apply->effectsReview($space, $id, 'member_capital_positions', $after);
            if (($review['counts']['memberCapital'] ?? 0) > 0) {
                $plan = $apply->effectsPlan($space, $id, 'member_capital_positions', $after, $review['mappingHash']);
                $r = $apply->effectsApply($space, $id, 'member_capital_positions', $after, $review['mappingHash'],
                    $plan['plan']['effectsHash'], true)['result']['memberCapital'] ?? [];
                $sum['created'] += $r['created'] ?? 0;
                $sum['replayed'] += $r['replayed'] ?? 0;
                array_push($sum['unresolved'], ...($r['unresolved'] ?? []));
            }
            $after = $review['nextAfter'];
        } while ($after !== null);
        return $sum;
    };
    $p1 = $positions();
    $p2 = $positions();
    $expectUnresolved = [['sourceId' => 'mc3', 'reason' => 'amount_invalid'],
        ['sourceId' => 'mc4', 'reason' => 'account_class_incompatible']];
    $t->record('member capital positions post one journal each, replay exactly and report invalid rows',
        $p1 === ['created' => 2, 'replayed' => 0, 'unresolved' => $expectUnresolved]
        && $p2 === ['created' => 0, 'replayed' => 2, 'unresolved' => $expectUnresolved]
        && $journals('hmcp:') === 2
        && $balance($capSub) === -600000 && $balance($capUnpaid) === 288000 + 300000 && $balance($capOpen) === 12000
        && (int)$scalar('SELECT COUNT(*) FROM *PREFIX*lf_member_equity WHERE space_id = ?', [$space]) === 4,
        json_encode([$p1, $p2, $balance($capSub), $balance($capUnpaid), $balance($capOpen)]));
    $positionsList = $t->request($a, 'GET', $base . '/member-capital/positions');
    $shapeP = static fn(array $rows): array => array_map(static fn(array $r): array => [$r['contactName'], $r['asOf'],
        $r['subscribedMinor'], $r['paidInMinor'], $r['unpaidMinor']], $rows);
    $t->record('positions are listed with subscribed, paid in, unpaid and workspace totals',
        $positionsList['code'] === 200 && $shapeP($positionsList['body']['positions']) === [
            ['Synthetic member one', '2026-11-30', '300000', '12000', '288000'],
            ['Synthetic member two', '2026-11-30', '300000', '0', '300000']]
        && $positionsList['body']['totals'] === ['count' => 2, 'subscribedMinor' => '600000',
            'paidInMinor' => '12000', 'unpaidMinor' => '588000'] && $positionsList['body']['hasMore'] === false,
        json_encode($positionsList));
    $badLimit = $t->request($a, 'GET', $base . '/member-capital/positions?limit=0');
    $t->record('a position page outside 1..200 is refused', $badLimit['code'] === 422
        && $badLimit['body'] === ['error' => 'invalid_limit'], json_encode($badLimit));
    $equityReport = $t->request($a, 'GET', $base . '/member-equity?year=2026');
    $capitalOf = [];
    foreach ($equityReport['body']['members'] ?? [] as $member) {
        $capitalOf[$member['name']] = $member['capitalMinor'];
    }
    ksort($capitalOf);
    $t->record('the member equity report counts the imported attribution: capital equals the paid in',
        $equityReport['code'] === 200
        && $capitalOf === ['Synthetic member one' => '12000', 'Synthetic member two' => '0']
        && !in_array('evidence_unavailable', array_column($equityReport['body']['unresolved'] ?? [], 'reason'), true),
        json_encode([$equityReport['code'], $capitalOf, array_column($equityReport['body']['unresolved'] ?? [], 'reason')]));
    // Review fixes: an exact replay is never denied by a mutable state (here an archived counter account).
    $db->executeStatement('UPDATE *PREFIX*lf_accounts SET active = ? WHERE space_id = ? AND id = ?',
        [false, $space, $capOpen], [IQueryBuilder::PARAM_BOOL, IQueryBuilder::PARAM_INT, IQueryBuilder::PARAM_INT]);
    $p3 = $positions();
    $db->executeStatement('UPDATE *PREFIX*lf_accounts SET active = ? WHERE space_id = ? AND id = ?',
        [true, $space, $capOpen], [IQueryBuilder::PARAM_BOOL, IQueryBuilder::PARAM_INT, IQueryBuilder::PARAM_INT]);
    $t->record('an exact position replay is still replayed after its counter account was archived',
        $p3 === ['created' => 0, 'replayed' => 2, 'unresolved' => $expectUnresolved] && $journals('hmcp:') === 2,
        json_encode($p3));
    $mcp = Server::get(\OCA\LibreFinance\Domain\Reports\MemberCapitalPositionService::class);
    $direct = static fn(string $company, string $sourceId, string $asOf = '2026-11-30'): array => [
        'key' => \OCA\LibreFinance\Domain\Reports\MemberCapitalPositionService::key('akaunting', $company, $sourceId),
        'sourceSystem' => 'akaunting', 'sourceCompanyId' => $company, 'sourceId' => $sourceId,
        'contactId' => $target('contact', 'm1'), 'asOf' => $asOf, 'subscribedMinor' => 300000, 'paidInMinor' => 12000,
        'currency' => 'BRL', 'subscribedAccountCode' => 'CAP-SUB', 'unpaidAccountCode' => 'CAP-UNPAID',
        'counterAccountCode' => 'CAP-OPEN', 'memo' => 'Synthetic member capital'];
    // The source identity includes the source company: the same record id of another company is its own position.
    $db->beginTransaction();
    try {
        $other = $mcp->importHistorical($space, [$direct('other-company:1', 'mc1'), $direct('other-company:1', 'mc9', '1999-12-31')]);
        $otherAgain = $mcp->importHistorical($space, [$direct('other-company:1', 'mc1')]);
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    $t->record('a position of another source company with the same record id is posted, then replayed; old dates are refused',
        $other === ['created' => 1, 'replayed' => 0, 'unresolved' => [['sourceId' => 'mc9', 'reason' => 'date_out_of_range']]]
        && $otherAgain === ['created' => 0, 'replayed' => 1, 'unresolved' => []] && $journals('hmcp:') === 3
        && (int)$scalar('SELECT COUNT(*) FROM *PREFIX*lf_member_capital_positions WHERE space_id = ? AND source_company_id = ?',
            [$space, 'other-company:1']) === 1,
        json_encode([$other, $otherAgain]));
    // Attributions are written only under the member equity gate: with the reports module disabled nothing is posted.
    $modules = Server::get(\OCA\LibreFinance\Service\ModuleService::class);
    $modules->toggle($space, 'librefinance_reports', false);
    $db->beginTransaction();
    try {
        $gated = $mcp->importHistorical($space, [$direct('gated-company:1', 'mc1')]);
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollBack();
        throw $e;
    } finally {
        $modules->toggle($space, 'librefinance_reports', true);
    }
    $t->record('without the member equity gate a position is reported and nothing is written',
        $gated === ['created' => 0, 'replayed' => 0, 'unresolved' => [['sourceId' => 'mc1', 'reason' => 'member_equity_permission_denied']]]
        && $journals('hmcp:') === 3, json_encode($gated));
    // Opening balances: one journal per non-zero source opening, against an explicit equity account.
    $equity = (int)$t->check('create opening equity account', $a, 'POST', $base . '/accounts',
        ['code' => 'AKA-SALDOS', 'name' => 'Synthetic opening balances', 'class' => 'equity', 'isBank' => false], 201)['id'];
    $openingPath = '/source-accounts/opening-balances';
    $unconfirmed = $t->request($a, 'POST', $base . $openingPath,
        ['sourceCompanyId' => $ws, 'sourceSystem' => 'akaunting', 'equityAccountId' => $equity]);
    $wrongClass = $t->request($a, 'POST', $base . $openingPath,
        ['sourceCompanyId' => $ws, 'sourceSystem' => 'akaunting', 'equityAccountId' => $revenue, 'confirmed' => true]);
    $t->record('openings need confirmation and an equity counter account',
        $unconfirmed['code'] === 422 && $unconfirmed['body'] === ['error' => 'import_confirmation_required']
        && $wrongClass['code'] === 200 && $wrongClass['body']['posted'] === 0
        && array_column($wrongClass['body']['unresolved'], 'reason') === ['counter_account_incompatible']
        && $journals('hcop:') === 0, json_encode([$unconfirmed, $wrongClass['body'] ?? null]));
    $opening = $t->request($a, 'POST', $base . $openingPath,
        ['sourceCompanyId' => $ws, 'sourceSystem' => 'akaunting', 'equityAccountId' => $equity, 'confirmed' => true]);
    $openingAgain = $t->request($a, 'POST', $base . $openingPath,
        ['sourceCompanyId' => $ws, 'sourceSystem' => 'akaunting', 'equityAccountId' => $equity, 'confirmed' => true]);
    $firstOn = (string)$scalar('SELECT MIN(j.effective_on) FROM *PREFIX*lf_journals j JOIN *PREFIX*lf_postings p'
        . ' ON p.journal_id = j.id AND p.space_id = j.space_id WHERE j.space_id = ? AND p.account_id = ?'
        . ' AND j.external_key LIKE ?', [$space, $bankA, 'hctx:%']);
    $t->record('the opening is posted once, on the first day of the account history, against equity',
        $opening['code'] === 200 && $opening['body'] === ['posted' => 1, 'replayed' => 0, 'zero' => 1, 'unresolved' => []]
        && $openingAgain['body'] === ['posted' => 0, 'replayed' => 1, 'zero' => 1, 'unresolved' => []]
        && $balance($bankA) === 5000 + 665 && $balance($equity) === -5000 && $journals('hcop:') === 1
        && (string)$scalar('SELECT effective_on FROM *PREFIX*lf_journals WHERE space_id = ? AND external_key LIKE ?',
            [$space, 'hcop:%']) === $firstOn,
        json_encode([$opening['body'] ?? null, $openingAgain['body'] ?? null, $balance($bankA)]));
    // A replay that would describe another journal (here: another equity account) is a conflict, never kept.
    $equity2 = (int)$t->check('create second equity account', $a, 'POST', $base . '/accounts',
        ['code' => 'AKA-SALDOS-2', 'name' => 'Synthetic other equity', 'class' => 'equity', 'isBank' => false], 201)['id'];
    $conflict = $t->request($a, 'POST', $base . $openingPath,
        ['sourceCompanyId' => $ws, 'sourceSystem' => 'akaunting', 'equityAccountId' => $equity2, 'confirmed' => true]);
    $t->record('a changed opening replay is reported as journal_conflict and posts nothing',
        $conflict['code'] === 200 && $conflict['body']['posted'] === 0 && $conflict['body']['replayed'] === 0
        && array_column($conflict['body']['unresolved'], 'reason') === ['journal_conflict']
        && $balance($bankA) === 5000 + 665 && $balance($equity2) === 0 && $journals('hcop:') === 1,
        json_encode([$conflict['body'] ?? null, $balance($equity2)]));
    $list = $t->request($a, 'GET', $base . '/bank-transfers');
    $t->record('imported pair is listed as imported and booked',
        $list['code'] !== 200 || (static function (array $rows): bool {
            foreach ($rows as $row) {
                if ($row['status'] === 'posted_imported') {
                    return $row['origin'] === 'imported' && $row['journalId'] !== null && $row['ledgerEntriesPosted'] === 1;
                }
            }
            return false;
        })($list['body']['transfers'] ?? []), (string)$list['code']);
} finally {
    if ($id !== null) {
        try {
            if ($stage->status($space, $id)['state'] !== 'retained') {
                $discard = $stage->discardNext($space, $id);
                while ($discard['state'] === 'discarding') $discard = $stage->discardNext($space, $id);
            }
        } catch (DomainException $e) {
            if ($e->getMessage() !== 'capture_not_found') throw $e;
        }
    }
    $session->setUser($previous);
}
$t->finish();
