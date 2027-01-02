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
                // A stale-snapshot locking read of the period row fails with
                // SQLSTATE 40001 on PostgreSQL; the service wraps it in the typed,
                // retryable account_reference_busy. Only that wrapped failure is
                // classified as serialization; a successful claim never is.
                $previous = $e->getPrevious();
                $error = ($e->getMessage() === 'account_reference_busy' && $previous !== null
                    && $snapIsSerialization($previous))
                    ? 'serialization_failure' : $e->getMessage();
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
    // The reversal lookup must be exercised, so use a date inside a defined
    // OPEN period: only the period row is locked (never the workspace row, whose
    // stale-snapshot update would raise a serialization error on PostgreSQL and
    // mask the reversal check). Reopen the period closed above first.
    $t->check('reopen the stale-snapshot period so the reversal lookup is exercised', $a, 'POST',
        $snapBase . '/fiscal-periods/' . $snapPeriod['id'] . '/reopen',
        ['expectedRevision' => $snapPeriod['revision'] + 1, 'reason' => 'Synthetic snapshot reopen'], 200);
    [$reversedError] = $snapRun('reversed', 'snap-reversed', '2061-06-06');
    $t->record('a claim under a stale snapshot for a journal reversed afterwards is not available and leaves no claim row',
        $reversedError === 'journal_not_available' && $snapClaims() === 0,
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
// Bank match release (issue #419): undo an incorrect match without touching the ledger.
$mrDb = \OC::$server->get(\OCP\IDBConnection::class);
$mrReleases = static function (int $transactionId) use ($mrDb): int {
    $q = $mrDb->getQueryBuilder();
    return (int)$q->selectAlias($q->func()->count('*'), 'n')->from('lfb_match_releases')
        ->where($q->expr()->eq('transaction_id', $q->createNamedParameter($transactionId)))
        ->executeQuery()->fetchOne();
};
$mrPath = static fn(int $id): string => $base . '/transactions/' . $id . '/release-match';
$t->checkModule('release requires a non-empty reason', $a, $app, 'POST', $mrPath((int)$in['id']),
    ['reason' => '   '], 422, static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_release_reason');
$t->checkModule('release of a pending transaction is not matched', $a, $app, 'POST', $mrPath((int)$extra['id']),
    ['reason' => 'Synthetic pending release', 'expectedJournalId' => (int)$journalIncome['id']], 409, static fn(array $v): bool => ($v['error'] ?? null) === 'not_matched');
$t->checkModule('release of an unknown transaction is 404', $a, $app, 'POST', $mrPath(999999999),
    ['reason' => 'Synthetic unknown release', 'expectedJournalId' => (int)$journalIncome['id']], 404);
$t->checkModule('a user outside the space cannot release', $b, $app, 'POST', $mrPath((int)$in['id']),
    ['reason' => 'Synthetic outsider release'], 404);
// A closed fiscal period denies the release and leaves match, claim and audit untouched.
// The period was closed (revision N+1) and reopened (N+2) above; each transition adds one.
$t->check('close the period before a release', $a, 'POST',
    $base . '/fiscal-periods/' . $bankPeriod['id'] . '/close',
    ['expectedRevision' => $bankPeriod['revision'] + 2, 'reason' => 'Synthetic release close'], 200);
$t->checkModule('release in a closed period is denied', $a, $app, 'POST', $mrPath((int)$in['id']),
    ['reason' => 'Synthetic closed release', 'expectedJournalId' => (int)$journalIncome['id']], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'fiscal_period_closed');
$t->record('closed-period release wrote no audit row', $mrReleases((int)$in['id']) === 0, 'zero rows');
$t->check('reopen the period after the closed release', $a, 'POST',
    $base . '/fiscal-periods/' . $bankPeriod['id'] . '/reopen',
    ['expectedRevision' => $bankPeriod['revision'] + 3, 'reason' => 'Synthetic release reopen'], 200);
$t->checkModule('operator releases an incorrect match', $a, $app, 'POST', $mrPath((int)$in['id']),
    ['reason' => 'Matched the wrong journal', 'expectedJournalId' => (int)$journalIncome['id']], 200,
    static fn(array $v): bool => ($v['status'] ?? null) === 'pending'
        && $v['releasedJournalId'] === (int)$journalIncome['id'] && is_int($v['claimId']));
$t->checkModule('released statement item is pending without a journal', $a, $app, 'GET',
    $base . '/transactions?status=pending', null, 200,
    static fn(array $v): bool => count(array_filter($v['transactions'],
        static fn(array $row): bool => (int)$row['id'] === (int)$in['id']
            && $row['status'] === 'pending' && $row['matched_journal_id'] === null)) === 1);
$assertLedgerUnchanged('release does not change the ledger');
$t->record('release wrote exactly one audit row', $mrReleases((int)$in['id']) === 1, 'one row');
$t->checkModule('a repeated release is rejected', $a, $app, 'POST', $mrPath((int)$in['id']),
    ['reason' => 'Retry after success', 'expectedJournalId' => (int)$journalIncome['id']], 409, static fn(array $v): bool => ($v['error'] ?? null) === 'not_matched');
$t->record('a repeated release wrote no second audit row', $mrReleases((int)$in['id']) === 1, 'still one row');
// The released journal can be matched again, to the correct journal.
$t->checkModule('released item can be rematched', $a, $app, 'POST',
    $base . '/transactions/' . $in['id'] . '/match', ['journalId' => $journalIncome['id']], 200,
    static fn(array $v): bool => ($v['status'] ?? null) === 'matched');
$assertLedgerUnchanged('rematch does not change the ledger');
// Concurrent releases of the same match: exactly one wins, one audit row.
[$mrA, $mrB] = $t->parallel(
    ['user' => $a, 'method' => 'POST', 'path' => $mrPath((int)$out['id']),
        'data' => ['reason' => 'Concurrent release one', 'expectedJournalId' => (int)$journalExpense['id']], 'module' => $app],
    ['user' => $a, 'method' => 'POST', 'path' => $mrPath((int)$out['id']),
        'data' => ['reason' => 'Concurrent release two', 'expectedJournalId' => (int)$journalExpense['id']], 'module' => $app],
);
$mrCodes = [$mrA['code'], $mrB['code']];
sort($mrCodes);
$t->record('only one concurrent release succeeds', $mrCodes === [200, 409], 'codes ' . implode(',', $mrCodes));
$t->record('concurrent releases wrote exactly one audit row', $mrReleases((int)$out['id']) === 1, 'one row');
$t->checkModule('released outflow can be rematched', $a, $app, 'POST',
    $base . '/transactions/' . $out['id'] . '/match', ['journalId' => $journalExpense['id']], 200);
// A claim owned by another module is never released by the bank.
$mrClaim = $mrDb->getQueryBuilder();
$mrClaim->update('lf_journal_claims')->set('module_id', $mrClaim->createNamedParameter('librefinance_invoicing'))
    ->where($mrClaim->expr()->eq('reference', $mrClaim->createNamedParameter('bank:' . $in['id'])))
    ->executeStatement();
$t->checkModule('a claim owned by another module is not released', $a, $app, 'POST', $mrPath((int)$in['id']),
    ['reason' => 'Synthetic foreign claim', 'expectedJournalId' => (int)$journalIncome['id']], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'journal_claim_owner_mismatch');
$mrClaim = $mrDb->getQueryBuilder();
$mrClaim->update('lf_journal_claims')->set('module_id', $mrClaim->createNamedParameter($app))
    ->where($mrClaim->expr()->eq('reference', $mrClaim->createNamedParameter('bank:' . $in['id'])))
    ->executeStatement();
$t->record('foreign claim left the audit history at one row', $mrReleases((int)$in['id']) === 1, 'one row');
// A stale confirmation (another journal than the current match) never undoes the current match.
$t->checkModule('release without the confirmed journal is rejected', $a, $app, 'POST', $mrPath((int)$in['id']),
    ['reason' => 'Missing confirmation'], 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'expected_journal_required');
$t->checkModule('a stale confirmation for another journal is rejected', $a, $app, 'POST', $mrPath((int)$in['id']),
    ['reason' => 'Stale confirmation', 'expectedJournalId' => (int)$journalExpense['id']], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'not_matched');
$t->record('stale confirmation wrote no audit row', $mrReleases((int)$in['id']) === 1, 'still one row');
$t->checkModule('stale confirmation left the current match in place', $a, $app, 'GET',
    $base . '/transactions?status=matched', null, 200,
    static fn(array $v): bool => count(array_filter($v['transactions'],
        static fn(array $row): bool => (int)$row['id'] === (int)$in['id']
            && (int)$row['matched_journal_id'] === (int)$journalIncome['id'])) === 1);
$assertLedgerUnchanged('release flow leaves the ledger unchanged');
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
$t->checkModule('bank viewer cannot release a match', $b, $app, 'POST',
    $base . '/transactions/' . $in['id'] . '/release-match', ['reason' => 'Synthetic viewer release'], 403);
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
        === ["period-end-$tag", "period-start-$tag"]
        && array_column($v['transactions'], 'booking_date') === ['2026-12-02', '2026-12-01']
        && $v['nextAfterId'] === null);
$t->checkModule('date filter composes with the ID cursor', $a, $app, 'GET',
    $periodPath . '&afterId=' . $period['transactions'][0]['id'], null, 200,
    static fn(array $v): bool => array_column($v['transactions'], 'external_id') === ["period-start-$tag"]
        && $v['nextAfterId'] === null);
$t->checkModule('single-day statement period includes that day', $a, $app, 'GET',
    $base . '/transactions?from=2026-12-02&through=2026-12-02', null, 200,
    static fn(array $v): bool => array_column($v['transactions'], 'external_id') === ["period-end-$tag"]);
$t->checkModule('statement lower bound is independently optional', $a, $app, 'GET',
    $base . '/transactions?from=2026-12-01', null, 200,
    static fn(array $v): bool => array_column($v['transactions'], 'external_id')
        === ["period-end-$tag", "period-start-$tag"] && $v['nextAfterId'] === null);
$older = $t->checkModule('statement upper bound is independently optional', $a, $app, 'GET',
    $base . '/transactions?through=2026-10-01', null, 200,
    static fn(array $v): bool => count($v['transactions']) === 50 && $v['nextAfterId'] !== null
        && array_unique(array_column($v['transactions'], 'booking_date')) === ['2026-10-01']);
$t->checkModule('upper-bound statement pagination has no missing evidence', $a, $app, 'GET',
    $base . '/transactions?through=2026-10-01&afterId=' . $older['nextAfterId'], null, 200,
    static fn(array $v): bool => array_column($v['transactions'], 'external_id') === ["period-old-$tag-0"]
        && $v['nextAfterId'] === null);
$t->checkModule('invalid statement calendar date is rejected', $a, $app, 'GET',
    $base . '/transactions?from=2026-02-30', null, 422,
    static fn(array $v): bool => $v['error'] === 'invalid_date');
$t->checkModule('reversed statement period is rejected', $a, $app, 'GET',
    $base . '/transactions?from=2026-12-02&through=2026-12-01', null, 422,
    static fn(array $v): bool => $v['error'] === 'invalid_period');
$t->checkModule('period filter does not reveal another workspace', $b, $app,
    'GET', $periodPath, null, 404);
$dayPath = $base . '/transactions?from=2026-12-01&through=2026-12-02';
$t->checkModule('statement text search matches the description, ignoring case', $a, $app, 'GET',
    $dayPath . '&search=PERIOD%20END', null, 200,
    static fn(array $v): bool => array_column($v['transactions'], 'external_id') === ["period-end-$tag"]);
$t->checkModule('statement credits only', $a, $app, 'GET', $dayPath . '&direction=in', null, 200,
    static fn(array $v): bool => array_column($v['transactions'], 'external_id') === ["period-start-$tag"]);
$t->checkModule('statement debits only', $a, $app, 'GET', $dayPath . '&direction=out', null, 200,
    static fn(array $v): bool => array_column($v['transactions'], 'external_id') === ["period-end-$tag"]);
$t->checkModule('statement minimum amount compares magnitudes', $a, $app, 'GET', $dayPath . '&amountMin=250', null, 200,
    static fn(array $v): bool => array_column($v['transactions'], 'external_id') === ["period-end-$tag"]);
$t->checkModule('statement maximum amount compares magnitudes', $a, $app, 'GET', $dayPath . '&amountMax=250', null, 200,
    static fn(array $v): bool => array_column($v['transactions'], 'external_id') === ["period-start-$tag"]);
$t->checkModule('statement amount range includes both bounds', $a, $app, 'GET',
    $dayPath . '&amountMin=200&amountMax=300', null, 200,
    static fn(array $v): bool => array_column($v['transactions'], 'external_id') === ["period-end-$tag", "period-start-$tag"]);
$t->checkModule('statement amount "not between" keeps the lines outside the range', $a, $app, 'GET',
    $dayPath . '&exclude=amount&amountMin=250', null, 200,
    static fn(array $v): bool => array_column($v['transactions'], 'external_id') === ["period-start-$tag"]);
foreach (['direction=sideways', 'amountMin=300&amountMax=200', 'amountMin=-1', 'search=' . str_repeat('y', 121),
    'exclude=direction'] as $bad) {
    $t->checkModule('invalid statement filter rejected: ' . substr($bad, 0, 24), $a, $app, 'GET',
        $dayPath . '&' . $bad, null, 422,
        static fn(array $v): bool => $v['error'] === 'invalid_transaction_filter');
}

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

// ---- Native confirmed internal transfer over real HTTP (local record only, no bank initiation) ----
$ntSpace = $t->check('native transfer workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic native transfer ' . $tag, 'kind' => 'personal', 'currency' => 'BRL'], 201);
$ntId = (int)$ntSpace['id'];
$ntBase = '/spaces/' . $ntId;
$ntCodes = array_column($t->check('native transfer accounts', $a, 'GET', $ntBase . '/accounts', null, 200)['accounts'],
    'id', 'code');
$ntFrom = (int)$ntCodes['1000'];
$ntTo = (int)$t->check('native transfer second liquid account', $a, 'POST', $ntBase . '/accounts',
    ['code' => '1098', 'name' => 'Synthetic native transfer destination', 'class' => 'asset', 'isBank' => true], 201)['id'];
$ntPath = $ntBase . '/transfers';
$ntKey = 'nt-' . $tag . '-one';
$ntBody = ['fromAccountId' => $ntFrom, 'toAccountId' => $ntTo, 'bookingDate' => '2026-11-20',
    'amountMinor' => 123456, 'description' => 'Synthetic native transfer', 'idempotencyKey' => $ntKey,
    'confirmed' => true];
$ntCount = static function (string $table) use ($scaleDb, $ntId): int {
    $q = $scaleDb->getQueryBuilder();
    return (int)$q->select($q->func()->count('*'))->from($table)
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($ntId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
        ->executeQuery()->fetchOne();
};
$ntState = static function () use ($t, $a, $ntBase, $ntCount): array {
    $journals = $t->check('native transfer journal state', $a, 'GET', $ntBase . '/journals', null, 200)['journals'];
    return ['journals' => count($journals), 'transfers' => $ntCount('lfb_transfers'),
        'audits' => $ntCount('lfb_transfer_audit'), 'postings' => $ntCount('lf_postings')];
};
$ntZero = $ntState();
$t->record('native transfer workspace starts empty', $ntZero['journals'] === 0 && $ntZero['transfers'] === 0
    && $ntZero['audits'] === 0, 'no journal, transfer or audit row', $ntZero);
$t->checkModule('transfer without confirmation is refused', $a, $app, 'POST', $ntPath,
    array_diff_key($ntBody, ['confirmed' => true]), 422, static fn(array $v): bool => $v['error'] === 'confirmation_required');
$t->checkModule('transfer with string confirmation is refused', $a, $app, 'POST', $ntPath,
    array_replace($ntBody, ['confirmed' => 'true']), 422, static fn(array $v): bool => $v['error'] === 'confirmation_required');
$t->checkModule('outsider cannot record a transfer', $b, $app, 'POST', $ntPath, $ntBody, 404);
$t->check('grant B viewer for native transfer', $a, 'POST', $ntBase . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('member without bank.manage cannot record a transfer', $b, $app, 'POST', $ntPath, $ntBody, 403);
$t->check('revoke B from native transfer workspace', $a, 'DELETE', $ntBase . '/members/' . $b, null, 200);
$t->record('refused transfers write nothing', $ntState() === $ntZero, 'unchanged', $ntState());
$ntCreated = $t->checkModule('confirmed transfer posts exact debit and credit', $a, $app, 'POST', $ntPath, $ntBody, 201,
    static fn(array $v): bool => $v['amountMinor'] === 123456 && $v['currency'] === 'BRL'
        && $v['status'] === 'posted_unreconciled' && $v['ledgerEntriesPosted'] === 1
        && $v['statementLegsCreated'] === 0 && $v['origin'] === 'native' && $v['replayed'] === false
        && $v['fromAccountId'] === $ntFrom && $v['toAccountId'] === $ntTo && is_int($v['journalId']));
$ntAfterOne = $ntState();
$t->record('one transfer, one journal with two postings and one audit row',
    $ntAfterOne === ['journals' => 1, 'transfers' => 1, 'audits' => 1, 'postings' => 2], 'exact counts', $ntAfterOne);
$ntJournals = $t->check('native transfer journals', $a, 'GET', $ntBase . '/journals', null, 200)['journals'];
$ntPostings = $ntJournals[0]['postings'] ?? [];
usort($ntPostings, static fn(array $l, array $r): int => $l['amountMinor'] <=> $r['amountMinor']);
$t->record('destination is debited and source credited by the exact amount',
    $ntJournals[0]['id'] === $ntCreated['journalId'] && count($ntPostings) === 2
    && $ntPostings[0] === ['accountId' => $ntFrom, 'amountMinor' => -123456]
    && $ntPostings[1] === ['accountId' => $ntTo, 'amountMinor' => 123456], 'exact postings', $ntJournals);
foreach ([$ntFrom, $ntTo] as $ntAccount) {
    $t->checkModule('transfer creates no statement leg on account ' . $ntAccount, $a, $app, 'GET',
        $ntBase . '/transactions?bankAccountId=' . $ntAccount, null, 200,
        static fn(array $v): bool => $v['transactions'] === []);
}
$t->checkModule('transfer is listed as posted and unreconciled', $a, $app, 'GET', $ntPath, null, 200,
    static fn(array $v): bool => count($v['transfers']) === 1 && $v['transfers'][0]['id'] === $ntCreated['id']
        && $v['transfers'][0]['status'] === 'posted_unreconciled' && $v['transfers'][0]['amountMinor'] === 123456);
$t->checkModule('exact retry replays the original event', $a, $app, 'POST', $ntPath, $ntBody, 201,
    static fn(array $v): bool => $v['replayed'] === true && $v['id'] === $ntCreated['id']
        && $v['journalId'] === $ntCreated['journalId'] && $v['amountMinor'] === 123456);
$t->record('replay posts nothing more', $ntState() === $ntAfterOne, 'unchanged', $ntState());
foreach (['amount' => ['amountMinor' => 123457], 'date' => ['bookingDate' => '2026-11-21'],
    'memo' => ['description' => 'Synthetic other memo'], 'direction' => ['fromAccountId' => $ntTo, 'toAccountId' => $ntFrom]] as $what => $change) {
    $t->checkModule('same key with changed ' . $what . ' is a conflict', $a, $app, 'POST', $ntPath,
        array_replace($ntBody, $change), 409, static fn(array $v): bool => $v['error'] === 'idempotency_conflict');
}
$t->record('conflicting retries write nothing', $ntState() === $ntAfterOne, 'unchanged', $ntState());

// Concurrent identical retries: exactly one posts, the other resolves to the winner.
$ntRaceBody = array_replace($ntBody, ['idempotencyKey' => 'nt-' . $tag . '-race', 'amountMinor' => 777]);
if (function_exists('pcntl_fork') && function_exists('posix_kill') && function_exists('stream_socket_pair')) {
    $ntChildren = [];
    for ($i = 0; $i < 2; ++$i) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = pcntl_fork();
        if ($pid === 0) {
            fclose($pair[0]);
            $reply = ['code' => 0, 'body' => []];
            try {
                $reply = $t->requestModule($a, $app, 'POST', $ntPath, $ntRaceBody);
            } catch (\Throwable) {
                // reported as code 0
            }
            fwrite($pair[1], json_encode($reply));
            fclose($pair[1]);
            posix_kill(posix_getpid(), 9);
        }
        fclose($pair[1]);
        $ntChildren[] = [$pid, $pair[0]];
    }
    $ntReplies = [];
    foreach ($ntChildren as [$pid, $stream]) {
        $ntReplies[] = json_decode((string)stream_get_contents($stream), true) ?? ['code' => 0, 'body' => []];
        fclose($stream);
        pcntl_waitpid($pid, $status);
    }
    $ntReplayFlags = array_map(static fn(array $r): mixed => $r['body']['replayed'] ?? null, $ntReplies);
    sort($ntReplayFlags);
    $t->record('concurrent identical retries both succeed, one fresh and one replayed',
        array_column($ntReplies, 'code') === [201, 201] && $ntReplayFlags === [false, true]
        && $ntReplies[0]['body']['id'] === $ntReplies[1]['body']['id'], 'one winner', $ntReplies);
    $t->record('concurrent retries post exactly once',
        $ntState() === ['journals' => 2, 'transfers' => 2, 'audits' => 2, 'postings' => 4], 'exact counts', $ntState());
    $ntAfterOne = $ntState();
}

// Fiscal period: a new transfer into a closed period is denied; a replay of a recorded one is not.
$ntYear = $t->check('native transfer fiscal year', $a, 'POST', $ntBase . '/fiscal-years',
    ['key' => 'fy-2027-nt', 'label' => 'Synthetic transfer FY 2027', 'startsOn' => '2027-01-01', 'endsOn' => '2027-12-31'], 201)['year'];
$ntYear = $t->check('native transfer fiscal period', $a, 'POST', $ntBase . '/fiscal-years/' . $ntYear['id'] . '/periods',
    ['key' => 'fy-2027-nt-p', 'label' => 'Synthetic transfer 2027', 'startsOn' => '2027-01-01', 'endsOn' => '2027-12-31',
        'expectedRevision' => $ntYear['revision']], 201)['year'];
$ntYear = $t->check('prepare native transfer year', $a, 'POST', $ntBase . '/fiscal-years/' . $ntYear['id'] . '/prepare',
    ['expectedRevision' => $ntYear['revision']], 200)['year'];
$ntClosedBody = array_replace($ntBody, ['idempotencyKey' => 'nt-' . $tag . '-closed', 'bookingDate' => '2027-03-01']);
$t->checkModule('transfer in an open period is recorded', $a, $app, 'POST', $ntPath, $ntClosedBody, 201,
    static fn(array $v): bool => $v['replayed'] === false && $v['bookingDate'] === '2027-03-01');
$ntBeforeClose = $ntState();
$ntPeriod = $ntYear['periods'][0];
$t->check('close the native transfer period', $a, 'POST', $ntBase . '/fiscal-periods/' . $ntPeriod['id'] . '/close',
    ['expectedRevision' => $ntPeriod['revision'], 'reason' => 'Synthetic transfer close'], 200);
$t->checkModule('new transfer into a closed period is denied with 409', $a, $app, 'POST', $ntPath,
    array_replace($ntClosedBody, ['idempotencyKey' => 'nt-' . $tag . '-closed2']), 409,
    static fn(array $v): bool => $v['error'] === 'fiscal_period_closed');
$t->checkModule('replay of a recorded transfer is not denied by the later closure', $a, $app, 'POST', $ntPath,
    $ntClosedBody, 201, static fn(array $v): bool => $v['replayed'] === true);
$t->record('closed period denial and replay write nothing', $ntState() === $ntBeforeClose, 'unchanged', $ntState());

// Currency: only one shared functional currency is supported; no FX and no mixed currencies.
$ntMkBank = static function (string $code) use ($scaleWriter, $scaleDb, $ntId): int {
    $scaleWriter->insert('lf_accounts', ['space_id' => $ntId, 'code' => $code,
        'name' => 'Synthetic JPY bank ' . $code, 'class' => 'asset',
        'currency' => 'JPY', 'is_bank' => 1, 'active' => 1]);
    return (int)$scaleDb->lastInsertId('*PREFIX*lf_accounts');
};
$ntJpy = [$ntMkBank('NJ1'), $ntMkBank('NJ2')];
$ntBrlFor = static fn(int $other): array => array_replace($ntBody,
    ['idempotencyKey' => 'nt-' . $tag . '-fx' . $other, 'toAccountId' => $other]);
$t->checkModule('mismatched currencies are refused with 422', $a, $app, 'POST', $ntPath,
    $ntBrlFor($ntJpy[0]), 422, static fn(array $v): bool => $v['error'] === 'transfer_currency_mismatch');
$t->checkModule('a non-functional shared currency is refused with 422', $a, $app, 'POST', $ntPath,
    array_replace($ntBody, ['idempotencyKey' => 'nt-' . $tag . '-jpy', 'fromAccountId' => $ntJpy[0],
        'toAccountId' => $ntJpy[1]]), 422, static fn(array $v): bool => $v['error'] === 'transfer_currency_unsupported');
$t->record('currency refusals write nothing', $ntState() === $ntBeforeClose, 'unchanged', $ntState());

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

// Statement balance diagnostic (#192): hand-calculated synthetic fixture in a
// fresh workspace. Ledger postings on the bank account by effective date:
//   2026-11-01 +100000 (opening), 2026-11-10 +30000, 2026-11-15 -5000,
//   2026-11-20 -2000 (ledger only), 2026-12-05 +9999 (after cutoff, excluded)
// => ledger at 2026-11-30 = 123000. Statement rows matched: the first three;
// pending statement-only fee -1500 (2026-11-29). Statement closing = 123500.
// difference = 123500 - 123000 = 500; unresolved = 500 - (-1500) + (-2000) = 0.
$bsSpace = $t->check('balance diagnostic create space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic balance diagnostic', 'kind' => 'personal', 'currency' => 'BRL'], 201);
$bsBase = '/spaces/' . (int)$bsSpace['id'];
$bsChart = $t->check('balance diagnostic accounts', $a, 'GET', $bsBase . '/accounts', null, 200);
$bsCodes = [];
foreach ($bsChart['accounts'] as $account) {
    $bsCodes[$account['code']] = (int)$account['id'];
}
$bsBank = $bsCodes['1000'];
$bsPost = static function (string $label, int $debit, int $credit, int $amount, string $day) use ($t, $a, $bsBase, $tag): array {
    return $t->check($label, $a, 'POST', $bsBase . '/journals', ['debitId' => $debit, 'creditId' => $credit,
        'amountMinor' => $amount, 'date' => $day, 'memo' => 'Synthetic ' . $label,
        'externalKey' => 'bs:' . str_replace(' ', '-', $label) . ':' . $tag], 201);
};
$bsOpen = $bsPost('opening', $bsBank, $bsCodes['4000'], 100000, '2026-11-01');
$bsIn = $bsPost('income', $bsBank, $bsCodes['4000'], 30000, '2026-11-10');
$bsOut = $bsPost('expense', $bsCodes['5000'], $bsBank, 5000, '2026-11-15');
$bsPost('unstatemented', $bsCodes['5000'], $bsBank, 2000, '2026-11-20');
$bsPost('after cutoff', $bsBank, $bsCodes['4000'], 9999, '2026-12-05');
$t->checkModule('balance diagnostic import statement rows', $a, $app, 'POST', $bsBase . '/imports',
    ['bankAccountId' => $bsBank, 'csv' => "id,date,amount,description\n"
        . "bs-open-$tag,2026-11-01,1000.00,Synthetic opening\n"
        . "bs-in-$tag,2026-11-10,300.00,Synthetic income\n"
        . "bs-out-$tag,2026-11-15,-50.00,Synthetic expense\n"
        . "bs-fee-$tag,2026-11-29,-15.00,Synthetic fee\n"], 201,
    static fn(array $v): bool => $v['imported'] === 4);
$bsRows = [];
foreach ($t->checkModule('balance diagnostic read rows', $a, $app, 'GET', $bsBase . '/transactions', null, 200)['transactions'] as $row) {
    $bsRows[$row['external_id']] = $row;
}
foreach (['open' => $bsOpen, 'in' => $bsIn, 'out' => $bsOut] as $key => $journal) {
    $t->checkModule('balance diagnostic match ' . $key, $a, $app, 'POST',
        $bsBase . '/transactions/' . $bsRows['bs-' . $key . '-' . $tag]['id'] . '/match',
        ['journalId' => $journal['id']], 200);
}
$bsLedger = static function () use ($t, $a, $bsBase): array {
    $journals = $t->check('balance diagnostic journal snapshot', $a, 'GET', $bsBase . '/journals', null, 200);
    foreach ($journals['journals'] as &$journal) {
        usort($journal['postings'], static fn(array $l, array $r): int =>
            strcmp(json_encode($l, JSON_THROW_ON_ERROR), json_encode($r, JSON_THROW_ON_ERROR)));
    }
    unset($journal);
    return [$journals, $t->check('balance diagnostic account snapshot', $a, 'GET', $bsBase . '/accounts', null, 200)];
};
$bsEvidence = static fn(): array => $t->checkModule('balance diagnostic evidence snapshot', $a, $app, 'GET',
    $bsBase . '/transactions', null, 200);
$bsLedgerBefore = $bsLedger();
$bsEvidenceBefore = $bsEvidence();
$bsPath = $bsBase . '/statement-balance';
$bsExplicit = ['bankAccountId' => $bsBank, 'cutoff' => '2026-11-30', 'statementBalanceMinor' => 123500,
    'statementDate' => '2026-11-30', 'periodFrom' => '2026-11-01', 'periodThrough' => '2026-11-30'];
$bsResult = $t->checkModule('statement balance explained exactly by pending evidence', $a, $app, 'POST', $bsPath,
    $bsExplicit, 200, static fn(array $v): bool => $v['status'] === 'matched'
        && $v['statementBalanceMinor'] === 123500 && $v['ledgerBalanceMinor'] === 123000
        && $v['differenceMinor'] === 500 && $v['pendingStatementOnlyMinor'] === -1500
        && $v['pendingLedgerOnlyMinor'] === -2000 && $v['unresolvedDifferenceMinor'] === 0
        && $v['currency'] === 'BRL' && $v['currencyPrecision'] === 2 && $v['matched']['count'] === 3
        && $v['certified'] === false && $v['adjustment'] === null && $v['readOnly'] === true
        && count($v['pending']) === 2 && $v['statementEvidence']['kind'] === 'explicit'
        && strlen((string)$v['statementEvidence']['sha256']) === 64);
$t->checkModule('repeated diagnostic is deterministic', $a, $app, 'POST', $bsPath, $bsExplicit, 200,
    static fn(array $v): bool => $v === $bsResult);
$t->checkModule('unexplained difference stays signed and unadjusted', $a, $app, 'POST', $bsPath,
    array_replace($bsExplicit, ['statementBalanceMinor' => 123000]), 200,
    static fn(array $v): bool => $v['status'] === 'difference' && $v['differenceMinor'] === 0
        && $v['unresolvedDifferenceMinor'] === -500 && $v['adjustment'] === null);
$t->checkModule('missing statement checkpoint is unknown, never zero', $a, $app, 'POST', $bsPath,
    ['bankAccountId' => $bsBank, 'cutoff' => '2026-11-30'], 200,
    static fn(array $v): bool => $v['status'] === 'unknown' && $v['statementBalanceMinor'] === null
        && $v['differenceMinor'] === null && $v['unresolvedDifferenceMinor'] === null
        && $v['ledgerBalanceMinor'] === 123000
        && in_array('missing_statement_balance', $v['unknownReasons'], true));
$t->checkModule('statement date differing from the cutoff is unknown', $a, $app, 'POST', $bsPath,
    array_replace($bsExplicit, ['statementDate' => '2026-11-29']), 200,
    static fn(array $v): bool => $v['status'] === 'unknown' && $v['differenceMinor'] === null
        && in_array('statement_date_mismatch', $v['unknownReasons'], true));
$t->checkModule('incomplete statement coverage is unknown', $a, $app, 'POST', $bsPath,
    array_replace($bsExplicit, ['periodThrough' => '2026-11-29']), 200,
    static fn(array $v): bool => $v['status'] === 'unknown' && $v['unresolvedDifferenceMinor'] === null
        && in_array('incomplete_statement_coverage', $v['unknownReasons'], true));
$t->checkModule('postings after the cutoff are excluded', $a, $app, 'POST', $bsPath,
    ['bankAccountId' => $bsBank, 'cutoff' => '2026-12-31'], 200,
    static fn(array $v): bool => $v['ledgerBalanceMinor'] === 132999);
$t->checkModule('OFX and explicit evidence are exclusive', $a, $app, 'POST', $bsPath,
    $bsExplicit + ['ofx' => '<OFX></OFX>'], 422, static fn(array $v): bool => $v['error'] === 'invalid_statement_evidence');
$t->checkModule('invalid cutoff is rejected', $a, $app, 'POST', $bsPath,
    ['bankAccountId' => $bsBank, 'cutoff' => '2026-02-31'], 422);
$t->checkModule('non-bank account is rejected', $a, $app, 'POST', $bsPath,
    ['bankAccountId' => $bsCodes['4000'], 'cutoff' => '2026-11-30'], 404);
$t->checkModule('other workspace account is not found', $a, $app, 'POST', $bsPath,
    ['bankAccountId' => $bankId, 'cutoff' => '2026-11-30'], 404);
$t->checkModule('B denied statement balance of A', $b, $app, 'POST', $bsPath, $bsExplicit, 404);
// OFX evidence path: the same hand-calculated closing balance 1235.00 at the cutoff.
// The file lists every statement movement (the three matched rows and the pending fee), as a
// real statement does; only matches the submitted file covers reduce the ledger-only evidence.
$bsOfx = '<OFX><STMTRS><CURDEF>BRL</CURDEF><BANKTRANLIST><DTSTART>20261101</DTSTART><DTEND>20261130</DTEND>'
    . '<STMTTRN><DTPOSTED>20261101</DTPOSTED><TRNAMT>1000.00</TRNAMT><FITID>bs-open-' . $tag . '</FITID>'
    . '<NAME>Synthetic opening</NAME></STMTTRN>'
    . '<STMTTRN><DTPOSTED>20261110</DTPOSTED><TRNAMT>300.00</TRNAMT><FITID>bs-in-' . $tag . '</FITID>'
    . '<NAME>Synthetic income</NAME></STMTTRN>'
    . '<STMTTRN><DTPOSTED>20261115</DTPOSTED><TRNAMT>-50.00</TRNAMT><FITID>bs-out-' . $tag . '</FITID>'
    . '<NAME>Synthetic expense</NAME></STMTTRN>'
    . '<STMTTRN><DTPOSTED>20261129</DTPOSTED><TRNAMT>-15.00</TRNAMT><FITID>bs-fee-' . $tag . '</FITID>'
    . '<NAME>Synthetic fee</NAME></STMTTRN></BANKTRANLIST>'
    . '<LEDGERBAL><BALAMT>1235.00</BALAMT><DTASOF>20261130</DTASOF></LEDGERBAL></STMTRS></OFX>';
$t->checkModule('OFX statement balance is compared at the cutoff', $a, $app, 'POST', $bsPath,
    ['bankAccountId' => $bsBank, 'cutoff' => '2026-11-30', 'ofx' => $bsOfx], 200,
    static fn(array $v): bool => $v['status'] === 'matched' && $v['statementBalanceMinor'] === 123500
        && $v['ledgerBalanceMinor'] === 123000 && $v['unresolvedDifferenceMinor'] === 0
        && $v['statementEvidence'] === ['kind' => 'ofx', 'sha256' => hash('sha256', $bsOfx)]
        && $v['certified'] === false && $v['adjustment'] === null);
$t->checkModule('OFX balance dated before the cutoff is unknown', $a, $app, 'POST', $bsPath,
    ['bankAccountId' => $bsBank, 'cutoff' => '2026-11-30', 'ofx' => str_replace('<DTASOF>20261130', '<DTASOF>20261129', $bsOfx)], 200,
    static fn(array $v): bool => $v['status'] === 'unknown' && $v['differenceMinor'] === null
        && in_array('statement_date_mismatch', $v['unknownReasons'], true));
$t->checkModule('OFX without a balance checkpoint is unknown, never zero', $a, $app, 'POST', $bsPath,
    ['bankAccountId' => $bsBank, 'cutoff' => '2026-11-30',
        'ofx' => preg_replace('~<LEDGERBAL>.*</LEDGERBAL>~', '', $bsOfx)], 200,
    static fn(array $v): bool => $v['status'] === 'unknown' && $v['statementBalanceMinor'] === null
        && in_array('missing_statement_balance', $v['unknownReasons'], true));
$t->checkModule('OFX in another currency is refused', $a, $app, 'POST', $bsPath,
    ['bankAccountId' => $bsBank, 'cutoff' => '2026-11-30', 'ofx' => str_replace('<CURDEF>BRL', '<CURDEF>USD', $bsOfx)], 422);
$t->checkModule('malformed OFX is refused', $a, $app, 'POST', $bsPath,
    ['bankAccountId' => $bsBank, 'cutoff' => '2026-11-30', 'ofx' => 'not an ofx file'], 422);
// Capability: a viewer holds bank.read; a disabled module and a revoked member are denied.
$t->check('grant B viewer in balance workspace', $a, 'POST', $bsBase . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer with bank.read may read the diagnostic', $b, $app, 'POST', $bsPath, $bsExplicit, 200,
    static fn(array $v): bool => $v['status'] === 'matched' && $v['certified'] === false);
$t->check('disable bank extension in balance workspace', $a, 'PUT', $bsBase . '/modules/' . $app, ['enabled' => false], 200);
$t->checkModule('disabled bank extension denies the diagnostic', $a, $app, 'POST', $bsPath, $bsExplicit, 403,
    static fn(array $v): bool => $v === ['error' => 'module_disabled']);
$t->checkModule('disabled bank extension denies a viewer too', $b, $app, 'POST', $bsPath, $bsExplicit, 403);
$t->check('reactivate bank extension in balance workspace', $a, 'PUT', $bsBase . '/modules/' . $app, ['enabled' => true], 200);
$t->check('revoke B from balance workspace', $a, 'DELETE', $bsBase . '/members/' . $b, null, 200);
$t->checkModule('revoked member denied the diagnostic', $b, $app, 'POST', $bsPath, $bsExplicit, 404);
$t->record('diagnostics left ledger and bank evidence unchanged',
    $bsLedger() === $bsLedgerBefore && $bsEvidence() === $bsEvidenceBefore, 'exact facts');

// Internal transfer between two bank accounts: each account sees exactly one leg and the
// unrelated account never leaks into the other's balance. Hand-calculated:
//   A: +50000 (2026-11-01), transfer -4000 (2026-11-25) => 46000, both matched to statement rows.
//   B: transfer +4000 only; the transfer is not yet on B's statement (ledger only +4000).
$xfSpace = $t->check('transfer diagnostic create space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic transfer diagnostic', 'kind' => 'personal', 'currency' => 'BRL'], 201);
$xfBase = '/spaces/' . (int)$xfSpace['id'];
$xfCodes = [];
foreach ($t->check('transfer diagnostic accounts', $a, 'GET', $xfBase . '/accounts', null, 200)['accounts'] as $account) {
    $xfCodes[$account['code']] = (int)$account['id'];
}
$xfA = $xfCodes['1000'];
$xfB = (int)$t->check('transfer diagnostic second bank account', $a, 'POST', $xfBase . '/accounts',
    ['code' => '1099', 'name' => 'Synthetic transfer destination', 'class' => 'asset', 'isBank' => true], 201)['id'];
$xfPost = static fn(string $label, int $debit, int $credit, int $amount, string $day): array =>
    $t->check($label, $a, 'POST', $xfBase . '/journals', ['debitId' => $debit, 'creditId' => $credit,
        'amountMinor' => $amount, 'date' => $day, 'memo' => 'Synthetic ' . $label,
        'externalKey' => 'xf:' . str_replace(' ', '-', $label) . ':' . $tag], 201);
$xfFund = $xfPost('funding', $xfA, $xfCodes['4000'], 50000, '2026-11-01');
$xfMove = $xfPost('internal transfer', $xfB, $xfA, 4000, '2026-11-25');
$t->checkModule('transfer diagnostic import statement rows', $a, $app, 'POST', $xfBase . '/imports',
    ['bankAccountId' => $xfA, 'csv' => "id,date,amount,description\n"
        . "xf-fund-$tag,2026-11-01,500.00,Synthetic funding\n"
        . "xf-move-$tag,2026-11-25,-40.00,Synthetic transfer out\n"], 201,
    static fn(array $v): bool => $v['imported'] === 2);
$xfRows = [];
foreach ($t->checkModule('transfer diagnostic read rows', $a, $app, 'GET', $xfBase . '/transactions', null, 200)['transactions'] as $row) {
    $xfRows[$row['external_id']] = $row;
}
$t->checkModule('transfer diagnostic match funding', $a, $app, 'POST',
    $xfBase . '/transactions/' . $xfRows['xf-fund-' . $tag]['id'] . '/match', ['journalId' => $xfFund['id']], 200);
$t->checkModule('transfer diagnostic match outgoing leg', $a, $app, 'POST',
    $xfBase . '/transactions/' . $xfRows['xf-move-' . $tag]['id'] . '/match', ['journalId' => $xfMove['id']], 200);
$xfPath = $xfBase . '/statement-balance';
$xfEvidence = ['cutoff' => '2026-11-30', 'statementDate' => '2026-11-30',
    'periodFrom' => '2026-11-01', 'periodThrough' => '2026-11-30'];
$t->checkModule('transfer is counted once in the origin account', $a, $app, 'POST', $xfPath,
    $xfEvidence + ['bankAccountId' => $xfA, 'statementBalanceMinor' => 46000], 200,
    static fn(array $v): bool => $v['status'] === 'matched' && $v['ledgerBalanceMinor'] === 46000
        && $v['pendingLedgerOnlyMinor'] === 0 && $v['pendingStatementOnlyMinor'] === 0
        && $v['unresolvedDifferenceMinor'] === 0 && $v['pending'] === [] && $v['matched']['count'] === 2);
$t->checkModule('transfer is counted once in the destination account', $a, $app, 'POST', $xfPath,
    $xfEvidence + ['bankAccountId' => $xfB, 'statementBalanceMinor' => 0], 200,
    static fn(array $v): bool => $v['status'] === 'matched' && $v['ledgerBalanceMinor'] === 4000
        && $v['differenceMinor'] === -4000 && $v['pendingLedgerOnlyMinor'] === 4000
        && $v['unresolvedDifferenceMinor'] === 0 && count($v['pending']) === 1
        && $v['pending'][0]['side'] === 'ledger_only' && $v['pending'][0]['journalId'] === (int)$xfMove['id']);
$t->checkModule('unrelated destination account does not alter the origin balance', $a, $app, 'POST', $xfPath,
    $xfEvidence + ['bankAccountId' => $xfA, 'statementBalanceMinor' => 50000], 200,
    static fn(array $v): bool => $v['status'] === 'difference' && $v['unresolvedDifferenceMinor'] === 4000);
// Only posted journals are authoritative. Control: an unmatched posted journal of +777 on
// account A is counted (ledger 46777, ledger-only +777); once it is no longer posted it is
// excluded from both the ledger balance and the ledger-only evidence (46000, none).
$xfExtra = $xfPost('extra posted', $xfA, $xfCodes['4000'], 777, '2026-11-26');
$t->checkModule('a posted unmatched journal is counted as ledger and ledger-only evidence', $a, $app, 'POST', $xfPath,
    $xfEvidence + ['bankAccountId' => $xfA, 'statementBalanceMinor' => 46000], 200,
    static fn(array $v): bool => $v['ledgerBalanceMinor'] === 46777 && $v['pendingLedgerOnlyMinor'] === 777
        && $v['unresolvedDifferenceMinor'] === 0 && count($v['pending']) === 1);
$xfVoidDb = \OC::$server->get(\OCP\IDBConnection::class);
$xfVoid = $xfVoidDb->getQueryBuilder();
$xfVoid->update('lf_journals')->set('status', $xfVoid->createNamedParameter('voided'))
    ->where($xfVoid->expr()->eq('space_id', $xfVoid->createNamedParameter((int)$xfSpace['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->andWhere($xfVoid->expr()->eq('id', $xfVoid->createNamedParameter((int)$xfExtra['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->executeStatement();
$t->checkModule('a non-posted journal changes neither the ledger balance nor the pending evidence', $a, $app, 'POST', $xfPath,
    $xfEvidence + ['bankAccountId' => $xfA, 'statementBalanceMinor' => 46000], 200,
    static fn(array $v): bool => $v['status'] === 'matched' && $v['ledgerBalanceMinor'] === 46000
        && $v['pendingLedgerOnlyMinor'] === 0 && $v['pending'] === [] && $v['unresolvedDifferenceMinor'] === 0);
// A legacy posting whose unit differs from the account currency makes the ledger balance
// unknown rather than a silently mixed sum. Synthetic fixture setup on the destination account only.
$xfDb = \OC::$server->get(\OCP\IDBConnection::class);
$xfUpdate = $xfDb->getQueryBuilder();
$xfUpdate->update('lf_postings')->set('currency', $xfUpdate->createNamedParameter('USD'))
    ->where($xfUpdate->expr()->eq('space_id', $xfUpdate->createNamedParameter((int)$xfSpace['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->andWhere($xfUpdate->expr()->eq('account_id', $xfUpdate->createNamedParameter($xfB, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->executeStatement();
$t->checkModule('mixed-currency postings leave the ledger balance unknown', $a, $app, 'POST', $xfPath,
    $xfEvidence + ['bankAccountId' => $xfB, 'statementBalanceMinor' => 0], 200,
    static fn(array $v): bool => $v['status'] === 'unknown' && $v['ledgerBalanceMinor'] === null
        && $v['unresolvedDifferenceMinor'] === null
        && in_array('mixed_currency_postings', $v['unknownReasons'], true));
// Cross-cutoff matched pairs and bounded pending evidence (synthetic, hand-calculated).
//   J1 +10000 effective 2026-11-30 matched to a bank row booked 2026-12-01 (+100.00): ledger-only +10000.
//   J2 +3000 effective 2026-12-01 matched to a bank row booked 2026-11-30 (+30.00): statement-only +3000.
//   J3 +5000 effective and booked 2026-11-20 and matched: the same-side control stays matched.
//   Ledger at 2026-11-30 = 10000 + 5000 = 15000; statement = 3000 + 5000 = 8000; difference -7000;
//   unresolved = -7000 - 3000 + 10000 = 0.
$stSpace = $t->check('straddle diagnostic create space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic straddle diagnostic', 'kind' => 'personal', 'currency' => 'BRL'], 201);
$stBase = '/spaces/' . (int)$stSpace['id'];
$stCodes = [];
foreach ($t->check('straddle diagnostic accounts', $a, 'GET', $stBase . '/accounts', null, 200)['accounts'] as $account) {
    $stCodes[$account['code']] = (int)$account['id'];
}
$stBank = $stCodes['1000'];
$stPost = static fn(string $label, int $amount, string $day): array =>
    $t->check($label, $a, 'POST', $stBase . '/journals', ['debitId' => $stBank, 'creditId' => $stCodes['4000'],
        'amountMinor' => $amount, 'date' => $day, 'memo' => 'Synthetic ' . $label,
        'externalKey' => 'st:' . str_replace(' ', '-', $label) . ':' . $tag], 201);
$stJ1 = $stPost('journal before cutoff', 10000, '2026-11-30');
$stJ2 = $stPost('journal after cutoff', 3000, '2026-12-01');
$stJ3 = $stPost('journal same side', 5000, '2026-11-20');
$t->checkModule('straddle import rows', $a, $app, 'POST', $stBase . '/imports',
    ['bankAccountId' => $stBank, 'csv' => "id,date,amount,description\n"
        . "st-a-$tag,2026-12-01,100.00,Synthetic late row\n"
        . "st-b-$tag,2026-11-30,30.00,Synthetic early row\n"
        . "st-c-$tag,2026-11-20,50.00,Synthetic same side\n"], 201,
    static fn(array $v): bool => $v['imported'] === 3);
$stRows = [];
foreach ($t->checkModule('straddle read rows', $a, $app, 'GET', $stBase . '/transactions', null, 200)['transactions'] as $row) {
    $stRows[$row['external_id']] = $row;
}
foreach ([['st-a-', $stJ1], ['st-b-', $stJ2], ['st-c-', $stJ3]] as [$prefix, $journal]) {
    $t->checkModule('straddle match ' . $prefix, $a, $app, 'POST',
        $stBase . '/transactions/' . $stRows[$prefix . $tag]['id'] . '/match', ['journalId' => $journal['id']], 200);
}
$stPath = $stBase . '/statement-balance';
$t->checkModule('cross-cutoff matched pairs surface as pending items', $a, $app, 'POST', $stPath,
    ['bankAccountId' => $stBank, 'cutoff' => '2026-11-30', 'statementBalanceMinor' => 8000,
        'statementDate' => '2026-11-30', 'periodFrom' => '2026-11-01', 'periodThrough' => '2026-11-30'], 200,
    static fn(array $v): bool => $v['status'] === 'matched' && $v['ledgerBalanceMinor'] === 15000
        && $v['differenceMinor'] === -7000 && $v['pendingStatementOnlyMinor'] === 3000
        && $v['pendingLedgerOnlyMinor'] === 10000 && $v['unresolvedDifferenceMinor'] === 0
        && count($v['pending']) === 2 && $v['matched']['count'] === 1 && $v['matched']['amountMinor'] === 5000
        && in_array('bank_transaction_date_mismatch', array_column($v['pending'], 'kind'), true)
        && in_array((int)$stJ2['id'], array_column($v['pending'], 'journalId'), true)
        && in_array((int)$stJ1['id'], array_column($v['pending'], 'journalId'), true));
// Pre-period evidence (periodFrom 2026-11-01): an unmatched bank row +7.00 booked 2026-10-15 and
// an unmatched journal +9.00 effective 2026-10-20 are outside the coverage window on both sides.
//   Ledger = 15900, difference = 8000 - 15900 = -7900; statement-only stays 3000 (pre-period row
//   excluded), ledger-only stays 10000 (pre-period journal excluded): unresolved = -7900 - 3000 + 10000 = -900.
$stPost('journal before period', 900, '2026-10-20');
$t->checkModule('pre-period bank row import', $a, $app, 'POST', $stBase . '/imports',
    ['bankAccountId' => $stBank, 'csv' => "id,date,amount,description\n"
        . "st-d-$tag,2026-10-15,7.00,Synthetic pre-period row\n"], 201,
    static fn(array $v): bool => $v['imported'] === 1);
$t->checkModule('pre-period items cannot offset an in-period difference', $a, $app, 'POST', $stPath,
    ['bankAccountId' => $stBank, 'cutoff' => '2026-11-30', 'statementBalanceMinor' => 8000,
        'statementDate' => '2026-11-30', 'periodFrom' => '2026-11-01', 'periodThrough' => '2026-11-30'], 200,
    static fn(array $v): bool => $v['status'] === 'difference' && $v['ledgerBalanceMinor'] === 15900
        && $v['differenceMinor'] === -7900 && $v['pendingStatementOnlyMinor'] === 3000
        && $v['pendingLedgerOnlyMinor'] === 10000 && $v['unresolvedDifferenceMinor'] === -900
        && count($v['pending']) === 2);

// More pending bank rows than the detail cap: totals stay exact, the list is bounded, the
// result is unknown (never a difference computed from a truncated list), even without evidence.
$capSpace = $t->check('cap diagnostic create space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic cap diagnostic', 'kind' => 'personal', 'currency' => 'BRL'], 201);
$capBase = '/spaces/' . (int)$capSpace['id'];
$capBank = 0;
foreach ($t->check('cap diagnostic accounts', $a, 'GET', $capBase . '/accounts', null, 200)['accounts'] as $account) {
    if ($account['code'] === '1000') {
        $capBank = (int)$account['id'];
    }
}
foreach ([0, 300] as $offset) {
    $capCsv = "id,date,amount,description\n";
    for ($i = $offset; $i < $offset + 300; ++$i) {
        $capCsv .= "cap-$i-$tag,2026-11-10,1.00,Synthetic cap row\n";
    }
    $t->checkModule('cap diagnostic import batch ' . $offset, $a, $app, 'POST', $capBase . '/imports',
        ['bankAccountId' => $capBank, 'csv' => $capCsv], 201, static fn(array $v): bool => $v['imported'] === 300);
}
$t->checkModule('600 pending rows return bounded detail and exact totals', $a, $app, 'POST', $capBase . '/statement-balance',
    ['bankAccountId' => $capBank, 'cutoff' => '2026-11-30'], 200,
    static function (array $v): bool {
        $ids = array_column($v['pending'], 'id');
        $sorted = $ids;
        sort($sorted, SORT_NATURAL);
        return $v['status'] === 'unknown' && count($v['pending']) === 500
            && count(array_unique($ids)) === 500
            && array_unique(array_column($v['pending'], 'side')) === ['statement_only']
            && array_unique(array_column($v['pending'], 'kind')) === ['bank_transaction']
            && $ids === $sorted
            && $v['pendingStatementOnlyMinor'] === 60000 && $v['unresolvedDifferenceMinor'] === null
            && in_array('pending_evidence_truncated', $v['unknownReasons'], true);
    });

// Truncated detail whose capped rows would exceed the exact bound still returns unknown,
// and SQL totals beyond the bound are reported as null instead of unsafe numbers.
$bigSpace = $t->check('big cap diagnostic create space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic big cap diagnostic', 'kind' => 'personal', 'currency' => 'BRL'], 201);
$bigBase = '/spaces/' . (int)$bigSpace['id'];
$bigBank = 0;
foreach ($t->check('big cap diagnostic accounts', $a, 'GET', $bigBase . '/accounts', null, 200)['accounts'] as $account) {
    if ($account['code'] === '1000') {
        $bigBank = (int)$account['id'];
    }
}
foreach ([0, 300] as $offset) {
    $bigCsv = "id,date,amount,description\n";
    for ($i = $offset; $i < $offset + 300; ++$i) {
        $bigCsv .= "big-$i-$tag,2026-11-10,200000000.00,Synthetic big row\n";
    }
    $t->checkModule('big cap diagnostic import batch ' . $offset, $a, $app, 'POST', $bigBase . '/imports',
        ['bankAccountId' => $bigBank, 'csv' => $bigCsv], 201, static fn(array $v): bool => $v['imported'] === 300);
}
$t->checkModule('capped detail beyond the bound stays unknown with null totals', $a, $app, 'POST', $bigBase . '/statement-balance',
    ['bankAccountId' => $bigBank, 'cutoff' => '2026-11-30'], 200,
    static fn(array $v): bool => $v['status'] === 'unknown' && count($v['pending']) === 500
        && $v['pendingStatementOnlyMinor'] === null && $v['unresolvedDifferenceMinor'] === null
        && in_array('pending_evidence_truncated', $v['unknownReasons'], true)
        && in_array('pending_totals_out_of_range', $v['unknownReasons'], true));

// ---- Review repairs: exact input, bounded unknown results, OFX evidence, multi-leg journals ----
$fxIds = \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT;
$fxDb = \OC::$server->get(\OCP\IDBConnection::class);
$fxSpace = static function (string $name) use ($t, $a): array {
    $space = $t->check('repair create space ' . $name, $a, 'POST', '/spaces',
        ['name' => 'Synthetic repair ' . $name, 'kind' => 'personal', 'currency' => 'BRL'], 201);
    $base = '/spaces/' . (int)$space['id'];
    $codes = [];
    foreach ($t->check('repair accounts ' . $name, $a, 'GET', $base . '/accounts', null, 200)['accounts'] as $account) {
        $codes[$account['code']] = (int)$account['id'];
    }
    return [(int)$space['id'], $base, $codes];
};
$fxPost = static fn(string $base, array $codes, string $label, int $amount, string $day): array =>
    $t->check($label, $a, 'POST', $base . '/journals', ['debitId' => $codes['1000'], 'creditId' => $codes['4000'],
        'amountMinor' => $amount, 'date' => $day, 'memo' => 'Synthetic ' . $label,
        'externalKey' => 'fx:' . str_replace(' ', '-', $label) . ':' . $tag], 201);
// Fixture-only: add a balanced pair of legs to an existing synthetic journal.
$fxLegs = static function (int $spaceId, int $journalId, int $bank, int $counter, int $amount) use ($fxDb, $fxIds): void {
    foreach ([[$bank, $amount], [$counter, -$amount]] as [$account, $value]) {
        $ins = $fxDb->getQueryBuilder();
        $ins->insert('lf_postings')->values([
            'space_id' => $ins->createNamedParameter($spaceId, $fxIds),
            'journal_id' => $ins->createNamedParameter($journalId, $fxIds),
            'account_id' => $ins->createNamedParameter($account, $fxIds),
            'amount_minor' => $ins->createNamedParameter($value, $fxIds),
            'currency' => $ins->createNamedParameter('BRL'),
        ])->executeStatement();
    }
};
$fxEvidence = ['cutoff' => '2026-11-30', 'statementDate' => '2026-11-30',
    'periodFrom' => '2026-11-01', 'periodThrough' => '2026-11-30'];

// Exact minor-unit input. Ledger 10000 (one journal, no bank row).
[$vxId, $vxBase, $vxCodes] = $fxSpace('amount');
$vxBank = $vxCodes['1000'];
$fxPost($vxBase, $vxCodes, 'amount journal', 10000, '2026-11-20');
$vxPath = $vxBase . '/statement-balance';
foreach ([12.5, 10000.5, '12.5', '1e2', 'abc', '0x10', ' 100', '+100', '1_000', 9000000000001, 100.0, ''] as $bad) {
    $t->checkModule('fractional, exponent or non-numeric balance is rejected: ' . json_encode($bad), $a, $app, 'POST',
        $vxPath, $fxEvidence + ['bankAccountId' => $vxBank, 'statementBalanceMinor' => $bad], 422,
        static fn(array $v): bool => $v['error'] === 'invalid_statement_amount');
}
// An empty string is a supplied (invalid) balance, not an omitted one, even without a date.
$t->checkModule('empty string balance without a date is rejected', $a, $app, 'POST', $vxPath,
    ['bankAccountId' => $vxBank, 'cutoff' => '2026-11-30', 'statementBalanceMinor' => ''], 422,
    static fn(array $v): bool => $v['error'] === 'invalid_statement_amount');
// Compatibility tolerance outside the generated schema (integer|null): canonical text is read exactly.
$t->checkModule('compat tolerance (not in generated schema): text zero is accepted evidence', $a, $app, 'POST', $vxPath,
    $fxEvidence + ['bankAccountId' => $vxBank, 'statementBalanceMinor' => '0'], 200,
    static fn(array $v): bool => $v['statementBalanceMinor'] === 0);
$t->checkModule('omitted balance reports the missing reason', $a, $app, 'POST', $vxPath,
    ['bankAccountId' => $vxBank, 'cutoff' => '2026-11-30'], 200,
    static fn(array $v): bool => $v['status'] === 'unknown' && in_array('missing_statement_balance', $v['unknownReasons'], true));
$t->checkModule('integer balance is accepted (control)', $a, $app, 'POST', $vxPath,
    $fxEvidence + ['bankAccountId' => $vxBank, 'statementBalanceMinor' => 10000], 200,
    static fn(array $v): bool => $v['statementBalanceMinor'] === 10000 && $v['ledgerBalanceMinor'] === 10000);
// Compatibility tolerance outside the generated schema (integer|null).
$t->checkModule('compat tolerance (not in generated schema): canonical integer text is accepted', $a, $app, 'POST', $vxPath,
    $fxEvidence + ['bankAccountId' => $vxBank, 'statementBalanceMinor' => '10000'], 200,
    static fn(array $v): bool => $v['statementBalanceMinor'] === 10000);
$t->checkModule('zero is accepted evidence, not missing', $a, $app, 'POST', $vxPath,
    $fxEvidence + ['bankAccountId' => $vxBank, 'statementBalanceMinor' => 0], 200,
    static fn(array $v): bool => $v['statementBalanceMinor'] === 0 && $v['differenceMinor'] === -10000);
$t->checkModule('omitted balance stays unknown', $a, $app, 'POST', $vxPath,
    ['bankAccountId' => $vxBank, 'cutoff' => '2026-11-30'], 200,
    static fn(array $v): bool => $v['status'] === 'unknown' && $v['statementBalanceMinor'] === null);
// Without a period start the ledger-only total was never evaluated: null, not 0.
$t->checkModule('no period start leaves the ledger-only total null', $a, $app, 'POST', $vxPath,
    ['bankAccountId' => $vxBank, 'cutoff' => '2026-11-30', 'statementBalanceMinor' => 10000,
        'statementDate' => '2026-11-30'], 200,
    static fn(array $v): bool => $v['status'] === 'unknown' && $v['pendingLedgerOnlyMinor'] === null
        && $v['unresolvedDifferenceMinor'] === null
        && in_array('incomplete_statement_coverage', $v['unknownReasons'], true));
$t->checkModule('with a period the same fixture reports the signed ledger-only amount', $a, $app, 'POST', $vxPath,
    $fxEvidence + ['bankAccountId' => $vxBank, 'statementBalanceMinor' => 10000], 200,
    static fn(array $v): bool => $v['pendingLedgerOnlyMinor'] === 10000);

// Multi-leg journal: legs +5000 and +7000 on the bank account, bank row +5000 matched.
// Ledger 12000, statement 5000: difference -7000, ledger-only 12000 - 5000 = 7000, unresolved 0.
[$mlId, $mlBase, $mlCodes] = $fxSpace('multi leg');
$mlBank = $mlCodes['1000'];
$mlJournal = $fxPost($mlBase, $mlCodes, 'multi leg journal', 5000, '2026-11-10');
$fxLegs($mlId, (int)$mlJournal['id'], $mlBank, $mlCodes['4000'], 7000);
$t->checkModule('multi leg import', $a, $app, 'POST', $mlBase . '/imports',
    ['bankAccountId' => $mlBank, 'csv' => "id,date,amount,description\nml-a-$tag,2026-11-10,50.00,Synthetic leg\n"], 201,
    static fn(array $v): bool => $v['imported'] === 1);
$mlRow = $t->checkModule('multi leg rows', $a, $app, 'GET', $mlBase . '/transactions', null, 200)['transactions'][0];
$t->checkModule('multi leg match', $a, $app, 'POST', $mlBase . '/transactions/' . $mlRow['id'] . '/match',
    ['journalId' => $mlJournal['id']], 200);
$t->checkModule('uncovered leg of a partly matched journal stays ledger-only', $a, $app, 'POST', $mlBase . '/statement-balance',
    $fxEvidence + ['bankAccountId' => $mlBank, 'statementBalanceMinor' => 5000], 200,
    static fn(array $v): bool => $v['status'] === 'matched' && $v['ledgerBalanceMinor'] === 12000
        && $v['differenceMinor'] === -7000 && $v['pendingLedgerOnlyMinor'] === 7000
        && $v['pendingStatementOnlyMinor'] === 0 && $v['unresolvedDifferenceMinor'] === 0
        && count($v['pending']) === 1 && $v['pending'][0]['amountMinor'] === 7000
        && $v['pending'][0]['transferId'] !== null && $v['matched']['count'] === 1);
$t->checkModule('wrong statement balance is not hidden by the matched journal', $a, $app, 'POST', $mlBase . '/statement-balance',
    $fxEvidence + ['bankAccountId' => $mlBank, 'statementBalanceMinor' => 12000], 200,
    static fn(array $v): bool => $v['status'] === 'difference' && $v['differenceMinor'] === 0
        && $v['pendingLedgerOnlyMinor'] === 7000 && $v['unresolvedDifferenceMinor'] === 7000);
// Control: a fully matched single-leg journal contributes no ledger-only item.
$mlSingle = $fxPost($mlBase, $mlCodes, 'multi leg single', 100, '2026-11-12');
$t->checkModule('multi leg single import', $a, $app, 'POST', $mlBase . '/imports',
    ['bankAccountId' => $mlBank, 'csv' => "id,date,amount,description\nml-b-$tag,2026-11-12,1.00,Synthetic single\n"], 201);
foreach ($t->checkModule('multi leg single rows', $a, $app, 'GET', $mlBase . '/transactions', null, 200)['transactions'] as $row) {
    if ($row['external_id'] === 'ml-b-' . $tag) {
        $t->checkModule('multi leg single match', $a, $app, 'POST', $mlBase . '/transactions/' . $row['id'] . '/match',
            ['journalId' => $mlSingle['id']], 200);
    }
}
$t->checkModule('single leg fully matched stays excluded', $a, $app, 'POST', $mlBase . '/statement-balance',
    $fxEvidence + ['bankAccountId' => $mlBank, 'statementBalanceMinor' => 5100], 200,
    static fn(array $v): bool => $v['status'] === 'matched' && $v['pendingLedgerOnlyMinor'] === 7000
        && count($v['pending']) === 1 && $v['matched']['count'] === 2);

// Cumulative ledger balance above the per-entry bound: bounded unknown, never a 422.
[$brId, $brBase, $brCodes] = $fxSpace('book range');
$brBank = $brCodes['1000'];
$brJournal = $fxPost($brBase, $brCodes, 'book range journal', 100, '2026-11-20');
$fxLegs($brId, (int)$brJournal['id'], $brBank, $brCodes['4000'], 9000000000000);
$fxLegs($brId, (int)$brJournal['id'], $brBank, $brCodes['4000'], 9000000000000);
$t->checkModule('out-of-range ledger balance without evidence is unknown', $a, $app, 'POST', $brBase . '/statement-balance',
    ['bankAccountId' => $brBank, 'cutoff' => '2026-11-30'], 200,
    static fn(array $v): bool => $v['status'] === 'unknown' && $v['ledgerBalanceMinor'] === null
        && in_array('book_balance_out_of_range', $v['unknownReasons'], true)
        && in_array('missing_statement_balance', $v['unknownReasons'], true)
        && !in_array('mixed_currency_postings', $v['unknownReasons'], true));
$t->checkModule('out-of-range ledger balance with evidence is unknown', $a, $app, 'POST', $brBase . '/statement-balance',
    $fxEvidence + ['bankAccountId' => $brBank, 'statementBalanceMinor' => 100], 200,
    static fn(array $v): bool => $v['status'] === 'unknown' && $v['unresolvedDifferenceMinor'] === null
        && in_array('book_balance_out_of_range', $v['unknownReasons'], true));

// Truncated pending evidence with an out-of-range difference (+9e12 vs -9e12): bounded unknown.
[$tdId, $tdBase, $tdCodes] = $fxSpace('truncated difference');
$tdBank = $tdCodes['1000'];
$tdJournal = $t->check('truncated difference journal', $a, 'POST', $tdBase . '/journals',
    ['debitId' => $tdCodes['5000'], 'creditId' => $tdBank, 'amountMinor' => 100, 'date' => '2026-11-20',
        'memo' => 'Synthetic outflow', 'externalKey' => 'fx:td:' . $tag], 201);
$fxLegs($tdId, (int)$tdJournal['id'], $tdBank, $tdCodes['5000'], -8999999999900);
foreach ([0, 300] as $offset) {
    $tdCsv = "id,date,amount,description\n";
    for ($i = $offset; $i < $offset + 300; ++$i) {
        $tdCsv .= "td-$i-$tag,2026-11-10,1.00,Synthetic truncated row\n";
    }
    $t->checkModule('truncated difference import ' . $offset, $a, $app, 'POST', $tdBase . '/imports',
        ['bankAccountId' => $tdBank, 'csv' => $tdCsv], 201, static fn(array $v): bool => $v['imported'] === 300);
}
$t->checkModule('truncated evidence with out-of-range difference is unknown, not 422', $a, $app, 'POST', $tdBase . '/statement-balance',
    $fxEvidence + ['bankAccountId' => $tdBank, 'statementBalanceMinor' => 9000000000000], 200,
    static fn(array $v): bool => $v['status'] === 'unknown' && $v['ledgerBalanceMinor'] === -9000000000000
        && $v['differenceMinor'] === null && $v['unresolvedDifferenceMinor'] === null
        && in_array('pending_evidence_truncated', $v['unknownReasons'], true) && count($v['pending']) === 500);
$t->checkModule('truncated evidence with a small difference stays unknown (control)', $a, $app, 'POST', $tdBase . '/statement-balance',
    $fxEvidence + ['bankAccountId' => $tdBank, 'statementBalanceMinor' => -9000000000000], 200,
    static fn(array $v): bool => $v['status'] === 'unknown' && $v['unresolvedDifferenceMinor'] === null
        && in_array('pending_evidence_truncated', $v['unknownReasons'], true));

// Two valid 5e12 statement-only rows: totals leave the exact bound without truncation.
[$toId, $toBase, $toCodes] = $fxSpace('totals range');
$toBank = $toCodes['1000'];
$t->checkModule('totals range import', $a, $app, 'POST', $toBase . '/imports',
    ['bankAccountId' => $toBank, 'csv' => "id,date,amount,description\n"
        . "to-a-$tag,2026-11-10,50000000000.00,Synthetic large A\n"
        . "to-b-$tag,2026-11-11,50000000000.00,Synthetic large B\n"], 201,
    static fn(array $v): bool => $v['imported'] === 2);
$toCheck = static fn(array $v): bool => $v['status'] === 'unknown' && count($v['pending']) === 2
    && $v['pendingStatementOnlyMinor'] === null && $v['unresolvedDifferenceMinor'] === null
    && in_array('pending_totals_out_of_range', $v['unknownReasons'], true)
    && !in_array('pending_evidence_truncated', $v['unknownReasons'], true);
$t->checkModule('out-of-range pending totals with a checkpoint are unknown', $a, $app, 'POST', $toBase . '/statement-balance',
    $fxEvidence + ['bankAccountId' => $toBank, 'statementBalanceMinor' => 0], 200, $toCheck);
$t->checkModule('out-of-range pending totals without a checkpoint are unknown', $a, $app, 'POST', $toBase . '/statement-balance',
    ['bankAccountId' => $toBank, 'cutoff' => '2026-11-30'], 200, $toCheck);

// Matched rows booked before periodFrom cannot cover in-period journals (synthetic, hand-calculated).
//   JA +10000 effective 2026-11-20 matched to a row booked 2026-11-01 (exactly periodFrom): covered.
//   JB +4000 effective 2026-11-20 matched to a row booked 2026-10-31 (one day before): ledger-only +4000.
//   Ledger = 14000; statement 14000 => difference 0; unresolved = 0 - 0 + 4000 = 4000 (explicit mode).
[$lbId, $lbBase, $lbCodes] = $fxSpace('lower bound');
$lbBank = $lbCodes['1000'];
$lbJa = $fxPost($lbBase, $lbCodes, 'lower bound a', 10000, '2026-11-20');
$lbJb = $fxPost($lbBase, $lbCodes, 'lower bound b', 4000, '2026-11-20');
$t->checkModule('lower bound import rows', $a, $app, 'POST', $lbBase . '/imports',
    ['bankAccountId' => $lbBank, 'csv' => "id,date,amount,description\n"
        . "lb-a-$tag,2026-11-01,100.00,Synthetic boundary row\n"
        . "lb-b-$tag,2026-10-31,40.00,Synthetic pre-period row\n"], 201,
    static fn(array $v): bool => $v['imported'] === 2);
$lbRows = [];
foreach ($t->checkModule('lower bound read rows', $a, $app, 'GET', $lbBase . '/transactions', null, 200)['transactions'] as $row) {
    $lbRows[$row['external_id']] = $row;
}
foreach ([['lb-a-', $lbJa], ['lb-b-', $lbJb]] as [$prefix, $journal]) {
    $t->checkModule('lower bound match ' . $prefix, $a, $app, 'POST',
        $lbBase . '/transactions/' . $lbRows[$prefix . $tag]['id'] . '/match', ['journalId' => $journal['id']], 200);
}
$lbExplicit = ['bankAccountId' => $lbBank, 'cutoff' => '2026-11-30', 'statementBalanceMinor' => 14000,
    'statementDate' => '2026-11-30', 'periodFrom' => '2026-11-01', 'periodThrough' => '2026-11-30'];
$t->checkModule('explicit mode: a pre-period matched row does not cover its in-period journal', $a, $app, 'POST',
    $lbBase . '/statement-balance', $lbExplicit, 200,
    static fn(array $v): bool => $v['ledgerBalanceMinor'] === 14000 && $v['differenceMinor'] === 0
        && $v['pendingLedgerOnlyMinor'] === 4000 && $v['pendingStatementOnlyMinor'] === 0
        && $v['unresolvedDifferenceMinor'] === 4000 && $v['status'] === 'difference'
        && $v['matched']['count'] === 1 && $v['matched']['amountMinor'] === 10000
        && in_array((int)$lbJb['id'], array_column($v['pending'], 'journalId'), true)
        && !in_array((int)$lbJa['id'], array_column($v['pending'], 'journalId'), true));
$lbOfx = '<OFX><STMTRS><CURDEF>BRL</CURDEF><BANKTRANLIST><DTSTART>20261101</DTSTART><DTEND>20261130</DTEND>'
    . '<STMTTRN><DTPOSTED>20261101</DTPOSTED><TRNAMT>100.00</TRNAMT><FITID>lb-a-' . $tag . '</FITID><NAME>Synthetic a</NAME></STMTTRN>'
    . '<STMTTRN><DTPOSTED>20261031</DTPOSTED><TRNAMT>40.00</TRNAMT><FITID>lb-b-' . $tag . '</FITID><NAME>Synthetic b</NAME></STMTTRN>'
    . '</BANKTRANLIST><LEDGERBAL><BALAMT>100.00</BALAMT><DTASOF>20261130</DTASOF></LEDGERBAL></STMTRS></OFX>';
$t->checkModule('ofx mode: a pre-period matched row does not cover its in-period journal', $a, $app, 'POST',
    $lbBase . '/statement-balance', ['bankAccountId' => $lbBank, 'cutoff' => '2026-11-30', 'ofx' => $lbOfx], 200,
    static fn(array $v): bool => $v['ledgerBalanceMinor'] === 14000 && $v['pendingLedgerOnlyMinor'] === 4000
        && $v['pendingStatementOnlyMinor'] === 0
        && $v['matched']['count'] === 1 && $v['matched']['amountMinor'] === 10000
        && in_array((int)$lbJb['id'], array_column($v['pending'], 'journalId'), true)
        && !in_array((int)$lbJa['id'], array_column($v['pending'], 'journalId'), true));

// OFX evidence: the statement side comes from the submitted file, read-only.
[$oxId, $oxBase, $oxCodes] = $fxSpace('ofx');
$oxBank = $oxCodes['1000'];
$fxPost($oxBase, $oxCodes, 'ofx journal', 10000, '2026-11-20');
$oxOfx = static fn(string $fitid): string => '<OFX><STMTRS><CURDEF>BRL</CURDEF><BANKTRANLIST><DTSTART>20261101</DTSTART>'
    . '<DTEND>20261130</DTEND><STMTTRN><DTPOSTED>20261120</DTPOSTED><TRNAMT>100.00</TRNAMT><FITID>' . $fitid
    . '</FITID><NAME>Synthetic ofx movement</NAME></STMTTRN></BANKTRANLIST><LEDGERBAL><BALAMT>100.00</BALAMT>'
    . '<DTASOF>20261130</DTASOF></LEDGERBAL></STMTRS></OFX>';
$t->checkModule('ofx not stored: a stored row absent from the file is not counted', $a, $app, 'POST', $oxBase . '/imports',
    ['bankAccountId' => $oxBank, 'csv' => "id,date,amount,description\nox-extra-$tag,2026-11-25,-15.00,Synthetic absent row\n"], 201);
$oxBefore = $t->checkModule('ofx rows before', $a, $app, 'GET', $oxBase . '/transactions', null, 200);
$t->checkModule('ofx movement not yet imported is pending statement evidence', $a, $app, 'POST', $oxBase . '/statement-balance',
    ['bankAccountId' => $oxBank, 'cutoff' => '2026-11-30', 'ofx' => $oxOfx('ox-1-' . $tag)], 200,
    static fn(array $v): bool => $v['status'] === 'matched' && $v['ledgerBalanceMinor'] === 10000
        && $v['pendingStatementOnlyMinor'] === 10000 && $v['pendingLedgerOnlyMinor'] === 10000
        && $v['unresolvedDifferenceMinor'] === 0 && $v['statementEvidence']['kind'] === 'ofx'
        && in_array('statement_movement', array_column($v['pending'], 'kind'), true)
        && !in_array(-1500, array_column($v['pending'], 'amountMinor'), true));
$t->checkModule('ofx diagnostic wrote no bank rows', $a, $app, 'GET', $oxBase . '/transactions', null, 200,
    static fn(array $v): bool => $v === $oxBefore);
$t->checkModule('ofx import of the same file keeps the result consistent', $a, $app, 'POST', $oxBase . '/imports',
    ['bankAccountId' => $oxBank, 'format' => 'ofx', 'ofx' => $oxOfx('ox-1-' . $tag)], 201);
$t->checkModule('ofx after import dedupes by id and amount', $a, $app, 'POST', $oxBase . '/statement-balance',
    ['bankAccountId' => $oxBank, 'cutoff' => '2026-11-30', 'ofx' => $oxOfx('ox-1-' . $tag)], 200,
    static fn(array $v): bool => $v['status'] === 'matched' && $v['unresolvedDifferenceMinor'] === 0
        && in_array('bank_transaction', array_column($v['pending'], 'kind'), true)
        && !in_array('statement_movement', array_column($v['pending'], 'kind'), true));

// Running sums are not range-checked: +5e12, +5e12, -5e12 (final +5e12) against statement 5e12, book 0.
[$rsId, $rsBase, $rsCodes] = $fxSpace('running sums');
$rsBank = $rsCodes['1000'];
$fxOfx = static function (array $movements, string $balance): string {
    $xml = '<OFX><STMTRS><CURDEF>BRL</CURDEF><BANKTRANLIST><DTSTART>20261101</DTSTART><DTEND>20261130</DTEND>';
    foreach ($movements as [$fitid, $day, $amount]) {
        $xml .= '<STMTTRN><DTPOSTED>' . $day . '</DTPOSTED><TRNAMT>' . $amount . '</TRNAMT><FITID>' . $fitid
            . '</FITID><NAME>Synthetic movement</NAME></STMTTRN>';
    }
    return $xml . '</BANKTRANLIST><LEDGERBAL><BALAMT>' . $balance . '</BALAMT><DTASOF>20261130</DTASOF></LEDGERBAL></STMTRS></OFX>';
};
$t->checkModule('intermediate running sums beyond the bound still match on the final total', $a, $app, 'POST',
    $rsBase . '/statement-balance', ['bankAccountId' => $rsBank, 'cutoff' => '2026-11-30', 'ofx' => $fxOfx([
        ["rs-a-$tag", '20261105', '50000000000.00'], ["rs-b-$tag", '20261106', '50000000000.00'],
        ["rs-c-$tag", '20261107', '-50000000000.00']], '50000000000.00')], 200,
    static fn(array $v): bool => $v['status'] === 'matched' && $v['differenceMinor'] === 5000000000000
        && $v['pendingStatementOnlyMinor'] === 5000000000000 && $v['unresolvedDifferenceMinor'] === 0);
$t->checkModule('a genuinely out-of-range final total is bounded unknown (control)', $a, $app, 'POST',
    $rsBase . '/statement-balance', ['bankAccountId' => $rsBank, 'cutoff' => '2026-11-30', 'ofx' => $fxOfx([
        ["rs-d-$tag", '20261105', '50000000000.00'], ["rs-e-$tag", '20261106', '50000000000.00']], '0.00')], 200,
    static fn(array $v): bool => $v['status'] === 'unknown' && $v['unresolvedDifferenceMinor'] === null
        && in_array('pending_totals_out_of_range', $v['unknownReasons'], true));

// Oversized journal nets that offset each other, with a period and no checkpoint: bounded unknown.
[$ojId, $ojBase, $ojCodes] = $fxSpace('oversized nets');
$ojBank = $ojCodes['1000'];
$ojA = $fxPost($ojBase, $ojCodes, 'oversized net a', 100, '2026-11-10');
$fxLegs($ojId, (int)$ojA['id'], $ojBank, $ojCodes['4000'], 9000000000000);
$ojB = $t->check('oversized net b', $a, 'POST', $ojBase . '/journals',
    ['debitId' => $ojCodes['5000'], 'creditId' => $ojBank, 'amountMinor' => 100, 'date' => '2026-11-11',
        'memo' => 'Synthetic oversized b', 'externalKey' => 'fx:oj-b:' . $tag], 201);
$fxLegs($ojId, (int)$ojB['id'], $ojBank, $ojCodes['5000'], -9000000000000);
$t->checkModule('oversized offsetting journal nets without a checkpoint are unknown, not 422', $a, $app, 'POST',
    $ojBase . '/statement-balance',
    ['bankAccountId' => $ojBank, 'cutoff' => '2026-11-30', 'periodFrom' => '2026-11-01', 'periodThrough' => '2026-11-30'], 200,
    static fn(array $v): bool => $v['status'] === 'unknown' && $v['differenceMinor'] === null
        && $v['unresolvedDifferenceMinor'] === null
        && in_array('missing_statement_balance', $v['unknownReasons'], true)
        && in_array('difference_out_of_range', $v['unknownReasons'], true));
$t->checkModule('an invalid checkpoint amount still fails with 422', $a, $app, 'POST', $ojBase . '/statement-balance',
    $fxEvidence + ['bankAccountId' => $ojBank, 'statementBalanceMinor' => 9000000000001], 422,
    static fn(array $v): bool => $v['error'] === 'invalid_statement_amount');

// OFX coverage: only matches the submitted file covers reduce ledger-only and count as matched.
[$ocId, $ocBase, $ocCodes] = $fxSpace('ofx coverage');
$ocBank = $ocCodes['1000'];
$ocJournal = $fxPost($ocBase, $ocCodes, 'ofx coverage journal', 10000, '2026-11-20');
$t->checkModule('ofx coverage import', $a, $app, 'POST', $ocBase . '/imports',
    ['bankAccountId' => $ocBank, 'csv' => "id,date,amount,description\noc-1-$tag,2026-11-20,100.00,Synthetic covered\n"], 201);
$ocRow = $t->checkModule('ofx coverage rows', $a, $app, 'GET', $ocBase . '/transactions', null, 200)['transactions'][0];
$t->checkModule('ofx coverage match', $a, $app, 'POST', $ocBase . '/transactions/' . $ocRow['id'] . '/match',
    ['journalId' => $ocJournal['id']], 200);
$t->checkModule('a matched row absent from the file does not cover the journal', $a, $app, 'POST', $ocBase . '/statement-balance',
    ['bankAccountId' => $ocBank, 'cutoff' => '2026-11-30', 'ofx' => $fxOfx([["oc-other-$tag", '20261121', '1.00']], '1.00')], 200,
    static fn(array $v): bool => $v['pendingLedgerOnlyMinor'] === 10000 && $v['matched']['count'] === 0
        && $v['matched']['amountMinor'] === 0 && $v['pendingStatementOnlyMinor'] === 100
        && $v['status'] === 'matched' && $v['unresolvedDifferenceMinor'] === 0);
$t->checkModule('the same OFX including the movement nets it as matched (control)', $a, $app, 'POST', $ocBase . '/statement-balance',
    ['bankAccountId' => $ocBank, 'cutoff' => '2026-11-30', 'ofx' => $fxOfx(
        [["oc-1-$tag", '20261120', '100.00'], ["oc-other-$tag", '20261121', '1.00']], '101.00')], 200,
    static fn(array $v): bool => $v['pendingLedgerOnlyMinor'] === 0 && $v['matched']['count'] === 1
        && $v['matched']['amountMinor'] === 10000 && $v['status'] === 'matched' && $v['unresolvedDifferenceMinor'] === 0);
$t->checkModule('a request without OFX keeps the stored-evidence totals', $a, $app, 'POST', $ocBase . '/statement-balance',
    $fxEvidence + ['bankAccountId' => $ocBank, 'statementBalanceMinor' => 10000], 200,
    static fn(array $v): bool => $v['matched']['count'] === 1 && $v['pendingLedgerOnlyMinor'] === 0);

// A stored match booked after the cutoff is not suppressed on the OFX side (same cutoff rule as the ledger side).
[$lcId, $lcBase, $lcCodes] = $fxSpace('late booking');
$lcBank = $lcCodes['1000'];
$lcJournal = $fxPost($lcBase, $lcCodes, 'late booking journal', 10000, '2026-11-20');
$t->checkModule('late booking import', $a, $app, 'POST', $lcBase . '/imports',
    ['bankAccountId' => $lcBank, 'csv' => "id,date,amount,description\nlc-1-$tag,2026-12-01,100.00,Synthetic late booked\n"], 201);
$lcRow = $t->checkModule('late booking rows', $a, $app, 'GET', $lcBase . '/transactions', null, 200)['transactions'][0];
$t->checkModule('late booking match', $a, $app, 'POST', $lcBase . '/transactions/' . $lcRow['id'] . '/match',
    ['journalId' => $lcJournal['id']], 200);
$t->checkModule('a late-booked stored match stays statement-only and offsets the ledger-only journal', $a, $app, 'POST',
    $lcBase . '/statement-balance', ['bankAccountId' => $lcBank, 'cutoff' => '2026-11-30',
        'ofx' => $fxOfx([["lc-1-$tag", '20261120', '100.00']], '100.00')], 200,
    static fn(array $v): bool => $v['status'] === 'matched' && $v['unresolvedDifferenceMinor'] === 0
        && $v['pendingStatementOnlyMinor'] === 10000 && $v['pendingLedgerOnlyMinor'] === 10000);
$t->checkModule('an OFX date-mismatch item keeps its journal drill-down', $a, $app, 'POST',
    $lcBase . '/statement-balance', ['bankAccountId' => $lcBank, 'cutoff' => '2026-11-30',
        'ofx' => $fxOfx([["lc-1-$tag", '20261120', '100.00']], '100.00')], 200,
    static fn(array $v): bool => count(array_filter($v['pending'] ?? [],
        static fn(array $p): bool => $p['side'] === 'statement_only'
            && $p['kind'] === 'bank_transaction_date_mismatch'
            && $p['journalId'] === (int)$lcJournal['id'])) === 1);
// Case-variant FITIDs resolving to one stored row (case-insensitive databases) claim it only once.
[$cvId, $cvBase, $cvCodes] = $fxSpace('case variant');
$cvBank = $cvCodes['1000'];
$cvJournal = $fxPost($cvBase, $cvCodes, 'case variant journal', 10000, '2026-11-20');
$t->checkModule('case variant import', $a, $app, 'POST', $cvBase . '/imports',
    ['bankAccountId' => $cvBank, 'csv' => "id,date,amount,description\ncv-1-$tag,2026-11-20,100.00,Synthetic case variant\n"], 201);
$cvRow = $t->checkModule('case variant rows', $a, $app, 'GET', $cvBase . '/transactions', null, 200)['transactions'][0];
$cvOfx = $fxOfx([["cv-1-$tag", '20261120', '100.00'], [strtoupper("cv-1-$tag"), '20261120', '100.00']], '200.00');
$t->checkModule('case-variant ids against an ineligible stored row never repeat a pending id', $a, $app, 'POST',
    $cvBase . '/statement-balance', ['bankAccountId' => $cvBank, 'cutoff' => '2026-11-30', 'ofx' => $cvOfx], 200,
    static fn(array $v): bool => $v['pendingStatementOnlyMinor'] === 20000
        && count($v['pending'] ?? []) === 3
        && count(array_filter($v['pending'] ?? [], static fn(array $p): bool => $p['side'] === 'statement_only')) === 2
        && count(array_filter($v['pending'] ?? [], static fn(array $p): bool => $p['side'] === 'ledger_only')) === 1
        && count(array_unique(array_column($v['pending'] ?? [], 'id'))) === count($v['pending'] ?? []));
$t->checkModule('case variant match', $a, $app, 'POST', $cvBase . '/transactions/' . $cvRow['id'] . '/match',
    ['journalId' => $cvJournal['id']], 200);
$t->checkModule('case-variant ids against an eligible stored row count the second movement as statement-only', $a, $app, 'POST',
    $cvBase . '/statement-balance', ['bankAccountId' => $cvBank, 'cutoff' => '2026-11-30', 'ofx' => $cvOfx], 200,
    static fn(array $v): bool => $v['matched']['count'] === 1 && $v['matched']['amountMinor'] === 10000
        && $v['pendingStatementOnlyMinor'] === 10000 && $v['pendingLedgerOnlyMinor'] === 0
        && $v['status'] === 'matched' && $v['unresolvedDifferenceMinor'] === 0);
if ($declaredEquality === 'case-insensitive') {
    // Both spellings must resolve to the single stored row before the claim-once
    // guard is meaningful: re-importing the upper-case id is skipped as a replay.
    $upperId = strtoupper("cv-1-$tag");
    $t->checkModule('the upper-case FITID resolves to the stored row (case-insensitive equality)', $a, $app, 'POST',
        $cvBase . '/imports',
        ['bankAccountId' => $cvBank, 'csv' => "id,date,amount,description\n$upperId,2026-11-20,100.00,Synthetic case variant\n"], 201,
        static fn(array $v): bool => $v['imported'] === 0 && $v['skipped'] === 1);
    $t->checkModule('with both ids resolving to one row exactly one movement claims it', $a, $app, 'POST',
        $cvBase . '/statement-balance', ['bankAccountId' => $cvBank, 'cutoff' => '2026-11-30', 'ofx' => $cvOfx], 200,
        static fn(array $v): bool => $v['matched']['count'] === 1 && $v['matched']['amountMinor'] === 10000
            && $v['pendingStatementOnlyMinor'] === 10000
            && count(array_filter($v['pending'] ?? [], static fn(array $p): bool => $p['side'] === 'statement_only')) === 1);
}
// A valid statement with period and balance but zero movements is diagnosable; import still rejects it.
[$zeId, $zeBase, $zeCodes] = $fxSpace('zero movement');
$zeBank = $zeCodes['1000'];
$zeOfx = $fxOfx([], '0.00');
$t->checkModule('a zero-movement statement with a balance matches an empty ledger', $a, $app, 'POST',
    $zeBase . '/statement-balance', ['bankAccountId' => $zeBank, 'cutoff' => '2026-11-30', 'ofx' => $zeOfx], 200,
    static fn(array $v): bool => $v['status'] === 'matched' && $v['unresolvedDifferenceMinor'] === 0
        && ($v['pending'] ?? []) === []);
$t->checkModule('the same zero-movement file is still rejected by the import endpoint', $a, $app, 'POST',
    $zeBase . '/imports', ['bankAccountId' => $zeBank, 'format' => 'ofx', 'ofx' => $zeOfx], 422);

// ---- Bank connection lifecycle (#332): references only, no remote request ----
[$bcId, $bcBase, $bcCodes] = $fxSpace('bank connections');
[$boId, $boBase, $boCodes] = $fxSpace('bank connections other workspace');
$bcBank = $bcCodes['1000'];
$bcOtherBank = $boCodes['1000'];
$bcProvider = 'lfsynthbank';
$bcRef = static fn(int $space, int $account): string => $bcProvider . '/space-' . $space . '/account-' . $account;
$t->checkModule('provider list reports zero connections and no automatic sync', $a, $app, 'GET', $bcBase . '/providers', null, 200,
    static fn(array $v): bool => $v['automaticSyncEnabled'] === false
        && $v['providers'][0]['connections'] === ['active' => 0, 'paused' => 0, 'revoked' => 0]);
$t->checkModule('connection list starts empty', $a, $app, 'GET', $bcBase . '/connections', null, 200,
    static fn(array $v): bool => $v['connections'] === [] && $v['nextAfterId'] === null);
$t->checkModule('a connection to an unregistered provider is rejected over HTTP', $a, $app, 'POST', $bcBase . '/connections',
    ['bankAccountId' => $bcBank, 'providerId' => $bcProvider, 'currency' => 'BRL',
        'credentialReference' => $bcRef($bcId, $bcBank)], 422,
    static fn(array $v): bool => $v['error'] === 'bank_provider_unavailable');
$t->checkModule('B cannot list connections of a foreign workspace', $b, $app, 'GET', $bcBase . '/connections', null, 404);
$t->check('grant B viewer for connections', $a, 'POST', $bcBase . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer may list connections (bank.read)', $b, $app, 'GET', $bcBase . '/connections', null, 200);
$t->checkModule('viewer cannot create a connection (bank.manage)', $b, $app, 'POST', $bcBase . '/connections',
    ['bankAccountId' => $bcBank, 'providerId' => $bcProvider, 'currency' => 'BRL',
        'credentialReference' => $bcRef($bcId, $bcBank)], 403);
$t->checkModule('viewer cannot pause a connection', $b, $app, 'POST', $bcBase . '/connections/1/pause',
    ['expectedVersion' => 1], 403);
$t->checkModule('an unknown connection is 404', $a, $app, 'GET', $bcBase . '/connections/999999999', null, 404,
    static fn(array $v): bool => $v['error'] === 'connection_not_found');
$t->checkModule('an unknown connection cannot be revoked', $a, $app, 'POST', $bcBase . '/connections/999999999/revoke',
    ['expectedVersion' => 1], 404);

// In-process lifecycle with a synthetic provider registered through the real event.
// The provider app is synthetic and not installed: the registry copy below is told which
// apps count as enabled, so enablement and disablement are exercised deterministically.
$bcStubApp = 'librefinance_synthbank';
$bcStub = new class($bcProvider, $bcStubApp) implements \OCA\LibreFinance\Domain\Banking\Providers\BankProviderInterface {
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
    static function (\OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent $event) use ($bcStub): void {
        $event->register($bcStub);
    });
$bcUsers = \OC::$server->get(\OCP\IUserManager::class);
$bcSession = \OC::$server->get(\OCP\IUserSession::class);
$bcActAs = static function (string $uid) use ($bcUsers, $bcSession): void {
    $bcSession->setUser($bcUsers->get($uid));
};
$bcRegistry = \OC::$server->get(\OCA\LibreFinance\Domain\Banking\Providers\BankProviderRegistry::class);
$bcMake = static fn(array $enabledApps): \OCA\LibreFinance\Domain\Banking\BankConnectionService =>
    new \OCA\LibreFinance\Domain\Banking\BankConnectionService(
        \OC::$server->get(\OCA\LibreFinance\PublicAPI\FinanceApi::class), $fxDb, $bcSession,
        $bcRegistry->withEnabledApps($enabledApps),
        \OC::$server->get(\OCA\LibreFinance\Service\AccountReferenceGuard::class),
        \OC::$server->get(\OCA\LibreFinance\Service\SaasPolicyRuntimeGate::class),
        \OC::$server->get(\OCA\LibreFinance\Service\GovernanceService::class));
$bcService = $bcMake([$bcStubApp]);
// Same database and sessions, but the owning app is disabled.
$bcServiceOff = $bcMake([]);
$bcExpect = static function (string $name, callable $operation, string $code) use ($t): void {
    try {
        $operation();
        $t->record($name, false, 'no exception', ['expected' => $code]);
    } catch (\DomainException $e) {
        $t->record($name, $e->getMessage() === $code, 'DomainException ' . $e->getMessage(), ['expected' => $code]);
    }
};
$bcActAs($a);
$bcExpect('viewer-only identity cannot create (negative authorization)', static function () use ($bcActAs, $b, $bcService, $bcId, $bcBank, $bcProvider, $bcRef): void {
    $bcActAs($b);
    try {
        $bcService->create($bcId, $bcBank, $bcProvider, 'BRL', $bcRef($bcId, $bcBank));
    } finally {
        $bcActAs('lfmaintestA');
    }
}, 'permission_denied');
$bcExpect('a raw credential is not a valid reference', static fn() => $bcService->create($bcId, $bcBank,
    $bcProvider, 'BRL', 'super-secret-password'), 'invalid_credential_reference');
$bcExpect('a reference of another workspace is rejected', static fn() => $bcService->create($bcId, $bcBank,
    $bcProvider, 'BRL', $bcRef($boId, $bcBank)), 'invalid_credential_reference');
$bcExpect('a reference of another account is rejected', static fn() => $bcService->create($bcId, $bcBank,
    $bcProvider, 'BRL', $bcRef($bcId, $bcBank + 1)), 'invalid_credential_reference');
$bcExpect('an account of another workspace is not found', static fn() => $bcService->create($bcId, $bcOtherBank,
    $bcProvider, 'BRL', $bcRef($bcId, $bcOtherBank)), 'bank_account_not_found');
$bcExpect('a currency different from the account is rejected', static fn() => $bcService->create($bcId, $bcBank,
    $bcProvider, 'USD', $bcRef($bcId, $bcBank)), 'connection_currency_mismatch');
$bcExpect('an unknown provider is rejected', static fn() => $bcService->create($bcId, $bcBank,
    'lfunknownbank', 'BRL', 'lfunknownbank/space-' . $bcId . '/account-' . $bcBank), 'bank_provider_unavailable');

$bcConn = $bcService->create($bcId, $bcBank, $bcProvider, 'BRL', $bcRef($bcId, $bcBank));
$t->record('create stores an active versioned connection with the reference only',
    $bcConn['status'] === 'active' && $bcConn['version'] === 1 && $bcConn['createdBy'] === $a
        && $bcConn['credentialReference'] === $bcRef($bcId, $bcBank) && $bcConn['appId'] === $bcStubApp,
    'created', $bcConn);
$t->record('a connection carries the name its connector registered',
    $bcConn['providerName'] === 'Synthetic bank'
        && $bcService->list($bcId)['connections'][0]['providerName'] === 'Synthetic bank', 'name', $bcConn);
$bcPath = $bcBase . '/connections/' . $bcConn['id'];
$t->checkModule('inspect reports the connection and the created audit event', $a, $app, 'GET', $bcPath, null, 200,
    // The web process has no such connector registered, as after disabling its app: the id is shown.
    static fn(array $v): bool => $v['connection']['status'] === 'active' && $v['connection']['providerName'] === $bcProvider
        && count($v['events']) === 1 && $v['events'][0]['action'] === 'created'
        && $v['events'][0]['actorUid'] === 'lfmaintestA' && $v['events'][0]['fromStatus'] === null);
$bcExpect('a duplicate active binding is rejected', static fn() => $bcService->create($bcId, $bcBank,
    $bcProvider, 'BRL', $bcRef($bcId, $bcBank)), 'connection_duplicate_active');
// The database key itself, not only the pre-check, forbids a second live binding (concurrent creators).
$bcDuplicateBlocked = false;
try {
    $dup = $fxDb->getQueryBuilder();
    $now = time();
    $dup->insert('lfb_connections')->values([
        'space_id' => $dup->createNamedParameter($bcId, $fxIds),
        'bank_account_id' => $dup->createNamedParameter($bcBank, $fxIds),
        'provider_id' => $dup->createNamedParameter($bcProvider),
        'app_id' => $dup->createNamedParameter($bcStubApp),
        'currency' => $dup->createNamedParameter('BRL'),
        'credential_reference' => $dup->createNamedParameter($bcRef($bcId, $bcBank)),
        'status' => $dup->createNamedParameter('active'),
        'active_key' => $dup->createNamedParameter($bcId . ':' . $bcBank . ':' . $bcProvider),
        'version' => $dup->createNamedParameter(1, $fxIds),
        'created_by' => $dup->createNamedParameter($a), 'updated_by' => $dup->createNamedParameter($a),
        'created_at' => $dup->createNamedParameter($now, $fxIds), 'updated_at' => $dup->createNamedParameter($now, $fxIds),
    ])->executeStatement();
} catch (\OCP\DB\Exception $e) {
    $bcDuplicateBlocked = $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION;
}
$t->record('unique live-binding key rejects a concurrent duplicate insert', $bcDuplicateBlocked, 'unique constraint');
$bcListed = $bcRegistry->withEnabledApps([$bcStubApp])->list($bcId);
$bcListedStub = array_values(array_filter($bcListed['providers'], static fn(array $p): bool => $p['id'] === $bcProvider));
$t->record('provider list reports one active connection and no automatic availability',
    count($bcListedStub) === 1 && $bcListedStub[0]['connections'] === ['active' => 1, 'paused' => 0, 'revoked' => 0]
        && $bcListedStub[0]['available'] === false && $bcListed['automaticSyncEnabled'] === false,
    'registry', $bcListed);
$bcContext = $bcService->executionContext($bcId, (int)$bcConn['id']);
$t->record('an active connection with an enabled app yields an execution context',
    $bcContext !== null && $bcContext->credentialReference === $bcRef($bcId, $bcBank), 'context');
$t->record('another workspace cannot obtain the context', $bcService->executionContext($boId, (int)$bcConn['id']) === null, 'null');

// Concurrent lifecycle: two actors read version 1; exactly one compare-and-swap wins.
$bcPaused = $bcService->pause($bcId, (int)$bcConn['id'], 1);
$t->record('pause advances the version', $bcPaused['status'] === 'paused' && $bcPaused['version'] === 2, 'paused', $bcPaused);
$bcExpect('a stale revoke built on version 1 is rejected', static fn() => $bcService->revoke($bcId, (int)$bcConn['id'], 1),
    'connection_version_conflict');
$bcExpect('a stale pause is rejected', static fn() => $bcService->pause($bcId, (int)$bcConn['id'], 1), 'connection_version_conflict');
$bcExpect('pausing a paused connection is a state conflict', static fn() => $bcService->pause($bcId, (int)$bcConn['id'], 2),
    'connection_state_conflict');
$t->record('a paused connection yields no execution context', $bcService->executionContext($bcId, (int)$bcConn['id']) === null, 'null');
$bcExpect('a duplicate is still rejected while paused', static fn() => $bcService->create($bcId, $bcBank,
    $bcProvider, 'BRL', $bcRef($bcId, $bcBank)), 'connection_duplicate_active');
$bcResumed = $bcService->resume($bcId, (int)$bcConn['id'], 2);
$t->record('resume restores execution', $bcResumed['status'] === 'active' && $bcResumed['version'] === 3
    && $bcService->executionContext($bcId, (int)$bcConn['id']) !== null, 'resumed', $bcResumed);

// App disablement: the owning app is no longer enabled, so nothing may execute.
$t->record('a disabled owning app yields no execution context', $bcServiceOff->executionContext($bcId, (int)$bcConn['id']) === null, 'null');
$bcExpect('a new connection needs an enabled owning app', static fn() => $bcServiceOff->create($bcId, $bcBank,
    $bcProvider, 'BRL', $bcRef($bcId, $bcBank)), 'bank_provider_unavailable');
$bcExpect('a disabled owning app cannot be resumed', static function () use ($bcServiceOff, $bcId, $bcConn): void {
    $bcServiceOff->pause($bcId, (int)$bcConn['id'], 3);
    $bcServiceOff->resume($bcId, (int)$bcConn['id'], 4);
}, 'bank_provider_unavailable');
$bcResumed = $bcService->resume($bcId, (int)$bcConn['id'], 4);
$bcRevoked = $bcService->revoke($bcId, (int)$bcConn['id'], $bcResumed['version']);
$t->record('revoke is terminal and prevents execution', $bcRevoked['status'] === 'revoked'
    && $bcService->executionContext($bcId, (int)$bcConn['id']) === null, 'revoked', $bcRevoked);
$bcExpect('a revoked connection cannot be resumed', static fn() => $bcService->resume($bcId, (int)$bcConn['id'], $bcRevoked['version']),
    'connection_state_conflict');
$bcExpect('a revoked connection cannot be revoked again', static fn() => $bcService->revoke($bcId, (int)$bcConn['id'], $bcRevoked['version']),
    'connection_state_conflict');
$bcDetail = $bcService->get($bcId, (int)$bcConn['id']);
$t->record('every lifecycle change has actor audit evidence',
    array_column($bcDetail['events'], 'action') === ['created', 'paused', 'resumed', 'paused', 'resumed', 'revoked']
        && array_unique(array_column($bcDetail['events'], 'actorUid')) === [$a], 'events', $bcDetail['events']);
$bcAgain = $bcService->create($bcId, $bcBank, $bcProvider, 'BRL', $bcRef($bcId, $bcBank));
$t->record('a new binding is allowed after revocation and the old row is kept',
    $bcAgain['id'] !== $bcConn['id'] && $bcAgain['status'] === 'active'
        && count($bcService->list($bcId)['connections']) === 2, 'rebound');
$t->checkModule('manual CSV import is unchanged by connections', $a, $app, 'POST', $bcBase . '/imports',
    ['bankAccountId' => $bcBank, 'csv' => "id,date,amount,description\nbc-1-$tag,2026-11-20,10.00,Synthetic manual\n"], 201,
    static fn(array $v): bool => $v['imported'] === 1);
// An inactive bank account cannot receive a new connection (reserved inside the transaction).
$bcOff = $fxDb->getQueryBuilder();
$bcOff->update('lf_accounts')->set('active', $bcOff->createNamedParameter(false, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL))
    ->where($bcOff->expr()->eq('id', $bcOff->createNamedParameter($bcBank, $fxIds)))->executeStatement();
$bcExpect('an inactive bank account is rejected for a new connection', static fn() => $bcService->create($bcId, $bcBank,
    $bcProvider, 'BRL', $bcRef($bcId, $bcBank)), 'bank_account_not_found');
// Account lifecycle: an inactive account yields no context and cannot be resumed,
// yet pause/revoke stay possible (also with the provider app disabled).
$bcLedger = \OC::$server->get(\OCA\LibreFinance\Service\LedgerService::class);
$t->record('an active connection on an inactive account yields no execution context',
    $bcService->executionContext($bcId, (int)$bcAgain['id']) === null, 'null');
$bcAgainPaused = $bcServiceOff->pause($bcId, (int)$bcAgain['id'], (int)$bcAgain['version']);
$t->record('pause works with an inactive account and a disabled owning app',
    $bcAgainPaused['status'] === 'paused' && $bcAgainPaused['version'] === 2, 'paused', $bcAgainPaused);
$bcExpect('resume is rejected while the account is inactive', static fn() => $bcService->resume($bcId,
    (int)$bcAgain['id'], 2), 'bank_account_not_found');
$bcPreview = $bcLedger->accountDeletionPreview($bcId, $bcBank);
$t->record('a connection reference blocks physical account deletion',
    $bcPreview['canDelete'] === false && in_array('bank_connections', $bcPreview['reasons'], true), 'blocked', $bcPreview);
$bcAgainRevoked = $bcServiceOff->revoke($bcId, (int)$bcAgain['id'], 2);
$t->record('revoke works with an inactive account and a disabled owning app', $bcAgainRevoked['status'] === 'revoked',
    'revoked', $bcAgainRevoked);
$bcPreview = $bcLedger->accountDeletionPreview($bcId, $bcBank);
$t->record('a revoked historical connection still blocks account deletion',
    $bcPreview['canDelete'] === false && in_array('bank_connections', $bcPreview['reasons'], true), 'blocked', $bcPreview);
$bcPreviewFree = $bcLedger->accountDeletionPreview($boId, $bcOtherBank);
$t->record('an account without any connection reference is still deletable',
    !in_array('bank_connections', $bcPreviewFree['reasons'], true) && $bcPreviewFree['canDelete'] === true,
    'deletable', $bcPreviewFree);
// Positive control: after reactivation the full lifecycle works again.
$bcOn = $fxDb->getQueryBuilder();
$bcOn->update('lf_accounts')->set('active', $bcOn->createNamedParameter(true, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL))
    ->where($bcOn->expr()->eq('id', $bcOn->createNamedParameter($bcBank, $fxIds)))->executeStatement();
$bcThird = $bcService->create($bcId, $bcBank, $bcProvider, 'BRL', $bcRef($bcId, $bcBank));
$bcThirdPaused = $bcService->pause($bcId, (int)$bcThird['id'], 1);
$bcThirdResumed = $bcService->resume($bcId, (int)$bcThird['id'], $bcThirdPaused['version']);
$t->record('a reactivated account allows create, pause and resume with an execution context',
    $bcThirdResumed['status'] === 'active' && $bcThirdResumed['version'] === 3
        && $bcService->executionContext($bcId, (int)$bcThird['id']) !== null, 'resumed', $bcThirdResumed);
$t->checkModule('event cursor is accepted by the detail route', $a, $app, 'GET',
    $bcBase . '/connections/' . $bcConn['id'] . '?afterEventId=0', null, 200,
    static fn(array $v): bool => count($v['events']) === 6 && $v['nextEventAfterId'] === null);
// ---- Provider account binding (#387): optional, non-secret, immutable, masked ----
// Own workspace so the connection state the staging suite relies on is untouched.
[$pbId, $pbBase, $pbCodes] = $fxSpace('bank account binding');
$pbBank = $pbCodes['1000'];
$pbRaw = '123456789012';
$pbMask = '********9012';
$t->check('grant B viewer for account binding', $a, 'POST', $pbBase . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$bcActAs($a);
$t->record('a legacy connection has no binding and yields a null provider account',
    $bcThirdResumed['providerAccountBound'] === false && $bcThirdResumed['providerAccountMask'] === null
        && $bcService->executionContext($bcId, (int)$bcThirdResumed['id'])->providerAccountRef === null,
    'legacy', $bcThirdResumed);
foreach (['malformed letters' => 'ABC123', 'malformed spaces' => '12 34', 'malformed newline' => "1234\n",
    'malformed empty' => '', 'malformed separators' => '123-45', 'overlong' => str_repeat('7', 21)] as $pbName => $pbBad) {
    $pbMessage = '';
    try {
        $bcService->create($pbId, $pbBank, $bcProvider, 'BRL', $bcRef($pbId, $pbBank), $pbBad);
    } catch (\DomainException $e) {
        $pbMessage = $e->getMessage();
    }
    $t->record('a ' . $pbName . ' provider account identifier is rejected without echoing it',
        $pbMessage === 'invalid_provider_account_ref', 'rejected');
}
$t->checkModule('over HTTP a malformed provider account identifier is rejected without echoing it', $a, $app, 'POST',
    $pbBase . '/connections', ['bankAccountId' => $pbBank, 'providerId' => $bcProvider, 'currency' => 'BRL',
        'credentialReference' => $bcRef($pbId, $pbBank), 'providerAccountRef' => 'secret-ABC'], 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_provider_account_ref'
        && !str_contains(json_encode($v), 'secret-ABC'));
// Control: a well-formed identifier passes the binding check (forwarded by the controller)
// and only then reaches the provider gate, which the in-process fixture provider cannot satisfy over HTTP.
$t->checkModule('over HTTP a well-formed provider account identifier passes the binding check', $a, $app, 'POST',
    $pbBase . '/connections', ['bankAccountId' => $pbBank, 'providerId' => $bcProvider, 'currency' => 'BRL',
        'credentialReference' => $bcRef($pbId, $pbBank), 'providerAccountRef' => $pbRaw], 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'bank_provider_unavailable'
        && !str_contains(json_encode($v), $pbRaw));
$t->checkModule('over HTTP a viewer cannot create a connection with a binding', $b, $app, 'POST', $pbBase . '/connections',
    ['bankAccountId' => $pbBank, 'providerId' => $bcProvider, 'currency' => 'BRL',
        'credentialReference' => $bcRef($pbId, $pbBank), 'providerAccountRef' => $pbRaw], 403,
    static fn(array $v): bool => !str_contains(json_encode($v), $pbRaw));
$bcExpect('a viewer identity cannot create a bound connection', static function () use ($bcActAs, $b, $bcService, $pbId, $pbBank, $bcProvider, $bcRef, $pbRaw): void {
    $bcActAs($b);
    try {
        $bcService->create($pbId, $pbBank, $bcProvider, 'BRL', $bcRef($pbId, $pbBank), $pbRaw);
    } finally {
        $bcActAs('lfmaintestA');
    }
}, 'permission_denied');
$bcExpect('an account of a foreign workspace cannot be bound', static fn() => $bcService->create($pbId, $bcOtherBank,
    $bcProvider, 'BRL', $bcRef($pbId, $bcOtherBank), $pbRaw), 'bank_account_not_found');
$bcExpect('a foreign workspace credential reference is still rejected with a binding', static fn() => $bcService->create($pbId, $pbBank,
    $bcProvider, 'BRL', $bcRef($bcId, $pbBank), $pbRaw), 'invalid_credential_reference');
$pbConn = $bcService->create($pbId, $pbBank, $bcProvider, 'BRL', $bcRef($pbId, $pbBank), $pbRaw);
$t->record('create stores the binding and returns only a masked form',
    $pbConn['providerAccountBound'] === true && $pbConn['providerAccountMask'] === $pbMask
        && !str_contains(json_encode($pbConn), $pbRaw) && $pbConn['credentialReference'] === $bcRef($pbId, $pbBank),
    'bound', $pbConn);
$pbContext = $bcService->executionContext($pbId, (int)$pbConn['id']);
$t->record('the execution context carries the scoped binding with the scoped credential reference',
    $pbContext !== null && $pbContext->providerAccountRef === $pbRaw && $pbContext->spaceId === $pbId
        && $pbContext->bankAccountId === $pbBank && $pbContext->credentialReference === $bcRef($pbId, $pbBank), 'context');
$t->record('another workspace cannot obtain the bound context', $bcService->executionContext($bcId, (int)$pbConn['id']) === null, 'null');
$bcExpect('a duplicate binding is still rejected with a different identifier', static fn() => $bcService->create($pbId, $pbBank,
    $bcProvider, 'BRL', $bcRef($pbId, $pbBank), '999'), 'connection_duplicate_active');
$t->checkModule('inspect, events and list never disclose the full identifier', $a, $app, 'GET', $pbBase . '/connections/' . $pbConn['id'],
    null, 200, static fn(array $v): bool => !str_contains(json_encode($v), $pbRaw)
        && $v['connection']['providerAccountMask'] === $pbMask && $v['connection']['providerAccountBound'] === true);
$t->checkModule('the connection list never discloses the full identifier', $b, $app, 'GET', $pbBase . '/connections', null, 200,
    static fn(array $v): bool => !str_contains(json_encode($v), $pbRaw) && $v['connections'][0]['providerAccountMask'] === $pbMask);
$pbPaused = $bcService->pause($pbId, (int)$pbConn['id'], 1);
$t->record('a paused bound connection yields no context and keeps the binding masked',
    $bcService->executionContext($pbId, (int)$pbConn['id']) === null && $pbPaused['providerAccountMask'] === $pbMask, 'paused');
$bcExpect('a stale update on a bound connection is rejected', static fn() => $bcService->revoke($pbId, (int)$pbConn['id'], 1),
    'connection_version_conflict');
$pbResumed = $bcService->resume($pbId, (int)$pbConn['id'], 2);
$t->record('resume keeps the same immutable binding',
    $bcService->executionContext($pbId, (int)$pbConn['id'])?->providerAccountRef === $pbRaw && $pbResumed['version'] === 3, 'resumed');
$t->record('a disabled owning app yields no bound context', $bcServiceOff->executionContext($pbId, (int)$pbConn['id']) === null, 'null');
$pbRevoked = $bcService->revoke($pbId, (int)$pbConn['id'], 3);
$t->record('a revoked bound connection yields no context', $pbRevoked['status'] === 'revoked'
    && $bcService->executionContext($pbId, (int)$pbConn['id']) === null, 'revoked');
$pbDetail = $bcService->get($pbId, (int)$pbConn['id']);
$t->record('no audit event or serialized detail contains the unmasked identifier',
    !str_contains(json_encode($pbDetail), $pbRaw) && count($pbDetail['events']) === 4, 'events', $pbDetail['events']);
$pbNext = $bcService->create($pbId, $pbBank, $bcProvider, 'BRL', $bcRef($pbId, $pbBank), '555000');
$t->record('changing the binding requires a new connection after revocation',
    $pbNext['id'] !== $pbConn['id'] && $pbNext['providerAccountMask'] !== $pbMask
        && $bcService->executionContext($pbId, (int)$pbConn['id']) === null
        && $bcService->executionContext($pbId, (int)$pbNext['id'])?->providerAccountRef === '555000', 'rebound');
$pbDb = $fxDb->getQueryBuilder();
$pbDb->update('lfb_connections')->set('status', $pbDb->createNamedParameter('active'))
    ->set('provider_account_ref', $pbDb->createNamedParameter('bad value'))
    ->where($pbDb->expr()->eq('id', $pbDb->createNamedParameter((int)$pbNext['id'], $fxIds)))->executeStatement();
$t->record('a corrupted stored identifier fails closed instead of yielding a context',
    $bcService->executionContext($pbId, (int)$pbNext['id']) === null, 'null');
// Provider statement staging (#351) shares this scope and the same installed database.
require __DIR__ . '/banking-provider-staging.php';
require __DIR__ . '/banking-pix-refunds.php';
require __DIR__ . '/banking-charges.php';
require __DIR__ . '/banking-charge-refunds.php';
require __DIR__ . '/banking-payee-verify.php';
require __DIR__ . '/banking-payment-batches.php';
$t->finish();
