<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Module journal write API (synthetic only): FinanceApi::postModuleJournals posts one balanced non-cash
// journal per member (capital retained from a payroll closing: debit a clearing account, credit the
// "retained to regularize" account), all or nothing; an exact retry replays, another payload under the key
// is idempotency_conflict; bank accounts, unknown or inactive accounts and contacts, unbalanced journals,
// closed periods and a pre-taken ledger key are refused whole; member attributions are retained_pending,
// written on the equity (capital) leg only, so a member's attributions sum to the retention, never counted
// by the member equity report nor reported as unattributed; no bank balance, cash event or imported capital
// position changes. voidModuleJournals reverses the key's journals and is convergent (the member's retention
// nets to zero). The repair migration removes attributions an earlier version wrote on non-equity legs.
// Manager-only.

if (PHP_SAPI !== 'cli' || !is_string(getenv('LF_TEST_USER_PASS')) || getenv('LF_TEST_USER_PASS') === '') {
    fwrite(STDERR, "BLOCKED: requires the disposable integration lab\n");
    exit(2);
}
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Domain\Accounting\ModuleJournalRequest;
use OCA\LibreFinance\Domain\Reports\MemberEquityReportService;
use OCA\LibreFinance\Migration\Version006500Date20261219060000;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$module = 'librefinance_import';
$tag = bin2hex(random_bytes(5));
$qInt = IQueryBuilder::PARAM_INT;
$db = Server::get(IDBConnection::class);
$session = Server::get(IUserSession::class);
$users = Server::get(IUserManager::class);
$api = Server::get(FinanceApi::class);

$space = (int)$t->check('create module journal workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic module journals ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = '/spaces/' . $space;
$bank = (int)$t->check('a bank account', $a, 'POST', $base . '/accounts',
    ['code' => '1100', 'name' => 'Synthetic bank', 'class' => 'asset', 'isBank' => true], 201)['id'];
$t->check('enable the calling module in the space', $a, 'PUT', $base . '/modules/' . $module, ['enabled' => true], 200);
$t->check('enable reports in the space', $a, 'PUT', $base . '/modules/librefinance_reports', ['enabled' => true], 200);
$account = static fn(string $code, string $name, string $class) => (int)$t->check('account ' . $code, $a, 'POST',
    $base . '/accounts', ['code' => $code, 'name' => $name, 'class' => $class, 'isBank' => false], 201)['id'];
$clearing = $account('2810', 'Folha importada a regularizar', 'liability');
$retained = $account('3810', 'Integralização retida em folha a regularizar', 'equity');
$other = $account('2811', 'Synthetic other clearing', 'liability');
$old = $account('2819', 'Synthetic inactive clearing', 'liability');
$q = $db->getQueryBuilder();
$q->update('lf_accounts')->set('active', $q->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))
    ->where($q->expr()->eq('id', $q->createNamedParameter($old, $qInt)))->executeStatement();
$member1 = (int)$t->check('member one', $a, 'POST', $base . '/contacts', ['name' => 'Synthetic member one', 'kind' => 'vendor'], 201)['id'];
$member2 = (int)$t->check('member two', $a, 'POST', $base . '/contacts', ['name' => 'Synthetic member two', 'kind' => 'vendor'], 201)['id'];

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
$bankNet = static function () use ($db, $space): int {
    $r = $db->executeQuery('SELECT COALESCE(SUM(p.`amount_minor`), 0) FROM `*PREFIX*lf_postings` p JOIN `*PREFIX*lf_accounts` a'
        . ' ON a.`id` = p.`account_id` WHERE p.`space_id` = ? AND a.`is_bank` = ?', [$space, true], [IQueryBuilder::PARAM_INT,
        IQueryBuilder::PARAM_BOOL]);
    try { return (int)$r->fetchOne(); } finally { $r->closeCursor(); }
};
// Credit-positive sum of a member's retained_pending attributions (all accounts), optionally of one evidence.
$memberRetained = static function (int $member, ?string $evidence = null) use ($db, $space): int {
    $r = $db->executeQuery('SELECT COALESCE(SUM(p.`amount_minor`), 0) FROM `*PREFIX*lf_member_equity` m JOIN'
        . ' `*PREFIX*lf_postings` p ON p.`id` = m.`posting_id` AND p.`space_id` = m.`space_id` WHERE m.`space_id` = ?'
        . ' AND m.`contact_id` = ? AND m.`classification` = ?' . ($evidence === null ? '' : ' AND m.`evidence_id` = ?'),
        array_merge([$space, $member, 'retained_pending'], $evidence === null ? [] : [$evidence]));
    try { return -(int)$r->fetchOne(); } finally { $r->closeCursor(); }
};
$state = static fn(): array => [$count('lf_journals'), $count('lf_postings'), $count('lf_module_journals'),
    $count('lf_member_equity'), $count('lf_member_capital_positions'), $bankNet()];

$retain = static fn(int $member, int $amount, array $override = []): array => array_replace([
    'date' => '2026-03-31', 'description' => 'Integralização retida na folha 2026-03', 'reference' => 'run:R' . $tag,
    'lines' => [['accountId' => $clearing, 'debitMinor' => $amount, 'memberContactId' => $member],
        ['accountId' => $retained, 'creditMinor' => $amount, 'memberContactId' => $member]]], $override);
$journals = [$retain($member1, 5000), $retain($member2, 2500)];
$key = 'lfcp:cap:R' . $tag;
$before = $state();
$created = $as($a, fn() => $api->postModuleJournals($space, $module, $key, $journals));
$ids = array_column($created['journals'], 'journalId');
$t->record('one call posts one journal per member', $created['replayed'] === false && $created['currency'] === 'BRL'
    && count($ids) === 2 && count(array_unique($ids)) === 2 && array_column($created['journals'], 'seq') === [0, 1]
    && array_column($created['journals'], 'reversalJournalId') === [null, null], 'created', $created);
$p = $created['journals'][0]['postings'] ?? [];
$t->record('postings are balanced, in request order, only the equity leg attributed to the member', count($p) === 2
    && $p[0]['accountId'] === $clearing && $p[0]['amountMinor'] === 5000 && $p[0]['memberContactId'] === null
    && $p[1]['accountId'] === $retained && $p[1]['amountMinor'] === -5000 && $p[1]['memberContactId'] === $member1
    && ($created['journals'][1]['postings'][0] ?? ['memberContactId' => 0])['memberContactId'] === null
    && ($created['journals'][1]['postings'][1]['memberContactId'] ?? null) === $member2, 'postings', ['postings' => $p]);
$after = $state();
$t->record('two journals, four postings, two module rows, two attributions; no capital position nor bank change',
    $after[0] - $before[0] === 2 && $after[1] - $before[1] === 4 && $after[2] - $before[2] === 2
    && $after[3] - $before[3] === 2 && $after[4] === $before[4] && $after[5] === $before[5], 'counts',
    ['before' => $before, 'after' => $after]);
$t->record('each member\'s retained_pending sums to the retention, not zero', $memberRetained($member1) === 5000
    && $memberRetained($member2) === 2500, 'per member', ['m1' => $memberRetained($member1), 'm2' => $memberRetained($member2)]);
$attr = $db->executeQuery('SELECT DISTINCT `classification`, `origin`, `competence_year`, `competence_month` FROM'
    . ' `*PREFIX*lf_member_equity` WHERE `space_id` = ?', [$space])->fetchAllAssociative();
$t->record('attributions are retained_pending of the journal month', count($attr) === 1
    && $attr[0]['classification'] === 'retained_pending' && $attr[0]['origin'] === 'production'
    && (int)$attr[0]['competence_year'] === 2026 && (int)$attr[0]['competence_month'] === 3, 'attribution', ['rows' => $attr]);
$keys = $db->executeQuery('SELECT `external_key` FROM `*PREFIX*lf_journals` WHERE `space_id` = ? ORDER BY `id`', [$space])
    ->fetchFirstColumn();
$t->record('ledger keys are derived from the module key', in_array(ModuleJournalRequest::journalKey($module, $key, 0), $keys, true)
    && in_array(ModuleJournalRequest::journalKey($module, $key, 1), $keys, true), 'keys');
$events = $as($a, fn() => $api->cashEvents($space, $module, '2026-03-01', '2026-03-31'));
$t->record('the journals are not cash events', array_intersect(array_column($events['events'], 'journalId'), $ids) === [],
    'cash events');
$equity = $as($a, fn() => Server::get(MemberEquityReportService::class)->summary($space, 2026));
$t->record('the member equity report counts no capital and reports nothing unresolved', $equity['capitalMinor'] === '0'
    && $equity['reserveMinor'] === '0' && $equity['unresolvedCount'] === 0 && $equity['members'] === [], 'equity report',
    ['report' => $equity]);

// Exact replay and conflicting payload.
$replay = $as($a, fn() => $api->postModuleJournals($space, $module, $key, $journals));
$t->record('an exact retry returns the same journals and writes nothing', $replay['replayed'] === true
    && array_column($replay['journals'], 'journalId') === $ids && $state() === $after, 'replay');
$changed = [$retain($member1, 5001), $journals[1]];
$t->record('another payload under the same key is idempotency_conflict', $code($a, fn() => $api->postModuleJournals(
    $space, $module, $key, $changed)) === 'idempotency_conflict' && $state() === $after, 'conflict');

// All or nothing: a later journal that breaks a rule leaves no trace of the earlier ones.
$line = static fn(int $accountId, int $amount, ?int $member = null): array => array_filter(['accountId' => $accountId,
    ($amount > 0 ? 'debitMinor' : 'creditMinor') => abs($amount), 'memberContactId' => $member], static fn($v) => $v !== null);
$refusals = [
    'a bank account' => [[$line($bank, 100), $line($retained, -100)], 'bank_account_not_allowed'],
    'an inactive account' => [[$line($old, 100), $line($retained, -100)], 'account_not_found'],
    'an unknown account' => [[$line(999999999, 100), $line($retained, -100)], 'account_not_found'],
    'an unknown member' => [[$line($clearing, 100, 999999999), $line($retained, -100)], 'contact_not_found'],
    'an unbalanced journal' => [[$line($clearing, 100), $line($retained, -99)], 'unbalanced_journal'],
];
$n = 0;
foreach ($refusals as $label => [$lines, $expected]) {
    $n++;
    $got = $code($a, fn() => $api->postModuleJournals($space, $module, $key . ':bad' . $n,
        [$retain($member1, 10), $retain($member1, 10, ['lines' => $lines])]));
    $t->record('a request with ' . $label . ' is refused whole', $got === $expected && $state() === $after, $got);
}
$t->record('an invalid key is refused', $code($a, fn() => $api->postModuleJournals($space, $module, 'short', $journals))
    === 'invalid_idempotency_key', 'key');
$t->record('a reserved ledger key prefix is refused to other module writes', $code($a, fn() => $api->postImportedPaymentJournal(
    $space, $module, '2026-03-31', 'Synthetic', 'mj:' . $tag, $bank, '4000', 100, true)) === 'reserved_journal_key', 'reserved');
// A journal that already holds a derived ledger key is never adopted.
$squatKey = $key . ':squat';
$t->check('a person posts a journal under a derived key', $a, 'POST', $base . '/journals', ['debitId' => $clearing,
    'creditId' => $other, 'amountMinor' => 10, 'date' => '2026-03-31', 'memo' => 'Integralização retida na folha 2026-03',
    'externalKey' => ModuleJournalRequest::journalKey($module, $squatKey, 0)], 201);
$afterSquat = $state();
$t->record('a pre-taken ledger key is idempotency_conflict, never adopted', $code($a, fn() => $api->postModuleJournals($space,
    $module, $squatKey, [$retain($member1, 10, ['reference' => null, 'lines' => [$line($clearing, 10), $line($retained, -10)]])]))
    === 'idempotency_conflict' && $state() === $afterSquat, 'squat');

// Closed period: a new request dated in it is refused, an exact replay is not.
$now = time();
$y = $db->getQueryBuilder();
$y->insert('lf_fiscal_years')->values(['space_id' => $y->createNamedParameter($space, $qInt),
    'public_key' => $y->createNamedParameter('mj-year-' . $tag), 'label' => $y->createNamedParameter('Synthetic 2026'),
    'starts_on' => $y->createNamedParameter('2026-01-01'), 'ends_on' => $y->createNamedParameter('2026-12-31'),
    'created_by' => $y->createNamedParameter($a), 'created_at' => $y->createNamedParameter($now, $qInt),
    'updated_by' => $y->createNamedParameter($a), 'updated_at' => $y->createNamedParameter($now, $qInt)])->executeStatement();
$yearId = (int)$db->lastInsertId('*PREFIX*lf_fiscal_years');
$pq = $db->getQueryBuilder();
$pq->insert('lf_fiscal_periods')->values(['space_id' => $pq->createNamedParameter($space, $qInt),
    'year_id' => $pq->createNamedParameter($yearId, $qInt), 'public_key' => $pq->createNamedParameter('mj-mar-' . $tag),
    'label' => $pq->createNamedParameter('Synthetic March'), 'starts_on' => $pq->createNamedParameter('2026-03-01'),
    'ends_on' => $pq->createNamedParameter('2026-03-31'), 'status' => $pq->createNamedParameter('closed'),
    'created_by' => $pq->createNamedParameter($a), 'created_at' => $pq->createNamedParameter($now, $qInt),
    'updated_by' => $pq->createNamedParameter($a), 'updated_at' => $pq->createNamedParameter($now, $qInt)])->executeStatement();
$periodId = (int)$db->lastInsertId('*PREFIX*lf_fiscal_periods');
$t->record('a new request dated in a closed period is fiscal_period_closed', $code($a, fn() => $api->postModuleJournals(
    $space, $module, $key . ':closed', [$retain($member1, 10)])) === 'fiscal_period_closed' && $state() === $afterSquat,
    'closed period');
$t->record('an exact replay is decided before the closed period', ($as($a, fn() => $api->postModuleJournals($space, $module,
    $key, $journals))['replayed'] ?? false) === true, 'replay before period');
$d = $db->getQueryBuilder();
$d->delete('lf_fiscal_periods')->where($d->expr()->eq('id', $d->createNamedParameter($periodId, $qInt)))->executeStatement();
$d = $db->getQueryBuilder();
$d->delete('lf_fiscal_years')->where($d->expr()->eq('id', $d->createNamedParameter($yearId, $qInt)))->executeStatement();

// Authorization: manager-only through an enabled module.
$t->record('a non-member is refused', $code($b, fn() => $api->postModuleJournals($space, $module, $key . ':b0',
    [$retain($member1, 10)])) !== 'ok', 'non-member');
$t->check('grant B operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->record('an operator is refused', $code($b, fn() => $api->postModuleJournals($space, $module, $key . ':b1',
    [$retain($member1, 10)])) === 'permission_denied' && $code($b, fn() => $api->voidModuleJournals($space, $module, $key,
    'Synthetic')) === 'permission_denied', 'operator');
$t->check('revoke B', $a, 'DELETE', $base . '/members/' . $b, null, 200);
$t->check('grant B manager', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'manager'], 200);
$t->record('a manager may post', $code($b, fn() => $api->postModuleJournals($space, $module, $key . ':b2',
    [$retain($member2, 10)])) === 'ok', 'manager');
$t->check('revoke B again', $a, 'DELETE', $base . '/members/' . $b, null, 200);
$t->check('disable the calling module', $a, 'PUT', $base . '/modules/' . $module, ['enabled' => false], 200);
$t->record('a disabled module is refused', $code($a, fn() => $api->postModuleJournals($space, $module, $key . ':off',
    [$retain($member1, 10)])) === 'module_disabled', 'module_disabled');
$t->check('re-enable the calling module', $a, 'PUT', $base . '/modules/' . $module, ['enabled' => true], 200);

// Void: reverses the key's journals, carries the attributions, convergent.
$t->record('an unused key is module_journals_not_found', $code($a, fn() => $api->voidModuleJournals($space, $module,
    $key . ':never', 'Synthetic')) === 'module_journals_not_found', 'unknown key');
$t->record('a void needs a reason', $code($a, fn() => $api->voidModuleJournals($space, $module, $key, ' ')) === 'invalid_reason',
    'reason');
$beforeVoid = $state();
$voided = $as($a, fn() => $api->voidModuleJournals($space, $module, $key, 'Synthetic superseded closing'));
$reversals = array_column($voided['journals'], 'reversalJournalId');
$afterVoid = $state();
$t->record('voiding reverses each journal and attributes the reversal postings', count(array_filter($reversals)) === 2
    && array_column($voided['journals'], 'journalId') === $ids && $afterVoid[0] - $beforeVoid[0] === 2
    && $afterVoid[3] - $beforeVoid[3] === 2 && $afterVoid[5] === $beforeVoid[5], 'void',
    ['before' => $beforeVoid, 'after' => $afterVoid, 'journals' => $voided['journals']]);
$net = $db->executeQuery('SELECT m.`contact_id`, SUM(p.`amount_minor`) AS n FROM `*PREFIX*lf_member_equity` m JOIN `*PREFIX*lf_postings` p'
    . ' ON p.`id` = m.`posting_id` WHERE m.`space_id` = ? AND p.`account_id` = ? AND m.`contact_id` = ? GROUP BY m.`contact_id`',
    [$space, $retained, $member1])->fetchAllAssociative();
$t->record('the voided member retention nets to zero', count($net) === 1 && (int)$net[0]['n'] === 0, 'net', ['net' => $net]);
$t->record('after the void the member\'s retained_pending is zero (the other key of member two is kept)',
    $memberRetained($member1) === 0 && $memberRetained($member2) === 10, 'per member after void',
    ['m1' => $memberRetained($member1), 'm2' => $memberRetained($member2)]);
$again = $as($a, fn() => $api->voidModuleJournals($space, $module, $key, 'Synthetic superseded closing'));
$t->record('voiding again is a no-op', array_column($again['journals'], 'reversalJournalId') === $reversals
    && $state() === $afterVoid, 'void retry');
$r = $as($a, fn() => $api->postModuleJournals($space, $module, $key, $journals));
$t->record('a replay after the void reports the reversals, never reposts', $r['replayed'] === true
    && array_column($r['journals'], 'reversalJournalId') === $reversals && $state() === $afterVoid, 'replay after void');
$equity = $as($a, fn() => Server::get(MemberEquityReportService::class)->summary($space, 2026));
$t->record('the member equity report still counts nothing and has nothing unresolved', $equity['capitalMinor'] === '0'
    && $equity['unresolvedCount'] === 0, 'equity report after void', ['report' => $equity]);

// Inside a caller's open transaction a failure is surfaced as is and the transaction stays the caller's.
$db->beginTransaction();
$nestedCode = $code($a, fn() => $api->postModuleJournals($space, $module, $key . ':nested',
    [$retain($member1, 10, ['lines' => [$line($bank, 10), $line($retained, -10)]])]));
$stillOpen = $db->inTransaction();
$db->rollBack();
$t->record('a failure inside a caller transaction is surfaced and leaves it open', $nestedCode === 'bank_account_not_allowed'
    && $stillOpen && $state() === $afterVoid, $nestedCode);

// Repair: an attribution an earlier version wrote on the non-equity leg is removed, the equity leg is kept.
$rKey = $key . ':repair';
$rPosted = $as($a, fn() => $api->postModuleJournals($space, $module, $rKey, [$retain($member1, 700)]));
$rEvidence = 'module-journal:' . ModuleJournalRequest::journalKey($module, $rKey, 0);
$rDebit = (int)$rPosted['journals'][0]['postings'][0]['id'];
$w = $db->getQueryBuilder();
$w->insert('lf_member_equity')->values(['space_id' => $w->createNamedParameter($space, $qInt),
    'posting_id' => $w->createNamedParameter($rDebit, $qInt), 'contact_id' => $w->createNamedParameter($member1, $qInt),
    'competence_year' => $w->createNamedParameter(2026, $qInt), 'competence_month' => $w->createNamedParameter(3, $qInt),
    'classification' => $w->createNamedParameter('retained_pending'), 'origin' => $w->createNamedParameter('production'),
    'evidence_id' => $w->createNamedParameter($rEvidence), 'created_by' => $w->createNamedParameter($a),
    'created_at' => $w->createNamedParameter(time(), $qInt)])->executeStatement();
$t->record('an attribution on both legs sums to zero (the defect)', $memberRetained($member1, $rEvidence) === 0, 'defect');
$beforeRepair = $state();
$repair = Server::get(Version006500Date20261219060000::class);
$removed = $repair->repair();
$t->record('the repair removes the non-equity attribution and keeps the equity one', $removed >= 1
    && $memberRetained($member1, $rEvidence) === 700 && $state()[3] === $beforeRepair[3] - 1
    && $state()[1] === $beforeRepair[1] && $memberRetained($member2) === 10, 'repair', ['removed' => $removed]);
$t->record('the repair is idempotent', $repair->repair() === 0 && $state()[3] === $beforeRepair[3] - 1, 'repair again');
$as($a, fn() => $api->voidModuleJournals($space, $module, $rKey, 'Synthetic repaired closing'));
$t->record('voiding the repaired journal nets the member retention to zero', $memberRetained($member1, $rEvidence) === 0
    && $state()[3] === $beforeRepair[3] && $repair->repair() === 0, 'void repaired');

$t->finish();
