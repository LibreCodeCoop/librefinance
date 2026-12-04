<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/lib/base.php';
require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$report = 'librefinance_reports';
$space = $t->check('create finance module space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic plugin integration', 'kind' => 'collective', 'currency' => 'BRL'], 201);
$id = (int)$space['id'];
$path = '/spaces/' . $id;
$assertReport = static fn(array $v): bool => count(array_filter($v['modules'] ?? [],
    static fn(array $m): bool => $m['id'] === $report && $m['enabled'] === true
        && ($m['contractVersion'] ?? null) === 1
        && ($m['blockedByPolicy'] ?? null) === false)) === 1;
$t->check('built-in reports discovered by core', $a, 'GET', $path . '/modules', null, 200, $assertReport);
$t->check('unrelated user cannot list modules', $b, 'GET', $path . '/modules', null, 404);

// The NFS-e extension redirects to the ONE canonical LibreFinance UI.
// Import is a core feature and no longer registers a separate page route.
// Redirect is after backend space and module authorization.
$fetchPage = static function(string $appId, string $user) use ($id): array {
    $url = 'http://127.0.0.1/index.php/apps/' . $appId . '/spaces/' . $id . '?embed=1';
    $h = curl_init($url);
    $location = '';
    curl_setopt_array($h, [
        CURLOPT_HEADERFUNCTION => static function($handle, string $line) use (&$location): int {
            if (stripos($line, 'Location:') === 0) {
                $location = trim(substr($line, strlen('Location:')));
            }
            return strlen($line);
        },
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_HTTPHEADER => ['OCS-APIREQUEST: true'],
        CURLOPT_USERPWD => $user . ':' . getenv('LF_TEST_USER_PASS'),
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15,
    ]);
    $html = curl_exec($h);
    $code = (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE);
    return [
        'code' => $code,
        'location' => $location,
        'html' => is_string($html) ? $html : '',
    ];
};
$appsWithPages = [
    'librefinance_nfse' => 'nfse',
];
foreach ($appsWithPages as $appId => $view) {
    $permitted = $fetchPage($appId, $a);
    $t->record($appId . ' redirects to canonical authorized finance workspace',
        $permitted['code'] === 303
            && str_contains($permitted['location'], '/apps/librefinance/')
            && str_contains($permitted['location'], 'spaceId=' . $id)
            && str_contains($permitted['location'], 'view=' . $view)
            && !str_contains($permitted['html'], 'id="header"'),
        'HTTP ' . $permitted['code']);
    $denied = $fetchPage($appId, $b);
    $t->record($appId . ' denies unrelated users without a PHP type error',
        $denied['code'] === 404,
        'HTTP ' . $denied['code']);
}

$retiredPage = $fetchPage('librefinance_import', $a);
$t->record('retired Import app URL is no longer independently served',
    $retiredPage['code'] === 404,
    'HTTP ' . $retiredPage['code']);

$t->checkModule('read empty profit and loss', $a, $report, 'GET',
    $path . '/profit-loss?from=2026-01-01&through=2026-12-31', null, 200,
    static fn(array $v): bool => ($v['revenueMinor'] ?? null) === 0 && ($v['expenseMinor'] ?? null) === 0);
$t->checkModule('B denied profit and loss of A', $b, $report, 'GET',
    $path . '/profit-loss?from=2026-01-01&through=2026-12-31', null, 404);
$t->check('B denied changing module configuration', $b, 'PUT',
    $path . '/modules/' . $report, ['enabled' => false], 404);
$t->check('owner disables module only in space', $a, 'PUT',
    $path . '/modules/' . $report, ['enabled' => false], 200,
    static fn(array $v): bool => ($v['enabled'] ?? null) === false);
$t->check('core reports module disabled', $a, 'GET', $path . '/modules', null, 200,
    static fn(array $v): bool => count(array_filter($v['modules'] ?? [],
        static fn(array $m): bool => $m['id'] === $report && $m['enabled'] === false
            && ($m['blockedByPolicy'] ?? null) === false)) === 1);
$t->checkModule('disabled module blocks data access', $a, $report, 'GET',
    $path . '/profit-loss?from=2026-01-01&through=2026-12-31', null, 403,
    static fn(array $v): bool => ($v['error'] ?? null) === 'module_disabled');
$t->check('owner re-enables installed module', $a, 'PUT',
    $path . '/modules/' . $report, ['enabled' => true], 200,
    static fn(array $v): bool => ($v['enabled'] ?? null) === true);
$t->checkModule('re-enabled extension is available', $a, $report, 'GET',
    $path . '/trial-balance?through=2026-12-31', null, 200,
    static fn(array $v): bool => count($v['accounts'] ?? []) === 4);
$t->checkModule('invalid date rejected', $a, $report, 'GET',
    $path . '/profit-loss?from=2026-02-30&through=2026-12-31', null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_date');
$t->checkModule('inverted period rejected', $a, $report, 'GET',
    $path . '/profit-loss?from=2026-12-31&through=2026-01-01', null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_period');
$t->check('grant viewer for reports', $a, 'POST', $path . '/members',
    ['uid' => $b, 'role' => 'viewer'], 200);
// Regression: the descriptor role is a server-side floor, not only a menu filter.
// Exercise the public module service with the same synthetic viewer and the
// installed manager-only import module. Do not add a test-only HTTP endpoint.
\OC_App::loadApp('librefinance');
// Import is built into LibreFinance; the old optional app is not required.
$testUser = \OC::$server->get(\OCP\IUserManager::class)->get($b);
if ($testUser === null) {
    throw new \RuntimeException('Synthetic viewer account not found');
}
\OC::$server->get(\OCP\IUserSession::class)->setUser($testUser);
$moduleService = \OC::$server->get(\OCA\LibreFinance\Service\ModuleService::class);
$deniedManagerModule = false;
try {
    $moduleService->requireEnabled($id, 'librefinance_import', 'viewer');
} catch (\DomainException $e) {
    $deniedManagerModule = $e->getMessage() === 'permission_denied';
}
$t->record('viewer cannot use manager-only module through generic API gate',
    $deniedManagerModule, $deniedManagerModule ? 'permission_denied' : 'not denied');
$moduleService->requireEnabled($id, $report, 'viewer');
$t->record('viewer retains access to viewer-level module', true, 'authorized');
$expectDomain = static function (string $name, callable $operation, string $expected) use ($t): void {
    $actual = 'allowed';
    try {
        $operation();
    } catch (\DomainException $e) {
        $actual = $e->getMessage();
    }
    $t->record($name, $actual === $expected, $actual);
};
$expectDomain('unknown legacy role fails closed',
    static fn() => $moduleService->requireEnabled($id, $report, 'not_a_role'), 'invalid_role');
$moduleService->requireEnabledForCapability($id, $report, 'reports.read');
$t->record('viewer may use named report read capability', true, 'authorized');
$expectDomain('viewer cannot manage reports through named gate',
    static fn() => $moduleService->requireEnabledForCapability($id, $report, 'reports.manage'), 'permission_denied');
$expectDomain('named capability cannot bypass module descriptor floor',
    static fn() => $moduleService->requireEnabledForCapability($id, 'librefinance_import', 'workspace.read'), 'permission_denied');
$expectDomain('unknown named capability fails closed',
    static fn() => $moduleService->requireEnabledForCapability($id, $report, 'unknown.read'), 'unknown_financial_capability');

$deniedElevatedOperation = false;
try {
    $moduleService->requireEnabled($id, $report, 'manager');
} catch (\DomainException $e) {
    $deniedElevatedOperation = $e->getMessage() === 'permission_denied';
}
$t->record('viewer cannot use manager operation of viewer-level module',
    $deniedElevatedOperation, $deniedElevatedOperation ? 'permission_denied' : 'not denied');
$ownerUser = \OC::$server->get(\OCP\IUserManager::class)->get($a);
if ($ownerUser === null) {
    throw new \RuntimeException('Synthetic owner account not found');
}
\OC::$server->get(\OCP\IUserSession::class)->setUser($ownerUser);
$moduleService->requireEnabled($id, 'librefinance_import', 'viewer');
$t->record('owner retains access to manager-only module', true, 'authorized');

// Conformance: synthetic descriptors registered through the real OCP event
// dispatcher are refused when their app is unavailable or their contract is a
// future version, even for the finance owner, and cannot shadow a built-in
// domain's role floor. The listener is deactivated (and removed when the
// dispatcher supports it) in all cases. No app is installed and no successful
// runtime case is simulated; enabled-app success remains the real NFS-e cases.
$unavailableId = 'librefinance_syntheticgone';
$futureId = 'librefinance_syntheticfuture';
$shadowEvents = [];
$listenerActive = true;
$dispatcher = \OC::$server->get(\OCP\EventDispatcher\IEventDispatcher::class);
$syntheticListener = static function (\OCP\EventDispatcher\Event $event) use (&$listenerActive, $unavailableId, $futureId): void {
    if (!$listenerActive || !($event instanceof \OCA\LibreFinance\PublicAPI\RegisterModulesEvent)) {
        return;
    }
    $event->register(new \OCA\LibreFinance\PublicAPI\ModuleDescriptor(
        $unavailableId, 'Synthetic unavailable', 'App is not installed', $unavailableId . '.page.index'));
    $event->register(new \OCA\LibreFinance\PublicAPI\ModuleDescriptor(
        $futureId, 'Synthetic future', 'Future contract', $futureId . '.page.index', 'viewer', 2));
};
$dispatcher->addListener(\OCA\LibreFinance\PublicAPI\RegisterModulesEvent::class, $syntheticListener);
try {
    $listed = $moduleService->listForSpace($id)['modules'];
    $listedIds = array_column($listed, 'id');
    $t->record('unavailable and incompatible descriptors are not discovered for owner',
        !in_array($unavailableId, $listedIds, true) && !in_array($futureId, $listedIds, true),
        implode(',', $listedIds));
    foreach ([$unavailableId, $futureId] as $syntheticId) {
        $expectDomain("owner direct gate refuses unregistered-for-use module $syntheticId",
            static fn() => $moduleService->requireEnabled($id, $syntheticId, 'viewer'), 'module_not_found');
        $expectDomain("owner capability gate refuses module $syntheticId",
            static fn() => $moduleService->requireEnabledForCapability($id, $syntheticId, 'workspace.read'), 'module_not_found');
        $expectDomain("owner cannot toggle module $syntheticId",
            static fn() => $moduleService->toggle($id, $syntheticId, true), 'module_not_found');
    }
    // Built-in descriptors keep their own floor and version if an extension
    // tries to register the same ID with a weaker floor and another contract.
    $dispatcher->addListener(\OCA\LibreFinance\PublicAPI\RegisterModulesEvent::class,
        static function (\OCP\EventDispatcher\Event $event) use (&$listenerActive): void {
            if ($listenerActive && $event instanceof \OCA\LibreFinance\PublicAPI\RegisterModulesEvent) {
                $event->register(new \OCA\LibreFinance\PublicAPI\ModuleDescriptor(
                    'librefinance_import', 'Shadow import', 'Must be ignored',
                    'librefinance_import.page.index', 'viewer', 2));
            }
        });
    $shadowed = array_values(array_filter($moduleService->listForSpace($id)['modules'],
        static fn(array $m): bool => $m['id'] === 'librefinance_import'));
    $t->record('extension cannot weaken built-in role floor or contract version',
        count($shadowed) === 1 && $shadowed[0]['requiredRole'] === 'manager'
            && $shadowed[0]['contractVersion'] === 1,
        json_encode($shadowed));
} finally {
    $listenerActive = false;
    if (method_exists($dispatcher, 'removeListener')) {
        $dispatcher->removeListener(\OCA\LibreFinance\PublicAPI\RegisterModulesEvent::class, $syntheticListener);
    }
    \OC::$server->get(\OCP\IUserSession::class)->setUser($ownerUser);
}
$t->record('synthetic discovery listener is inactive after conformance case',
    !in_array($unavailableId, array_column($moduleService->listForSpace($id)['modules'], 'id'), true), 'inactive');
// Reusable conformance assertions for optional bank, payment, fiscal and
// specialized apps. For one module ID the closure registers a synthetic
// descriptor through the real OCP dispatcher (listener always deactivated and
// removed in finally) and asserts, as the finance owner:
//  - a compatible descriptor whose app is not enabled is not discovered and the
//    gates answer module_not_found;
//  - an incompatible contract version is never discovered or authorized;
//  - a built-in ID claimed by an extension is ignored (role floor and version
//    stay the built-in ones) when $builtin is true;
//  - an app-owned route outside the app namespace is rejected at construction.
// Workspace-disabled behavior (module_disabled) is asserted by
// $assertWorkspaceDisabled below. No app is installed and no core table is written.
$assertModuleConformance = static function (string $moduleId, int $version, bool $builtin = false)
    use ($t, $id, $moduleService, $dispatcher, $expectDomain, $ownerUser): void {
    $active = true;
    $listener = static function (\OCP\EventDispatcher\Event $event) use (&$active, $moduleId, $version): void {
        if ($active && $event instanceof \OCA\LibreFinance\PublicAPI\RegisterModulesEvent) {
            $event->register(new \OCA\LibreFinance\PublicAPI\ModuleDescriptor(
                $moduleId, 'Synthetic conformance', 'Synthetic descriptor', $moduleId . '.page.index',
                'viewer', $version));
        }
    };
    $dispatcher->addListener(\OCA\LibreFinance\PublicAPI\RegisterModulesEvent::class, $listener);
    try {
        \OC::$server->get(\OCP\IUserSession::class)->setUser($ownerUser);
        $label = "$moduleId v$version";
        $listed = array_values(array_filter($moduleService->listForSpace($id)['modules'],
            static fn(array $m): bool => $m['id'] === $moduleId));
        if ($builtin) {
            $t->record("built-in ID claimed by extension is ignored: $label",
                count($listed) === 1 && $listed[0]['contractVersion'] === 1
                    && $listed[0]['requiredRole'] === 'manager',
                json_encode($listed));
        } else {
            $t->record("not-enabled or incompatible descriptor is not discovered: $label",
                $listed === [], json_encode($listed));
            $expectDomain("module_not_found from requireEnabled: $label",
                static fn() => $moduleService->requireEnabled($id, $moduleId, 'viewer'), 'module_not_found');
            $expectDomain("module_not_found from capability gate: $label",
                static fn() => $moduleService->requireEnabledForCapability($id, $moduleId, 'workspace.read'), 'module_not_found');
        }
        $rejected = false;
        try {
            new \OCA\LibreFinance\PublicAPI\ModuleDescriptor(
                $moduleId, 'Synthetic conformance', 'Synthetic descriptor', 'librefinance_foreignapp.page.index',
                'viewer', $version);
        } catch (\InvalidArgumentException $e) {
            $rejected = $e->getMessage() === 'Module route must belong to its app';
        }
        $t->record("route outside the app namespace is rejected at construction: $label", $rejected,
            $rejected ? 'rejected' : 'accepted');
    } finally {
        $active = false;
        if (method_exists($dispatcher, 'removeListener')) {
            $dispatcher->removeListener(\OCA\LibreFinance\PublicAPI\RegisterModulesEvent::class, $listener);
        }
    }
};
// Workspace-disabled module: discovered but denied with module_disabled, and
// restored in all cases.
$assertWorkspaceDisabled = static function (string $moduleId) use ($t, $id, $moduleService, $expectDomain, $ownerUser): void {
    \OC::$server->get(\OCP\IUserSession::class)->setUser($ownerUser);
    $moduleService->toggle($id, $moduleId, false);
    try {
        $expectDomain("workspace-disabled module is denied by requireEnabled: $moduleId",
            static fn() => $moduleService->requireEnabled($id, $moduleId, 'viewer'), 'module_disabled');
        $expectDomain("workspace-disabled module is denied by capability gate: $moduleId",
            static fn() => $moduleService->requireEnabledForCapability($id, $moduleId, 'workspace.read'), 'module_disabled');
    } finally {
        $moduleService->toggle($id, $moduleId, true);
    }
};
// Real RegisterModulesEvent (OCP Event) semantics, not loadable in the unit suite:
// duplicate appId is rejected keeping the first descriptor, and a future-version
// descriptor is registrable but incompatible, with deterministic ordering.
$registration = new \OCA\LibreFinance\PublicAPI\RegisterModulesEvent();
$firstDescriptor = new \OCA\LibreFinance\PublicAPI\ModuleDescriptor(
    'librefinance_syntheticdup', 'First', 'Synthetic', 'librefinance_syntheticdup.page.index');
$registration->register($firstDescriptor);
$duplicateMessage = 'not rejected';
try {
    $registration->register(new \OCA\LibreFinance\PublicAPI\ModuleDescriptor(
        'librefinance_syntheticdup', 'Second', 'Synthetic', 'librefinance_syntheticdup.page.index', 'manager'));
} catch (\LogicException $e) {
    $duplicateMessage = $e->getMessage();
}
$t->record('duplicate module registration is rejected and keeps the first descriptor',
    $duplicateMessage === 'Module already registered: librefinance_syntheticdup'
        && $registration->modules() === ['librefinance_syntheticdup' => $firstDescriptor],
    $duplicateMessage);
$registration->register(new \OCA\LibreFinance\PublicAPI\ModuleDescriptor(
    'librefinance_synthzfuture', 'Future', 'Synthetic', 'librefinance_synthzfuture.page.index', 'viewer', 2));
$t->record('future descriptor is registrable but incompatible and ordered by ID',
    array_keys($registration->modules()) === ['librefinance_syntheticdup', 'librefinance_synthzfuture']
        && $registration->modules()['librefinance_synthzfuture']->isCompatible() === false,
    implode(',', array_keys($registration->modules())));
$assertModuleConformance($unavailableId, 1);
$assertModuleConformance($futureId, 2);
$assertModuleConformance('librefinance_import', 2, true);
$assertWorkspaceDisabled($report);

// The public extension seam must enforce the protected domain even if a
// different enabled module is supplied. No financial writes are needed.
$api = \OC::$server->get(\OCA\LibreFinance\PublicAPI\FinanceApi::class);
$bank = 'librefinance_banking';
$import = 'librefinance_import';
$reportOperations = [
    'profitLoss' => static fn() => $api->profitLoss($id, $bank, '2026-01-01', '2026-12-31'),
    'cashFlow' => static fn() => $api->cashFlow($id, $bank, '2026-01-01', '2026-12-31'),
    'trialBalance' => static fn() => $api->trialBalance($id, $bank, '2026-12-31'),
];
foreach ($reportOperations as $name => $operation) {
    $operation();
    $t->record("enabled caller and report domain allow $name", true, 'authorized');
}
$moduleService->toggle($id, $report, false);
try {
    foreach ($reportOperations as $name => $operation) {
        $expectDomain("alternate module cannot bypass disabled report domain: $name",
            $operation, 'module_disabled');
    }
} finally {
    $moduleService->toggle($id, $report, true);
}
$api->importLiquidAccountCodes($id, $bank, ['1000']);
$moduleService->toggle($id, $import, false);
try {
    $expectDomain('alternate module cannot bypass disabled import domain',
        static fn() => $api->importLiquidAccountCodes($id, $bank, ['1000']), 'module_disabled');
} finally {
    $moduleService->toggle($id, $import, true);
}

$t->checkModule('viewer can inspect reports', $b, $report, 'GET',
    $path . '/trial-balance?through=2026-12-31', null, 200);
$t->check('viewer cannot turn module off', $b, 'PUT',
    $path . '/modules/' . $report, ['enabled' => false], 403,
    static fn(array $v): bool => ($v['error'] ?? null) === 'permission_denied');
$t->check('revoke viewer', $a, 'DELETE', $path . '/members/' . $b, null, 200);
$t->checkModule('revoked viewer denied reports', $b, $report, 'GET',
    $path . '/trial-balance?through=2026-12-31', null, 404);

// Scoped denial and revocation through the public module gates. A synthetic
// Nextcloud group administrator has no financial membership or capability.
// History tables are snapshotted: the optional-module path must not write them.
$historySnapshot = static function () use ($id): array {
    $db = \OC::$server->get(\OCP\IDBConnection::class);
    $snapshot = [];
    foreach (['lf_accounts', 'lf_journals', 'lf_postings', 'lf_audit'] as $table) {
        $q = $db->getQueryBuilder();
        $q->select('id')->from($table)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC');
        $snapshot[$table] = array_map('intval', $q->executeQuery()->fetchFirstColumn());
    }
    return $snapshot;
};
$expectDenied = static function (string $name, callable $operation) use ($t): void {
    $actual = 'allowed';
    try {
        $operation();
    } catch (\DomainException $e) {
        $actual = $e->getMessage();
    }
    $t->record($name, in_array($actual, ['space_not_found', 'permission_denied'], true), $actual);
};
$userManager = \OC::$server->get(\OCP\IUserManager::class);
$groupManager = \OC::$server->get(\OCP\IGroupManager::class);
$sessionService = \OC::$server->get(\OCP\IUserSession::class);
$gadminUid = 'lfsyntheticgadm';
$gadminGroup = 'lf_synth_modules_grp';
$gadmin = null;
$synthGroup = null;
$historyBefore = $historySnapshot();
try {
    $gadmin = $userManager->get($gadminUid) ?? $userManager->createUser($gadminUid, bin2hex(random_bytes(16)));
    $synthGroup = $groupManager->get($gadminGroup) ?? $groupManager->createGroup($gadminGroup);
    if ($gadmin === null || $synthGroup === null) {
        throw new \RuntimeException('Synthetic group administrator could not be provisioned');
    }
    $synthGroup->addUser($gadmin);
    $groupManager->getSubAdmin()->createSubAdmin($gadmin, $synthGroup);
    $sessionService->setUser($gadmin);
    $expectDenied('group administrator without financial capability cannot list modules',
        static fn() => $moduleService->listForSpace($id));
    $expectDenied('group administrator without financial capability denied requireEnabled',
        static fn() => $moduleService->requireEnabled($id, $report, 'viewer'));
    $expectDenied('group administrator without financial capability denied capability gate',
        static fn() => $moduleService->requireEnabledForCapability($id, $report, 'reports.read'));
    $expectDenied('group administrator cannot toggle module',
        static fn() => $moduleService->toggle($id, $report, false));
} finally {
    $sessionService->setUser($ownerUser);
    if ($gadmin !== null && $synthGroup !== null) {
        $groupManager->getSubAdmin()->deleteSubAdmin($gadmin, $synthGroup);
        $synthGroup->removeUser($gadmin);
    }
    $synthGroup?->delete();
    $gadmin?->delete();
}

$asUser = static function (string $uid) use ($userManager, $sessionService): void {
    $user = $userManager->get($uid);
    if ($user === null) {
        throw new \RuntimeException('Synthetic account not found');
    }
    $sessionService->setUser($user);
};
$t->check('re-grant viewer for revocation scenario', $a, 'POST', $path . '/members',
    ['uid' => $b, 'role' => 'viewer'], 200);
$asUser($b);
$moduleService->requireEnabledForCapability($id, $report, 'reports.read');
$t->record('member with capability is authorized before disabling', true, 'authorized');
$asUser($a);
$moduleService->toggle($id, $report, false);
try {
    $asUser($b);
    $expectDomain('disabled module denies member requireEnabled',
        static fn() => $moduleService->requireEnabled($id, $report, 'viewer'), 'module_disabled');
    $expectDomain('disabled module denies member capability gate',
        static fn() => $moduleService->requireEnabledForCapability($id, $report, 'reports.read'), 'module_disabled');
} finally {
    $asUser($a);
    $moduleService->toggle($id, $report, true);
}
$asUser($b);
$moduleService->requireEnabledForCapability($id, $report, 'reports.read');
$t->record('re-enabling the module restores member access', true, 'authorized');
$asUser($a);
$t->check('owner revokes viewer capability again', $a, 'DELETE', $path . '/members/' . $b, null, 200);
$asUser($b);
$expectDenied('revoked member denied later requireEnabled',
    static fn() => $moduleService->requireEnabled($id, $report, 'viewer'));
$expectDenied('revoked member denied later capability gate',
    static fn() => $moduleService->requireEnabledForCapability($id, $report, 'reports.read'));
$asUser($a);
$historyAfter = $historySnapshot();
$t->record('revocation, disabling and group-admin denial preserve ledger rows and IDs',
    $historyAfter['lf_accounts'] === $historyBefore['lf_accounts']
        && $historyAfter['lf_journals'] === $historyBefore['lf_journals']
        && $historyAfter['lf_postings'] === $historyBefore['lf_postings'],
    json_encode(array_map('count', $historyAfter)));
$t->record('audit history keeps every prior row ID',
    array_diff($historyBefore['lf_audit'], $historyAfter['lf_audit']) === [],
    json_encode(array_map('count', $historyAfter)));

// The external NFS-e draft app uses the core public FinanceApi to authorize
// requests. A global policy must deny its real HTTP routes before any draft is
// read or written. This lab is disposable; restore the policy in all cases.
$admin = \OC::$server->get(\OCP\IUserManager::class)->get('synthetictestadmin');
if ($admin === null) {
    throw new \RuntimeException('Disposable Nextcloud instance admin not found');
}
$session = \OC::$server->get(\OCP\IUserSession::class);
$policies = \OC::$server->get(\OCA\LibreFinance\Service\SaasPolicyService::class);
$policyRestricted = false;
try {
    $session->setUser($admin);
    $policies->writeInstance('regional.nfseDrafts.enabled', false, 0);
    $policyRestricted = true;
    $session->setUser($ownerUser);
    $t->checkModule('global fiscal draft denial blocks optional NFS-e read', $a,
        'librefinance_nfse', 'GET', $path . '/drafts', null, 403,
        static fn(array $r): bool => ($r['error'] ?? null) === 'module_disabled');
    $t->checkModule('global fiscal draft denial blocks optional NFS-e write', $a,
        'librefinance_nfse', 'POST', $path . '/drafts',
        ['operationKey' => 'nfse:forbidden:synthetic',
            'issuerCnpj' => '99999999000191', 'municipalityCode' => '3304557',
            'competence' => '2026-11-20', 'serviceCode' => '01.01',
            'description' => 'Synthetic forbidden fiscal draft',
            'amountMinor' => 10000], 403,
        static fn(array $r): bool => ($r['error'] ?? null) === 'module_disabled');
    $t->check('optional NFS-e effective flag reflects global denial', $a,
        'GET', $path . '/modules', null, 200,
        static fn(array $r): bool => count(array_filter($r['modules'] ?? [],
            static fn(array $module): bool => ($module['id'] ?? null) === 'librefinance_nfse'
                && ($module['enabled'] ?? null) === false
                && ($module['blockedByPolicy'] ?? null) === true)) === 1);
    $t->check('local NFS-e activation cannot override the global policy', $a,
        'PUT', $path . '/modules/librefinance_nfse', ['enabled' => true], 200,
        static fn(array $r): bool => ($r['enabled'] ?? null) === false
            && ($r['blockedByPolicy'] ?? null) === true);
} finally {
    if ($policyRestricted) {
        $session->setUser($admin);
        $policies->clearInstance('regional.nfseDrafts.enabled', 1);
    }
    $session->setUser($ownerUser);
}
$t->checkModule('optional NFS-e draft API works again with no forbidden writes persisted', $a,
    'librefinance_nfse', 'GET', $path . '/drafts', null, 200,
    static fn(array $r): bool => ($r['drafts'] ?? null) === []);
$factory = static function (string $providerId, string $applicationId): \OCA\LibreFinance\Domain\Banking\Providers\BankProviderInterface {
    return new class($providerId, $applicationId) implements \OCA\LibreFinance\Domain\Banking\Providers\BankProviderInterface {
        public function __construct(private string $providerId, private string $applicationId) {}
        public function id(): string { return $this->providerId; }
        public function appId(): string { return $this->applicationId; }
        public function name(): string { return 'Dummy Bank'; }
        public function fetch(\OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext $context, \DateTimeImmutable $from, \DateTimeImmutable $through): iterable { return []; }
    };
};

$eventValid = new \OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent();
$p1 = $factory('valid_provider', 'librefinance_example');
$eventValid->register($p1);
$t->record('valid registration', array_keys($eventValid->providers()) === ['valid_provider'], 'Registers valid provider successfully.');

$caughtDuplicate = false;
try {
    $eventDuplicate = new \OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent();
    $eventDuplicate->register($factory('valid_provider', 'librefinance_example'));
    $eventDuplicate->register($factory('valid_provider', 'librefinance_example'));
} catch (\LogicException $e) {
    if ($e->getMessage() === 'invalid_or_duplicate_bank_provider') {
        $caughtDuplicate = true;
    }
}
$t->record('duplicate throws', $caughtDuplicate, 'Duplicate provider registration throws LogicException.');

$caughtTerminal1 = false;
try {
    $eventTerm1 = new \OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent();
    $eventTerm1->register($factory("valid_provider\n", "librefinance_example"));
} catch (\LogicException $e) {
    if ($e->getMessage() === 'invalid_or_duplicate_bank_provider') {
        $caughtTerminal1 = true;
    }
}
$t->record('terminal actual LF in provider ID', $caughtTerminal1, 'Rejects terminal LF in provider ID.');

$caughtTerminal2 = false;
try {
    $eventTerm2 = new \OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent();
    $eventTerm2->register($factory("valid_provider", "librefinance_example\n"));
} catch (\LogicException $e) {
    if ($e->getMessage() === 'invalid_or_duplicate_bank_provider') {
        $caughtTerminal2 = true;
    }
}
$t->record('terminal actual LF in app ID', $caughtTerminal2, 'Rejects terminal LF in app ID.');

$caughtReserved = false;
try {
    $eventRes = new \OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent();
    $eventRes->register($factory('csv_manual', 'librefinance_example'));
} catch (\LogicException $e) {
    if ($e->getMessage() === 'invalid_or_duplicate_bank_provider') {
        $caughtReserved = true;
    }
}
$t->record('reserved csv_manual', $caughtReserved, 'Rejects reserved csv_manual ID.');

$t->finish();
