<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

if (getenv('LF_SYNTHETIC_SAAS_NATIVE_SUBADMIN') !== 'yes') {
    throw new RuntimeException('Native subadmin test requires disposable CI opt-in');
}
require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Service\EnvironmentService;
use OCA\LibreFinance\Service\GovernanceService;
use OCP\Group\ISubAdmin;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\IUserSession;

$t = new TestHarness();
require_once dirname(__DIR__, 4) . '/lib/base.php';
\OC_App::loadApp('librefinance');
$groups = \OC::$server->get(IGroupManager::class);
$users = \OC::$server->get(IUserManager::class);
$session = \OC::$server->get(IUserSession::class);
$subAdmins = \OC::$server->get(ISubAdmin::class);
$governance = \OC::$server->get(GovernanceService::class);
$environments = \OC::$server->get(EnvironmentService::class);
$a = $users->get('lfmaintestA');
$b = $users->get('lfmaintestB');
$admin = $users->get('synthetictestadmin');
if ($a === null || $b === null || $admin === null) {
    throw new RuntimeException('Synthetic identities are required');
}
$gids = ['lf_synth_native_A', 'lf_synth_native_B', 'lf_synth_native_C', 'lf_synth_native_D'];
foreach ($gids as $gid) {
    if ($groups->get($gid) !== null) {
        throw new RuntimeException('Refusing to reuse existing group ' . $gid);
    }
}
$session->setUser($admin);
$wasManaged = $governance->enabled();
$created = [];
try {
    $governance->configure(true);
    foreach ($gids as $gid) {
        $group = $groups->createGroup($gid);
        if ($group === null) {
            throw new RuntimeException('Could not create synthetic group');
        }
        $created[$gid] = $group;
        $group->addUser($a);
        $group->addUser($b);
    }
    [$ga, $gb, $gc, $gd] = array_values($created);
    $ga->addUser($admin);
    $subAdmins->createSubAdmin($a, $ga);
    $subAdmins->createSubAdmin($b, $gb);
    $subAdmins->createSubAdmin($a, $gc);
    $ea = (string)$environments->enableGroup($gids[0])['id'];
    $eb = (string)$environments->enableGroup($gids[1])['id'];
    $ed = (string)$environments->enableGroup($gids[3])['id'];
    $listing = $environments->listAdminGroups('lf_synth_native_')['groups'];
    $states = array_column($listing, 'state', 'id');
    if ($states !== array_intersect_key($states, array_flip($gids))
        || count($states) !== 4
        || ($states[$gids[2]] ?? null) !== 'disabled'
        || ($states[$gids[3]] ?? null) !== 'enabled_pending_admin') {
        throw new RuntimeException('Independent disabled and pending states required');
    }
    $base = '/saas/v1/environments';
    $aUid = $a->getUID();
    $bUid = $b->getUID();
    $t->check('native admin A discovers only own management authority', $aUid, 'GET', $base, null, 200,
        static function (array $r) use ($ea, $eb, $ed): bool {
            $items = array_column($r['environments'] ?? [], null, 'id');
            return ($items[$ea]['canManage'] ?? null) === true
                && ($items[$eb]['canManage'] ?? null) === false
                && ($items[$ed]['canManage'] ?? null) === false;
        });
    $t->check('adminless enabled group denies ordinary member provisioning', $aUid,
        'POST', "$base/$ed/provision", null, 404);
    $t->check('native admin A cannot provision B', $aUid,
        'POST', "$base/$eb/provision", null, 404);
    $t->check('native admin B cannot provision A', $bUid,
        'POST', "$base/$ea/provision", null, 404);
    $t->check('native admin A provisions without LibreFinance delegation', $aUid,
        'POST', "$base/$ea/provision", null, 200,
        static fn(array $r): bool => ($r['environment']['id'] ?? null) === $ea
            && ($r['environment']['state'] ?? null) === 'active');
    $t->check('native admin B provisions a distinct environment', $bUid,
        'POST', "$base/$eb/provision", null, 200,
        static fn(array $r): bool => ($r['environment']['id'] ?? null) === $eb
            && ($r['environment']['state'] ?? null) === 'active' && $eb !== $ea);
    $t->check('native admin A reuses existing environment', $aUid,
        'POST', "$base/$ea/provision", null, 200,
        static fn(array $r): bool => ($r['environment']['id'] ?? null) === $ea);
    $book = $t->check('native admin creates separately owned workspace', $aUid,
        'POST', "$base/$ea/workspaces",
        ['name' => 'Native admin synthetic book A', 'ownerUid' => $bUid,
            'idempotencyKey' => 'native-subadmin-a-001', 'kind' => 'collective', 'currency' => 'BRL'], 201);
    $spaceId = (int)$book['id'];
    $t->check('native admin cannot read financial ledger by role alone', $aUid,
        'GET', "/spaces/$spaceId/journals", null, 404);
    $ledger = "/spaces/$spaceId";
    $chart = $t->check('financial owner can read the chart of accounts', $bUid,
        'GET', "$ledger/accounts", null, 200);
    $ids = array_column($chart['accounts'], 'id', 'code');
    $entry = [
        'debitId' => $ids['1000'], 'creditId' => $ids['4000'], 'amountMinor' => 12300,
        'date' => '2026-11-23', 'memo' => 'Synthetic native readiness',
        'externalKey' => 'native-readiness-posting',
    ];
    $posted = $t->check('financial owner posts a balanced synthetic journal', $bUid,
        'POST', "$ledger/journals", $entry, 201,
        static fn(array $r): bool => ($r['replayed'] ?? null) === false);
    $journals = $t->check('explicit financial owner can read the posted journal', $bUid,
        'GET', "$ledger/journals", null, 200, static function (array $r) use ($ids, $posted): bool {
            $journals = $r['journals'] ?? [];
            $postings = array_column($journals[0]['postings'] ?? [], 'amountMinor', 'accountId');
            return count($journals) === 1 && ($journals[0]['id'] ?? null) === $posted['id']
                && count($postings) === 2 && ($postings[$ids['1000']] ?? null) === 12300
                && ($postings[$ids['4000']] ?? null) === -12300;
        });
    $normalizePostings = static function (array $response): array {
        foreach ($response['journals'] as &$journal) {
            usort($journal['postings'], static fn(array $left, array $right): int =>
                $left['accountId'] <=> $right['accountId']);
        }
        unset($journal);
        return $response;
    };
    $journals = $normalizePostings($journals);
    $balances = $t->check('financial owner can read posted balances', $bUid,
        'GET', "$ledger/accounts", null, 200, static function (array $r): bool {
            $balances = array_column($r['accounts'] ?? [], 'balance_minor', 'code');
            return ($balances['1000'] ?? null) === 12300 && ($balances['4000'] ?? null) === -12300;
        });
    $workspaces = $t->check('native admin A lists only its environment workspaces', $aUid,
        'GET', "$base/$ea/workspaces", null, 200,
        static fn(array $r): bool => array_column($r['workspaces'] ?? [], 'id') === [$spaceId]
            && ($r['workspaces'][0]['ownerUid'] ?? null) === $bUid);
    $t->check('native admin B cannot enumerate A workspaces even as financial owner', $bUid,
        'GET', "$base/$ea/workspaces", null, 404);

    // Second independent environment fixture: B's book has a different explicit
    // financial owner (A's native admin), so each actor holds exactly one grant
    // despite both group memberships and unrelated management roles.
    $bookB = $t->check('native admin B creates a separately owned workspace in B', $bUid,
        'POST', "$base/$eb/workspaces",
        ['name' => 'Native admin synthetic book B', 'ownerUid' => $aUid,
            'idempotencyKey' => 'native-subadmin-b-001', 'kind' => 'collective', 'currency' => 'BRL'], 201);
    $spaceIdB = (int)$bookB['id'];
    $ledgerB = "/spaces/$spaceIdB";
    $t->record('two environments hold distinct workspaces', $spaceIdB !== $spaceId, 'distinct workspace IDs');
    $chartB = $t->check('book B owner can read its own chart of accounts', $aUid,
        'GET', "$ledgerB/accounts", null, 200);
    $idsB = array_column($chartB['accounts'], 'id', 'code');
    $entryB = [
        'debitId' => $idsB['1000'], 'creditId' => $idsB['4000'], 'amountMinor' => 45600,
        'date' => '2026-11-24', 'memo' => 'Synthetic second environment',
        'externalKey' => 'native-readiness-posting-env-b',
    ];
    $postedB = $t->check('book B owner posts a distinct balanced synthetic journal', $aUid,
        'POST', "$ledgerB/journals", $entryB, 201,
        static fn(array $r): bool => ($r['replayed'] ?? null) === false && ($r['id'] ?? null) !== $posted['id']);
    $journalsB = $t->check('book B owner reads only its own exact journal', $aUid,
        'GET', "$ledgerB/journals", null, 200, static function (array $r) use ($idsB, $postedB): bool {
            $journals = $r['journals'] ?? [];
            $postings = array_column($journals[0]['postings'] ?? [], 'amountMinor', 'accountId');
            return count($journals) === 1 && ($journals[0]['id'] ?? null) === $postedB['id']
                && count($postings) === 2 && ($postings[$idsB['1000']] ?? null) === 45600
                && ($postings[$idsB['4000']] ?? null) === -45600;
        });
    $journalsB = $normalizePostings($journalsB);
    $balancesB = $t->check('book B owner reads exact distinct balances', $aUid,
        'GET', "$ledgerB/accounts", null, 200, static function (array $r): bool {
            $balances = array_column($r['accounts'] ?? [], 'balance_minor', 'code');
            return ($balances['1000'] ?? null) === 45600 && ($balances['4000'] ?? null) === -45600;
        });
    // Administrative enumeration is denied in both directions.
    $t->check('native admin A cannot enumerate B workspaces even as financial owner', $aUid,
        'GET', "$base/$eb/workspaces", null, 404);
    $t->check('native admin B enumerates only its own environment workspaces', $bUid,
        'GET', "$base/$eb/workspaces", null, 200,
        static fn(array $r): bool => array_column($r['workspaces'] ?? [], 'id') === [$spaceIdB]
            && ($r['workspaces'][0]['ownerUid'] ?? null) === $aUid);
    // Financial reads and writes are denied across environments in both directions.
    $t->check('owner of A cannot read B journals despite shared group membership', $bUid,
        'GET', "$ledgerB/journals", null, 404);
    $t->check('owner of A cannot read B balances', $bUid, 'GET', "$ledgerB/accounts", null, 404);
    $t->check('owner of B cannot read A journals despite shared group membership', $aUid,
        'GET', "$ledger/journals", null, 404);
    $t->check('owner of B cannot read A balances', $aUid, 'GET', "$ledger/accounts", null, 404);
    $t->check('owner of A cannot post to B', $bUid,
        'POST', "$ledgerB/journals", $entryB, 404);
    $t->check('owner of B cannot post to A', $aUid,
        'POST', "$ledger/journals", $entry, 404);
    $t->check('owner of A cannot post a new journal to B', $bUid, 'POST', "$ledgerB/journals",
        ['externalKey' => 'native-cross-env-denied-a'] + $entryB, 404);
    $t->check('owner of B cannot post a new journal to A', $aUid, 'POST', "$ledger/journals",
        ['externalKey' => 'native-cross-env-denied-b'] + $entry, 404);
    // Reports and imports are also denied across environments in both directions.
    $crossTrialBalance = '/trial-balance?through=2026-12-31';
    $crossProfitLoss = '/profit-loss?from=2026-11-01&through=2026-11-30';
    $crossApply = ['exportJson' => '{}', 'previewHash' => str_repeat('0', 64), 'confirmed' => true];
    $t->check('owner of A cannot read B trial balance', $bUid, 'GET', $ledgerB . $crossTrialBalance, null, 404);
    $t->check('owner of B cannot read A trial balance', $aUid, 'GET', $ledger . $crossTrialBalance, null, 404);
    $t->check('owner of A cannot read B profit and loss', $bUid, 'GET', $ledgerB . $crossProfitLoss, null, 404);
    $t->check('owner of B cannot read A profit and loss', $aUid, 'GET', $ledger . $crossProfitLoss, null, 404);
    $t->check('owner of A cannot preview an import into B', $bUid,
        'POST', "$ledgerB/preview", ['exportJson' => '{}'], 404);
    $t->check('owner of B cannot preview an import into A', $aUid,
        'POST', "$ledger/preview", ['exportJson' => '{}'], 404);
    $t->check('owner of A cannot apply an import into B', $bUid, 'POST', "$ledgerB/import", $crossApply, 404);
    $t->check('owner of B cannot apply an import into A', $aUid, 'POST', "$ledger/import", $crossApply, 404);
    // Denials performed no writes: authorized facts are unchanged.
    $t->check('denied cross-environment attempts leave A journal and identity unchanged', $bUid,
        'GET', "$ledger/journals", null, 200, static fn(array $r): bool => $normalizePostings($r) === $journals);
    $t->check('denied cross-environment attempts leave A balances unchanged', $bUid,
        'GET', "$ledger/accounts", null, 200, static fn(array $r): bool => $r === $balances);
    $t->check('denied cross-environment attempts leave B journal and identity unchanged', $aUid,
        'GET', "$ledgerB/journals", null, 200, static fn(array $r): bool => $normalizePostings($r) === $journalsB);
    $t->check('denied cross-environment attempts leave B balances unchanged', $aUid,
        'GET', "$ledgerB/accounts", null, 200, static fn(array $r): bool => $r === $balancesB);

    // Legal identities and effective restrictions stay distinct per environment.
    $syntheticCnpj = static function (string $base): string {
        foreach ([[5,4,3,2,9,8,7,6,5,4,3,2],[6,5,4,3,2,9,8,7,6,5,4,3,2]] as $weights) {
            $sum = 0;
            foreach ($weights as $i => $weight) {
                $sum += (int)$base[$i] * $weight;
            }
            $remainder = $sum % 11;
            $base .= (string)($remainder < 2 ? 0 : 11 - $remainder);
        }
        return $base;
    };
    $cnpjA = $syntheticCnpj('999999990001');
    $cnpjB = $syntheticCnpj('999999990002');
    $companyA = $t->check('book A owner creates its legal company', $bUid, 'POST', "$ledger/companies",
        ['legalName' => 'Synthetic Native Company A', 'country' => 'BR', 'taxId' => $cnpjA], 201);
    $companyB = $t->check('book B owner creates its own legal company', $aUid, 'POST', "$ledgerB/companies",
        ['legalName' => 'Synthetic Native Company B', 'country' => 'BR', 'taxId' => $cnpjB], 201);
    $t->record('two environments hold distinct legal company identities',
        (int)$companyA['id'] > 0 && (int)$companyB['id'] > 0 && $companyA['id'] !== $companyB['id'],
        'distinct company IDs');
    $t->check('environment A lists only its own legal company', $bUid, 'GET', "$ledger/companies", null, 200,
        static fn(array $r): bool => count($r['companies'] ?? []) === 1
            && (int)($r['companies'][0]['id'] ?? 0) === (int)$companyA['id']
            && ($r['companies'][0]['legal_name'] ?? '') === 'Synthetic Native Company A');
    $t->check('environment B lists only its own legal company', $aUid, 'GET', "$ledgerB/companies", null, 200,
        static fn(array $r): bool => count($r['companies'] ?? []) === 1
            && (int)($r['companies'][0]['id'] ?? 0) === (int)$companyB['id']
            && ($r['companies'][0]['legal_name'] ?? '') === 'Synthetic Native Company B');
    $companiesB = $t->check('environment B legal identity baseline before suspension', $aUid,
        'GET', "$ledgerB/companies", null, 200);
    $companiesA = $t->check('environment A legal identity baseline before suspension', $bUid,
        'GET', "$ledger/companies", null, 200);
    $t->check('owner of A cannot read B companies', $bUid, 'GET', "$ledgerB/companies", null, 404);
    $t->check('owner of B cannot read A companies', $aUid, 'GET', "$ledger/companies", null, 404);
    $t->check('owner of A cannot create a company in B', $bUid, 'POST', "$ledgerB/companies",
        ['legalName' => 'Synthetic Cross Denied', 'country' => 'BR'], 404);
    $t->check('owner of B cannot create a company in A', $aUid, 'POST', "$ledger/companies",
        ['legalName' => 'Synthetic Cross Denied', 'country' => 'BR'], 404);
    $importEnabled = static function (bool $expected): callable {
        return static fn(array $r): bool => count(array_filter($r['modules'] ?? [],
            static fn(array $m): bool => ($m['id'] ?? '') === 'librefinance_import'
                && ($m['enabled'] ?? null) === $expected)) === 1;
    };
    $importPolicyA = "/saas/v1/environments/$ea/policies/imports.enabled";
    $t->check('native admin A restricts imports only in environment A', $aUid, 'PUT', $importPolicyA,
        ['valueJson' => 'false', 'expectedRevision' => 0], 200,
        static fn(array $r): bool => ($r['effectiveValue'] ?? null) === false
            && ($r['sourceScope'] ?? null) === 'environment');
    $t->check('effective restriction applies to book A', $bUid, 'GET', "$ledger/modules", null, 200,
        $importEnabled(false));
    $t->check('same restriction is absent in independent environment B', $aUid, 'GET', "$ledgerB/modules", null, 200,
        $importEnabled(true));
    $t->check('native admin A clears the environment A restriction', $aUid, 'DELETE',
        $importPolicyA . '?expectedRevision=1', null, 200,
        static fn(array $r): bool => ($r['effectiveValue'] ?? null) === true);
    $t->check('book A restriction state is restored', $bUid, 'GET', "$ledger/modules", null, 200,
        $importEnabled(true));
    // Environment B holds its own effective restriction, kept through A's suspension below.
    $importPolicyB = "/saas/v1/environments/$eb/policies/imports.enabled";
    $t->check('native admin B restricts imports only in environment B', $bUid, 'PUT', $importPolicyB,
        ['valueJson' => 'false', 'expectedRevision' => 0], 200,
        static fn(array $r): bool => ($r['effectiveValue'] ?? null) === false
            && ($r['sourceScope'] ?? null) === 'environment');
    $t->check('effective restriction applies to book B', $aUid, 'GET', "$ledgerB/modules", null, 200,
        $importEnabled(false));
    $t->check('environment B restriction is absent from book A', $bUid, 'GET', "$ledger/modules", null, 200,
        $importEnabled(true));
    $companyIdentityOf = static fn(array $r): array => array_map(
        static fn(array $c): array => [(int)($c['id'] ?? 0), $c['legal_name'] ?? null, $c['tax_id'] ?? null],
        $r['companies'] ?? []);

    // Optional fiscal drafts: executed only when the optional app is installed.
    // A skipped run is NOT a pass; the cases below are recorded as not run.
    $withNfse = getenv('LF_WITH_EXTENSIONS') === '1';
    $nfse = 'librefinance_nfse';
    $draftsA = "$ledger/drafts";
    $draftsB = "$ledgerB/drafts";
    $draftPayload = static fn(string $key, string $cnpj, array $company): array => [
        'operationKey' => $key, 'issuerCnpj' => $cnpj, 'municipalityCode' => '3304557',
        'competence' => '2026-11-20', 'serviceCode' => '01.01',
        'description' => 'Synthetic native fiscal staging only', 'amountMinor' => 1234,
        'companyId' => (int)$company['id']];
    $draftListA = [];
    if ($withNfse) {
        $draftA = $draftPayload('nfse:native:A', $cnpjA, $companyA);
        $draftB = $draftPayload('nfse:native:B', $cnpjB, $companyB);
        $createdDraftA = $t->checkModule('owner of A stages a fiscal draft', $bUid, $nfse, 'POST', $draftsA, $draftA, 201,
            static fn(array $r): bool => ($r['status'] ?? null) === 'draft');
        $createdDraftB = $t->checkModule('owner of B stages a fiscal draft', $aUid, $nfse, 'POST', $draftsB, $draftB, 201,
            static fn(array $r): bool => ($r['status'] ?? null) === 'draft');
        $matchesDraft = static fn(array $r, array $created, int $companyId): bool =>
            count($r['drafts'] ?? []) === 1
            && ($r['drafts'][0]['id'] ?? null) === $created['id']
            && ($r['drafts'][0]['company_id'] ?? null) === $companyId;
        $draftListA = $t->checkModule('owner of A lists exactly its draft', $bUid, $nfse, 'GET', $draftsA,
            null, 200, static fn(array $r): bool => $matchesDraft($r, $createdDraftA, (int)$companyA['id']));
        $t->checkModule('owner of B lists exactly its draft', $aUid, $nfse, 'GET', $draftsB,
            null, 200, static fn(array $r): bool => $matchesDraft($r, $createdDraftB, (int)$companyB['id']));
        $t->checkModule('owner of A cannot read B drafts', $bUid, $nfse, 'GET', $draftsB, null, 404);
    } else {
        echo 'SKIP (NOT RUN) optional fiscal draft cases: LF_WITH_EXTENSIONS is not 1' . PHP_EOL;
    }

    // Suspension and audited recovery of environment A only. The instance admin
    // operations use the same EnvironmentService methods behind the documented
    // admin enablement and recover routes (the harness only authenticates the two
    // synthetic users over HTTP); every financial request below is real HTTP.
    $reportQuery = '/trial-balance?through=2026-12-31';
    $profitLossQuery = '/profit-loss?from=2026-11-01&through=2026-11-30';
    $suspended = $environments->suspendGroup($gids[0]);
    $t->record('instance admin suspends only environment A', ($suspended['id'] ?? null) === $ea
        && ($suspended['state'] ?? null) === 'suspended', 'suspended with original UUID', $suspended);
    $t->check('suspended environment conceals its journals from the financial owner', $bUid,
        'GET', "$ledger/journals", null, 404);
    $t->check('suspended environment conceals balances from the financial owner', $bUid,
        'GET', "$ledger/accounts", null, 404);
    $t->check('suspended environment denies a new journal to the financial owner', $bUid,
        'POST', "$ledger/journals", ['externalKey' => 'native-suspended-new-posting'] + $entry, 404);
    $t->check('suspended environment denies replay of an existing posting', $bUid,
        'POST', "$ledger/journals", $entry, 404);
    $t->check('suspended environment denies trial balance reports', $bUid,
        'GET', $ledger . $reportQuery, null, 404);
    $t->check('suspended environment denies profit and loss reports', $bUid,
        'GET', $ledger . $profitLossQuery, null, 404);
    $t->check('suspended environment denies import preview', $bUid,
        'POST', "$ledger/preview", ['exportJson' => '{}'], 404);
    $t->check('suspended environment denies import apply', $bUid,
        'POST', "$ledger/import",
        ['exportJson' => '{}', 'previewHash' => str_repeat('0', 64), 'confirmed' => true], 404);
    $t->check('suspended environment cannot be provisioned by its native admin', $aUid,
        'POST', "$base/$ea/provision", null, 423);
    $t->check('suspended A leaves environment B journal, identity and replay intact', $aUid,
        'GET', "$ledgerB/journals", null, 200,
        static fn(array $r): bool => $normalizePostings($r) === $journalsB);
    $t->check('suspended A leaves environment B balances exact', $aUid,
        'GET', "$ledgerB/accounts", null, 200, static fn(array $r): bool => $r === $balancesB);
    $t->check('environment B owner can still read reports', $aUid,
        'GET', $ledgerB . $reportQuery, null, 200);
    $t->check('environment B owner replays its posting without duplication', $aUid,
        'POST', "$ledgerB/journals", $entryB, 201,
        static fn(array $r): bool => ($r['replayed'] ?? null) === true && ($r['id'] ?? null) === $postedB['id']);
    $t->check('environment B native admin remains fully functional', $bUid,
        'GET', "$base/$eb/workspaces", null, 200);
    $t->check('suspended A leaves B legal identity exact and free of A identity', $aUid,
        'GET', "$ledgerB/companies", null, 200,
        static fn(array $r): bool => count($r['companies'] ?? []) === 1
            && (int)$r['companies'][0]['id'] === (int)$companyB['id']
            && (int)$r['companies'][0]['id'] !== (int)$companyA['id']
            && $r['companies'][0]['legal_name'] === 'Synthetic Native Company B'
            && $r['companies'][0]['legal_name'] !== 'Synthetic Native Company A'
            && $companyIdentityOf($r) === $companyIdentityOf($companiesB));
    $t->check('suspended A leaves the B effective restriction unchanged', $aUid,
        'GET', "$ledgerB/modules", null, 200, $importEnabled(false));
    $t->check('suspended environment conceals A legal identity from its owner', $bUid,
        'GET', "$ledger/companies", null, 404);
    if ($withNfse) {
        $t->checkModule('suspended environment conceals fiscal draft list', $bUid, $nfse,
            'GET', $draftsA, null, 404);
        $t->checkModule('suspended environment denies fiscal draft creation', $bUid, $nfse,
            'POST', $draftsA, $draftPayload('nfse:native:suspended', $cnpjA, $companyA), 404);
        $t->checkModule('environment B fiscal drafts stay functional while A is suspended', $aUid, $nfse,
            'GET', $draftsB, null, 200,
            static fn(array $r): bool => $matchesDraft($r, $createdDraftB, (int)$companyB['id']));
        $t->checkModule('environment B draft replay stays idempotent while A is suspended', $aUid, $nfse,
            'POST', $draftsB, $draftB, 200, static fn(array $r): bool => ($r['replayed'] ?? null) === true);
    }
    $recovered = $environments->recoverGroup($gids[0], 'group_admin_restored');
    $t->record('audited recovery preserves the immutable environment ID',
        ($recovered['id'] ?? null) === $ea && ($recovered['state'] ?? null) === 'enabled_pending_admin',
        'pending administrator activation', $recovered);
    $t->check('native admin reactivates the recovered environment', $aUid,
        'POST', "$base/$ea/provision", null, 200,
        static fn(array $r): bool => ($r['environment']['id'] ?? null) === $ea
            && ($r['environment']['state'] ?? null) === 'active');
    $t->check('recovery restores the exact A journal and identity', $bUid,
        'GET', "$ledger/journals", null, 200, static fn(array $r): bool => $normalizePostings($r) === $journals);
    $t->check('recovery restores exact A balances without denied writes', $bUid,
        'GET', "$ledger/accounts", null, 200, static fn(array $r): bool => $r === $balances);
    $t->check('recovery replays the original posting idempotently', $bUid,
        'POST', "$ledger/journals", $entry, 201,
        static fn(array $r): bool => ($r['replayed'] ?? null) === true && ($r['id'] ?? null) === $posted['id']);
    $t->check('recovery restores report access for the financial owner', $bUid,
        'GET', $ledger . $reportQuery, null, 200);
    $t->check('recovery restores the exact A legal identity', $bUid, 'GET', "$ledger/companies", null, 200,
        static fn(array $r): bool => count($r['companies'] ?? []) === 1
            && (int)$r['companies'][0]['id'] === (int)$companyA['id']
            && $r['companies'][0]['legal_name'] === 'Synthetic Native Company A'
            && $companyIdentityOf($r) === $companyIdentityOf($companiesA)
            && $companyIdentityOf($r) !== $companyIdentityOf($companiesB));
    $t->check('recovery of A leaves the B restriction in place', $aUid, 'GET', "$ledgerB/modules", null, 200,
        $importEnabled(false));
    $t->check('native admin B clears the environment B restriction', $bUid, 'DELETE',
        $importPolicyB . '?expectedRevision=1', null, 200,
        static fn(array $r): bool => ($r['effectiveValue'] ?? null) === true);
    $t->check('book B restriction state is restored', $aUid, 'GET', "$ledgerB/modules", null, 200,
        $importEnabled(true));
    if ($withNfse) {
        $t->checkModule('recovery restores the same fiscal draft', $bUid, $nfse, 'GET', $draftsA, null, 200,
            static fn(array $r): bool => $r === $draftListA);
    }
    $t->check('native admin still has no ledger access after recovery', $aUid,
        'GET', "$ledger/journals", null, 404);
    $t->check('recovered A journals remain unchanged after replay', $bUid,
        'GET', "$ledger/journals", null, 200, static fn(array $r): bool => $normalizePostings($r) === $journals);
    $auditBefore = $environments->groupAudit($gids[0]);

    $checkReadiness = static function (string $name, string $state) use ($t, $environments, $ga, $ea): void {
        $listing = array_column($environments->listAdminGroups('lf_synth_native_')['groups'], null, 'id');
        $row = $listing[$ga->getGID()] ?? [];
        $t->record($name, ($row['state'] ?? null) === $state && ($row['environmentId'] ?? null) === $ea,
            $state . ' with original environment UUID', $row);
    };
    $governance->grantDelegate($gids[0], $aUid);
    $subAdmins->deleteSubAdmin($a, $ga);
    $checkReadiness('explicit delegation still qualifies after native revocation', 'active');
    $t->check('explicit delegate can still list the same environment workspaces', $aUid,
        'GET', "$base/$ea/workspaces", null, 200, static fn(array $r): bool => $r === $workspaces);
    $governance->revokeDelegate($gids[0], $aUid);
    $checkReadiness('loss of the last explicit delegate returns the group to pending', 'enabled_pending_admin');
    $delegatesBefore = $governance->delegates($gids[0]);
    try {
        $governance->grantDelegate($gids[0], $admin->getUID());
        $selfGrantDenied = false;
    } catch (DomainException $e) {
        $selfGrantDenied = $e->getMessage() === 'self_promotion_forbidden';
    }
    $t->record('instance admin cannot create its own environment delegation', $selfGrantDenied,
        'new self-delegation denied');
    $t->record('denied self-delegation does not persist any grant',
        $governance->delegates($gids[0]) === $delegatesBefore, 'delegation list unchanged');
    $checkReadiness('denied self-delegation leaves the original environment pending', 'enabled_pending_admin');
    if (!$selfGrantDenied) {
        // Remove a mistakenly created grant so the remaining cases stay independent.
        $governance->revokeDelegate($gids[0], $admin->getUID());
    }
    $enabledAgain = $environments->enableGroup($gids[0]);
    $t->record('instance admin cannot clear pending by re-enabling the group',
        $enabledAgain['id'] === $ea && $enabledAgain['state'] === 'enabled_pending_admin'
            && $enabledAgain['canManage'] === false,
        'idempotent enablement leaves readiness pending', $enabledAgain);
    try {
        $environments->activate($ea);
        $instanceDenied = false;
    } catch (DomainException $e) {
        $instanceDenied = $e->getMessage() === 'environment_not_found';
    }
    $t->record('instance admin cannot self-promote by provisioning', $instanceDenied, 'activation authorization');
    $t->check('ordinary member cannot self-promote by provisioning', $aUid,
        'POST', "$base/$ea/provision", null, 404);
    $t->check('former administrator cannot list workspaces while readiness is pending', $aUid,
        'GET', "$base/$ea/workspaces", null, 404);
    $isPending = static function (array $r) use ($ea, $eb): bool {
        $items = array_column($r['environments'] ?? [], null, 'id');
        return ($r['contractVersion'] ?? null) === 1
            && ($items[$ea]['state'] ?? null) === 'enabled_pending_admin'
            && ($items[$ea]['canManage'] ?? null) === false
            && ($items[$eb]['state'] ?? null) === 'active';
    };
    $t->check('financial owner discovers pending readiness independently of B', $bUid,
        'GET', $base, null, 200, $isPending);
    $t->check('financial owner still discovers the workspace as owner', $bUid, 'GET', '/spaces', null, 200,
        static fn(array $r): bool => (array_column($r['spaces'] ?? [], 'role', 'id')[$spaceId] ?? null) === 'owner');
    $t->check('financial owner can replay the original posting while readiness is pending', $bUid,
        'POST', "$ledger/journals", $entry, 201,
        static fn(array $r): bool => ($r['replayed'] ?? null) === true && ($r['id'] ?? null) === $posted['id']);
    $t->check('financial owner can read the same journal while readiness is pending', $bUid,
        'GET', "$ledger/journals", null, 200, static fn(array $r): bool => $normalizePostings($r) === $journals);
    $t->check('financial owner can read the same balances while readiness is pending', $bUid,
        'GET', "$ledger/accounts", null, 200, static fn(array $r): bool => $r === $balances);

    $subAdmins->createSubAdmin($a, $ga);
    $checkReadiness('restoring a native subadmin makes the original environment ready', 'active');
    $t->check('restored native admin provisions the same activated environment idempotently', $aUid,
        'POST', "$base/$ea/provision", null, 200,
        static fn(array $r): bool => ($r['environment']['id'] ?? null) === $ea
            && ($r['environment']['state'] ?? null) === 'active'
            && ($r['environment']['canManage'] ?? null) === true);
    $t->check('restored native admin lists the same workspace and owner', $aUid,
        'GET', "$base/$ea/workspaces", null, 200, static fn(array $r): bool => $r === $workspaces);
    $t->check('restored native admin still has no ledger access', $aUid,
        'GET', "$ledger/journals", null, 404);
    $t->check('recovery leaves the posted balances unchanged', $bUid,
        'GET', "$ledger/accounts", null, 200, static fn(array $r): bool => $r === $balances);
    $t->record('readiness changes and idempotent provisioning leave lifecycle audit intact',
        $environments->groupAudit($gids[0]) === $auditBefore, 'same lifecycle history');

    $a->setEnabled(false);
    try {
        $checkReadiness('disabled native subadmin does not count toward readiness', 'enabled_pending_admin');
    } finally {
        $a->setEnabled(true);
    }

    $subAdmins->deleteSubAdmin($a, $ga);
    $checkReadiness('loss of the last native subadmin returns the group to pending', 'enabled_pending_admin');
    $t->check('native subadmin revocation denies next administrative request', $aUid,
        'GET', "$base/$ea/workspaces", null, 404);
    $t->check('financial owner retains its ledger after other actor admin revocation', $bUid,
        'GET', "/spaces/$spaceId/journals", null, 200);
    // Public Nextcloud APIs can leave a subadmin assignment without group
    // membership (e.g. an external membership backend changed independently).
    // A stale assignment is not current group authority.
    $governance->grantDelegate($gids[0], $aUid);
    $ga->removeUser($a);
    $subAdmins->createSubAdmin($a, $ga);
    $checkReadiness('stale native and explicit assignments do not count toward readiness', 'enabled_pending_admin');
    $t->check('stale native subadmin assignment without membership cannot manage', $aUid,
        'GET', "$base/$ea/workspaces", null, 404);
    $t->check('stale native assignment does not expose environment discovery', $aUid,
        'GET', $base, null, 200,
        static fn(array $r): bool => !in_array($ea, array_column($r['environments'] ?? [], 'id'), true));
    // The financial owner is still explicitly granted in this book, but
    // losing current group membership must conceal its data immediately.
    $ga->removeUser($b);
    $t->check('financial owner removed from group loses direct ledger access', $bUid,
        'GET', "/spaces/$spaceId/journals", null, 404);
    $t->check('removed financial owner cannot discover former workspace', $bUid,
        'GET', '/spaces', null, 200,
        static fn(array $r): bool => !in_array($spaceId, array_column($r['spaces'] ?? [], 'id'), true));
    $t->check('removed financial owner cannot read exchange-rate evidence', $bUid,
        'GET', "/spaces/$spaceId/exchange-rates", null, 404);
    $t->check('removed financial owner cannot replay or post a journal', $bUid,
        'POST', "$ledger/journals", $entry, 404);
    $t->check('removed financial owner cannot read balances', $bUid,
        'GET', "$ledger/accounts", null, 404);
    $t->check('removed financial owner cannot read trial balance reports', $bUid,
        'GET', $ledger . $reportQuery, null, 404);
    $t->check('removed financial owner cannot read profit and loss reports', $bUid,
        'GET', $ledger . $profitLossQuery, null, 404);
    $t->check('removed financial owner cannot preview an import', $bUid,
        'POST', "$ledger/preview", ['exportJson' => '{}'], 404);
    $t->check('removed financial owner cannot apply an import', $bUid,
        'POST', "$ledger/import",
        ['exportJson' => '{}', 'previewHash' => str_repeat('0', 64), 'confirmed' => true], 404);
    if ($withNfse) {
        $t->checkModule('removed financial owner cannot list fiscal drafts', $bUid, $nfse,
            'GET', $draftsA, null, 404);
        $t->checkModule('removed financial owner cannot create a fiscal draft', $bUid, $nfse,
            'POST', $draftsA, $draftPayload('nfse:native:removed', $cnpjA, $companyA), 404);
    }
    // Recovery: restoring current membership revives the unchanged explicit
    // grant, with no reassignment and with exact posted facts preserved.
    $ga->addUser($b);
    $t->check('restored group membership recovers the same journal exactly', $bUid,
        'GET', "$ledger/journals", null, 200, static fn(array $r): bool => $normalizePostings($r) === $journals);
    $t->check('restored group membership recovers the same exact balances', $bUid,
        'GET', "$ledger/accounts", null, 200, static fn(array $r): bool => $r === $balances);
    $t->check('restored financial owner replay does not duplicate the posting', $bUid,
        'POST', "$ledger/journals", $entry, 201,
        static fn(array $r): bool => ($r['replayed'] ?? null) === true && ($r['id'] ?? null) === $posted['id']);
    if ($withNfse) {
        $t->checkModule('restored group membership recovers the same fiscal draft', $bUid, $nfse,
            'GET', $draftsA, null, 200, static fn(array $r): bool => $r === $draftListA);
    }
    $t->check('native admin B is unaffected by A revocation', $bUid,
        'GET', "$base/$eb/workspaces", null, 200);
} finally {
    $session->setUser($admin);
    foreach ($created as $group) {
        foreach ($subAdmins->getGroupsSubAdmins($group) as $subAdmin) {
            $subAdmins->deleteSubAdmin($subAdmin, $group);
        }
        $group->delete();
    }
    $governance->configure($wasManaged);
    $session->setUser(null);
}
$t->finish();
echo 'RESULT|saas-native-subadmin|database=',
    \OC::$server->get(\OCP\IDBConnection::class)->getDatabaseProvider(true),
    '|fiscal_draft_cases=', ($withNfse ?? false) ? 'ran' : 'not_run', '|status=passed', PHP_EOL;
