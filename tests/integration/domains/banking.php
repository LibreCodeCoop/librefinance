<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Bootstrap the installed server before the harness prints anything: Nextcloud
// rejects a config.php read when output has already been emitted. The in-process
// non-BRL bank fixtures near the end of this file need it.
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_banking';
$tag = bin2hex(random_bytes(6));
$date = '2026-11-20';
$space = $t->check('bank create space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic import bank', 'kind' => 'personal', 'currency' => 'BRL'], 201);
$spaceId = (int)$space['id'];
$base = '/spaces/' . $spaceId;
$t->check('discover bank module', $a, 'GET', $base . '/modules', null, 200,
    static fn(array $v): bool => count(array_filter($v['modules'] ?? [],
        static fn(array $m): bool => $m['id'] === $app)) === 1);
$chart = $t->check('read bank and counter accounts', $a, 'GET', $base . '/accounts', null, 200);
$byCode = [];
foreach ($chart['accounts'] as $account) {
    $byCode[$account['code']] = (int)$account['id'];
}
$bankId = $byCode['1000'];
$journalIncome = $t->check('post synthetic bank inflow', $a, 'POST', $base . '/journals',
    ['debitId' => $bankId, 'creditId' => $byCode['4000'],
     'amountMinor' => 10000, 'date' => $date,
     'memo' => 'Synthetic positive bank posting', 'externalKey' => 'bank:income:' . $tag], 201);
$journalExpense = $t->check('post synthetic bank outflow', $a, 'POST', $base . '/journals',
    ['debitId' => $byCode['5000'], 'creditId' => $bankId,
     'amountMinor' => 2500, 'date' => $date,
     'memo' => 'Synthetic negative bank posting', 'externalKey' => 'bank:expense:' . $tag], 201);
$csv = "id,date,amount,description\n"
    . "in-$tag,2026-11-20,100.00,Synthetic income\n"
    . "out-$tag,2026-11-20,-25.00,Synthetic expense\n"
    . "extra-$tag,2026-11-20,5.00,\"Quoted, description\"\n";
$t->checkModule('bank provider contract is discoverable', $a, $app, 'GET', $base . '/providers', null, 200,
    static fn(array $v): bool => count($v['providers'] ?? []) >= 1
        && $v['providers'][0]['id'] === 'csv_manual'
        && ($v['automaticSyncEnabled'] ?? true) === false);
$t->checkModule('empty bank statement', $a, $app, 'GET', $base . '/transactions', null, 200,
    static fn(array $v): bool => ($v['transactions'] ?? null) === []);
$t->checkModule('B cannot view bank statement', $b, $app, 'GET', $base . '/transactions', null, 404);
$import = ['bankAccountId' => $bankId, 'csv' => $csv];
$previewPath = $base . '/imports/preview';
// Journal ordering is explicit, but the posting SELECT does not specify an
// order within each journal. Compare every posting fact (including multiplicity)
// without treating a database-dependent leg order as a financial mutation.
$ledgerSnapshot = static function () use ($t, $a, $base): array {
    $journals = $t->check('read journal snapshot', $a, 'GET', $base . '/journals', null, 200);
    foreach ($journals['journals'] as &$journal) {
        usort($journal['postings'], static fn(array $left, array $right): int =>
            strcmp(json_encode($left, JSON_THROW_ON_ERROR), json_encode($right, JSON_THROW_ON_ERROR)));
    }
    unset($journal);
    return $journals;
};
$balanceSnapshot = static fn(): array => $t->check('read balance snapshot', $a, 'GET', $base . '/accounts', null, 200);
$ledgerBefore = $ledgerSnapshot();
$balancesBefore = $balanceSnapshot();
$assertLedgerUnchanged = static function (string $stage) use ($t, $ledgerSnapshot, $balanceSnapshot, $ledgerBefore, $balancesBefore): void {
    $after = $ledgerSnapshot();
    $t->record($stage . ': journals unchanged', $after === $ledgerBefore,
        'exact journal and posting facts', ['before' => $ledgerBefore, 'after' => $after]);
    $after = $balanceSnapshot();
    $t->record($stage . ': account balances unchanged', $after === $balancesBefore,
        'exact account facts', ['before' => $balancesBefore, 'after' => $after]);
};
$preview = $t->checkModule('CSV preview has exact row evidence without posting', $a, $app, 'POST',
    $previewPath, $import, 200, static fn(array $v): bool =>
        $v['ready'] === true && $v['postingCreated'] === false
        && $v['counts'] === ['new' => 3, 'replayed' => 0, 'conflicting' => 0]
        && array_column($v['rows'], 'amountMinor') === [10000, -2500, 500]
        && $v['rows'][2]['description'] === 'Quoted, description'
        && $v['fileError'] === null && strlen($v['previewHash']) === 64);
$t->checkModule('preview left statement empty', $a, $app, 'GET', $base . '/transactions', null, 200,
    static fn(array $v): bool => $v['transactions'] === []);
$assertLedgerUnchanged('preview does not change the ledger');
$t->checkModule('repeat preview has the same fingerprint for the same evidence', $a, $app, 'POST',
    $previewPath, $import, 200, static fn(array $v): bool => $v['previewHash'] === $preview['previewHash']);
$t->checkModule('stale changed valid file cannot be confirmed', $a, $app, 'POST',
    $base . '/imports', array_replace($import, ['csv' => str_replace('100.00', '101.00', $csv),
        'previewHash' => $preview['previewHash']]), 409,
    static fn(array $v): bool => $v['error'] === 'bank_import_preview_changed');
$t->checkModule('malformed file returns no fabricated counts and exact failing row', $a, $app, 'POST',
    $previewPath, array_replace($import, ['csv' => $csv . "bad-$tag,2026-11-20,invalid,Bad amount\n"]),
    200, static fn(array $v): bool => !$v['ready'] && $v['previewHash'] === null && $v['counts'] === null
        && $v['rows'] === [] && $v['fileError'] === [
            'classification' => 'malformed', 'code' => 'invalid_csv_amount', 'row' => 4]);
// PHP's permissive CSV reader can concatenate text following a closing
// quote. Reject that evidence instead of silently rewriting its description.
$malformedQuote = array_replace($import, ['csv' => $csv . "bad-quote-$tag,2026-11-20,1.00,\"Fee\"refund\n"]);
$t->checkModule('text after a closing quote is a malformed logical row', $a, $app, 'POST',
    $previewPath, $malformedQuote, 200,
    static fn(array $v): bool => !$v['ready'] && $v['previewHash'] === null && $v['counts'] === null
        && $v['rows'] === [] && $v['fileError'] === [
            'classification' => 'malformed', 'code' => 'invalid_csv_row', 'row' => 4]);
$t->checkModule('text after a closing quote cannot be directly imported', $a, $app, 'POST',
    $base . '/imports', $malformedQuote, 422, static fn(array $v): bool => $v['error'] === 'invalid_csv_row');
$malformedHeader = array_replace($import, ['csv' => str_replace('amount,description', 'amount,"descrip"tion', $csv)]);
$t->checkModule('malformed quoted header cannot be normalized into a valid header', $a, $app, 'POST',
    $previewPath, $malformedHeader, 200, static fn(array $v): bool => !$v['ready'] && $v['previewHash'] === null
        && $v['fileError']['code'] === 'invalid_csv_header');
$validQuotes = array_replace($import, ['csv' => "id,date,amount,description\r\n"
    . "quoted-$tag,2026-11-20,1.00,\"Fee \"\"quoted\"\"\nnext\" \t\r\n"]);
$t->checkModule('doubled quotes, multiline text and trailing whitespace are preserved', $a, $app, 'POST',
    $previewPath, $validQuotes, 200, static fn(array $v): bool => $v['ready'] === true
        && $v['counts']['new'] === 1 && $v['rows'][0]['description'] === "Fee \"quoted\"\nnext");
$nulDate = array_replace($import, ['csv' => $csv . "bad-$tag,2026-11-20\0,1.00,Invalid date\n"]);
$t->checkModule('NUL date returns malformed diagnostic at the logical row', $a, $app, 'POST',
    $previewPath, $nulDate, 200, static fn(array $v): bool => !$v['ready'] && $v['previewHash'] === null
        && $v['counts'] === null && $v['rows'] === [] && $v['fileError'] === [
            'classification' => 'malformed', 'code' => 'invalid_date', 'row' => 4]);
$t->checkModule('NUL date rejected by immediate import without partial writes', $a, $app, 'POST',
    $base . '/imports', $nulDate, 422, static fn(array $v): bool => $v['error'] === 'invalid_date');
$t->checkModule('invalid date leaves statement empty', $a, $app, 'GET', $base . '/transactions', null, 200,
    static fn(array $v): bool => $v['transactions'] === []);
$t->checkModule('unsupported statement format diagnosed without parsing', $a, $app, 'POST',
    $previewPath, array_replace($import, ['format' => 'qif']), 200,
    static fn(array $v): bool => !$v['ready'] && $v['fileError']['classification'] === 'unsupported');
$t->checkModule('denied preview does not disclose rows to outsider', $b, $app, 'POST',
    $previewPath, $import, 404);
$t->checkModule('invalid account denied before preview parsing', $a, $app, 'POST',
    $previewPath, ['bankAccountId' => 9999999, 'csv' => 'malformed'], 404);
$t->checkModule('non-bank account denied before preview parsing', $a, $app, 'POST',
    $previewPath, ['bankAccountId' => $byCode['4000'], 'csv' => $csv], 404);

$t->checkModule('import 3 CSV rows', $a, $app, 'POST', $base . '/imports', $import + ['previewHash' => $preview['previewHash']], 201,
    static fn(array $v): bool => ($v['imported'] ?? null) === 3 && ($v['skipped'] ?? null) === 0);
$t->checkModule('original preview cannot authorize a different replay state', $a, $app, 'POST',
    $base . '/imports', $import + ['previewHash' => $preview['previewHash']], 409,
    static fn(array $v): bool => $v['error'] === 'bank_import_preview_changed');
$replay = $t->checkModule('fresh preview classifies all original rows as replays', $a, $app, 'POST',
    $previewPath, $import, 200, static fn(array $v): bool => $v['ready']
        && $v['counts'] === ['new' => 0, 'replayed' => 3, 'conflicting' => 0]
        && array_unique(array_column($v['rows'], 'classification')) === ['replayed']);
$t->checkModule('explicit replay confirmation creates no new entries', $a, $app, 'POST',
    $base . '/imports', $import + ['previewHash' => $replay['previewHash']], 201,
    static fn(array $v): bool => $v['imported'] === 0 && $v['skipped'] === 3);
$t->checkModule('conflict preview reports changed ID and no confirmation hash', $a, $app, 'POST',
    $previewPath, array_replace($import, ['csv' => str_replace('100.00', '99.00', $csv)]),
    200, static fn(array $v): bool => !$v['ready'] && $v['previewHash'] === null
        && $v['counts'] === ['new' => 0, 'replayed' => 2, 'conflicting' => 1]
        && $v['rows'][0]['classification'] === 'conflicting');
$assertLedgerUnchanged('confirmed pending evidence still does not change the ledger');
$t->checkModule('re-import skips all rows', $a, $app, 'POST', $base . '/imports', $import, 201,
    static fn(array $v): bool => ($v['imported'] ?? null) === 0 && ($v['skipped'] ?? null) === 3);
$t->checkModule('same external id different amount is conflict', $a, $app, 'POST',
    $base . '/imports', ['bankAccountId' => $bankId,
    'csv' => "id,date,amount,description\nin-$tag,2026-11-20,99.00,Synthetic income\n"], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'bank_import_conflict');
$t->checkModule('invalid CSV header rejected', $a, $app, 'POST', $base . '/imports',
    ['bankAccountId' => $bankId, 'csv' => "date,amount,id\n2026-11-20,10.00,x\n"], 422);
$t->checkModule('invalid negative text rejected', $a, $app, 'POST', $base . '/imports',
    ['bankAccountId' => $bankId,
     'csv' => "id,date,amount,description\na,2026-11-20,-3,35,Bad amount\n"], 422);
$t->checkModule('bank account must belong to space', $a, $app, 'POST', $base . '/imports',
    ['bankAccountId' => 9999999, 'csv' => $csv], 404);
$t->checkModule('B denied importing into A', $b, $app, 'POST', $base . '/imports', $import, 404);
$exportPath = $base . '/transactions/export?bankAccountId=' . $bankId . '&from=2026-11-01&through=2026-11-30';
$t->checkModule('B denied derived OFX export of A', $b, $app, 'GET', $exportPath, null, 404);
$t->checkModule('derived OFX export requires an account and closed period', $a, $app, 'GET',
    $base . '/transactions/export?bankAccountId=' . $bankId, null, 422,
    static fn(array $v): bool => $v['error'] === 'export_scope_required');
$t->checkModule('derived OFX export rejects a reversed period', $a, $app, 'GET',
    $base . '/transactions/export?bankAccountId=' . $bankId . '&from=2026-12-01&through=2026-11-01', null, 422,
    static fn(array $v): bool => $v['error'] === 'invalid_period');
$t->checkModule('derived OFX export rejects a non-bank account', $a, $app, 'GET',
    $base . '/transactions/export?bankAccountId=' . $byCode['4000'] . '&from=2026-11-01&through=2026-11-30', null, 404);
$t->checkModule('derived OFX export of an empty period is refused', $a, $app, 'GET',
    $base . '/transactions/export?bankAccountId=' . $bankId . '&from=2001-01-01&through=2001-01-31', null, 422,
    static fn(array $v): bool => $v['error'] === 'empty_export');
$assertLedgerUnchanged('derived export never changes posting or reconciliation');
$lines = $t->checkModule('read three pending lines', $a, $app, 'GET', $base . '/transactions', null, 200,
    static fn(array $v): bool => count($v['transactions'] ?? []) === 3);
$byId = [];
foreach ($lines['transactions'] as $line) {
    $byId[$line['external_id']] = $line;
}
$in = $byId['in-' . $tag];
$out = $byId['out-' . $tag];
$extra = $byId['extra-' . $tag];
$t->checkModule('wrong bank posting amount rejected', $a, $app, 'POST',
    $base . '/transactions/' . $extra['id'] . '/match',
    ['journalId' => $journalIncome['id']], 404,
    static fn(array $v): bool => ($v['error'] ?? null) === 'journal_posting_not_found');
// Period closure (issue #166): matching claims the journal, so a closed period
// refuses it with 409 and leaves the pending evidence, claim and ledger untouched.
$closeYear = $t->check('define a synthetic bank fiscal year', $a, 'POST', $base . '/fiscal-years',
    ['key' => 'fy-2026-bank', 'label' => 'Synthetic bank FY 2026', 'startsOn' => '2026-01-01', 'endsOn' => '2026-12-31'], 201)['year'];
$closeYear = $t->check('define its single bank period', $a, 'POST', $base . '/fiscal-years/' . $closeYear['id'] . '/periods',
    ['key' => 'fy-2026-bank-p', 'label' => 'Synthetic bank 2026', 'startsOn' => '2026-01-01', 'endsOn' => '2026-12-31',
        'expectedRevision' => $closeYear['revision']], 201)['year'];
$closeYear = $t->check('prepare the bank year', $a, 'POST', $base . '/fiscal-years/' . $closeYear['id'] . '/prepare',
    ['expectedRevision' => $closeYear['revision']], 200)['year'];
$bankPeriod = $closeYear['periods'][0];
$t->check('close the period holding the bank journals', $a, 'POST',
    $base . '/fiscal-periods/' . $bankPeriod['id'] . '/close',
    ['expectedRevision' => $bankPeriod['revision'], 'reason' => 'Synthetic bank close'], 200);
$t->checkModule('matching a journal in a closed period is denied with 409', $a, $app, 'POST',
    $base . '/transactions/' . $in['id'] . '/match',
    ['journalId' => $journalIncome['id']], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'fiscal_period_closed');
$t->checkModule('denied match leaves all three lines pending', $a, $app, 'GET',
    $base . '/transactions?status=pending', null, 200,
    static fn(array $v): bool => count($v['transactions'] ?? []) === 3);
$assertLedgerUnchanged('denied closed-period match does not change the ledger');
// Advisory FinanceApi::periodState agrees with the authoritative ledger rules:
// a well-formed date outside every definition is open, malformed dates fail.
$stateSession = \OC::$server->get(\OCP\IUserSession::class);
$stateSession->setUser(\OC::$server->get(\OCP\IUserManager::class)->get($a));
try {
    $stateApi = \OC::$server->get(\OCA\LibreFinance\PublicAPI\FinanceApi::class);
    $stateClosed = $stateApi->periodState($spaceId, $app, '2026-11-20');
    $t->record('periodState reports a date inside a closed period as closed',
        $stateClosed['status'] === 'closed' && $stateClosed['postingAllowed'] === false
        && $stateClosed['periodId'] === (int)$bankPeriod['id'], 'closed', $stateClosed);
    $stateOld = $stateApi->periodState($spaceId, $app, '1899-12-31');
    $t->record('periodState treats a well-formed date before the fiscal range as open',
        $stateOld['status'] === 'open' && $stateOld['postingAllowed'] === true
        && $stateOld['periodId'] === null && $stateOld['cutoff'] === null, 'open', $stateOld);
    foreach (['2024-02-30', '2024-1-1'] as $badDate) {
        $stateError = null;
        try {
            $stateApi->periodState($spaceId, $app, $badDate);
        } catch (\DomainException $e) {
            $stateError = $e->getMessage();
        }
        $t->record('periodState rejects malformed date ' . $badDate,
            $stateError === 'invalid_fiscal_date', 'invalid_fiscal_date', ['error' => $stateError]);
    }
} finally {
    $stateSession->setUser(null);
}
// Stale read snapshot (#166): a direct claim whose transaction already holds a
// snapshot must still be denied for a journal committed (and its period closed)
// by another connection afterwards. SQLite has a single writer and no snapshot gap.
$snapDb = \OC::$server->get(\OCP\IDBConnection::class);
if ($snapDb->getDatabaseProvider() !== \OCP\IDBConnection::PLATFORM_SQLITE) {
    $snapSpace = $t->check('create stale-snapshot workspace', $a, 'POST', '/spaces',
        ['name' => 'Synthetic stale snapshot ' . $tag, 'kind' => 'personal', 'currency' => 'BRL'], 201);
    $snapId = (int)$snapSpace['id'];
    $snapBase = '/spaces/' . $snapId;
    $snapYear = $t->check('create stale-snapshot year', $a, 'POST', $snapBase . '/fiscal-years',
        ['key' => 'snap-2061', 'label' => 'Synthetic snapshot 2061', 'startsOn' => '2061-01-01', 'endsOn' => '2061-12-31'], 201)['year'];
    $snapYear = $t->check('create stale-snapshot period', $a, 'POST', $snapBase . '/fiscal-years/' . $snapYear['id'] . '/periods',
        ['key' => 'snap-2061-p', 'label' => 'Synthetic snapshot period', 'startsOn' => '2061-01-01', 'endsOn' => '2061-12-31',
            'expectedRevision' => $snapYear['revision']], 201)['year'];
    $snapYear = $t->check('prepare stale-snapshot year', $a, 'POST', $snapBase . '/fiscal-years/' . $snapYear['id'] . '/prepare',
        ['expectedRevision' => $snapYear['revision']], 200)['year'];
    $snapPeriod = $snapYear['periods'][0];
    $snapCodes = array_column($t->check('read stale-snapshot accounts', $a, 'GET', $snapBase . '/accounts', null, 200)['accounts'], 'id', 'code');
    $snapSession = \OC::$server->get(\OCP\IUserSession::class);
    $snapSession->setUser(\OC::$server->get(\OCP\IUserManager::class)->get($a));
    $snapClaims = static function () use ($snapDb, $snapId): int {
        $q = $snapDb->getQueryBuilder();
        $q->select($q->createFunction('COUNT(*)'))->from('lf_journal_claims')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($snapId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        return (int)$q->executeQuery()->fetchOne();
    };
    // Real snapshot isolation on every non-SQLite engine (MySQL/MariaDB and
    // PostgreSQL); Nextcloud connections default to READ COMMITTED, where a plain
    // read does not pin a snapshot. The level is set before beginTransaction()
    // and restored to the Nextcloud default in finally.
    $snapPg = $snapDb->getDatabaseProvider() === \OCP\IDBConnection::PLATFORM_POSTGRES;
    $snapSetLevel = static function (string $level) use ($snapDb, $snapPg): void {
        $snapDb->executeStatement($snapPg
            ? 'SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL ' . $level
            : 'SET SESSION TRANSACTION ISOLATION LEVEL ' . $level);
    };
    // PostgreSQL rejects a locking read of a row committed after the snapshot
    // with a serialization failure instead of reading the latest row.
    $snapIsSerialization = static fn(\Throwable $e): bool => $snapPg
        && (str_contains(strtolower($e->getMessage()), 'could not serialize')
            || str_contains(strtolower($e->getMessage()), 'serialization'));
    $snapSetLevel('REPEATABLE READ');
    $snapDb->beginTransaction();
    $snapError = null;
    $snapPreVisible = null;
    try {
        // Fix this connection's read snapshot BEFORE the journal exists.
        $q = $snapDb->getQueryBuilder();
        $q->select('id')->from('lf_journals')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($snapId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        $q->executeQuery()->fetchAllAssociative();
        $snapJournal = $t->check('another connection commits a journal', $a, 'POST', $snapBase . '/journals',
            ['debitId' => (int)$snapCodes['5000'], 'creditId' => (int)$snapCodes['1000'], 'amountMinor' => 10,
                'date' => '2061-05-05', 'memo' => 'Synthetic snapshot posting', 'externalKey' => 'bank:snap:' . $tag], 201);
        $t->check('another connection closes the period', $a, 'POST', $snapBase . '/fiscal-periods/' . $snapPeriod['id'] . '/close',
            ['expectedRevision' => $snapPeriod['revision'], 'reason' => 'Synthetic snapshot close'], 200);
        // The pre-claim plain read must still miss the committed journal.
        $q = $snapDb->getQueryBuilder();
        $q->select('id')->from('lf_journals')
            ->where($q->expr()->eq('id', $q->createNamedParameter((int)$snapJournal['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        $snapPreVisible = $q->executeQuery()->fetchAllAssociative() !== [];
        try {
            \OC::$server->get(\OCA\LibreFinance\Service\JournalClaimService::class)
                ->claim($snapId, (int)$snapJournal['id'], $app, 'snap-' . $tag);
        } catch (\DomainException $e) {
            $snapError = $e->getMessage();
        } catch (\Throwable $e) {
            $snapError = $snapIsSerialization($e) ? 'serialization_failure' : get_class($e) . ': ' . $e->getMessage();
        }
    } finally {
        $snapDb->rollBack();
        $snapSetLevel('READ COMMITTED');
        $snapSession->setUser(null);
    }
    $t->record('a claim under a stale snapshot into a closed period is denied with no claim row',
        $snapPreVisible === false
        && in_array($snapError, ['fiscal_period_closed', 'journal_not_found', 'serialization_failure'], true)
        && $snapClaims() === 0,
        'snapshot misses the journal, denied, no lf_journal_claims row',
        ['error' => $snapError, 'visible' => $snapPreVisible, 'claims' => $snapClaims()]);

    // A journal invisible to the snapshot is rejected before any lock is taken
    // (period-then-journal lock order), and a reversal committed after the
    // snapshot is still seen by the claim. The date is outside every definition.
    // Both MySQL/MariaDB and PostgreSQL run at a real REPEATABLE READ snapshot
    // (set before beginTransaction, restored to READ COMMITTED in finally).
    $snapRun = static function (string $mode, string $key, string $date)
        use ($t, $a, $snapDb, $snapSession, $snapId, $snapBase, $snapCodes, $app, $tag, $snapSetLevel, $snapIsSerialization): array {
        $snapSession->setUser(\OC::$server->get(\OCP\IUserManager::class)->get($a));
        $scan = static function (?int $id = null) use ($snapDb, $snapId): array {
            $q = $snapDb->getQueryBuilder();
            $q->select('id')->from('lf_journals')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($snapId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
            if ($id !== null) {
                $q->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
            }
            return $q->executeQuery()->fetchAllAssociative();
        };
        $journalId = 0;
        if ($mode === 'before') {
            // Positive control: committed BEFORE the snapshot, open (undefined) period.
            $journal = $t->check('another connection commits ' . $key, $a, 'POST', $snapBase . '/journals',
                ['debitId' => (int)$snapCodes['5000'], 'creditId' => (int)$snapCodes['1000'], 'amountMinor' => 10,
                    'date' => $date, 'memo' => 'Synthetic ' . $key, 'externalKey' => 'bank:' . $key . ':' . $tag], 201);
            $journalId = (int)$journal['id'];
        }
        $snapSetLevel('REPEATABLE READ');
        $snapDb->beginTransaction();
        $error = null;
        $visible = null;
        $claimed = false;
        try {
            if ($mode === 'before') {
                $visible = $scan($journalId) !== [];
            } elseif ($mode === 'invisible') {
                $scan();
            }
            if ($mode !== 'before') {
                $journal = $t->check('another connection commits ' . $key, $a, 'POST', $snapBase . '/journals',
                    ['debitId' => (int)$snapCodes['5000'], 'creditId' => (int)$snapCodes['1000'], 'amountMinor' => 10,
                        'date' => $date, 'memo' => 'Synthetic ' . $key, 'externalKey' => 'bank:' . $key . ':' . $tag], 201);
                $journalId = (int)$journal['id'];
            }
            if ($mode === 'reversed') {
                $scan();
                $t->check('another connection reverses ' . $key, $a, 'POST',
                    $snapBase . '/journals/' . $journalId . '/reverse', null, 200);
            } elseif ($mode === 'invisible') {
                // The pre-claim plain read must still miss the committed journal,
                // so the claim really exercises the invisible-journal path.
                $visible = $scan($journalId) !== [];
            }
            try {
                \OC::$server->get(\OCA\LibreFinance\Service\JournalClaimService::class)
                    ->claim($snapId, $journalId, $app, $key . '-' . $tag);
                $claimed = true;
            } catch (\DomainException $e) {
                $error = $e->getMessage();
            } catch (\Throwable $e) {
                $error = $snapIsSerialization($e) ? 'serialization_failure' : get_class($e) . ': ' . $e->getMessage();
            }
        } finally {
            $snapDb->rollBack();
            $snapSetLevel('READ COMMITTED');
            $snapSession->setUser(null);
        }
        return [$error, $journalId, $visible, $claimed];
    };
    [$invisibleError, , $invisibleVisible] = $snapRun('invisible', 'snap-invisible', '2062-03-03');
    $t->record('a claim for a journal invisible to the snapshot fails with journal_not_found and no claim row',
        $invisibleVisible === false && in_array($invisibleError, ['journal_not_found', 'serialization_failure'], true)
        && $snapClaims() === 0,
        'snapshot misses the journal, journal_not_found, no lf_journal_claims row',
        ['error' => $invisibleError, 'visible' => $invisibleVisible, 'claims' => $snapClaims()]);
    [$reversedError] = $snapRun('reversed', 'snap-reversed', '2062-03-04');
    $t->record('a claim under a stale snapshot for a journal reversed afterwards is not available and leaves no claim row',
        in_array($reversedError, ['journal_not_available', 'serialization_failure'], true) && $snapClaims() === 0,
        'journal_not_available, no lf_journal_claims row', ['error' => $reversedError, 'claims' => $snapClaims()]);
    [$beforeError, , $beforeVisible, $beforeClaimed] = $snapRun('before', 'snap-before', '2062-03-05');
    $t->record('a claim for a journal committed before the snapshot still succeeds (control)',
        $beforeVisible === true && $beforeClaimed === true && $beforeError === null && $snapClaims() === 0,
        'visible to the snapshot, claim succeeds inside the rolled-back transaction',
        ['error' => $beforeError, 'visible' => $beforeVisible, 'claimed' => $beforeClaimed, 'claims' => $snapClaims()]);
}
$t->check('reopen so the bank reconciliation continues', $a, 'POST',
    $base . '/fiscal-periods/' . $bankPeriod['id'] . '/reopen',
    ['expectedRevision' => $bankPeriod['revision'] + 1, 'reason' => 'Synthetic bank reopen'], 200);
$t->checkModule('reconcile inflow with original journal', $a, $app, 'POST',
    $base . '/transactions/' . $in['id'] . '/match',
    ['journalId' => $journalIncome['id']], 200,
    static fn(array $v): bool => ($v['status'] ?? null) === 'matched');
$t->checkModule('reconcile outflow with original journal', $a, $app, 'POST',
    $base . '/transactions/' . $out['id'] . '/match',
    ['journalId' => $journalExpense['id']], 200,
    static fn(array $v): bool => ($v['status'] ?? null) === 'matched');
$t->check('journal linked to bank movement cannot be reversed silently', $a, 'POST',
    $base . '/journals/' . (int)$journalIncome['id'] . '/reverse', null, 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'journal_claimed');
$t->checkModule('cannot match same transaction twice', $a, $app, 'POST',
    $base . '/transactions/' . $in['id'] . '/match',
    ['journalId' => $journalIncome['id']], 409);
$t->checkModule('pending filter leaves only unmatched line', $a, $app, 'GET',
    $base . '/transactions?status=pending', null, 200,
    static fn(array $v): bool => count($v['transactions'] ?? []) === 1
        && $v['transactions'][0]['id'] === $extra['id']);
$t->checkModule('matched filter returns two rows', $a, $app, 'GET',
    $base . '/transactions?status=matched', null, 200,
    static fn(array $v): bool => count($v['transactions'] ?? []) === 2);
$t->check('disable bank extension in this space', $a, 'PUT',
    $base . '/modules/' . $app, ['enabled' => false], 200);
$t->checkModule('disabled bank extension also denies preview', $a, $app, 'POST',
    $previewPath, $import, 403);
$t->checkModule('disabled bank extension rejects prior valid fingerprint', $a, $app, 'POST',
    $base . '/imports', $import + ['previewHash' => $replay['previewHash']], 403);
$t->checkModule('disabled bank extension denies imports', $a, $app, 'POST',
    $base . '/imports', $import, 403,
    static fn(array $v): bool => ($v['error'] ?? null) === 'module_disabled');
$t->check('reactivate bank extension', $a, 'PUT',
    $base . '/modules/' . $app, ['enabled' => true], 200);
$t->check('grant B viewer', $a, 'POST', $base . '/members',
    ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('bank viewer can see imported lines', $b, $app, 'GET',
    $base . '/transactions', null, 200);
$t->checkModule('bank viewer cannot inspect upload evidence as an importer', $b, $app, 'POST',
    $previewPath, $import, 403);
$t->checkModule('bank viewer cannot match', $b, $app, 'POST',
    $base . '/transactions/' . $extra['id'] . '/match',
    ['journalId' => $journalIncome['id']], 403);
$t->check('revoke B', $a, 'DELETE', $base . '/members/' . $b, null, 200);
$t->checkModule('revoked B denied bank lines', $b, $app, 'GET', $base . '/transactions', null, 404);
// OFX uses the same account-scoped, idempotent bank evidence store as CSV.
$ofx = "OFXHEADER:100\nDATA:OFXSGML\nVERSION:102\nCHARSET:1252\n"
    . "<OFX><STMTRS><CURDEF>BRL\n<BANKTRANLIST><DTSTART>20261120\n"
    . "<STMTTRN><DTPOSTED>20261120\n<TRNAMT>-9.35\n"
    . "<FITID>ofx-pay-$tag\n<MEMO>Synthetic OFX payment\n</STMTTRN>"
    . "<STMTTRN><DTPOSTED>20261121\n<TRNAMT>15.50\n"
    . "<FITID>ofx-income-$tag\n<NAME>Synthetic OFX income\n</STMTTRN>"
    . "</BANKTRANLIST></STMTRS></OFX>";
$ofxPayload = ['bankAccountId' => $bankId, 'format' => 'ofx', 'ofx' => $ofx];
$ofxReview = $t->checkModule('OFX preview returns exact FITID and signed amount', $a, $app, 'POST',
    $previewPath, $ofxPayload, 200, static fn(array $v): bool => $v['ready']
        && $v['counts'] === ['new' => 2, 'replayed' => 0, 'conflicting' => 0]
        && array_column($v['rows'], 'amountMinor') === [-935, 1550]
        && $v['currency'] === 'BRL');
$t->checkModule('OFX currency mismatch is an unsupported diagnostic', $a, $app, 'POST',
    $previewPath, array_replace($ofxPayload, ['ofx' => str_replace('<CURDEF>BRL', '<CURDEF>USD', $ofx)]),
    200, static fn(array $v): bool => !$v['ready'] && $v['fileError']['classification'] === 'unsupported'
        && $v['fileError']['code'] === 'bank_import_currency_mismatch');
$t->checkModule('OFX invalid second transaction identifies the logical row', $a, $app, 'POST',
    $previewPath, array_replace($ofxPayload, ['ofx' => str_replace('15.50', 'bad', $ofx)]),
    200, static fn(array $v): bool => !$v['ready'] && $v['fileError']['row'] === 2
        && $v['fileError']['code'] === 'invalid_ofx_amount' && $v['rows'] === []);

$t->checkModule('OFX 1.x imports two evidence rows', $a, $app, 'POST',
    $base . '/imports', $ofxPayload + ['previewHash' => $ofxReview['previewHash']], 201,
    static fn(array $v): bool => ($v['imported'] ?? null) === 2
        && ($v['skipped'] ?? null) === 0);
$t->checkModule('repeated OFX is idempotent', $a, $app, 'POST',
    $base . '/imports', $ofxPayload, 201,
    static fn(array $v): bool => ($v['imported'] ?? null) === 0
        && ($v['skipped'] ?? null) === 2);
$t->checkModule('OFX FITID collision with changed amount fails atomically',
    $a, $app, 'POST', $base . '/imports',
    ['bankAccountId'=>$bankId,'format'=>'ofx',
        'ofx'=>str_replace('-9.35', '-8.35', $ofx)], 409);
$t->checkModule('OFX currency mismatch denied', $a, $app, 'POST',
    $base . '/imports', ['bankAccountId'=>$bankId,'format'=>'ofx',
        'ofx'=>str_replace('<CURDEF>BRL', '<CURDEF>USD', $ofx)], 422);
$t->checkModule('OFX external entity rejected', $a, $app, 'POST',
    $base . '/imports', ['bankAccountId'=>$bankId,'format'=>'ofx',
        'ofx'=>'<!DOCTYPE OFX [<!ENTITY x SYSTEM "file:///etc/passwd">]>' . $ofx], 422);
$t->checkModule('OFX import cannot choose an unrelated account',
    $a, $app, 'POST', $base . '/imports',
    ['bankAccountId'=>9999999,'format'=>'ofx','ofx'=>$ofx], 404);
$t->checkModule('unrelated user cannot import OFX', $b, $app, 'POST',
    $base . '/imports', $ofxPayload, 404);
$t->checkModule('unknown bank format rejected', $a, $app, 'POST',
    $base . '/imports', ['bankAccountId'=>$bankId,'format'=>'qif','csv'=>$csv], 422);
// More than one page of earlier evidence must not hide the requested period.
$periodCsv = "id,date,amount,description\n";
for ($i = 0; $i < 51; ++$i) {
    $periodCsv .= "period-old-$tag-$i,2026-10-01,1.00,Synthetic older evidence\n";
}
$periodCsv .= "period-start-$tag,2026-12-01,2.00,Synthetic period start\n"
    . "period-end-$tag,2026-12-02,-3.00,Synthetic period end\n";
$t->checkModule('seed more than a page outside the statement period', $a, $app, 'POST',
    $base . '/imports', ['bankAccountId' => $bankId, 'csv' => $periodCsv], 201,
    static fn(array $v): bool => $v['imported'] === 53 && $v['skipped'] === 0);
$periodPath = $base . '/transactions?status=pending&bankAccountId=' . $bankId
    . '&from=2026-12-01&through=2026-12-02';
$period = $t->checkModule('inclusive statement dates filter before pagination', $a, $app,
    'GET', $periodPath, null, 200,
    static fn(array $v): bool => array_column($v['transactions'], 'external_id')
        === ["period-start-$tag", "period-end-$tag"]
        && array_column($v['transactions'], 'booking_date') === ['2026-12-01', '2026-12-02']
        && $v['nextAfterId'] === null);
$t->checkModule('date filter composes with the ID cursor', $a, $app, 'GET',
    $periodPath . '&afterId=' . $period['transactions'][0]['id'], null, 200,
    static fn(array $v): bool => array_column($v['transactions'], 'external_id') === ["period-end-$tag"]
        && $v['nextAfterId'] === null);
$t->checkModule('single-day statement period includes that day', $a, $app, 'GET',
    $base . '/transactions?from=2026-12-02&through=2026-12-02', null, 200,
    static fn(array $v): bool => array_column($v['transactions'], 'external_id') === ["period-end-$tag"]);
$t->checkModule('statement lower bound is independently optional', $a, $app, 'GET',
    $base . '/transactions?from=2026-12-01', null, 200,
    static fn(array $v): bool => array_column($v['transactions'], 'external_id')
        === ["period-start-$tag", "period-end-$tag"] && $v['nextAfterId'] === null);
$older = $t->checkModule('statement upper bound is independently optional', $a, $app, 'GET',
    $base . '/transactions?through=2026-10-01', null, 200,
    static fn(array $v): bool => count($v['transactions']) === 50 && $v['nextAfterId'] !== null
        && array_unique(array_column($v['transactions'], 'booking_date')) === ['2026-10-01']);
$t->checkModule('upper-bound statement pagination has no missing evidence', $a, $app, 'GET',
    $base . '/transactions?through=2026-10-01&afterId=' . $older['nextAfterId'], null, 200,
    static fn(array $v): bool => array_column($v['transactions'], 'external_id') === ["period-old-$tag-50"]
        && $v['nextAfterId'] === null);
$t->checkModule('invalid statement calendar date is rejected', $a, $app, 'GET',
    $base . '/transactions?from=2026-02-30', null, 422,
    static fn(array $v): bool => $v['error'] === 'invalid_date');
$t->checkModule('reversed statement period is rejected', $a, $app, 'GET',
    $base . '/transactions?from=2026-12-02&through=2026-12-01', null, 422,
    static fn(array $v): bool => $v['error'] === 'invalid_period');
$t->checkModule('period filter does not reveal another workspace', $b, $app,
    'GET', $periodPath, null, 404);

// Two confirmations of the very same new evidence must not silently
// reinterpret the second confirmation as a replay of a different state.
$race = ['bankAccountId' => $bankId, 'csv' => "id,date,amount,description\nrace-$tag,2026-11-22,1.23,Synthetic concurrent preview\n"];
$racePreview = $t->checkModule('preview racing confirmations', $a, $app, 'POST', $previewPath, $race, 200,
    static fn(array $v): bool => $v['ready'] === true && $v['counts']['new'] === 1
        && is_string($v['previewHash'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $v['previewHash']) === 1);
$race['previewHash'] = $racePreview['previewHash'];
[$raceA, $raceB] = $t->parallel(
    ['user' => $a, 'method' => 'POST', 'path' => $base . '/imports', 'data' => $race, 'module' => $app],
    ['user' => $a, 'method' => 'POST', 'path' => $base . '/imports', 'data' => $race, 'module' => $app],
);
$raceCodes = [$raceA['code'], $raceB['code']];
sort($raceCodes);
$t->record('only one confirmation succeeds for a new-row preview', $raceCodes === [201, 409],
    'codes ' . implode(',', $raceCodes));
$loser = $raceA['code'] === 409 ? $raceA : $raceB;
if (($loser['body']['error'] ?? null) === 'account_reference_busy') {
    // Both parallel requests have now completed. If reservation was busy,
    // prove the old fingerprint is rejected after the winner committed.
    $loser = $t->requestModule($a, $app, 'POST', $base . '/imports', $race);
}
$t->record('losing confirmation rejects the original stale fingerprint',
    $loser['code'] === 409 && ($loser['body']['error'] ?? null) === 'bank_import_preview_changed',
    'HTTP ' . $loser['code'], $loser['body']);
$t->checkModule('racing preview writes exactly one pending transaction', $a, $app, 'GET',
    $base . '/transactions?from=2026-11-22&through=2026-11-22', null, 200,
    static fn(array $v): bool => count($v['transactions']) === 1
        && $v['transactions'][0]['amount_minor'] === 123
        && $v['transactions'][0]['status'] === 'pending');
// fgetcsv skips vertical-tab/form-feed bytes before an opening quote; the
// bounded scanner must agree so a quoted comma stays inside one field.
$wsInput = ['bankAccountId' => $bankId, 'csv' => "id,date,amount,description\n"
    . "ws-vt-$tag,2026-11-26,4.00,\x0b\"Quoted, comma\"\n"
    . "ws-ff-$tag,2026-11-26,5.00,\x0c\"Second, comma\"\n"];
$wsPreview = $t->checkModule('whitespace before quoted field previews', $a, $app, 'POST', $previewPath,
    $wsInput, 200, static fn(array $v): bool => $v['ready'] === true && $v['counts']['new'] === 2);
$t->checkModule('whitespace before quoted field imports', $a, $app, 'POST', $base . '/imports',
    $wsInput + ['previewHash' => $wsPreview['previewHash']], 201,
    static fn(array $v): bool => $v['imported'] === 2);
// fgetcsv also skips CR/LF (isspace) before an opening quote.
$crInput = ['bankAccountId' => $bankId, 'csv' => "id,date,amount,description\n"
    . "ws-cr-$tag,2026-11-27,1.00,\r\"Fee, \"\n"];
$crPreview = $t->checkModule('carriage return before quoted field previews', $a, $app, 'POST', $previewPath,
    $crInput, 200, static fn(array $v): bool => $v['ready'] === true && $v['counts']['new'] === 1);
$t->checkModule('carriage return before quoted field imports', $a, $app, 'POST', $base . '/imports',
    $crInput + ['previewHash' => $crPreview['previewHash']], 201,
    static fn(array $v): bool => $v['imported'] === 1);
// Nextcloud normally creates binary-collated identifiers. Also exercise
// alternate spellings without assuming what the installed DB considers equal.
$aliasOriginal = ['bankAccountId' => $bankId,
    'csv' => "id,date,amount,description\nalias-$tag,2026-11-23,2.00,Opaque identifier\n"];
$t->checkModule('seed original opaque identifier', $a, $app, 'POST', $base . '/imports', $aliasOriginal, 201,
    static fn(array $v): bool => $v['imported'] === 1);
$alias = array_replace($aliasOriginal, ['csv' => str_replace('alias-', 'ALIAS-', $aliasOriginal['csv'])]);
$aliasPreview = $t->checkModule('alternate spelling has a ready preview', $a, $app, 'POST', $previewPath,
    $alias, 200, static fn(array $v): bool => $v['ready'] === true
        && in_array($v['rows'][0]['classification'], ['new', 'replayed'], true));
// This script runs over HTTP only and has no Nextcloud bootstrap, so it cannot
// query the installed database. The expectation is therefore declared
// independently of the preview: CI states the installed identifier equality
// (LF_STATEMENT_ID_EQUALITY=binary|case-insensitive; default binary, which is
// what Nextcloud creates). The preview, confirmation and legacy import must
// all agree with that declaration, so a wrong "replayed" classification fails.
$declaredEquality = getenv('LF_STATEMENT_ID_EQUALITY') ?: 'binary';
$t->record('declared identifier equality is a known setting',
    in_array($declaredEquality, ['binary', 'case-insensitive'], true), $declaredEquality);
$expectedNew = $declaredEquality === 'case-insensitive' ? 0 : 1;
$t->record('preview classification matches declared identifier equality',
    $aliasPreview['rows'][0]['classification'] === ($expectedNew ? 'new' : 'replayed'),
    'classification ' . $aliasPreview['rows'][0]['classification']);
$t->checkModule('confirmation agrees with database identifier equality', $a, $app, 'POST', $base . '/imports',
    $alias + ['previewHash' => $aliasPreview['previewHash']], 201,
    static fn(array $v): bool => $v['imported'] === $expectedNew && $v['skipped'] === 1 - $expectedNew);
$t->checkModule('legacy import agrees with confirmed identifier equality', $a, $app, 'POST', $base . '/imports',
    $alias, 201, static fn(array $v): bool => $v['imported'] === 0 && $v['skipped'] === 1);
// Both aliases start absent and lie in different bounded lookup batches.
$within = "id,date,amount,description\nwithin-$tag,2026-11-24,3.00,Opaque alias\n";
for ($i = 0; $i < 100; ++$i) {
    $within .= "filler-$tag-$i,2026-11-24,1.00,Independent row\n";
}
$within .= "WITHIN-$tag,2026-11-24,3.00,Opaque alias\n";
$withinInput = ['bankAccountId' => $bankId, 'csv' => $within];
$withinPreview = $t->checkModule('absent aliases across batches follow installed identifier equality', $a, $app, 'POST',
    $previewPath, $withinInput, 200, static fn(array $v): bool => $v['ready']
        && $v['counts'] === ['new' => 101 + $expectedNew, 'replayed' => 1 - $expectedNew, 'conflicting' => 0]
        && $v['rows'][101]['classification'] === ($expectedNew ? 'new' : 'replayed'));
$t->checkModule('cross-batch preview confirmation imports exactly its classified rows', $a, $app, 'POST',
    $base . '/imports', $withinInput + ['previewHash' => $withinPreview['previewHash']], 201,
    static fn(array $v): bool => $v['imported'] === 101 + $expectedNew && $v['skipped'] === 1 - $expectedNew);
$t->checkModule('same cross-batch upload now replays all rows', $a, $app, 'POST', $base . '/imports', $withinInput, 201,
    static fn(array $v): bool => $v['imported'] === 0 && $v['skipped'] === 102);
$different = ['bankAccountId' => $bankId, 'csv' => "id,date,amount,description\n"
    . "conflict-alias-$tag,2026-11-25,1.00,Same description\nCONFLICT-ALIAS-$tag,2026-11-25,2.00,Same description\n"];
$t->checkModule('different evidence under equivalent absent IDs is diagnosed before confirmation', $a, $app, 'POST',
    $previewPath, $different, 200, static fn(array $v): bool => $expectedNew
        ? $v['ready'] && $v['counts']['new'] === 2
        : !$v['ready'] && $v['previewHash'] === null && $v['rows'][1]['classification'] === 'conflicting');
// Stored-precision contract: BRL keeps exactly two decimals, extra scale and
// overflow are rejected, and evidence never creates a posting.
$scaleDayPath = $base . '/transactions?from=2026-11-26&through=2026-11-26';
$scaleDayBefore = $t->checkModule('capture existing statement rows for the scale day', $a, $app, 'GET',
    $scaleDayPath, null, 200, static fn(array $v): bool => is_array($v['transactions']));
$scaleCsv = static fn(string $amount): array => ['bankAccountId' => $bankId,
    'csv' => "id,date,amount,description\nscale-$tag,2026-11-26,$amount,Synthetic scale row\n"];
$t->checkModule('preview exposes reviewed currency precision', $a, $app, 'POST', $previewPath,
    $scaleCsv('12.34'), 200, static fn(array $v): bool => $v['ready'] === true
        && $v['currency'] === 'BRL' && $v['currencyPrecision'] === 2
        && array_column($v['rows'], 'amountMinor') === [1234] && $v['postingCreated'] === false);
$t->checkModule('three-decimal CSV amount is rejected for a two-decimal account', $a, $app, 'POST',
    $previewPath, $scaleCsv('12.345'), 200, static fn(array $v): bool => !$v['ready']
        && $v['previewHash'] === null && $v['fileError']['code'] === 'invalid_csv_amount');
$t->checkModule('three-decimal CSV amount cannot be imported directly', $a, $app, 'POST',
    $base . '/imports', $scaleCsv('12.345'), 422,
    static fn(array $v): bool => $v['error'] === 'invalid_csv_amount');
$t->checkModule('overflowing CSV amount is rejected', $a, $app, 'POST', $previewPath,
    $scaleCsv('100000000000.00'), 200, static fn(array $v): bool => !$v['ready']
        && $v['fileError']['code'] === 'invalid_csv_amount');
$t->checkModule('three-decimal OFX amount is rejected for a two-decimal account', $a, $app, 'POST',
    $previewPath, array_replace($ofxPayload, ['ofx' => str_replace('-9.35', '-9.355', $ofx)]), 200,
    static fn(array $v): bool => !$v['ready'] && $v['fileError']['code'] === 'invalid_ofx_amount');
$t->checkModule('zero-scale OFX currency cannot be applied to a two-decimal account', $a, $app, 'POST',
    $previewPath, array_replace($ofxPayload, ['ofx' => str_replace('<CURDEF>BRL', '<CURDEF>JPY', $ofx)]), 200,
    static fn(array $v): bool => !$v['ready'] && $v['fileError']['classification'] === 'unsupported'
        && $v['fileError']['code'] === 'bank_import_currency_mismatch');
$t->checkModule('scale previews added no statement rows', $a, $app, 'GET', $scaleDayPath, null, 200,
    static fn(array $v): bool => $v['transactions'] === $scaleDayBefore['transactions']
        && count($v['transactions']) >= 1);
$assertLedgerUnchanged('scale validation does not post');

// Transfer contract over HTTP: same-currency exact minor units are staged as
// pending evidence, overflow and currency mismatch are refused, and nothing posts.
$xt = substr($tag, 0, 10);
$xferSource = 'xfer-' . $xt;
$xferAccounts = json_encode([
    'format' => 'librefinance.normalized.v1',
    'source' => ['system' => 'generic', 'companyId' => $xferSource],
    'contacts' => [], 'categories' => [],
    'accounts' => [
        ['sourceId' => 'xfer-from', 'code' => 'XFA_' . $xt, 'name' => 'Synthetic transfer origin',
            'kind' => 'bank', 'currency' => 'BRL', 'openingBalanceMinor' => 0,
            'currentBalanceMinor' => 0, 'balanceAsOf' => '2026-11-20', 'bankName' => 'Synthetic Bank',
            'number' => '00009999-01', 'enabled' => true],
        ['sourceId' => 'xfer-to', 'code' => 'XFB_' . $xt, 'name' => 'Synthetic transfer destination',
            'kind' => 'bank', 'currency' => 'BRL', 'openingBalanceMinor' => 0,
            'currentBalanceMinor' => 0, 'balanceAsOf' => '2026-11-20', 'bankName' => 'Synthetic Bank',
            'number' => '00009999-02', 'enabled' => true],
    ],
], JSON_THROW_ON_ERROR);
$xferAccountPreview = $t->checkModule('transfer accounts preview', $a, 'librefinance', 'POST',
    $base . '/preview', ['exportJson' => $xferAccounts], 200,
    static fn(array $v): bool => $v['ready'] === true && $v['counts']['new'] === 2);
$t->checkModule('transfer accounts imported', $a, 'librefinance', 'POST', $base . '/import',
    ['exportJson' => $xferAccounts, 'previewHash' => $xferAccountPreview['previewHash'], 'confirmed' => true],
    200, static fn(array $v): bool => $v['created'] === 2);
$xferLedgerBefore = $ledgerSnapshot();
$xferBalancesBefore = $balanceSnapshot();
$xferRow = ['sourceId' => 'xfer-1', 'fromAccountSourceId' => 'xfer-from', 'toAccountSourceId' => 'xfer-to',
    'bookingDate' => '2026-11-20', 'amountMinor' => 123456, 'currency' => 'BRL',
    'description' => 'Synthetic same-currency transfer'];
$xferBatch = static fn(array $rows): string => json_encode([
    'format' => 'librefinance.transfers.v1',
    'source' => ['system' => 'generic', 'companyId' => $xferSource],
    'transfers' => $rows,
], JSON_THROW_ON_ERROR);
$xferPreview = $t->checkModule('same-currency transfer preview is ready and non-posting', $a, 'librefinance',
    'POST', $base . '/transfer-preview', ['exportJson' => $xferBatch([$xferRow])], 200,
    static fn(array $v): bool => $v['ready'] === true && $v['counts']['new'] === 1
        && $v['statementLegsCreated'] === 0 && $v['ledgerEntriesPosted'] === 0);
$t->checkModule('overflowing transfer amount is refused', $a, 'librefinance', 'POST',
    $base . '/transfer-preview', ['exportJson' => $xferBatch([array_replace($xferRow, ['amountMinor' => 9000000000001])])], 422);
$t->checkModule('maximum transfer amount is accepted exactly', $a, 'librefinance', 'POST',
    $base . '/transfer-preview', ['exportJson' => $xferBatch([array_replace($xferRow, ['amountMinor' => 9000000000000])])], 200,
    static fn(array $v): bool => $v['ready'] === true);
$t->checkModule('transfer currency mismatch is a visible conflict', $a, 'librefinance', 'POST',
    $base . '/transfer-preview', ['exportJson' => $xferBatch([array_replace($xferRow, ['currency' => 'KWD'])])], 200,
    static fn(array $v): bool => $v['ready'] === false
        && $v['issues'][0]['reason'] === 'transfer_currency_mismatch');
$t->checkModule('transfer evidence staged exactly as pending', $a, 'librefinance', 'POST',
    $base . '/transfer-import', ['exportJson' => $xferBatch([$xferRow]),
        'previewHash' => $xferPreview['previewHash'], 'confirmed' => true], 200,
    static fn(array $v): bool => $v['created'] === 1 && $v['ledgerEntriesPosted'] === 0
        && $v['statementLegsCreated'] === 0);
$t->checkModule('native transfer keeps exact minor units and pending status', $a, $app, 'GET',
    $base . '/transfers', null, 200, static fn(array $v): bool => count($v['transfers']) === 1
        && $v['transfers'][0]['amountMinor'] === 123456 && $v['transfers'][0]['currency'] === 'BRL'
        && $v['transfers'][0]['status'] === 'pending_source_match');
$t->checkModule('transfer replay creates no duplicate', $a, 'librefinance', 'POST',
    $base . '/transfer-import', ['exportJson' => $xferBatch([$xferRow]),
        'previewHash' => $xferPreview['previewHash'], 'confirmed' => true], 200,
    static fn(array $v): bool => $v['created'] === 0 && $v['skipped'] === 1);
$t->checkModule('outsider cannot stage a transfer', $b, 'librefinance', 'POST',
    $base . '/transfer-preview', ['exportJson' => $xferBatch([$xferRow])], 404);
$t->record('transfer staging posts no journal or balance',
    $ledgerSnapshot() === $xferLedgerBefore && $balanceSnapshot() === $xferBalancesBefore,
    'exact journals and balances unchanged');

// Zero- and three-decimal synthetic bank accounts. No HTTP route may create a
// non-BRL account (that would activate foreign-currency books), so these two
// fixtures are inserted in-process exactly like the typed-journal fixtures; the
// statement cases below still run over real HTTP and the transfer cases call the
// real BankTransferApi with a real authenticated session.
$scaleDb = \OC::$server->get(\OCP\IDBConnection::class);
$scaleWriter = \OC::$server->get(\OCA\LibreFinance\Service\WriteService::class);
$scaleSession = \OC::$server->get(\OCP\IUserSession::class);
$scaleSession->setUser(\OC::$server->get(\OCP\IUserManager::class)->get($a));
$mkBank = static function (string $code, string $currency) use ($scaleWriter, $scaleDb, $spaceId): int {
    $scaleWriter->insert('lf_accounts', ['space_id' => $spaceId, 'code' => $code,
        'name' => 'Synthetic ' . $currency . ' bank ' . $code, 'class' => 'asset',
        'currency' => $currency, 'is_bank' => 1, 'active' => 1]);
    return (int)$scaleDb->lastInsertId('*PREFIX*lf_accounts');
};
$scaleAccounts = ['JPY' => [$mkBank('BJ1', 'JPY'), $mkBank('BJ2', 'JPY')],
    'KWD' => [$mkBank('BK1', 'KWD'), $mkBank('BK2', 'KWD')]];
$unknownScaleAccount = $mkBank('BU1', 'XXX');
$scaleLedgerBefore = $ledgerSnapshot();
$scaleBalancesBefore = $balanceSnapshot();
$stmt = static fn(int $account, string $amount, string $id): array => ['bankAccountId' => $account,
    'csv' => "id,date,amount,description\n$id-$tag,2026-11-29,$amount,Synthetic scale row\n"];
$t->checkModule('unsupported historical account has null precision, no preview or rows', $a, $app, 'POST',
    $previewPath, $stmt($unknownScaleAccount, '1', 'unknown-scale'), 200,
    static fn(array $v): bool => $v['currency'] === 'XXX' && array_key_exists('currencyPrecision', $v)
        && $v['currencyPrecision'] === null && $v['ready'] === false && $v['previewHash'] === null
        && $v['counts'] === null && $v['rows'] === [] && $v['fileError']['code'] === 'unsupported_currency'
        && $v['postingCreated'] === false);
$t->checkModule('unsupported historical account cannot import statement directly', $a, $app, 'POST',
    $base . '/imports', $stmt($unknownScaleAccount, '1', 'unknown-scale'), 422,
    static fn(array $v): bool => $v['error'] === 'unsupported_currency');
foreach (['JPY' => [0, '1234', 1234, '-500', -500, '12.5'], 'KWD' => [3, '12.345', 12345, '-0.5', -500, '12.3456']]
    as $currency => [$precision, $good, $goodMinor, $negative, $negativeMinor, $bad]) {
    $account = $scaleAccounts[$currency][0];
    $csvPreview = $t->checkModule($currency . ' CSV preview uses stored precision ' . $precision, $a, $app, 'POST',
        $previewPath, $stmt($account, $good, 'p'), 200, static fn(array $v): bool => $v['ready'] === true
            && $v['currency'] === $currency && $v['currencyPrecision'] === $precision
            && array_column($v['rows'], 'amountMinor') === [$goodMinor] && $v['postingCreated'] === false);
    $t->checkModule($currency . ' CSV negative amount is exact signed minor units', $a, $app, 'POST', $previewPath,
        $stmt($account, $negative, 'n'), 200, static fn(array $v): bool => $v['ready'] === true
            && array_column($v['rows'], 'amountMinor') === [$negativeMinor]);
    $t->checkModule($currency . ' CSV scale violation is rejected', $a, $app, 'POST', $previewPath,
        $stmt($account, $bad, 'b'), 200, static fn(array $v): bool => !$v['ready']
            && $v['previewHash'] === null && $v['fileError']['code'] === 'invalid_csv_amount');
    $t->checkModule($currency . ' CSV scale violation cannot be imported directly', $a, $app, 'POST',
        $base . '/imports', $stmt($account, $bad, 'b'), 422,
        static fn(array $v): bool => $v['error'] === 'invalid_csv_amount');
    $t->checkModule($currency . ' CSV overflow is rejected', $a, $app, 'POST', $previewPath,
        $stmt($account, $currency === 'JPY' ? '9000000000001' : '9000000000.001', 'o'), 200,
        static fn(array $v): bool => !$v['ready'] && $v['fileError']['code'] === 'invalid_csv_amount');
    // Whole-unit amounts parse at every scale, so only the currency can differ.
    $scaleOfx = str_replace(['-9.35', '15.50'], ['-935', '1550'], $ofx);
    $t->checkModule($currency . ' OFX currency from another scale is a mismatch', $a, $app, 'POST', $previewPath,
        ['bankAccountId' => $account, 'format' => 'ofx',
            'ofx' => str_replace('<CURDEF>BRL', '<CURDEF>' . ($currency === 'JPY' ? 'KWD' : 'JPY'), $scaleOfx)], 200,
        static fn(array $v): bool => !$v['ready'] && $v['fileError']['code'] === 'bank_import_currency_mismatch');
    $t->checkModule($currency . ' BRL OFX cannot be applied to this account', $a, $app, 'POST', $previewPath,
        ['bankAccountId' => $account, 'format' => 'ofx', 'ofx' => $scaleOfx], 200,
        static fn(array $v): bool => !$v['ready'] && $v['fileError']['code'] === 'bank_import_currency_mismatch');
    $t->checkModule($currency . ' CSV import stores exact minor units as pending evidence', $a, $app, 'POST',
        $base . '/imports', $stmt($account, $good, 'p') + ['previewHash' => $csvPreview['previewHash']], 201,
        static fn(array $v): bool => $v['imported'] === 1 && $v['currency'] === $currency);
    $t->checkModule($currency . ' CSV replay creates no duplicate', $a, $app, 'POST', $base . '/imports',
        $stmt($account, $good, 'p'), 201, static fn(array $v): bool => $v['imported'] === 0 && $v['skipped'] === 1);
    $t->checkModule($currency . ' statement row is exact and pending', $a, $app, 'GET',
        $base . '/transactions?bankAccountId=' . $account, null, 200, static fn(array $v): bool =>
            count($v['transactions']) === 1 && $v['transactions'][0]['amount_minor'] === $goodMinor
            && $v['transactions'][0]['status'] === 'pending');
    $t->checkModule($currency . ' outsider cannot preview evidence', $b, $app, 'POST', $previewPath,
        $stmt($account, $good, 'p'), 404);
}
$t->record('non-BRL statement evidence posts no journal or balance',
    $ledgerSnapshot() === $scaleLedgerBefore && $balanceSnapshot() === $scaleBalancesBefore,
    'exact journals and balances unchanged');

// Same-currency transfers through the native transfer contract at each scale.
$transferApi = \OC::$server->get(\OCA\LibreFinance\PublicAPI\BankTransferApi::class);
$xferEvent = static fn(string $label, int $from, int $to, int $minor, string $currency): array => [
    'externalId' => 'lfmt:' . hash('sha256', $label . $tag), 'fromAccountId' => $from, 'toAccountId' => $to,
    'bookingDate' => '2026-11-29', 'amountMinor' => $minor, 'currency' => $currency,
    'description' => 'Synthetic ' . $currency . ' transfer'];
$refusal = static function (callable $call): ?string {
    try {
        $call();
        return null;
    } catch (\DomainException $e) {
        return $e->getMessage();
    }
};
$stage = static function (array $rows) use ($transferApi, $scaleDb, $spaceId): array {
    $scaleDb->beginTransaction();
    try {
        $created = $transferApi->appendPending($spaceId, $rows);
        $scaleDb->commit();
        return $created;
    } catch (\Throwable $e) {
        $scaleDb->rollBack();
        throw $e;
    }
};
foreach (['JPY' => [0, 1234567], 'KWD' => [3, 1234567]] as $currency => [$precision, $minor]) {
    [$from, $to] = $scaleAccounts[$currency];
    $event = $xferEvent('ok-' . $currency, $from, $to, $minor, $currency);
    $t->record($currency . ' transfer uses a reviewed ' . $precision . '-decimal currency',
        $refusal(static fn() => $transferApi->inspect($spaceId, [$event])) === null, 'validated');
    $created = $stage([$event]);
    $stored = $transferApi->inspect($spaceId, [$event])[$event['externalId']] ?? null;
    $t->record($currency . ' transfer evidence keeps exact minor units and pending status',
        count($created) === 1 && $stored !== null && $stored['amountMinor'] === $minor
        && $stored['currency'] === $currency && $stored['status'] === 'pending_source_match'
        && $stored['fromAccountId'] === $from && $stored['toAccountId'] === $to,
        'pending_source_match', $stored ?? []);
    $t->record($currency . ' transfer replay is a collision, not a duplicate',
        $refusal(static fn() => $stage([$event])) === 'transfer_import_collision', 'collision');
    $t->record($currency . ' transfer overflow is refused',
        $refusal(static fn() => $transferApi->inspect($spaceId,
            [$xferEvent('big-' . $currency, $from, $to, 9000000000001, $currency)])) === 'invalid_transfer', 'invalid_transfer');
    $t->record($currency . ' transfer maximum is accepted exactly',
        $refusal(static fn() => $transferApi->inspect($spaceId,
            [$xferEvent('max-' . $currency, $from, $to, 9000000000000, $currency)])) === null, 'accepted');
    $other = $currency === 'JPY' ? 'KWD' : 'JPY';
    $t->record($currency . ' transfer row currency mismatching its accounts is refused',
        $refusal(static fn() => $transferApi->inspect($spaceId,
            [$xferEvent('mm-' . $currency, $from, $to, $minor, $other)])) === 'transfer_currency_mismatch', 'mismatch');
    $t->record($currency . ' transfer between different currencies is refused (no FX)',
        $refusal(static fn() => $transferApi->inspect($spaceId,
            [$xferEvent('fx-' . $currency, $from, $scaleAccounts[$other][0], $minor, $currency)]))
            === 'transfer_currency_mismatch', 'mismatch');
    $t->record($currency . ' unsupported currency never defaults to two decimals',
        $refusal(static fn() => $transferApi->inspect($spaceId,
            [$xferEvent('un-' . $currency, $from, $to, $minor, 'XXX')])) === 'transfer_currency_mismatch', 'refused');
}
$t->checkModule('non-BRL transfers list exact minor units, never posted', $a, $app, 'GET', $base . '/transfers',
    null, 200, static fn(array $v): bool => count(array_filter($v['transfers'],
        static fn(array $r): bool => $r['amountMinor'] === 1234567 && $r['ledgerEntriesPosted'] === 0
            && $r['statementLegsCreated'] === 0 && $r['status'] === 'pending_source_match')) === 2);
$t->record('non-BRL transfer staging posts no journal or balance',
    $ledgerSnapshot() === $scaleLedgerBefore && $balanceSnapshot() === $scaleBalancesBefore,
    'exact journals and balances unchanged');

// ---- Preserved statement sources, corrections and verified derived export (#190) ----
$srcSpace = $t->check('source space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic source space', 'kind' => 'personal', 'currency' => 'BRL'], 201);
$sid = (int)$srcSpace['id'];
$sbase = '/spaces/' . $sid;
$srcChart = $t->check('source space accounts', $a, 'GET', $sbase . '/accounts', null, 200);
$srcBank = 0;
$srcOther = 0;
foreach ($srcChart['accounts'] as $account) {
    if ($account['code'] === '1000') {
        $srcBank = (int)$account['id'];
    }
    if ($account['code'] === '4000') {
        $srcOther = (int)$account['id'];
    }
}
$srcDb = \OC::$server->get(\OCP\IDBConnection::class);
$countRows = static function (string $table) use ($srcDb, $sid): int {
    $q = $srcDb->getQueryBuilder();
    return (int)$q->select($q->func()->count('*'))->from($table)
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($sid, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
        ->executeQuery()->fetchOne();
};
$srcLedger = static fn(): array => [
    $t->check('source ledger snapshot', $a, 'GET', $sbase . '/journals', null, 200),
    $t->check('source balance snapshot', $a, 'GET', $sbase . '/accounts', null, 200),
];
$srcQuery = 'bankAccountId=' . $srcBank . '&from=2026-11-01&through=2026-11-30';
$rawExport = static fn(string $user, string $query, int $inSpace = 0): array => $t->requestImage($user,
    '/spaces/' . ($inSpace ?: $sid) . '/transactions/export?' . $query);
$putSource = static function (string $user, string $label, string $bytes) use ($t, $tag): int {
    $name = 'lf-bank-src-' . $tag . '-' . $label . '.csv';
    $put = $t->davPut($user, $name, $bytes, null, true);
    $t->record('synthetic statement file ' . $label . ' created', in_array($put['code'], [201, 204], true), 'HTTP ' . $put['code']);
    return $t->davFileId($user, $name);
};
$srcCsv = "id,date,amount,description\nsrc-a-$tag,2026-11-20,-12.34,Synthetic source A\n"
    . "src-b-$tag,2026-11-21,25.67,Synthetic source B\n";
$srcHash = hash('sha256', $srcCsv);
$srcFile = $putSource($a, 'orig', $srcCsv);
$wrongFile = $putSource($a, 'wrong', $srcCsv . "# different bytes\n");
$foreignFile = $putSource($b, 'foreign', $srcCsv);
$srcImport = ['bankAccountId' => $srcBank, 'csv' => $srcCsv];
$srcPreview = $t->checkModule('source CSV preview', $a, $app, 'POST', $sbase . '/imports/preview', $srcImport, 200,
    static fn(array $v): bool => $v['ready'] === true && strlen((string)$v['previewHash']) === 64);
$srcLedgerBefore = $srcLedger();

// Failures roll back everything: no row, source or evidence link survives.
$assertNothingPersisted = static function (string $label) use ($t, $countRows, $a, $app, $sbase): void {
    $t->checkModule($label . ': no statement row', $a, $app, 'GET', $sbase . '/transactions', null, 200,
        static fn(array $v): bool => $v['transactions'] === [] && $v['sources'] === []);
    $t->record($label . ': no source or evidence link',
        $countRows('lfb_statement_sources') === 0 && $countRows('lf_evidence') === 0, 'rolled back');
};
$t->checkModule('preservation requires the reviewed preview fingerprint', $a, $app, 'POST', $sbase . '/imports',
    $srcImport + ['sourceFileId' => $srcFile], 422,
    static fn(array $v): bool => $v === ['error' => 'bank_import_preview_required']);
$t->checkModule('a file whose bytes differ from the submitted statement is refused', $a, $app, 'POST',
    $sbase . '/imports', $srcImport + ['previewHash' => $srcPreview['previewHash'], 'sourceFileId' => $wrongFile], 422,
    static fn(array $v): bool => $v === ['error' => 'source_hash_mismatch']);
$assertNothingPersisted('hash mismatch rolls back');
$t->checkModule('an absent Nextcloud file fails the evidence link', $a, $app, 'POST', $sbase . '/imports',
    $srcImport + ['previewHash' => $srcPreview['previewHash'], 'sourceFileId' => 2147480000], 404,
    static fn(array $v): bool => $v === ['error' => 'file_not_found']);
$t->checkModule('another user\'s unshared file cannot be linked', $a, $app, 'POST', $sbase . '/imports',
    $srcImport + ['previewHash' => $srcPreview['previewHash'], 'sourceFileId' => $foreignFile], 404,
    static fn(array $v): bool => $v === ['error' => 'file_not_found']);
$assertNothingPersisted('evidence link failure rolls back');
$t->checkModule('a correction of an unknown source is refused', $a, $app, 'POST', $sbase . '/imports',
    $srcImport + ['previewHash' => $srcPreview['previewHash'], 'sourceFileId' => $srcFile,
        'supersedesSourceId' => 'srcunknown'], 404, static fn(array $v): bool => $v === ['error' => 'source_not_found']);
$assertNothingPersisted('unknown superseded source rolls back');
$t->checkModule('B outsider cannot preserve a source into this space', $b, $app, 'POST', $sbase . '/imports',
    $srcImport + ['previewHash' => $srcPreview['previewHash'], 'sourceFileId' => $srcFile], 404);

// A legitimate preserved import records the immutable hash of the exact bytes.
$original = $t->checkModule('preserved import links the original evidence', $a, $app, 'POST', $sbase . '/imports',
    $srcImport + ['previewHash' => $srcPreview['previewHash'], 'sourceFileId' => $srcFile], 201,
    static fn(array $v): bool => $v['imported'] === 2 && $v['sourceKind'] === 'original'
        && $v['sourceSha256'] === $srcHash && preg_match('/\Asrc[0-9a-f]{32}\z/', $v['sourceId']) === 1);
$t->record('one source row and one evidence link exist',
    $countRows('lfb_statement_sources') === 1 && $countRows('lf_evidence') === 1, 'counted');
$t->checkModule('rows report the preserved original and its hash', $a, $app, 'GET', $sbase . '/transactions', null, 200,
    static fn(array $v): bool => array_unique(array_column($v['transactions'], 'source_status')) === ['preserved']
        && array_unique(array_column($v['transactions'], 'source_id')) === [$original['sourceId']]
        && count($v['sources']) === 1 && $v['sources'][0]['sha256'] === $srcHash
        && $v['sources'][0]['kind'] === 'original' && $v['sources'][0]['supersedesSourceId'] === null
        && $v['sources'][0]['rowCount'] === 2);

// Verified derived export round-trips through the existing parser.
$verified = $rawExport($a, $srcQuery . '&requireVerified=1');
$t->record('verified export is downloadable', $verified['code'] === 200
    && str_contains($verified['contentType'], 'application/x-ofx'), 'HTTP ' . $verified['code']);
$parsed = \OCA\LibreFinance\Domain\Banking\OfxStatementParser::parse($verified['body'], 2, 'BRL');
$t->record('export round-trips exact IDs, signed amounts and dates',
    $parsed['rows'] === [
        ['id' => 'src-a-' . $tag, 'date' => '2026-11-20', 'amount_minor' => -1234, 'description' => 'Synthetic source A'],
        ['id' => 'src-b-' . $tag, 'date' => '2026-11-21', 'amount_minor' => 2567, 'description' => 'Synthetic source B'],
    ] && $parsed['currency'] === 'BRL', 'exact rows');
$t->record('unknown checkpoints stay absent and no bank identity is invented',
    $parsed['ledgerBalance'] === null && $parsed['availableBalance'] === null
    && !preg_match('/BANKID|ACCTID|LEDGERBAL|AVAILBAL|<FI>|<ORG>/', $verified['body']), 'absent');
$t->record('export carries the original hash, version zero and the derived marker',
    str_contains($verified['body'], 'original-sha256=' . $srcHash . '; correction-version=0')
    && str_contains($verified['body'], 'source=' . $original['sourceId'])
    && str_contains($verified['body'], 'not issued by a bank')
    && str_contains($verified['body'], 'source-status=preserved'), 'provenance');
$t->record('export never changes posting, reconciliation or balances', $srcLedger() === $srcLedgerBefore,
    'exact journals and accounts');
$t->checkModule('export left every row pending', $a, $app, 'GET', $sbase . '/transactions', null, 200,
    static fn(array $v): bool => array_unique(array_column($v['transactions'], 'status')) === ['pending']);

// A correction is a new derivative source; the original is never overwritten.
$fixedCsv = $srcCsv . "src-c-$tag,2026-11-22,1.00,Synthetic corrected addition\n";
$fixedFile = $putSource($a, 'fix', $fixedCsv);
$fixedImport = ['bankAccountId' => $srcBank, 'csv' => $fixedCsv];
$fixedPreview = $t->checkModule('correction preview', $a, $app, 'POST', $sbase . '/imports/preview', $fixedImport, 200,
    static fn(array $v): bool => $v['ready'] === true && $v['counts'] === ['new' => 1, 'replayed' => 2, 'conflicting' => 0]);
$correction = $t->checkModule('correction links a derivative of the original', $a, $app, 'POST', $sbase . '/imports',
    $fixedImport + ['previewHash' => $fixedPreview['previewHash'], 'sourceFileId' => $fixedFile,
        'supersedesSourceId' => $original['sourceId']], 201,
    static fn(array $v): bool => $v['sourceKind'] === 'correction' && $v['imported'] === 1 && $v['skipped'] === 2
        && $v['sourceSha256'] === hash('sha256', $fixedCsv));
$t->record('original source and its evidence are untouched',
    $countRows('lfb_statement_sources') === 2 && $countRows('lf_evidence') === 2, 'two sources');
$corrected = $rawExport($a, $srcQuery . '&requireVerified=1&correctionSourceId=' . $correction['sourceId']);
$t->record('correction export carries version one and the ORIGINAL hash', $corrected['code'] === 200
    && str_contains($corrected['body'], 'source=' . $correction['sourceId'] . '; original-sha256=' . $srcHash
        . '; correction-version=1')
    && str_contains($corrected['body'], 'source=' . $original['sourceId'] . '; original-sha256=' . $srcHash
        . '; correction-version=0')
    && count(\OCA\LibreFinance\Domain\Banking\OfxStatementParser::parse($corrected['body'], 2, 'BRL')['rows']) === 3,
    'HTTP ' . $corrected['code']);
$t->record('correction and export leave posting and reconciliation unchanged', $srcLedger() === $srcLedgerBefore,
    'exact journals and accounts');
// A selected source must own an exported row: only the correction owns 2026-11-22.
$dayQuery = 'bankAccountId=' . $srcBank . '&from=2026-11-22&through=2026-11-22';
$foreignSelection = $rawExport($a, $dayQuery . '&correctionSourceId=' . $original['sourceId']);
$t->record('a selected source owning no exported row is refused',
    $foreignSelection['code'] === 422
    && json_decode($foreignSelection['body'], true) === ['error' => 'source_not_in_scope'],
    'HTTP ' . $foreignSelection['code']);
$ownSelection = $rawExport($a, $dayQuery . '&correctionSourceId=' . $correction['sourceId']);
$t->record('the control: a source owning the exported row is accepted', $ownSelection['code'] === 200
    && str_contains($ownSelection['body'], 'source=' . $correction['sourceId'])
    && !str_contains($ownSelection['body'], 'source=' . $original['sourceId'] . ';')
    , 'HTTP ' . $ownSelection['code']);
$unknownCorrection = $rawExport($a, $srcQuery . '&correctionSourceId=srcunknown');
$t->record('unknown correction source is refused with a stable code',
    $unknownCorrection['code'] === 404 && json_decode($unknownCorrection['body'], true) === ['error' => 'source_not_found'],
    'HTTP ' . $unknownCorrection['code']);

// Denials: another workspace, non-bank account, disabled module, missing capability.
$crossSpace = $rawExport($a, $srcQuery, $spaceId);
$t->record('another workspace cannot export this account', $crossSpace['code'] === 404
    && json_decode($crossSpace['body'], true) === ['error' => 'bank_account_not_found'], 'HTTP ' . $crossSpace['code']);
$crossCorrection = $rawExport($a, 'bankAccountId=' . $bankId . '&from=2026-11-01&through=2026-11-30&correctionSourceId='
    . $correction['sourceId'], $spaceId);
$t->record('a source of another workspace or account is never resolved', $crossCorrection['code'] === 404, 'HTTP ' . $crossCorrection['code']);
$outsider = $rawExport($b, $srcQuery);
$t->record('outsider denied direct export', $outsider['code'] === 404, 'HTTP ' . $outsider['code']);
$nonBank = $rawExport($a, 'bankAccountId=' . $srcOther . '&from=2026-11-01&through=2026-11-30');
$t->record('non-bank account cannot be exported', $nonBank['code'] === 404, 'HTTP ' . $nonBank['code']);
$t->check('disable bank extension for source space', $a, 'PUT', $sbase . '/modules/' . $app, ['enabled' => false], 200);
$disabled = $rawExport($a, $srcQuery);
$t->record('disabled bank module denies the export', $disabled['code'] === 403
    && json_decode($disabled['body'], true) === ['error' => 'module_disabled'], 'HTTP ' . $disabled['code']);
$t->check('reactivate bank extension for source space', $a, 'PUT', $sbase . '/modules/' . $app, ['enabled' => true], 200);
$t->check('grant B viewer in source space', $a, 'POST', $sbase . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$viewerExport = $rawExport($b, $srcQuery);
// Documented decision: with an active link the digest is workspace metadata for any
// bank.read holder, even one without native access to the Nextcloud file (B never
// received access to A's file), while the file bytes stay behind the evidence API.
$viewerList = $t->requestModule($b, $app, 'GET', $sbase . '/transactions');
$t->record('bank.read viewer without native file access sees the workspace digest metadata only',
    $viewerList['code'] === 200
    && in_array($srcHash, array_column($viewerList['body']['sources'], 'sha256'), true)
    && array_unique(array_column($viewerList['body']['sources'], 'evidenceStatus')) === ['available'],
    'HTTP ' . $viewerList['code']);
$t->record('viewer with bank.read may download the derived file', $viewerExport['code'] === 200
    && str_contains($viewerExport['body'], 'not issued by a bank'), 'HTTP ' . $viewerExport['code']);
$t->checkModule('viewer without import capability cannot preserve a source', $b, $app, 'POST', $sbase . '/imports',
    $fixedImport + ['previewHash' => $fixedPreview['previewHash'], 'sourceFileId' => $fixedFile], 403);
$t->check('revoke B from source space', $a, 'DELETE', $sbase . '/members/' . $b, null, 200);
$revoked = $rawExport($b, $srcQuery);
$t->record('revoked member denied direct export', $revoked['code'] === 404, 'HTTP ' . $revoked['code']);

// An evidence link that is no longer active makes the scope unverified.
$flip = static function (string $state) use ($srcDb, $sid): void {
    $q = $srcDb->getQueryBuilder();
    $q->update('lf_evidence')->set('state', $q->createNamedParameter($state))
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($sid, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
        ->executeStatement();
};
$flip('revoked');
try {
    $unverified = $rawExport($a, $srcQuery);
    $t->record('a revoked evidence link is reported as unverified, never exported',
        $unverified['code'] === 422 && json_decode($unverified['body'], true) === ['error' => 'source_unverified'],
        'HTTP ' . $unverified['code']);
    // The list no longer discloses the digest of a revoked link.
    $revokedList = $t->requestModule($a, $app, 'GET', $sbase . '/transactions');
    $t->record('revoked evidence hides the digest in the banking list', $revokedList['code'] === 200
        && count($revokedList['body']['sources']) === 2
        && array_unique(array_column($revokedList['body']['sources'], 'sha256')) === [null]
        && array_unique(array_column($revokedList['body']['sources'], 'evidenceStatus')) === ['unavailable']
        && !str_contains(json_encode($revokedList['body']), $srcHash), 'digest redacted');
    // A correction over a chain with an inactive link is refused and writes nothing.
    $sourcesBefore = $countRows('lfb_statement_sources');
    $rowsBefore = $countRows('lfb_transactions');
    $freshPreview = $t->checkModule('fresh preview for an ineligible correction', $a, $app, 'POST',
        $sbase . '/imports/preview', $fixedImport, 200, static fn(array $v): bool => $v['ready'] === true);
    $t->checkModule('correction over a revoked chain is refused', $a, $app, 'POST', $sbase . '/imports',
        $fixedImport + ['previewHash' => $freshPreview['previewHash'], 'sourceFileId' => $fixedFile,
            'supersedesSourceId' => $correction['sourceId']], 422,
        static fn(array $v): bool => $v === ['error' => 'source_unverified']);
    $t->record('refused correction wrote no source or row',
        $countRows('lfb_statement_sources') === $sourcesBefore && $countRows('lfb_transactions') === $rowsBefore,
        'unchanged');
} finally {
    $flip('active');
}

// Rows imported without preservation are unverified, never invented as verified.
$legacyCsv = "id,date,amount,description\nlegacy-$tag,2026-11-25,3.00,Synthetic legacy row\n";
$t->checkModule('legacy immediate import still works and claims nothing', $a, $app, 'POST', $sbase . '/imports',
    ['bankAccountId' => $srcBank, 'csv' => $legacyCsv], 201,
    static fn(array $v): bool => $v['imported'] === 1 && !array_key_exists('sourceId', $v));
$t->checkModule('legacy row is source_unpreserved with no source', $a, $app, 'GET', $sbase . '/transactions', null, 200,
    static fn(array $v): bool => count(array_filter($v['transactions'], static fn(array $r): bool =>
        $r['external_id'] === 'legacy-' . $tag && $r['source_id'] === null
        && $r['source_status'] === 'source_unpreserved')) === 1);
$strict = $rawExport($a, $srcQuery . '&requireVerified=1');
$t->record('a verified export refuses an unpreserved scope', $strict['code'] === 422
    && json_decode($strict['body'], true) === ['error' => 'source_unpreserved'], 'HTTP ' . $strict['code']);
$lenient = $rawExport($a, $srcQuery);
$t->record('an unrequired-verification export marks the file source_unpreserved', $lenient['code'] === 200
    && str_contains($lenient['body'], 'source-status=source_unpreserved')
    && !str_contains($lenient['body'], 'source-status=preserved'), 'HTTP ' . $lenient['code']);

// Errors are stable codes only: no hash, identifier or row data leaks.
foreach ([$strict, $unknownCorrection, $crossSpace] as $failure) {
    $t->record('error body carries only a stable code', array_keys(json_decode($failure['body'], true)) === ['error']
        && !str_contains($failure['body'], $srcHash) && !str_contains($failure['body'], 'src-a-' . $tag)
        && !str_contains($failure['body'], 'Synthetic'), 'no sensitive data');
}
$incomplete = $rawExport($a, 'bankAccountId=' . $srcBank . '&from=2026-11-01');
$t->record('partial scope is refused', $incomplete['code'] === 422
    && json_decode($incomplete['body'], true) === ['error' => 'export_scope_required'], 'HTTP ' . $incomplete['code']);
$t->record('source tests never changed posting or reconciliation', $srcLedger() === $srcLedgerBefore,
    'exact journals and accounts');
foreach (['orig', 'wrong', 'fix'] as $label) {
    $t->davDelete($a, 'lf-bank-src-' . $tag . '-' . $label . '.csv');
}
$t->davDelete($b, 'lf-bank-src-' . $tag . '-foreign.csv');
$t->finish();
