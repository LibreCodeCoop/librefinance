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
$app = 'librefinance';
$tag = bin2hex(random_bytes(5));
$workspace = $t->check('create isolated migration workspace', $a, 'POST', '/spaces', [
    'name' => 'Synthetic migration evaluation', 'kind' => 'organization', 'currency' => 'BRL',
], 201);
$spaceId = (int)$workspace['id'];
$base = '/spaces/' . $spaceId;

$t->check('discover core migration engine for a manager', $a, 'GET',
    $base . '/modules', null, 200, static fn(array $v): bool =>
        count(array_filter($v['modules'] ?? [], static fn(array $m): bool =>
            $m['id'] === 'librefinance_import')) === 1);

$fixture = [
    'format' => 'librefinance.normalized.v1',
    'source' => ['system' => 'generic', 'companyId' => 'synthetic-' . $tag],
    'contacts' => [
        ['sourceId' => 'contact-13', 'name' => 'Synthetic migration customer', 'kind' => 'customer',
            'email' => 'example-' . $tag . '@example.invalid', 'taxId' => null],
    ],
    'categories' => [
        // Reversed order proves topological resolution of a child before its parent.
        ['sourceId' => 'category-22', 'code' => 'CHILD_' . $tag,
            'name' => 'Synthetic child', 'kind' => 'income',
            'parentSourceId' => 'category-21', 'accountCode' => null],
        ['sourceId' => 'category-21', 'code' => 'PARENT_' . $tag,
            'name' => 'Synthetic parent', 'kind' => 'income',
            'parentSourceId' => null, 'accountCode' => '4000'],
    ],
];
// A same-class group is not a postable account. A fresh source identity
// isolates the rejection from source replay or code collision.
$groupCode = 'GROUP_' . $tag;
$importGroup = $t->check('create income account group for import preview', $a, 'POST',
    $base . '/accounts', ['code' => $groupCode, 'name' => 'Synthetic income group',
        'class' => 'revenue', 'kind' => 'group'], 201);
$groupFixture = $fixture;
$groupFixture['source']['companyId'] = 'group-' . $tag;
$groupFixture['categories'][1]['accountCode'] = $groupCode;
$groupRequest = ['exportJson' => json_encode($groupFixture, JSON_THROW_ON_ERROR)];
$groupPreview = $t->checkModule('preview rejects a same-class non-postable group', $a, $app,
    'POST', $base . '/preview', $groupRequest, 200,
    static fn(array $v): bool => $v['ready'] === false
        && ($v['counts']['conflict'] ?? null) === 1
        && count(array_filter($v['issues'] ?? [], static fn(array $i): bool =>
            $i['kind'] === 'category' && $i['sourceId'] === 'category-21'
            && $i['reason'] === 'account_not_found_or_incompatible')) === 1);
$t->checkModule('confirmed group import cannot create records', $a, $app, 'POST',
    $base . '/import', $groupRequest + ['previewHash' => $groupPreview['previewHash'],
        'confirmed' => true], 409);
$t->check('group rejection left contacts unmodified', $a, 'GET', $base . '/contacts',
    null, 200, static fn(array $v): bool => $v['contacts'] === []);
$t->check('group rejection left categories unmodified', $a, 'GET', $base . '/categories',
    null, 200, static fn(array $v): bool => $v['categories'] === []);
// Remove the unreferenced fixture group so the shared workspace keeps the account
// count the later bank-import checks expect.
$t->check('remove the unreferenced import-preview group', $a, 'DELETE',
    $base . '/accounts/' . (int)$importGroup['id'], null, 200);
// The existing leaf fixture below is the positive control.
$json = json_encode($fixture, JSON_THROW_ON_ERROR);
$request = ['exportJson' => $json];
$t->checkModule('another user cannot preview migration', $b, $app, 'POST',
    $base . '/preview', $request, 404);
$preview = $t->checkModule('read-only preview with independent source identity',
    $a, $app, 'POST', $base . '/preview', $request, 200, static fn(array $v): bool =>
        ($v['ready'] ?? false) === true
        && ($v['counts']['new'] ?? null) === 3
        && ($v['counts']['conflict'] ?? null) === 0
        && !array_key_exists('_account_map', $v));
$t->check('preview left contacts unmodified', $a, 'GET', $base . '/contacts',
    null, 200, static fn(array $v): bool => $v['contacts'] === []);
$t->check('preview left categories unmodified', $a, 'GET', $base . '/categories',
    null, 200, static fn(array $v): bool => $v['categories'] === []);

$t->checkModule('cannot import without explicit confirmation',
    $a, $app, 'POST', $base . '/import',
    $request + ['previewHash' => $preview['previewHash'], 'confirmed' => false], 422);
$t->checkModule('changed preview hash blocks import',
    $a, $app, 'POST', $base . '/import',
    $request + ['previewHash' => str_repeat('0', 64), 'confirmed' => true], 409);
$import = $t->checkModule('atomic import of contact and parent-child categories',
    $a, $app, 'POST', $base . '/import',
    $request + ['previewHash' => $preview['previewHash'], 'confirmed' => true], 200,
    static fn(array $v): bool =>
        ($v['created'] ?? null) === 3 && ($v['skipped'] ?? null) === 0
        && ($v['complete'] ?? false) === true);
$cats = $t->check('imported category hierarchy and inherited account',
    $a, 'GET', $base . '/categories', null, 200, static function(array $v): bool {
        $categories = $v['categories'] ?? [];
        if (count($categories) !== 2) { return false; }
        $byCode = [];
        foreach ($categories as $cat) { $byCode[$cat['code']] = $cat; }
        if (count($byCode) !== 2) { return false; }
        $parent = current(array_filter($categories,
            static fn(array $cat): bool => $cat['parent_id'] === null));
        $child = current(array_filter($categories,
            static fn(array $cat): bool => $cat['parent_id'] !== null));
        return is_array($parent) && is_array($child)
            && $child['parent_id'] === $parent['id']
            && $child['effective_account_id'] === $parent['effective_account_id'];
    });
$t->check('exactly one contact imported',
    $a, 'GET', $base . '/contacts', null, 200,
    static fn(array $v): bool => count($v['contacts'] ?? []) === 1);

$t->checkModule('repeated identical batch never duplicates target records',
    $a, $app, 'POST', $base . '/import',
    $request + ['previewHash' => $preview['previewHash'], 'confirmed' => true], 200,
    static fn(array $v): bool => ($v['created'] ?? null) === 0
        && ($v['skipped'] ?? null) === 3);
$t->checkModule('replaying same source with changed fields is a visible conflict',
    $a, $app, 'POST', $base . '/preview',
    ['exportJson' => json_encode(array_replace($fixture,
        ['contacts' => [array_replace($fixture['contacts'][0],
            ['name' => 'Changed after import'])]]), JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => $v['ready'] === false
        && ($v['counts']['conflict'] ?? null) === 1);

$wrongAccount = $fixture;
$wrongAccount['categories'][1]['accountCode'] = '5000';
$wrongJson = json_encode($wrongAccount, JSON_THROW_ON_ERROR);
$t->checkModule('preview rejects incompatible account class',
    $a, $app, 'POST', $base . '/preview', ['exportJson' => $wrongJson], 200,
    static fn(array $v): bool => $v['ready'] === false
        && count($v['issues'] ?? []) >= 1);
$cycle = $fixture;
$cycle['source']['companyId'] = 'cycle-' . $tag;
$cycle['categories'][1]['parentSourceId'] = 'category-22';
$cycleJson = json_encode($cycle, JSON_THROW_ON_ERROR);
$cyclePreview = $t->checkModule('preview detects cyclic category inheritance',
    $a, $app, 'POST', $base . '/preview', ['exportJson' => $cycleJson], 200,
    static fn(array $v): bool => $v['ready'] === false
        && count(array_filter($v['issues'] ?? [], static fn(array $i): bool =>
            $i['reason'] === 'parent_cycle')) >= 1);
$t->checkModule('cyclic batch cannot write any contact or category',
    $a, $app, 'POST', $base . '/import',
    ['exportJson' => $cycleJson, 'previewHash' => $cyclePreview['previewHash'],
        'confirmed' => true], 409);

$dup = $fixture;
$dup['contacts'][] = $dup['contacts'][0];
$t->checkModule('duplicated source record ID rejected',
    $a, $app, 'POST', $base . '/preview',
    ['exportJson' => json_encode($dup, JSON_THROW_ON_ERROR)], 422);
$t->checkModule('invalid JSON denied',
    $a, $app, 'POST', $base . '/preview', ['exportJson' => '{not json}'], 422);
$t->checkModule('oversized import blocked',
    $a, $app, 'POST', $base . '/preview',
    ['exportJson' => str_repeat('x', 131073)], 422);

$otherSource = $fixture;
$otherSource['source']['companyId'] = 'another-company-' . $tag;
$otherSource['categories'] = [];
$otherJson = json_encode($otherSource, JSON_THROW_ON_ERROR);
$otherPreview = $t->checkModule('same source record ID in different company is independent',
    $a, $app, 'POST', $base . '/preview', ['exportJson' => $otherJson], 200,
    static fn(array $v): bool => $v['ready'] && $v['counts']['new'] === 1);
$t->checkModule('second source company contact imported separately',
    $a, $app, 'POST', $base . '/import',
    ['exportJson' => $otherJson, 'previewHash' => $otherPreview['previewHash'],
        'confirmed' => true], 200,
    static fn(array $v): bool => $v['created'] === 1);

$foreignCategory = $fixture;
$foreignCategory['source']['companyId'] = 'clash-' . $tag;
$foreignJson = json_encode($foreignCategory, JSON_THROW_ON_ERROR);
$foreignPreview = $t->checkModule('preview flags code already used by another source',
    $a, $app, 'POST', $base . '/preview', ['exportJson' => $foreignJson], 200,
    static fn(array $v): bool => $v['ready'] === false
        && count(array_filter($v['issues'], static fn(array $i): bool =>
            $i['reason'] === 'category_code_in_use')) >= 1);
$t->checkModule('conflicting category source cannot write contact first',
    $a, $app, 'POST', $base . '/import',
    ['exportJson' => $foreignJson, 'previewHash' => $foreignPreview['previewHash'],
        'confirmed' => true], 409);
$t->check('refused import left source company contacts untouched',
    $a, 'GET', $base . '/contacts', null, 200,
    static fn(array $v): bool => count($v['contacts'] ?? []) === 2);

$companyFixture = [
    'format' => 'librefinance.normalized.v1',
    'source' => ['system' => 'generic', 'companyId' => 'org-' . $tag],
    'company' => ['sourceId' => 'org-' . $tag,
        'legalName' => 'Synthetic Imported Cooperative', 'country' => 'BR',
        'taxId' => '12345678000190', 'tradeName' => 'Synthetic Trading',
        'municipalRegistration' => 'SYN-1', 'stateRegistration' => null],
    'contacts' => [], 'categories' => [],
];
$companyJson = json_encode($companyFixture, JSON_THROW_ON_ERROR);
$coveragePath = $base . '/coverage?sourceCompanyId=org-' . $tag;
$t->checkModule('coverage does not claim source completeness before import',
    $a, $app, 'GET', $coveragePath, null, 200,
    static fn(array $v): bool => ($v['kinds']['company']['mapped'] ?? null) === 0
        && ($v['completeSourceMigration'] ?? true) === false
        && ($v['sourceInventoryVerified'] ?? true) === false);
$t->checkModule('other user denied company coverage', $b, $app, 'GET',
    $coveragePath, null, 404);
$companyPreview = $t->checkModule('preview legal entity before any mutation',
    $a, $app, 'POST', $base . '/preview',
    ['exportJson' => $companyJson], 200,
    static fn(array $v): bool => $v['ready'] === true
        && $v['counts']['new'] === 1 && $v['total'] === 1);
$t->check('company preview leaves destination unchanged', $a,
    'GET', $base . '/companies', null, 200,
    static fn(array $v): bool => $v['companies'] === []);
$companyImport = ['exportJson' => $companyJson,
    'previewHash' => $companyPreview['previewHash'], 'confirmed' => true];
$t->checkModule('atomically import legal entity and durable source mapping',
    $a, $app, 'POST', $base . '/import', $companyImport, 200,
    static fn(array $v): bool => $v['created'] === 1 && $v['total'] === 1);
$t->check('legal entity actually exists in destination', $a,
    'GET', $base . '/companies', null, 200,
    static fn(array $v): bool => count($v['companies'] ?? []) === 1
        && $v['companies'][0]['legal_name'] === 'Synthetic Imported Cooperative');
$t->checkModule('coverage counts actual mapped and present legal entities',
    $a, $app, 'GET', $coveragePath, null, 200,
    static fn(array $v): bool => $v['kinds']['company']['mapped'] === 1
        && $v['kinds']['company']['targetPresent'] === 1
        && $v['kinds']['company']['missingTarget'] === 0
        && $v['kinds']['contact']['mapped'] === 0
        && $v['completeSourceMigration'] === false);
$t->checkModule('identical company import replay does not duplicate',
    $a, $app, 'POST', $base . '/import', $companyImport, 200,
    static fn(array $v): bool => $v['created'] === 0 && $v['skipped'] === 1);
$t->checkModule('changed legal company source is a visible conflict',
    $a, $app, 'POST', $base . '/preview',
    ['exportJson' => json_encode(array_replace($companyFixture,
        ['company' => array_replace($companyFixture['company'],
            ['legalName' => 'Changed Name'])]), JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => $v['ready'] === false
        && ($v['counts']['conflict'] ?? null) === 1);
$t->checkModule('source-company mismatch rejected before import',
    $a, $app, 'POST', $base . '/preview',
    ['exportJson' => json_encode(array_replace($companyFixture,
        ['company' => array_replace($companyFixture['company'],
            ['sourceId' => 'another-company'])]), JSON_THROW_ON_ERROR)], 422);
$t->checkModule('invalid legal identifier rejected before import',
    $a, $app, 'POST', $base . '/preview',
    ['exportJson' => json_encode(array_replace($companyFixture,
        ['company' => array_replace($companyFixture['company'],
            ['taxId' => 'INVALID'])]), JSON_THROW_ON_ERROR)], 422);
$otherCompanyFixture = array_replace($companyFixture, [
    'source' => ['system' => 'generic', 'companyId' => 'other-' . $tag],
    'company' => array_replace($companyFixture['company'],
        ['sourceId' => 'other-' . $tag]),
]);
$t->checkModule('preview rejects tax ID belonging to a different source',
    $a, $app, 'POST', $base . '/preview',
    ['exportJson' => json_encode($otherCompanyFixture, JSON_THROW_ON_ERROR)],
    200, static fn(array $v): bool => $v['ready'] === false
        && count(array_filter($v['issues'],
            static fn(array $issue): bool => $issue['reason'] === 'company_tax_id_in_use')) === 1);
$t->checkModule('coverage invalid company identity refused', $a, $app,
    'GET', $base . '/coverage?sourceCompanyId=invalid%20id', null, 422);
$bankSource = 'bank-' . $tag;
$bankFixture = [
    'format' => 'librefinance.normalized.v1',
    'source' => ['system' => 'generic', 'companyId' => $bankSource],
    'contacts' => [], 'categories' => [],
    'accounts' => [
        ['sourceId' => 'bank-101', 'code' => 'BANK_' . $tag,
            'name' => 'Synthetic checking', 'kind' => 'bank', 'currency' => 'BRL',
            'openingBalanceMinor' => 12345, 'currentBalanceMinor' => 23456,
            'balanceAsOf' => '2026-11-20', 'bankName' => 'Synthetic Bank',
            'number' => '00001234-56', 'enabled' => true],
        ['sourceId' => 'cash-102', 'code' => 'CASH_' . $tag,
            'name' => 'Synthetic disabled cash', 'kind' => 'cash',
            'currency' => 'BRL', 'openingBalanceMinor' => 0,
            'currentBalanceMinor' => -150, 'balanceAsOf' => '2026-11-20',
            'bankName' => null, 'number' => null, 'enabled' => false],
    ],
];
$bankJson = json_encode($bankFixture, JSON_THROW_ON_ERROR);
$bankPath = $base . '/source-accounts?sourceCompanyId=' . $bankSource;
$bankCoveragePath = $base . '/coverage?sourceCompanyId=' . $bankSource;
$t->checkModule('no bank mappings before bank import', $a, $app, 'GET',
    $bankCoveragePath, null, 200,
    static fn(array $v): bool =>
        $v['kinds']['account']['mapped'] === 0
        && $v['kinds']['account']['snapshotsPresent'] === 0);
$t->checkModule('no source bank snapshots before import', $a, $app, 'GET',
    $bankPath, null, 200,
    static fn(array $v): bool => $v['accounts'] === []
        && $v['nextAfterId'] === null);
$t->checkModule('unrelated user cannot discover source bank balances',
    $b, $app, 'GET', $bankPath, null, 404);
$bankPreview = $t->checkModule('bank and cash import preview never books a balance',
    $a, $app, 'POST', $base . '/preview', ['exportJson' => $bankJson], 200,
    static fn(array $v): bool => $v['ready'] === true
        && $v['counts']['new'] === 2
        && $v['total'] === 2);
$t->check('bank preview leaves destination chart unchanged', $a,
    'GET', $base . '/accounts', null, 200,
    static fn(array $v): bool => count($v['accounts'] ?? []) === 4);
$bankImport = ['exportJson' => $bankJson,
    'previewHash' => $bankPreview['previewHash'], 'confirmed' => true];
$t->checkModule('bank and cash metadata imported without ledger posting',
    $a, $app, 'POST', $base . '/import', $bankImport, 200,
    static fn(array $v): bool => $v['created'] === 2
        && $v['total'] === 2 && $v['skipped'] === 0);
$t->check('bank and disabled cash accounts exist with zero posted balance',
    $a, 'GET', $base . '/accounts', null, 200,
    static function(array $v) use ($tag): bool {
        $accounts = [];
        foreach ($v['accounts'] ?? [] as $row) { $accounts[$row['code']] = $row; }
        $bank = $accounts['BANK_' . strtoupper($tag)] ?? null;
        $cash = $accounts['CASH_' . strtoupper($tag)] ?? null;
        return count($accounts) === 6
            && ($bank['is_bank'] ?? false) === true
            && ($bank['active'] ?? false) === true
            && ($bank['balance_minor'] ?? null) === 0
            && ($cash['is_bank'] ?? false) === true
            && ($cash['active'] ?? true) === false
            && ($cash['balance_minor'] ?? null) === 0;
    });
$t->checkModule('coverage counts bank mapping plus immutable snapshots',
    $a, $app, 'GET', $bankCoveragePath, null, 200,
    static fn(array $v): bool =>
        $v['kinds']['account']['mapped'] === 2
        && $v['kinds']['account']['targetPresent'] === 2
        && $v['kinds']['account']['snapshotsPresent'] === 2
        && $v['kinds']['account']['missingSnapshots'] === 0
        && $v['kinds']['account']['missingSnapshots'] >= 0
        && $v['kinds']['account']['snapshotsPresent'] <= $v['kinds']['account']['mapped']
        && $v['kinds']['account']['balanceReconciled'] === false
        && $v['completeSourceMigration'] === false);
$bankSnapshots = $t->checkModule('read bank snapshots with masked account number',
    $a, $app, 'GET', $bankPath, null, 200,
    static fn(array $v): bool => count($v['accounts'] ?? []) === 2
        && $v['accounts'][0]['numberMasked'] === '****3456'
        && $v['accounts'][0]['openingBalanceMinor'] === 12345
        && $v['accounts'][0]['sourceCurrentBalanceMinor'] === 23456
        && $v['accounts'][0]['ledgerBalanceMinor'] === 0
        && $v['accounts'][0]['unreconciledDifferenceMinor'] === 23456
        && $v['accounts'][0]['balanceAsOf'] === '2026-11-20'
        && $v['accounts'][0]['balanceReconciled'] === false
        && $v['accounts'][1]['active'] === false
        && $v['accounts'][1]['sourceCurrentBalanceMinor'] === -150
        && $v['nextAfterId'] === null);
$t->record('account number is not disclosed by any snapshot JSON property',
    !str_contains(json_encode($bankSnapshots, JSON_THROW_ON_ERROR), '00001234-56'),
    'only masked account suffix returned');
$t->record('bank snapshots expose stored currency scale and stay diagnostic',
    ($bankSnapshots['accounts'][0]['currency'] ?? null) === 'BRL'
    && $bankSnapshots['accounts'][0]['currencyPrecision'] === 2
    && $bankSnapshots['accounts'][0]['sourceCurrency'] === 'BRL'
    && $bankSnapshots['accounts'][0]['currencyScaleVerified'] === true
    && $bankSnapshots['accounts'][0]['openingBalanceMinor'] === 12345
    && $bankSnapshots['accounts'][0]['balanceReconciled'] === false
    && $bankSnapshots['accounts'][1]['currencyPrecision'] === 2
    && is_string($bankSnapshots['note'] ?? null)
    && str_contains($bankSnapshots['note'], 'not qualified'),
    'BRL scale 2 returned beside exact minor amounts');
$t->checkModule('bank cursor does not repeat earlier source account',
    $a, $app, 'GET', $bankPath . '&afterId=99999999', null, 200,
    static fn(array $v): bool => $v['accounts'] === []);
$t->checkModule('replay skips both bank accounts and does not repost money',
    $a, $app, 'POST', $base . '/import', $bankImport, 200,
    static fn(array $v): bool => $v['created'] === 0 && $v['skipped'] === 2);
$changedBank = $bankFixture;
$changedBank['accounts'][0]['currentBalanceMinor'] = 25000;
$t->checkModule('changing source balance requires reviewed new snapshot',
    $a, $app, 'POST', $base . '/preview',
    ['exportJson' => json_encode($changedBank, JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => $v['ready'] === false
        && ($v['counts']['conflict'] ?? null) === 1
        && count(array_filter($v['issues'], static fn(array $issue): bool =>
            $issue['reason'] === 'source_record_changed')) === 1);
$bankWrongCurrency = $bankFixture;
$bankWrongCurrency['source']['companyId'] = 'fx-' . $tag;
$bankWrongCurrency['accounts'][0]['sourceId'] = 'foreign-103';
$bankWrongCurrency['accounts'][0]['code'] = 'FX_' . $tag;
$bankWrongCurrency['accounts'][0]['currency'] = 'USD';
$bankWrongCurrency['accounts'] = [$bankWrongCurrency['accounts'][0]];
$t->checkModule('foreign currency cannot silently turn into BRL bank balance',
    $a, $app, 'POST', $base . '/preview',
    ['exportJson' => json_encode($bankWrongCurrency, JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => $v['ready'] === false
        && $v['counts']['conflict'] === 1
        && $v['issues'][0]['reason'] === 'currency_mismatch');
foreach (['JPY', 'KWD', 'XYZ'] as $unsupportedCurrency) {
    $bankScaleMismatch = $bankWrongCurrency;
    $bankScaleMismatch['accounts'][0]['sourceId'] = 'scale-' . $unsupportedCurrency;
    $bankScaleMismatch['accounts'][0]['code'] = 'SC_' . $unsupportedCurrency . '_' . $tag;
    $bankScaleMismatch['accounts'][0]['currency'] = $unsupportedCurrency;
    $t->checkModule('source ' . $unsupportedCurrency . ' snapshot is withheld, not read as BRL cents',
        $a, $app, 'POST', $base . '/preview',
        ['exportJson' => json_encode($bankScaleMismatch, JSON_THROW_ON_ERROR)], 200,
        static fn(array $v): bool => $v['ready'] === false
            && $v['counts']['conflict'] === 1
            && $v['issues'][0]['reason'] === 'currency_mismatch');
}
$bankCollision = $bankFixture;
$bankCollision['source']['companyId'] = 'collision-' . $tag;
$bankCollision['accounts'] = [$bankCollision['accounts'][1]];
$t->checkModule('disabled bank-code collision is not silently reused',
    $a, $app, 'POST', $base . '/preview',
    ['exportJson' => json_encode($bankCollision, JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => $v['ready'] === false
        && $v['issues'][0]['reason'] === 'account_code_in_use');
$badAmount = $bankFixture;
$badAmount['accounts'][0]['currentBalanceMinor'] = 12.34;
$t->checkModule('fractional minor-unit amount rejected without rounding',
    $a, $app, 'POST', $base . '/preview',
    ['exportJson' => json_encode($badAmount, JSON_THROW_ON_ERROR)], 422);
$badAccountNumber = $bankFixture;
$badAccountNumber['accounts'][0]['number'] = "1234\nHeader: injected";
$t->checkModule('malformed source bank account identifier rejected',
    $a, $app, 'POST', $base . '/preview',
    ['exportJson' => json_encode($badAccountNumber, JSON_THROW_ON_ERROR)], 422);
$t->checkModule('bank snapshot invalid cursor cannot bypass authorization',
    $a, $app, 'GET', $bankPath . '&afterId=-1', null, 422);

// Scale and evidence controls with synthetic typed accounts created in-process,
// the same way reports-cash-flow.php does (workspace creation stays BRL-only).
// Hand calculations (source snapshot vs ledger functional BRL minor):
//   BRL scale 2: source 23456, ledger 20000, difference 3456.
//   JPY scale 0: source 5000, ledger 17250 (5000 JPY at 0.0345), difference null.
//   KWD scale 3: source -12345, ledger -19505 (-12.345 KWD at 15.80), difference null.
// The units differ by design, so no difference is computed across currencies
// (null) and nothing is converted or summed.
\OC_App::loadApp('librefinance');
$scaleDb = \OC::$server->get(\OCP\IDBConnection::class);
$scaleWriter = \OC::$server->get(\OCA\LibreFinance\Service\WriteService::class);
$scaleLedger = \OC::$server->get(\OCA\LibreFinance\Service\LedgerService::class);
\OC::$server->get(\OCP\IUserSession::class)->setUser(\OC::$server->get(\OCP\IUserManager::class)->get($a));
$scaleCompany = 'scale-ctl-' . $tag;
$scaleChart = $t->check('read chart for scale controls', $a, 'GET', $base . '/accounts', null, 200);
$scaleRevenue = 0;
foreach ($scaleChart['accounts'] as $row) {
    if ((string)$row['code'] === '4000') { $scaleRevenue = (int)$row['id']; }
}
$scaleAccount = static function (string $code, string $currency) use ($scaleWriter, $scaleDb, $spaceId): int {
    $scaleWriter->insert('lf_accounts', ['space_id' => $spaceId, 'code' => $code,
        'name' => 'Synthetic ' . $currency . ' bank', 'class' => 'asset',
        'currency' => $currency, 'is_bank' => 1, 'active' => 1]);
    return (int)$scaleDb->lastInsertId('*PREFIX*lf_accounts');
};
$scaleMap = static function (string $sourceId, int $target) use ($scaleDb, $spaceId, $scaleCompany, $a): void {
    $q = $scaleDb->getQueryBuilder();
    $q->insert('lfm_records')->values([
        'space_id' => $q->createNamedParameter($spaceId),
        'source_system' => $q->createNamedParameter('generic'),
        'source_company_id' => $q->createNamedParameter($scaleCompany),
        'record_kind' => $q->createNamedParameter('account'),
        'source_record_id' => $q->createNamedParameter($sourceId),
        'target_id' => $q->createNamedParameter($target),
        'payload_hash' => $q->createNamedParameter(str_repeat('a', 64)),
        'created_by' => $q->createNamedParameter($a),
        'created_at' => $q->createNamedParameter(time()),
    ])->executeStatement();
};
$scaleOrigin = static function (int $target, string $currency, int $opening, int $current) use ($scaleDb, $spaceId): void {
    $q = $scaleDb->getQueryBuilder();
    $q->insert('lfm_liquid_origins')->values([
        'space_id' => $q->createNamedParameter($spaceId),
        'target_account_id' => $q->createNamedParameter($target),
        'kind' => $q->createNamedParameter('bank'),
        'currency' => $q->createNamedParameter($currency),
        'opening_balance_minor' => $q->createNamedParameter($opening),
        'current_balance_minor' => $q->createNamedParameter($current),
        'balance_as_of' => $q->createNamedParameter('2026-11-20'),
        'created_at' => $q->createNamedParameter(time()),
    ])->executeStatement();
};
$scaleQuote = static function (string $source, string $rate) use ($scaleWriter, $scaleDb, $spaceId, $a, $tag): int {
    $ref = 'synthetic-import-' . $source . '-' . $tag;
    $quote = new \OCA\LibreFinance\Domain\Currency\RateQuote($spaceId, $source, 'BRL', $rate, '2026-01-10', 'manual', $ref);
    $scaleWriter->insert('lf_fx_rates', [
        'space_id' => $spaceId, 'metadata_version' => 1, 'source_currency' => $source,
        'target_currency' => 'BRL', 'source_precision' => $quote->sourcePrecision,
        'target_precision' => $quote->targetPrecision, 'rate' => $quote->rate,
        'effective_on' => $quote->effectiveOn, 'source_type' => 'manual', 'source_ref' => $ref,
        'fingerprint' => $quote->fingerprint(), 'created_by' => $a, 'created_at' => time(),
    ]);
    return (int)$scaleDb->lastInsertId('*PREFIX*lf_fx_rates');
};
$scaleBrl = $scaleAccount('SBRL-' . strtoupper($tag), 'BRL');
$scaleJpy = $scaleAccount('SJPY-' . strtoupper($tag), 'JPY');
$scaleKwd = $scaleAccount('SKWD-' . strtoupper($tag), 'KWD');
$scaleMismatch = $scaleAccount('SMIS-' . strtoupper($tag), 'BRL');
$scaleUnknown = $scaleAccount('SXYZ-' . strtoupper($tag), 'XYZ');
$scaleNoSnapshot = $scaleAccount('SNOS-' . strtoupper($tag), 'BRL');
foreach ([
    ['s-brl', $scaleBrl, 'BRL', 12345, 23456], ['s-jpy', $scaleJpy, 'JPY', 100, 5000],
    ['s-kwd', $scaleKwd, 'KWD', 0, -12345], ['s-mismatch', $scaleMismatch, 'USD', 0, 777],
    ['s-unknown', $scaleUnknown, 'XYZ', 0, 42],
] as [$sourceId, $target, $currency, $opening, $current]) {
    $scaleMap($sourceId, $target);
    $scaleOrigin($target, $currency, $opening, $current);
}
$scaleMap('s-missing-target', 987654321);
$scaleMap('s-missing-snapshot', $scaleNoSnapshot);
$scaleJpyRate = $scaleQuote('JPY', '0.0345');
$scaleKwdRate = $scaleQuote('KWD', '15.80');
$scaleLedger->postJournal($spaceId, '2026-11-20', 'Synthetic BRL snapshot control', 'snap:' . $tag . ':brl', [
    ['accountId' => $scaleBrl, 'functionalMinor' => 20000, 'kind' => 'conversion'],
    ['accountId' => $scaleRevenue, 'functionalMinor' => -20000, 'kind' => 'conversion'],
]);
$scaleLedger->postJournal($spaceId, '2026-11-20', 'Synthetic JPY snapshot control', 'snap:' . $tag . ':jpy', [
    ['accountId' => $scaleJpy, 'functionalMinor' => 17250, 'kind' => 'conversion',
        'originalCurrency' => 'JPY', 'originalScale' => 0, 'originalMinor' => 5000, 'rateId' => $scaleJpyRate],
    ['accountId' => $scaleRevenue, 'functionalMinor' => -17250, 'kind' => 'conversion'],
]);
$scaleLedger->postJournal($spaceId, '2026-11-20', 'Synthetic KWD snapshot control', 'snap:' . $tag . ':kwd', [
    ['accountId' => $scaleKwd, 'functionalMinor' => -19505, 'kind' => 'conversion',
        'originalCurrency' => 'KWD', 'originalScale' => 3, 'originalMinor' => -12345, 'rateId' => $scaleKwdRate],
    ['accountId' => $scaleRevenue, 'functionalMinor' => 19505, 'kind' => 'conversion'],
]);
$scaleSnapshots = $t->checkModule('typed source snapshots are readable over HTTP', $a, $app, 'GET',
    $base . '/source-accounts?sourceCompanyId=' . $scaleCompany, null, 200,
    static fn(array $v): bool => count($v['accounts'] ?? []) === 7 && $v['balanceReconciled'] === false);
$scaleBySource = [];
foreach ($scaleSnapshots['accounts'] as $row) { $scaleBySource[$row['sourceId']] = $row; }
$t->record('BRL scale 2 snapshot, ledger and difference agree with hand calculation',
    ($scaleBySource['s-brl']['currencyPrecision'] ?? null) === 2
    && $scaleBySource['s-brl']['currencyScaleVerified'] === true
    && $scaleBySource['s-brl']['openingBalanceMinor'] === 12345
    && $scaleBySource['s-brl']['sourceCurrentBalanceMinor'] === 23456
    && $scaleBySource['s-brl']['ledgerBalanceMinor'] === 20000
    && $scaleBySource['s-brl']['unreconciledDifferenceMinor'] === 3456
    && $scaleBySource['s-brl']['balanceReconciled'] === false,
    '23456 - 20000 = 3456 minor at scale 2');
$t->record('JPY scale 0 snapshot, ledger and difference agree with hand calculation',
    ($scaleBySource['s-jpy']['currency'] ?? null) === 'JPY'
    && $scaleBySource['s-jpy']['currencyPrecision'] === 0
    && $scaleBySource['s-jpy']['sourceCurrency'] === 'JPY'
    && $scaleBySource['s-jpy']['currencyScaleVerified'] === true
    && $scaleBySource['s-jpy']['sourceCurrentBalanceMinor'] === 5000
    && $scaleBySource['s-jpy']['ledgerBalanceMinor'] === 17250
    && $scaleBySource['s-jpy']['unreconciledDifferenceMinor'] === null
    && $scaleBySource['s-jpy']['balanceReconciled'] === false,
    '5000 JPY source vs 17250 BRL-minor ledger are unlike units: difference is null, never subtracted');
$t->record('KWD scale 3 snapshot, ledger and difference agree with hand calculation',
    ($scaleBySource['s-kwd']['currency'] ?? null) === 'KWD'
    && $scaleBySource['s-kwd']['currencyPrecision'] === 3
    && $scaleBySource['s-kwd']['currencyScaleVerified'] === true
    && $scaleBySource['s-kwd']['sourceCurrentBalanceMinor'] === -12345
    && $scaleBySource['s-kwd']['ledgerBalanceMinor'] === -19505
    && $scaleBySource['s-kwd']['unreconciledDifferenceMinor'] === null
    && $scaleBySource['s-kwd']['balanceReconciled'] === false,
    '-12345 KWD (scale 3) vs -19505 BRL-minor ledger are unlike units: difference is null');
$t->record('account and source currency mismatch is not scale verified',
    ($scaleBySource['s-mismatch']['currency'] ?? null) === 'BRL'
    && $scaleBySource['s-mismatch']['sourceCurrency'] === 'USD'
    && $scaleBySource['s-mismatch']['currencyPrecision'] === 2
    && $scaleBySource['s-mismatch']['currencyScaleVerified'] === false
    && $scaleBySource['s-mismatch']['ledgerBalanceMinor'] === 0
    && $scaleBySource['s-mismatch']['unreconciledDifferenceMinor'] === null
    && $scaleBySource['s-mismatch']['balanceReconciled'] === false,
    'BRL account vs USD snapshot: verified=false; zero ledger balance is 0, not null');
$t->record('unregistered currency has null precision and is not verified',
    ($scaleBySource['s-unknown']['currency'] ?? null) === 'XYZ'
    && $scaleBySource['s-unknown']['currencyPrecision'] === null
    && $scaleBySource['s-unknown']['sourceCurrency'] === 'XYZ'
    && $scaleBySource['s-unknown']['currencyScaleVerified'] === false
    && $scaleBySource['s-unknown']['balanceReconciled'] === false,
    'unknown scale is null, not zero');
foreach (['s-missing-target', 's-missing-snapshot'] as $missingSource) {
    $row = $scaleBySource[$missingSource] ?? [];
    $t->record('missing evidence ' . $missingSource . ' is null and distinct from zero',
        ($row['integrity'] ?? null) === 'missing_target_or_snapshot'
        && array_key_exists('currencyPrecision', $row) && $row['currencyPrecision'] === null
        && $row['currencyScaleVerified'] === false
        && $row['openingBalanceMinor'] === null && $row['sourceCurrentBalanceMinor'] === null
        && $row['ledgerBalanceMinor'] === null && $row['unreconciledDifferenceMinor'] === null
        && $row['balanceAsOf'] === null && $row['balanceReconciled'] === false,
        'null balances, null scale, scale unverified');
}
$t->record('scale snapshot note states non-BRL activation is not qualified',
    is_string($scaleSnapshots['note'] ?? null)
    && str_contains($scaleSnapshots['note'], 'null means unknown, not zero')
    && str_contains($scaleSnapshots['note'], 'non-BRL workspace activation')
    && str_contains($scaleSnapshots['note'], 'not qualified'),
    'diagnostic note withholds qualification');

// Same-currency differences in retargeted synthetic books (space functional
// currency JPY scale 0 and KWD scale 3). The ledger balance is in the space
// currency, so a snapshot in that same verified currency is comparable.
//   JPY: source 5000, ledger 4200, difference 800.
//   KWD: source -12345, ledger -10000, difference -2345.
foreach ([
    ['JPY', 0, 5000, 4200, 800, 'USD'],
    ['KWD', 3, -12345, -10000, -2345, 'USD'],
] as [$unit, $unitScale, $unitSource, $unitLedger, $unitDiff, $otherUnit]) {
    $unitSpace = $t->check('create synthetic ' . $unit . ' source-control book', $a, 'POST', '/spaces',
        ['name' => 'Synthetic ' . $unit . ' source control ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
    $unitId = (int)$unitSpace['id'];
    $unitBase = '/spaces/' . $unitId;
    foreach (['lf_accounts' => 'space_id', 'lf_spaces' => 'id'] as $unitTable => $unitColumn) {
        $uq = $scaleDb->getQueryBuilder();
        $uq->update($unitTable)->set('currency', $uq->createNamedParameter($unit))
            ->where($uq->expr()->eq($unitColumn, $uq->createNamedParameter($unitId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->executeStatement();
    }
    $unitRevenue = 0;
    foreach ($t->check('read ' . $unit . ' source-control chart', $a, 'GET', $unitBase . '/accounts', null, 200)['accounts'] as $row) {
        if ((string)$row['code'] === '4000') { $unitRevenue = (int)$row['id']; }
    }
    $unitCompany = 'unit-ctl-' . strtolower($unit) . '-' . $tag;
    $unitAccount = static function (string $code) use ($scaleWriter, $scaleDb, $unitId, $unit): int {
        $scaleWriter->insert('lf_accounts', ['space_id' => $unitId, 'code' => $code,
            'name' => 'Synthetic ' . $unit . ' bank', 'class' => 'asset',
            'currency' => $unit, 'is_bank' => 1, 'active' => 1]);
        return (int)$scaleDb->lastInsertId('*PREFIX*lf_accounts');
    };
    $unitMap = static function (string $sourceId, int $target) use ($scaleDb, $unitId, $unitCompany, $a): void {
        $q = $scaleDb->getQueryBuilder();
        $q->insert('lfm_records')->values([
            'space_id' => $q->createNamedParameter($unitId),
            'source_system' => $q->createNamedParameter('generic'),
            'source_company_id' => $q->createNamedParameter($unitCompany),
            'record_kind' => $q->createNamedParameter('account'),
            'source_record_id' => $q->createNamedParameter($sourceId),
            'target_id' => $q->createNamedParameter($target),
            'payload_hash' => $q->createNamedParameter(str_repeat('b', 64)),
            'created_by' => $q->createNamedParameter($a),
            'created_at' => $q->createNamedParameter(time()),
        ])->executeStatement();
    };
    $unitOrigin = static function (int $target, string $currency, int $current) use ($scaleDb, $unitId): void {
        $q = $scaleDb->getQueryBuilder();
        $q->insert('lfm_liquid_origins')->values([
            'space_id' => $q->createNamedParameter($unitId),
            'target_account_id' => $q->createNamedParameter($target),
            'kind' => $q->createNamedParameter('bank'),
            'currency' => $q->createNamedParameter($currency),
            'opening_balance_minor' => $q->createNamedParameter(0),
            'current_balance_minor' => $q->createNamedParameter($current),
            'balance_as_of' => $q->createNamedParameter('2026-11-20'),
            'created_at' => $q->createNamedParameter(time()),
        ])->executeStatement();
    };
    $unitMain = $unitAccount('U1-' . $unit . '-' . strtoupper($tag));
    $unitForeign = $unitAccount('U2-' . $unit . '-' . strtoupper($tag));
    $unitEmpty = $unitAccount('U3-' . $unit . '-' . strtoupper($tag));
    $unitBare = $unitAccount('U4-' . $unit . '-' . strtoupper($tag));
    $unitMap('u-main', $unitMain); $unitOrigin($unitMain, $unit, $unitSource);
    $unitMap('u-foreign', $unitForeign); $unitOrigin($unitForeign, $otherUnit, 777);
    $unitMap('u-empty', $unitEmpty); $unitOrigin($unitEmpty, $unit, 0);
    $unitMap('u-nosnap', $unitBare);
    $scaleLedger->postJournal($unitId, '2026-11-20', 'Synthetic ' . $unit . ' source control', 'unitctl:' . $tag . ':' . $unit, [
        ['accountId' => $unitMain, 'functionalMinor' => $unitLedger, 'kind' => 'conversion'],
        ['accountId' => $unitRevenue, 'functionalMinor' => -$unitLedger, 'kind' => 'conversion'],
    ]);
    $unitView = $t->checkModule($unit . ' source snapshots are readable over HTTP', $a, $app, 'GET',
        $unitBase . '/source-accounts?sourceCompanyId=' . $unitCompany, null, 200,
        static fn(array $v): bool => count($v['accounts'] ?? []) === 4);
    $unitRows = [];
    foreach ($unitView['accounts'] as $row) { $unitRows[$row['sourceId']] = $row; }
    $t->record($unit . ' scale ' . $unitScale . ' same-currency difference matches hand calculation',
        $unitRows['u-main']['currency'] === $unit
        && $unitRows['u-main']['currencyPrecision'] === $unitScale
        && $unitRows['u-main']['currencyScaleVerified'] === true
        && $unitRows['u-main']['sourceCurrentBalanceMinor'] === $unitSource
        && $unitRows['u-main']['ledgerBalanceMinor'] === $unitLedger
        && $unitRows['u-main']['unreconciledDifferenceMinor'] === $unitDiff
        && $unitRows['u-main']['balanceReconciled'] === false,
        $unitSource . ' - ' . $unitLedger . ' = ' . $unitDiff);
    $t->record($unit . ' book: unlike-currency snapshot difference is null',
        $unitRows['u-foreign']['sourceCurrency'] === $otherUnit
        && $unitRows['u-foreign']['currencyScaleVerified'] === false
        && $unitRows['u-foreign']['unreconciledDifferenceMinor'] === null,
        $otherUnit . ' snapshot on a ' . $unit . ' account is never subtracted');
    $t->record($unit . ' book: zero ledger balance gives 0 difference, not null',
        $unitRows['u-empty']['ledgerBalanceMinor'] === 0
        && $unitRows['u-empty']['unreconciledDifferenceMinor'] === 0,
        'matching zero snapshot and zero ledger');
    $t->record($unit . ' book: missing snapshot gives null difference',
        $unitRows['u-nosnap']['integrity'] === 'missing_target_or_snapshot'
        && $unitRows['u-nosnap']['ledgerBalanceMinor'] === null
        && $unitRows['u-nosnap']['unreconciledDifferenceMinor'] === null,
        'missing evidence is null, not zero');
}

$pageFixture = [
    'format' => 'librefinance.normalized.v1',
    'source' => ['system' => 'generic', 'companyId' => 'pages-' . $tag],
    'contacts' => [], 'categories' => [], 'accounts' => [],
];
for ($i = 1; $i <= 52; ++$i) {
    $pageFixture['accounts'][] = [
        'sourceId' => 'account-' . $i,
        'code' => 'P' . str_pad((string)$i, 3, '0', STR_PAD_LEFT) . '_' . $tag,
        'name' => 'Synthetic paginated bank ' . $i,
        'kind' => 'bank', 'currency' => 'BRL',
        'openingBalanceMinor' => 0, 'currentBalanceMinor' => 0,
        'balanceAsOf' => '2026-11-20', 'bankName' => null,
        'number' => null, 'enabled' => true,
    ];
}
$pageJson = json_encode($pageFixture, JSON_THROW_ON_ERROR);
$pagePreview = $t->checkModule('52 bank source accounts preview without a silent 50-record cap',
    $a, $app, 'POST', $base . '/preview', ['exportJson' => $pageJson], 200,
    static fn(array $v): bool => $v['ready'] === true && $v['counts']['new'] === 52);
$t->checkModule('52 bank source accounts imported atomically',
    $a, $app, 'POST', $base . '/import', [
        'exportJson' => $pageJson,
        'previewHash' => $pagePreview['previewHash'], 'confirmed' => true,
    ], 200, static fn(array $v): bool => $v['created'] === 52);
$pagesUrl = $base . '/source-accounts?sourceCompanyId=pages-' . $tag
    . '&sourceSystem=generic';
$firstBankPage = $t->checkModule('bank snapshot first page exactly 50 with cursor',
    $a, $app, 'GET', $pagesUrl, null, 200,
    static fn(array $v): bool => count($v['accounts'] ?? []) === 50
        && is_int($v['nextAfterId']) && $v['nextAfterId'] > 0);
$t->checkModule('bank snapshot second page returns last two without duplication',
    $a, $app, 'GET', $pagesUrl . '&afterId=' . $firstBankPage['nextAfterId'],
    null, 200, static fn(array $v): bool =>
        count($v['accounts'] ?? []) === 2
        && $v['accounts'][0]['sourceId'] === 'account-51'
        && $v['accounts'][1]['sourceId'] === 'account-52'
        && $v['nextAfterId'] === null);
$t->checkModule('coverage counts all 52, not just first page',
    $a, $app, 'GET',
    $base . '/coverage?sourceCompanyId=pages-' . $tag . '&sourceSystem=generic',
    null, 200, static fn(array $v): bool =>
        $v['kinds']['account']['mapped'] === 52
        && $v['kinds']['account']['snapshotsPresent'] === 52
        && $v['completeSourceMigration'] === false);
$tooManyBanks = $pageFixture;
while (count($tooManyBanks['accounts']) <= 100) {
    $i = count($tooManyBanks['accounts']) + 1;
    $more = $pageFixture['accounts'][0];
    $more['sourceId'] = 'account-' . $i;
    $more['code'] = 'P' . str_pad((string)$i, 3, '0', STR_PAD_LEFT) . '_' . $tag;
    $tooManyBanks['accounts'][] = $more;
}
$t->checkModule('101 bank records rejected instead of silently truncated',
    $a, $app, 'POST', $base . '/preview',
    ['exportJson' => json_encode($tooManyBanks, JSON_THROW_ON_ERROR)], 422);

$t->check('grant B viewer to migration space', $a, 'POST',
    $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer cannot preview imports', $b, $app, 'POST',
    $base . '/preview', $request, 403);
$t->checkModule('viewer cannot submit imports', $b, $app, 'POST',
    $base . '/import',
    $request + ['previewHash' => $preview['previewHash'], 'confirmed' => true], 403);
$t->check('revoke viewer', $a, 'DELETE', $base . '/members/' . $b, null, 200);
$t->check('disable import module', $a, 'PUT', $base . '/modules/librefinance_import',
    ['enabled' => false], 200);
$t->checkModule('disabled import module denies requests', $a, $app, 'POST',
    $base . '/preview', $request, 403);
$t->check('reactivate import module', $a, 'PUT', $base . '/modules/librefinance_import',
    ['enabled' => true], 200);

// Registered migration sources (read-only contract v1). The ordinary core CI
// runs without Akaunting; the combined integration lab explicitly opts in
// after enabling the independent app. Never infer the expected mode from the response.
$akauntingProviderEnabled = in_array('--akaunting-provider-enabled', $argv ?? [], true);
$sourceBundle = json_encode([
    'profile' => 'akaunting-3.3.2-public-rest-json', 'sourceVersion' => '3.3.2',
    'cutoff' => '2026-12-02T23:23:01Z', 'snapshotId' => 'synthetic-snapshot-' . $tag,
    'instances' => ['synthetic-alpha:1' => ['collections' => ['accounts' => ['pages' => [
        ['cursor' => null, 'next' => null, 'total' => 1, 'data' => [['id' => 1, 'company_id' => 1]]]]]]]],
], JSON_THROW_ON_ERROR);
$sourcePreviewBody = ['format' => 'akaunting-3.3.2-public-rest-json', 'bundleJson' => $sourceBundle,
    'pageSize' => 2, 'maxPages' => 2];
$t->checkModule('manager lists source providers without a core vendor fallback',
    $a, $app, 'GET', $base . '/import-sources', null, 200,
    static fn(array $v): bool => $v['contractVersion'] === 1
        && $v['supportedContractVersions'] === [1]
        && count(array_filter($v['providers'], static fn(array $p): bool =>
            $p['id'] === 'akaunting')) === ($akauntingProviderEnabled ? 1 : 0)
        && count(array_filter($v['providers'], static fn(array $p): bool =>
            $p['id'] === 'akaunting' && $p['legacy'] === false && $p['status'] === 'available'
            && $p['selectable'] === true && $p['appId'] === 'librefinance_akaunting')) === ($akauntingProviderEnabled ? 1 : 0));
if ($akauntingProviderEnabled) {
    $t->checkModule('bounded read-only preview through an available provider',
        $a, $app, 'POST', $base . '/import-sources/akaunting/preview', $sourcePreviewBody, 200,
        static fn(array $v): bool => $v['readOnly'] === true && $v['providerId'] === 'akaunting'
            && $v['sourceSystem'] === 'akaunting' && $v['sourceAttested'] === false
            && $v['limits']['pageSize'] === 2 && $v['limits']['maxPages'] === 2
            && $v['limits']['timeoutSeconds'] === 10
            && count($v['inventory']) === 1
            && $v['inventory'][0]['resources']['accounts']['status'] === 'complete'
            && $v['inventory'][0]['resources']['accounts']['count'] === 1);
} else {
    $t->checkModule('absent Akaunting provider has no core fallback',
        $a, $app, 'POST', $base . '/import-sources/akaunting/preview', $sourcePreviewBody, 404);
}
$t->checkModule('unknown provider cannot be previewed', $a, $app, 'POST',
    $base . '/import-sources/missing-provider/preview', $sourcePreviewBody, 404);
$t->checkModule('invalid provider ID is rejected', $a, $app, 'POST',
    $base . '/import-sources/BAD/preview', $sourcePreviewBody, 422);
if ($akauntingProviderEnabled) {
    $t->checkModule('unsupported format is rejected', $a, $app, 'POST',
        $base . '/import-sources/akaunting/preview', ['format' => 'other-format'] + $sourcePreviewBody, 422);
}
$t->checkModule('page size above the bound is rejected', $a, $app, 'POST',
    $base . '/import-sources/akaunting/preview', ['pageSize' => 101] + $sourcePreviewBody, 422);
$t->checkModule('page count above the bound is rejected', $a, $app, 'POST',
    $base . '/import-sources/akaunting/preview', ['maxPages' => 21] + $sourcePreviewBody, 422);
if ($akauntingProviderEnabled) {
    $t->checkModule('malformed bundle is rejected without echoing it', $a, $app, 'POST',
        $base . '/import-sources/akaunting/preview', ['bundleJson' => '{"not":"a bundle"}'] + $sourcePreviewBody, 422);
}
$t->check('grant B viewer for source discovery', $a, 'POST',
    $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('unauthorized viewer cannot list providers', $b, $app, 'GET',
    $base . '/import-sources', null, 403);
$t->checkModule('unauthorized viewer cannot start a provider preview', $b, $app, 'POST',
    $base . '/import-sources/akaunting/preview', $sourcePreviewBody, 403);
$t->check('revoke source discovery viewer', $a, 'DELETE', $base . '/members/' . $b, null, 200);
$t->check('disable import module for source discovery', $a, 'PUT',
    $base . '/modules/librefinance_import', ['enabled' => false], 200);
$t->checkModule('disabled import module denies provider listing', $a, $app, 'GET',
    $base . '/import-sources', null, 403);
$t->checkModule('disabled import module denies provider preview', $a, $app, 'POST',
    $base . '/import-sources/akaunting/preview', $sourcePreviewBody, 403);
$t->check('reactivate import module after source discovery', $a, 'PUT',
    $base . '/modules/librefinance_import', ['enabled' => true], 200);

// Real RegisterImportSourcesEvent (OCP Event) semantics, not loadable in the unit suite:
// registrations past the cap are never silently dropped, the overflow is recorded so the
// registry fails closed (a dropped 51st registration could repeat an earlier ID).
$syntheticProvider = static fn(string $id): \OCA\LibreFinance\PublicAPI\ImportSourceInterface =>
    new class($id) implements \OCA\LibreFinance\PublicAPI\ImportSourceInterface {
        public function __construct(private string $id) {}
        public function sourceId(): string { return $this->id; }
        public function contractVersion(): int { return 1; }
        public function appId(): string { return 'librefinance_synthetic'; }
        public function formats(): array { return ['synthetic-v1']; }
        public function capabilities(): array { return ['librefinance_import']; }
        public function createSource(string $format, string $bundleJson): \OCA\LibreFinance\Import\Source\DiscoverySource {
            throw new \LogicException('not used');
        }
    };
$importEvent = new \OCA\LibreFinance\PublicAPI\RegisterImportSourcesEvent();
for ($i = 0; $i < \OCA\LibreFinance\PublicAPI\RegisterImportSourcesEvent::MAX_SOURCES; $i++) {
    $importEvent->register($syntheticProvider('source-' . $i));
}
$withinCap = !$importEvent->overflowed()
    && count($importEvent->sources()) === \OCA\LibreFinance\PublicAPI\RegisterImportSourcesEvent::MAX_SOURCES;
$importEvent->register($syntheticProvider('source-0'));
$t->record('import source event records overflow and keeps the cap',
    $withinCap && $importEvent->overflowed()
        && count($importEvent->sources()) === \OCA\LibreFinance\PublicAPI\RegisterImportSourcesEvent::MAX_SOURCES,
    (string)count($importEvent->sources()));

$parallelFixture = [
    'format' => 'librefinance.normalized.v1',
    'source' => ['system' => 'generic', 'companyId' => 'race-' . $tag],
    'contacts' => [['sourceId' => 'contact-1', 'name' => 'Parallel customer',
        'kind' => 'both', 'email' => null, 'taxId' => null]],
    'categories' => [],
];
$parallelJson = json_encode($parallelFixture, JSON_THROW_ON_ERROR);
$parallelPreview = $t->checkModule('parallel test receives preview', $a, $app,
    'POST', $base . '/preview', ['exportJson' => $parallelJson], 200);
$parallelBody = [
    'exportJson' => $parallelJson, 'previewHash' => $parallelPreview['previewHash'],
    'confirmed' => true,
];
[$first, $second] = $t->parallel(
    ['user' => $a, 'method' => 'POST', 'path' => $base . '/import',
        'data' => $parallelBody, 'module' => $app],
    ['user' => $a, 'method' => 'POST', 'path' => $base . '/import',
        'data' => $parallelBody, 'module' => $app],
);
$codes = [$first['code'], $second['code']];
sort($codes);
$t->record('concurrent replay never fails open or creates duplicate source map',
    in_array($codes, [[200, 200], [200, 409]], true),
    'codes ' . implode(',', $codes));
$t->check('concurrent import created one additional contact, not two',
    $a, 'GET', $base . '/contacts', null, 200,
    static fn(array $v): bool => count($v['contacts'] ?? []) === 3);

// Historical statement migration is an explicit, separate, source-scoped
// action. The already-imported bank-101 identity is used as an FK.
$movementSource = 'bank-' . $tag;
$movementUrl = $base . '/movement-preview';
$movementApply = $base . '/movement-import';
$movementCoverage = $base . '/movement-coverage?sourceCompanyId=' . $movementSource;
$movementFixture = [
    'format' => 'librefinance.transactions.v1',
    'source' => ['system' => 'generic', 'companyId' => $movementSource],
    'transactions' => [
        [
            'sourceId' => 'movement-301', 'accountSourceId' => 'bank-101',
            'type' => 'income', 'bookingDate' => '2026-11-19',
            'amountMinor' => 1800, 'currency' => 'BRL',
            'description' => 'Synthetic historical receipt',
        ],
        [
            'sourceId' => 'movement-302', 'accountSourceId' => 'bank-101',
            'type' => 'expense', 'bookingDate' => '2026-11-20',
            'amountMinor' => 400, 'currency' => 'BRL',
            'description' => 'Synthetic historical payment',
        ],
    ],
];
$movementJson = json_encode($movementFixture, JSON_THROW_ON_ERROR);
$bankAccountsAfter = $t->check('source bank chart remains available for migration',
    $a, 'GET', $base . '/accounts', null, 200);
$bankTargetId = 0;
foreach ($bankAccountsAfter['accounts'] as $acct) {
    if ($acct['code'] === 'BANK_' . strtoupper($tag)) {
        $bankTargetId = (int)$acct['id'];
    }
}
$t->record('mapped synthetic bank account ID is available',
    $bankTargetId > 0, 'mapped bank ID');
$statements = $base . '/transactions?bankAccountId=' . $bankTargetId;
$t->checkModule('movement coverage starts at zero', $a, $app, 'GET',
    $movementCoverage, null, 200,
    static fn(array $v): bool => $v['mapped'] === 0
        && $v['sourceInventoryVerified'] === false);
$t->checkModule('unauthorized user cannot preview historical movements',
    $b, $app, 'POST', $movementUrl, ['exportJson' => $movementJson], 404);
$movementPreview = $t->checkModule('preview maps both source movements without postings',
    $a, $app, 'POST', $movementUrl, ['exportJson' => $movementJson], 200,
    static fn(array $v): bool => $v['ready'] === true
        && $v['counts']['new'] === 2
        && $v['ledgerEntriesPosted'] === 0
        && $v['transfersImported'] === 0
        && $v['total'] === 2);
$t->checkModule('cannot apply historical movements without user confirmation',
    $a, $app, 'POST', $movementApply, [
        'exportJson' => $movementJson,
        'previewHash' => $movementPreview['previewHash'],
        'confirmed' => false,
    ], 422);
$t->checkModule('changed preview hash blocks historical movement import',
    $a, $app, 'POST', $movementApply, [
        'exportJson' => $movementJson,
        'previewHash' => str_repeat('0', 64),
        'confirmed' => true,
    ], 409);
$movementImport = ['exportJson' => $movementJson,
    'previewHash' => $movementPreview['previewHash'], 'confirmed' => true];
$t->checkModule('atomically import two pending native banking statements',
    $a, $app, 'POST', $movementApply, $movementImport, 200,
    static fn(array $v): bool => $v['created'] === 2
        && $v['skipped'] === 0 && $v['ledgerEntriesPosted'] === 0
        && $v['bankEntriesPending'] === true);
$importedLines = $t->checkModule('native bank module sees both signed imported movements',
    $a, 'librefinance_banking', 'GET', $statements, null, 200,
    static function(array $v): bool {
        $lines = $v['transactions'] ?? [];
        if (count($lines) !== 2) { return false; }
        $amounts = array_column($lines, 'amount_minor');
        sort($amounts);
        return $amounts === [-400, 1800]
            && count(array_filter($lines, static fn(array $line): bool =>
                $line['status'] === 'pending'
                    && $line['matched_journal_id'] === null)) === 2;
    });
$t->check('imported pending movement leaves authoritative bank ledger zero',
    $a, 'GET', $base . '/accounts', null, 200,
    static function(array $v) use ($bankTargetId): bool {
        foreach ($v['accounts'] as $account) {
            if ((int)$account['id'] === $bankTargetId) {
                return $account['balance_minor'] === 0;
            }
        }
        return false;
    });
$t->checkModule('movement coverage links both to real banking entries',
    $a, $app, 'GET', $movementCoverage, null, 200,
    static fn(array $v): bool => $v['mapped'] === 2
        && $v['targetPresent'] === 2 && $v['missingTarget'] === 0
        && $v['pending'] === 2 && $v['matched'] === 0
        && $v['completeSourceMigration'] === false
        && $v['balanceReconciled'] === false);
$reconciliationPath = $base . '/movement-reconciliation?sourceCompanyId=' . $movementSource;
$t->checkModule('reconstructed source balance exposes unexplained cents not a false reconciliation',
    $a, $app, 'GET', $reconciliationPath, null, 200,
    static function(array $v): bool {
        $accounts = $v['accounts'] ?? [];
        if (count($accounts) !== 2) { return false; }
        $bank = current(array_filter($accounts, static fn(array $r): bool =>
            $r['accountSourceId'] === 'bank-101'));
        return is_array($bank)
            && $bank['sourceOpeningBalanceMinor'] === 12345
            && $bank['importedMovementNetMinor'] === 1400
            && $bank['reconstructedFromImportedMinor'] === 13745
            && $bank['sourceCurrentBalanceMinor'] === 23456
            && $bank['unexplainedDifferenceMinor'] === 9711
            && $bank['importedMovementCount'] === 2
            && $bank['pendingMovementCount'] === 2
            && $bank['historyComplete'] === false
            && $bank['balanceReconciled'] === false
            && $v['nextAfterId'] === null
            && $v['sourceInventoryVerified'] === false;
    });
$t->checkModule('cross-space user cannot see migration balance diagnostics',
    $b, $app, 'GET', $reconciliationPath, null, 404);
$t->checkModule('negative diagnostic cursor is denied',
    $a, $app, 'GET', $reconciliationPath . '&afterId=-1', null, 422);
$t->checkModule('first 50 origin accounts returned without limiting full inventory',
    $a, $app, 'GET',
    $base . '/movement-reconciliation?sourceCompanyId=pages-' . $tag
        . '&sourceSystem=generic', null, 200,
    static fn(array $v): bool => count($v['accounts'] ?? []) === 50
        && is_int($v['nextAfterId'])
        && $v['accounts'][0]['unexplainedDifferenceMinor'] === 0
        && $v['accounts'][0]['historyComplete'] === false);
$t->checkModule('second page exposes two remaining origin accounts',
    $a, $app, 'GET',
    $base . '/movement-reconciliation?sourceCompanyId=pages-' . $tag
        . '&sourceSystem=generic&afterId='
        . $t->checkModule('read bank diagnostic cursor', $a, $app, 'GET',
            $base . '/movement-reconciliation?sourceCompanyId=pages-' . $tag
            . '&sourceSystem=generic', null, 200)['nextAfterId'],
    null, 200, static fn(array $v): bool => count($v['accounts'] ?? []) === 2
        && $v['nextAfterId'] === null);
$t->checkModule('identical movement replay never duplicates bank entries',
    $a, $app, 'POST', $movementApply, $movementImport, 200,
    static fn(array $v): bool => $v['created'] === 0
        && $v['skipped'] === 2);
$changedMovement = $movementFixture;
$changedMovement['transactions'][1]['amountMinor'] = 500;
$t->checkModule('source movement amount change reports an immutable conflict',
    $a, $app, 'POST', $movementUrl,
    ['exportJson' => json_encode($changedMovement, JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => $v['ready'] === false
        && $v['counts']['conflict'] === 1
        && $v['issues'][0]['reason'] === 'source_record_changed');
$missingBank = $movementFixture;
$missingBank['transactions'][0]['accountSourceId'] = 'unknown-account';
$t->checkModule('unknown source bank cannot be imported across companies',
    $a, $app, 'POST', $movementUrl,
    ['exportJson' => json_encode($missingBank, JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => $v['ready'] === false
        && $v['issues'][0]['reason'] === 'source_bank_account_not_imported');
$disabledBank = $movementFixture;
$disabledBank['transactions'][0]['accountSourceId'] = 'cash-102';
$t->checkModule('disabled source cash account blocks movement import',
    $a, $app, 'POST', $movementUrl,
    ['exportJson' => json_encode($disabledBank, JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => $v['ready'] === false
        && $v['issues'][0]['reason'] === 'source_bank_account_inactive');
$fx = $movementFixture;
$fx['transactions'][0]['currency'] = 'USD';
$t->checkModule('foreign-currency movement is not converted silently',
    $a, $app, 'POST', $movementUrl,
    ['exportJson' => json_encode($fx, JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => $v['ready'] === false
        && $v['issues'][0]['reason'] === 'currency_mismatch');
$badTransfer = $movementFixture;
$badTransfer['transactions'][0]['type'] = 'transfer';
$t->checkModule('transfer cannot be disguised as income or expense',
    $a, $app, 'POST', $movementUrl,
    ['exportJson' => json_encode($badTransfer, JSON_THROW_ON_ERROR)], 422);
$badFraction = $movementFixture;
$badFraction['transactions'][0]['amountMinor'] = 1.5;
$t->checkModule('fractional minor units rejected without rounding',
    $a, $app, 'POST', $movementUrl,
    ['exportJson' => json_encode($badFraction, JSON_THROW_ON_ERROR)], 422);
$badDate = $movementFixture;
$badDate['transactions'][0]['bookingDate'] = '2026-02-30';
$t->checkModule('invalid source booking date rejected',
    $a, $app, 'POST', $movementUrl,
    ['exportJson' => json_encode($badDate, JSON_THROW_ON_ERROR)], 422);
$dupe = $movementFixture;
$dupe['transactions'][] = $dupe['transactions'][0];
$t->checkModule('duplicate source transaction ID in one lot rejected',
    $a, $app, 'POST', $movementUrl,
    ['exportJson' => json_encode($dupe, JSON_THROW_ON_ERROR)], 422);
$t->checkModule('movement importer blocks the wrong format',
    $a, $app, 'POST', $movementUrl,
    ['exportJson' => $bankJson], 422);
$t->check('disable native banking module for this finance space',
    $a, 'PUT', $base . '/modules/librefinance_banking',
    ['enabled' => false], 200);
$t->checkModule('disabled bank module blocks new historical imports',
    $a, $app, 'POST', $movementUrl,
    ['exportJson' => $movementJson], 403);
$t->checkModule('disabled bank module blocks coverage read',
    $a, $app, 'GET', $movementCoverage, null, 403);
$t->check('reactivate bank module after denial test',
    $a, 'PUT', $base . '/modules/librefinance_banking',
    ['enabled' => true], 200);
$t->checkModule('banking reactivation preserves original source mappings',
    $a, $app, 'GET', $movementCoverage, null, 200,
    static fn(array $v): bool => $v['mapped'] === 2);

// A full 105-record synthetic source transfer inventory must be imported in
// bounded independently validated batches. These are paired source events,
// NOT bank statement legs or double-entry journals.
$transferCompany = 'pages-' . $tag;
$transferPath = $base . '/transfer-preview';
$transferApplyPath = $base . '/transfer-import';
$transferCoveragePath = $base . '/transfer-coverage?sourceCompanyId='
    . $transferCompany . '&sourceSystem=generic';
$nativeTransfers = $base . '/transfers';
$transferRows = [];
for ($i = 1; $i <= 105; ++$i) {
    $transferRows[] = [
        'sourceId' => 'transfer-' . $i,
        'fromAccountSourceId' => 'account-1',
        'toAccountSourceId' => 'account-2',
        'bookingDate' => '2026-11-20',
        'amountMinor' => 100 + $i,
        'currency' => 'BRL',
        'description' => 'Synthetic paired transfer ' . $i,
    ];
}
$transferBatch = static function(array $rows) use ($transferCompany): string {
    return json_encode([
        'format' => 'librefinance.transfers.v1',
        'source' => ['system' => 'generic', 'companyId' => $transferCompany],
        'transfers' => $rows,
    ], JSON_THROW_ON_ERROR);
};
$transferSample = $transferBatch(array_slice($transferRows, 0, 2));
$t->checkModule('unrelated user cannot inspect transfer source coverage',
    $b, $app, 'GET', $transferCoveragePath, null, 404);
$t->checkModule('unrelated user cannot stage transfers',
    $b, $app, 'POST', $transferPath,
    ['exportJson' => $transferSample], 404);
$t->checkModule('native banking initially has no staged transfers',
    $a, 'librefinance_banking', 'GET', $nativeTransfers, null, 200,
    static fn(array $v): bool => $v['transfers'] === []
        && $v['nextAfterId'] === null);
$t->checkModule('transfer coverage starts at zero',
    $a, $app, 'GET', $transferCoveragePath, null, 200,
    static fn(array $v): bool => $v['mapped'] === 0
        && $v['transferLegsReconciled'] === false);
$samplePreview = $t->checkModule('paired transfer preview is read only and net zero',
    $a, $app, 'POST', $transferPath, ['exportJson' => $transferSample],
    200, static fn(array $v): bool => $v['ready'] === true
        && $v['counts']['new'] === 2
        && $v['statementLegsCreated'] === 0
        && $v['ledgerEntriesPosted'] === 0);
$t->checkModule('transfer preview alone never creates native banking rows',
    $a, 'librefinance_banking', 'GET', $nativeTransfers, null, 200,
    static fn(array $v): bool => $v['transfers'] === []);
$t->checkModule('transfer import requires user confirmation',
    $a, $app, 'POST', $transferApplyPath,
    ['exportJson' => $transferSample,
     'previewHash' => $samplePreview['previewHash'], 'confirmed' => false], 422);
$t->checkModule('transfer changed preview hash blocks commit',
    $a, $app, 'POST', $transferApplyPath,
    ['exportJson' => $transferSample,
     'previewHash' => str_repeat('0', 64), 'confirmed' => true], 409);
$sampleImport = ['exportJson' => $transferSample,
    'previewHash' => $samplePreview['previewHash'], 'confirmed' => true];
$t->checkModule('two source transfers atomically staged without statement legs',
    $a, $app, 'POST', $transferApplyPath, $sampleImport, 200,
    static fn(array $v): bool => $v['created'] === 2
        && $v['skipped'] === 0
        && $v['transfersPendingSourceMatch'] === true
        && $v['statementLegsCreated'] === 0
        && $v['ledgerEntriesPosted'] === 0);
$t->checkModule('native banking exposes two source transfer pairs',
    $a, 'librefinance_banking', 'GET', $nativeTransfers, null, 200,
    static fn(array $v): bool => count($v['transfers'] ?? []) === 2
        && $v['transfers'][0]['fromAccountId'] !== $v['transfers'][0]['toAccountId']
        && $v['transfers'][0]['amountMinor'] === 101
        && $v['transfers'][0]['currency'] === 'BRL'
        && $v['transfers'][0]['status'] === 'pending_source_match'
        && $v['transfers'][0]['statementLegsCreated'] === 0
        && $v['allTransfersReconciled'] === false);
$t->checkModule('same transfer replay cannot duplicate source mapping',
    $a, $app, 'POST', $transferApplyPath, $sampleImport, 200,
    static fn(array $v): bool => $v['created'] === 0
        && $v['skipped'] === 2);
$t->checkModule('transfer coverage checks native target rows',
    $a, $app, 'GET', $transferCoveragePath, null, 200,
    static fn(array $v): bool => $v['mapped'] === 2
        && $v['targetPresent'] === 2
        && $v['pendingSourceMatch'] === 2
        && $v['missingTarget'] === 0
        && $v['statementLegsCreated'] === 0
        && $v['completeSourceMigration'] === false);
$changedTransfer = $transferRows[0];
$changedTransfer['amountMinor'] = 999;
$t->checkModule('source transfer amount cannot change silently on replay',
    $a, $app, 'POST', $transferPath,
    ['exportJson' => $transferBatch([$changedTransfer])], 200,
    static fn(array $v): bool => $v['ready'] === false
        && $v['counts']['conflict'] === 1
        && $v['issues'][0]['reason'] === 'source_record_changed');
$missingTransfer = $transferRows[0];
$missingTransfer['toAccountSourceId'] = 'other-bank';
$t->checkModule('unmapped destination bank produces visible conflict',
    $a, $app, 'POST', $transferPath,
    ['exportJson' => $transferBatch([$missingTransfer])], 200,
    static fn(array $v): bool => $v['ready'] === false
        && $v['issues'][0]['reason'] === 'source_transfer_account_not_imported');
$sameBank = $transferRows[0];
$sameBank['toAccountSourceId'] = $sameBank['fromAccountSourceId'];
$t->checkModule('self-transfer from the same source bank refused',
    $a, $app, 'POST', $transferPath,
    ['exportJson' => $transferBatch([$sameBank])], 422);
$fxTransfer = $transferRows[0];
$fxTransfer['currency'] = 'USD';
$t->checkModule('cross-currency transfer cannot silently become BRL',
    $a, $app, 'POST', $transferPath,
    ['exportJson' => $transferBatch([$fxTransfer])], 200,
    static fn(array $v): bool => $v['ready'] === false
        && $v['issues'][0]['reason'] === 'transfer_currency_mismatch');
$invalidTransfer = $transferRows[0];
$invalidTransfer['amountMinor'] = 1.25;
$t->checkModule('fractional cents refused for source transfers',
    $a, $app, 'POST', $transferPath,
    ['exportJson' => $transferBatch([$invalidTransfer])], 422);
$invalidTransfer['amountMinor'] = 0;
$t->checkModule('zero-value transfer refused',
    $a, $app, 'POST', $transferPath,
    ['exportJson' => $transferBatch([$invalidTransfer])], 422);
$invalidTransfer = $transferRows[0];
$invalidTransfer['bookingDate'] = '2026-02-30';
$t->checkModule('invalid source transfer date refused',
    $a, $app, 'POST', $transferPath,
    ['exportJson' => $transferBatch([$invalidTransfer])], 422);
$t->checkModule('duplicate source transfer IDs in one batch refused',
    $a, $app, 'POST', $transferPath,
    ['exportJson' => $transferBatch([$transferRows[0], $transferRows[0]])], 422);
$t->checkModule('transaction JSON cannot be imported as a transfer',
    $a, $app, 'POST', $transferPath, ['exportJson' => $movementJson], 422);
$disabledSourceTransfer = $transferRows[0];
$disabledSourceTransfer['fromAccountSourceId'] = 'bank-101';
$disabledSourceTransfer['toAccountSourceId'] = 'cash-102';
$disabledJson = json_encode([
    'format' => 'librefinance.transfers.v1',
    'source' => ['system' => 'generic', 'companyId' => $bankSource],
    'transfers' => [$disabledSourceTransfer],
], JSON_THROW_ON_ERROR);
$t->checkModule('disabled imported source account blocks paired transfer',
    $a, $app, 'POST', $transferPath,
    ['exportJson' => $disabledJson], 200,
    static fn(array $v): bool => $v['ready'] === false
        && $v['issues'][0]['reason'] === 'source_transfer_account_inactive');
$t->checkModule('51 transfer records rejected instead of truncated',
    $a, $app, 'POST', $transferPath,
    ['exportJson' => $transferBatch(array_slice($transferRows, 0, 51))], 422);
$t->check('share migration space as viewer for authorization test',
    $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer cannot preview transfer migration',
    $b, $app, 'POST', $transferPath,
    ['exportJson' => $transferSample], 403);
$t->checkModule('viewer may see native transfer list in an authorized space',
    $b, 'librefinance_banking', 'GET', $nativeTransfers, null, 200,
    static fn(array $v): bool => count($v['transfers']) === 2);
$t->check('revoke transfer viewer',
    $a, 'DELETE', $base . '/members/' . $b, null, 200);

// 105 synthetic source events, in independently validated pages of at most 50.
// The first two have already been imported and must remain skipped.
foreach ([
    array_slice($transferRows, 0, 50),
    array_slice($transferRows, 50, 50),
    array_slice($transferRows, 100, 5),
] as $part => $rows) {
    $json = $transferBatch($rows);
    $preview = $t->checkModule('transfer lot ' . ($part + 1) . ' previews',
        $a, $app, 'POST', $transferPath,
        ['exportJson' => $json], 200,
        static fn(array $v): bool => $v['ready'] === true
            && $v['total'] === count($rows));
    $expectedSkipped = $part === 0 ? 2 : 0;
    $t->checkModule('transfer lot ' . ($part + 1) . ' imports without truncation',
        $a, $app, 'POST', $transferApplyPath, [
            'exportJson' => $json, 'previewHash' => $preview['previewHash'],
            'confirmed' => true,
        ], 200, static fn(array $v): bool =>
            $v['created'] === count($rows) - $expectedSkipped
            && $v['skipped'] === $expectedSkipped
            && $v['ledgerEntriesPosted'] === 0);
}
$t->checkModule('all 105 source transfers durably mapped',
    $a, $app, 'GET', $transferCoveragePath, null, 200,
    static fn(array $v): bool => $v['mapped'] === 105
        && $v['targetPresent'] === 105
        && $v['pendingSourceMatch'] === 105
        && $v['statementLegsCreated'] === 0
        && $v['sourceInventoryVerified'] === false);
$firstTransferPage = $t->checkModule('native transfer first page has 50 and keyset cursor',
    $a, 'librefinance_banking', 'GET', $nativeTransfers, null, 200,
    static fn(array $v): bool => count($v['transfers']) === 50
        && is_int($v['nextAfterId']));
$secondTransferPage = $t->checkModule('native transfer second page has 50 without duplication',
    $a, 'librefinance_banking', 'GET',
    $nativeTransfers . '?afterId=' . $firstTransferPage['nextAfterId'],
    null, 200, static fn(array $v): bool => count($v['transfers']) === 50
        && is_int($v['nextAfterId'])
        && $v['transfers'][0]['id'] > $firstTransferPage['nextAfterId']);
$t->checkModule('native transfer final page includes remaining five',
    $a, 'librefinance_banking', 'GET',
    $nativeTransfers . '?afterId=' . $secondTransferPage['nextAfterId'],
    null, 200, static fn(array $v): bool =>
        count($v['transfers']) === 5 && $v['nextAfterId'] === null);
$t->checkModule('no balance doubled by 105 staged transfers',
    $a, $app, 'GET',
    $base . '/movement-reconciliation?sourceCompanyId=' . $transferCompany
        . '&sourceSystem=generic', null, 200,
    static fn(array $v): bool => count($v['accounts']) === 50
        && $v['accounts'][0]['importedMovementNetMinor'] === 0
        && $v['accounts'][1]['importedMovementNetMinor'] === 0
        && $v['accounts'][0]['balanceReconciled'] === false);
$t->check('disable native banking extension to deny transfer import',
    $a, 'PUT', $base . '/modules/librefinance_banking',
    ['enabled' => false], 200);
$t->checkModule('disabled banking module blocks transfer migration',
    $a, $app, 'POST', $transferPath,
    ['exportJson' => $transferSample], 403);
$t->check('reactivate banking extension',
    $a, 'PUT', $base . '/modules/librefinance_banking',
    ['enabled' => true], 200);
$t->checkModule('source transfer mapping remains after module reactivation',
    $a, $app, 'GET', $transferCoveragePath, null, 200,
    static fn(array $v): bool => $v['mapped'] === 105);

// A real simultaneous replay of one NEW source transfer must not create two
// native transfers or two source mappings.
$transferRace = $transferRows[0];
$transferRace['sourceId'] = 'transfer-106';
$transferRace['description'] = 'Synthetic concurrent transfer';
$transferRaceJson = $transferBatch([$transferRace]);
$transferRacePreview = $t->checkModule(
    'parallel transfer test receives independent preview',
    $a, $app, 'POST', $transferPath,
    ['exportJson' => $transferRaceJson], 200);
$transferRaceBody = [
    'exportJson' => $transferRaceJson,
    'previewHash' => $transferRacePreview['previewHash'], 'confirmed' => true,
];
[$raceA, $raceB] = $t->parallel(
    ['user' => $a, 'method' => 'POST', 'path' => $transferApplyPath,
        'data' => $transferRaceBody, 'module' => $app],
    ['user' => $a, 'method' => 'POST', 'path' => $transferApplyPath,
        'data' => $transferRaceBody, 'module' => $app],
);
$raceCodes = [$raceA['code'], $raceB['code']];
sort($raceCodes);
$t->record('parallel import never fails open or duplicates the transfer',
    in_array($raceCodes, [[200, 200], [200, 409]], true),
    'codes ' . implode(',', $raceCodes), ['first' => $raceA['body'], 'second' => $raceB['body']]);
$t->checkModule('parallel transfer inserts exactly one additional source record',
    $a, $app, 'GET', $transferCoveragePath, null, 200,
    static fn(array $v): bool => $v['mapped'] === 106
        && $v['targetPresent'] === 106
        && $v['pendingSourceMatch'] === 106);
$t->checkModule('parallel transfer idempotent replay skips one recorded event',
    $a, $app, 'POST', $transferApplyPath, $transferRaceBody, 200,
    static fn(array $v): bool => $v['created'] === 0 && $v['skipped'] === 1);

// Read-only source inventory audit: count matching is intentionally weaker
// than verified identity, historical value and business workflow parity.
$inventoryPath = $base . '/inventory-preview';
$sourceInventory = [
    'format' => 'librefinance.inventory.v1',
    'source' => [
        'system' => 'generic', 'companyId' => $bankSource,
        'asOf' => '2026-11-21',
    ],
    'counts' => [
        'accounts' => 2, 'transactions' => 2, 'transfers' => 0,
        'documents' => 6, 'nfse_receipts' => 3,
    ],
];
$inventoryJson = json_encode($sourceInventory, JSON_THROW_ON_ERROR);
$t->checkModule('unrelated user cannot inventory another finance space',
    $b, $app, 'POST', $inventoryPath,
    ['inventoryJson' => $inventoryJson], 404);
$inventoryResponse = $t->checkModule(
    'counts-only inventory exposes unimplemented fiscal and document domains',
    $a, $app, 'POST', $inventoryPath,
    ['inventoryJson' => $inventoryJson], 200,
    static function(array $v): bool {
        $records = array_column($v['resources'], null, 'resource');
        return count($records) === 5
            && $records['accounts']['targetPresent'] === 2
            && $records['accounts']['mapped'] === 2
            && $records['accounts']['status'] === 'counts_match'
            && $records['transactions']['targetPresent'] === 2
            && $records['transactions']['status'] === 'counts_match'
            && $records['transfers']['status'] === 'counts_match'
            && $records['documents']['missing'] === 6
            && $records['documents']['status'] === 'not_implemented'
            && $records['nfse_receipts']['missing'] === 3
            && $v['summary']['sourceRecordsDeclared'] === 13
            && $v['summary']['destinationRecordsPresent'] === 4
            && $v['summary']['resourcesWithUnimplementedImports'] === 2
            && $v['functionalParityCertified'] === false
            && $v['sourceInventoryIndependentlyVerified'] === false
            && $v['readOnly'] === true;
    });
$t->checkModule('repeating the same manifest yields an unchanged diagnostic hash',
    $a, $app, 'POST', $inventoryPath,
    ['inventoryJson' => $inventoryJson], 200,
    static fn(array $v): bool => $v['manifestHash'] === $inventoryResponse['manifestHash']
        && $v['summary']['destinationRecordsPresent'] === 4);
$t->checkModule('inventory preview never changes prior source mapping coverage',
    $a, $app, 'GET', $movementCoverage, null, 200,
    static fn(array $v): bool => $v['mapped'] === 2
        && $v['targetPresent'] === 2);
$fullPagesInventory = [
    'format' => 'librefinance.inventory.v1',
    'source' => [
        'system' => 'generic', 'companyId' => $transferCompany,
        'asOf' => '2026-11-21',
    ],
    'counts' => ['accounts' => 52, 'transfers' => 106],
];
$t->checkModule('all synthetic source counts match but never certify parity',
    $a, $app, 'POST', $inventoryPath,
    ['inventoryJson' => json_encode($fullPagesInventory, JSON_THROW_ON_ERROR)], 200,
    static function(array $v): bool {
        $rows = array_column($v['resources'], null, 'resource');
        return $rows['accounts']['mapped'] === 52
            && $rows['accounts']['targetPresent'] === 52
            && $rows['transfers']['mapped'] === 106
            && $rows['transfers']['targetPresent'] === 106
            && $rows['transfers']['missing'] === 0
            && $v['summary']['resourcesWithCountDifferences'] === 0
            && $v['functionalParityCertified'] === false
            && $v['financialBalancesReconciled'] === false;
    });
$withExtra = $fullPagesInventory;
$withExtra['counts']['transfers'] = 105;
$t->checkModule('source inventory lower than target detects extra mappings',
    $a, $app, 'POST', $inventoryPath,
    ['inventoryJson' => json_encode($withExtra, JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => $v['resources'][1]['extra'] === 1
        && $v['resources'][1]['status'] === 'gap');
$negativeCount = $sourceInventory;
$negativeCount['counts']['documents'] = -1;
$t->checkModule('negative source count refused',
    $a, $app, 'POST', $inventoryPath,
    ['inventoryJson' => json_encode($negativeCount, JSON_THROW_ON_ERROR)], 422);
$floatCount = $sourceInventory;
$floatCount['counts']['accounts'] = 2.5;
$t->checkModule('fractional resource counts refused',
    $a, $app, 'POST', $inventoryPath,
    ['inventoryJson' => json_encode($floatCount, JSON_THROW_ON_ERROR)], 422);
$malformedDate = $sourceInventory;
$malformedDate['source']['asOf'] = '2026-02-30';
$t->checkModule('invalid inventory date refused',
    $a, $app, 'POST', $inventoryPath,
    ['inventoryJson' => json_encode($malformedDate, JSON_THROW_ON_ERROR)], 422);
$malformed = $sourceInventory;
$malformed['counts']['secret/key'] = 1;
$t->checkModule('unknown invalid resource key cannot become SQL identifier',
    $a, $app, 'POST', $inventoryPath,
    ['inventoryJson' => json_encode($malformed, JSON_THROW_ON_ERROR)], 422);
$untrusted = $sourceInventory;
$untrusted['source']['companyId'] = 'another-company';
$t->checkModule('other declared source company cannot reuse this company mappings',
    $a, $app, 'POST', $inventoryPath,
    ['inventoryJson' => json_encode($untrusted, JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => $v['resources'][0]['targetPresent'] === 0
        && $v['resources'][0]['missing'] === 2
        && $v['functionalParityCertified'] === false);
$t->check('share space as viewer for inventory denial',
    $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('financial viewer cannot inventory source data',
    $b, $app, 'POST', $inventoryPath,
    ['inventoryJson' => $inventoryJson], 403);
$t->check('revoke inventory viewer',
    $a, 'DELETE', $base . '/members/' . $b, null, 200);
$t->check('disable banking extension during inventory report',
    $a, 'PUT', $base . '/modules/librefinance_banking',
    ['enabled' => false], 200);
$t->checkModule('disabled bank extension is an explicit unsupported coverage gap',
    $a, $app, 'POST', $inventoryPath,
    ['inventoryJson' => $inventoryJson], 200,
    static function(array $v): bool {
        $rows = array_column($v['resources'], null, 'resource');
        return $rows['accounts']['targetPresent'] === 2
            && $rows['transactions']['targetPresent'] === 0
            && $rows['transactions']['status'] === 'not_implemented'
            && $v['functionalParityCertified'] === false;
    });
$t->check('restore banking extension',
    $a, 'PUT', $base . '/modules/librefinance_banking',
    ['enabled' => true], 200);


// A registered third-party connector may declare a stable source namespace
// not hardcoded by the core; a self-reported name is never source attestation.
$additional = [
    'format' => 'librefinance.normalized.v1',
    'source' => ['system'=>'gnucash', 'companyId'=>'external-'.$tag],
    'contacts' => [[
        'sourceId'=>'c-thirdparty', 'name'=>'Generic connector customer',
        'kind'=>'customer', 'email'=>null, 'taxId'=>null,
    ]],
    'categories' => [],
];
$additionalJson = json_encode($additional, JSON_THROW_ON_ERROR);
$additionalPreview = $t->checkModule('third-party source namespace previewed without special PHP subclass',
    $a, $app, 'POST', $base.'/preview',
    ['exportJson'=>$additionalJson], 200,
    static fn(array $v): bool => $v['ready'] === true && $v['counts']['new'] === 1);
$t->checkModule('confirmed third-party source writes with core identity and audit',
    $a, $app, 'POST', $base.'/import',
    ['exportJson'=>$additionalJson, 'previewHash'=>$additionalPreview['previewHash'], 'confirmed'=>true],
    200, static fn(array $v): bool => $v['created'] === 1 && $v['skipped'] === 0);
$t->checkModule('third-party source replay is idempotent',
    $a, $app, 'POST', $base.'/import',
    ['exportJson'=>$additionalJson, 'previewHash'=>$additionalPreview['previewHash'], 'confirmed'=>true],
    200, static fn(array $v): bool => $v['created'] === 0 && $v['skipped'] === 1);
$t->checkModule('provenance coverage keeps origin ID and unverified status',
    $a, $app, 'GET', $base.'/coverage?sourceCompanyId=external-'.$tag.'&sourceSystem=gnucash',
    null, 200, static fn(array $v): bool =>
        $v['sourceSystem'] === 'gnucash'
        && $v['kinds']['contact']['mapped'] === 1
        && $v['sourceInventoryVerified'] === false);
$invalidOrigin = $additional;
$invalidOrigin['source']['system'] = 'gnucash/../../invalid';
$t->checkModule('path-like source system identifier rejected',
    $a, $app, 'POST', $base.'/preview',
    ['exportJson'=>json_encode($invalidOrigin, JSON_THROW_ON_ERROR)], 422);


// Source legal identities are global, not restricted to Brazilian CNPJ.
$ptCompany = [
    'format'=>'librefinance.normalized.v1',
    'source'=>['system'=>'gnucash','companyId'=>'pt-'.$tag],
    'company'=>[
        'sourceId'=>'pt-'.$tag, 'legalName'=>'Test Portugal Ltd',
        'country'=>'PT', 'taxId'=>'PT 123-45/67',
        'tradeName'=>null, 'municipalRegistration'=>null,
        'stateRegistration'=>null,
    ],
    'contacts'=>[], 'categories'=>[],
];
$ptJson = json_encode($ptCompany, JSON_THROW_ON_ERROR);
$ptPreview = $t->checkModule('international company ISO PT previewed without BR tax rules',
    $a, $app, 'POST', $base.'/preview', ['exportJson'=>$ptJson], 200,
    static fn(array $v): bool =>
        ($v['ready'] ?? null) === true && ($v['counts']['new'] ?? null) === 1);
$t->checkModule('international legal company committed under its source identity',
    $a, $app, 'POST', $base.'/import',
    ['exportJson'=>$ptJson, 'previewHash'=>$ptPreview['previewHash'], 'confirmed'=>true],
    200, static fn(array $v): bool =>
        ($v['created'] ?? null) === 1 && ($v['skipped'] ?? null) === 0);
$t->checkModule('international legal company replay remains idempotent',
    $a, $app, 'POST', $base.'/import',
    ['exportJson'=>$ptJson, 'previewHash'=>$ptPreview['previewHash'], 'confirmed'=>true],
    200, static fn(array $v): bool =>
        ($v['created'] ?? null) === 0 && ($v['skipped'] ?? null) === 1);
$usCompany = $ptCompany;
$usCompany['source']['companyId'] = 'us-'.$tag;
$usCompany['company'] = array_replace($ptCompany['company'], [
    'sourceId'=>'us-'.$tag, 'legalName'=>'Test United States LLC',
    'country'=>'US', 'taxId'=>null,
]);
$usJson = json_encode($usCompany, JSON_THROW_ON_ERROR);
$usPreview = $t->checkModule('US company without tax ID is previewed without false identity collision',
    $a, $app, 'POST', $base.'/preview', ['exportJson'=>$usJson], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === true);
$t->checkModule('US company without tax ID imports under core company rules',
    $a, $app, 'POST', $base.'/import',
    ['exportJson'=>$usJson, 'previewHash'=>$usPreview['previewHash'], 'confirmed'=>true],
    200, static fn(array $v): bool => ($v['created'] ?? null) === 1);
$badCountry = $ptCompany;
$badCountry['company']['country'] = 'ZZ';
$t->checkModule('nonexistent ISO country is rejected before financial write',
    $a, $app, 'POST', $base.'/preview',
    ['exportJson'=>json_encode($badCountry, JSON_THROW_ON_ERROR)], 422);
$badForeignTax = $ptCompany;
$badForeignTax['company']['taxId'] = 'PT <script>';
$t->checkModule('untrusted non-BR tax identifier cannot carry markup',
    $a, $app, 'POST', $base.'/preview',
    ['exportJson'=>json_encode($badForeignTax, JSON_THROW_ON_ERROR)], 422);

// Destination mapping plan (issue #196): read-only, bound to source hash,
// destination mapping revision and workspace; never matches by label or code.
$planTag = 'plan' . $tag;
$planFixture = [
    'format' => 'librefinance.normalized.v1',
    'source' => ['system' => 'generic', 'companyId' => 'src-a-' . $planTag],
    'contacts' => [['sourceId' => 'c-1', 'name' => 'Synthetic plan customer',
        'kind' => 'customer', 'email' => null, 'taxId' => null]],
    'categories' => [
        ['sourceId' => 'k-1', 'code' => 'PLANA_' . $tag, 'name' => 'Plan parent',
            'kind' => 'income', 'parentSourceId' => null, 'accountCode' => null],
        ['sourceId' => 'k-2', 'code' => 'PLANB_' . $tag, 'name' => 'Plan child',
            'kind' => 'income', 'parentSourceId' => 'k-1', 'accountCode' => null],
    ],
];
$planJson = json_encode($planFixture, JSON_THROW_ON_ERROR);
$contactsBefore = $t->check('contacts before mapping plan', $a, 'GET', $base . '/contacts',
    null, 200, static fn(array $v): bool => is_array($v['contacts'] ?? null));
$categoriesBefore = $t->check('categories before mapping plan', $a, 'GET', $base . '/categories',
    null, 200, static fn(array $v): bool => is_array($v['categories'] ?? null));
$t->checkModule('another user cannot plan a foreign workspace', $b, $app, 'POST',
    $base . '/mapping-plan', ['exportJson' => $planJson], 404);
$plan = $t->checkModule('new records are create candidates and nothing is written',
    $a, $app, 'POST', $base . '/mapping-plan', ['exportJson' => $planJson,
        'cutoff' => '2026-01-31'], 200, static fn(array $v): bool =>
        ($v['writes'] ?? null) === false && ($v['ready'] ?? null) === true
        && ($v['counts']['create_candidate'] ?? null) === 3
        && ($v['cutoff'] ?? null) === '2026-01-31'
        && strlen($v['planHash'] ?? '') === 64
        && count($v['unavailableResources'] ?? []) > 0
        && count($v['records'] ?? []) === 3);
$t->check('mapping plan left contacts unmodified', $a, 'GET', $base . '/contacts',
    null, 200, static fn(array $v): bool => $v === $contactsBefore);
$t->check('mapping plan left categories unmodified', $a, 'GET', $base . '/categories',
    null, 200, static fn(array $v): bool => $v === $categoriesBefore);
$t->checkModule('invalid cutoff is rejected', $a, $app, 'POST', $base . '/mapping-plan',
    ['exportJson' => $planJson, 'cutoff' => '2026-02-31'], 422);
$t->checkModule('destination company outside the workspace is rejected', $a, $app, 'POST',
    $base . '/mapping-plan', ['exportJson' => $planJson, 'destinationCompanyId' => 2147483000], 404);
$t->checkModule('changed source content is rejected against the expected hash', $a, $app,
    'POST', $base . '/mapping-plan', ['exportJson' => $planJson,
        'sourceHash' => str_repeat('0', 64)], 409);
$orphan = $planFixture;
$orphan['categories'] = [array_replace($planFixture['categories'][1],
    ['parentSourceId' => 'k-missing'])];
$orphan['contacts'] = [];
$t->checkModule('missing parent relation is explicit, never silently dropped', $a, $app,
    'POST', $base . '/mapping-plan', ['exportJson' => json_encode($orphan,
        JSON_THROW_ON_ERROR)], 200, static fn(array $v): bool =>
        ($v['ready'] ?? null) === false
        && ($v['counts']['missing_relation'] ?? null) === 1
        && ($v['records'][0]['reasons'] ?? null) === ['parent_not_imported']);
$duplicate = $planFixture;
$duplicate['contacts'][] = $planFixture['contacts'][0];
$t->checkModule('duplicate source identity is rejected', $a, $app, 'POST',
    $base . '/mapping-plan', ['exportJson' => json_encode($duplicate,
        JSON_THROW_ON_ERROR)], 422);
$planPreview = $t->checkModule('preview of the planned batch', $a, $app, 'POST',
    $base . '/preview', ['exportJson' => $planJson], 200);
$t->checkModule('plan source hash equals the import preview hash', $a, $app, 'POST',
    $base . '/mapping-plan', ['exportJson' => $planJson,
        'sourceHash' => $planPreview['previewHash'],
        'mappingRevision' => $plan['mappingRevision']], 200,
    static fn(array $v): bool => $v['sourceHash'] === $planPreview['previewHash']);
$t->checkModule('confirmed apply of the planned batch', $a, $app, 'POST', $base . '/import',
    ['exportJson' => $planJson, 'previewHash' => $planPreview['previewHash'],
        'confirmed' => true], 200, static fn(array $v): bool => ($v['created'] ?? null) === 3);
$t->checkModule('stale destination mapping revision is a conflict', $a, $app, 'POST',
    $base . '/mapping-plan', ['exportJson' => $planJson,
        'mappingRevision' => $plan['mappingRevision']], 409);
$t->checkModule('exact replay maps every record to an existing destination', $a, $app,
    'POST', $base . '/mapping-plan', ['exportJson' => $planJson], 200,
    static fn(array $v): bool => ($v['counts']['mapped'] ?? null) === 3
        && ($v['ready'] ?? null) === true
        && count(array_filter($v['records'], static fn(array $r): bool =>
            is_int($r['destinationId']))) === 3);
$changed = $planFixture;
$changed['contacts'][0]['name'] = 'Changed after import';
$t->checkModule('changed source record is a conflict', $a, $app, 'POST',
    $base . '/mapping-plan', ['exportJson' => json_encode($changed,
        JSON_THROW_ON_ERROR)], 200, static fn(array $v): bool =>
        ($v['counts']['conflict'] ?? null) === 1 && ($v['ready'] ?? null) === false);
$second = $planFixture;
$second['source']['companyId'] = 'src-b-' . $planTag;
$second['contacts'] = [];
$t->checkModule('second source company never reuses the first mapping or matches by code',
    $a, $app, 'POST', $base . '/mapping-plan', ['exportJson' => json_encode($second,
        JSON_THROW_ON_ERROR)], 200, static fn(array $v): bool =>
        ($v['counts']['mapped'] ?? null) === 0
        && ($v['counts']['conflict'] ?? null) === 2
        && in_array('category_code_in_use', $v['records'][0]['reasons'] ?? [], true));

// Destination company authorization and company/account plan paths.
$foreignSpace = $t->check('create a separate workspace owned by another user', $b, 'POST',
    '/spaces', ['name' => 'Synthetic foreign workspace', 'kind' => 'organization',
        'currency' => 'BRL'], 201);
$foreignCompany = $t->check('company in the foreign workspace', $b, 'POST',
    '/spaces/' . (int)$foreignSpace['id'] . '/companies',
    ['legalName' => 'Synthetic foreign entity', 'country' => 'PT', 'taxId' => null], 201);
$ownCompany = $t->check('unrelated company in the selected workspace', $a, 'POST',
    $base . '/companies',
    ['legalName' => 'Synthetic unrelated entity', 'country' => 'PT', 'taxId' => null], 201);
$otherSameSpaceCompany = $t->check('second company in the selected workspace', $a, 'POST',
    $base . '/companies',
    ['legalName' => 'Synthetic second entity', 'country' => 'PT', 'taxId' => null], 201);
$t->checkModule('company id from another workspace is rejected as destination', $a, $app,
    'POST', $base . '/mapping-plan', ['exportJson' => $planJson,
        'destinationCompanyId' => (int)$foreignCompany['id']], 404,
    static fn(array $v): bool => ($v['error'] ?? null) === 'destination_company_not_found');
$t->checkModule('control: a company of the selected workspace is accepted', $a, $app,
    'POST', $base . '/mapping-plan', ['exportJson' => $planJson,
        'destinationCompanyId' => (int)$ownCompany['id']], 200,
    static fn(array $v): bool => ($v['destination']['companyId'] ?? null) === (int)$ownCompany['id']);
$t->checkModule('cutoff with a NUL byte is a 422 invalid_import_cutoff', $a, $app, 'POST',
    $base . '/mapping-plan', ['exportJson' => $planJson, 'cutoff' => "2026-01-01\0"], 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_import_cutoff');
$revPlan = $t->checkModule('plan for the unrelated company yields a revision', $a, $app,
    'POST', $base . '/mapping-plan', ['exportJson' => $planJson,
        'destinationCompanyId' => (int)$ownCompany['id']], 200);
$t->checkModule('mapping revision is bound to the selected company', $a, $app, 'POST',
    $base . '/mapping-plan', ['exportJson' => $planJson,
        'destinationCompanyId' => (int)$otherSameSpaceCompany['id'],
        'mappingRevision' => (string)($revPlan['mappingRevision'] ?? '')], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'import_mapping_stale');

$faSource = 'fa-' . $tag;
$faFixture = [
    'format' => 'librefinance.normalized.v1',
    'source' => ['system' => 'generic', 'companyId' => $faSource],
    'company' => ['sourceId' => $faSource, 'legalName' => 'Synthetic planned entity',
        'country' => 'PT', 'taxId' => null, 'tradeName' => null,
        'municipalRegistration' => null, 'stateRegistration' => null],
    'contacts' => [], 'categories' => [],
    'accounts' => [['sourceId' => 'fa-1', 'code' => 'FAPLAN_' . $tag,
        'name' => 'Synthetic planned bank', 'kind' => 'bank', 'currency' => 'BRL',
        'openingBalanceMinor' => 1000, 'currentBalanceMinor' => 2500,
        'balanceAsOf' => '2026-11-20', 'bankName' => null, 'number' => null,
        'enabled' => true]],
];
$faJson = json_encode($faFixture, JSON_THROW_ON_ERROR);
$faPreview = $t->checkModule('preview company and account before import', $a, $app, 'POST',
    $base . '/preview', ['exportJson' => $faJson], 200);
$t->checkModule('import company and account', $a, $app, 'POST', $base . '/import',
    ['exportJson' => $faJson, 'previewHash' => $faPreview['previewHash'],
        'confirmed' => true], 200, static fn(array $v): bool => ($v['created'] ?? null) === 2);
$mappedCompanyId = null;
$t->check('discover the imported company id', $a, 'GET', $base . '/companies', null, 200,
    static function(array $v) use (&$mappedCompanyId): bool {
        foreach ($v['companies'] ?? [] as $row) {
            if ($row['legal_name'] === 'Synthetic planned entity') {
                $mappedCompanyId = (int)$row['id'];
            }
        }
        return $mappedCompanyId !== null;
    });
$accountsBefore = $t->check('accounts and balances before planning', $a, 'GET',
    $base . '/accounts', null, 200, static fn(array $v): bool => is_array($v['accounts'] ?? null));
$journalsBefore = $t->check('journals before planning', $a, 'GET', $base . '/journals',
    null, 200);
$t->checkModule('mapped company under a different destination is a foreign reference and '
    . 'a balance after the cutoff is reported', $a, $app, 'POST', $base . '/mapping-plan',
    ['exportJson' => $faJson, 'destinationCompanyId' => (int)$ownCompany['id'],
        'cutoff' => '2026-11-01'], 200, static function(array $v): bool {
        $by = [];
        foreach ($v['records'] ?? [] as $r) { $by[$r['kind']] = $r; }
        return ($v['ready'] ?? null) === false
            && in_array('foreign_destination_reference', $by['company']['reasons'] ?? [], true)
            && $by['company']['state'] === 'conflict'
            && in_array('source_after_cutoff', $by['account']['reasons'] ?? [], true)
            && $by['account']['preserveOnly'] === ['balance_snapshot'];
    });
$t->checkModule('control: matching destination company and cutoff map both records', $a,
    $app, 'POST', $base . '/mapping-plan', ['exportJson' => $faJson,
        'destinationCompanyId' => $mappedCompanyId, 'cutoff' => '2026-11-20'], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === true
        && ($v['counts']['mapped'] ?? null) === 2
        && ($v['counts']['conflict'] ?? null) === 0);
$usdFixture = $faFixture;
$usdFixture['source']['companyId'] = 'fu-' . $tag;
unset($usdFixture['company']);
$usdFixture['accounts'][0]['sourceId'] = 'fu-1';
$usdFixture['accounts'][0]['code'] = 'FUPLAN_' . $tag;
$usdFixture['accounts'][0]['currency'] = 'USD';
$t->checkModule('account in a currency unlike the workspace is unavailable, not omitted',
    $a, $app, 'POST', $base . '/mapping-plan', ['exportJson' => json_encode($usdFixture,
        JSON_THROW_ON_ERROR)], 200, static fn(array $v): bool =>
        ($v['counts']['unavailable'] ?? null) === 1 && ($v['total'] ?? null) === 1
        && ($v['records'][0]['state'] ?? null) === 'unavailable');
// Ambiguous contact identity and incompatible/cyclic category relations.
$existingContactId = null;
$contactsAmbBefore = $t->check('contacts before ambiguity planning', $a, 'GET',
    $base . '/contacts', null, 200, static function(array $v) use (&$existingContactId): bool {
        foreach ($v['contacts'] ?? [] as $row) {
            if ($row['name'] === 'Synthetic plan customer') {
                $existingContactId = (int)$row['id'];
            }
        }
        return $existingContactId !== null;
    });
$categoriesAmbBefore = $t->check('categories before ambiguity planning', $a, 'GET',
    $base . '/categories', null, 200);
$ambTag = 'amb-' . $tag;
$ambiguousContacts = [
    'format' => 'librefinance.normalized.v1',
    'source' => ['system' => 'generic', 'companyId' => $ambTag],
    'contacts' => [
        // Same display label as an already imported contact, different identity.
        ['sourceId' => 'amb-1', 'name' => 'Synthetic plan customer', 'kind' => 'customer',
            'email' => null, 'taxId' => null],
        ['sourceId' => 'amb-2', 'name' => 'Synthetic plan customer', 'kind' => 'customer',
            'email' => null, 'taxId' => null],
        // Source id coincides with the destination numeric id of an existing contact.
        ['sourceId' => (string)$existingContactId, 'name' => 'Synthetic plan customer',
            'kind' => 'customer', 'email' => null, 'taxId' => null],
    ],
    'categories' => [],
];
$t->checkModule('equal labels and coincident numeric ids are never implicit mappings',
    $a, $app, 'POST', $base . '/mapping-plan', ['exportJson' => json_encode($ambiguousContacts,
        JSON_THROW_ON_ERROR)], 200, static fn(array $v): bool =>
        ($v['total'] ?? null) === 3 && ($v['counts']['create_candidate'] ?? null) === 3
        && ($v['counts']['mapped'] ?? null) === 0 && ($v['ready'] ?? null) === true
        && count(array_filter($v['records'] ?? [], static fn(array $r): bool =>
            $r['state'] === 'create_candidate' && $r['destinationId'] === null
            && $r['reasons'] === [])) === 3);
$duplicateContact = $ambiguousContacts;
$duplicateContact['contacts'][1]['sourceId'] = 'amb-1';
$t->checkModule('duplicate source contact identity is rejected, not merged', $a, $app,
    'POST', $base . '/mapping-plan', ['exportJson' => json_encode($duplicateContact,
        JSON_THROW_ON_ERROR)], 422);

$badParents = [
    'format' => 'librefinance.normalized.v1',
    'source' => ['system' => 'generic', 'companyId' => 'par-' . $tag],
    'contacts' => [],
    'categories' => [
        ['sourceId' => 'p-root', 'code' => 'PROOT_' . $tag, 'name' => 'Plan root',
            'kind' => 'income', 'parentSourceId' => null, 'accountCode' => null],
        ['sourceId' => 'p-bad', 'code' => 'PBAD_' . $tag, 'name' => 'Plan mismatched child',
            'kind' => 'expense', 'parentSourceId' => 'p-root', 'accountCode' => null],
        ['sourceId' => 'p-ok', 'code' => 'POK_' . $tag, 'name' => 'Plan compatible child',
            'kind' => 'income', 'parentSourceId' => 'p-root', 'accountCode' => null],
    ],
];
$t->checkModule('incompatible parent kind is a conflict while the compatible control is a '
    . 'create candidate', $a, $app, 'POST', $base . '/mapping-plan',
    ['exportJson' => json_encode($badParents, JSON_THROW_ON_ERROR)], 200,
    static function(array $v): bool {
        $by = [];
        foreach ($v['records'] ?? [] as $r) { $by[$r['sourceId']] = $r; }
        return ($v['ready'] ?? null) === false && ($v['total'] ?? null) === 3
            && ($v['counts']['conflict'] ?? null) === 1
            && ($v['counts']['create_candidate'] ?? null) === 2
            && $by['p-bad']['state'] === 'conflict'
            && $by['p-bad']['reasons'] === ['incompatible_parent_kind']
            && $by['p-root']['state'] === 'create_candidate'
            && $by['p-ok']['state'] === 'create_candidate'
            && $by['p-ok']['reasons'] === [];
    });
$cyclic = $badParents;
$cyclic['source']['companyId'] = 'cyc-' . $tag;
$cyclic['categories'] = [
    ['sourceId' => 'y-1', 'code' => 'PCY1_' . $tag, 'name' => 'Plan cycle one',
        'kind' => 'income', 'parentSourceId' => 'y-2', 'accountCode' => null],
    ['sourceId' => 'y-2', 'code' => 'PCY2_' . $tag, 'name' => 'Plan cycle two',
        'kind' => 'income', 'parentSourceId' => 'y-1', 'accountCode' => null],
    ['sourceId' => 'y-3', 'code' => 'PCY3_' . $tag, 'name' => 'Plan acyclic control',
        'kind' => 'income', 'parentSourceId' => null, 'accountCode' => null],
];
$t->checkModule('parent cycle is an explicit conflict for each member, control unaffected',
    $a, $app, 'POST', $base . '/mapping-plan', ['exportJson' => json_encode($cyclic,
        JSON_THROW_ON_ERROR)], 200, static function(array $v): bool {
        $by = [];
        foreach ($v['records'] ?? [] as $r) { $by[$r['sourceId']] = $r; }
        return ($v['ready'] ?? null) === false && ($v['total'] ?? null) === 3
            && $by['y-1']['state'] === 'conflict' && $by['y-1']['reasons'] === ['parent_cycle']
            && $by['y-2']['state'] === 'conflict' && $by['y-2']['reasons'] === ['parent_cycle']
            && $by['y-3']['state'] === 'create_candidate' && $by['y-3']['reasons'] === [];
    });
$t->check('ambiguity planning left contacts unchanged', $a, 'GET', $base . '/contacts',
    null, 200, static fn(array $v): bool => $v === $contactsAmbBefore);
$t->check('ambiguity planning left categories unchanged', $a, 'GET', $base . '/categories',
    null, 200, static fn(array $v): bool => $v === $categoriesAmbBefore);
$t->check('planning left account balances unchanged', $a, 'GET', $base . '/accounts',
    null, 200, static fn(array $v): bool => $v === $accountsBefore);
$t->check('planning left the ledger unchanged', $a, 'GET', $base . '/journals',
    null, 200, static fn(array $v): bool => $v === $journalsBefore);

// Plan-bound, bounded and resumable catalog apply (issue #197).
$bp = 'bp' . $tag;
$catalogFor = static function (string $co, string $prefix) use ($tag): array {
    $account = static fn(string $id, string $code, string $kind, bool $enabled): array => [
        'sourceId' => $id, 'code' => $code . '_' . $tag, 'name' => 'Synthetic ' . $code,
        'kind' => $kind, 'currency' => 'BRL', 'openingBalanceMinor' => 12345,
        'currentBalanceMinor' => 67890, 'balanceAsOf' => '2025-12-31',
        'bankName' => $kind === 'bank' ? 'Synthetic Bank' : null,
        'number' => $kind === 'bank' ? '1234-5' : null, 'enabled' => $enabled];
    return [
        'format' => 'librefinance.normalized.v1',
        'source' => ['system' => 'generic', 'companyId' => $co],
        'company' => ['sourceId' => $co, 'legalName' => 'Synthetic ' . $prefix . ' Ltd',
            'country' => 'BR', 'taxId' => null, 'tradeName' => null,
            'municipalRegistration' => null, 'stateRegistration' => null],
        'accounts' => [$account('a-1', $prefix . 'BK', 'bank', true),
            $account('a-2', $prefix . 'CX', 'cash', false)],
        'contacts' => [
            ['sourceId' => 'c-1', 'name' => 'Synthetic ' . $prefix . ' customer',
                'kind' => 'customer', 'email' => null, 'taxId' => null],
            ['sourceId' => 'c-2', 'name' => 'Synthetic ' . $prefix . ' vendor',
                'kind' => 'vendor', 'email' => null, 'taxId' => null]],
        'categories' => [
            ['sourceId' => 'k-2', 'code' => $prefix . 'CH_' . $tag, 'name' => 'Child ' . $prefix,
                'kind' => 'income', 'parentSourceId' => 'k-1', 'accountCode' => null],
            ['sourceId' => 'k-1', 'code' => $prefix . 'PA_' . $tag, 'name' => 'Parent ' . $prefix,
                'kind' => 'income', 'parentSourceId' => null, 'accountCode' => null]],
    ];
};
$coA = 'bp-a-' . $tag;
$coB = 'bp-b-' . $tag;
$fixA = $catalogFor($coA, 'XA');
$fixB = $catalogFor($coB, 'XB');
$jsonA = json_encode($fixA, JSON_THROW_ON_ERROR);
$jsonB = json_encode($fixB, JSON_THROW_ON_ERROR);
$journalsPre = $t->check('journals before plan-bound apply', $a, 'GET', $base . '/journals',
    null, 200);
$contactsPre = $t->check('contacts before plan-bound apply', $a, 'GET', $base . '/contacts',
    null, 200);
$planA = $t->checkModule('plan for source company A', $a, $app, 'POST', $base . '/mapping-plan',
    ['exportJson' => $jsonA], 200, static fn(array $v): bool =>
        ($v['ready'] ?? null) === true && ($v['total'] ?? null) === 7);
$prevA = $t->checkModule('preview for source company A', $a, $app, 'POST', $base . '/preview',
    ['exportJson' => $jsonA], 200);
$bound = ['exportJson' => $jsonA, 'previewHash' => $prevA['previewHash'],
    'planHash' => $planA['planHash']];
$t->checkModule('plan-bound apply requires explicit confirmation', $a, $app, 'POST',
    $base . '/import', $bound, 422);
$t->checkModule('a mismatched plan hash is stale and writes nothing', $a, $app, 'POST',
    $base . '/import', ['planHash' => str_repeat('0', 64), 'confirmed' => true] + $bound, 409);
$t->checkModule('plan options without a plan hash are rejected', $a, $app, 'POST',
    $base . '/import', ['exportJson' => $jsonA, 'previewHash' => $prevA['previewHash'],
        'confirmed' => true, 'limit' => 3], 422);
$t->checkModule('invalid batch size is rejected', $a, $app, 'POST', $base . '/import',
    ['limit' => 101, 'confirmed' => true] + $bound, 422);
$t->check('stale or unconfirmed attempts wrote no contacts', $a, 'GET', $base . '/contacts',
    null, 200, static fn(array $v): bool => $v === $contactsPre);
$t->check('viewer B added for denied-capability checks', $a, 'POST', $base . '/members',
    ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer cannot apply a plan-bound batch', $b, $app, 'POST', $base . '/import',
    ['confirmed' => true] + $bound, 403);
$t->checkModule('viewer cannot read the identity report', $b, $app, 'GET',
    $base . '/import-report?sourceCompanyId=' . $coA, null, 403);
$t->check('viewer B removed again', $a, 'DELETE', $base . '/members/' . $b, null, 200);
$t->checkModule('outside user cannot apply into a foreign workspace', $b, $app, 'POST',
    $base . '/import', ['confirmed' => true] + $bound, 404);
$first = $t->checkModule('first bounded batch creates three records', $a, $app, 'POST',
    $base . '/import', ['confirmed' => true, 'limit' => 3] + $bound, 200,
    static fn(array $v): bool => ($v['created'] ?? null) === 3 && ($v['complete'] ?? null) === false
        && ($v['nextOffset'] ?? null) === 3 && ($v['total'] ?? null) === 7
        && count($v['items'] ?? []) === 3
        && array_column($v['items'], 'result') === ['created', 'created', 'created']
        && array_column($v['items'], 'kind') === ['company', 'account', 'account']);
$t->checkModule('retry of an interrupted batch replays without duplicates', $a, $app, 'POST',
    $base . '/import', ['confirmed' => true, 'limit' => 3] + $bound, 200,
    static fn(array $v): bool => ($v['created'] ?? null) === 0 && ($v['replayed'] ?? null) === 3
        && array_column($v['items'], 'destinationId') === array_column($first['items'], 'destinationId')
        && array_column($v['items'], 'result') === ['replayed', 'replayed', 'replayed']);
$t->checkModule('resume continues at the returned offset', $a, $app, 'POST', $base . '/import',
    ['confirmed' => true, 'limit' => 3, 'offset' => 3] + $bound, 200,
    static fn(array $v): bool => ($v['created'] ?? null) === 3 && ($v['nextOffset'] ?? null) === 6
        && ($v['complete'] ?? null) === false);
$t->checkModule('final batch resolves a parent created in an earlier batch', $a, $app, 'POST',
    $base . '/import', ['confirmed' => true, 'limit' => 3, 'offset' => 6] + $bound, 200,
    static fn(array $v): bool => ($v['created'] ?? null) === 1 && ($v['complete'] ?? null) === true
        && ($v['nextOffset'] ?? null) === null);
$t->checkModule('repeated whole replay creates nothing', $a, $app, 'POST',
    $base . '/import', ['confirmed' => true, 'limit' => 100] + $bound, 200,
    static fn(array $v): bool => ($v['created'] ?? null) === 0 && ($v['replayed'] ?? null) === 7
        && ($v['complete'] ?? null) === true);

// Truly parallel plan-bound applies against one fresh source company.
$coP = 'bp-p-' . $tag;
$jsonP = json_encode($catalogFor($coP, 'XP'), JSON_THROW_ON_ERROR);
$planP = $t->checkModule('plan for the parallel source company', $a, $app, 'POST',
    $base . '/mapping-plan', ['exportJson' => $jsonP], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === true && ($v['total'] ?? null) === 7);
$prevP = $t->checkModule('preview for the parallel source company', $a, $app, 'POST',
    $base . '/preview', ['exportJson' => $jsonP], 200);
$boundP = ['exportJson' => $jsonP, 'previewHash' => $prevP['previewHash'],
    'planHash' => $planP['planHash'], 'confirmed' => true, 'limit' => 100];
$nativeIds = static function (array $body, string $key): array {
    $ids = array_map(static fn(array $row): int => (int)$row['id'], $body[$key] ?? []);
    sort($ids);
    return $ids;
};
$raceBefore = [
    'companies' => $nativeIds($t->check('companies before the parallel race', $a, 'GET',
        $base . '/companies', null, 200), 'companies'),
    'accounts' => $nativeIds($t->check('accounts before the parallel race', $a, 'GET',
        $base . '/accounts', null, 200), 'accounts'),
    'contacts' => $nativeIds($t->check('contacts before the parallel race', $a, 'GET',
        $base . '/contacts', null, 200), 'contacts'),
    'categories' => $nativeIds($t->check('categories before the parallel race', $a, 'GET',
        $base . '/categories', null, 200), 'categories'),
];
$parallelReq = ['user' => $a, 'method' => 'POST', 'path' => $base . '/import',
    'data' => $boundP, 'module' => $app];
$parallelOk = true;
$parallelCodes = [];
$typedConflicts = ['import_concurrent_change', 'import_conflict', 'category_code_conflict',
    'account_reference_busy', 'import_mapping_stale'];
$validApply = static fn(array $res): bool => $res['code'] === 200
    && is_array($res['body'] ?? null) && !array_key_exists('unexpected_non_json', $res['body'])
    && is_int($res['body']['created'] ?? null) && is_int($res['body']['replayed'] ?? null)
    && is_bool($res['body']['complete'] ?? null);
$hasCompleted = static function (array $results) use ($validApply): bool {
    foreach ($results as $res) {
        if ($validApply($res) && $res['body']['complete'] === true) { return true; }
    }
    return false;
};
$cleanResponse = static fn(array $res): bool => $validApply($res)
    || ($res['code'] === 409 && in_array($res['body']['error'] ?? null, $typedConflicts, true));
// Deterministic overlap: the harness arms both requests (headers and all but the last body
// byte held open server-side) and only then releases both together, so overlap never depends
// on response codes or timing. Outcome checks are timing-independent invariants: every
// response is 200 or typed 409, and the created counts of the 200s sum to exactly the
// source total, so no record is ever created twice whichever request wins.
$witnessRounds = [];
$otherRoundIds = [];
$barrierApply = static function (array $request, string $label) use ($t): array {
    $run = $t->parallelBarrier($request, $request);
    $t->record($label . ': both requests were armed and their final bytes were sent together '
        . '(overlap itself is not proven)',
        $run['armed'] === 2 && $run['released'] === true && ($run['sent'] ?? 0) === 2
        && count($run['results']) === 2,
        'armed ' . $run['armed'] . ' sent ' . ($run['sent'] ?? 0) . ' released '
        . ($run['released'] ? 'yes' : 'no'));
    return $run['results'];
};
$createdSum = static function (array $results) use ($validApply): int {
    $sum = 0;
    foreach ($results as $res) {
        if ($validApply($res)) { $sum += (int)($res['body']['created'] ?? 0); }
    }
    return $sum;
};
// Negative control: with the barrier never released nothing is applied to a fresh company.
$coC = 'bp-c-' . $tag;
$jsonC = json_encode($catalogFor($coC, 'XC'), JSON_THROW_ON_ERROR);
$planC = $t->checkModule('plan for the unreleased barrier control', $a, $app, 'POST',
    $base . '/mapping-plan', ['exportJson' => $jsonC], 200);
$prevC = $t->checkModule('preview for the unreleased barrier control', $a, $app, 'POST',
    $base . '/preview', ['exportJson' => $jsonC], 200);
$controlReq = ['user' => $a, 'method' => 'POST', 'path' => $base . '/import', 'module' => $app,
    'data' => ['exportJson' => $jsonC, 'previewHash' => $prevC['previewHash'],
        'planHash' => $planC['planHash'], 'confirmed' => true, 'limit' => 100]];
$control = $t->parallelBarrier($controlReq, $controlReq, false);
$t->record('without the barrier release no overlap evidence exists and nothing is applied',
    $control['armed'] === 2 && $control['released'] === false && $control['results'] === [],
    'armed ' . $control['armed']);
$t->checkModule('the unreleased control wrote no mappings', $a, $app, 'GET',
    $base . '/import-report?sourceCompanyId=' . $coC, null, 200,
    static fn(array $v): bool => count($v['items'] ?? []) === 0);
$roundSums = [];
$barrierResults = $barrierApply($parallelReq, 'parallel source company');
foreach ($barrierResults as $res) {
    $parallelCodes[] = $res['code'];
    $parallelOk = $parallelOk && $cleanResponse($res);
}
$roundSums[0] = $createdSum($barrierResults);
$t->record('parallel round 0 pair itself finished the import exactly once',
    $roundSums[0] === 7 && $hasCompleted($barrierResults), 'created sum ' . $roundSums[0]);
$witnessRounds[] = 0;
// Bounded extra rounds, each on a fresh source company with its own plan and preview.
// Identity is verified every round.
for ($round = 1; $round <= 2; ++$round) {
    $coQ = 'bp-q' . $round . '-' . $tag;
    $fixQ = $catalogFor($coQ, 'XQ' . $round);
    $jsonQ = json_encode($fixQ, JSON_THROW_ON_ERROR);
    $planQ = $t->checkModule('plan for parallel round ' . $round, $a, $app, 'POST',
        $base . '/mapping-plan', ['exportJson' => $jsonQ], 200,
        static fn(array $v): bool => ($v['ready'] ?? null) === true && ($v['total'] ?? null) === 7);
    $prevQ = $t->checkModule('preview for parallel round ' . $round, $a, $app, 'POST',
        $base . '/preview', ['exportJson' => $jsonQ], 200);
    $boundQ = ['exportJson' => $jsonQ, 'previewHash' => $prevQ['previewHash'],
        'planHash' => $planQ['planHash'], 'confirmed' => true, 'limit' => 100];
    $contactsQBefore = $nativeIds($t->check('contacts before parallel round ' . $round, $a, 'GET',
        $base . '/contacts', null, 200), 'contacts');
    $categoriesQBefore = $nativeIds($t->check('categories before parallel round ' . $round, $a,
        'GET', $base . '/categories', null, 200), 'categories');
    $reqQ = ['user' => $a, 'method' => 'POST', 'path' => $base . '/import', 'data' => $boundQ,
        'module' => $app];
    $qResults = $barrierApply($reqQ, 'parallel round ' . $round);
    foreach ($qResults as $res) {
        $parallelCodes[] = $res['code'];
        $parallelOk = $parallelOk && $cleanResponse($res);
    }
    $roundSums[$round] = $createdSum($qResults);
    $witnessRounds[] = $round;
    $t->record('parallel round ' . $round . ' pair itself finished the import exactly once',
        $roundSums[$round] === 7 && $hasCompleted($qResults),
        'created sum ' . $roundSums[$round]);
    $replayQ = $t->checkModule('replay after parallel round ' . $round, $a, $app, 'POST',
        $base . '/import', $boundQ, 200, static fn(array $v): bool =>
            ($v['complete'] ?? null) === true
            && ($v['created'] ?? null) === 0 && ($v['replayed'] ?? null) === 7);
    $t->checkModule('second replay after parallel round ' . $round . ' creates nothing', $a, $app,
        'POST', $base . '/import', $boundQ, 200, static fn(array $v): bool =>
            ($v['created'] ?? null) === 0 && ($v['replayed'] ?? null) === 7);
    $reportQ = $t->checkModule('identity report after parallel round ' . $round, $a, $app, 'GET',
        $base . '/import-report?sourceCompanyId=' . $coQ, null, 200);
    $mapQ = [];
    $destQ = [];
    foreach ($reportQ['items'] ?? [] as $i) {
        $otherRoundIds[$i['kind']][] = (int)$i['destinationId'];
        $mapQ[$i['kind'] . ':' . $i['sourceId']] = (int)$i['destinationId'];
        $destQ[] = $i['kind'] . ':' . $i['destinationId'];
    }
    $contactsQ = $t->check('contacts after parallel round ' . $round, $a, 'GET',
        $base . '/contacts', null, 200);
    $categoriesQ = $t->check('categories after parallel round ' . $round, $a, 'GET',
        $base . '/categories', null, 200);
    $contactDelta = array_values(array_diff($nativeIds($contactsQ, 'contacts'), $contactsQBefore));
    $categoryDelta = array_values(array_diff($nativeIds($categoriesQ, 'categories'),
        $categoriesQBefore));
    $accountsQ = $t->check('accounts after parallel round ' . $round, $a, 'GET',
        $base . '/accounts', null, 200);
    $accountRowQ = static function (int $id) use ($accountsQ): ?array {
        foreach ($accountsQ['accounts'] ?? [] as $row) {
            if ((int)$row['id'] === $id) { return $row; }
        }
        return null;
    };
    $accA1 = $accountRowQ($mapQ['account:a-1'] ?? -1);
    $accA2 = $accountRowQ($mapQ['account:a-2'] ?? -1);
    $accountsOkQ = isset($mapQ['account:a-1'], $mapQ['account:a-2'])
        && $mapQ['account:a-1'] !== $mapQ['account:a-2']
        && $accA1 !== null && $accA2 !== null
        && ($accA1['code'] ?? null) === strtoupper('XQ' . $round . 'BK_' . $tag)
        && ($accA2['code'] ?? null) === strtoupper('XQ' . $round . 'CX_' . $tag)
        && ($accA1['active'] ?? null) === true && ($accA2['active'] ?? null) === false;
    $mappedContacts = [$mapQ['contact:c-1'] ?? -1, $mapQ['contact:c-2'] ?? -1];
    $mappedCategories = [$mapQ['category:k-1'] ?? -1, $mapQ['category:k-2'] ?? -1];
    sort($mappedContacts);
    sort($mappedCategories);
    $nameOf = static function (array $listing, string $key, int $id): ?string {
        foreach ($listing[$key] ?? [] as $row) {
            if ((int)$row[ 'id'] === $id) { return $row['name'] ?? null; }
        }
        return null;
    };
    $t->record('parallel round ' . $round . ' mappings are unique, equal the native delta and '
        . 'resolve to their own fixture records',
        count($mapQ) === 7 && count(array_unique($destQ)) === 7 && $accountsOkQ
        && $contactDelta === $mappedContacts && $categoryDelta === $mappedCategories
        && $nameOf($contactsQ, 'contacts', $mapQ['contact:c-1'] ?? -1) === $fixQ['contacts'][0]['name']
        && $nameOf($contactsQ, 'contacts', $mapQ['contact:c-2'] ?? -1) === $fixQ['contacts'][1]['name']
        && $nameOf($categoriesQ, 'categories', $mapQ['category:k-1'] ?? -1) === 'Parent XQ' . $round
        && $nameOf($categoriesQ, 'categories', $mapQ['category:k-2'] ?? -1) === 'Child XQ' . $round,
        'contacts ' . implode(',', $contactDelta) . ' categories ' . implode(',', $categoryDelta));
}
$t->record('parallel plan-bound applies are 200 or typed 409 and never 5xx', $parallelOk,
    'codes ' . implode(',', $parallelCodes));
$t->record('at least one parallel apply succeeded', in_array(200, $parallelCodes, true),
    'codes ' . implode(',', $parallelCodes));
$t->record('barrier-released rounds never created a source record more than once in total',
    count($roundSums) === 3 && max($roundSums) <= 7,
    'rounds ' . implode(',', $witnessRounds) . ' created sums ' . implode(',', $roundSums)
    . ' codes ' . implode(',', $parallelCodes));
$t->checkModule('parallel apply left no duplicate source mappings', $a, $app, 'GET',
    $base . '/import-report?sourceCompanyId=' . $coP, null, 200,
    static function (array $v): bool {
        $keys = [];
        $dest = [];
        foreach ($v['items'] ?? [] as $i) {
            $keys[] = $i['kind'] . ':' . $i['sourceId'];
            $dest[] = $i['kind'] . ':' . $i['destinationId'];
        }
        return count($keys) === 7 && count(array_unique($keys)) === 7
            && count(array_unique($dest)) === 7;
    });
$destMapOf = static function (array $report): array {
    $map = [];
    foreach ($report['items'] ?? [] as $i) {
        $map[$i['kind'] . ':' . $i['sourceId']] = (int)$i['destinationId'];
    }
    ksort($map);
    return $map;
};
$raceReportBefore = $t->checkModule('identity report before the final replay', $a, $app, 'GET',
    $base . '/import-report?sourceCompanyId=' . $coP, null, 200,
    static fn(array $v): bool => count($v['items'] ?? []) === 7);
$t->checkModule('final sequential replay after the race creates nothing', $a, $app, 'POST',
    $base . '/import', $boundP, 200,
    static fn(array $v): bool => ($v['created'] ?? null) === 0 && ($v['replayed'] ?? null) === 7
        && ($v['complete'] ?? null) === true);
// The native catalog delta of the race must be exactly the seven mapped records:
// a losing request may not leave an unmapped destination row behind.
$raceReport = $t->checkModule('identity report for the parallel source company', $a, $app,
    'GET', $base . '/import-report?sourceCompanyId=' . $coP, null, 200,
    static fn(array $v): bool => count($v['items'] ?? []) === 7);
$t->record('replay did not change any source to destination mapping',
    $destMapOf($raceReportBefore) === $destMapOf($raceReport) && count($destMapOf($raceReport)) === 7,
    json_encode([$destMapOf($raceReportBefore), $destMapOf($raceReport)]));
$mappedByKind = [];
$raceListings = [];
foreach ($raceReport['items'] as $i) {
    $mappedByKind[$i['kind']][] = (int)$i['destinationId'];
}
foreach (['company' => ['companies', 1], 'account' => ['accounts', 2],
    'contact' => ['contacts', 2], 'category' => ['categories', 2]] as $kind => [$key, $expected]) {
    $listing = $t->check('native ' . $key . ' after the parallel race', $a, 'GET',
        $base . '/' . $key, null, 200);
    $raceListings[$key] = $listing;
    // Records created by the separate fresh-company rounds are verified in those rounds.
    $excluded = array_merge($raceBefore[$key], $otherRoundIds[$kind] ?? []);
    $delta = array_values(array_diff($nativeIds($listing, $key), $excluded));
    $mapped = $mappedByKind[$kind] ?? [];
    sort($mapped);
    $t->record('parallel race added exactly ' . $expected . ' native ' . $key
        . ' and every one is mapped', count($delta) === $expected && $delta === $mapped
        && count($nativeIds($listing, $key)) === count($excluded) + $expected,
        'delta ' . implode(',', $delta) . ' mapped ' . implode(',', $mapped));
}
// Each reported destination must resolve to its own fixture record, so swapped
// destinations of two same-kind source records are detected.
$raceFix = $catalogFor($coP, 'XP');
$raceDestMap = $destMapOf($raceReport);
$raceRowOf = static function (string $key, int $id) use ($raceListings): ?array {
    foreach ($raceListings[$key][$key] ?? [] as $row) {
        if ((int)$row['id'] === $id) { return $row; }
    }
    return null;
};
$identityOk = true;
$identityDetail = [];
foreach ($raceFix['contacts'] as $fx) {
    $row = $raceRowOf('contacts', $raceDestMap['contact:' . $fx['sourceId']] ?? -1);
    $ok = $row !== null && ($row['name'] ?? null) === $fx['name'] && ($row['kind'] ?? null) === $fx['kind'];
    $identityOk = $identityOk && $ok;
    $identityDetail[] = $fx['sourceId'] . '=' . ($ok ? 'ok' : 'mismatch');
}
foreach ($raceFix['categories'] as $fx) {
    $row = $raceRowOf('categories', $raceDestMap['category:' . $fx['sourceId']] ?? -1);
    $ok = $row !== null && ($row['code'] ?? null) === strtoupper(trim($fx['code'])) && ($row['name'] ?? null) === $fx['name']
        && ($row['kind'] ?? null) === $fx['kind'];
    $identityOk = $identityOk && $ok;
    $identityDetail[] = $fx['sourceId'] . '=' . ($ok ? 'ok' : 'mismatch');
}
foreach ($raceFix['accounts'] as $fx) {
    $row = $raceRowOf('accounts', $raceDestMap['account:' . $fx['sourceId']] ?? -1);
    $ok = $row !== null && ($row['code'] ?? null) === strtoupper(trim($fx['code']))
        && ($row['active'] ?? null) === $fx['enabled'];
    $identityOk = $identityOk && $ok;
    $identityDetail[] = $fx['sourceId'] . '=' . ($ok ? 'ok' : 'mismatch');
}
$t->record('parallel race destinations resolve to their own fixture records', $identityOk,
    implode(',', $identityDetail));
$changedA = $fixA;
$changedA['contacts'][0]['name'] = 'Changed after the plan';
$changedJson = json_encode($changedA, JSON_THROW_ON_ERROR);
$t->checkModule('changed source against the confirmed preview hash is rejected', $a, $app,
    'POST', $base . '/import', ['exportJson' => $changedJson, 'confirmed' => true] + $bound, 409);
$changedPreview = $t->checkModule('preview of the changed source', $a, $app, 'POST',
    $base . '/preview', ['exportJson' => $changedJson], 200);
$t->checkModule('a changed mapped record is a conflict even under old plan evidence', $a, $app,
    'POST', $base . '/import', ['exportJson' => $changedJson, 'confirmed' => true,
        'previewHash' => $changedPreview['previewHash'], 'planHash' => $planA['planHash']], 409);
$t->checkModule('multi-company: second source company imports under its own plan', $a, $app,
    'POST', $base . '/import', ['exportJson' => $jsonB, 'confirmed' => true, 'limit' => 100,
        'previewHash' => $t->checkModule('preview for source company B', $a, $app, 'POST',
            $base . '/preview', ['exportJson' => $jsonB], 200)['previewHash'],
        'planHash' => $t->checkModule('plan for source company B', $a, $app, 'POST',
            $base . '/mapping-plan', ['exportJson' => $jsonB], 200)['planHash']], 200,
    static fn(array $v): bool => ($v['created'] ?? null) === 7 && ($v['complete'] ?? null) === true);

$reportA = $t->checkModule('identity report for company A', $a, $app, 'GET',
    $base . '/import-report?sourceCompanyId=' . $coA, null, 200,
    static function (array $v): bool {
        $by = [];
        foreach ($v['items'] ?? [] as $i) { $by[$i['kind'] . ':' . $i['sourceId']] = $i; }
        return count($by) === 7 && ($v['readOnly'] ?? null) === true
            && ($v['journalsCreated'] ?? null) === false
            && ($v['kinds']['category']['targetPresent'] ?? null) === 2
            && $by['category:k-2']['parent']['status'] === 'verified'
            && $by['category:k-2']['parent']['sourceId'] === 'k-1'
            && $by['category:k-1']['parent']['status'] === 'none'
            && $by['account:a-1']['snapshotPresent'] === true
            && $by['account:a-1']['active'] === true && $by['account:a-2']['active'] === false
            && count(array_filter($by, static fn(array $i): bool => !$i['targetPresent'])) === 0
            && array_column($v['unresolvedResources'], 'resource') === ['journal_entries',
                'documents', 'settlements', 'workforce', 'fiscal_artifacts']
            && count(array_filter($v['unresolvedResources'], static fn(array $r): bool =>
                $r['state'] === 'unresolved')) === 5;
    });
$reportB = $t->checkModule('identity report for company B is scoped independently', $a, $app,
    'GET', $base . '/import-report?sourceCompanyId=' . $coB, null, 200,
    static fn(array $v): bool => count($v['items'] ?? []) === 7);
$disjoint = true;
foreach (['company', 'account', 'contact', 'category'] as $kind) {
    $idsA = [];
    $idsB = [];
    foreach ($reportA['items'] as $i) { if ($i['kind'] === $kind) { $idsA[] = $i['destinationId']; } }
    foreach ($reportB['items'] as $i) { if ($i['kind'] === $kind) { $idsB[] = $i['destinationId']; } }
    $disjoint = $disjoint && $idsA !== [] && array_intersect($idsA, $idsB) === [];
}
$t->check('source companies map to disjoint destination identities per kind', $a, 'GET',
    $base . '/contacts', null, 200, static fn(array $v): bool => $disjoint);
$t->checkModule('report cursor is validated', $a, $app, 'GET',
    $base . '/import-report?sourceCompanyId=' . $coA . '&afterId=-1', null, 422);

$t->check('native contacts list the imported rows', $a, 'GET', $base . '/contacts', null, 200,
    static function (array $v) use ($reportA): bool {
        $ids = [];
        foreach ($reportA['items'] as $i) { if ($i['kind'] === 'contact') { $ids[] = $i['destinationId']; } }
        $rows = array_filter($v['contacts'], static fn(array $c): bool => in_array((int)$c['id'], $ids, true));
        $names = array_column($rows, 'name');
        sort($names);
        return count($rows) === 2 && $names === ['Synthetic XA customer', 'Synthetic XA vendor'];
    });
$t->check('native accounts list keeps original archive semantics and no balance', $a, 'GET',
    $base . '/accounts', null, 200, static function (array $v) use ($reportA, $tag): bool {
        $byCode = [];
        foreach ($v['accounts'] as $acc) { $byCode[$acc['code']] = $acc; }
        $bank = $byCode['XABK_' . strtoupper($tag)] ?? $byCode['XABK_' . $tag] ?? null;
        $cash = $byCode['XACX_' . strtoupper($tag)] ?? $byCode['XACX_' . $tag] ?? null;
        return $bank !== null && $cash !== null && $bank['active'] === true
            && $cash['active'] === false && (int)$bank['balance_minor'] === 0
            && (int)$cash['balance_minor'] === 0;
    });
$t->check('native categories keep the parent relation', $a, 'GET', $base . '/categories', null,
    200, static function (array $v) use ($reportA, $tag): bool {
        $map = [];
        foreach ($reportA['items'] as $i) { if ($i['kind'] === 'category') { $map[$i['sourceId']] = $i['destinationId']; } }
        $rows = [];
        foreach ($v['categories'] as $c) { $rows[(int)$c['id']] = $c; }
        return isset($rows[$map['k-1']], $rows[$map['k-2']])
            && $rows[$map['k-2']]['parent_id'] === $map['k-1']
            && $rows[$map['k-1']]['parent_id'] === null
            && strtoupper((string)$rows[$map['k-1']]['code']) === strtoupper('XAPA_' . $tag)
            && strtoupper((string)$rows[$map['k-2']]['code']) === strtoupper('XACH_' . $tag)
            && $rows[$map['k-1']]['name'] === 'Parent XA' && $rows[$map['k-2']]['name'] === 'Child XA'
            && $rows[$map['k-1']]['kind'] === 'income' && $rows[$map['k-2']]['kind'] === 'income';
    });
$t->check('plan-bound apply created no journal entries', $a, 'GET', $base . '/journals',
    null, 200, static fn(array $v): bool => $v === $journalsPre);
$t->check('native account list matches the identity report ids and archive state', $a, 'GET',
    $base . '/accounts', null, 200, static function (array $v) use ($reportA, $tag): bool {
        $rows = [];
        foreach ($v['accounts'] as $acc) { $rows[(int)$acc['id']] = $acc; }
        $codes = ['a-1' => 'XABK_' . $tag, 'a-2' => 'XACX_' . $tag];
        $seen = 0;
        foreach ($reportA['items'] as $i) {
            if ($i['kind'] !== 'account') { continue; }
            $row = $rows[(int)$i['destinationId']] ?? null;
            if ($row === null || $row['active'] !== $i['active']
                || strtoupper((string)($row['code'] ?? '')) !== strtoupper($codes[$i['sourceId']] ?? '')) {
                return false;
            }
            ++$seen;
        }
        return $seen === 2;
    });
$t->check('native category list matches the identity report parent relation', $a, 'GET',
    $base . '/categories', null, 200, static function (array $v) use ($reportA, $fixA): bool {
        $rows = [];
        foreach ($v['categories'] as $c) { $rows[(int)$c['id']] = $c; }
        $fixById = [];
        foreach ($fixA['categories'] as $fc) { $fixById[$fc['sourceId']] = $fc; }
        $seen = 0;
        foreach ($reportA['items'] as $i) {
            if ($i['kind'] !== 'category') { continue; }
            $row = $rows[(int)$i['destinationId']] ?? null;
            $parent = $i['parent']['destinationId'] ?? null;
            $fx = $fixById[$i['sourceId']] ?? null;
            if ($row === null || $fx === null || ($row['parent_id'] ?? null) !== $parent
                || ($row['code'] ?? null) !== strtoupper(trim($fx['code']))
                || ($row['name'] ?? null) !== $fx['name']) { return false; }
            ++$seen;
        }
        return $seen === 2;
    });
$t->check('native contact list holds exactly the reported contacts once', $a, 'GET',
    $base . '/contacts', null, 200, static function (array $v) use ($reportA): bool {
        $ids = array_map(static fn(array $c): int => (int)$c['id'], $v['contacts']);
        $counts = array_count_values($ids);
        foreach ($reportA['items'] as $i) {
            if ($i['kind'] === 'contact' && ($counts[(int)$i['destinationId']] ?? 0) !== 1) {
                return false;
            }
        }
        return true;
    });
$t->check('viewer B granted read-only access for native catalog checks', $a, 'POST',
    $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$viewerKinds = ['contacts' => 'contact', 'accounts' => 'account', 'categories' => 'category'];
foreach ($viewerKinds as $catalog => $kind) {
    $t->check('viewer can read native ' . $catalog . ' after import', $b, 'GET',
        $base . '/' . $catalog, null, 200, static function (array $v) use ($reportA, $catalog, $kind): bool {
            $have = array_map(static fn(array $r): int => (int)$r['id'], $v[$catalog] ?? []);
            $want = [];
            foreach ($reportA['items'] as $i) {
                if ($i['kind'] === $kind) { $want[] = (int)$i['destinationId']; }
            }
            return $want !== [] && array_diff($want, $have) === [];
        });
}
$t->check('viewer cannot create a category after import', $b, 'POST', $base . '/categories',
    ['code' => 'VWR_' . $tag, 'name' => 'Viewer denied', 'kind' => 'income'], 403);
$t->check('viewer B removed after native catalog checks', $a, 'DELETE', $base . '/members/' . $b,
    null, 200);

// Stale conflicting plan: the apply recomputes the plan, so a destination conflict that
// appeared after the plan is rejected at preflight before any write (rollback of a
// write-loop failure is covered by the deterministic in-process interruption below).
$coI = 'bp-i-' . $tag;
$interruptFixture = static fn(string $code): array => [
    'format' => 'librefinance.normalized.v1',
    'source' => ['system' => 'generic', 'companyId' => $coI],
    'contacts' => [
        ['sourceId' => 'ic-1', 'name' => 'Synthetic interrupt one ' . $tag, 'kind' => 'customer',
            'email' => null, 'taxId' => null],
        ['sourceId' => 'ic-2', 'name' => 'Synthetic interrupt two ' . $tag, 'kind' => 'vendor',
            'email' => null, 'taxId' => null]],
    'categories' => [['sourceId' => 'ik-1', 'code' => $code, 'name' => 'Interrupt category',
        'kind' => 'income', 'parentSourceId' => null, 'accountCode' => null]]];
$collide = 'ICOLL_' . $tag;
$interruptJson = json_encode($interruptFixture($collide), JSON_THROW_ON_ERROR);
$interruptPlan = $t->checkModule('plan for the interrupted source', $a, $app, 'POST',
    $base . '/mapping-plan', ['exportJson' => $interruptJson], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === true);
$interruptPreview = $t->checkModule('preview for the interrupted source', $a, $app, 'POST',
    $base . '/preview', ['exportJson' => $interruptJson], 200);
$t->check('unrelated category takes the code after the plan', $a, 'POST', $base . '/categories',
    ['code' => $collide, 'name' => 'Synthetic unrelated holder', 'kind' => 'income'], 201);
$contactsMid = $t->check('contacts before the interrupted apply', $a, 'GET', $base . '/contacts',
    null, 200);
$accountsMid = $t->check('accounts before the interrupted apply', $a, 'GET', $base . '/accounts',
    null, 200);
$categoriesMid = $t->check('categories before the interrupted apply', $a, 'GET',
    $base . '/categories', null, 200);
$journalsMid = $t->check('journals before the interrupted apply', $a, 'GET', $base . '/journals',
    null, 200);
$t->checkModule('apply with a stale conflicting plan is rejected before any write', $a, $app, 'POST',
    $base . '/import', ['exportJson' => $interruptJson, 'previewHash' => $interruptPreview['previewHash'],
        'planHash' => $interruptPlan['planHash'], 'confirmed' => true, 'limit' => 100], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'import_mapping_stale');
$t->checkModule('no mapping remains after the rolled back batch', $a, $app, 'GET',
    $base . '/import-report?sourceCompanyId=' . $coI, null, 200,
    static fn(array $v): bool => ($v['items'] ?? null) === []);
$t->check('no partial contacts remain after the preflight rejection and unrelated contacts are unchanged', $a, 'GET',
    $base . '/contacts', null, 200, static fn(array $v): bool => $v === $contactsMid);
$t->check('unrelated accounts are unchanged', $a, 'GET', $base . '/accounts', null, 200,
    static fn(array $v): bool => $v === $accountsMid);
$t->check('unrelated categories are unchanged', $a, 'GET', $base . '/categories', null, 200,
    static fn(array $v): bool => $v === $categoriesMid);
$t->check('rolled back batch created no journals', $a, 'GET', $base . '/journals', null, 200,
    static fn(array $v): bool => $v === $journalsMid);
$retryJson = json_encode($interruptFixture('IOK_' . $tag), JSON_THROW_ON_ERROR);
$retryPlan = $t->checkModule('plan after the conflict is removed from the source', $a, $app, 'POST',
    $base . '/mapping-plan', ['exportJson' => $retryJson], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === true);
$retryPreview = $t->checkModule('preview after the conflict is removed', $a, $app, 'POST',
    $base . '/preview', ['exportJson' => $retryJson], 200);
$retryBody = ['exportJson' => $retryJson, 'previewHash' => $retryPreview['previewHash'],
    'planHash' => $retryPlan['planHash'], 'confirmed' => true, 'limit' => 100];
$t->checkModule('retry creates each record exactly once', $a, $app, 'POST', $base . '/import',
    $retryBody, 200, static fn(array $v): bool => ($v['created'] ?? null) === 3
        && ($v['complete'] ?? null) === true);
$t->checkModule('second retry replays without duplicates', $a, $app, 'POST', $base . '/import',
    $retryBody, 200, static fn(array $v): bool => ($v['created'] ?? null) === 0
        && ($v['replayed'] ?? null) === 3);
$t->check('retry added exactly two contacts and one category', $a, 'GET', $base . '/contacts',
    null, 200, static fn(array $v): bool => count($v['contacts']) === count($contactsMid['contacts']) + 2);
$t->check('retry added exactly one category and kept the unrelated holder', $a, 'GET',
    $base . '/categories', null, 200, static fn(array $v): bool =>
        count($v['categories']) === count($categoriesMid['categories']) + 1);
// Deterministic write-loop interruption. The preflight recheck cannot be made to pass
// and then fail through HTTP, so the real ImportService runs in-process over a
// delegating IDBConnection (generated from the interface by reflection, test-only, no
// production seam). It behaves exactly like the real connection until both source
// contacts exist in the open transaction; the next ImportService query then throws.
// The first contact is already mapped and audited and the second is inserted, so only
// a working rollBack() leaves nothing behind.
$coT = 'bp-t-' . $tag;
$txCode = 'TXOK_' . $tag;
$txJson = json_encode([
    'format' => 'librefinance.normalized.v1',
    'source' => ['system' => 'generic', 'companyId' => $coT],
    'contacts' => [
        ['sourceId' => 'tx-1', 'name' => 'Synthetic tx one ' . $tag, 'kind' => 'customer',
            'email' => null, 'taxId' => null],
        ['sourceId' => 'tx-2', 'name' => 'Synthetic tx two ' . $tag, 'kind' => 'vendor',
            'email' => null, 'taxId' => null]],
    'categories' => [['sourceId' => 'tk-1', 'code' => $txCode, 'name' => 'Tx category',
        'kind' => 'income', 'parentSourceId' => null, 'accountCode' => null]]],
    JSON_THROW_ON_ERROR);
$txPlan = $t->checkModule('plan for the write-loop interruption', $a, $app, 'POST',
    $base . '/mapping-plan', ['exportJson' => $txJson], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === true);
$txPreview = $t->checkModule('preview for the write-loop interruption', $a, $app, 'POST',
    $base . '/preview', ['exportJson' => $txJson], 200);
$txContacts = $t->check('contacts before the write-loop interruption', $a, 'GET',
    $base . '/contacts', null, 200);
$txAccounts = $t->check('accounts before the write-loop interruption', $a, 'GET',
    $base . '/accounts', null, 200);
$txCategories = $t->check('categories before the write-loop interruption', $a, 'GET',
    $base . '/categories', null, 200);
$txJournals = $t->check('journals before the write-loop interruption', $a, 'GET',
    $base . '/journals', null, 200);
$txAudit = static function () use ($scaleDb, $coT): int {
    $q = $scaleDb->getQueryBuilder();
    $q->select($q->func()->count('*', 'n'))->from('lfm_audit')
        ->where($q->expr()->eq('source_company_id', $q->createNamedParameter($coT)));
    return (int)$q->executeQuery()->fetchOne();
};
$txAuditBefore = $txAudit();
$txGenerate = static function (): string {
    $typeStr = static function (?\ReflectionType $ty) use (&$typeStr): string {
        if ($ty === null) { return ''; }
        if ($ty instanceof \ReflectionNamedType) {
            $n = $ty->getName();
            $n = $n === 'self' ? '\\OCP\\IDBConnection'
                : ($ty->isBuiltin() || $n === 'static' ? $n : '\\' . $n);
            return ($ty->allowsNull() && !in_array($n, ['mixed', 'null'], true) ? '?' : '') . $n;
        }
        return implode($ty instanceof \ReflectionUnionType ? '|' : '&',
            array_map($typeStr, $ty->getTypes()));
    };
    $code = '';
    foreach ((new \ReflectionClass(\OCP\IDBConnection::class))->getMethods() as $m) {
        if ($m->isStatic()) { continue; }
        $params = [];
        $args = [];
        foreach ($m->getParameters() as $p) {
            $type = $typeStr($p->getType());
            $decl = ($type !== '' ? $type . ' ' : '') . ($p->isPassedByReference() ? '&' : '')
                . ($p->isVariadic() ? '...' : '') . '$' . $p->getName();
            if ($p->isDefaultValueAvailable()) {
                $decl .= ' = ' . var_export($p->getDefaultValue(), true);
            }
            $params[] = $decl;
            $args[] = ($p->isVariadic() ? '...' : '') . '$' . $p->getName();
        }
        $ret = $typeStr($m->getReturnType());
        $call = '$this->inner->' . $m->getName() . '(' . implode(', ', $args) . ');';
        $body = ($m->getName() === 'getQueryBuilder' ? '($this->trip)(); ' : '')
            . ($ret === 'void' ? $call : 'return ' . $call);
        $code .= 'public function ' . ($m->returnsReference() ? '&' : '') . $m->getName()
            . '(' . implode(', ', $params) . ')' . ($ret !== '' ? ': ' . $ret : '')
            . ' { ' . $body . ' }' . "\n";
    }
    $class = 'LfmTxInterruptDb' . bin2hex(random_bytes(4));
    eval('final class ' . $class . ' implements \\OCP\\IDBConnection { '
        . 'public function __construct(private \\OCP\\IDBConnection $inner, '
        . 'private \\Closure $trip) {} ' . $code . '}');
    return $class;
};
$txName = 'Synthetic tx two ' . $tag;
$txTrip = static function () use ($scaleDb, $spaceId, $txName): void {
    $q = $scaleDb->getQueryBuilder();
    $q->select('id')->from('lf_contacts')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId)))
        ->andWhere($q->expr()->eq('name', $q->createNamedParameter($txName)));
    if ($q->executeQuery()->fetchOne() !== false) {
        throw new \RuntimeException('synthetic write-loop interruption');
    }
};
$txClass = $txGenerate();
$txDb = new $txClass($scaleDb, $txTrip);
$txSession = \OC::$server->get(\OCP\IUserSession::class);
$txSession->setUser(\OC::$server->get(\OCP\IUserManager::class)->get($a));
$txService = new \OCA\LibreFinance\Service\ImportService(
    \OC::$server->get(\OCA\LibreFinance\PublicAPI\FinanceApi::class), $txDb, $txSession,
    \OC::$server->get(\OCP\Security\ICrypto::class));
$txThrown = null;
try {
    $txService->apply($spaceId, $txJson, $txPreview['previewHash'], true, $txPlan['planHash'],
        0, '', 100, 0);
} catch (\Throwable $e) {
    $txThrown = $e;
}
$txInjected = false;
for ($txErr = $txThrown; $txErr !== null; $txErr = $txErr->getPrevious()) {
    if ($txErr->getMessage() === 'synthetic write-loop interruption') {
        $txInjected = true;
        break;
    }
}
$t->record('write-loop failure after the contacts were written aborts the apply',
    $txInjected, $txThrown === null ? 'no exception'
        : get_class($txThrown) . ': ' . $txThrown->getMessage());
$t->check('rollback left no partial contacts', $a, 'GET', $base . '/contacts', null, 200,
    static fn(array $v): bool => $v === $txContacts);
$t->check('rollback left accounts unchanged', $a, 'GET', $base . '/accounts', null, 200,
    static fn(array $v): bool => $v === $txAccounts);
$t->check('rollback left categories unchanged', $a, 'GET', $base . '/categories', null, 200,
    static fn(array $v): bool => $v === $txCategories);
$t->check('rollback created no journals', $a, 'GET', $base . '/journals', null, 200,
    static fn(array $v): bool => $v === $txJournals);
$t->checkModule('rollback left no source mapping', $a, $app, 'GET',
    $base . '/import-report?sourceCompanyId=' . $coT, null, 200,
    static fn(array $v): bool => ($v['items'] ?? null) === []);
$t->record('rollback left no audit evidence for the source', $txAudit() === $txAuditBefore,
    'audit rows ' . $txAuditBefore . ' -> ' . $txAudit());
$txBody = ['exportJson' => $txJson, 'previewHash' => $txPreview['previewHash'],
    'planHash' => $txPlan['planHash'], 'confirmed' => true, 'limit' => 100];
$t->checkModule('retry through the real service creates each record exactly once', $a, $app,
    'POST', $base . '/import', $txBody, 200, static fn(array $v): bool =>
        ($v['created'] ?? null) === 3 && ($v['complete'] ?? null) === true);
$t->checkModule('replay after the interrupted run creates nothing new', $a, $app, 'POST',
    $base . '/import', $txBody, 200, static fn(array $v): bool =>
        ($v['created'] ?? null) === 0 && ($v['replayed'] ?? null) === 3);
$t->check('interrupted run plus retry added exactly two contacts', $a, 'GET', $base . '/contacts',
    null, 200, static fn(array $v): bool =>
        count($v['contacts']) === count($txContacts['contacts']) + 2);
$t->check('interrupted run plus retry added exactly one category', $a, 'GET',
    $base . '/categories', null, 200, static fn(array $v): bool =>
        count($v['categories']) === count($txCategories['categories']) + 1);
// Concurrent category-code holder: a plan-bound apply races an unrelated category
// create that takes the same code. This asserts the no-partial-state and no-5xx
// invariant under real concurrency only; rollback of a write-loop failure is proven
// deterministically above. A losing apply may legitimately be any typed 409
// (import_conflict, import_mapping_stale, account_reference_busy, category_code_conflict,
// import_concurrent_change on SQLite lock contention).
$raceWins = 0;
$raceLosses = 0;
for ($round = 0; $round < 6; ++$round) {
    $coR = 'bp-r' . $round . '-' . $tag;
    $raceCode = 'RC' . $round . '_' . $tag;
    $raceJson = json_encode([
        'format' => 'librefinance.normalized.v1',
        'source' => ['system' => 'generic', 'companyId' => $coR],
        'contacts' => [
            ['sourceId' => 'rc-1', 'name' => 'Synthetic race one ' . $round . ' ' . $tag,
                'kind' => 'customer', 'email' => null, 'taxId' => null],
            ['sourceId' => 'rc-2', 'name' => 'Synthetic race two ' . $round . ' ' . $tag,
                'kind' => 'vendor', 'email' => null, 'taxId' => null]],
        'categories' => [['sourceId' => 'rk-1', 'code' => $raceCode, 'name' => 'Race category',
            'kind' => 'income', 'parentSourceId' => null, 'accountCode' => null]]],
        JSON_THROW_ON_ERROR);
    $racePlan = $t->checkModule('plan for race round ' . $round, $a, $app, 'POST',
        $base . '/mapping-plan', ['exportJson' => $raceJson], 200,
        static fn(array $v): bool => ($v['ready'] ?? null) === true);
    $racePreview = $t->checkModule('preview for race round ' . $round, $a, $app, 'POST',
        $base . '/preview', ['exportJson' => $raceJson], 200);
    $contactsRace = $t->check('contacts before race round ' . $round, $a, 'GET',
        $base . '/contacts', null, 200);
    $categoriesRace = $t->check('categories before race round ' . $round, $a, 'GET',
        $base . '/categories', null, 200);
    $journalsRace = $t->check('journals before race round ' . $round, $a, 'GET',
        $base . '/journals', null, 200);
    [$applyRes, $holdRes] = $t->parallel(
        ['user' => $a, 'method' => 'POST', 'path' => $base . '/import', 'module' => $app,
            'data' => ['exportJson' => $raceJson, 'previewHash' => $racePreview['previewHash'],
                'planHash' => $racePlan['planHash'], 'confirmed' => true, 'limit' => 100]],
        ['user' => $a, 'method' => 'POST', 'path' => $base . '/categories', 'module' => null,
            'data' => ['code' => $raceCode, 'name' => 'Synthetic racing holder', 'kind' => 'income']]);
    $t->record('race round ' . $round . ' never answers 5xx', $applyRes['code'] < 500
        && $holdRes['code'] < 500, 'codes ' . $applyRes['code'] . ',' . $holdRes['code']);
    $raceReportR = $t->checkModule('identity report after race round ' . $round, $a, $app,
        'GET', $base . '/import-report?sourceCompanyId=' . $coR, null, 200);
    $contactsAfterR = $t->check('contacts after race round ' . $round, $a, 'GET',
        $base . '/contacts', null, 200);
    $categoriesAfterR = $t->check('categories after race round ' . $round, $a, 'GET',
        $base . '/categories', null, 200);
    $contactDeltaR = array_values(array_diff($nativeIds($contactsAfterR, 'contacts'),
        $nativeIds($contactsRace, 'contacts')));
    $categoryDeltaR = array_values(array_diff($nativeIds($categoriesAfterR, 'categories'),
        $nativeIds($categoriesRace, 'categories')));
    $reportContactsR = [];
    $reportCategoriesR = [];
    foreach ($raceReportR['items'] ?? [] as $i) {
        if ($i['kind'] === 'contact') { $reportContactsR[] = (int)$i['destinationId']; }
        if ($i['kind'] === 'category') { $reportCategoriesR[] = (int)$i['destinationId']; }
    }
    sort($reportContactsR);
    sort($reportCategoriesR);
    if ($applyRes['code'] === 200) {
        ++$raceWins;
        $roundOk = ($applyRes['body']['created'] ?? null) === 3 && $holdRes['code'] === 409
            && ($holdRes['body']['error'] ?? null) === 'category_code_conflict'
            && count($raceReportR['items'] ?? []) === 3
            && count($reportContactsR) === 2 && $contactDeltaR === $reportContactsR
            && count($reportCategoriesR) === 1 && $categoryDeltaR === $reportCategoriesR;
        $t->record('race round ' . $round . ' winning apply left the category taken exactly once '
            . 'and every native row is mapped', $roundOk, 'codes ' . $applyRes['code'] . ','
            . $holdRes['code'] . ' contacts ' . implode(',', $contactDeltaR) . '/'
            . implode(',', $reportContactsR) . ' categories ' . implode(',', $categoryDeltaR)
            . '/' . implode(',', $reportCategoriesR));
    } else {
        ++$raceLosses;
        $roundOk = $applyRes['code'] === 409 && $holdRes['code'] === 201
            && in_array($applyRes['body']['error'] ?? null, ['import_conflict', 'import_preview_changed',
                'import_mapping_stale', 'account_reference_busy', 'category_code_conflict',
                'import_concurrent_change'], true)
            && ($raceReportR['items'] ?? null) === []
            && $contactDeltaR === [] && $categoryDeltaR === [(int)($holdRes['body']['id'] ?? -1)];
        $t->record('race round ' . $round . ' losing apply is a typed 409, mapped nothing and '
            . 'left only the holder category', $roundOk, 'codes ' . $applyRes['code'] . ','
            . $holdRes['code'] . ' contacts ' . implode(',', $contactDeltaR) . ' categories '
            . implode(',', $categoryDeltaR));
        $t->check('race round ' . $round . ' left no partial contacts', $a, 'GET',
            $base . '/contacts', null, 200, static fn(array $v): bool => $v === $contactsRace);
    }
    $raceRoundsOk = ($raceRoundsOk ?? true) && $roundOk;
    $t->check('race round ' . $round . ' added exactly one category', $a, 'GET',
        $base . '/categories', null, 200, static fn(array $v): bool =>
            count($v['categories']) === count($categoriesRace['categories']) + 1);
    $t->check('race round ' . $round . ' created no journals', $a, 'GET', $base . '/journals',
        null, 200, static fn(array $v): bool => $v === $journalsRace);
}
// Sequential execution can also produce either outcome, so these rounds make no claim
// of proven overlap; they assert identity and atomicity for whichever outcome occurred.
$t->record('every race round kept native rows, mappings and the holder consistent',
    $raceRoundsOk === true && $raceWins + $raceLosses === 6,
    'apply won ' . $raceWins . ', lost ' . $raceLosses);
// Review hardening: offsets cannot skip records, drift must be explained by the
// plan's own writes, a selected company is not a duplicate create, and depth is
// validated before the first batch commits.
$hardCo = 'hd-' . $tag;
$hardContacts = [];
foreach ([1, 2, 3] as $n) {
    $hardContacts[] = ['sourceId' => 'hc-' . $n, 'name' => 'Synthetic hardening contact ' . $n . ' ' . $tag,
        'kind' => 'customer', 'email' => null, 'taxId' => null];
}
$hard = ['format' => 'librefinance.normalized.v1',
    'source' => ['system' => 'generic', 'companyId' => $hardCo],
    'contacts' => $hardContacts, 'categories' => []];
$hardJson = json_encode($hard, JSON_THROW_ON_ERROR);
$hardPlan = $t->checkModule('plan for the hardening source', $a, $app, 'POST',
    $base . '/mapping-plan', ['exportJson' => $hardJson], 200);
$hardPreview = $t->checkModule('preview for the hardening source', $a, $app, 'POST',
    $base . '/preview', ['exportJson' => $hardJson], 200);
$hardBound = ['exportJson' => $hardJson, 'previewHash' => $hardPreview['previewHash'],
    'planHash' => $hardPlan['planHash'], 'confirmed' => true];
$t->checkModule('offset at the end of a fresh plan cannot fake completion', $a, $app, 'POST',
    $base . '/import', ['offset' => 3] + $hardBound, 422);
$t->checkModule('offset that skips unprocessed records is rejected', $a, $app, 'POST',
    $base . '/import', ['offset' => 1] + $hardBound, 422);
$t->checkModule('first hardening batch applies one contact', $a, $app, 'POST',
    $base . '/import', ['limit' => 1] + $hardBound, 200,
    static fn(array $v): bool => ($v['created'] ?? null) === 1 && ($v['nextOffset'] ?? null) === 1);
$hardOther = $hard;
$hardOther['contacts'] = [$hardContacts[1]];
$hardOtherJson = json_encode($hardOther, JSON_THROW_ON_ERROR);
$hardOtherPreview = $t->checkModule('independent import of the second contact', $a, $app,
    'POST', $base . '/preview', ['exportJson' => $hardOtherJson], 200);
$t->checkModule('unbound import maps the second contact', $a, $app, 'POST', $base . '/import',
    ['exportJson' => $hardOtherJson, 'previewHash' => $hardOtherPreview['previewHash'],
        'confirmed' => true], 200, static fn(array $v): bool => ($v['created'] ?? null) === 1);
$t->checkModule('unrelated mapping drift makes the resumed plan stale', $a, $app, 'POST',
    $base . '/import', ['limit' => 5, 'offset' => 1] + $hardBound, 409);
$t->checkModule('third contact was not created under the stale plan', $a, $app, 'GET',
    $base . '/import-report?sourceCompanyId=' . $hardCo, null, 200,
    static fn(array $v): bool => count($v['items'] ?? []) === 2);

$taxCo1 = 'tx1-' . $tag;
$taxCo2 = 'tx2-' . $tag;
$taxId = '12' . substr(preg_replace('/\D/', '', hash('sha256', $tag)) . '00000000000000', 0, 10) . '95';
$taxFixture = static fn(string $co, array $contacts): array => [
    'format' => 'librefinance.normalized.v1', 'source' => ['system' => 'generic', 'companyId' => $co],
    'company' => ['sourceId' => $co, 'legalName' => 'Synthetic tax company ' . $co, 'country' => 'BR',
        'taxId' => $taxId, 'tradeName' => null, 'municipalRegistration' => null,
        'stateRegistration' => null],
    'contacts' => $contacts, 'categories' => []];
$tax1 = json_encode($taxFixture($taxCo1, []), JSON_THROW_ON_ERROR);
$tax1Preview = $t->checkModule('preview of the tax identity company', $a, $app, 'POST',
    $base . '/preview', ['exportJson' => $tax1], 200);
$t->checkModule('tax identity company imported', $a, $app, 'POST', $base . '/import',
    ['exportJson' => $tax1, 'previewHash' => $tax1Preview['previewHash'], 'confirmed' => true],
    200, static fn(array $v): bool => ($v['created'] ?? null) === 1);
$tax1Plan = $t->checkModule('plan of the first tax company exposes its destination', $a, $app,
    'POST', $base . '/mapping-plan', ['exportJson' => $tax1], 200);
$selectedCompany = (int)$tax1Plan['records'][0]['destinationId'];
$tax2 = json_encode($taxFixture($taxCo2, [['sourceId' => 'tc-1', 'name' => 'Synthetic tax contact ' . $tag,
    'kind' => 'vendor', 'email' => null, 'taxId' => null]]), JSON_THROW_ON_ERROR);
$t->checkModule('unselected create with the same tax ID stays a conflict', $a, $app, 'POST',
    $base . '/mapping-plan', ['exportJson' => $tax2], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === false
        && ($v['records'][0]['reasons'] ?? null) === ['company_tax_id_in_use']);
$tax2Plan = $t->checkModule('selected destination company is not a duplicate create', $a, $app,
    'POST', $base . '/mapping-plan', ['exportJson' => $tax2,
        'destinationCompanyId' => $selectedCompany], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === true
        && ($v['records'][0]['state'] ?? null) === 'create_candidate'
        && ($v['records'][0]['disposition'] ?? null) === 'skip_destination_company_selected'
        && ($v['records'][0]['destinationId'] ?? null) === $selectedCompany
        && array_key_exists('disposition', $v['records'][1] ?? [])
        && $v['records'][1]['disposition'] === null);
$plainCompany = $taxFixture('tx3-' . $tag, []);
$plainCompany['company']['taxId'] = null;
$t->checkModule('without a selection the source company stays a plain create', $a, $app,
    'POST', $base . '/mapping-plan', ['exportJson' => json_encode($plainCompany,
        JSON_THROW_ON_ERROR)], 200, static fn(array $v): bool => ($v['ready'] ?? null) === true
        && array_key_exists('disposition', $v['records'][0] ?? [])
        && $v['records'][0]['disposition'] === null
        && array_key_exists('destinationId', $v['records'][0])
        && $v['records'][0]['destinationId'] === null);
$tax2Preview = $t->checkModule('preview of the selected-company source', $a, $app, 'POST',
    $base . '/preview', ['exportJson' => $tax2], 200);
$t->checkModule('selected company is skipped and the catalog still imports', $a, $app, 'POST',
    $base . '/import', ['exportJson' => $tax2, 'previewHash' => $tax2Preview['previewHash'],
        'planHash' => $tax2Plan['planHash'], 'destinationCompanyId' => $selectedCompany,
        'confirmed' => true], 200, static fn(array $v): bool => ($v['created'] ?? null) === 1
        && ($v['skipped'] ?? null) === 1 && ($v['complete'] ?? null) === true
        && ($v['items'][0]['reason'] ?? null) === 'destination_company_selected');

$deep = ['format' => 'librefinance.normalized.v1',
    'source' => ['system' => 'generic', 'companyId' => 'dp-' . $tag],
    'contacts' => [], 'categories' => []];
for ($n = 1; $n <= 50; ++$n) {
    $deep['categories'][] = ['sourceId' => 'd-' . $n, 'code' => 'DP' . $n . '_' . $tag,
        'name' => 'Synthetic depth ' . $n, 'kind' => 'income',
        'parentSourceId' => $n === 1 ? null : 'd-' . ($n - 1), 'accountCode' => null];
}
$t->checkModule('preview marks an over-depth category as a conflict, not new', $a, $app,
    'POST', $base . '/preview', ['exportJson' => json_encode($deep, JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === false
        && ($v['counts']['conflict'] ?? null) === 2 && ($v['counts']['new'] ?? null) === 48
        && array_values(array_filter($v['records'], static fn(array $r): bool =>
            $r['sourceId'] === 'd-50'))[0]['status'] === 'conflict');
$t->checkModule('over-depth category chain is a conflict before any batch commits', $a, $app,
    'POST', $base . '/mapping-plan', ['exportJson' => json_encode($deep, JSON_THROW_ON_ERROR)], 200,
    static function (array $v): bool {
        $by = [];
        foreach ($v['records'] as $r) { $by[$r['sourceId']] = $r; }
        return ($v['ready'] ?? null) === false && ($v['counts']['conflict'] ?? null) === 2
            && $by['d-50']['reasons'] === ['category_depth_exceeded']
            && $by['d-49']['reasons'] === ['category_depth_exceeded']
            && $by['d-48']['state'] === 'create_candidate';
    });

// The deepest accepted chain (category plus 47 ancestors) is applied with the
// account only on the root and must stay readable through the native list.
$dq = ['format' => 'librefinance.normalized.v1',
    'source' => ['system' => 'generic', 'companyId' => 'dq-' . $tag],
    'contacts' => [], 'categories' => []];
for ($n = 1; $n <= 48; ++$n) {
    $dq['categories'][] = ['sourceId' => 'q-' . $n, 'code' => 'DQ' . $n . '_' . $tag,
        'name' => 'Synthetic deepest ' . $n, 'kind' => 'income',
        'parentSourceId' => $n === 1 ? null : 'q-' . ($n - 1),
        'accountCode' => $n === 1 ? '4000' : null];
}
$dqJson = json_encode($dq, JSON_THROW_ON_ERROR);
$dqPlan = $t->checkModule('deepest accepted chain plans as ready', $a, $app, 'POST',
    $base . '/mapping-plan', ['exportJson' => $dqJson], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === true);
$dqPreview = $t->checkModule('deepest accepted chain preview', $a, $app, 'POST',
    $base . '/preview', ['exportJson' => $dqJson], 200);
$t->checkModule('deepest accepted chain applies', $a, $app, 'POST', $base . '/import',
    ['exportJson' => $dqJson, 'previewHash' => $dqPreview['previewHash'],
        'planHash' => $dqPlan['planHash'], 'limit' => 100, 'confirmed' => true], 200,
    static fn(array $v): bool => ($v['created'] ?? null) === 48 && ($v['complete'] ?? null) === true);
$dqReport = $t->checkModule('report of the deepest chain', $a, $app, 'GET',
    $base . '/import-report?sourceCompanyId=dq-' . $tag, null, 200);
$dqLeaf = 0;
foreach ($dqReport['items'] as $i) { if ($i['sourceId'] === 'q-48') { $dqLeaf = $i['destinationId']; } }
$t->check('native categories resolve the root account for the deepest leaf', $a, 'GET',
    $base . '/categories?afterId=' . max(0, $dqLeaf - 1), null, 200,
    static function (array $v) use ($dqLeaf): bool {
        foreach ($v['categories'] as $c) {
            if ((int)$c['id'] === $dqLeaf) { return $c['effective_account_id'] !== null; }
        }
        return false;
    });

// A required contact custom field cannot be satisfied by an export, so the plan
// must be unready before any batch (company or account) commits.
$rf = $t->check('create workspace for the required-field preflight', $a, 'POST', '/spaces', [
    'name' => 'Synthetic required field', 'kind' => 'organization', 'currency' => 'BRL',
], 201);
$rfBase = '/spaces/' . (int)$rf['id'];
$rfCo = 'rf-' . $tag;
$rfFixture = ['format' => 'librefinance.normalized.v1',
    'source' => ['system' => 'generic', 'companyId' => $rfCo],
    'company' => ['sourceId' => $rfCo, 'legalName' => 'Synthetic required field Ltd',
        'country' => 'BR', 'taxId' => null, 'tradeName' => null,
        'municipalRegistration' => null, 'stateRegistration' => null],
    'contacts' => [['sourceId' => 'rc-1', 'name' => 'Synthetic required contact',
        'kind' => 'customer', 'email' => null, 'taxId' => null]],
    'categories' => []];
$rfJson = json_encode($rfFixture, JSON_THROW_ON_ERROR);
$rfNoContact = $rfFixture;
$rfNoContact['contacts'] = [];
$t->checkModule('without a required field the plan is ready', $a, $app, 'POST',
    $rfBase . '/mapping-plan', ['exportJson' => $rfJson], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === true);
$t->check('define an active required contact custom field', $a, 'POST',
    $rfBase . '/custom-fields/contact', ['key' => 'synthetic_ref', 'label' => 'Synthetic ref',
        'type' => 'text', 'required' => true], 201);
$rfPlan = $t->checkModule('a new contact makes the plan unready before any write', $a, $app,
    'POST', $rfBase . '/mapping-plan', ['exportJson' => $rfJson], 200,
    static function (array $v): bool {
        $by = [];
        foreach ($v['records'] as $r) { $by[$r['kind']] = $r; }
        return ($v['ready'] ?? null) === false
            && $by['contact']['reasons'] === ['required_contact_custom_field']
            && $by['company']['state'] === 'create_candidate';
    });
$rfPreview = $t->checkModule('preview of the required-field source', $a, $app, 'POST',
    $rfBase . '/preview', ['exportJson' => $rfJson], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === false);
$t->checkModule('confirming the unready plan writes nothing', $a, $app, 'POST',
    $rfBase . '/import', ['exportJson' => $rfJson, 'previewHash' => $rfPreview['previewHash'],
        'planHash' => $rfPlan['planHash'], 'confirmed' => true], 409);
$t->checkModule('no company was committed by the refused plan', $a, $app, 'GET',
    $rfBase . '/import-report?sourceCompanyId=' . $rfCo, null, 200,
    static fn(array $v): bool => ($v['items'] ?? null) === []);
$t->checkModule('a plan without new contacts stays ready under the required field', $a, $app,
    'POST', $rfBase . '/mapping-plan', ['exportJson' => json_encode($rfNoContact,
        JSON_THROW_ON_ERROR)], 200, static fn(array $v): bool => ($v['ready'] ?? null) === true);

// Required definition import vs native contact creation (#449). The import of a required
// contact definition and a native contact create in the same workspace race for the same
// workspace lock: exactly one wins, the loser is refused with a stable error, and no contact
// ever exists without a value for a committed required definition.
$rcDefinition = static fn(string $co): string => json_encode([
    'format' => 'librefinance.normalized.v1',
    'source' => ['system' => 'generic', 'companyId' => $co],
    'contacts' => [], 'categories' => [],
    'customFieldDefinitions' => [['sourceId' => 'rcd-1', 'key' => 'race_required',
        'label' => 'Race required', 'type' => 'text', 'entityKind' => 'contact',
        'required' => true, 'options' => []]]], JSON_THROW_ON_ERROR);
$rcPrepare = static function (string $label, string $co) use ($t, $a, $app, $rcDefinition): array {
    $space = $t->check($label . ': create an empty workspace', $a, 'POST', '/spaces',
        ['name' => 'Synthetic required race ' . $label, 'kind' => 'organization', 'currency' => 'BRL'], 201);
    $path = '/spaces/' . (int)$space['id'];
    $json = $rcDefinition($co);
    $plan = $t->checkModule($label . ': the definition-only plan is ready', $a, $app, 'POST',
        $path . '/mapping-plan', ['exportJson' => $json], 200,
        static fn(array $v): bool => ($v['ready'] ?? null) === true);
    $preview = $t->checkModule($label . ': the definition-only preview', $a, $app, 'POST',
        $path . '/preview', ['exportJson' => $json], 200);
    return ['path' => $path, 'json' => $json, 'plan' => $plan, 'preview' => $preview,
        'body' => ['exportJson' => $json, 'previewHash' => $preview['previewHash'],
            'planHash' => $plan['planHash'], 'confirmed' => true, 'limit' => 100]];
};

// Allowed sequentially: a definition-only import into an empty workspace, then explicit values.
$rcSeq = $rcPrepare('sequential', 'rcs-' . $tag);
$t->checkModule('sequential: the required definition imports into an empty workspace', $a, $app,
    'POST', $rcSeq['path'] . '/import', $rcSeq['body'], 200,
    static fn(array $v): bool => ($v['created'] ?? null) === 1 && ($v['complete'] ?? null) === true);
$t->check('sequential: the import created no contact', $a, 'GET', $rcSeq['path'] . '/contacts', null, 200,
    static fn(array $v): bool => ($v['contacts'] ?? null) === []);
$rcSeqDefs = $t->check('sequential: exactly one required definition exists', $a, 'GET',
    $rcSeq['path'] . '/custom-fields/contact', null, 200,
    static fn(array $v): bool => count($v['fields'] ?? []) === 1
        && ($v['fields'][0]['key'] ?? null) === 'race_required' && ($v['fields'][0]['required'] ?? null) === true);
$rcSeqField = (string)(int)$rcSeqDefs['fields'][0]['id'];
$t->check('sequential: a native contact without the required value is refused', $a, 'POST',
    $rcSeq['path'] . '/contacts', ['name' => 'Synthetic no value', 'kind' => 'customer'], 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'required_custom_field');
$t->check('sequential: the refused contact left nothing behind', $a, 'GET',
    $rcSeq['path'] . '/contacts', null, 200, static fn(array $v): bool => ($v['contacts'] ?? null) === []);
$t->check('sequential: a native contact with an explicit value is created', $a, 'POST',
    $rcSeq['path'] . '/contacts', ['name' => 'Synthetic with value', 'kind' => 'customer',
        'customFields' => [$rcSeqField => 'REF-1']], 201,
    static fn(array $v): bool => ($v['custom_fields'][$rcSeqField] ?? null) === 'REF-1');

// Simultaneous: exactly one of the two commits.
$rcImportWins = 0;
$rcContactWins = 0;
for ($rcRound = 0; $rcRound < 4; ++$rcRound) {
    $rc = $rcPrepare('race ' . $rcRound, 'rcr' . $rcRound . '-' . $tag);
    [$rcImport, $rcContact] = $t->parallel(
        ['user' => $a, 'method' => 'POST', 'path' => $rc['path'] . '/import', 'module' => $app,
            'data' => $rc['body']],
        ['user' => $a, 'method' => 'POST', 'path' => $rc['path'] . '/contacts', 'module' => null,
            'data' => ['name' => 'Synthetic racing contact ' . $rcRound, 'kind' => 'customer']]);
    $rcDefs = $t->check('race ' . $rcRound . ': read the committed definitions', $a, 'GET',
        $rc['path'] . '/custom-fields/contact', null, 200);
    $rcRows = $t->check('race ' . $rcRound . ': read the committed contacts', $a, 'GET',
        $rc['path'] . '/contacts', null, 200);
    $rcRequired = array_values(array_filter($rcDefs['fields'] ?? [],
        static fn(array $f): bool => ($f['required'] ?? false) === true && ($f['active'] ?? false) === true));
    $rcLacking = 0;
    foreach ($rcRows['contacts'] ?? [] as $rcRow) {
        foreach ($rcRequired as $rcField) {
            if (($rcRow['custom_fields'][(string)$rcField['id']] ?? null) === null) {
                ++$rcLacking;
            }
        }
    }
    $rcImportOk = $rcImport['code'] === 200;
    $rcContactOk = $rcContact['code'] === 201;
    if ($rcImportOk) {
        ++$rcImportWins;
        $rcOutcome = !$rcContactOk && $rcContact['code'] === 422
            && ($rcContact['body']['error'] ?? null) === 'required_custom_field'
            && count($rcRequired) === 1 && ($rcRows['contacts'] ?? null) === [];
    } else {
        ++$rcContactWins;
        $rcOutcome = $rcContactOk && $rcImport['code'] === 409
            && in_array($rcImport['body']['error'] ?? null, ['import_conflict', 'import_preview_changed',
                'import_mapping_stale', 'import_concurrent_change'], true)
            && $rcRequired === [] && count($rcRows['contacts'] ?? []) === 1;
    }
    $t->record('race ' . $rcRound . ': exactly one outcome succeeds and the loser is a stable refusal',
        $rcOutcome && $rcImportOk !== $rcContactOk, 'codes import=' . $rcImport['code']
            . ' contact=' . $rcContact['code'], ['import' => $rcImport, 'contact' => $rcContact]);
    $t->record('race ' . $rcRound . ': no contact lacks a committed required value',
        $rcLacking === 0, 'lacking=' . $rcLacking);
    $t->record('race ' . $rcRound . ': never answers 5xx', $rcImport['code'] < 500
        && $rcContact['code'] < 500, 'codes ' . $rcImport['code'] . ',' . $rcContact['code']);
}
// Sequential scheduling may favour one side; the invariant above holds for either outcome.
$t->record('required race rounds completed', $rcImportWins + $rcContactWins === 4,
    'importWins=' . $rcImportWins . ' contactWins=' . $rcContactWins);

// A required company custom field cannot be satisfied by an export either.
$cf = $t->check('create workspace for the required company field preflight', $a, 'POST',
    '/spaces', ['name' => 'Synthetic required company field', 'kind' => 'organization',
        'currency' => 'BRL'], 201);
$cfBase = '/spaces/' . (int)$cf['id'];
$cfFixture = $rfFixture;
$cfFixture['source']['companyId'] = 'cf-' . $tag;
$cfFixture['company']['sourceId'] = 'cf-' . $tag;
$cfFixture['contacts'] = [];
$cfJson = json_encode($cfFixture, JSON_THROW_ON_ERROR);
$t->checkModule('without a required company field the company create is ready', $a, $app,
    'POST', $cfBase . '/mapping-plan', ['exportJson' => $cfJson], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === true);
$t->check('define an active required company custom field', $a, 'POST',
    $cfBase . '/custom-fields/company', ['key' => 'synthetic_company_ref',
        'label' => 'Synthetic company ref', 'type' => 'text', 'required' => true], 201);
$t->checkModule('a required company field makes the company create unready', $a, $app,
    'POST', $cfBase . '/mapping-plan', ['exportJson' => $cfJson], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === false
        && ($v['records'][0]['reasons'] ?? null) === ['required_company_custom_field']);

$t->checkModule('inventory parity reuses the identity report totals', $a, $app, 'POST',
    $inventoryPath, ['inventoryJson' => json_encode([
        'format' => 'librefinance.inventory.v1',
        'source' => ['system' => 'generic', 'companyId' => $coA, 'asOf' => '2026-01-01'],
        'counts' => ['contacts' => 2, 'categories' => 2, 'accounts' => 2, 'companies' => 1,
            'documents' => 5],
    ], JSON_THROW_ON_ERROR)], 200, static function (array $v): bool {
        $by = [];
        foreach ($v['resources'] as $r) { $by[$r['resource']] = $r; }
        return $by['contacts']['targetPresent'] === 2 && $by['contacts']['status'] === 'counts_match'
            && $by['categories']['targetPresent'] === 2 && $by['accounts']['mapped'] === 2
            && $by['documents']['status'] === 'not_implemented';
    });

// Catalog items and tax rules: synthetic multi-company, exact scale, replay,
// conflict and cross-workspace denial. No live data.
$ci = $t->check('create workspace for item and tax-rule import', $a, 'POST', '/spaces',
    ['name' => 'Synthetic catalog import', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$ciBase = '/spaces/' . (int)$ci['id'];
$ciCoA = 'cia-' . $tag;
$ciCoB = 'cib-' . $tag;
$ciFixture = static fn(string $co, array $items, array $taxRules): array => [
    'format' => 'librefinance.normalized.v1',
    'source' => ['system' => 'generic', 'companyId' => $co],
    'contacts' => [], 'categories' => [], 'items' => $items, 'taxRules' => $taxRules,
];
$ciItem = static fn(string $sku, array $over = []): array => [...[
    'sourceId' => 'item-1', 'sku' => $sku, 'name' => 'Synthetic item ' . $sku,
    'kind' => 'product', 'currency' => 'BRL', 'currencyScale' => 2,
    'unitPriceMinor' => 1999, 'unitCode' => 'UN', 'unitLabel' => 'Unit',
    'salePriceMinor' => 1999, 'purchasePriceMinor' => 1001, 'enabled' => false,
], ...$over];
$ciTax = static fn(string $code, array $over = []): array => [...[
    'sourceId' => 'tax-1', 'code' => $code, 'label' => 'Synthetic tax ' . $code,
    'country' => 'BR', 'region' => null, 'kind' => 'sales', 'rateBps' => 1250,
    'inclusive' => false, 'validFrom' => '2020-01-01', 'validThrough' => '2022-12-31',
    'sourceRef' => 'synthetic-evidence',
], ...$over];
$ciJsonA = json_encode($ciFixture($ciCoA, [$ciItem('SYN-A1')], []), JSON_THROW_ON_ERROR);
$ciPlanA = $t->checkModule('item plan creates exactly one candidate', $a, $app, 'POST',
    $ciBase . '/mapping-plan', ['exportJson' => $ciJsonA], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === true
        && $v['records'][0]['kind'] === 'item'
        && $v['records'][0]['state'] === 'create_candidate');
$ciPreviewA = $t->checkModule('item preview reports a new record', $a, $app, 'POST',
    $ciBase . '/preview', ['exportJson' => $ciJsonA], 200,
    static fn(array $v): bool => $v['counts']['new'] === 1);
$t->checkModule('another user cannot plan items in a foreign workspace', $b, $app, 'POST',
    $ciBase . '/mapping-plan', ['exportJson' => $ciJsonA], 404);
$t->checkModule('another user cannot import items into a foreign workspace', $b, $app, 'POST',
    $ciBase . '/import', ['exportJson' => $ciJsonA, 'previewHash' => $ciPreviewA['previewHash'],
        'planHash' => $ciPlanA['planHash'], 'confirmed' => true], 404);
$t->checkModule('confirmed item batch writes destination and mapping together', $a, $app,
    'POST', $ciBase . '/import', ['exportJson' => $ciJsonA,
        'previewHash' => $ciPreviewA['previewHash'], 'planHash' => $ciPlanA['planHash'],
        'confirmed' => true], 200,
    static fn(array $v): bool => $v['created'] === 1 && $v['complete'] === true);
$t->check('item keeps exact prices, unit and inactive state', $a, 'GET', $ciBase . '/items',
    null, 200, static function (array $v): bool {
        $row = $v['items'][0] ?? [];
        return count($v['items']) === 1 && $row['sku'] === 'SYN-A1'
            && $row['sale_price_minor'] === 1999 && $row['purchase_price_minor'] === 1001
            && $row['unit_code'] === 'UN' && $row['active'] === false
            && $row['currency'] === 'BRL';
    });
$t->checkModule('replaying the confirmed item batch never duplicates', $a, $app, 'POST',
    $ciBase . '/import', ['exportJson' => $ciJsonA,
        'previewHash' => $ciPreviewA['previewHash'], 'planHash' => $ciPlanA['planHash'],
        'confirmed' => true], 200, static fn(array $v): bool => $v['created'] === 0);
$t->check('replay left exactly one item', $a, 'GET', $ciBase . '/items', null, 200,
    static fn(array $v): bool => count($v['items']) === 1);
// The same source identifier in another source company is a different origin.
$ciJsonB = json_encode($ciFixture($ciCoB, [$ciItem('SYN-B1', ['unitPriceMinor' => 5,
    'salePriceMinor' => null, 'purchasePriceMinor' => null, 'enabled' => true])], []),
    JSON_THROW_ON_ERROR);
$t->checkModule('same source id in another company is a new candidate', $a, $app, 'POST',
    $ciBase . '/mapping-plan', ['exportJson' => $ciJsonB], 200,
    static fn(array $v): bool => $v['records'][0]['state'] === 'create_candidate');
// A coincident SKU without a durable mapping is a conflict, never a silent match.
$ciJsonDup = json_encode($ciFixture($ciCoB, [$ciItem('SYN-A1')], []), JSON_THROW_ON_ERROR);
$t->checkModule('SKU owned by another origin is a conflict', $a, $app, 'POST',
    $ciBase . '/mapping-plan', ['exportJson' => $ciJsonDup], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === false
        && $v['records'][0]['state'] === 'conflict'
        && in_array('item_sku_in_use', $v['records'][0]['reasons'], true));
// Currency scale must be exact: a mismatch is unavailable, not rescaled.
$ciJsonScale = json_encode($ciFixture($ciCoB, [$ciItem('SYN-S1', ['currencyScale' => 3])], []),
    JSON_THROW_ON_ERROR);
$t->checkModule('wrong currency scale is unavailable', $a, $app, 'POST',
    $ciBase . '/mapping-plan', ['exportJson' => $ciJsonScale], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === false
        && $v['records'][0]['state'] === 'unavailable'
        && $v['records'][0]['reasons'] === ['currency_scale_mismatch']);
// Unknown validity, classification and sub-basis-point precision need the operator.
$ciJsonUnknown = json_encode($ciFixture($ciCoB, [], [
    $ciTax('SYN-VAL', ['sourceId' => 't-v', 'validFrom' => null]),
    $ciTax('SYN-CLS', ['sourceId' => 't-c', 'kind' => null]),
    $ciTax('SYN-PRC', ['sourceId' => 't-p', 'rateBps' => null,
        'sourceRatePercent' => '12.505']),
]), JSON_THROW_ON_ERROR);
$t->checkModule('unknown tax validity, class or precision is unavailable', $a, $app, 'POST',
    $ciBase . '/mapping-plan', ['exportJson' => $ciJsonUnknown], 200,
    static function (array $v): bool {
        $by = [];
        foreach ($v['records'] as $r) { $by[$r['sourceId']] = $r; }
        return ($v['ready'] ?? null) === false
            && $by['t-v']['state'] === 'unavailable'
            && $by['t-v']['reasons'] === ['tax_validity_unknown']
            && $by['t-c']['reasons'] === ['tax_classification_unknown']
            && $by['t-p']['reasons'] === ['tax_precision_unknown'];
    });
// Overlapping revisions of one code in a single batch conflict; dated revisions do not.
$ciJsonOverlap = json_encode($ciFixture($ciCoB, [], [
    $ciTax('SYN-OVL', ['sourceId' => 't-1']),
    $ciTax('SYN-OVL', ['sourceId' => 't-2', 'validFrom' => '2022-06-01',
        'validThrough' => null]),
]), JSON_THROW_ON_ERROR);
$t->checkModule('overlapping tax periods are a conflict', $a, $app, 'POST',
    $ciBase . '/mapping-plan', ['exportJson' => $ciJsonOverlap], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === false
        && $v['records'][0]['state'] === 'conflict'
        && in_array('tax_period_overlap', $v['records'][0]['reasons'], true));
// Interrupted bounded batch: one record per request, resumed at nextOffset.
$ciCoC = 'cic-' . $tag;
$ciJsonC = json_encode($ciFixture($ciCoC, [
    $ciItem('SYN-C1', ['sourceId' => 'c-1', 'unitPriceMinor' => 100, 'salePriceMinor' => 100]),
    $ciItem('SYN-C2', ['sourceId' => 'c-2', 'unitPriceMinor' => 250, 'salePriceMinor' => 250,
        'enabled' => true]),
], []), JSON_THROW_ON_ERROR);
$ciPlanC = $t->checkModule('plan for the bounded item batch', $a, $app, 'POST',
    $ciBase . '/mapping-plan', ['exportJson' => $ciJsonC], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === true && $v['total'] === 2);
$ciPreviewC = $t->checkModule('preview for the bounded item batch', $a, $app, 'POST',
    $ciBase . '/preview', ['exportJson' => $ciJsonC], 200);
$ciBodyC = ['exportJson' => $ciJsonC, 'previewHash' => $ciPreviewC['previewHash'],
    'planHash' => $ciPlanC['planHash'], 'confirmed' => true];
$t->checkModule('first bounded item batch stops after one record', $a, $app, 'POST',
    $ciBase . '/import', $ciBodyC + ['limit' => 1], 200,
    static fn(array $v): bool => $v['created'] === 1 && $v['complete'] === false
        && $v['nextOffset'] === 1);
$t->checkModule('resumed batch creates only the remaining record', $a, $app, 'POST',
    $ciBase . '/import', $ciBodyC + ['limit' => 1, 'offset' => 1], 200,
    static fn(array $v): bool => $v['created'] === 1 && $v['complete'] === true);
$t->checkModule('resuming again replays without duplicating', $a, $app, 'POST',
    $ciBase . '/import', $ciBodyC + ['limit' => 2], 200,
    static fn(array $v): bool => $v['created'] === 0 && $v['replayed'] === 2);
$t->check('interrupted run produced exactly three items in total', $a, 'GET',
    $ciBase . '/items', null, 200, static fn(array $v): bool => count($v['items']) === 3);
// Dated tax revisions of one code with an evidenced, non-overlapping history.
$ciCoD = 'cid-' . $tag;
$ciTaxCode = 'SYN-HIST-' . strtoupper($tag);
$ciJsonD = json_encode($ciFixture($ciCoD, [], [
    $ciTax($ciTaxCode, ['sourceId' => 'h-1', 'rateBps' => 1250,
        'validFrom' => '2020-01-01', 'validThrough' => '2022-12-31']),
    $ciTax($ciTaxCode, ['sourceId' => 'h-2', 'rateBps' => 1300, 'kind' => 'vat',
        'inclusive' => true, 'validFrom' => '2023-01-01', 'validThrough' => null]),
]), JSON_THROW_ON_ERROR);
$ciPlanD = $t->checkModule('plan for dated tax revisions is ready', $a, $app, 'POST',
    $ciBase . '/mapping-plan', ['exportJson' => $ciJsonD], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === true && $v['total'] === 2);
$ciPreviewD = $t->checkModule('preview for dated tax revisions', $a, $app, 'POST',
    $ciBase . '/preview', ['exportJson' => $ciJsonD], 200);
$ciBodyD = ['exportJson' => $ciJsonD, 'previewHash' => $ciPreviewD['previewHash'],
    'planHash' => $ciPlanD['planHash'], 'confirmed' => true];
$t->checkModule('another user cannot import tax rules into a foreign workspace', $b, $app,
    'POST', $ciBase . '/import', $ciBodyD, 404);
$t->checkModule('confirmed batch writes both dated tax revisions', $a, $app, 'POST',
    $ciBase . '/import', $ciBodyD, 200,
    static fn(array $v): bool => $v['created'] === 2 && $v['complete'] === true);
$t->checkModule('tax revisions keep rate, inclusion, kind and evidenced period', $a,
    'librefinance_invoicing', 'GET', $ciBase . '/tax-rules', null, 200,
    static function (array $v) use ($ciTaxCode): bool {
        $rows = array_values(array_filter($v['rules'] ?? [],
            static fn(array $r): bool => $r['code'] === $ciTaxCode));
        usort($rows, static fn(array $x, array $y): int => $x['valid_from'] <=> $y['valid_from']);
        return count($rows) === 2
            && $rows[0]['rate_bps'] === 1250 && $rows[0]['inclusive'] === false
            && $rows[0]['kind'] === 'sales' && $rows[0]['valid_through'] === '2022-12-31'
            && $rows[0]['source_ref'] === 'synthetic-evidence'
            && $rows[1]['rate_bps'] === 1300 && $rows[1]['inclusive'] === true
            && $rows[1]['kind'] === 'vat' && $rows[1]['valid_through'] === null;
    });
$t->checkModule('replaying the tax batch never duplicates a revision', $a, $app, 'POST',
    $ciBase . '/import', $ciBodyD, 200, static fn(array $v): bool => $v['created'] === 0);
$t->checkModule('a changed source revision is a conflict, never an overwrite', $a, $app, 'POST',
    $ciBase . '/mapping-plan', ['exportJson' => json_encode($ciFixture($ciCoD, [], [
        $ciTax($ciTaxCode, ['sourceId' => 'h-1', 'rateBps' => 1500,
            'validFrom' => '2020-01-01', 'validThrough' => '2022-12-31']),
    ]), JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === false
        && in_array('source_record_changed', $v['records'][0]['reasons'], true));
$t->checkModule('coverage lists item and tax kinds and unsupported source fields', $a, $app,
    'GET', $ciBase . '/coverage?sourceCompanyId=' . $ciCoA, null, 200,
    static fn(array $v): bool => $v['kinds']['item']['mapped'] === 1
        && $v['kinds']['item']['targetPresent'] === 1
        && $v['kinds']['taxRule']['mapped'] === 0
        && in_array('fiscalRegime', $v['unsupportedSourceFields']['taxRule'], true));
// Historical purchase bills (#355): synthetic supplier, tax rule, exact amounts,
// open/partial/paid/unknown status, replay, conflict, workspace isolation and
// proof that no payment, settlement or journal is invented.
$bw = $t->check('create workspace for historical bills', $a, 'POST', '/spaces',
    ['name' => 'Synthetic historical bills', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$bwBase = '/spaces/' . (int)$bw['id'];
$bwCo = 'bill-' . $tag;
$bwFixture = static fn(array $extra): array => array_replace([
    'format' => 'librefinance.normalized.v1',
    'source' => ['system' => 'generic', 'companyId' => $bwCo],
    'contacts' => [], 'categories' => [],
], $extra);
$bwSupplier = ['sourceId' => 'supplier-1', 'name' => 'Synthetic supplier', 'kind' => 'vendor',
    'email' => null, 'taxId' => null];
$bwVat = ['sourceId' => 'vat-1', 'code' => 'BILLVAT' . strtoupper($tag),
    'label' => 'Synthetic purchase VAT', 'country' => 'BR', 'region' => null, 'kind' => 'vat',
    'rateBps' => 1000, 'inclusive' => false, 'validFrom' => '2020-01-01',
    'validThrough' => null, 'sourceRef' => 'synthetic-evidence'];
$bwCatalogJson = json_encode($bwFixture(['contacts' => [$bwSupplier], 'taxRules' => [$bwVat]]),
    JSON_THROW_ON_ERROR);
$bwCatalogPlan = $t->checkModule('catalog plan for supplier and tax rule', $a, $app, 'POST',
    $bwBase . '/mapping-plan', ['exportJson' => $bwCatalogJson], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === true);
$bwCatalogPreview = $t->checkModule('catalog preview', $a, $app, 'POST', $bwBase . '/preview',
    ['exportJson' => $bwCatalogJson], 200);
$t->checkModule('catalog applies supplier and tax rule', $a, $app, 'POST', $bwBase . '/import',
    ['exportJson' => $bwCatalogJson, 'previewHash' => $bwCatalogPreview['previewHash'],
        'planHash' => $bwCatalogPlan['planHash'], 'confirmed' => true], 200,
    static fn(array $v): bool => $v['created'] === 2 && $v['complete'] === true);
$bwBill = static fn(string $id, array $over = []): array => [...[
    'sourceId' => $id, 'number' => 'HB-' . strtoupper($id) . '-' . $tag,
    'supplierSourceId' => 'supplier-1', 'issueOn' => '2024-03-10', 'dueOn' => '2024-04-10',
    'reference' => 'PO-' . $id, 'currency' => 'BRL', 'currencyScale' => 2, 'status' => 'open',
    'totalMinor' => 11000, 'subtotalMinor' => 10000, 'taxMinor' => 1000, 'paidMinor' => 0,
    'country' => 'BR', 'region' => null, 'unmappedFields' => ['attachments'],
    'lines' => [['sourceId' => $id . '-l1', 'description' => 'Synthetic goods', 'quantity' => 2,
        'unitPriceMinor' => 5000, 'discountMinor' => 0, 'taxRuleSourceIds' => ['vat-1']]],
], ...$over];
$bwPartial = $bwBill('partial', ['status' => 'partial', 'totalMinor' => 20000,
    'subtotalMinor' => 20000, 'taxMinor' => 0, 'paidMinor' => 5000,
    'lines' => [['sourceId' => 'partial-l1', 'description' => 'Synthetic services', 'quantity' => 1,
        'unitPriceMinor' => 20000, 'discountMinor' => 0, 'taxRuleSourceIds' => []]]]);
$bwReview = [
    $bwBill('paid', ['status' => 'paid', 'paidMinor' => 11000]),
    $bwBill('unknown', ['status' => 'void', 'paidMinor' => null]),
    $bwBill('noevidence', ['paidMinor' => null]),
    $bwBill('contradict', ['paidMinor' => 100]),
];
$bwReviewJson = json_encode($bwFixture(['bills' => $bwReview]), JSON_THROW_ON_ERROR);
$t->checkModule('paid evidence is eligible, unknown and contradictory bills need review',
    $a, $app, 'POST', $bwBase . '/mapping-plan', ['exportJson' => $bwReviewJson], 200,
    static function (array $v): bool {
        $by = [];
        foreach ($v['records'] as $r) { $by[$r['sourceId']] = $r; }
        return ($v['ready'] ?? null) === false
            && $by['paid']['state'] === 'create_candidate'
            && $by['paid']['reasons'] === []
            && $by['unknown']['reasons'] === ['bill_status_unknown']
            && $by['noevidence']['reasons'] === ['bill_payment_evidence_missing']
            && $by['contradict']['reasons'] === ['bill_payment_inconsistent']
            && $by['paid']['unmappedFields'] === ['attachments'];
    });
$t->checkModule('a source total that differs from the native calculation is a conflict',
    $a, $app, 'POST', $bwBase . '/mapping-plan', ['exportJson' => json_encode($bwFixture([
        'bills' => [$bwBill('wrong', ['totalMinor' => 11001])]]), JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === false
        && $v['records'][0]['state'] === 'conflict'
        && in_array('bill_total_mismatch', $v['records'][0]['reasons'], true));
$t->checkModule('a bill without a mapped supplier is a missing relation', $a, $app, 'POST',
    $bwBase . '/mapping-plan', ['exportJson' => json_encode($bwFixture([
        'bills' => [$bwBill('orphan', ['supplierSourceId' => 'supplier-404'])]]),
        JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => $v['records'][0]['state'] === 'missing_relation'
        && in_array('bill_supplier_not_imported', $v['records'][0]['reasons'], true));
$t->checkModule('a bill classified with an unimported category is a missing relation', $a, $app, 'POST',
    $bwBase . '/mapping-plan', ['exportJson' => json_encode($bwFixture([
        'bills' => [$bwBill('uncategorized', ['categorySourceId' => 'category-404'])]]),
        JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => $v['records'][0]['state'] === 'missing_relation'
        && in_array('bill_category_not_imported', $v['records'][0]['reasons'], true));
$t->check('workspace has no bill before the confirmed apply', $a, 'GET',
    $bwBase . '/invoices?kind=bill', null, 200, static fn(array $v): bool => ($v['invoices'] ?? null) === []);
$bwJson = json_encode($bwFixture(['bills' => [$bwBill('open'), $bwPartial]]), JSON_THROW_ON_ERROR);
$bwPlan = $t->checkModule('open and partial bills plan as create candidates', $a, $app, 'POST',
    $bwBase . '/mapping-plan', ['exportJson' => $bwJson], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === true
        && $v['counts']['create_candidate'] === 2);
$bwPreview = $t->checkModule('bill preview is new and ready', $a, $app, 'POST',
    $bwBase . '/preview', ['exportJson' => $bwJson], 200,
    static fn(array $v): bool => $v['ready'] === true && $v['counts']['new'] === 2);
$t->checkModule('another user cannot plan bills in a foreign workspace', $b, $app, 'POST',
    $bwBase . '/mapping-plan', ['exportJson' => $bwJson], 404);
$t->checkModule('another user cannot apply bills in a foreign workspace', $b, $app, 'POST',
    $bwBase . '/import', ['exportJson' => $bwJson, 'previewHash' => $bwPreview['previewHash'],
        'planHash' => $bwPlan['planHash'], 'confirmed' => true], 404);
$t->checkModule('bills are never applied without explicit confirmation', $a, $app, 'POST',
    $bwBase . '/import', ['exportJson' => $bwJson, 'previewHash' => $bwPreview['previewHash'],
        'planHash' => $bwPlan['planHash'], 'confirmed' => false], 422);
$t->checkModule('bills are never applied as an unbound whole batch', $a, $app, 'POST',
    $bwBase . '/import', ['exportJson' => $bwJson, 'previewHash' => $bwPreview['previewHash'],
        'confirmed' => true], 422);
$t->checkModule('confirmed bill batch writes bills, payables and origin mappings', $a, $app,
    'POST', $bwBase . '/import', ['exportJson' => $bwJson,
        'previewHash' => $bwPreview['previewHash'], 'planHash' => $bwPlan['planHash'],
        'confirmed' => true], 200,
    static fn(array $v): bool => $v['created'] === 2 && $v['complete'] === true);
$bwList = $t->check('imported bills keep exact amounts and issued status', $a, 'GET',
    $bwBase . '/invoices?kind=bill', null, 200, static function (array $v): bool {
        $totals = array_map(static fn(array $r): int => (int)$r['total_minor'], $v['invoices']);
        sort($totals);
        return count($v['invoices']) === 2 && $totals === [11000, 20000]
            && count(array_filter($v['invoices'], static fn(array $r): bool =>
                $r['status'] !== 'issued' || (int)$r['paid_minor'] !== 0)) === 0;
    });
$bwOpenId = 0;
foreach ($bwList['invoices'] as $row) {
    if ((int)$row['total_minor'] === 11000) { $bwOpenId = (int)$row['id']; }
}
$t->checkModule('bill carries its durable verified origin identity', $a, 'librefinance_invoicing',
    'GET', $bwBase . '/invoice-origin-identities?' . http_build_query(['sourceNamespace' => 'generic',
        'sourceCompany' => $bwCo, 'resource' => 'bill', 'sourceRecordId' => 'open']), null, 200,
    static fn(array $v): bool => $v['status'] === 'verified' && $v['invoiceId'] === $bwOpenId);
$t->checkModule('payables keep the document total, with historical paid evidence and no settlement',
    $a, 'librefinance_obligations', 'GET', $bwBase . '/obligations?kind=payable', null, 200,
    static function (array $v): bool {
        $remaining = array_map(static fn(array $r): int =>
            (int)$r['amount_minor'] - (int)$r['paid_minor'], $v['obligations']);
        sort($remaining);
        $totals = array_map(static fn(array $r): int => (int)$r['amount_minor'], $v['obligations']);
        sort($totals);
        return $remaining === [11000, 15000] && $totals === [11000, 20000]
            && count(array_filter($v['obligations'], static fn(array $r): bool =>
                ((int)$r['amount_minor'] === 20000)
                !== ((int)$r['paid_minor'] === 5000 && $r['status'] === 'partial'))) === 0;
    });
$t->check('importing bills created no journal entry', $a, 'GET', $bwBase . '/journals', null, 200,
    static fn(array $v): bool => ($v['journals'] ?? null) === []);
$t->checkModule('identical bill replay is a no-op without a duplicate', $a, $app, 'POST',
    $bwBase . '/import', ['exportJson' => $bwJson, 'previewHash' => $bwPreview['previewHash'],
        'planHash' => $bwPlan['planHash'], 'confirmed' => true], 200,
    static fn(array $v): bool => $v['created'] === 0 && $v['replayed'] === 2);
$t->check('replay left exactly two bills', $a, 'GET', $bwBase . '/invoices?kind=bill', null, 200,
    static fn(array $v): bool => count($v['invoices']) === 2);
$t->checkModule('a changed source bill is a conflict, never an overwrite', $a, $app, 'POST',
    $bwBase . '/mapping-plan', ['exportJson' => json_encode($bwFixture([
        'bills' => [$bwBill('open', ['reference' => 'PO-CHANGED']), $bwPartial]]),
        JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === false
        && in_array('source_record_changed', $v['records'][0]['reasons'], true));
$t->checkModule('a bill number owned by another origin is a conflict', $a, $app, 'POST',
    $bwBase . '/mapping-plan', ['exportJson' => json_encode(
        $bwFixture(['bills' => [$bwBill('copy', ['number' => $bwBill('open')['number']])]]),
        JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === false
        && in_array('bill_number_in_use', $v['records'][0]['reasons'], true));
// The number uniqueness is per kind: a sales invoice with the same number does
// not block a purchase bill, while a second bill with that number still does.
$bwSaleNumber = 'HB-SALE-' . $tag;
$t->checkModule('create a sales invoice that shares a number with a later bill', $a,
    'librefinance_invoicing', 'POST', $bwBase . '/invoices', [
        'number' => $bwSaleNumber, 'kind' => 'invoice',
        'contactId' => (int)$bwList['invoices'][0]['contact_id'],
        'issueOn' => '2024-03-10', 'dueOn' => '2024-04-10', 'country' => 'BR',
        'lines' => [['description' => 'Synthetic sale', 'quantity' => 1,
            'unitPriceMinor' => 500, 'taxRuleId' => null]]], 201);
$t->checkModule('a sales invoice number does not block a purchase bill', $a, $app, 'POST',
    $bwBase . '/mapping-plan', ['exportJson' => json_encode($bwFixture([
        'bills' => [$bwBill('shared', ['number' => $bwSaleNumber])]]), JSON_THROW_ON_ERROR)],
    200, static fn(array $v): bool => ($v['ready'] ?? null) === true
        && $v['records'][0]['state'] === 'create_candidate');
$t->checkModule('a second bill with a used bill number is still rejected', $a, $app, 'POST',
    $bwBase . '/mapping-plan', ['exportJson' => json_encode($bwFixture([
        'bills' => [$bwBill('shared', ['number' => $bwBill('open')['number']])]]),
        JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === false
        && in_array('bill_number_in_use', $v['records'][0]['reasons'], true));

// A source draft stays a native draft with no payable; a source cancellation is issued and then
// cancelled through the native flow, with an audited reason. Neither may carry payment evidence.
$t->checkModule('draft or cancelled bills with payment evidence need review', $a, $app, 'POST',
    $bwBase . '/mapping-plan', ['exportJson' => json_encode($bwFixture(['bills' => [
        $bwBill('draftpaid', ['status' => 'draft', 'paidMinor' => 100]),
        $bwBill('cancelpaid', ['status' => 'cancelled', 'paidMinor' => 11000])]]), JSON_THROW_ON_ERROR)], 200,
    static function (array $v): bool {
        $by = [];
        foreach ($v['records'] as $r) { $by[$r['sourceId']] = $r; }
        return ($v['ready'] ?? null) === false
            && $by['draftpaid']['reasons'] === ['bill_payment_inconsistent']
            && $by['cancelpaid']['reasons'] === ['bill_payment_inconsistent'];
    });
$bwLifeJson = json_encode($bwFixture(['bills' => [$bwBill('draft', ['status' => 'draft']),
    $bwBill('voided', ['status' => 'cancelled'])]]), JSON_THROW_ON_ERROR);
$bwLifePlan = $t->checkModule('draft and cancelled bills plan as create candidates', $a, $app, 'POST',
    $bwBase . '/mapping-plan', ['exportJson' => $bwLifeJson], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === true && $v['counts']['create_candidate'] === 2);
$bwLifePreview = $t->checkModule('draft and cancelled bill preview', $a, $app, 'POST',
    $bwBase . '/preview', ['exportJson' => $bwLifeJson], 200,
    static fn(array $v): bool => $v['ready'] === true && $v['counts']['new'] === 2);
$t->checkModule('confirmed draft and cancelled bills are written', $a, $app, 'POST', $bwBase . '/import',
    ['exportJson' => $bwLifeJson, 'previewHash' => $bwLifePreview['previewHash'],
        'planHash' => $bwLifePlan['planHash'], 'confirmed' => true], 200,
    static fn(array $v): bool => $v['created'] === 2 && $v['complete'] === true);
$bwLife = [];
foreach ($t->check('read the lifecycle bills', $a, 'GET', $bwBase . '/invoices?kind=bill', null, 200)['invoices'] as $row) {
    $bwLife[strtoupper((string)$row['number'])] = $row;
}
$bwDraftRow = $bwLife[strtoupper('HB-DRAFT-' . $tag)] ?? [];
$bwVoidRow = $bwLife[strtoupper('HB-VOIDED-' . $tag)] ?? [];
$t->record('the source draft is a native draft and the cancellation a native cancelled bill',
    ($bwDraftRow['status'] ?? null) === 'draft' && (int)($bwDraftRow['total_minor'] ?? 0) === 11000
    && ($bwVoidRow['status'] ?? null) === 'cancelled' && (int)($bwVoidRow['total_minor'] ?? 0) === 11000
    && (int)($bwVoidRow['paid_minor'] ?? -1) === 0,
    'draft=' . ($bwDraftRow['status'] ?? 'missing') . ' cancelled=' . ($bwVoidRow['status'] ?? 'missing'));
$t->checkModule('only the cancellation has a payable, and it is cancelled', $a, 'librefinance_obligations',
    'GET', $bwBase . '/obligations?kind=payable', null, 200,
    static fn(array $v): bool => count($v['obligations']) === 3
        && count(array_filter($v['obligations'], static fn(array $r): bool =>
            $r['status'] === 'cancelled' && (int)$r['amount_minor'] === 11000)) === 1);
foreach (['draft' => (int)($bwDraftRow['id'] ?? 0), 'voided' => (int)($bwVoidRow['id'] ?? 0)] as $source => $id) {
    $t->checkModule('the ' . $source . ' bill carries its verified origin identity', $a, 'librefinance_invoicing',
        'GET', $bwBase . '/invoice-origin-identities?' . http_build_query(['sourceNamespace' => 'generic',
            'sourceCompany' => $bwCo, 'resource' => 'bill', 'sourceRecordId' => $source]), null, 200,
        static fn(array $v): bool => $v['status'] === 'verified' && $v['invoiceId'] === $id && $id > 0);
}
$t->checkModule('identical draft and cancelled replay is a no-op', $a, $app, 'POST', $bwBase . '/import',
    ['exportJson' => $bwLifeJson, 'previewHash' => $bwLifePreview['previewHash'],
        'planHash' => $bwLifePlan['planHash'], 'confirmed' => true], 200,
    static fn(array $v): bool => $v['created'] === 0 && $v['replayed'] === 2);
$t->check('lifecycle imports created no journal entry', $a, 'GET', $bwBase . '/journals', null, 200,
    static fn(array $v): bool => ($v['journals'] ?? null) === []);

// A bill deleted in the source system is archived read-only history: exact lines and totals, its
// source status and paid evidence, but no payable, journal, live listing or later mutation.
$bwArchiveJson = json_encode($bwFixture(['bills' => [
    $bwBill('gone', ['status' => 'paid', 'paidMinor' => 11000, 'sourceDeletedAt' => '2024-05-01T10:20:30Z']),
    $bwBill('gonedraft', ['status' => 'draft', 'sourceDeletedAt' => '2024-05-02T00:00:00Z'])]]), JSON_THROW_ON_ERROR);
$bwArchivePlan = $t->checkModule('archived bills plan as create candidates', $a, $app, 'POST',
    $bwBase . '/mapping-plan', ['exportJson' => $bwArchiveJson], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === true && $v['counts']['create_candidate'] === 2);
$bwArchivePreview = $t->checkModule('archived bill preview', $a, $app, 'POST',
    $bwBase . '/preview', ['exportJson' => $bwArchiveJson], 200,
    static fn(array $v): bool => $v['ready'] === true && $v['counts']['new'] === 2);
$t->checkModule('confirmed archived bills are written', $a, $app, 'POST', $bwBase . '/import',
    ['exportJson' => $bwArchiveJson, 'previewHash' => $bwArchivePreview['previewHash'],
        'planHash' => $bwArchivePlan['planHash'], 'confirmed' => true], 200,
    static fn(array $v): bool => $v['created'] === 2 && $v['complete'] === true);
$t->check('archived history is not listed with live bills', $a, 'GET', $bwBase . '/invoices?kind=bill', null, 200,
    static fn(array $v): bool => count(array_filter($v['invoices'], static fn(array $r): bool =>
        str_starts_with((string)$r['number'], 'HB-GONE'))) === 0);
$t->check('archived history is not in the attention list', $a, 'GET', $bwBase . '/invoices?status=attention', null, 200,
    static fn(array $v): bool => count(array_filter($v['invoices'], static fn(array $r): bool =>
        str_starts_with((string)$r['number'], 'HB-GONE'))) === 0);
$bwArchived = [];
foreach ($t->check('archived history is listed on request', $a, 'GET', $bwBase . '/invoices?kind=bill&status=archived',
    null, 200, static fn(array $v): bool => count($v['invoices']) === 2
        && array_unique(array_column($v['invoices'], 'status')) === ['archived'])['invoices'] ?? [] as $row) {
    $bwArchived[strtoupper((string)$row['number'])] = $row;
}
$bwGoneId = (int)($bwArchived[strtoupper('HB-GONE-' . $tag)]['id'] ?? 0);
$bwGone = $t->check('archived detail is read-only history with its deletion instant', $a, 'GET',
    $bwBase . '/invoices/' . $bwGoneId, null, 200,
    static fn(array $v): bool => $v['invoice']['status'] === 'archived'
        && (int)$v['invoice']['total_minor'] === 11000 && (int)$v['invoice']['remaining_minor'] === 0
        && $v['obligationId'] === null && count($v['lines']) === 1
        && $v['sourceEvidence']['status'] === 'paid'
        && $v['sourceEvidence']['deletedAt'] === '2024-05-01T10:20:30Z');
$t->checkModule('archived bills created no payable', $a, 'librefinance_obligations',
    'GET', $bwBase . '/obligations?kind=payable', null, 200,
    static fn(array $v): bool => count($v['obligations']) === 3);
$t->check('archived bills created no journal entry', $a, 'GET', $bwBase . '/journals', null, 200,
    static fn(array $v): bool => ($v['journals'] ?? null) === []);
$t->checkModule('archived history cannot be cancelled', $a, 'librefinance_invoicing', 'POST',
    $bwBase . '/invoices/' . $bwGoneId . '/cancel',
    ['expectedVersion' => (int)($bwGone['invoice']['version'] ?? 0), 'reason' => 'Synthetic'], 409);
$t->checkModule('archived history cannot be reclassified', $a, 'librefinance_invoicing', 'PUT',
    $bwBase . '/invoices/' . $bwGoneId . '/category',
    ['expectedVersion' => (int)($bwGone['invoice']['version'] ?? 0), 'categoryId' => null], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invoice_archived');
$t->checkModule('identical archived replay is a no-op', $a, $app, 'POST', $bwBase . '/import',
    ['exportJson' => $bwArchiveJson, 'previewHash' => $bwArchivePreview['previewHash'],
        'planHash' => $bwArchivePlan['planHash'], 'confirmed' => true], 200,
    static fn(array $v): bool => $v['created'] === 0 && $v['replayed'] === 2);

// An active required bill custom field cannot be supplied by an export: a new
// bill is blocked at preview, while an already mapped bill stays replayable.
$t->check('define an active required bill custom field', $a, 'POST',
    $bwBase . '/custom-fields/bill', ['key' => 'synthetic_bill_ref',
        'label' => 'Synthetic bill ref', 'type' => 'text', 'required' => true], 201);
$t->checkModule('a new bill is blocked by a required bill custom field', $a, $app, 'POST',
    $bwBase . '/mapping-plan', ['exportJson' => json_encode($bwFixture([
        'bills' => [$bwBill('needsfield')]]), JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === false
        && in_array('required_custom_field', $v['records'][0]['reasons'], true));
$t->checkModule('an already mapped bill stays replayable under the required field', $a, $app,
    'POST', $bwBase . '/mapping-plan', ['exportJson' => $bwJson], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === true);
$t->checkModule('coverage counts the mapped bills', $a, $app, 'GET',
    $bwBase . '/coverage?sourceCompanyId=' . $bwCo, null, 200,
    static fn(array $v): bool => $v['kinds']['bill']['mapped'] === 6
        && $v['kinds']['bill']['targetPresent'] === 6
        && in_array('paymentTransactions', $v['unsupportedSourceFields']['bill'], true));

// Follow-up settlement through the native allocation path: the imported partial
// bill is payable ONLY for its evidenced outstanding amount, consistently on the
// invoice and the payable; the historical paid evidence is never paid twice.
$bwChart = [];
foreach ($t->check('read chart of the bill workspace', $a, 'GET', $bwBase . '/accounts', null, 200)['accounts'] as $acc) {
    $bwChart[$acc['code']] = (int)$acc['id'];
}
$bwPartialId = 0;
foreach ($bwList['invoices'] as $row) {
    if ((int)$row['total_minor'] === 20000) { $bwPartialId = (int)$row['id']; }
}
$bwPost = static fn(string $key, int $amount): array => $t->check('post bank outflow ' . $key, $a,
    'POST', $bwBase . '/journals', ['debitId' => $bwChart['5000'], 'creditId' => $bwChart['1000'],
        'amountMinor' => $amount, 'date' => '2026-11-20', 'memo' => 'Synthetic bill payment',
        'externalKey' => 'bw:' . $key . ':' . $tag], 201);
$bwAllocate = static fn(int $invoice, array $journal, int $amount, int $status, ?callable $check = null)
    => $t->checkModule('allocate ' . $amount . ' to bill ' . $invoice, $a, 'librefinance_invoicing',
        'POST', $bwBase . '/invoices/' . $invoice . '/allocations',
        ['journalId' => (int)$journal['id'], 'bankAccountId' => $bwChart['1000'],
            'amountMinor' => $amount], $status, $check);
$bwRemaining = static fn(string $label, int $invoice, int $evidence, int $remaining)
    => $t->checkModule($label, $a, 'librefinance_invoicing', 'GET', $bwBase . '/invoices/' . $invoice,
        null, 200, static fn(array $v): bool => (int)$v['invoice']['historical_paid_minor'] === $evidence
            && (int)$v['invoice']['remaining_minor'] === $remaining
            && (int)$v['invoice']['paid_minor'] === ($remaining === 0 ? (int)$v['invoice']['total_minor'] - $evidence : 0));
$bwRemaining('open bill exposes its full remaining balance', $bwOpenId, 0, 11000);
$bwRemaining('partial bill exposes evidence apart from settlements and a 15000 remainder', $bwPartialId, 5000, 15000);
// Control: the open bill is payable for its full total.
$bwAllocate($bwOpenId, $bwPost('open', 11000), 11000, 201,
    static fn(array $v): bool => $v['status'] === 'paid' && $v['paidMinor'] === 11000);
// The partial bill cannot be paid beyond the outstanding 15000 (5000 already paid historically).
$bwAllocate($bwPartialId, $bwPost('over', 20000), 20000, 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invoice_overpayment');
$bwAllocate($bwPartialId, $bwPost('rest', 15000), 15000, 201,
    static fn(array $v): bool => $v['status'] === 'paid' && $v['paidMinor'] === 15000);
$t->checkModule('invoice and payable stay consistent after settling the outstanding amount',
    $a, 'librefinance_obligations', 'GET', $bwBase . '/obligations?kind=payable', null, 200,
    static fn(array $v): bool => count(array_filter($v['obligations'], static fn(array $r): bool =>
        $r['status'] === 'settled' && $r['paid_minor'] === $r['amount_minor'])) === 2);
$t->checkModule('the partial bill is paid and keeps its historical evidence unchanged', $a,
    'librefinance_invoicing', 'GET', $bwBase . '/invoices/' . $bwPartialId, null, 200,
    static fn(array $v): bool => $v['invoice']['status'] === 'paid'
        && (int)$v['invoice']['total_minor'] === 20000
        && (int)$v['invoice']['historical_paid_minor'] === 5000
        && (int)$v['invoice']['remaining_minor'] === 0);
$bwRemaining('the settled open bill shows zero remaining', $bwOpenId, 0, 0);

// Historical SALES invoices: the same evidence contract as bills, with a
// customer and a receivable. Balances come only from the evidenced outstanding
// amount; paid evidence stays in review; nothing is settled, journaled or sent.
$swSpace = $t->check('create workspace for historical sales invoices', $a, 'POST', '/spaces',
    ['name' => 'Synthetic historical sales', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$swBase = '/spaces/' . (int)$swSpace['id'];
$swCo = 'sale-' . $tag;
$swFixture = static fn(array $extra): array => array_replace([
    'format' => 'librefinance.normalized.v1',
    'source' => ['system' => 'generic', 'companyId' => $swCo],
    'contacts' => [], 'categories' => [],
], $extra);
$swCustomer = ['sourceId' => 'customer-1', 'name' => 'Synthetic customer', 'kind' => 'customer',
    'email' => null, 'taxId' => null];
$swVat = ['sourceId' => 'vat-1', 'code' => 'SALEVAT' . strtoupper($tag),
    'label' => 'Synthetic sales VAT', 'country' => 'BR', 'region' => null, 'kind' => 'vat',
    'rateBps' => 1000, 'inclusive' => false, 'validFrom' => '2020-01-01',
    'validThrough' => null, 'sourceRef' => 'synthetic-evidence'];
$swCatalogJson = json_encode($swFixture(['contacts' => [$swCustomer], 'taxRules' => [$swVat]]),
    JSON_THROW_ON_ERROR);
$swCatalogPlan = $t->checkModule('catalog plan for customer and tax rule', $a, $app, 'POST',
    $swBase . '/mapping-plan', ['exportJson' => $swCatalogJson], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === true);
$swCatalogPreview = $t->checkModule('sales catalog preview', $a, $app, 'POST',
    $swBase . '/preview', ['exportJson' => $swCatalogJson], 200);
$t->checkModule('sales catalog applies customer and tax rule', $a, $app, 'POST',
    $swBase . '/import', ['exportJson' => $swCatalogJson,
        'previewHash' => $swCatalogPreview['previewHash'],
        'planHash' => $swCatalogPlan['planHash'], 'confirmed' => true], 200,
    static fn(array $v): bool => $v['created'] === 2 && $v['complete'] === true);
$swInvoice = static fn(string $id, array $over = []): array => [...[
    'sourceId' => $id, 'number' => 'HS-' . strtoupper($id) . '-' . $tag,
    'customerSourceId' => 'customer-1', 'issueOn' => '2024-03-10', 'dueOn' => '2024-04-10',
    'reference' => 'SO-' . $id, 'currency' => 'BRL', 'currencyScale' => 2, 'status' => 'open',
    'totalMinor' => 11000, 'subtotalMinor' => 10000, 'taxMinor' => 1000, 'paidMinor' => 0,
    'country' => 'BR', 'region' => null, 'unmappedFields' => ['attachments'],
    'lines' => [['sourceId' => $id . '-l1', 'description' => 'Synthetic goods', 'quantity' => 2,
        'unitPriceMinor' => 5000, 'discountMinor' => 0, 'taxRuleSourceIds' => ['vat-1']]],
], ...$over];
$swPartial = $swInvoice('partial', ['status' => 'partial', 'totalMinor' => 20000,
    'subtotalMinor' => 20000, 'taxMinor' => 0, 'paidMinor' => 5000,
    'lines' => [['sourceId' => 'partial-l1', 'description' => 'Synthetic services', 'quantity' => 1,
        'unitPriceMinor' => 20000, 'discountMinor' => 0, 'taxRuleSourceIds' => []]]]);
$swReviewJson = json_encode($swFixture(['salesInvoices' => [
    $swInvoice('paid', ['status' => 'paid', 'paidMinor' => 11000]),
    $swInvoice('paidopen', ['status' => 'paid', 'paidMinor' => 100]),
    $swInvoice('unknown', ['status' => 'void', 'paidMinor' => null]),
    $swInvoice('noevidence', ['paidMinor' => null]),
    $swInvoice('contradict', ['paidMinor' => 100]),
    $swInvoice('overpaid', ['status' => 'partial', 'paidMinor' => 12000]),
]]), JSON_THROW_ON_ERROR);
$t->checkModule('paid, inconsistent and unknown sales invoices need review, never settled',
    $a, $app, 'POST', $swBase . '/mapping-plan', ['exportJson' => $swReviewJson], 200,
    static function (array $v): bool {
        $by = [];
        foreach ($v['records'] as $r) { $by[$r['sourceId']] = $r; }
        return ($v['ready'] ?? null) === false
            && $by['paid']['state'] === 'create_candidate'
            && $by['paid']['reasons'] === []
            && $by['paidopen']['reasons'] === ['invoice_payment_inconsistent']
            && $by['unknown']['reasons'] === ['invoice_status_unknown']
            && $by['noevidence']['reasons'] === ['invoice_payment_evidence_missing']
            && $by['contradict']['reasons'] === ['invoice_payment_inconsistent']
            && in_array('invoice_payment_inconsistent', $by['overpaid']['reasons'], true);
    });
$t->checkModule('a sales total that differs from the native calculation is a conflict', $a,
    $app, 'POST', $swBase . '/mapping-plan', ['exportJson' => json_encode($swFixture([
        'salesInvoices' => [$swInvoice('wrong', ['totalMinor' => 11001])]]), JSON_THROW_ON_ERROR)],
    200, static fn(array $v): bool => ($v['ready'] ?? null) === false
        && in_array('invoice_total_mismatch', $v['records'][0]['reasons'], true));
$t->checkModule('a currency mismatch blocks a sales invoice', $a, $app, 'POST',
    $swBase . '/mapping-plan', ['exportJson' => json_encode($swFixture([
        'salesInvoices' => [$swInvoice('usd', ['currency' => 'USD'])]]), JSON_THROW_ON_ERROR)],
    200, static fn(array $v): bool => ($v['ready'] ?? null) === false
        && in_array('currency_mismatch', $v['records'][0]['reasons'], true));
$t->checkModule('a sales invoice without a mapped customer is a missing relation', $a, $app,
    'POST', $swBase . '/mapping-plan', ['exportJson' => json_encode($swFixture([
        'salesInvoices' => [$swInvoice('orphan', ['customerSourceId' => 'customer-404'])]]),
        JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => $v['records'][0]['state'] === 'missing_relation'
        && in_array('invoice_customer_not_imported', $v['records'][0]['reasons'], true));
$t->checkModule('a sales invoice with an unmapped tax rule is a missing relation', $a, $app,
    'POST', $swBase . '/mapping-plan', ['exportJson' => json_encode($swFixture([
        'salesInvoices' => [$swInvoice('notax', ['lines' => [['description' => 'X', 'quantity' => 1,
            'unitPriceMinor' => 100, 'taxRuleSourceIds' => ['vat-404']]]])]]),
        JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => $v['records'][0]['state'] === 'missing_relation'
        && in_array('invoice_tax_rule_not_imported', $v['records'][0]['reasons'], true));
$t->check('workspace has no sales invoice before the confirmed apply', $a, 'GET',
    $swBase . '/invoices?kind=invoice', null, 200,
    static fn(array $v): bool => ($v['invoices'] ?? null) === []);
$swJson = json_encode($swFixture(['salesInvoices' => [$swInvoice('open'), $swPartial]]),
    JSON_THROW_ON_ERROR);
$swPlan = $t->checkModule('open and partial sales invoices plan as create candidates', $a, $app,
    'POST', $swBase . '/mapping-plan', ['exportJson' => $swJson], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === true
        && $v['counts']['create_candidate'] === 2);
$swPreview = $t->checkModule('sales preview is new and ready', $a, $app, 'POST',
    $swBase . '/preview', ['exportJson' => $swJson], 200,
    static fn(array $v): bool => $v['ready'] === true && $v['counts']['new'] === 2);
$t->checkModule('another user cannot plan sales invoices in a foreign workspace', $b, $app,
    'POST', $swBase . '/mapping-plan', ['exportJson' => $swJson], 404);
$t->checkModule('another user cannot apply sales invoices in a foreign workspace', $b, $app,
    'POST', $swBase . '/import', ['exportJson' => $swJson,
        'previewHash' => $swPreview['previewHash'], 'planHash' => $swPlan['planHash'],
        'confirmed' => true], 404);
$t->checkModule('sales invoices are never applied without explicit confirmation', $a, $app,
    'POST', $swBase . '/import', ['exportJson' => $swJson,
        'previewHash' => $swPreview['previewHash'], 'planHash' => $swPlan['planHash'],
        'confirmed' => false], 422);
$t->checkModule('sales invoices are never applied as an unbound whole batch', $a, $app, 'POST',
    $swBase . '/import', ['exportJson' => $swJson, 'previewHash' => $swPreview['previewHash'],
        'confirmed' => true], 422);

// Rollback: a native invoice takes a planned number after the plan was confirmed.
// The batch fails closed and nothing from it (not even the other row) remains.
$swTaken = $swInvoice('partial')['number'];
$t->checkModule('create a native sales invoice that takes a planned number', $a,
    'librefinance_invoicing', 'POST', $swBase . '/invoices', [
        'number' => $swTaken, 'kind' => 'invoice',
        'contactId' => 0 + (int)($t->check('read customer', $a, 'GET', $swBase . '/contacts', null,
            200)['contacts'][0]['id'] ?? 0),
        'issueOn' => '2024-03-10', 'dueOn' => '2024-04-10', 'country' => 'BR',
        'lines' => [['description' => 'Synthetic native sale', 'quantity' => 1,
            'unitPriceMinor' => 500, 'taxRuleId' => null]]], 201);
$t->checkModule('a batch hitting a taken sales number fails closed', $a, $app, 'POST',
    $swBase . '/import', ['exportJson' => $swJson, 'previewHash' => $swPreview['previewHash'],
        'planHash' => $swPlan['planHash'], 'confirmed' => true], 409);
$t->check('rollback left only the native invoice', $a, 'GET', $swBase . '/invoices?kind=invoice',
    null, 200, static fn(array $v): bool => count($v['invoices']) === 1
        && $v['invoices'][0]['number'] === strtoupper($swTaken)
        && (int)$v['invoices'][0]['total_minor'] === 500);
$t->checkModule('a sales number in use is a conflict at planning', $a, $app, 'POST',
    $swBase . '/mapping-plan', ['exportJson' => $swJson], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === false
        && in_array('invoice_number_in_use', $v['records'][1]['reasons'], true));

// With the number free again (a distinct partial document) the confirmed batch applies.
$swPartial2 = $swInvoice('partial2', ['status' => 'partial', 'totalMinor' => 20000,
    'subtotalMinor' => 20000, 'taxMinor' => 0, 'paidMinor' => 5000,
    'lines' => $swPartial['lines']]);
$swJson2 = json_encode($swFixture(['salesInvoices' => [$swInvoice('open'), $swPartial2]]),
    JSON_THROW_ON_ERROR);
$swPlan2 = $t->checkModule('replanned sales batch is ready', $a, $app, 'POST',
    $swBase . '/mapping-plan', ['exportJson' => $swJson2], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === true);
$swPreview2 = $t->checkModule('replanned sales preview', $a, $app, 'POST', $swBase . '/preview',
    ['exportJson' => $swJson2], 200);
$t->checkModule('confirmed sales batch writes invoices, receivables and origin mappings', $a,
    $app, 'POST', $swBase . '/import', ['exportJson' => $swJson2,
        'previewHash' => $swPreview2['previewHash'], 'planHash' => $swPlan2['planHash'],
        'confirmed' => true], 200,
    static fn(array $v): bool => $v['created'] === 2 && $v['complete'] === true);
$swList = $t->check('imported sales invoices keep exact amounts and issued status', $a, 'GET',
    $swBase . '/invoices?kind=invoice', null, 200, static function (array $v): bool {
        $totals = array_map(static fn(array $r): int => (int)$r['total_minor'], $v['invoices']);
        sort($totals);
        return count($v['invoices']) === 3 && $totals === [500, 11000, 20000];
    });
$swOpenId = 0;
$swPartialId = 0;
foreach ($swList['invoices'] as $row) {
    if ((int)$row['total_minor'] === 11000) { $swOpenId = (int)$row['id']; }
    if ((int)$row['total_minor'] === 20000) { $swPartialId = (int)$row['id']; }
}
$t->checkModule('sales invoice carries its durable verified origin identity', $a,
    'librefinance_invoicing', 'GET', $swBase . '/invoice-origin-identities?'
    . http_build_query(['sourceNamespace' => 'generic', 'sourceCompany' => $swCo,
        'resource' => 'invoice', 'sourceRecordId' => 'open']), null, 200,
    static fn(array $v): bool => $v['status'] === 'verified' && $v['invoiceId'] === $swOpenId);
$t->checkModule('receivables keep the document total with historical evidence and no settlement',
    $a, 'librefinance_obligations', 'GET', $swBase . '/obligations?kind=receivable', null, 200,
    static function (array $v): bool {
        $imported = array_values(array_filter($v['obligations'], static fn(array $r): bool =>
            in_array((int)$r['amount_minor'], [11000, 20000], true)));
        $remaining = array_map(static fn(array $r): int =>
            (int)$r['amount_minor'] - (int)$r['paid_minor'], $imported);
        sort($remaining);
        return count($imported) === 2 && $remaining === [11000, 15000];
    });
$t->check('importing sales invoices created no journal entry', $a, 'GET', $swBase . '/journals',
    null, 200, static fn(array $v): bool => ($v['journals'] ?? null) === []);
$t->checkModule('identical sales replay is a no-op without a duplicate', $a, $app, 'POST',
    $swBase . '/import', ['exportJson' => $swJson2, 'previewHash' => $swPreview2['previewHash'],
        'planHash' => $swPlan2['planHash'], 'confirmed' => true], 200,
    static fn(array $v): bool => $v['created'] === 0 && $v['replayed'] === 2);
$t->check('replay left exactly three sales invoices', $a, 'GET', $swBase . '/invoices?kind=invoice',
    null, 200, static fn(array $v): bool => count($v['invoices']) === 3);
$t->checkModule('a changed source sales invoice is a conflict, never an overwrite', $a, $app,
    'POST', $swBase . '/mapping-plan', ['exportJson' => json_encode($swFixture([
        'salesInvoices' => [$swInvoice('open', ['reference' => 'SO-CHANGED']), $swPartial2]]),
        JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === false
        && in_array('source_record_changed', $v['records'][0]['reasons'], true));
$t->checkModule('a sales number owned by another origin is a conflict', $a, $app, 'POST',
    $swBase . '/mapping-plan', ['exportJson' => json_encode($swFixture([
        'salesInvoices' => [$swInvoice('copy', ['number' => $swInvoice('open')['number']])]]),
        JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === false
        && in_array('invoice_number_in_use', $v['records'][0]['reasons'], true));
$t->checkModule('coverage counts the mapped sales invoices', $a, $app, 'GET',
    $swBase . '/coverage?sourceCompanyId=' . $swCo, null, 200,
    static fn(array $v): bool => $v['kinds']['salesInvoice']['mapped'] === 2
        && $v['kinds']['salesInvoice']['targetPresent'] === 2
        && in_array('collectionActions', $v['unsupportedSourceFields']['salesInvoice'], true));
$swRemaining = static fn(string $label, int $invoice, int $evidence, int $remaining)
    => $t->checkModule($label, $a, 'librefinance_invoicing', 'GET', $swBase . '/invoices/' . $invoice,
        null, 200, static fn(array $v): bool => (int)$v['invoice']['historical_paid_minor'] === $evidence
            && (int)$v['invoice']['remaining_minor'] === $remaining
            && (int)$v['invoice']['paid_minor'] === 0);
$swRemaining('open sales invoice exposes its full remaining balance', $swOpenId, 0, 11000);
$swRemaining('partial sales invoice exposes evidence apart from settlements', $swPartialId, 5000, 15000);

// Follow-up collection through the native allocation path only: the imported
// partial invoice is collectable ONLY for its evidenced outstanding amount.
$swChart = [];
foreach ($t->check('read chart of the sales workspace', $a, 'GET', $swBase . '/accounts', null,
    200)['accounts'] as $acc) {
    $swChart[$acc['code']] = (int)$acc['id'];
}
$swPost = static fn(string $key, int $amount): array => $t->check('post bank inflow ' . $key, $a,
    'POST', $swBase . '/journals', ['debitId' => $swChart['1000'], 'creditId' => $swChart['4000'],
        'amountMinor' => $amount, 'date' => '2026-11-20', 'memo' => 'Synthetic sales receipt',
        'externalKey' => 'sw:' . $key . ':' . $tag], 201);
$swAllocate = static fn(int $invoice, array $journal, int $amount, int $status, ?callable $check = null)
    => $t->checkModule('allocate ' . $amount . ' to sales invoice ' . $invoice, $a,
        'librefinance_invoicing', 'POST', $swBase . '/invoices/' . $invoice . '/allocations',
        ['journalId' => (int)$journal['id'], 'bankAccountId' => $swChart['1000'],
            'amountMinor' => $amount], $status, $check);
$swAllocate($swPartialId, $swPost('over', 20000), 20000, 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invoice_overpayment');
$swAllocate($swPartialId, $swPost('rest', 15000), 15000, 201,
    static fn(array $v): bool => $v['status'] === 'paid' && $v['paidMinor'] === 15000);
$t->checkModule('the partial sales invoice is paid and keeps its historical evidence', $a,
    'librefinance_invoicing', 'GET', $swBase . '/invoices/' . $swPartialId, null, 200,
    static fn(array $v): bool => $v['invoice']['status'] === 'paid'
        && (int)$v['invoice']['historical_paid_minor'] === 5000
        && (int)$v['invoice']['remaining_minor'] === 0);

// Original document evidence (#435): exact number, notes and verified order reference are
// stored next to the native document, replay is idempotent, a changed replay is rejected.
$seMarkup = '<script>alert("x")</script> & <b>nota</b>';
$seRow = $swInvoice('evid', ['sourceNumber' => ' Orig-Nº 00042/a ', 'notes' => $seMarkup,
    'orderReference' => 'po-9001']);
$seJson = json_encode($swFixture(['salesInvoices' => [$seRow]]), JSON_THROW_ON_ERROR);
$seJournalsBefore = $t->check('journals before the evidence import', $a, 'GET', $swBase . '/journals', null, 200)['journals'];
$sePlan = $t->checkModule('a sales invoice with source evidence plans as a create candidate', $a, $app,
    'POST', $swBase . '/mapping-plan', ['exportJson' => $seJson], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === true && $v['records'][0]['state'] === 'create_candidate');
$sePreview = $t->checkModule('source evidence preview', $a, $app, 'POST', $swBase . '/preview',
    ['exportJson' => $seJson], 200);
$t->checkModule('confirmed batch stores the source evidence', $a, $app, 'POST', $swBase . '/import',
    ['exportJson' => $seJson, 'previewHash' => $sePreview['previewHash'],
        'planHash' => $sePlan['planHash'], 'confirmed' => true], 200,
    static fn(array $v): bool => $v['created'] === 1 && $v['complete'] === true);
$seId = 0;
foreach ($t->check('read the evidence invoice', $a, 'GET', $swBase . '/invoices?kind=invoice', null, 200)['invoices'] as $row) {
    if ($row['number'] === strtoupper($seRow['number'])) { $seId = (int)$row['id']; }
}
$seDetail = static fn(string $label, ?callable $check = null) => $t->checkModule($label, $a,
    'librefinance_invoicing', 'GET', $swBase . '/invoices/' . $seId, null, 200, $check);
$seExpected = ['number' => ' Orig-Nº 00042/a ', 'notes' => $seMarkup, 'orderReference' => 'po-9001',
    'status' => 'open', 'reference' => 'SO-evid'];
$seDetail('source evidence is exact, the markup is verbatim text and the native number is untouched',
    static fn(array $v): bool => $v['sourceEvidence'] === $seExpected
        && $v['invoice']['number'] === strtoupper($seRow['number'])
        && (int)$v['invoice']['total_minor'] === 11000 && $v['invoice']['issue_on'] === '2024-03-10'
        && $v['invoice']['due_on'] === '2024-04-10' && (int)$v['invoice']['remaining_minor'] === 11000
        && (int)$v['invoice']['paid_minor'] === 0 && $v['invoice']['status'] === 'issued');
$t->checkModule('identical evidence replay is a no-op', $a, $app, 'POST', $swBase . '/import',
    ['exportJson' => $seJson, 'previewHash' => $sePreview['previewHash'],
        'planHash' => $sePlan['planHash'], 'confirmed' => true], 200,
    static fn(array $v): bool => $v['created'] === 0 && $v['replayed'] === 1);
$t->checkModule('a conflicting evidence replay is rejected at planning', $a, $app, 'POST',
    $swBase . '/mapping-plan', ['exportJson' => json_encode($swFixture(['salesInvoices' => [
        $swInvoice('evid', ['sourceNumber' => 'OTHER-1', 'notes' => 'changed', 'orderReference' => 'po-1'])]]),
        JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === false
        && in_array('source_record_changed', $v['records'][0]['reasons'], true));
$t->checkModule('a conflicting replay of the old plan is refused and writes nothing', $a, $app, 'POST',
    $swBase . '/import', ['exportJson' => json_encode($swFixture(['salesInvoices' => [
        $swInvoice('evid', ['notes' => 'changed'])]]), JSON_THROW_ON_ERROR),
        'previewHash' => $sePreview['previewHash'], 'planHash' => $sePlan['planHash'],
        'confirmed' => true], 409);
$seDetail('the evidence is unchanged after the conflicting replay and the balance is intact',
    static fn(array $v): bool => $v['sourceEvidence'] === $seExpected
        && (int)$v['invoice']['remaining_minor'] === 11000);
$t->check('the evidence import created no journal entry', $a, 'GET', $swBase . '/journals', null, 200,
    static fn(array $v): bool => $v['journals'] === $seJournalsBefore);

// Notes sent only after the first import: the replay is unchanged and fills the empty notes once, over
// several lines; later different notes never overwrite them.
$snApply = static function (string $label, array $row, callable $check) use ($t, $a, $app, $swBase, $swFixture): void {
    $json = json_encode($swFixture(['salesInvoices' => [$row]]), JSON_THROW_ON_ERROR);
    $plan = $t->checkModule($label . ': plan', $a, $app, 'POST', $swBase . '/mapping-plan', ['exportJson' => $json], 200,
        static fn(array $v): bool => ($v['ready'] ?? null) === true);
    $preview = $t->checkModule($label . ': preview', $a, $app, 'POST', $swBase . '/preview', ['exportJson' => $json], 200);
    $t->checkModule($label, $a, $app, 'POST', $swBase . '/import', ['exportJson' => $json,
        'previewHash' => $preview['previewHash'], 'planHash' => $plan['planHash'], 'confirmed' => true], 200, $check);
};
$snRow = $swInvoice('latenotes');
$snApply('an invoice imported without notes', $snRow, static fn(array $v): bool => $v['created'] === 1);
$snId = 0;
foreach ($t->check('read the late-notes invoice', $a, 'GET', $swBase . '/invoices?kind=invoice', null, 200)['invoices'] as $row) {
    if ($row['number'] === strtoupper($snRow['number'])) { $snId = (int)$row['id']; }
}
$snNotes = "Cooperado: Teste, CPF: 00000000191, Valor: R$ 10,00\n\tCooperado: Outro, CPF: 00000000272, Valor: R$ 5,00";
$snApply('the same invoice with notes replays unchanged and fills its empty notes', $snRow + ['notes' => $snNotes],
    static fn(array $v): bool => $v['created'] === 0 && $v['replayed'] === 1
        && ($v['items'][0]['notesFilled'] ?? false) === true);
$t->checkModule('the filled notes keep their lines exactly', $a, 'librefinance_invoicing', 'GET',
    $swBase . '/invoices/' . $snId, null, 200,
    static fn(array $v): bool => ($v['sourceEvidence']['notes'] ?? null) === $snNotes
        && (int)$v['invoice']['remaining_minor'] === 11000);
$snApply('different notes later never overwrite the stored notes', $snRow + ['notes' => 'other text'],
    static fn(array $v): bool => $v['created'] === 0 && $v['replayed'] === 1
        && !array_key_exists('notesFilled', $v['items'][0]));
$t->checkModule('the stored notes are unchanged', $a, 'librefinance_invoicing', 'GET',
    $swBase . '/invoices/' . $snId, null, 200,
    static fn(array $v): bool => ($v['sourceEvidence']['notes'] ?? null) === $snNotes);

// A billing address sent only after the first contact import: the replay is unchanged (not a conflict)
// and fills the address of a contact that has none; a stored address is never overwritten and no
// other contact field changes.
$caApply = static function (string $label, array $contacts, callable $check) use ($t, $a, $app, $swBase, $swFixture): void {
    $json = json_encode($swFixture(['contacts' => $contacts]), JSON_THROW_ON_ERROR);
    $plan = $t->checkModule($label . ': plan', $a, $app, 'POST', $swBase . '/mapping-plan', ['exportJson' => $json], 200,
        static fn(array $v): bool => ($v['ready'] ?? null) === true);
    $preview = $t->checkModule($label . ': preview', $a, $app, 'POST', $swBase . '/preview', ['exportJson' => $json], 200,
        static fn(array $v): bool => !in_array('source_record_changed', array_column($v['issues'] ?? [], 'reason'), true));
    $t->checkModule($label, $a, $app, 'POST', $swBase . '/import', ['exportJson' => $json,
        'previewHash' => $preview['previewHash'], 'planHash' => $plan['planHash'], 'confirmed' => true], 200, $check);
};
$caLate = ['sourceId' => 'addr-late', 'name' => 'Synthetic late-address customer', 'kind' => 'customer',
    'email' => 'late-address@example.invalid', 'taxId' => null];
$caKept = ['sourceId' => 'addr-kept', 'name' => 'Synthetic kept-address customer', 'kind' => 'customer',
    'email' => null, 'taxId' => null];
$caStored = ['line1' => 'Rua Sintética, 10', 'city' => 'Cidade Exemplo', 'region' => 'SP',
    'postalCode' => '00000-000', 'country' => 'BR'];
$caSent = ['line1' => 'Avenida Exemplo, 200, Sala 3', 'line2' => 'Bloco B', 'city' => 'Outra Cidade',
    'region' => 'RJ', 'postalCode' => '11111-111', 'country' => 'BR'];
$caApply('contacts imported, one without and one with a billing address',
    [$caLate, $caKept + ['billingAddress' => $caStored]],
    static fn(array $v): bool => $v['created'] === 2);
$caApply('the same contacts with an address replay unchanged and fill only the missing address',
    [$caLate + ['billingAddress' => $caSent], $caKept + ['billingAddress' => $caSent]],
    static function (array $v): bool {
        $items = array_column($v['items'], null, 'sourceId');
        return $v['created'] === 0 && $v['replayed'] === 2
            && ($items['addr-late']['result'] ?? null) === 'replayed'
            && ($items['addr-late']['addressFilled'] ?? false) === true
            && ($items['addr-kept']['result'] ?? null) === 'replayed'
            && !array_key_exists('addressFilled', $items['addr-kept']);
    });
$caEmpty = ['line1' => null, 'line2' => null, 'city' => null, 'region' => null, 'postalCode' => null,
    'country' => null];
$t->check('the late address is filled exactly and the stored address is kept', $a, 'GET', $swBase . '/contacts',
    null, 200, static function (array $v) use ($caSent, $caStored, $caEmpty): bool {
        $byName = array_column($v['contacts'], null, 'name');
        $late = $byName['Synthetic late-address customer'] ?? null;
        $kept = $byName['Synthetic kept-address customer'] ?? null;
        return $late !== null && $kept !== null
            && $late['profile']['billingAddress'] === $caSent
            && $late['profile']['shippingAddress'] === $caEmpty
            && $late['profile']['phone'] === null
            && $late['email'] === 'late-address@example.invalid' && $late['kind'] === 'customer'
            && $kept['profile']['billingAddress'] === array_replace($caEmpty, $caStored);
    });
$caApply('a later different address never overwrites the filled address',
    [$caLate + ['billingAddress' => $caStored]],
    static fn(array $v): bool => $v['created'] === 0 && $v['replayed'] === 1
        && !array_key_exists('addressFilled', $v['items'][0]));
$t->check('the filled address is unchanged', $a, 'GET', $swBase . '/contacts', null, 200,
    static fn(array $v): bool => (array_column($v['contacts'], null, 'name')['Synthetic late-address customer']
        ['profile']['billingAddress'] ?? null) === $caSent);
$t->checkModule('a renamed contact with an address is still a changed source record', $a, $app, 'POST',
    $swBase . '/mapping-plan', ['exportJson' => json_encode($swFixture(['contacts' => [
        ['name' => 'Synthetic renamed customer'] + $caLate + ['billingAddress' => $caSent]]]),
        JSON_THROW_ON_ERROR)], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === false
        && in_array('source_record_changed', $v['records'][0]['reasons'], true));
$t->checkModule('a user without invoice access cannot read the source evidence', $b,
    'librefinance_invoicing', 'GET', $swBase . '/invoices/' . $seId, null, 404,
    static fn(array $v): bool => !array_key_exists('sourceEvidence', $v));
$t->checkModule('a document imported without evidence keeps null evidence fields', $a,
    'librefinance_invoicing', 'GET', $swBase . '/invoices/' . $swOpenId, null, 200,
    static fn(array $v): bool => $v['sourceEvidence'] === ['number' => null, 'notes' => null,
        'orderReference' => null, 'status' => 'open', 'reference' => 'SO-open']);
$t->checkModule('invalid source evidence is rejected at planning', $a, $app, 'POST',
    $swBase . '/mapping-plan', ['exportJson' => json_encode($swFixture(['salesInvoices' => [
        $swInvoice('badevid', ['sourceNumber' => str_repeat('x', 81)])]]), JSON_THROW_ON_ERROR)], 422);

// A historical PAID sales invoice is recorded by evidence only: paid status, zero
// remaining, a settled receivable with no settlement row, no journal, no allocation.
$swPaidRow = $swInvoice('paidok', ['status' => 'paid', 'paidMinor' => 11000]);
$swPaidJson = json_encode($swFixture(['salesInvoices' => [$swPaidRow]]), JSON_THROW_ON_ERROR);
$swPaidPlan = $t->checkModule('a consistent paid sales invoice plans as a create candidate', $a,
    $app, 'POST', $swBase . '/mapping-plan', ['exportJson' => $swPaidJson], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === true
        && $v['records'][0]['state'] === 'create_candidate');
$swPaidPreview = $t->checkModule('paid sales preview', $a, $app, 'POST', $swBase . '/preview',
    ['exportJson' => $swPaidJson], 200);
$t->checkModule('confirmed batch records the paid sales invoice by evidence only', $a, $app,
    'POST', $swBase . '/import', ['exportJson' => $swPaidJson,
        'previewHash' => $swPaidPreview['previewHash'], 'planHash' => $swPaidPlan['planHash'],
        'confirmed' => true], 200,
    static fn(array $v): bool => $v['created'] === 1 && $v['complete'] === true);
$swPaidId = 0;
foreach ($t->check('list sales invoices after the paid import', $a, 'GET',
    $swBase . '/invoices?kind=invoice', null, 200)['invoices'] as $row) {
    if ((int)$row['total_minor'] === 11000 && $row['status'] === 'paid') { $swPaidId = (int)$row['id']; }
}
$t->checkModule('the paid sales invoice has zero remaining and no allocation', $a,
    'librefinance_invoicing', 'GET', $swBase . '/invoices/' . $swPaidId, null, 200,
    static fn(array $v): bool => $v['invoice']['status'] === 'paid'
        && (int)$v['invoice']['paid_minor'] === 0
        && (int)$v['invoice']['historical_paid_minor'] === 11000
        && (int)$v['invoice']['remaining_minor'] === 0);
$swAllocate($swPaidId, $swPost('paidagain', 100), 100, 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invoice_not_issued');
$t->checkModule('the paid receivable is settled by evidence with no settlement row', $a,
    'librefinance_obligations', 'GET', $swBase . '/obligations?kind=receivable', null, 200,
    static fn(array $v): bool => count(array_filter($v['obligations'], static fn(array $r): bool =>
        (int)$r['amount_minor'] === 11000 && $r['status'] === 'settled'
        && (int)$r['paid_minor'] === 11000)) >= 1);

// Historical relationship preview (#360): read-only, deterministic, workspace bound.
$hrSpace = $t->check('create workspace for the historical relationship preview', $a, 'POST',
    '/spaces', ['name' => 'Synthetic historical relationships', 'kind' => 'organization',
        'currency' => 'BRL'], 201);
$hrBase = '/spaces/' . (int)$hrSpace['id'];
$hrWs = 'hr-' . $tag;
$hrEncode = static fn(mixed $v): string => json_encode($v, JSON_THROW_ON_ERROR
    | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
$hrRecord = static fn(string $id, string $kind, array $money, array $refs, array $observed): array => [
    'id' => $id, 'version' => 'v1', 'kind' => $kind, 'state' => 'active', 'createdAt' => null,
    'updatedAt' => null, 'money' => $money, 'references' => $refs, 'artifacts' => [],
    'fields' => ['observed' => (object)$observed]];
$hrMoney = static fn(string $minor): array => [['role' => 'amount', 'minor' => $minor,
    'currency' => 'BRL', 'scale' => 2]];
$hrRef = static fn(string $resource, string $id, string $role, string $type): array => [
    'workspaceId' => $hrWs, 'resource' => $resource, 'id' => $id, 'role' => $role, 'type' => $type];
$hrSettlement = static fn(string $id, string $type, string $minor, array $refs, array $extra = []): array =>
    $hrRecord($id, 'settlement', $hrMoney($minor), array_merge([$hrRef('accounts', 'acc-1', 'account', 'reference')], $refs),
        ['type' => $type, 'paid_at' => '2024-03-05 10:00:00', 'status' => 'paid'] + $extra);
$hrChunks = [
    'accounts' => [$hrRecord('acc-1', 'master_data', [], [], ['name' => 'Synthetic bank'])],
    'bills' => [$hrRecord('bill-1', 'commercial_document', $hrMoney('10000'), [],
        ['issued_at' => '2024-03-01', 'status' => 'open'])],
    'settlements' => [
        $hrSettlement('pay-1', 'expense', '4000', [$hrRef('bills', 'bill-1', 'bill', 'parent')],
            ['reference' => 'SHARED-1']),
        $hrSettlement('pay-2', 'expense', '1500', [$hrRef('bills', 'bill-1', 'bill', 'parent')],
            ['reference' => 'SHARED-1']),
    ],
];
$hrManifestChunks = [];
$hrResources = [];
$hrChunkTexts = [];
foreach ($hrChunks as $resource => $records) {
    $text = $hrEncode(['format' => 'librefinance.interchange.chunk.v1', 'id' => 'c-' . $resource,
        'workspaceId' => $hrWs, 'resource' => $resource, 'records' => $records]);
    $hrChunkTexts['c-' . $resource] = $text;
    $hrManifestChunks[] = ['id' => 'c-' . $resource, 'workspaceId' => $hrWs, 'resource' => $resource,
        'count' => count($records), 'bytes' => strlen($text), 'sha256' => hash('sha256', $text)];
    $hrResources[] = ['resource' => $resource, 'status' => 'complete', 'count' => count($records)];
}
foreach (['payments', 'transfers', 'reconciliations', 'bank_statement_lines', 'invoices'] as $resource) {
    $hrResources[] = ['resource' => $resource, 'status' => 'empty', 'count' => 0];
}
$hrManifest = $hrEncode(['format' => 'librefinance.interchange.v1',
    'source' => ['system' => 'generic', 'instanceId' => 'hr-inst', 'version' => '1'],
    'snapshotId' => 'hr-snap', 'cutoff' => '2024-12-31T00:00:00Z',
    'workspaces' => [['id' => $hrWs, 'resources' => $hrResources]],
    'chunks' => $hrManifestChunks, 'artifacts' => []]);
$hrBody = ['bundleJson' => $hrEncode(['manifest' => $hrManifest, 'chunks' => $hrChunkTexts])];
$hrPath = $hrBase . '/historical-relationships';

// Financial-state snapshot over the public API listings, taken with banking enabled so
// the banking collections are readable. It is compared before and after every preview call.
$t->check('enable banking for the financial state snapshot', $a, 'PUT',
    $hrBase . '/modules/librefinance_banking', ['enabled' => true], 200);
$hrSnapshot = static function (string $label) use ($t, $a, $app, $hrBase, $hrWs): array {
    return [
        'contacts' => $t->check($label . ' contacts', $a, 'GET', $hrBase . '/contacts', null, 200),
        'accounts' => $t->check($label . ' accounts', $a, 'GET', $hrBase . '/accounts', null, 200),
        'journals' => $t->check($label . ' journals and postings', $a, 'GET', $hrBase . '/journals', null, 200),
        'invoices' => $t->checkModule($label . ' invoices and bills', $a, $app, 'GET',
            $hrBase . '/invoices', null, 200),
        'payables' => $t->checkModule($label . ' payables, payments and allocations', $a,
            'librefinance_obligations', 'GET', $hrBase . '/obligations?kind=payable', null, 200),
        'receivables' => $t->checkModule($label . ' receivables, payments and allocations', $a,
            'librefinance_obligations', 'GET', $hrBase . '/obligations?kind=receivable', null, 200),
        'transactions' => $t->checkModule($label . ' bank transactions', $a, 'librefinance_banking',
            'GET', $hrBase . '/transactions', null, 200),
        'transfers' => $t->checkModule($label . ' transfers', $a, 'librefinance_banking',
            'GET', $hrBase . '/transfers', null, 200),
        'reconciliations' => $t->checkModule($label . ' reconciliations', $a, $app, 'GET',
            $hrBase . '/movement-reconciliation?sourceCompanyId=' . $hrWs, null, 200),
    ];
};
$hrBefore = $hrSnapshot('before the relationship preview');
$hrContactsBefore = $t->check('contacts before the relationship preview', $a, 'GET',
    $hrBase . '/contacts', null, 200);
$hrPlan = $t->checkModule('relationship preview classifies partial payment and shared reference', $a,
    $app, 'POST', $hrPath, $hrBody, 200,
    static fn(array $v): bool => $v['readOnly'] === true && $v['postingCreated'] === false
        && $v['paymentCreated'] === false && $v['reconciliationCreated'] === false
        && $v['sourceActivated'] === false && $v['complete'] === true
        && $v['counts']['economicEvents'] === 2 && $v['counts']['documentSettlements'] === 2
        && $v['controlTotalCheck']['status'] === 'matched'
        && $v['controlTotals'][0]['accountSourceId'] === 'acc-1'
        && $v['controlTotals'][0]['outflowMinor'] === '5500'
        && $v['controlTotals'][0]['netMinor'] === '-5500'
        && in_array('partial_payment', $v['items'][2]['evidence'], true)
        && in_array('shared_transaction_reference', $v['items'][2]['evidence'], true)
        && $v['items'][0]['allocation']['state'] === 'partial'
        && $v['items'][0]['allocation']['remainingMinor'] === '4500');
$t->checkModule('replaying the same bundle is deterministic', $a, $app, 'POST', $hrPath, $hrBody, 200,
    static fn(array $v): bool => $v['planHash'] === $hrPlan['planHash'] && $v === $hrPlan);
$t->checkModule('the plan is bounded and paged deterministically', $a, $app, 'POST', $hrPath,
    $hrBody + ['limit' => 2, 'offset' => 0], 200,
    static fn(array $v): bool => count($v['items']) === 2 && $v['nextOffset'] === 2
        && $v['planHash'] === $hrPlan['planHash']);
$t->checkModule('an oversized page is rejected', $a, $app, 'POST', $hrPath,
    $hrBody + ['limit' => 101], 422);
$t->checkModule('a malformed bundle is rejected', $a, $app, 'POST', $hrPath,
    ['bundleJson' => '{"manifest":"x"}'], 422);
$hrTampered = $hrChunkTexts;
$hrTampered['c-settlements'] = str_replace('4000', '4001', $hrTampered['c-settlements']);
$t->checkModule('a tampered chunk fails the interchange integrity check', $a, $app, 'POST', $hrPath,
    ['bundleJson' => $hrEncode(['manifest' => $hrManifest, 'chunks' => $hrTampered])], 422);
$t->check('viewer B added for the relationship preview', $a, 'POST', $hrBase . '/members',
    ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('a viewer without imports.read cannot preview relationships', $b, $app, 'POST',
    $hrPath, $hrBody, 403);
$t->check('viewer B removed after the relationship preview', $a, 'DELETE',
    $hrBase . '/members/' . $b, null, 200);
$t->checkModule('an outside user cannot preview relationships of a foreign workspace', $b, $app,
    'POST', $hrPath, $hrBody, 404);
$t->check('the relationship preview left the contacts unchanged', $a, 'GET',
    $hrBase . '/contacts', null, 200, static fn(array $v): bool => $v === $hrContactsBefore);
$t->checkModule('the relationship preview created no source mappings', $a, $app, 'GET',
    $hrBase . '/coverage?sourceCompanyId=' . $hrWs, null, 200,
    static fn(array $v): bool => ($v['sourceInventoryVerified'] ?? null) === false
        && array_sum(array_column($v['kinds'], 'mapped')) === 0);
// The general coverage above counts only catalogue kinds; the preview resolves
// transaction and transfer mappings, so those kinds are checked explicitly.
$t->checkModule('the relationship preview created no transaction mapping', $a, $app, 'GET',
    $hrBase . '/movement-coverage?sourceCompanyId=' . $hrWs, null, 200,
    static fn(array $v): bool => ($v['mapped'] ?? null) === 0 && ($v['targetPresent'] ?? null) === 0);
$t->checkModule('the relationship preview created no transfer mapping', $a, $app, 'GET',
    $hrBase . '/transfer-coverage?sourceCompanyId=' . $hrWs, null, 200,
    static fn(array $v): bool => ($v['mapped'] ?? null) === 0 && ($v['targetPresent'] ?? null) === 0);

// Source-instance binding (#368): explicit, evidence-tied, conflict-safe, workspace scoped.
$sbPath = $hrBase . '/source-bindings';
$sbDigest = hash('sha256', $hrManifest);
$sbBody = $hrBody + ['sourceCompanyId' => $hrWs, 'evidenceDigest' => $sbDigest, 'expectedRevision' => 0];
$sbOtherManifest = str_replace('"hr-inst"', '"hr-other"', $hrManifest);
$sbOtherBody = ['bundleJson' => $hrEncode(['manifest' => $sbOtherManifest, 'chunks' => $hrChunkTexts]),
    'sourceCompanyId' => $hrWs, 'evidenceDigest' => hash('sha256', $sbOtherManifest), 'expectedRevision' => 0];
$sbBalancesBefore = $hrSnapshot('before the source binding');
$t->checkModule('a digest that does not match the inspected evidence is refused', $a, $app, 'POST',
    $sbPath, ['evidenceDigest' => str_repeat('0', 64)] + $sbBody, 422);
$t->checkModule('a company absent from the inspected evidence is refused', $a, $app, 'POST',
    $sbPath, ['sourceCompanyId' => 'not-in-evidence'] + $sbBody, 422);
$t->check('viewer B added for the source binding', $a, 'POST', $hrBase . '/members',
    ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('a viewer without imports.apply cannot confirm a binding', $b, $app, 'POST',
    $sbPath, $sbBody, 403);
$t->check('viewer B removed after the source binding', $a, 'DELETE', $hrBase . '/members/' . $b, null, 200);
$t->checkModule('an outside user cannot confirm a binding in a foreign workspace', $b, $app, 'POST',
    $sbPath, $sbBody, 404);
$sbOther = $t->check('create a second workspace for binding isolation', $a, 'POST', '/spaces',
    ['name' => 'Synthetic binding isolation', 'kind' => 'organization', 'currency' => 'BRL'], 201);
// A legacy lfm_records mapping (no instance) for the bound namespace, seeded directly as a
// pre-upgrade row would be. It must stay instance-unverified until an explicit confirmation.
$sbSeed = [
    'space_id' => (int)$hrSpace['id'], 'source_system' => 'generic', 'source_company_id' => $hrWs,
    'record_kind' => 'bill', 'source_record_id' => 'bill-1', 'target_id' => 424242,
    'payload_hash' => str_repeat('b', 64), 'created_by' => 'legacy-synth', 'created_at' => 1,
];
$sbInsert = static function (string $table, array $row) use ($scaleDb): void {
    $q = $scaleDb->getQueryBuilder();
    $values = [];
    foreach ($row as $name => $value) {
        $values[$name] = $q->createNamedParameter($value,
            is_int($value) ? \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT : \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR);
    }
    $q->insert($table)->values($values)->executeStatement();
};
$sbInsert('lfm_records', $sbSeed);
$sbBill = static function (array $v): ?array {
    foreach ($v['items'] as $item) {
        if ($item['resource'] === 'bills' && $item['id'] === 'bill-1') {
            return $item;
        }
    }
    return null;
};
$sbUnverified = $t->checkModule('the legacy namespace stays unverified before any confirmation', $a, $app,
    'POST', $hrPath, $hrBody, 200,
    static fn(array $v): bool => $v['complete'] === true && $sbBill($v) !== null
        && $sbBill($v)['destination']['state'] === 'mapped_instance_unverified'
        && $sbBill($v)['destination']['targetId'] === null
        && in_array('destination_instance_unverified', $sbBill($v)['evidence'], true));
$t->checkModule('an authorized explicit confirmation binds the instance', $a, $app, 'POST',
    $sbPath, $sbBody, 200,
    static fn(array $v): bool => $v['status'] === 'verified' && $v['revision'] === 1
        && $v['instanceId'] === 'hr-inst' && $v['created'] === true
        && $v['journalCreated'] === false && $v['paymentCreated'] === false
        && $v['reconciliationCreated'] === false && $v['settlementCreated'] === false
        && $v['recordsRewritten'] === false);
$t->checkModule('a matching repeat is idempotent', $a, $app, 'POST', $sbPath, $sbBody, 200,
    static fn(array $v): bool => $v['revision'] === 1 && $v['created'] === false);
$t->checkModule('a stale expected revision is refused', $a, $app, 'POST', $sbPath,
    ['expectedRevision' => 7] + $sbBody, 409);
$t->checkModule('a second instance claiming the bound namespace is a conflict', $a, $app, 'POST',
    $sbPath, $sbOtherBody, 409);
$t->checkModule('the binding of another workspace is isolated', $a, $app, 'POST',
    '/spaces/' . (int)$sbOther['id'] . '/source-bindings', $sbOtherBody, 200,
    static fn(array $v): bool => $v['instanceId'] === 'hr-other' && $v['revision'] === 1);
$sbVerified = $t->checkModule('the verified binding resolves the matching historical preview', $a, $app,
    'POST', $hrPath, $hrBody, 200,
    static fn(array $v): bool => $v['readOnly'] === true && $v['postingCreated'] === false
        && $sbBill($v) !== null && $sbBill($v)['destination']['state'] !== 'mapped_instance_unverified'
        && $sbBill($v)['destination']['targetId'] === 424242
        && !in_array('destination_instance_unverified', $sbBill($v)['evidence'], true)
        && $v['planHash'] !== $sbUnverified['planHash']);
$t->checkModule('the verified preview is deterministic on replay', $a, $app, 'POST', $hrPath, $hrBody, 200,
    static fn(array $v): bool => $v === $sbVerified);
$t->checkModule('a second instance reusing the same source ids does not falsely match', $a, $app,
    'POST', $hrPath, ['bundleJson' => $sbOtherBody['bundleJson']], 200,
    static fn(array $v): bool => $sbBill($v) !== null
        && $sbBill($v)['destination']['state'] === 'mapped_instance_unverified'
        && $sbBill($v)['destination']['targetId'] === null);
$t->checkModule('the verified binding of one workspace does not resolve another workspace mapping', $a,
    $app, 'POST', '/spaces/' . (int)$sbOther['id'] . '/historical-relationships', $hrBody, 200,
    static fn(array $v): bool => $sbBill($v) !== null
        && $sbBill($v)['destination']['state'] === 'unmapped'
        && $sbBill($v)['destination']['targetId'] === null);
// Concurrent competing confirmations are decided by the unique (space, system, company) key:
// a second row for the bound namespace cannot be inserted, whichever database is in use.
$sbDuplicateRefused = false;
try {
    $sbInsert('lfm_source_bindings', ['space_id' => (int)$hrSpace['id'], 'source_system' => 'generic',
        'source_company_id' => $hrWs, 'instance_id' => 'hr-race', 'evidence_digest' => str_repeat('c', 64),
        'revision' => 1, 'confirmed_by' => 'race-synth', 'confirmed_at' => 1, 'updated_at' => 1]);
} catch (\Throwable) {
    $sbDuplicateRefused = true;
}
if (!$sbDuplicateRefused) {
    throw new \RuntimeException('A competing binding for a bound namespace was not refused by the unique key.');
}
// Backup and restore: the binding is an ordinary app table row. Dumping it, losing it and
// restoring the identical row brings back the same verified resolution and revision.
$sbQuery = $scaleDb->getQueryBuilder();
$sbDump = $sbQuery->select('*')->from('lfm_source_bindings')
    ->where($sbQuery->expr()->eq('space_id', $sbQuery->createNamedParameter((int)$hrSpace['id'],
        \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))->executeQuery()->fetchAllAssociative();
if (count($sbDump) !== 1) {
    throw new \RuntimeException('Expected exactly one binding row to back up.');
}
$sbDelete = $scaleDb->getQueryBuilder();
$sbDelete->delete('lfm_source_bindings')->where($sbDelete->expr()->eq('space_id',
    $sbDelete->createNamedParameter((int)$hrSpace['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->executeStatement();
$t->checkModule('without the binding the namespace falls back to unknown', $a, $app, 'POST', $hrPath,
    $hrBody, 200, static fn(array $v): bool => $sbBill($v)['destination']['state'] === 'mapped_instance_unverified');
$sbRestore = $sbDump[0];
unset($sbRestore['id']);
foreach (['space_id', 'revision', 'confirmed_at', 'updated_at'] as $sbInt) {
    $sbRestore[$sbInt] = (int)$sbRestore[$sbInt];
}
$sbInsert('lfm_source_bindings', $sbRestore);
$t->checkModule('a restored binding resolves the preview again', $a, $app, 'POST', $hrPath, $hrBody, 200,
    static fn(array $v): bool => $v === $sbVerified);
$t->checkModule('a restored binding keeps its revision on replay', $a, $app, 'POST', $sbPath, $sbBody, 200,
    static fn(array $v): bool => $v['revision'] === 1 && $v['created'] === false);
// The synthetic legacy mapping is removed so later checks of this workspace are unaffected.
$sbCleanup = $scaleDb->getQueryBuilder();
$sbCleanup->delete('lfm_records')->where($sbCleanup->expr()->eq('created_by',
    $sbCleanup->createNamedParameter('legacy-synth')))->andWhere($sbCleanup->expr()->eq('space_id',
    $sbCleanup->createNamedParameter((int)$hrSpace['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->executeStatement();
$sbBalancesAfter = $hrSnapshot('after the source binding');
if ($sbBalancesAfter !== $sbBalancesBefore) {
    throw new \RuntimeException('The source binding changed ledger, document or banking state.');
}

// Neutral bundle import (#369): verified binding, deterministic per-batch plan, confirmed and
// resumable apply through the existing import authority. Synthetic data only; no posting.
$nbSpace = $t->check('create workspace for the neutral bundle import', $a, 'POST', '/spaces',
    ['name' => 'Synthetic neutral import', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$nbOther = $t->check('create a second workspace for neutral import isolation', $a, 'POST', '/spaces',
    ['name' => 'Synthetic neutral isolation', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$nbBase = '/spaces/' . (int)$nbSpace['id'];
$nbWs = 'nb-' . $tag;
$nbBundle = static function (int $per, string $vendorName = 'Synthetic vendor') use ($hrEncode, $hrRecord, $nbWs): array {
    $money = static fn(string $role, string $minor): array => ['role' => $role, 'minor' => $minor,
        'currency' => 'BRL', 'scale' => 2];
    $ref = static fn(string $resource, string $id, string $role, string $type): array => [
        'workspaceId' => $nbWs, 'resource' => $resource, 'id' => $id, 'role' => $role, 'type' => $type];
    $groups = [
        'contacts' => [
            $hrRecord('vendor-1', 'master_data', [], [], ['name' => $vendorName . ' 1', 'kind' => 'vendor']),
            $hrRecord('vendor-2', 'master_data', [], [], ['name' => $vendorName . ' 2', 'kind' => 'vendor']),
        ],
        'bills' => [$hrRecord('bill-1', 'commercial_document',
            [$money('total', '30000'), $money('paid', '0')], [$ref('contacts', 'vendor-1', 'contact', 'reference')],
            ['number' => 'NB-' . strtoupper(substr(md5($nbWs), 0, 6)), 'issue_on' => '2026-01-05',
                'due_on' => '2026-02-05', 'status' => 'open', 'country' => 'BR'])],
        'bill_lines' => [
            $hrRecord('line-1', 'commercial_document', [$money('unit_price', '10000'), $money('discount', '0')],
                [$ref('bills', 'bill-1', 'bill', 'parent')], ['description' => 'Synthetic line 1', 'quantity' => 1, 'tax_evidence' => 'none']),
            $hrRecord('line-2', 'commercial_document', [$money('unit_price', '20000'), $money('discount', '0')],
                [$ref('bills', 'bill-1', 'bill', 'parent')], ['description' => 'Synthetic line 2', 'quantity' => 1, 'tax_evidence' => 'none']),
        ],
    ];
    $resources = [];
    $descriptors = [];
    $texts = [];
    foreach ($groups as $resource => $records) {
        $resources[] = ['resource' => $resource, 'status' => 'complete', 'count' => count($records)];
        foreach (array_chunk($records, $per) as $part) {
            $id = 'nc-' . (count($descriptors) + 1);
            $text = $hrEncode(['format' => 'librefinance.interchange.chunk.v1', 'id' => $id,
                'workspaceId' => $nbWs, 'resource' => $resource, 'records' => $part]);
            $texts[$id] = $text;
            $descriptors[] = ['id' => $id, 'workspaceId' => $nbWs, 'resource' => $resource,
                'count' => count($part), 'bytes' => strlen($text), 'sha256' => hash('sha256', $text)];
        }
    }
    $resources[] = ['resource' => 'settlements', 'status' => 'unavailable', 'count' => null];
    $manifest = $hrEncode(['format' => 'librefinance.interchange.v1',
        'source' => ['system' => 'generic', 'instanceId' => 'nb-inst', 'version' => '1'],
        'snapshotId' => 'nb-snap', 'cutoff' => '2026-01-31T00:00:00Z',
        'workspaces' => [['id' => $nbWs, 'resources' => $resources]],
        'chunks' => $descriptors, 'artifacts' => []]);
    return ['manifest' => $manifest, 'bundleJson' => $hrEncode(['manifest' => $manifest, 'chunks' => $texts])];
};
$nbA = $nbBundle(250);
$nbRepartitioned = $nbBundle(1);
$nbChanged = $nbBundle(250, 'Changed vendor');
$nbRequest = static fn(array $bundle, array $extra = []): array => ['bundleJson' => $bundle['bundleJson'],
    'sourceWorkspaceId' => $nbWs] + $extra;
$nbJournalsBefore = $t->check('journals before the neutral import', $a, 'GET', $nbBase . '/journals', null, 200);

$t->checkModule('a neutral review without a verified source binding is refused', $a, $app, 'POST',
    $nbBase . '/neutral-import/review', $nbRequest($nbA), 422);
$t->checkModule('a source workspace that the manifest does not declare is refused', $a, $app, 'POST',
    $nbBase . '/neutral-import/review', ['sourceWorkspaceId' => 'nb-unknown'] + $nbRequest($nbA), 422);
$t->checkModule('the source instance is bound explicitly for the selected company', $a, $app, 'POST',
    $nbBase . '/source-bindings', $nbRequest($nbA) + ['sourceCompanyId' => $nbWs,
        'evidenceDigest' => hash('sha256', $nbA['manifest']), 'expectedRevision' => 0], 200);
$t->checkModule('a bound company of one workspace is not bound in another (cross-workspace denial)', $a, $app,
    'POST', '/spaces/' . (int)$nbOther['id'] . '/neutral-import/review', $nbRequest($nbA), 422);
$t->check('viewer B added for the neutral import', $a, 'POST', $nbBase . '/members',
    ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('a viewer cannot apply a neutral batch', $b, $app, 'POST', $nbBase . '/neutral-import/apply',
    $nbRequest($nbA, ['batchIndex' => 0, 'mappingHash' => str_repeat('a', 64),
        'planHash' => str_repeat('b', 64), 'confirmed' => true]), 403);
$t->check('viewer B removed after the neutral import', $a, 'DELETE', $nbBase . '/members/' . $b, null, 200);
$t->checkModule('an outside user cannot review in a foreign workspace', $b, $app, 'POST',
    $nbBase . '/neutral-import/review', $nbRequest($nbA), 404);

$nbReview = $t->checkModule('the neutral review lists coverage, controls and ordered batches', $a, $app, 'POST',
    $nbBase . '/neutral-import/review', $nbRequest($nbA), 200,
    static fn(array $v): bool => $v['writes'] === false && count($v['batches']) === 2
        && $v['source']['bindingVerified'] === true && $v['source']['instanceId'] === 'nb-inst'
        && $v['controls'] === [['control' => 'bills_total', 'currency' => 'BRL', 'scale' => 2, 'minor' => '30000']]
        && $v['records']['bill_lines'] === ['verified' => 2, 'mapped' => 2, 'withheld' => 0]
        && count(array_filter($v['diagnostics'], static fn(array $d): bool =>
            $d['code'] === 'unavailable_collection' && $d['resource'] === 'settlements')) === 1);
$t->checkModule('the same bundle repartitioned into other chunks keeps batches and mapping hash', $a, $app,
    'POST', $nbBase . '/neutral-import/review', $nbRequest($nbRepartitioned), 200,
    static fn(array $v): bool => $v['mappingHash'] === $nbReview['mappingHash']
        && array_column($v['batches'], 'sha256') === array_column($nbReview['batches'], 'sha256')
        && $v['manifestSha256'] !== $nbReview['manifestSha256']);
// Read-only currency inventory (#436): same verified binding, imports.read only, never writes.
$nbInventory = $t->checkModule('the neutral currency inventory reports verified evidence and writes nothing', $a, $app,
    'POST', $nbBase . '/neutral-import/currency-inventory', $nbRequest($nbA), 200,
    static fn(array $v): bool => $v['writes'] === false && $v['source']['bindingVerified'] === true
        && $v['source']['instanceId'] === 'nb-inst' && $v['source']['workspaceId'] === $nbWs
        && $v['destination'] === ['spaceId' => (int)$nbSpace['id']]
        && $v['mappingHash'] === $nbReview['mappingHash'] && $v['manifestSha256'] === $nbReview['manifestSha256']
        && $v['truncated'] === false && $v['nextOffset'] === null && $v['offset'] === 0
        && $v['total'] === count($v['rows']) && $v['returned'] === $v['total'] && $v['total'] > 0
        && $v['evidenceComplete'] === false && in_array('settlements', $v['unavailableResources'], true)
        && count(array_filter($v['rows'], static fn(array $r): bool => $r['source'] === 'bundle'
            && $r['resource'] === 'bills' && $r['recordId'] === 'bill-1' && $r['currency'] === 'BRL'
            && $r['scale'] === 2)) === 1
        && preg_match('/^[a-f0-9]{64}$/D', $v['inventoryHash']) === 1);
$t->checkModule('the neutral currency inventory is deterministic across repeated calls', $a, $app, 'POST',
    $nbBase . '/neutral-import/currency-inventory', $nbRequest($nbA), 200,
    static fn(array $v): bool => $v === $nbInventory);
$t->checkModule('an offset past the evidence is an empty, complete page', $a, $app, 'POST',
    $nbBase . '/neutral-import/currency-inventory', $nbRequest($nbA, ['offset' => 100000]), 200,
    static fn(array $v): bool => $v['returned'] === 0 && $v['truncated'] === false && $v['nextOffset'] === null
        && $v['total'] === $nbInventory['total']);
$t->checkModule('an outside user cannot inventory a foreign workspace', $b, $app, 'POST',
    $nbBase . '/neutral-import/currency-inventory', $nbRequest($nbA), 404);
$t->checkModule('a source workspace the manifest does not declare is refused by the inventory', $a, $app, 'POST',
    $nbBase . '/neutral-import/currency-inventory', ['sourceWorkspaceId' => 'nb-unknown'] + $nbRequest($nbA), 422);
$t->checkModule('a company bound in another workspace is unbound for the inventory (cross-workspace denial)', $a,
    $app, 'POST', '/spaces/' . (int)$nbOther['id'] . '/neutral-import/currency-inventory', $nbRequest($nbA), 422);
$nbInventoryJournals = $t->check('journals after the neutral currency inventory', $a, 'GET', $nbBase . '/journals', null, 200);
if ($nbInventoryJournals !== $nbJournalsBefore) {
    throw new \RuntimeException('The neutral currency inventory changed the ledger.');
}
$nbBinding = static fn(int $index, array $over = []): array => $nbRequest($nbA, $over + ['batchIndex' => $index,
    'mappingHash' => $nbReview['mappingHash']]);
$nbPlan0 = $t->checkModule('plan of the catalog batch is ready and writes nothing', $a, $app, 'POST',
    $nbBase . '/neutral-import/plan', $nbBinding(0), 200,
    static fn(array $v): bool => $v['plan']['ready'] === true && $v['plan']['writes'] === false
        && $v['plan']['counts']['create_candidate'] === 2 && $v['batchCount'] === 2);
$t->checkModule('the bills batch is not ready before its supplier batch is applied', $a, $app, 'POST',
    $nbBase . '/neutral-import/plan', $nbBinding(1), 200,
    static fn(array $v): bool => $v['plan']['ready'] === false && $v['plan']['counts']['missing_relation'] === 1);
$nbApply = static fn(int $index, string $planHash, array $over = []): array => $nbBinding($index,
    $over + ['planHash' => $planHash, 'confirmed' => true]);
$t->checkModule('apply without confirmation is refused', $a, $app, 'POST', $nbBase . '/neutral-import/apply',
    $nbApply(0, $nbPlan0['plan']['planHash'], ['confirmed' => false]), 422);
$t->checkModule('a stale mapping hash is refused and writes nothing', $a, $app, 'POST',
    $nbBase . '/neutral-import/apply', $nbApply(0, $nbPlan0['plan']['planHash'],
        ['mappingHash' => str_repeat('0', 64)]), 409);
$t->checkModule('a confirmation of another batch is stale for this batch', $a, $app, 'POST',
    $nbBase . '/neutral-import/apply', $nbApply(1, $nbPlan0['plan']['planHash']), 409);
$t->checkModule('a changed source invalidates the confirmation', $a, $app, 'POST',
    $nbBase . '/neutral-import/apply', ['bundleJson' => $nbChanged['bundleJson']]
        + $nbApply(0, $nbPlan0['plan']['planHash']), 409);
// Same mappingHash and batches, different manifest hash: only the manifest binding can refuse it.
$t->checkModule('a repartitioned bundle with another manifest hash invalidates the confirmation', $a, $app,
    'POST', $nbBase . '/neutral-import/apply', ['bundleJson' => $nbRepartitioned['bundleJson']]
        + $nbApply(0, $nbPlan0['plan']['planHash']), 409);
$t->checkModule('a confirmation cannot be reused with another source workspace', $a, $app, 'POST',
    $nbBase . '/neutral-import/apply', ['sourceWorkspaceId' => 'nb-unknown']
        + $nbApply(0, $nbPlan0['plan']['planHash']), 422);
$t->checkModule('the interrupted first step creates one record and offers the resume offset', $a, $app, 'POST',
    $nbBase . '/neutral-import/apply', $nbApply(0, $nbPlan0['plan']['planHash'], ['limit' => 1]), 200,
    static fn(array $v): bool => $v['created'] === 1 && $v['complete'] === false && $v['nextOffset'] === 1);
$t->checkModule('the resumed step completes without duplicating the first record', $a, $app, 'POST',
    $nbBase . '/neutral-import/apply', $nbApply(0, $nbPlan0['plan']['planHash'], ['offset' => 1]), 200,
    static fn(array $v): bool => $v['created'] === 1 && $v['complete'] === true);
$t->checkModule('a full replay is idempotent by source identity', $a, $app, 'POST',
    $nbBase . '/neutral-import/apply', $nbApply(0, $nbPlan0['plan']['planHash']), 200,
    static fn(array $v): bool => $v['created'] === 0 && $v['replayed'] === 2 && $v['complete'] === true);
$nbPlan1 = $t->checkModule('the bills batch becomes ready once its supplier is mapped', $a, $app, 'POST',
    $nbBase . '/neutral-import/plan', $nbBinding(1), 200,
    static fn(array $v): bool => $v['plan']['ready'] === true && $v['plan']['counts']['create_candidate'] === 1);
$t->checkModule('the confirmed bills batch applies exactly one bill', $a, $app, 'POST',
    $nbBase . '/neutral-import/apply', $nbApply(1, $nbPlan1['plan']['planHash'], ['limit' => 100]), 200,
    static fn(array $v): bool => $v['created'] === 1 && $v['complete'] === true);
$t->checkModule('a replay of the bills batch creates nothing', $a, $app, 'POST',
    $nbBase . '/neutral-import/apply', $nbApply(1, $nbPlan1['plan']['planHash'], ['limit' => 100]), 200,
    static fn(array $v): bool => $v['created'] === 0 && $v['replayed'] === 1);
$t->checkModule('every batch now plans as already mapped', $a, $app, 'POST',
    $nbBase . '/neutral-import/plan', $nbBinding(0), 200,
    static fn(array $v): bool => $v['plan']['counts']['mapped'] === $v['plan']['total']);
$nbJournalsAfter = $t->check('journals after the neutral import', $a, 'GET', $nbBase . '/journals', null, 200);
if ($nbJournalsAfter !== $nbJournalsBefore) {
    throw new \RuntimeException('The neutral import posted journal entries.');
}

// Neutral financial effects (#401): typed plan and confirmed, hash-bound apply routes. A bundle
// without effect layouts has nothing to plan or apply; the guards below never write.
$nfBinding = $nbRequest($nbA, ['mappingHash' => $nbReview['mappingHash']]);
$nfPlan = $t->checkModule('the effects plan of a bundle without effect records is empty and writes nothing', $a, $app,
    'POST', $nbBase . '/neutral-import/effects-plan', $nfBinding, 200,
    static fn(array $v): bool => $v['writes'] === false && $v['effects'] === null
        && $v['mappingHash'] === $nbReview['mappingHash'] && preg_match('/^[0-9a-f]{64}$/D', $v['effectsHash']) === 1);
$nfApply = $nfBinding + ['effectsHash' => $nfPlan['effectsHash']];
$t->checkModule('effects apply without confirmation is refused', $a, $app, 'POST',
    $nbBase . '/neutral-import/effects-apply', $nfApply, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'import_confirmation_required');
$t->checkModule('effects apply with a malformed effects hash is refused', $a, $app, 'POST',
    $nbBase . '/neutral-import/effects-apply', ['effectsHash' => 'not-a-hash', 'confirmed' => true] + $nfApply, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_import_plan_binding');
$t->checkModule('effects apply with nothing to apply is refused, never an empty success', $a, $app, 'POST',
    $nbBase . '/neutral-import/effects-apply', ['confirmed' => true] + $nfApply, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'no_financial_effects');
$t->checkModule('a stale mapping hash is refused by the effects plan', $a, $app, 'POST',
    $nbBase . '/neutral-import/effects-plan', ['mappingHash' => str_repeat('0', 64)] + $nfBinding, 409);
$t->checkModule('a source workspace of another binding is refused by the effects plan', $a, $app, 'POST',
    '/spaces/' . (int)$nbOther['id'] . '/neutral-import/effects-plan', $nfBinding, 422);
$t->check('viewer B added for the effects routes', $a, 'POST', $nbBase . '/members',
    ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('a viewer cannot apply neutral financial effects', $b, $app, 'POST',
    $nbBase . '/neutral-import/effects-apply', ['confirmed' => true] + $nfApply, 403);
$t->check('viewer B removed after the effects routes', $a, 'DELETE', $nbBase . '/members/' . $b, null, 200);
$t->checkModule('an outside user cannot plan effects in a foreign workspace', $b, $app, 'POST',
    $nbBase . '/neutral-import/effects-plan', $nfBinding, 404);
$nfJournalsAfter = $t->check('journals after the effects guards', $a, 'GET', $nbBase . '/journals', null, 200);
if ($nfJournalsAfter !== $nbJournalsBefore) {
    throw new \RuntimeException('The neutral effects guards posted journal entries.');
}

// Neutral attachments (#443): a read-only preview against the live Nextcloud Files observation and a
// digest-bound confirmed link of the verified relationships only, through the existing evidence
// service. Real synthetic files; no binary extraction, no upload by the app and no financial effect.
$atSpace = $t->check('create workspace for the neutral attachments', $a, 'POST', '/spaces',
    ['name' => 'Synthetic neutral attachments', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$atOther = $t->check('create a second workspace for attachment isolation', $a, 'POST', '/spaces',
    ['name' => 'Synthetic attachments isolation', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$atBase = '/spaces/' . (int)$atSpace['id'];
$atWs = 'at-' . $tag;
$atOkName = 'lf-at-ok-' . $tag . '.txt';
$atBadName = 'lf-at-bad-' . $tag . '.txt';
$atOkBytes = 'synthetic attachment original ' . $tag;
$atBadBytes = 'synthetic attachment different ' . $tag;
$atCleanup = static function () use ($t, $a, $atOkName, $atBadName): void {
    foreach ([$atOkName, $atBadName] as $name) {
        try {
            $t->davDelete($a, $name);
        } catch (\Throwable) {
            // Best effort: the synthetic fixture may already be gone.
        }
    }
};
register_shutdown_function($atCleanup);
$t->record('the synthetic attachment files are uploaded', $t->davPut($a, $atOkName, $atOkBytes)['code'] === 201
    && $t->davPut($a, $atBadName, $atBadBytes)['code'] === 201, 'uploaded through native WebDAV');
$atOkId = $t->davFileId($a, $atOkName);
$atBadId = $t->davFileId($a, $atBadName);
$atRef = ['workspaceId' => $atWs, 'resource' => 'bills', 'id' => 'bill-1', 'role' => 'subject', 'type' => 'reference'];
$atRec = static fn(string $id, array $fields): array => ['id' => $id, 'version' => 'v1', 'kind' => 'source_only',
    'state' => 'active', 'createdAt' => null, 'updatedAt' => null, 'money' => [], 'references' => [$atRef],
    'artifacts' => [], 'fields' => array_replace(['layout' => 'librefinance.neutral.attachment.v1', 'origin_id' => $id,
        'subject_type' => 'bill', 'role' => 'original'], $fields)];
$atMoney = static fn(string $role, string $minor): array => ['role' => $role, 'minor' => $minor,
    'currency' => 'BRL', 'scale' => 2];
$atGroups = [
    'contacts' => [$hrRecord('vendor-1', 'master_data', [], [], ['name' => 'Synthetic vendor', 'kind' => 'vendor'])],
    'bills' => [$hrRecord('bill-1', 'commercial_document', [$atMoney('total', '1000'), $atMoney('paid', '0')],
        [['workspaceId' => $atWs, 'resource' => 'contacts', 'id' => 'vendor-1', 'role' => 'contact', 'type' => 'reference']],
        ['number' => 'AT-' . strtoupper(substr(md5($atWs), 0, 6)), 'issue_on' => '2026-01-05',
            'due_on' => '2026-02-05', 'status' => 'open', 'country' => 'BR'])],
    'attachments' => [
        $atRec('att-ok', ['size' => strlen($atOkBytes), 'sha256' => hash('sha256', $atOkBytes)]),
        // Declared hash differs from the live bytes of the mapped file.
        $atRec('att-bad', ['size' => strlen($atBadBytes), 'sha256' => hash('sha256', 'declared-other-' . $tag)]),
        $atRec('att-gone', ['size' => 3, 'sha256' => hash('sha256', 'gone-' . $tag)]),
        $atRec('att-deriv', ['size' => 3, 'sha256' => hash('sha256', 'deriv-' . $tag), 'role' => 'derivative']),
    ],
];
$atResources = [];
$atDescriptors = [];
$atTexts = [];
foreach ($atGroups as $resource => $records) {
    $atResources[] = ['resource' => $resource, 'status' => 'complete', 'count' => count($records)];
    $id = 'at-c' . (count($atDescriptors) + 1);
    $text = $hrEncode(['format' => 'librefinance.interchange.chunk.v1', 'id' => $id, 'workspaceId' => $atWs,
        'resource' => $resource, 'records' => $records]);
    $atTexts[$id] = $text;
    $atDescriptors[] = ['id' => $id, 'workspaceId' => $atWs, 'resource' => $resource,
        'count' => count($records), 'bytes' => strlen($text), 'sha256' => hash('sha256', $text)];
}
$atManifest = $hrEncode(['format' => 'librefinance.interchange.v1',
    'source' => ['system' => 'generic', 'instanceId' => 'at-inst', 'version' => '1'],
    'snapshotId' => 'at-snap', 'cutoff' => '2026-01-31T00:00:00Z',
    'workspaces' => [['id' => $atWs, 'resources' => $atResources]],
    'chunks' => $atDescriptors, 'artifacts' => []]);
$atReq = ['bundleJson' => $hrEncode(['manifest' => $atManifest, 'chunks' => $atTexts]), 'sourceWorkspaceId' => $atWs];
$atMaps = [['recordId' => 'att-ok', 'fileId' => $atOkId, 'subjectId' => 'bill-1-dest'],
    ['recordId' => 'att-bad', 'fileId' => $atBadId, 'subjectId' => 'bill-1-dest'],
    ['recordId' => 'att-gone', 'fileId' => $atOkId + 9000000, 'subjectId' => 'bill-1-dest']];
$atApi = $atBase . '/neutral-import/attachments-plan';
$atLinkApi = $atBase . '/neutral-import/attachments-link';
$atCount = static function () use ($t, $a, $atSpace): int {
    $v = $t->check('count the persisted attachment evidence', $a, 'GET', '/evidence/v1/spaces/' . (int)$atSpace['id']
        . '/evidence?subjectType=bill&subjectId=bill-1-dest', null, 200,
        static fn(array $r): bool => is_array($r['evidence'] ?? null));
    return count($v['evidence']);
};
$t->checkModule('the attachment source instance is bound explicitly', $a, $app, 'POST', $atBase . '/source-bindings',
    $atReq + ['sourceCompanyId' => $atWs, 'evidenceDigest' => hash('sha256', $atManifest),
        'expectedRevision' => 0], 200);
$t->checkModule('an attachment preview without a mapping of its own record is refused', $a, $app, 'POST', $atApi,
    $atReq + ['mappings' => [['recordId' => 'nope', 'fileId' => $atOkId, 'subjectId' => 'bill-1-dest']]], 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_attachment_mapping');
$t->checkModule('a repeated file in the mapping is ambiguous and refused', $a, $app, 'POST', $atApi,
    $atReq + ['mappings' => [['recordId' => 'att-ok', 'fileId' => $atOkId, 'subjectId' => 'bill-1-dest'],
        ['recordId' => 'att-bad', 'fileId' => $atOkId, 'subjectId' => 'bill-1-dest']]], 422);
$atPlan = $t->checkModule('the preview reports verified, mismatch, missing and unsupported from live hashes', $a, $app,
    'POST', $atApi, $atReq + ['mappings' => $atMaps], 200,
    static fn(array $v): bool => $v['writes'] === false
        && $v['summary'] === ['verified' => 1, 'missing' => 1, 'mismatch' => 1, 'unsupported' => 1]
        && array_column($v['entries'], 'status', 'recordId') === ['att-bad' => 'mismatch',
            'att-deriv' => 'unsupported', 'att-gone' => 'missing', 'att-ok' => 'verified']
        && preg_match('/^[0-9a-f]{64}$/D', $v['digest']) === 1
        && !str_contains(json_encode($v), $atOkName) && !str_contains(json_encode($v), $atOkBytes));
$t->record('the preview wrote no evidence reference', $atCount() === 0, 'count ' . $atCount());
$atLink = $atReq + ['mappings' => $atMaps, 'digest' => $atPlan['digest'],
    'workspaceRevision' => $atPlan['workspaceRevision'], 'confirmed' => true];
$t->checkModule('linking without confirmation is refused', $a, $app, 'POST', $atLinkApi,
    ['confirmed' => false] + $atLink, 422, static fn(array $v): bool => ($v['error'] ?? null) === 'import_confirmation_required');
$t->checkModule('a stale preview digest is refused with a conflict', $a, $app, 'POST', $atLinkApi,
    ['digest' => str_repeat('0', 64)] + $atLink, 409, static fn(array $v): bool => ($v['error'] ?? null) === 'import_preview_changed');
$t->checkModule('a stale workspace revision is refused with a conflict', $a, $app, 'POST', $atLinkApi,
    ['workspaceRevision' => 'w' . str_repeat('0', 24)] + $atLink, 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'evidence_stale_workspace');
$t->checkModule('an outside user cannot preview or link in a foreign workspace', $b, $app, 'POST', $atApi,
    $atReq + ['mappings' => $atMaps], 404);
$t->checkModule('a workspace without the verified source binding refuses the preview', $a, $app, 'POST',
    '/spaces/' . (int)$atOther['id'] . '/neutral-import/attachments-plan', $atReq + ['mappings' => $atMaps], 422);
$t->check('viewer B added for the attachment links', $a, 'POST', $atBase . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('a viewer cannot link attachments', $b, $app, 'POST', $atLinkApi, $atLink, 403);
$t->check('viewer B removed after the attachment links', $a, 'DELETE', $atBase . '/members/' . $b, null, 200);
// A file re-saved after the preview (same bytes, new version identity) invalidates the confirmation.
$t->davPut($a, $atOkName, $atOkBytes, time() + 3600);
$t->checkModule('a file version changed after the preview refuses the link and writes nothing', $a, $app, 'POST',
    $atLinkApi, $atLink, 409);
$t->record('the refused links wrote no evidence reference', $atCount() === 0, 'count ' . $atCount());
$atPlan2 = $t->checkModule('the preview is repeated against the current file version', $a, $app, 'POST', $atApi,
    $atReq + ['mappings' => $atMaps], 200, static fn(array $v): bool => $v['summary']['verified'] === 1);
$atLink2 = ['digest' => $atPlan2['digest'], 'workspaceRevision' => $atPlan2['workspaceRevision']] + $atLink;
$t->checkModule('only the verified attachment is linked; the others are skipped', $a, $app, 'POST', $atLinkApi,
    $atLink2, 200, static fn(array $v): bool => $v['linked'] === 1 && $v['skipped'] === 3
        && count($v['results']) === 1 && $v['results'][0]['recordId'] === 'att-ok'
        && $v['results'][0]['result'] === 'linked' && $v['results'][0]['subjectType'] === 'bill');
$t->record('exactly one evidence reference exists', $atCount() === 1, 'count ' . $atCount());
$t->checkModule('a replayed confirmation reports linked without a second row', $a, $app, 'POST', $atLinkApi,
    $atLink2, 200, static fn(array $v): bool => $v['linked'] === 1 && $v['results'][0]['result'] === 'linked');
$t->record('the replay created no duplicate reference', $atCount() === 1, 'count ' . $atCount());
$t->checkModule('a digest of another mapping set is stale and links nothing', $a, $app, 'POST', $atLinkApi,
    ['mappings' => [['recordId' => 'att-bad', 'fileId' => $atBadId, 'subjectId' => 'bill-1-dest']]]
        + ['digest' => str_repeat('0', 64)] + $atLink2, 409);
$atCleanup();

// Neutral financial effects applied end to end (#401): standalone movement and transfer pair resolve
// their accounts through the verified origin mappings, apply in one transaction, are idempotent on
// replay and are refused once the confirmed plan is stale. Amounts are hand-set (7000 and 1500).
// Settlements and reconciliations need a posted journal and stay covered by the unit and banking and
// invoicing suites; a payment without journal evidence remains unresolved, never inferred.
$neSpace = $t->check('create workspace for the neutral effects apply', $a, 'POST', '/spaces',
    ['name' => 'Synthetic neutral effects', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$neBase = '/spaces/' . (int)$neSpace['id'];
$neWs = 'ne-' . $tag;
$neRec = static fn(string $id, string $kind, string $layout, array $fields, array $money, array $refs): array => [
    'id' => $id, 'version' => 'v1', 'kind' => $kind, 'state' => 'active', 'createdAt' => null,
    'updatedAt' => null, 'money' => $money, 'references' => $refs, 'artifacts' => [],
    'fields' => ['layout' => $layout] + $fields];
$neBrl = static fn(string $role, string $minor): array => ['role' => $role, 'minor' => $minor,
    'currency' => 'BRL', 'scale' => 2];
$neRef = static fn(string $resource, string $id, string $role): array => ['workspaceId' => $neWs,
    'resource' => $resource, 'id' => $id, 'role' => $role, 'type' => 'reference'];
$neAccount = static fn(string $id, string $code) => $neRec($id, 'master_data', 'librefinance.neutral.account.v1',
    ['code' => $code, 'name' => 'Synthetic ' . $id, 'account_kind' => 'bank', 'enabled' => true,
        'balance_as_of' => '2026-01-31'], [$neBrl('opening_balance', '0'), $neBrl('current_balance', '0')], []);
$neLeg = static fn(string $id, string $acc, string $other, string $dir) => $neRec($id, 'bank_evidence',
    'librefinance.neutral.transfer_leg.v1', ['origin_id' => $id, 'date' => '2026-01-10', 'direction' => $dir,
        'description' => 'Synthetic transfer'], [$neBrl('amount', '1500')],
    [$neRef('accounts', $acc, 'account'), $neRef('transfer_legs', $other, 'counterpart')]);
$neGroups = [
    'accounts' => [$neAccount('cash', 'CX'), $neAccount('bank2', 'B2')],
    'movements' => [$neRec('mv1', 'bank_evidence', 'librefinance.neutral.movement.v1', ['origin_id' => 'mv1',
        'date' => '2026-01-12', 'direction' => 'out', 'description' => 'Synthetic payment'],
        [$neBrl('amount', '7000')], [$neRef('accounts', 'cash', 'account')])],
    'transfer_legs' => [$neLeg('tl-out', 'cash', 'tl-in', 'out'), $neLeg('tl-in', 'bank2', 'tl-out', 'in')],
];
$neResources = [];
$neDescriptors = [];
$neTexts = [];
foreach ($neGroups as $resource => $records) {
    $neResources[] = ['resource' => $resource, 'status' => 'complete', 'count' => count($records)];
    $id = 'ne-c' . (count($neDescriptors) + 1);
    $text = $hrEncode(['format' => 'librefinance.interchange.chunk.v1', 'id' => $id, 'workspaceId' => $neWs,
        'resource' => $resource, 'records' => $records]);
    $neTexts[$id] = $text;
    $neDescriptors[] = ['id' => $id, 'workspaceId' => $neWs, 'resource' => $resource,
        'count' => count($records), 'bytes' => strlen($text), 'sha256' => hash('sha256', $text)];
}
$neManifest = $hrEncode(['format' => 'librefinance.interchange.v1',
    'source' => ['system' => 'generic', 'instanceId' => 'ne-inst', 'version' => '1'],
    'snapshotId' => 'ne-snap', 'cutoff' => '2026-01-31T00:00:00Z',
    'workspaces' => [['id' => $neWs, 'resources' => $neResources]],
    'chunks' => $neDescriptors, 'artifacts' => []]);
$neBundleJson = $hrEncode(['manifest' => $neManifest, 'chunks' => $neTexts]);
$neReq = ['bundleJson' => $neBundleJson, 'sourceWorkspaceId' => $neWs];
$t->checkModule('the effects source instance is bound explicitly', $a, $app, 'POST', $neBase . '/source-bindings',
    $neReq + ['sourceCompanyId' => $neWs, 'evidenceDigest' => hash('sha256', $neManifest),
        'expectedRevision' => 0], 200);
$neReview = $t->checkModule('the effects bundle review lists the catalog batch', $a, $app, 'POST',
    $neBase . '/neutral-import/review', $neReq, 200,
    static fn(array $v): bool => $v['writes'] === false && count($v['batches']) >= 1);
$neBind = $neReq + ['mappingHash' => $neReview['mappingHash']];
$nePlan0 = $t->checkModule('the account batch is ready', $a, $app, 'POST', $neBase . '/neutral-import/plan',
    $neBind + ['batchIndex' => 0], 200, static fn(array $v): bool => $v['plan']['ready'] === true);
$t->checkModule('the accounts the effects refer to are applied first', $a, $app, 'POST',
    $neBase . '/neutral-import/apply', $neBind + ['batchIndex' => 0, 'planHash' => $nePlan0['plan']['planHash'],
        'confirmed' => true, 'limit' => 100], 200, static fn(array $v): bool => $v['complete'] === true);
$neFxPlan = $t->checkModule('the effects plan lists one movement and one transfer and writes nothing', $a, $app,
    'POST', $neBase . '/neutral-import/effects-plan', $neBind, 200,
    static fn(array $v): bool => $v['writes'] === false && $v['effects'] !== null
        && count($v['effects']['movements']) === 1 && count($v['effects']['transfers']) === 1
        && $v['effects']['movements'][0]['amountMinor'] === 7000
        && $v['effects']['transfers'][0]['amountMinor'] === 1500);
$neJournalsBefore = $t->check('journals before the effects apply', $a, 'GET', $neBase . '/journals', null, 200);
$neApply = $neBind + ['effectsHash' => $neFxPlan['effectsHash'], 'confirmed' => true];
$t->checkModule('a stale effects hash is refused and writes nothing', $a, $app, 'POST',
    $neBase . '/neutral-import/effects-apply',
    ['effectsHash' => ($neFxPlan['effectsHash'][0] === '0' ? '1' : '0') . substr($neFxPlan['effectsHash'], 1)] + $neApply,
    409);
$t->checkModule('the confirmed effects apply creates the movement and the transfer once', $a, $app, 'POST',
    $neBase . '/neutral-import/effects-apply', $neApply, 200,
    static fn(array $v): bool => $v['result']['movements']['created'] === 1
        && $v['result']['transfers']['created'] === 1
        && $v['result']['settlements']['applied'] === 0 && $v['result']['reconciliations']['applied'] === 0);
$t->checkModule('an exact replay of the effects apply creates nothing', $a, $app, 'POST',
    $neBase . '/neutral-import/effects-apply', $neApply, 200,
    static fn(array $v): bool => $v['result']['movements']['created'] === 0
        && $v['result']['movements']['skipped'] === 1 && $v['result']['transfers']['created'] === 0
        && $v['result']['transfers']['skipped'] === 1);
$neJournalsAfter = $t->check('journals after the effects apply', $a, 'GET', $neBase . '/journals', null, 200);
if ($neJournalsAfter !== $neJournalsBefore) {
    throw new \RuntimeException('Staging neutral movements and transfers posted journal entries.');
}

// Late failure rolls back every earlier effect of the run (#401). The first bundle carries a valid
// movement and transfer pair plus a reconciliation whose posted journal does not exist: the
// reconciliation fails last, so the movement and the transfer created before it must disappear with
// it. A later run of the corrected bundle must then create each of them exactly once.
$nfSpace = $t->check('create workspace for the effects rollback', $a, 'POST', '/spaces',
    ['name' => 'Synthetic neutral rollback', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$nfBase = '/spaces/' . (int)$nfSpace['id'];
$nfWs = 'nf-' . $tag;
$nfRef = static fn(string $resource, string $id, string $role): array => ['workspaceId' => $nfWs,
    'resource' => $resource, 'id' => $id, 'role' => $role, 'type' => 'reference'];
$nfLeg = static fn(string $id, string $acc, string $other, string $dir) => $neRec($id, 'bank_evidence',
    'librefinance.neutral.transfer_leg.v1', ['origin_id' => $id, 'date' => '2026-01-10', 'direction' => $dir,
        'description' => 'Synthetic transfer'], [$neBrl('amount', '1500')],
    [$nfRef('accounts', $acc, 'account'), $nfRef('transfer_legs', $other, 'counterpart')]);
$nfGood = [
    'accounts' => [$neAccount('cash', 'CX'), $neAccount('bank2', 'B2')],
    'movements' => [$neRec('mv1', 'bank_evidence', 'librefinance.neutral.movement.v1', ['origin_id' => 'mv1',
        'date' => '2026-01-12', 'direction' => 'out', 'description' => 'Synthetic payment'],
        [$neBrl('amount', '7000')], [$nfRef('accounts', 'cash', 'account')])],
    'transfer_legs' => [$nfLeg('tl-out', 'cash', 'tl-in', 'out'), $nfLeg('tl-in', 'bank2', 'tl-out', 'in')],
];
$nfBad = $nfGood + ['reconciliations' => [$neRec('r1', 'bank_evidence', 'librefinance.neutral.reconciliation.v1',
    ['origin_id' => 'r1', 'date' => '2026-01-12', 'posted_journal_id' => 2000000000,
        'evidence' => 'Synthetic statement line'], [$neBrl('amount', '7000')],
    [$nfRef('movements', 'mv1', 'movement')])]];
$nfBundle = static function (array $groups) use ($hrEncode, $nfWs): array {
    $resources = [];
    $descriptors = [];
    $texts = [];
    foreach ($groups as $resource => $records) {
        $resources[] = ['resource' => $resource, 'status' => 'complete', 'count' => count($records)];
        $id = 'nf-c' . (count($descriptors) + 1);
        $text = $hrEncode(['format' => 'librefinance.interchange.chunk.v1', 'id' => $id,
            'workspaceId' => $nfWs, 'resource' => $resource, 'records' => $records]);
        $texts[$id] = $text;
        $descriptors[] = ['id' => $id, 'workspaceId' => $nfWs, 'resource' => $resource,
            'count' => count($records), 'bytes' => strlen($text), 'sha256' => hash('sha256', $text)];
    }
    $manifest = $hrEncode(['format' => 'librefinance.interchange.v1',
        'source' => ['system' => 'generic', 'instanceId' => 'nf-inst', 'version' => '1'],
        'snapshotId' => 'nf-snap', 'cutoff' => '2026-01-31T00:00:00Z',
        'workspaces' => [['id' => $nfWs, 'resources' => $resources]],
        'chunks' => $descriptors, 'artifacts' => []]);
    return ['manifest' => $manifest, 'req' => ['bundleJson' => $hrEncode(['manifest' => $manifest,
        'chunks' => $texts]), 'sourceWorkspaceId' => $nfWs]];
};
$nfB = $nfBundle($nfBad);
$nfG = $nfBundle($nfGood);
$t->checkModule('the rollback source instance is bound explicitly', $a, $app, 'POST', $nfBase . '/source-bindings',
    $nfB['req'] + ['sourceCompanyId' => $nfWs, 'evidenceDigest' => hash('sha256', $nfB['manifest']),
        'expectedRevision' => 0], 200);
$nfBadReview = $t->checkModule('the failing bundle reviews cleanly', $a, $app, 'POST',
    $nfBase . '/neutral-import/review', $nfB['req'], 200, static fn(array $v): bool => $v['writes'] === false);
$nfBadBind = $nfB['req'] + ['mappingHash' => $nfBadReview['mappingHash']];
$nfPlan0 = $t->checkModule('the rollback account batch is ready', $a, $app, 'POST',
    $nfBase . '/neutral-import/plan', $nfBadBind + ['batchIndex' => 0], 200,
    static fn(array $v): bool => $v['plan']['ready'] === true);
$t->checkModule('the rollback accounts are applied first', $a, $app, 'POST', $nfBase . '/neutral-import/apply',
    $nfBadBind + ['batchIndex' => 0, 'planHash' => $nfPlan0['plan']['planHash'], 'confirmed' => true,
        'limit' => 100], 200, static fn(array $v): bool => $v['complete'] === true);
$nfBadPlan = $t->checkModule('the failing bundle plans one reconciliation', $a, $app, 'POST',
    $nfBase . '/neutral-import/effects-plan', $nfBadBind, 200,
    static fn(array $v): bool => count($v['effects']['reconciliations']) === 1
        && count($v['effects']['transfers']) === 1
        && count($v['effects']['movements']) === 1);
$nfJournalsBefore = $t->check('journals before the failing run', $a, 'GET', $nfBase . '/journals', null, 200);
$t->checkModule('the run fails late on the missing posted journal and is refused', $a, $app, 'POST',
    $nfBase . '/neutral-import/effects-apply', $nfBadBind + ['effectsHash' => $nfBadPlan['effectsHash'],
        'confirmed' => true], 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'journal_posting_not_found');
$nfGoodReview = $t->checkModule('the corrected bundle reviews cleanly', $a, $app, 'POST',
    $nfBase . '/neutral-import/review', $nfG['req'], 200, static fn(array $v): bool => $v['writes'] === false);
$nfGoodBind = $nfG['req'] + ['mappingHash' => $nfGoodReview['mappingHash']];
$nfGoodPlan = $t->checkModule('the corrected bundle plans no reconciliation', $a, $app, 'POST',
    $nfBase . '/neutral-import/effects-plan', $nfGoodBind, 200,
    static fn(array $v): bool => count($v['effects']['movements']) === 1 && count($v['effects']['transfers']) === 1
        && !isset($v['effects']['reconciliations'][0]));
$t->checkModule('the confirmation of the failing bundle is stale for the corrected bundle', $a, $app, 'POST',
    $nfBase . '/neutral-import/effects-apply', $nfGoodBind + ['effectsHash' => $nfBadPlan['effectsHash'],
        'confirmed' => true], 409);
$t->checkModule('the retry creates the rolled back movement and transfer exactly once', $a, $app, 'POST',
    $nfBase . '/neutral-import/effects-apply', $nfGoodBind + ['effectsHash' => $nfGoodPlan['effectsHash'],
        'confirmed' => true], 200,
    static fn(array $v): bool => $v['result']['movements']['created'] === 1
        && $v['result']['movements']['skipped'] === 0 && $v['result']['transfers']['created'] === 1
        && $v['result']['transfers']['skipped'] === 0);
$t->checkModule('a second retry repeats nothing', $a, $app, 'POST', $nfBase . '/neutral-import/effects-apply',
    $nfGoodBind + ['effectsHash' => $nfGoodPlan['effectsHash'], 'confirmed' => true], 200,
    static fn(array $v): bool => $v['result']['movements']['created'] === 0
        && $v['result']['movements']['skipped'] === 1 && $v['result']['transfers']['created'] === 0
        && $v['result']['transfers']['skipped'] === 1);
// Duplicate-effect guard on the INBOUND leg (#401): tl-out/tl-in are applied. A later snapshot that
// pairs the already-applied inbound leg tl-in with a NEW outbound leg tl-out2 is valid in its own
// snapshot, yet would create a second pending transfer for the same inbound leg. It stays unresolved
// (transfer_leg_conflict) and creates nothing; the original pair still replays as skipped.
$nfReuse = $nfBundle(['accounts' => $nfGood['accounts'], 'transfer_legs' => [
    $nfLeg('tl-out2', 'cash', 'tl-in', 'out'), $nfLeg('tl-in', 'bank2', 'tl-out2', 'in')]]);
$nfReuseReview = $t->checkModule('the inbound-leg reuse snapshot reviews', $a, $app, 'POST',
    $nfBase . '/neutral-import/review', $nfReuse['req'], 200, static fn(array $v): bool => $v['writes'] === false);
$nfReuseBind = $nfReuse['req'] + ['mappingHash' => $nfReuseReview['mappingHash']];
$nfReusePlan = $t->checkModule('the inbound-leg reuse snapshot plans one new transfer', $a, $app, 'POST',
    $nfBase . '/neutral-import/effects-plan', $nfReuseBind, 200,
    static fn(array $v): bool => count($v['effects']['transfers']) === 1
        && $v['effects']['transfers'][0]['sourceId'] === 'tl-out2');
$t->checkModule('reusing an applied inbound leg for another outbound leg stays unresolved', $a, $app, 'POST',
    $nfBase . '/neutral-import/effects-apply', $nfReuseBind + ['effectsHash' => $nfReusePlan['effectsHash'],
        'confirmed' => true], 200,
    static fn(array $v): bool => $v['result']['transfers']['created'] === 0
        && count($v['result']['transfers']['unresolved']) === 1
        && $v['result']['transfers']['unresolved'][0]['sourceId'] === 'tl-out2'
        && $v['result']['transfers']['unresolved'][0]['reason'] === 'transfer_leg_conflict');
// Remaining collision directions (#401): same outbound leg with a different inbound partner (A to C
// after A to B) and the reverse direction (B to A after A to B). Each stays unresolved, creates nothing.
$nfCollide = static function (string $label, array $legs) use ($t, $a, $app, $nfBundle, $nfGood, $nfBase): void {
    $b = $nfBundle(['accounts' => $nfGood['accounts'], 'transfer_legs' => $legs]);
    $review = $t->checkModule('the ' . $label . ' snapshot reviews', $a, $app, 'POST',
        $nfBase . '/neutral-import/review', $b['req'], 200, static fn(array $v): bool => $v['writes'] === false);
    $bind = $b['req'] + ['mappingHash' => $review['mappingHash']];
    $plan = $t->checkModule('the ' . $label . ' snapshot plans one transfer', $a, $app, 'POST',
        $nfBase . '/neutral-import/effects-plan', $bind, 200, static fn(array $v): bool => count($v['effects']['transfers']) === 1);
    $t->checkModule('the ' . $label . ' collision stays unresolved', $a, $app, 'POST',
        $nfBase . '/neutral-import/effects-apply', $bind + ['effectsHash' => $plan['effectsHash'], 'confirmed' => true], 200,
        static fn(array $v): bool => $v['result']['transfers']['created'] === 0
            && count($v['result']['transfers']['unresolved']) === 1
            && $v['result']['transfers']['unresolved'][0]['reason'] === 'transfer_leg_conflict');
};
$nfCollide('same outbound leg with another inbound partner', [
    $nfLeg('tl-out', 'cash', 'tl-in3', 'out'), $nfLeg('tl-in3', 'bank2', 'tl-out', 'in')]);
$nfCollide('reversed direction', [
    $nfLeg('tl-in', 'bank2', 'tl-out', 'out'), $nfLeg('tl-out', 'cash', 'tl-in', 'in')]);
$t->checkModule('the original pair still replays as skipped after the refused reuse', $a, $app, 'POST',
    $nfBase . '/neutral-import/effects-apply', $nfGoodBind + ['effectsHash' => $nfGoodPlan['effectsHash'],
        'confirmed' => true], 200,
    static fn(array $v): bool => $v['result']['transfers']['created'] === 0
        && $v['result']['transfers']['skipped'] === 1 && $v['result']['transfers']['unresolved'] === []);
// Interleaving (#401): a concurrent request committed a direction-neutral claim for the same leg ids
// with another pairing AFTER this plan passed its plain-read conflict check. The claim is seeded the
// way the winner would have committed it; apply must refuse (409) and create no transfer, and the
// identical-pair replay of the applied transfer must stay a skip.
$nfRace = $nfBundle(['accounts' => $nfGood['accounts'], 'transfer_legs' => [
    $nfLeg('tl-race-out', 'cash', 'tl-race-in', 'out'), $nfLeg('tl-race-in', 'bank2', 'tl-race-out', 'in')]]);
$nfRaceReview = $t->checkModule('the interleaved snapshot reviews', $a, $app, 'POST',
    $nfBase . '/neutral-import/review', $nfRace['req'], 200, static fn(array $v): bool => $v['writes'] === false);
$nfRaceBind = $nfRace['req'] + ['mappingHash' => $nfRaceReview['mappingHash']];
$nfRacePlan = $t->checkModule('the interleaved snapshot plans one transfer', $a, $app, 'POST',
    $nfBase . '/neutral-import/effects-plan', $nfRaceBind, 200,
    static fn(array $v): bool => count($v['effects']['transfers']) === 1);
foreach (['tl-race-out', 'tl-race-in'] as $nfRaceLeg) {
    $nfRq = $scaleDb->getQueryBuilder();
    $nfRq->insert('lfm_records')->values([
        'space_id' => $nfRq->createNamedParameter((int)$nfSpace['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
        'source_system' => $nfRq->createNamedParameter('generic'),
        'source_company_id' => $nfRq->createNamedParameter($nfWs),
        'record_kind' => $nfRq->createNamedParameter('transfer_leg'),
        'source_record_id' => $nfRq->createNamedParameter($nfRaceLeg),
        'target_id' => $nfRq->createNamedParameter(0, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
        'payload_hash' => $nfRq->createNamedParameter(str_repeat('c', 64)),
        'created_by' => $nfRq->createNamedParameter('synthetic-race'),
        'created_at' => $nfRq->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
    ])->executeStatement();
}
$t->checkModule('a leg claimed by a concurrent pairing refuses the transfer', $a, $app, 'POST',
    $nfBase . '/neutral-import/effects-apply', $nfRaceBind + ['effectsHash' => $nfRacePlan['effectsHash'],
        'confirmed' => true], 409);
$nfRd = $scaleDb->getQueryBuilder();
$nfRd->delete('lfm_records')->where($nfRd->expr()->eq('created_by', $nfRd->createNamedParameter('synthetic-race')))
    ->executeStatement();
if ($t->check('journals after the failed run and its retries', $a, 'GET', $nfBase . '/journals', null, 200)
    !== $nfJournalsBefore) {
    throw new \RuntimeException('The failed run or its retries posted journal entries.');
}

// Settlement-only bundle without the banking module (#401): conflictingInboundLegs() requires banking
// and bank.manage, so it must only be consulted when transfers exist. Positive control: the same
// bundle on the banking-enabled workspace answers 200. Negative: with banking disabled it still
// answers 200 and reports the settlement unresolved, never module_disabled or permission_denied.
$nsLine = static fn(string $id, string $code) => $neRec($id, 'master_data', 'librefinance.neutral.account.v1',
    ['code' => $code, 'name' => 'Synthetic ' . $id, 'account_kind' => 'bank', 'enabled' => true,
        'balance_as_of' => '2026-01-31'], [$neBrl('opening_balance', '0'), $neBrl('current_balance', '0')], []);
$nsGroups = [
    'accounts' => [$nsLine('cash', 'CX')],
    'contacts' => [$neRec('vendor-1', 'master_data', 'librefinance.neutral.contact.v1',
        ['name' => 'Synthetic vendor', 'contact_kind' => 'vendor'], [], [])],
    'bills' => [$neRec('b1', 'commercial_document', 'librefinance.neutral.bill.v1',
        ['number' => 'B-1', 'issue_on' => '2026-01-05', 'due_on' => '2026-02-05', 'status' => 'partial',
            'country' => 'BR'], [$neBrl('total', '11000'), $neBrl('subtotal', '11000'), $neBrl('tax', '0'),
            $neBrl('paid', '4000')], [$nfRef('contacts', 'vendor-1', 'supplier')])],
    'bill_lines' => [$neRec('l1', 'commercial_document', 'librefinance.neutral.bill_line.v1',
        ['description' => 'Synthetic line', 'quantity' => '1', 'tax_evidence' => 'none'],
        [$neBrl('unit_price', '11000'), $neBrl('discount', '0')], [['workspaceId' => $nfWs, 'resource' => 'bills',
            'id' => 'b1', 'role' => 'bill', 'type' => 'parent']])],
    'payments' => [$neRec('p1', 'settlement', 'librefinance.neutral.payment.v1', ['origin_id' => 'p1',
        'date' => '2026-01-12', 'counteraccount' => 'AP-1', 'posted_journal_id' => 5],
        [$neBrl('amount', '7000')], [$nfRef('accounts', 'cash', 'account')])],
    'settlements' => [$neRec('s1', 'settlement', 'librefinance.neutral.settlement.v1',
        ['origin_id' => 's1', 'date' => '2026-01-12'], [$neBrl('amount', '7000')],
        [$nfRef('bills', 'b1', 'document'), $nfRef('payments', 'p1', 'payment')])],
];
$nsB = $nfBundle($nsGroups);
foreach (['enabled' => true, 'disabled' => false] as $nsLabel => $nsBanking) {
    $nsSpace = $t->check('create workspace for the settlement-only effects (' . $nsLabel . ')', $a, 'POST', '/spaces',
        ['name' => 'Synthetic settlement only ' . $nsLabel, 'kind' => 'organization', 'currency' => 'BRL'], 201);
    $nsBase = '/spaces/' . (int)$nsSpace['id'];
    if (!$nsBanking) {
        $t->check('banking is disabled for the settlement-only workspace', $a, 'PUT',
            $nsBase . '/modules/librefinance_banking', ['enabled' => false], 200);
    }
    $t->checkModule('the settlement-only source instance is bound (' . $nsLabel . ')', $a, $app, 'POST',
        $nsBase . '/source-bindings', $nsB['req'] + ['sourceCompanyId' => $nfWs,
            'evidenceDigest' => hash('sha256', $nsB['manifest']), 'expectedRevision' => 0], 200);
    $nsReview = $t->checkModule('the settlement-only bundle reviews (' . $nsLabel . ')', $a, $app, 'POST',
        $nsBase . '/neutral-import/review', $nsB['req'], 200, static fn(array $v): bool => $v['writes'] === false);
    $nsBind = $nsB['req'] + ['mappingHash' => $nsReview['mappingHash']];
    $nsPlan = $t->checkModule('the settlement-only plan carries one settlement (' . $nsLabel . ')', $a, $app, 'POST',
        $nsBase . '/neutral-import/effects-plan', $nsBind, 200,
        static fn(array $v): bool => count($v['effects']['settlements']) === 1
            && count($v['effects']['transfers'] ?? []) === 0);
    $t->checkModule('the settlement-only apply answers 200 and reports it unresolved (' . $nsLabel . ')', $a, $app,
        'POST', $nsBase . '/neutral-import/effects-apply', $nsBind + ['effectsHash' => $nsPlan['effectsHash'],
            'confirmed' => true], 200,
        static fn(array $v): bool => $v['result']['settlements']['applied'] === 0
            && count($v['result']['settlements']['unresolved']) === 1
            && $v['result']['settlements']['unresolved'][0]['reason'] === 'target_missing'
            && $v['result']['transfers']['created'] === 0 && $v['result']['movements']['created'] === 0);
}

// A movement and a transfer whose mapped account is disabled are reported unresolved (account_inactive)
// and never block their valid peers: the run still answers 200 and creates the valid movement (#401).
// Positive control: mv1 on the enabled account. Negative: mv2 on the disabled account and a transfer
// touching it. Without the prefilter the native inspection would reject the whole batch (422 import_conflict).
$naSpace = $t->check('create workspace for the inactive account prefilter', $a, 'POST', '/spaces',
    ['name' => 'Synthetic neutral inactive account', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$naBase = '/spaces/' . (int)$naSpace['id'];
$naWs = 'na-' . $tag;
$naRef = static fn(string $resource, string $id, string $role): array => ['workspaceId' => $naWs,
    'resource' => $resource, 'id' => $id, 'role' => $role, 'type' => 'reference'];
$naOff = $neAccount('off', 'OFF');
$naOff['fields']['enabled'] = false;
$naLeg = static fn(string $id, string $acc, string $other, string $dir) => $neRec($id, 'bank_evidence',
    'librefinance.neutral.transfer_leg.v1', ['origin_id' => $id, 'date' => '2026-01-10', 'direction' => $dir,
        'description' => 'Synthetic transfer'], [$neBrl('amount', '1500')],
    [$naRef('accounts', $acc, 'account'), $naRef('transfer_legs', $other, 'counterpart')]);
$naGroups = [
    'accounts' => [$neAccount('cash', 'CX'), $naOff],
    'movements' => [
        $neRec('mv1', 'bank_evidence', 'librefinance.neutral.movement.v1', ['origin_id' => 'mv1',
            'date' => '2026-01-12', 'direction' => 'out', 'description' => 'Synthetic active payment'],
            [$neBrl('amount', '7000')], [$naRef('accounts', 'cash', 'account')]),
        $neRec('mv2', 'bank_evidence', 'librefinance.neutral.movement.v1', ['origin_id' => 'mv2',
            'date' => '2026-01-12', 'direction' => 'out', 'description' => 'Synthetic inactive payment'],
            [$neBrl('amount', '4000')], [$naRef('accounts', 'off', 'account')]),
    ],
    'transfer_legs' => [$naLeg('tl-out', 'cash', 'tl-in', 'out'), $naLeg('tl-in', 'off', 'tl-out', 'in')],
    // A reconciliation with an explicit journal on the inactive account's movement must stay
    // unresolved before any match: reaching the live-account check would roll back the whole run.
    'reconciliations' => [$neRec('r-off', 'bank_evidence', 'librefinance.neutral.reconciliation.v1',
        ['origin_id' => 'r-off', 'date' => '2026-01-12', 'posted_journal_id' => 2000000000,
            'evidence' => 'Synthetic statement line'], [$neBrl('amount', '4000')],
        [$naRef('movements', 'mv2', 'movement')])],
];
$naResources = [];
$naDescriptors = [];
$naTexts = [];
foreach ($naGroups as $resource => $records) {
    $naResources[] = ['resource' => $resource, 'status' => 'complete', 'count' => count($records)];
    $id = 'na-c' . (count($naDescriptors) + 1);
    $text = $hrEncode(['format' => 'librefinance.interchange.chunk.v1', 'id' => $id, 'workspaceId' => $naWs,
        'resource' => $resource, 'records' => $records]);
    $naTexts[$id] = $text;
    $naDescriptors[] = ['id' => $id, 'workspaceId' => $naWs, 'resource' => $resource,
        'count' => count($records), 'bytes' => strlen($text), 'sha256' => hash('sha256', $text)];
}
$naManifest = $hrEncode(['format' => 'librefinance.interchange.v1',
    'source' => ['system' => 'generic', 'instanceId' => 'na-inst', 'version' => '1'],
    'snapshotId' => 'na-snap', 'cutoff' => '2026-01-31T00:00:00Z',
    'workspaces' => [['id' => $naWs, 'resources' => $naResources]],
    'chunks' => $naDescriptors, 'artifacts' => []]);
$naReq = ['bundleJson' => $hrEncode(['manifest' => $naManifest, 'chunks' => $naTexts]),
    'sourceWorkspaceId' => $naWs];
$t->checkModule('the inactive-account source instance is bound explicitly', $a, $app, 'POST',
    $naBase . '/source-bindings', $naReq + ['sourceCompanyId' => $naWs,
        'evidenceDigest' => hash('sha256', $naManifest), 'expectedRevision' => 0], 200);
$naReview = $t->checkModule('the inactive-account bundle reviews cleanly', $a, $app, 'POST',
    $naBase . '/neutral-import/review', $naReq, 200, static fn(array $v): bool => $v['writes'] === false);
$naBind = $naReq + ['mappingHash' => $naReview['mappingHash']];
$naPlan0 = $t->checkModule('the inactive-account catalog batch is ready', $a, $app, 'POST',
    $naBase . '/neutral-import/plan', $naBind + ['batchIndex' => 0], 200,
    static fn(array $v): bool => $v['plan']['ready'] === true);
$t->checkModule('the enabled and the disabled accounts are applied first', $a, $app, 'POST',
    $naBase . '/neutral-import/apply', $naBind + ['batchIndex' => 0, 'planHash' => $naPlan0['plan']['planHash'],
        'confirmed' => true, 'limit' => 100], 200, static fn(array $v): bool => $v['complete'] === true);
$naPlan = $t->checkModule('the inactive-account effects are planned', $a, $app, 'POST',
    $naBase . '/neutral-import/effects-plan', $naBind, 200,
    static fn(array $v): bool => $v['effects'] !== null && count($v['effects']['movements']) === 2
        && count($v['effects']['transfers']) === 1);
// Statement evidence is historical: the account disabled at the source still receives its own movement
// and transfer leg as pending evidence, next to the valid peer, and is never reactivated. The direct
// movement and transfer imports keep refusing inactive accounts (source_*_account_inactive above).
$t->checkModule('a disabled account keeps its historical movement and transfer as pending evidence',
    $a, $app, 'POST', $naBase . '/neutral-import/effects-apply', $naBind + ['effectsHash' => $naPlan['effectsHash'],
        'confirmed' => true], 200,
    static fn(array $v): bool => $v['result']['movements']['created'] === 2
        && $v['result']['movements']['unresolved'] === []
        && $v['result']['transfers']['created'] === 1
        && $v['result']['transfers']['unresolved'] === []
        && $v['result']['reconciliations']['applied'] === 0
        && count($v['result']['reconciliations']['unresolved']) === 1
        && $v['result']['reconciliations']['unresolved'][0]['reason'] === 'account_inactive');
$naQ = $scaleDb->getQueryBuilder();
$naQ->select('active')->from('lf_accounts')
    ->where($naQ->expr()->eq('space_id', $naQ->createNamedParameter((int)$naSpace['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->andWhere($naQ->expr()->eq('code', $naQ->createNamedParameter('OFF')));
$naOffActive = $naQ->executeQuery()->fetchAllAssociative();
$t->record('the disabled account is not reactivated by its historical evidence',
    count($naOffActive) === 1 && !(bool)$naOffActive[0]['active'], json_encode($naOffActive));

// Source-only payments (#401): no posted_journal_id, so the import itself posts the payment journal after
// the confirmation. Hand-set values: bills b1 7000 and b2 3000. Negative controls: a payment dated
// 2026-01-01 against a settlement dated 2026-01-12 is settlement_date_mismatch (no journal, no
// allocation); an active GROUP counteraccount is counteraccount_unresolved with a 200 response and the
// valid peer still applied. Positive control: valid payments apply once and an exact replay repeats nothing.
$npSpace = $t->check('create workspace for the source-only payments', $a, 'POST', '/spaces',
    ['name' => 'Synthetic neutral source-only', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$npBase = '/spaces/' . (int)$npSpace['id'];
$npSpaceId = (int)$npSpace['id'];
$npWs = 'np-' . $tag;
$npRef = static fn(string $resource, string $id, string $role, string $type = 'reference'): array => [
    'workspaceId' => $npWs, 'resource' => $resource, 'id' => $id, 'role' => $role, 'type' => $type];
$npNum = 'NP-' . strtoupper(substr(md5($npWs), 0, 6));
$npBill = static fn(string $id, string $number, string $minor) => $neRec($id, 'commercial_document',
    'librefinance.neutral.bill.v1', ['number' => $number, 'issue_on' => '2026-01-05', 'due_on' => '2026-02-05',
        'status' => 'open', 'country' => 'BR'],
    [$neBrl('total', $minor), $neBrl('subtotal', $minor), $neBrl('tax', '0'), $neBrl('paid', '0')],
    [$npRef('contacts', 'vendor-1', 'supplier')]);
$npLine = static fn(string $id, string $bill, string $minor) => $neRec($id, 'commercial_document',
    'librefinance.neutral.bill_line.v1', ['description' => 'Synthetic source-only line', 'quantity' => '1',
        'tax_evidence' => 'none'], [$neBrl('unit_price', $minor), $neBrl('discount', '0')],
    [$npRef('bills', $bill, 'bill', 'parent')]);
$npPay = static fn(string $id, string $date, string $counter, string $minor) => $neRec($id, 'settlement',
    'librefinance.neutral.payment.v1', ['origin_id' => $id, 'date' => $date, 'counteraccount' => $counter],
    [$neBrl('amount', $minor)], [$npRef('accounts', 'cash', 'account')]);
$npSet = static fn(string $id, string $bill, string $pay, string $date, string $minor) => $neRec($id, 'settlement',
    'librefinance.neutral.settlement.v1', ['origin_id' => $id, 'date' => $date], [$neBrl('amount', $minor)],
    [$npRef('bills', $bill, 'document'), $npRef('payments', $pay, 'payment')]);
$npOff = $neAccount('off', 'OFF');
$npOff['fields']['enabled'] = false;
$npBase1 = [
    'accounts' => [$neAccount('cash', 'CX'), $npOff],
    'contacts' => [$neRec('vendor-1', 'master_data', 'librefinance.neutral.contact.v1',
        ['name' => 'Synthetic source-only vendor', 'contact_kind' => 'vendor'], [], [])],
    'bills' => [$npBill('b1', $npNum . '1', '7000'), $npBill('b2', $npNum . '2', '3000'),
        $npBill('b3', $npNum . '3', '2000'), $npBill('b4', $npNum . '4', '1500'),
        $npBill('b5', $npNum . '5', '2500')],
    'bill_lines' => [$npLine('l1', 'b1', '7000'), $npLine('l2', 'b2', '3000'),
        $npLine('l3', 'b3', '2000'), $npLine('l4', 'b4', '1500'), $npLine('l5', 'b5', '2500')],
];
$npBundle = static function (array $groups) use ($hrEncode, $npWs): array {
    $resources = [];
    $descriptors = [];
    $texts = [];
    foreach ($groups as $resource => $records) {
        $resources[] = ['resource' => $resource, 'status' => 'complete', 'count' => count($records)];
        $id = 'np-c' . (count($descriptors) + 1);
        $text = $hrEncode(['format' => 'librefinance.interchange.chunk.v1', 'id' => $id,
            'workspaceId' => $npWs, 'resource' => $resource, 'records' => $records]);
        $texts[$id] = $text;
        $descriptors[] = ['id' => $id, 'workspaceId' => $npWs, 'resource' => $resource,
            'count' => count($records), 'bytes' => strlen($text), 'sha256' => hash('sha256', $text)];
    }
    $manifest = $hrEncode(['format' => 'librefinance.interchange.v1',
        'source' => ['system' => 'generic', 'instanceId' => 'np-inst', 'version' => '1'],
        'snapshotId' => 'np-snap', 'cutoff' => '2026-01-31T00:00:00Z',
        'workspaces' => [['id' => $npWs, 'resources' => $resources]],
        'chunks' => $descriptors, 'artifacts' => []]);
    return ['manifest' => $manifest, 'req' => ['bundleJson' => $hrEncode(['manifest' => $manifest,
        'chunks' => $texts]), 'sourceWorkspaceId' => $npWs]];
};
$npCount = static function (string $table) use ($scaleDb, $npSpaceId): int {
    $q = $scaleDb->getQueryBuilder();
    $q->select($q->createFunction('COUNT(*)'))->from($table)
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($npSpaceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
    return (int)$q->executeQuery()->fetchOne();
};
$np1 = $npBundle($npBase1);
$t->checkModule('the source-only source instance is bound explicitly', $a, $app, 'POST',
    $npBase . '/source-bindings', $np1['req'] + ['sourceCompanyId' => $npWs,
        'evidenceDigest' => hash('sha256', $np1['manifest']), 'expectedRevision' => 0], 200);
$np1Review = $t->checkModule('the source-only catalog and bill batches review cleanly', $a, $app, 'POST',
    $npBase . '/neutral-import/review', $np1['req'], 200,
    static fn(array $v): bool => $v['writes'] === false && count($v['batches']) === 2);
$np1Bind = $np1['req'] + ['mappingHash' => $np1Review['mappingHash']];
foreach ([0, 1] as $npIndex) {
    $npPlan = $t->checkModule('source-only batch ' . $npIndex . ' is ready', $a, $app, 'POST',
        $npBase . '/neutral-import/plan', $np1Bind + ['batchIndex' => $npIndex], 200,
        static fn(array $v): bool => $v['plan']['ready'] === true);
    $t->checkModule('source-only batch ' . $npIndex . ' applies', $a, $app, 'POST',
        $npBase . '/neutral-import/apply', $np1Bind + ['batchIndex' => $npIndex,
            'planHash' => $npPlan['plan']['planHash'], 'confirmed' => true, 'limit' => 100], 200,
        static fn(array $v): bool => $v['complete'] === true);
}
$npGroupCode = 'NPG' . strtoupper(substr(md5($npWs), 0, 6));
$t->check('create an active group account to use as an unusable counteraccount', $a, 'POST',
    $npBase . '/accounts', ['code' => $npGroupCode, 'name' => 'Synthetic source-only group',
        'class' => 'expense', 'kind' => 'group'], 201);
$npPlanApply = static function (array $groups, string $label) use ($t, $a, $app, $npBase, $npBundle): array {
    $b = $npBundle($groups);
    $review = $t->checkModule($label . ' reviews', $a, $app, 'POST', $npBase . '/neutral-import/review',
        $b['req'], 200, static fn(array $v): bool => $v['writes'] === false);
    $bind = $b['req'] + ['mappingHash' => $review['mappingHash']];
    $plan = $t->checkModule($label . ' plans its settlements', $a, $app, 'POST',
        $npBase . '/neutral-import/effects-plan', $bind, 200,
        static fn(array $v): bool => $v['effects'] !== null && count($v['effects']['settlements']) >= 1);
    return $bind + ['effectsHash' => $plan['effectsHash'], 'confirmed' => true];
};
$npJournals0 = $t->check('journals before the source-only runs', $a, 'GET', $npBase . '/journals', null, 200);
// Negative control: the payment is dated 2026-01-01, its settlement 2026-01-12.
$npDated = $npPlanApply($npBase1 + [
    'payments' => [$npPay('p1', '2026-01-01', '5000', '7000')],
    'settlements' => [$npSet('s1', 'b1', 'p1', '2026-01-12', '7000')],
], 'the source-only date-mismatch variant');
$t->checkModule('a source-only payment dated differently from its settlement is unresolved', $a, $app, 'POST',
    $npBase . '/neutral-import/effects-apply', $npDated, 200,
    static fn(array $v): bool => $v['result']['settlements']['applied'] === 0
        && $v['result']['settlements']['replayed'] === 0
        && count($v['result']['settlements']['unresolved']) === 1
        && $v['result']['settlements']['unresolved'][0]['sourceId'] === 's1'
        && $v['result']['settlements']['unresolved'][0]['reason'] === 'settlement_date_mismatch');
if ($npCount('lfi_allocations') !== 0
    || $t->check('journals after the date-mismatched source-only run', $a, 'GET', $npBase . '/journals', null, 200)
    !== $npJournals0) {
    throw new \RuntimeException('A date-mismatched source-only payment posted a journal or an allocation.');
}
// Negative control: s1 uses an active group account; the valid peer s2 (b2, 3000) still applies.
$npGroup = $npPlanApply($npBase1 + [
    'payments' => [$npPay('p1', '2026-01-12', $npGroupCode, '7000'), $npPay('p2', '2026-01-12', '5000', '3000')],
    'settlements' => [$npSet('s1', 'b1', 'p1', '2026-01-12', '7000'), $npSet('s2', 'b2', 'p2', '2026-01-12', '3000')],
], 'the source-only group-account variant');
$t->checkModule('a group counteraccount leaves only its settlement unresolved and the peer applied', $a, $app,
    'POST', $npBase . '/neutral-import/effects-apply', $npGroup, 200,
    static fn(array $v): bool => $v['result']['settlements']['applied'] === 1
        && count($v['result']['settlements']['unresolved']) === 1
        && $v['result']['settlements']['unresolved'][0]['sourceId'] === 's1'
        && $v['result']['settlements']['unresolved'][0]['reason'] === 'counteraccount_unresolved');
if ($npCount('lfi_allocations') !== 1) {
    throw new \RuntimeException('The group-account run did not leave exactly the peer allocation.');
}
// Positive control: both payments are usable; s2 replays and s1 applies once.
$npValid = $npPlanApply($npBase1 + [
    'payments' => [$npPay('p1', '2026-01-12', '5000', '7000'), $npPay('p2', '2026-01-12', '5000', '3000')],
    'settlements' => [$npSet('s1', 'b1', 'p1', '2026-01-12', '7000'), $npSet('s2', 'b2', 'p2', '2026-01-12', '3000')],
], 'the source-only valid variant');
$t->checkModule('valid source-only payments apply once and the earlier peer replays', $a, $app, 'POST',
    $npBase . '/neutral-import/effects-apply', $npValid, 200,
    static fn(array $v): bool => $v['result']['settlements']['applied'] === 1
        && $v['result']['settlements']['replayed'] === 1 && $v['result']['settlements']['unresolved'] === []);
$npJournals1 = $t->check('journals after the valid source-only run', $a, 'GET', $npBase . '/journals', null, 200);
$t->checkModule('an exact replay of the source-only run posts nothing and repeats nothing', $a, $app, 'POST',
    $npBase . '/neutral-import/effects-apply', $npValid, 200,
    static fn(array $v): bool => $v['result']['settlements']['applied'] === 0
        && $v['result']['settlements']['replayed'] === 2 && $v['result']['settlements']['unresolved'] === []);
if ($npCount('lfi_allocations') !== 2
    || $t->check('journals after the source-only replay', $a, 'GET', $npBase . '/journals', null, 200)
    !== $npJournals1 || $npJournals1 === $npJournals0) {
    throw new \RuntimeException('The source-only replay duplicated a journal or an allocation, or none was posted.');
}
// Negative control (payment identity): the snapshot keeps settlement s1 but replaces its payment p1 by p9
// (same amount, date and account). The allocation recorded under s1 belongs to p1's journal, so s1 must be
// unresolved (payment_identity_mismatch); no journal or allocation is added and p1's journal is not reused.
$npReplaced = $npPlanApply($npBase1 + [
    'payments' => [$npPay('p9', '2026-01-12', '5000', '7000'), $npPay('p2', '2026-01-12', '5000', '3000')],
    'settlements' => [$npSet('s1', 'b1', 'p9', '2026-01-12', '7000'), $npSet('s2', 'b2', 'p2', '2026-01-12', '3000')],
], 'the replaced-payment variant');
$t->checkModule('a settlement whose payment was replaced is unresolved and posts nothing', $a, $app, 'POST',
    $npBase . '/neutral-import/effects-apply', $npReplaced, 200,
    static fn(array $v): bool => $v['result']['settlements']['applied'] === 0
        && $v['result']['settlements']['replayed'] === 1
        && count($v['result']['settlements']['unresolved']) === 1
        && $v['result']['settlements']['unresolved'][0]['sourceId'] === 's1'
        && $v['result']['settlements']['unresolved'][0]['reason'] === 'payment_identity_mismatch');
if ($npCount('lfi_allocations') !== 2
    || $t->check('journals after the replaced-payment run', $a, 'GET', $npBase . '/journals', null, 200)
    !== $npJournals1) {
    throw new \RuntimeException('A replaced payment added a journal or an allocation.');
}
// Negative control: p3 is paid out of the mapped but DISABLED bank account (b3 2000); the peer p4 uses the
// enabled account (b4 1500). The disabled one must be unresolved (account_inactive) with no journal or
// allocation, the run must answer 200 (not abort with bank_account_not_found) and the peer must apply.
$npPayOff = $neRec('p3', 'settlement', 'librefinance.neutral.payment.v1', ['origin_id' => 'p3',
    'date' => '2026-01-12', 'counteraccount' => '5000'], [$neBrl('amount', '2000')],
    [$npRef('accounts', 'off', 'account')]);
$npDisabled = $npPlanApply($npBase1 + [
    'payments' => [$npPayOff, $npPay('p4', '2026-01-12', '5000', '1500')],
    'settlements' => [$npSet('s3', 'b3', 'p3', '2026-01-12', '2000'), $npSet('s4', 'b4', 'p4', '2026-01-12', '1500')],
], 'the source-only disabled-account variant');
$npJournalIds = static fn(array $v): array => array_map(static fn(array $j): int => (int)$j['id'], $v['journals'] ?? []);
$npIdsBefore = $npJournalIds($t->check('journals before the disabled-account run', $a, 'GET', $npBase . '/journals', null, 200));
$t->checkModule('a settlement on a disabled bank account is unresolved and its enabled peer applies', $a, $app,
    'POST', $npBase . '/neutral-import/effects-apply', $npDisabled, 200,
    static fn(array $v): bool => $v['result']['settlements']['applied'] === 1
        && count($v['result']['settlements']['unresolved']) === 1
        && $v['result']['settlements']['unresolved'][0]['sourceId'] === 's3'
        && $v['result']['settlements']['unresolved'][0]['reason'] === 'account_inactive');
$npIdsAfter = $npJournalIds($t->check('journals after the disabled-account run', $a, 'GET', $npBase . '/journals', null, 200));
$npNewJournals = array_values(array_diff($npIdsAfter, $npIdsBefore));
// Exactly one journal is new, and it is the enabled peer's: the allocation of 1,500 (the outflow of p4) points
// at it. An extra journal posted for the disabled s3 (2,000) would add a second id and fail here.
$npPeer = $scaleDb->getQueryBuilder();
$npPeer->select('journal_id')->from('lfi_allocations')
    ->where($npPeer->expr()->eq('space_id', $npPeer->createNamedParameter($npSpaceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->andWhere($npPeer->expr()->eq('amount_minor', $npPeer->createNamedParameter(1500, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
$npPeerJournal = (int)$npPeer->executeQuery()->fetchOne();
if ($npCount('lfi_allocations') !== 3 || count($npNewJournals) !== 1
    || $npNewJournals[0] !== $npPeerJournal || $npPeerJournal <= 0) {
    throw new \RuntimeException('The disabled-account run must post exactly the peer journal and allocation.');
}

// Missing explicit journal (#401): s6 names a posted journal that does not exist in this workspace. It must be
// unresolved (journal_unresolved) with a 200 response, never abort the run; the valid source-only peer s5 (b3,
// 2000) applies, and exactly one allocation and one journal are added (the peer's). Positive control: s5.
$npPayMissing = $neRec('p6', 'settlement', 'librefinance.neutral.payment.v1', ['origin_id' => 'p6',
    'date' => '2026-01-12', 'counteraccount' => '5000', 'posted_journal_id' => 2000000000],
    [$neBrl('amount', '1500')], [$npRef('accounts', 'cash', 'account')]);
$npMissing = $npPlanApply($npBase1 + [
    'payments' => [$npPay('p5', '2026-01-12', '5000', '2500'), $npPayMissing],
    'settlements' => [$npSet('s5', 'b5', 'p5', '2026-01-12', '2500'), $npSet('s6', 'b4', 'p6', '2026-01-12', '1500')],
], 'the missing-journal variant');
$npIdsBeforeMissing = $npJournalIds($t->check('journals before the missing-journal run', $a, 'GET', $npBase . '/journals', null, 200));
$t->checkModule('a settlement naming a missing journal is unresolved and its valid peer applies', $a, $app,
    'POST', $npBase . '/neutral-import/effects-apply', $npMissing, 200,
    static fn(array $v): bool => $v['result']['settlements']['applied'] === 1
        && count($v['result']['settlements']['unresolved']) === 1
        && $v['result']['settlements']['unresolved'][0]['sourceId'] === 's6'
        && $v['result']['settlements']['unresolved'][0]['reason'] === 'journal_unresolved');
$npIdsAfterMissing = $npJournalIds($t->check('journals after the missing-journal run', $a, 'GET', $npBase . '/journals', null, 200));
if ($npCount('lfi_allocations') !== 4 || count(array_diff($npIdsAfterMissing, $npIdsBeforeMissing)) !== 1) {
    throw new \RuntimeException('The missing-journal run must add exactly the peer journal and allocation.');
}

// Apply-time journal_conflict guard (#401). The journal of a source-only payment exists only once apply has
// posted it, so the validator cannot see that an explicit-journal reconciliation (r5, the journal of p1 given
// directly) and a payment-referencing reconciliation (r6, via p1) of DIFFERENT movements resolve to the SAME
// journal. The second one must stay unresolved (journal_conflict) in bundle order; without the guard
// BankingService::match would throw journal_already_claimed and roll the whole run back on every retry.
$npQ = $scaleDb->getQueryBuilder();
$npQ->select('journal_id')->from('lfi_allocations')
    ->where($npQ->expr()->eq('space_id', $npQ->createNamedParameter($npSpaceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->andWhere($npQ->expr()->eq('amount_minor', $npQ->createNamedParameter(7000, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
$npJ1 = (int)$npQ->executeQuery()->fetchOne();
if ($npJ1 <= 0) {
    throw new \RuntimeException('The journal of the applied source-only payment p1 was not found.');
}
$npMatched = static function (int $journalId, bool $onlyMatched) use ($scaleDb, $npSpaceId): int {
    $q = $scaleDb->getQueryBuilder();
    $q->select($q->createFunction('COUNT(*)'))->from('lfb_transactions')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($npSpaceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->eq('matched_journal_id', $q->createNamedParameter($journalId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
    if ($onlyMatched) {
        $q->andWhere($q->expr()->eq('status', $q->createNamedParameter('matched')));
    }
    return (int)$q->executeQuery()->fetchOne();
};
$npMv = static fn(string $id, string $minor, string $text) => $neRec($id, 'bank_evidence',
    'librefinance.neutral.movement.v1', ['origin_id' => $id, 'date' => '2026-01-12', 'direction' => 'out',
        'description' => $text], [$neBrl('amount', $minor)], [$npRef('accounts', 'cash', 'account')]);
$npRec = static fn(string $id, string $mv, string $minor, array $extra, array $refs) => $neRec($id, 'bank_evidence',
    'librefinance.neutral.reconciliation.v1', ['origin_id' => $id, 'date' => '2026-01-12',
        'evidence' => 'Synthetic statement line ' . $id] + $extra, [$neBrl('amount', $minor)],
    [$npRef('movements', $mv, 'movement')] + $refs);
$npConflictGroups = $npBase1 + [
    'payments' => [$npPay('p1', '2026-01-12', '5000', '7000')],
    'settlements' => [$npSet('s1', 'b1', 'p1', '2026-01-12', '7000')],
    'movements' => [$npMv('mv5', '7000', 'Synthetic explicit journal payment'),
        $npMv('mv6', '7000', 'Synthetic payment referenced twin')],
    'reconciliations' => [
        $npRec('r5', 'mv5', '7000', ['posted_journal_id' => $npJ1], []),
        $npRec('r6', 'mv6', '7000', [], [1 => $npRef('payments', 'p1', 'payment')]),
    ],
];
$npConflict = $npPlanApply($npConflictGroups, 'the same-journal reconciliation variant');
$t->checkModule('two reconciliations resolving to one journal keep the second unresolved, the run does not abort',
    $a, $app, 'POST', $npBase . '/neutral-import/effects-apply', $npConflict, 200,
    static fn(array $v): bool => $v['result']['movements']['created'] === 2
        && $v['result']['settlements']['replayed'] === 1 && $v['result']['settlements']['unresolved'] === []
        && $v['result']['reconciliations']['applied'] === 1 && $v['result']['reconciliations']['replayed'] === 0
        && count($v['result']['reconciliations']['unresolved']) === 1
        && $v['result']['reconciliations']['unresolved'][0]['sourceId'] === 'r6'
        && $v['result']['reconciliations']['unresolved'][0]['reason'] === 'journal_conflict');
if ($npMatched($npJ1, true) !== 1) {
    throw new \RuntimeException('The same-journal run did not leave exactly one matched row for the journal.');
}
$t->checkModule('an exact retry replays the first reconciliation and leaves the same one unresolved', $a, $app,
    'POST', $npBase . '/neutral-import/effects-apply', $npConflict, 200,
    static fn(array $v): bool => $v['result']['movements']['created'] === 0
        && $v['result']['reconciliations']['applied'] === 0 && $v['result']['reconciliations']['replayed'] === 1
        && count($v['result']['reconciliations']['unresolved']) === 1
        && $v['result']['reconciliations']['unresolved'][0]['sourceId'] === 'r6'
        && $v['result']['reconciliations']['unresolved'][0]['reason'] === 'journal_conflict');
if ($npMatched($npJ1, false) !== 1) {
    throw new \RuntimeException('The retry changed the matches of the claimed journal.');
}
// Control: reconciliations on DIFFERENT journals (r5 on the journal of p1, r7 via p2) both resolve.
$npDistinct = $npPlanApply([
    'movements' => [$npMv('mv5', '7000', 'Synthetic explicit journal payment'),
        $npMv('mv7', '3000', 'Synthetic second payment')],
    'payments' => [$npPay('p1', '2026-01-12', '5000', '7000'), $npPay('p2', '2026-01-12', '5000', '3000')],
    'settlements' => [$npSet('s1', 'b1', 'p1', '2026-01-12', '7000'), $npSet('s2', 'b2', 'p2', '2026-01-12', '3000')],
    'reconciliations' => [
        $npRec('r5', 'mv5', '7000', ['posted_journal_id' => $npJ1], []),
        $npRec('r7', 'mv7', '3000', [], [1 => $npRef('payments', 'p2', 'payment')]),
    ],
] + $npBase1, 'the distinct-journal variant');
$t->checkModule('reconciliations on distinct journals both resolve with nothing unresolved', $a, $app, 'POST',
    $npBase . '/neutral-import/effects-apply', $npDistinct, 200,
    static fn(array $v): bool => $v['result']['settlements']['replayed'] === 2
        && $v['result']['reconciliations']['applied'] === 1 && $v['result']['reconciliations']['replayed'] === 1
        && $v['result']['reconciliations']['unresolved'] === []);

// Replay after the counteraccount was deactivated (#401). b3 (2000) is still open. A source-only payment
// is applied against a fresh leaf counteraccount, a native journal brings that account back to zero, and
// the operator deactivates it (a childless leaf at zero balance). An exact re-apply must still report the
// settlement as replayed by its journal key: no new journal or allocation, nothing unresolved.
$npZCode = 'NPZ' . strtoupper(substr(md5($npWs), 0, 6));
$npYCode = 'NPY' . strtoupper(substr(md5($npWs), 0, 6));
$npZ = $t->check('create the leaf counteraccount to be deactivated later', $a, 'POST', $npBase . '/accounts',
    ['code' => $npZCode, 'name' => 'Synthetic source-only counter', 'class' => 'expense', 'kind' => 'leaf'], 201);
$npY = $t->check('create the offsetting leaf account', $a, 'POST', $npBase . '/accounts',
    ['code' => $npYCode, 'name' => 'Synthetic source-only offset', 'class' => 'expense', 'kind' => 'leaf'], 201);
$npDeact = $npPlanApply($npBase1 + [
    'payments' => [$npPay('p3', '2026-01-12', $npZCode, '2000')],
    'settlements' => [$npSet('s3', 'b3', 'p3', '2026-01-12', '2000')],
], 'the deactivated-counteraccount variant');
$npAllocBefore = $npCount('lfi_allocations');
$t->checkModule('the source-only payment applies against the still active counteraccount', $a, $app, 'POST',
    $npBase . '/neutral-import/effects-apply', $npDeact, 200,
    static fn(array $v): bool => $v['result']['settlements']['applied'] === 1
        && $v['result']['settlements']['replayed'] === 0 && $v['result']['settlements']['unresolved'] === []);
if ($npCount('lfi_allocations') !== $npAllocBefore + 1) {
    throw new \RuntimeException('The deactivation variant did not leave exactly one new allocation.');
}
$t->check('bring the counteraccount back to zero with a native journal', $a, 'POST', $npBase . '/journals',
    ['debitId' => (int)$npY['id'], 'creditId' => (int)$npZ['id'], 'amountMinor' => 2000,
        'date' => '2026-01-12', 'memo' => 'Synthetic offset', 'externalKey' => 'npz:' . $tag], 201);
$t->check('deactivate the zero-balance counteraccount natively', $a, 'PUT', $npBase . '/accounts/' . (int)$npZ['id'],
    ['name' => 'Synthetic source-only counter', 'active' => false], 200,
    static fn(array $v): bool => $v['active'] === false);
$npJournals3 = $t->check('journals before the replay with a deactivated counteraccount', $a, 'GET',
    $npBase . '/journals', null, 200);
$t->checkModule('an exact replay still reports the settlement as replayed after the counteraccount was deactivated',
    $a, $app, 'POST', $npBase . '/neutral-import/effects-apply', $npDeact, 200,
    static fn(array $v): bool => $v['result']['settlements']['applied'] === 0
        && $v['result']['settlements']['replayed'] === 1 && $v['result']['settlements']['unresolved'] === []);
if ($npCount('lfi_allocations') !== $npAllocBefore + 1
    || $t->check('journals after the replay with a deactivated counteraccount', $a, 'GET', $npBase . '/journals',
        null, 200) !== $npJournals3) {
    throw new \RuntimeException('The replay after deactivation posted a journal or an allocation.');
}

// Applied settlement and bank reconciliation against one real posted journal (#401). The bill is
// imported first, then a real journal credits the imported bank account by 7000, then the effects
// settle the bill (InvoiceService::allocate) and reconcile the imported movement (BankingService::match).
// Expected values are hand-set: bill 7000, journal credit -7000, one allocation, one matched row.
$nsSpace = $t->check('create workspace for the settlement and reconciliation apply', $a, 'POST', '/spaces',
    ['name' => 'Synthetic neutral settlement', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$nsBase = '/spaces/' . (int)$nsSpace['id'];
$nsWs = 'ns-' . $tag;
$nsRef = static fn(string $resource, string $id, string $role, string $type = 'reference'): array => [
    'workspaceId' => $nsWs, 'resource' => $resource, 'id' => $id, 'role' => $role, 'type' => $type];
$nsBase1 = [
    'accounts' => [$neAccount('cash', 'CX')],
    'contacts' => [$neRec('vendor-1', 'master_data', 'librefinance.neutral.contact.v1',
        ['name' => 'Synthetic settlement vendor', 'contact_kind' => 'vendor'], [], [])],
    'bills' => [$neRec('b1', 'commercial_document', 'librefinance.neutral.bill.v1',
        ['number' => 'NS-' . strtoupper(substr(md5($nsWs), 0, 6)), 'issue_on' => '2026-01-05',
            'due_on' => '2026-02-05', 'status' => 'open', 'country' => 'BR'],
        [$neBrl('total', '7000'), $neBrl('subtotal', '7000'), $neBrl('tax', '0'), $neBrl('paid', '0')],
        [$nsRef('contacts', 'vendor-1', 'supplier')])],
    'bill_lines' => [$neRec('l1', 'commercial_document', 'librefinance.neutral.bill_line.v1',
        ['description' => 'Synthetic settled line', 'quantity' => '1', 'tax_evidence' => 'none'],
        [$neBrl('unit_price', '7000'), $neBrl('discount', '0')], [$nsRef('bills', 'b1', 'bill', 'parent')])],
];
$nsBundle = static function (array $groups) use ($hrEncode, $nsWs): array {
    $resources = [];
    $descriptors = [];
    $texts = [];
    foreach ($groups as $resource => $records) {
        $resources[] = ['resource' => $resource, 'status' => 'complete', 'count' => count($records)];
        $id = 'ns-c' . (count($descriptors) + 1);
        $text = $hrEncode(['format' => 'librefinance.interchange.chunk.v1', 'id' => $id,
            'workspaceId' => $nsWs, 'resource' => $resource, 'records' => $records]);
        $texts[$id] = $text;
        $descriptors[] = ['id' => $id, 'workspaceId' => $nsWs, 'resource' => $resource,
            'count' => count($records), 'bytes' => strlen($text), 'sha256' => hash('sha256', $text)];
    }
    $manifest = $hrEncode(['format' => 'librefinance.interchange.v1',
        'source' => ['system' => 'generic', 'instanceId' => 'ns-inst', 'version' => '1'],
        'snapshotId' => 'ns-snap', 'cutoff' => '2026-01-31T00:00:00Z',
        'workspaces' => [['id' => $nsWs, 'resources' => $resources]],
        'chunks' => $descriptors, 'artifacts' => []]);
    return ['manifest' => $manifest, 'req' => ['bundleJson' => $hrEncode(['manifest' => $manifest,
        'chunks' => $texts]), 'sourceWorkspaceId' => $nsWs]];
};
$ns1 = $nsBundle($nsBase1);
$t->checkModule('the settlement source instance is bound explicitly', $a, $app, 'POST',
    $nsBase . '/source-bindings', $ns1['req'] + ['sourceCompanyId' => $nsWs,
        'evidenceDigest' => hash('sha256', $ns1['manifest']), 'expectedRevision' => 0], 200);
$ns1Review = $t->checkModule('the catalog and bill batches review cleanly', $a, $app, 'POST',
    $nsBase . '/neutral-import/review', $ns1['req'], 200,
    static fn(array $v): bool => $v['writes'] === false && count($v['batches']) === 2);
$ns1Bind = $ns1['req'] + ['mappingHash' => $ns1Review['mappingHash']];
foreach ([0, 1] as $nsIndex) {
    $nsPlan = $t->checkModule('settlement batch ' . $nsIndex . ' is ready', $a, $app, 'POST',
        $nsBase . '/neutral-import/plan', $ns1Bind + ['batchIndex' => $nsIndex], 200,
        static fn(array $v): bool => $v['plan']['ready'] === true);
    $t->checkModule('settlement batch ' . $nsIndex . ' applies', $a, $app, 'POST',
        $nsBase . '/neutral-import/apply', $ns1Bind + ['batchIndex' => $nsIndex,
            'planHash' => $nsPlan['plan']['planHash'], 'confirmed' => true, 'limit' => 100], 200,
        static fn(array $v): bool => $v['complete'] === true);
}
$nsChart = $t->check('read the settlement chart', $a, 'GET', $nsBase . '/accounts', null, 200);
$nsCash = null;
foreach ($nsChart['accounts'] as $nsAccount) {
    if ($nsAccount['name'] === 'Synthetic cash') {
        $nsCash = (int)$nsAccount['id'];
    }
}
$nsExpense = (int)array_column($nsChart['accounts'], 'id', 'code')['5000'];
if ($nsCash === null) {
    throw new \RuntimeException('The imported bank account was not found by its origin name.');
}
$nsJournal = $t->check('post the real payment journal crediting the imported bank account', $a, 'POST',
    $nsBase . '/journals', ['debitId' => $nsExpense, 'creditId' => $nsCash, 'amountMinor' => 7000,
        'date' => '2026-01-12', 'memo' => 'Synthetic settlement payment', 'externalKey' => 'ns:' . $tag], 201);
$nsJournalId = (int)$nsJournal['id'];
$nsFull = $nsBase1 + [
    'movements' => [$neRec('mv1', 'bank_evidence', 'librefinance.neutral.movement.v1', ['origin_id' => 'mv1',
        'date' => '2026-01-12', 'direction' => 'out', 'description' => 'Synthetic payment'],
        [$neBrl('amount', '7000')], [$nsRef('accounts', 'cash', 'account')])],
    'payments' => [$neRec('p1', 'settlement', 'librefinance.neutral.payment.v1', ['origin_id' => 'p1',
        'date' => '2026-01-12', 'counteraccount' => 'AP-1', 'posted_journal_id' => $nsJournalId],
        [$neBrl('amount', '7000')], [$nsRef('accounts', 'cash', 'account')])],
    'settlements' => [$neRec('s1', 'settlement', 'librefinance.neutral.settlement.v1',
        ['origin_id' => 's1', 'date' => '2026-01-12'], [$neBrl('amount', '7000')],
        [$nsRef('bills', 'b1', 'document'), $nsRef('payments', 'p1', 'payment')])],
    'reconciliations' => [$neRec('r1', 'bank_evidence', 'librefinance.neutral.reconciliation.v1',
        ['origin_id' => 'r1', 'date' => '2026-01-12', 'posted_journal_id' => $nsJournalId,
            'evidence' => 'Synthetic statement line'], [$neBrl('amount', '7000')],
        [$nsRef('movements', 'mv1', 'movement'), $nsRef('payments', 'p1', 'payment')])],
];
$ns2 = $nsBundle($nsFull);
$ns2Review = $t->checkModule('the full bundle reviews with the same batches', $a, $app, 'POST',
    $nsBase . '/neutral-import/review', $ns2['req'], 200, static fn(array $v): bool => $v['writes'] === false);
$ns2Bind = $ns2['req'] + ['mappingHash' => $ns2Review['mappingHash']];
$ns2Plan = $t->checkModule('the effects plan lists the settlement and the reconciliation', $a, $app, 'POST',
    $nsBase . '/neutral-import/effects-plan', $ns2Bind, 200,
    static fn(array $v): bool => $v['writes'] === false && count($v['effects']['settlements']) === 1
        && $v['effects']['settlements'][0]['journalId'] === $nsJournalId
        && $v['effects']['settlements'][0]['amountMinor'] === 7000
        && count($v['effects']['reconciliations']) === 1 && count($v['effects']['movements']) === 1);
$nsApply = $ns2Bind + ['effectsHash' => $ns2Plan['effectsHash'], 'confirmed' => true];
$nsCount = static function (string $table, array $ints, array $strings = []) use ($scaleDb): int {
    $q = $scaleDb->getQueryBuilder();
    $q->select($q->createFunction('COUNT(*)'))->from($table);
    $first = true;
    foreach ($ints as $column => $value) {
        $cond = $q->expr()->eq($column, $q->createNamedParameter($value, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT));
        $first ? $q->where($cond) : $q->andWhere($cond);
        $first = false;
    }
    foreach ($strings as $column => $value) {
        $q->andWhere($q->expr()->eq($column, $q->createNamedParameter($value)));
    }
    return (int)$q->executeQuery()->fetchOne();
};
$nsSpaceId = (int)$nsSpace['id'];
$nsJournalsBefore = $t->check('journals before the settlement apply', $a, 'GET', $nsBase . '/journals', null, 200);
// Negative control: same origin ids, but the confirmed settlement is in USD while the native bill,
// bank account and workspace are BRL. (A scale other than the registered one is already withheld by the
// bundle validator, so a different qualified currency is what reaches the apply-time guard.) The amount
// fits the bill, yet it must stay unresolved.
$nsBrl3 = static fn(string $role, string $minor): array => ['role' => $role, 'minor' => $minor,
    'currency' => 'USD', 'scale' => 2];
// The document itself is described in USD too, so the whole bundle is internally consistent and
// qualifies; only the native BRL targets differ.
$nsMismatch = $nsBundle(['accounts' => [$neAccount('cash', 'CX'), $neAccount('ghost', 'GH')],
    'bills' => [$neRec('b1', 'commercial_document', 'librefinance.neutral.bill.v1',
        ['number' => 'NS-' . strtoupper(substr(md5($nsWs), 0, 6)), 'issue_on' => '2026-01-05',
            'due_on' => '2026-02-05', 'status' => 'open', 'country' => 'BR'],
        [$nsBrl3('total', '7000'), $nsBrl3('subtotal', '7000'), $nsBrl3('tax', '0'), $nsBrl3('paid', '0')],
        [$nsRef('contacts', 'vendor-1', 'supplier')])],
    'bill_lines' => [$neRec('l1', 'commercial_document', 'librefinance.neutral.bill_line.v1',
        ['description' => 'Synthetic settled line', 'quantity' => '1', 'tax_evidence' => 'none'],
        [$nsBrl3('unit_price', '7000'), $nsBrl3('discount', '0')], [$nsRef('bills', 'b1', 'bill', 'parent')])],
] + $nsBase1 + [
    // mv2 (imported account) is the valid peer; mv9 targets an account never applied natively.
    'movements' => [
        $neRec('mv2', 'bank_evidence', 'librefinance.neutral.movement.v1', ['origin_id' => 'mv2',
            'date' => '2026-01-13', 'direction' => 'in', 'description' => 'Synthetic peer'],
            [$neBrl('amount', '500')], [$nsRef('accounts', 'cash', 'account')]),
        $neRec('mv9', 'bank_evidence', 'librefinance.neutral.movement.v1', ['origin_id' => 'mv9',
            'date' => '2026-01-13', 'direction' => 'in', 'description' => 'Synthetic orphan'],
            [$neBrl('amount', '600')], [$nsRef('accounts', 'ghost', 'account')]),
    ],
    'payments' => [$neRec('p1', 'settlement', 'librefinance.neutral.payment.v1', ['origin_id' => 'p1',
        'date' => '2026-01-12', 'counteraccount' => 'AP-1', 'posted_journal_id' => $nsJournalId],
        [$nsBrl3('amount', '7000')], [$nsRef('accounts', 'cash', 'account')])],
    'settlements' => [$neRec('s1', 'settlement', 'librefinance.neutral.settlement.v1',
        ['origin_id' => 's1', 'date' => '2026-01-12'], [$nsBrl3('amount', '7000')],
        [$nsRef('bills', 'b1', 'document'), $nsRef('payments', 'p1', 'payment')])],
]);
$nsMismatchReview = $t->checkModule('the other-currency variant reviews', $a, $app, 'POST',
    $nsBase . '/neutral-import/review', $nsMismatch['req'], 200, static fn(array $v): bool => $v['writes'] === false);
$nsMismatchBind = $nsMismatch['req'] + ['mappingHash' => $nsMismatchReview['mappingHash']];
$nsMismatchPlan = $t->checkModule('the other-currency variant plans its settlement', $a, $app, 'POST',
    $nsBase . '/neutral-import/effects-plan', $nsMismatchBind, 200,
    static fn(array $v): bool => count($v['effects']['settlements']) === 1);
$t->checkModule('a settlement in another currency is reported unresolved as currency_mismatch', $a, $app, 'POST',
    $nsBase . '/neutral-import/effects-apply', $nsMismatchBind + ['effectsHash' => $nsMismatchPlan['effectsHash'],
        'confirmed' => true], 200,
    static fn(array $v): bool => $v['result']['movements']['created'] === 1
        && count($v['result']['movements']['unresolved']) === 1
        && $v['result']['movements']['unresolved'][0]['sourceId'] === 'mv9'
        && $v['result']['movements']['unresolved'][0]['reason'] === 'target_missing'
        && $v['result']['settlements']['applied'] === 0
        && $v['result']['settlements']['replayed'] === 0
        && count($v['result']['settlements']['unresolved']) === 1
        && $v['result']['settlements']['unresolved'][0]['sourceId'] === 's1'
        && $v['result']['settlements']['unresolved'][0]['reason'] === 'currency_mismatch');
if ($nsCount('lfi_allocations', ['space_id' => $nsSpaceId]) !== 0) {
    throw new \RuntimeException('A mismatched-currency settlement created an allocation.');
}
// Negative control: the confirmed settlement is dated 2026-01-31 but the posted journal is dated
// 2026-01-12; the native allocation would persist the journal date, so it stays unresolved.
$nsDated = $nsBundle($nsBase1 + [
    'payments' => [$neRec('p1', 'settlement', 'librefinance.neutral.payment.v1', ['origin_id' => 'p1',
        'date' => '2026-01-31', 'counteraccount' => 'AP-1', 'posted_journal_id' => $nsJournalId],
        [$neBrl('amount', '7000')], [$nsRef('accounts', 'cash', 'account')])],
    'settlements' => [$neRec('s1', 'settlement', 'librefinance.neutral.settlement.v1',
        ['origin_id' => 's1', 'date' => '2026-01-31'], [$neBrl('amount', '7000')],
        [$nsRef('bills', 'b1', 'document'), $nsRef('payments', 'p1', 'payment')])],
]);
$nsDatedReview = $t->checkModule('the date-mismatch variant reviews', $a, $app, 'POST',
    $nsBase . '/neutral-import/review', $nsDated['req'], 200, static fn(array $v): bool => $v['writes'] === false);
$nsDatedBind = $nsDated['req'] + ['mappingHash' => $nsDatedReview['mappingHash']];
$nsDatedPlan = $t->checkModule('the date-mismatch variant plans its settlement', $a, $app, 'POST',
    $nsBase . '/neutral-import/effects-plan', $nsDatedBind, 200,
    static fn(array $v): bool => count($v['effects']['settlements']) === 1);
$t->checkModule('a settlement dated differently from its posted journal is unresolved', $a, $app, 'POST',
    $nsBase . '/neutral-import/effects-apply', $nsDatedBind + ['effectsHash' => $nsDatedPlan['effectsHash'],
        'confirmed' => true], 200,
    static fn(array $v): bool => $v['result']['settlements']['applied'] === 0
        && $v['result']['settlements']['replayed'] === 0
        && count($v['result']['settlements']['unresolved']) === 1
        && $v['result']['settlements']['unresolved'][0]['reason'] === 'settlement_date_mismatch');
if ($nsCount('lfi_allocations', ['space_id' => $nsSpaceId]) !== 0) {
    throw new \RuntimeException('A date-mismatched settlement created an allocation.');
}
$t->checkModule('the settlement scope cannot be applied in another workspace', $a, $app, 'POST',
    '/spaces/' . (int)$nbOther['id'] . '/neutral-import/effects-apply', $nsApply, 422);
$t->checkModule('the confirmed apply settles the bill and reconciles the movement', $a, $app, 'POST',
    $nsBase . '/neutral-import/effects-apply', $nsApply, 200,
    static fn(array $v): bool => $v['result']['movements']['created'] === 1
        && $v['result']['settlements']['applied'] === 1 && $v['result']['settlements']['replayed'] === 0
        && $v['result']['settlements']['unresolved'] === []
        && $v['result']['reconciliations']['applied'] === 1 && $v['result']['reconciliations']['replayed'] === 0
        && $v['result']['reconciliations']['unresolved'] === []);
if ($nsCount('lfi_allocations', ['space_id' => $nsSpaceId, 'journal_id' => $nsJournalId, 'amount_minor' => 7000]) !== 1
    || $nsCount('lfb_transactions', ['space_id' => $nsSpaceId, 'matched_journal_id' => $nsJournalId],
        ['status' => 'matched']) !== 1) {
    throw new \RuntimeException('The applied effects did not leave exactly one allocation and one matched row.');
}
$t->checkModule('an exact replay repeats nothing and reports both effects as replayed', $a, $app, 'POST',
    $nsBase . '/neutral-import/effects-apply', $nsApply, 200,
    static fn(array $v): bool => $v['result']['movements']['created'] === 0
        && $v['result']['settlements']['applied'] === 0 && $v['result']['settlements']['replayed'] === 1
        && $v['result']['reconciliations']['applied'] === 0 && $v['result']['reconciliations']['replayed'] === 1);
if ($nsCount('lfi_allocations', ['space_id' => $nsSpaceId, 'journal_id' => $nsJournalId]) !== 1
    || $nsCount('lfb_transactions', ['space_id' => $nsSpaceId, 'matched_journal_id' => $nsJournalId]) !== 1
    || $nsCount('lf_journal_claims', ['space_id' => $nsSpaceId, 'journal_id' => $nsJournalId]) !== 2) {
    throw new \RuntimeException('The replay duplicated an allocation, a match or a journal claim.');
}
if ($t->check('journals after the settlement apply and replay', $a, 'GET', $nsBase . '/journals', null, 200)
    !== $nsJournalsBefore) {
    throw new \RuntimeException('The settlement apply or its replay posted another journal.');
}
// Checked before the conflicting second payment is posted: only the one real payment is in the ledger.
$t->checkModule('the independent ledger bank closing equals the posted payment at the same cutoff', $a,
    'librefinance_reports', 'GET', $nsBase . '/migration-control-totals?cutoff=2026-01-31T00:00:00Z&includeBankClosing=true', null, 200,
    static function (array $v): bool {
        foreach ($v['scopes'] as $s) {
            foreach ($s['controls'] as $c) {
                if ($s['currency'] === 'BRL' && $c['name'] === 'bank_closing_balance') {
                    return $c['minor'] === '-7000';
                }
            }
        }
        return false;
    });
// A movement already matched to journal A cannot be re-matched to journal B: a conflict (409), never
// an invalid input (422). The replay against the original journal still succeeds afterwards.
$nsJournalB = $t->check('post a second real payment journal for the conflicting match', $a, 'POST',
    $nsBase . '/journals', ['debitId' => $nsExpense, 'creditId' => $nsCash, 'amountMinor' => 7000,
        'date' => '2026-01-12', 'memo' => 'Synthetic conflicting payment', 'externalKey' => 'nsb:' . $tag], 201);
$nsConflict = $nsBundle($nsBase1 + [
    'movements' => $nsFull['movements'],
    'reconciliations' => [$neRec('r1b', 'bank_evidence', 'librefinance.neutral.reconciliation.v1',
        ['origin_id' => 'r1b', 'date' => '2026-01-12', 'posted_journal_id' => (int)$nsJournalB['id'],
            'evidence' => 'Synthetic statement line'], [$neBrl('amount', '7000')],
        [$nsRef('movements', 'mv1', 'movement')])],
]);
$nsConflictReview = $t->checkModule('the conflicting-journal variant reviews', $a, $app, 'POST',
    $nsBase . '/neutral-import/review', $nsConflict['req'], 200, static fn(array $v): bool => $v['writes'] === false);
$nsConflictBind = $nsConflict['req'] + ['mappingHash' => $nsConflictReview['mappingHash']];
$nsConflictPlan = $t->checkModule('the conflicting-journal variant plans its reconciliation', $a, $app, 'POST',
    $nsBase . '/neutral-import/effects-plan', $nsConflictBind, 200,
    static fn(array $v): bool => count($v['effects']['reconciliations']) === 1);
$t->checkModule('matching a matched movement to another journal is a conflict', $a, $app, 'POST',
    $nsBase . '/neutral-import/effects-apply', $nsConflictBind + ['effectsHash' => $nsConflictPlan['effectsHash'],
        'confirmed' => true], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'bank_transaction_matched');
if ($nsCount('lfb_transactions', ['space_id' => $nsSpaceId, 'matched_journal_id' => $nsJournalId],
    ['status' => 'matched']) !== 1
    || $nsCount('lfb_transactions', ['space_id' => $nsSpaceId, 'matched_journal_id' => (int)$nsJournalB['id']]) !== 0) {
    throw new \RuntimeException('The refused conflicting match changed the original match.');
}
// A second pending movement with the same account and amount cannot claim the already-claimed
// journal: a conflict (409 journal_already_claimed), not an invalid input, and nothing is kept.
$nsDup = $nsBundle($nsBase1 + [
    'movements' => [$neRec('mv3', 'bank_evidence', 'librefinance.neutral.movement.v1', ['origin_id' => 'mv3',
        'date' => '2026-01-12', 'direction' => 'out', 'description' => 'Synthetic twin payment'],
        [$neBrl('amount', '7000')], [$nsRef('accounts', 'cash', 'account')])],
    'reconciliations' => [$neRec('r3', 'bank_evidence', 'librefinance.neutral.reconciliation.v1',
        ['origin_id' => 'r3', 'date' => '2026-01-12', 'posted_journal_id' => $nsJournalId,
            'evidence' => 'Synthetic twin statement line'], [$neBrl('amount', '7000')],
        [$nsRef('movements', 'mv3', 'movement')])],
]);
$nsDupReview = $t->checkModule('the twin-movement variant reviews', $a, $app, 'POST',
    $nsBase . '/neutral-import/review', $nsDup['req'], 200, static fn(array $v): bool => $v['writes'] === false);
$nsDupBind = $nsDup['req'] + ['mappingHash' => $nsDupReview['mappingHash']];
$nsDupPlan = $t->checkModule('the twin-movement variant plans its reconciliation', $a, $app, 'POST',
    $nsBase . '/neutral-import/effects-plan', $nsDupBind, 200,
    static fn(array $v): bool => count($v['effects']['reconciliations']) === 1);
$t->checkModule('matching a second movement to a claimed journal is a conflict', $a, $app, 'POST',
    $nsBase . '/neutral-import/effects-apply', $nsDupBind + ['effectsHash' => $nsDupPlan['effectsHash'],
        'confirmed' => true], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'journal_already_claimed');
if ($nsCount('lfb_transactions', ['space_id' => $nsSpaceId, 'matched_journal_id' => $nsJournalId]) !== 1) {
    throw new \RuntimeException('The refused claimed-journal match changed the original match.');
}
// All-or-nothing: the 409 rolled back the staged movement mv3 and the reconciliation origin r3.
if ($nsCount('lfm_records', ['space_id' => $nsSpaceId], ['source_record_id' => 'mv3']) !== 0
    || $nsCount('lfm_records', ['space_id' => $nsSpaceId], ['source_record_id' => 'r3']) !== 0) {
    throw new \RuntimeException('The refused claimed-journal match left staged mv3 or origin r3 behind.');
}
// An origin is bound to its exact movement and journal: r1 (applied for mv1/journal A) reused for
// a different movement and journal stays unresolved and creates no second match.
$nsReuse = $nsBundle($nsBase1 + [
    'movements' => [$neRec('mv3', 'bank_evidence', 'librefinance.neutral.movement.v1', ['origin_id' => 'mv3',
        'date' => '2026-01-12', 'direction' => 'out', 'description' => 'Synthetic reused-origin payment'],
        [$neBrl('amount', '7000')], [$nsRef('accounts', 'cash', 'account')])],
    'reconciliations' => [$neRec('r1', 'bank_evidence', 'librefinance.neutral.reconciliation.v1',
        ['origin_id' => 'r1', 'date' => '2026-01-12', 'posted_journal_id' => (int)$nsJournalB['id'],
            'evidence' => 'Synthetic reused statement line'], [$neBrl('amount', '7000')],
        [$nsRef('movements', 'mv3', 'movement')])],
]);
$nsReuseReview = $t->checkModule('the reused-origin variant reviews', $a, $app, 'POST',
    $nsBase . '/neutral-import/review', $nsReuse['req'], 200, static fn(array $v): bool => $v['writes'] === false);
$nsReuseBind = $nsReuse['req'] + ['mappingHash' => $nsReuseReview['mappingHash']];
$nsReusePlan = $t->checkModule('the reused-origin variant plans its reconciliation', $a, $app, 'POST',
    $nsBase . '/neutral-import/effects-plan', $nsReuseBind, 200,
    static fn(array $v): bool => count($v['effects']['reconciliations']) === 1);
$t->checkModule('a reconciliation origin reused for another movement and journal stays unresolved', $a, $app, 'POST',
    $nsBase . '/neutral-import/effects-apply', $nsReuseBind + ['effectsHash' => $nsReusePlan['effectsHash'],
        'confirmed' => true], 200,
    static fn(array $v): bool => $v['result']['reconciliations']['applied'] === 0
        && count($v['result']['reconciliations']['unresolved']) === 1
        && $v['result']['reconciliations']['unresolved'][0]['reason'] === 'origin_conflict');
if ($nsCount('lfb_transactions', ['space_id' => $nsSpaceId, 'matched_journal_id' => $nsJournalId]) !== 1
    || $nsCount('lfb_transactions', ['space_id' => $nsSpaceId, 'matched_journal_id' => (int)$nsJournalB['id']]) !== 0) {
    throw new \RuntimeException('The reused reconciliation origin created or changed a match.');
}
// A confirmed movement withheld in this run (USD against the BRL bank account) must not let its
// reconciliation match the OLDER mv1 row of the same source ID. Without the guard, matching that
// older (already matched) row to the unmatched journal B would be a 409 conflict; with it the
// reconciliation is unresolved (movement_unresolved) and nothing is matched to journal B.
$nsStale = $nsBundle($nsBase1 + [
    'movements' => [$neRec('mv1', 'bank_evidence', 'librefinance.neutral.movement.v1', ['origin_id' => 'mv1',
        'date' => '2026-01-12', 'direction' => 'out', 'description' => 'Synthetic payment'],
        [$nsBrl3('amount', '8000')], [$nsRef('accounts', 'cash', 'account')])],
    'reconciliations' => [$neRec('r1', 'bank_evidence', 'librefinance.neutral.reconciliation.v1',
        ['origin_id' => 'r1', 'date' => '2026-01-12', 'posted_journal_id' => (int)$nsJournalB['id'],
            'evidence' => 'Synthetic statement line'], [$nsBrl3('amount', '8000')],
        [$nsRef('movements', 'mv1', 'movement')])],
]);
$nsStaleReview = $t->checkModule('the withheld-movement variant reviews', $a, $app, 'POST',
    $nsBase . '/neutral-import/review', $nsStale['req'], 200, static fn(array $v): bool => $v['writes'] === false);
$nsStaleBind = $nsStale['req'] + ['mappingHash' => $nsStaleReview['mappingHash']];
$nsStalePlan = $t->checkModule('the withheld-movement variant plans its reconciliation', $a, $app, 'POST',
    $nsBase . '/neutral-import/effects-plan', $nsStaleBind, 200,
    static fn(array $v): bool => count($v['effects']['reconciliations']) === 1);
$t->checkModule('a reconciliation of a withheld movement is unresolved, never matched to an older row', $a, $app,
    'POST', $nsBase . '/neutral-import/effects-apply', $nsStaleBind + ['effectsHash' => $nsStalePlan['effectsHash'],
        'confirmed' => true], 200,
    static fn(array $v): bool => count($v['result']['movements']['unresolved']) === 1
        && $v['result']['movements']['unresolved'][0]['reason'] === 'currency_mismatch'
        && $v['result']['reconciliations']['applied'] === 0
        && count($v['result']['reconciliations']['unresolved']) === 1
        && $v['result']['reconciliations']['unresolved'][0]['reason'] === 'movement_unresolved');
if ($nsCount('lfb_transactions', ['space_id' => $nsSpaceId, 'matched_journal_id' => (int)$nsJournalB['id']]) !== 0) {
    throw new \RuntimeException('A withheld movement was matched to a journal through an older row.');
}
$t->checkModule('the replay against the original journal still succeeds', $a, $app, 'POST',
    $nsBase . '/neutral-import/effects-apply', $nsApply, 200,
    static fn(array $v): bool => $v['result']['reconciliations']['replayed'] === 1
        && $v['result']['settlements']['replayed'] === 1);

// Released match (#401): after an operator releases an applied neutral reconciliation, an exact retry of the
// confirmed apply must not reinstate it. The reconciliation stays unresolved (match_released), counted as
// neither applied nor replayed; the transaction stays pending with no new claim and no new matched audit row.
// Control: the settlement still replays, and the earlier still-matched replay stayed a replay (above).
$nsTxQ = $scaleDb->getQueryBuilder();
$nsTxQ->select('id')->from('lfb_transactions')
    ->where($nsTxQ->expr()->eq('space_id', $nsTxQ->createNamedParameter($nsSpaceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->andWhere($nsTxQ->expr()->eq('matched_journal_id', $nsTxQ->createNamedParameter($nsJournalId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
$nsTxId = (int)$nsTxQ->executeQuery()->fetchOne();
$nsMatchedAudit = static fn(): int => $nsCount('lfb_audit', ['space_id' => $nsSpaceId, 'transaction_id' => $nsTxId],
    ['action' => 'bank_transaction.matched']);
$nsAuditBefore = $nsMatchedAudit();
$nsClaimsBefore = $nsCount('lf_journal_claims', ['space_id' => $nsSpaceId, 'journal_id' => $nsJournalId]);
$t->checkModule('the operator releases the neutral reconciliation match', $a, 'librefinance_banking', 'POST',
    $nsBase . '/transactions/' . $nsTxId . '/release-match',
    ['reason' => 'Synthetic neutral release', 'expectedJournalId' => $nsJournalId], 200,
    static fn(array $v): bool => ($v['status'] ?? null) === 'pending');
$nsClaimsReleased = $nsCount('lf_journal_claims', ['space_id' => $nsSpaceId, 'journal_id' => $nsJournalId]);
$t->checkModule('an exact retry does not reinstate a released match', $a, $app, 'POST',
    $nsBase . '/neutral-import/effects-apply', $nsApply, 200,
    static fn(array $v): bool => $v['result']['reconciliations']['applied'] === 0
        && $v['result']['reconciliations']['replayed'] === 0
        && count($v['result']['reconciliations']['unresolved']) === 1
        && $v['result']['reconciliations']['unresolved'][0]['reason'] === 'match_released'
        && $v['result']['settlements']['replayed'] === 1);
if ($nsCount('lfb_transactions', ['space_id' => $nsSpaceId, 'id' => $nsTxId], ['status' => 'pending']) !== 1
    || $nsCount('lfb_transactions', ['space_id' => $nsSpaceId, 'matched_journal_id' => $nsJournalId]) !== 0
    || $nsCount('lf_journal_claims', ['space_id' => $nsSpaceId, 'journal_id' => $nsJournalId]) !== $nsClaimsReleased
    || $nsClaimsReleased >= $nsClaimsBefore
    || $nsMatchedAudit() !== $nsAuditBefore) {
    throw new \RuntimeException('A retried neutral apply reinstated a match the operator released.');
}
// A first-seen origin whose match was released natively must not keep its origin binding: the unresolved
// outcome owns nothing, so a later confirmed correction of the same origin against another journal applies.
$nsRelRec = static fn(int $journalId): array => $nsBundle($nsBase1 + [
    'movements' => $nsFull['movements'],
    'reconciliations' => [$neRec('r-rel', 'bank_evidence', 'librefinance.neutral.reconciliation.v1',
        ['origin_id' => 'r-rel', 'date' => '2026-01-12', 'posted_journal_id' => $journalId,
            'evidence' => 'Synthetic released statement line'], [$neBrl('amount', '7000')],
        [$nsRef('movements', 'mv1', 'movement')])],
]);
$nsRelFirst = $nsRelRec($nsJournalId);
$nsRelFirstReview = $t->checkModule('the released-origin variant reviews', $a, $app, 'POST',
    $nsBase . '/neutral-import/review', $nsRelFirst['req'], 200, static fn(array $v): bool => $v['writes'] === false);
$nsRelFirstBind = $nsRelFirst['req'] + ['mappingHash' => $nsRelFirstReview['mappingHash']];
$nsRelFirstPlan = $t->checkModule('the released-origin variant plans its reconciliation', $a, $app, 'POST',
    $nsBase . '/neutral-import/effects-plan', $nsRelFirstBind, 200,
    static fn(array $v): bool => count($v['effects']['reconciliations']) === 1);
$t->checkModule('a first-seen origin on a released pair is unresolved', $a, $app, 'POST',
    $nsBase . '/neutral-import/effects-apply', $nsRelFirstBind + ['effectsHash' => $nsRelFirstPlan['effectsHash'],
        'confirmed' => true], 200,
    static fn(array $v): bool => $v['result']['reconciliations']['applied'] === 0
        && $v['result']['reconciliations']['replayed'] === 0
        && count($v['result']['reconciliations']['unresolved']) === 1
        && $v['result']['reconciliations']['unresolved'][0]['reason'] === 'match_released');
if ($nsCount('lfm_records', ['space_id' => $nsSpaceId], ['source_record_id' => 'r-rel', 'record_kind' => 'reconciliation']) !== 0) {
    throw new \RuntimeException('An unresolved released match left an origin binding behind.');
}
$nsRelFix = $nsRelRec((int)$nsJournalB['id']);
$nsRelFixReview = $t->checkModule('the corrected-origin variant reviews', $a, $app, 'POST',
    $nsBase . '/neutral-import/review', $nsRelFix['req'], 200, static fn(array $v): bool => $v['writes'] === false);
$nsRelFixBind = $nsRelFix['req'] + ['mappingHash' => $nsRelFixReview['mappingHash']];
$nsRelFixPlan = $t->checkModule('the corrected-origin variant plans its reconciliation', $a, $app, 'POST',
    $nsBase . '/neutral-import/effects-plan', $nsRelFixBind, 200,
    static fn(array $v): bool => count($v['effects']['reconciliations']) === 1);
$t->checkModule('the same origin confirmed against another journal applies', $a, $app, 'POST',
    $nsBase . '/neutral-import/effects-apply', $nsRelFixBind + ['effectsHash' => $nsRelFixPlan['effectsHash'],
        'confirmed' => true], 200,
    static fn(array $v): bool => $v['result']['reconciliations']['applied'] === 1
        && $v['result']['reconciliations']['unresolved'] === []);

// Neutral tax rules (#399): qualified rules and line references map through the same confirmed
// import. Expected amounts are computed by hand (2 x 10000 at 10 percent exclusive = 2000 tax,
// total 22000), independent of TaxCalculator. Synthetic data only; no posting.
$ntWs = 'nt-' . $tag;
$ntBundle = static function (string $total, string $taxMinor, string $ruleId = 'vat10')
    use ($hrEncode, $hrRecord, $ntWs): array {
    $money = static fn(string $role, string $minor): array => ['role' => $role, 'minor' => $minor,
        'currency' => 'BRL', 'scale' => 2];
    $ref = static fn(string $resource, string $id, string $role, string $type): array => [
        'workspaceId' => $ntWs, 'resource' => $resource, 'id' => $id, 'role' => $role, 'type' => $type];
    $groups = [
        'contacts' => [$hrRecord('vendor-1', 'master_data', [], [], ['name' => 'Synthetic tax vendor', 'kind' => 'vendor'])],
        'tax_rules' => [$hrRecord('vat10', 'master_data', [], [], ['code' => 'VAT10', 'label' => 'Synthetic VAT 10',
            'country' => 'BR', 'kind' => 'vat', 'rate_bps' => 1000, 'inclusive' => false,
            'valid_from' => '2026-01-01', 'source_ref' => 'synthetic-vat10'])],
        'bills' => [$hrRecord('bill-1', 'commercial_document',
            [$money('total', $total), $money('subtotal', '20000'), $money('tax', $taxMinor), $money('paid', '0')],
            [$ref('contacts', 'vendor-1', 'contact', 'reference')],
            ['number' => 'NT-' . strtoupper(substr(md5($ntWs), 0, 6)), 'issue_on' => '2026-01-05',
                'due_on' => '2026-02-05', 'status' => 'open', 'country' => 'BR'])],
        'bill_lines' => [$hrRecord('line-1', 'commercial_document', [$money('unit_price', '10000'), $money('discount', '0')],
            [$ref('bills', 'bill-1', 'bill', 'parent'), $ref('tax_rules', $ruleId, 'tax_rule', 'reference')],
            ['description' => 'Synthetic taxed line', 'quantity' => 2, 'tax_evidence' => 'rules'])],
    ];
    $resources = [];
    $descriptors = [];
    $texts = [];
    foreach ($groups as $resource => $records) {
        $resources[] = ['resource' => $resource, 'status' => 'complete', 'count' => count($records)];
        $id = 'nt-' . (count($descriptors) + 1);
        $text = $hrEncode(['format' => 'librefinance.interchange.chunk.v1', 'id' => $id,
            'workspaceId' => $ntWs, 'resource' => $resource, 'records' => $records]);
        $texts[$id] = $text;
        $descriptors[] = ['id' => $id, 'workspaceId' => $ntWs, 'resource' => $resource,
            'count' => count($records), 'bytes' => strlen($text), 'sha256' => hash('sha256', $text)];
    }
    $manifest = $hrEncode(['format' => 'librefinance.interchange.v1',
        'source' => ['system' => 'generic', 'instanceId' => 'nt-inst', 'version' => '1'],
        'snapshotId' => 'nt-snap', 'cutoff' => '2026-01-31T00:00:00Z',
        'workspaces' => [['id' => $ntWs, 'resources' => $resources]],
        'chunks' => $descriptors, 'artifacts' => []]);
    return ['manifest' => $manifest, 'bundleJson' => $hrEncode(['manifest' => $manifest, 'chunks' => $texts])];
};
$ntGood = $ntBundle('22000', '2000');
$ntWrong = $ntBundle('21000', '2000');
$ntDangling = $ntBundle('22000', '2000', 'vat-missing');
$ntRequest = static fn(array $bundle, array $extra = []): array => ['bundleJson' => $bundle['bundleJson'],
    'sourceWorkspaceId' => $ntWs] + $extra;
$t->checkModule('the source instance of the taxed bundle is bound explicitly', $a, $app, 'POST',
    $nbBase . '/source-bindings', $ntRequest($ntGood) + ['sourceCompanyId' => $ntWs,
        'evidenceDigest' => hash('sha256', $ntGood['manifest']), 'expectedRevision' => 0], 200);
$t->checkModule('a taxed bundle is not bound in another workspace (cross-workspace denial)', $a, $app, 'POST',
    '/spaces/' . (int)$nbOther['id'] . '/neutral-import/review', $ntRequest($ntGood), 422);
$t->checkModule('a total that contradicts the tax rules is withheld, never corrected', $a, $app, 'POST',
    $nbBase . '/neutral-import/review', $ntRequest($ntWrong), 200,
    static fn(array $v): bool => $v['records']['bills']['mapped'] === 0
        && count(array_filter($v['diagnostics'], static fn(array $d): bool =>
            $d['code'] === 'incompatible_bill_layout')) >= 1);
// A reference to a rule absent from a complete collection fails closed already in the bundle
// validator (interchange_missing_reference): nothing is mapped, planned or written. A reference to
// a present but withheld rule is covered by the unit test of the mapper.
$t->checkModule('an unresolved tax rule reference is refused before any mapping', $a, $app, 'POST',
    $nbBase . '/neutral-import/review', $ntRequest($ntDangling), 422);
$ntReview = $t->checkModule('the taxed review maps the rule, the bill and the explicit tax control', $a, $app, 'POST',
    $nbBase . '/neutral-import/review', $ntRequest($ntGood), 200,
    static fn(array $v): bool => $v['records']['tax_rules'] === ['verified' => 1, 'mapped' => 1, 'withheld' => 0]
        && $v['records']['bills']['mapped'] === 1
        && in_array(['control' => 'bills_tax_total', 'currency' => 'BRL', 'scale' => 2, 'minor' => '2000'],
            $v['controls'], true)
        && in_array(['control' => 'bills_total', 'currency' => 'BRL', 'scale' => 2, 'minor' => '22000'],
            $v['controls'], true));
$ntLast = count($ntReview['batches']) - 1;
foreach ($ntReview['batches'] as $ntBatch) {
    $ntIndex = (int)$ntBatch['index'];
    $ntBinding = $ntRequest($ntGood, ['batchIndex' => $ntIndex, 'mappingHash' => $ntReview['mappingHash']]);
    $ntPlan = $t->checkModule('the taxed batch ' . $ntIndex . ' plans in dependency order', $a, $app, 'POST',
        $nbBase . '/neutral-import/plan', $ntBinding, 200,
        static fn(array $v): bool => $v['plan']['writes'] === false
            && ($ntIndex < $ntLast ? $v['plan']['ready'] === true : true));
    $ntApply = $ntBinding + ['planHash' => $ntPlan['plan']['planHash'], 'confirmed' => true, 'limit' => 100];
    $t->checkModule('a stale mapping hash is refused for the taxed batch ' . $ntIndex, $a, $app, 'POST',
        $nbBase . '/neutral-import/apply', ['mappingHash' => str_repeat('0', 64)] + $ntApply, 409);
    $t->checkModule('the confirmed taxed batch ' . $ntIndex . ' applies', $a, $app, 'POST',
        $nbBase . '/neutral-import/apply', $ntApply, 200,
        static fn(array $v): bool => $v['complete'] === true);
    $t->checkModule('the taxed batch ' . $ntIndex . ' replays without duplicates', $a, $app, 'POST',
        $nbBase . '/neutral-import/apply', $ntApply, 200,
        static fn(array $v): bool => $v['created'] === 0 && $v['complete'] === true);
}
$ntJournalsAfter = $t->check('journals after the taxed neutral import', $a, 'GET', $nbBase . '/journals', null, 200);
if ($ntJournalsAfter !== $nbJournalsBefore) {
    throw new \RuntimeException('The taxed neutral import posted journal entries.');
}

// Neutral sales invoices (issue #400): invoices and invoice_lines reuse the confirmed salesInvoices
// apply contract. Amounts are computed by hand: 2 x 10000 at 10 percent exclusive = 2000 tax, total
// 22000, evidenced paid 5000, so the outstanding receivable is 17000. Synthetic data; nothing is posted.
$niWs = 'ni-' . $tag;
$niBundle = static function (string $total, string $customerKind = 'customer', string $status = 'partial',
    string $paid = '5000') use ($hrEncode, $hrRecord, $niWs): array {
    $money = static fn(string $role, string $minor): array => ['role' => $role, 'minor' => $minor,
        'currency' => 'BRL', 'scale' => 2];
    $ref = static fn(string $resource, string $id, string $role, string $type): array => [
        'workspaceId' => $niWs, 'resource' => $resource, 'id' => $id, 'role' => $role, 'type' => $type];
    $groups = [
        'contacts' => [$hrRecord('cust-1', 'master_data', [], [], ['name' => 'Synthetic receivable customer',
            'kind' => $customerKind])],
        'tax_rules' => [$hrRecord('vat10', 'master_data', [], [], ['code' => 'VAT10S', 'label' => 'Synthetic VAT 10',
            'country' => 'BR', 'kind' => 'vat', 'rate_bps' => 1000, 'inclusive' => false,
            'valid_from' => '2026-01-01', 'source_ref' => 'synthetic-vat10-sales'])],
        'invoices' => [$hrRecord('inv-1', 'commercial_document',
            [$money('total', $total), $money('subtotal', '20000'), $money('tax', '2000'), $money('paid', $paid)],
            [$ref('contacts', 'cust-1', 'contact', 'reference')],
            ['number' => 'NI-' . strtoupper(substr(md5($niWs), 0, 6)), 'issue_on' => '2026-01-05',
                'due_on' => '2026-02-05', 'status' => $status, 'country' => 'BR'])],
        'invoice_lines' => [$hrRecord('iline-1', 'commercial_document',
            [$money('unit_price', '10000'), $money('discount', '0')],
            [$ref('invoices', 'inv-1', 'invoice', 'parent'), $ref('tax_rules', 'vat10', 'tax_rule', 'reference')],
            ['description' => 'Synthetic taxed sales line', 'quantity' => 2, 'tax_evidence' => 'rules'])],
    ];
    $resources = [];
    $descriptors = [];
    $texts = [];
    foreach ($groups as $resource => $records) {
        $resources[] = ['resource' => $resource, 'status' => 'complete', 'count' => count($records)];
        $id = 'ni-' . (count($descriptors) + 1);
        $text = $hrEncode(['format' => 'librefinance.interchange.chunk.v1', 'id' => $id,
            'workspaceId' => $niWs, 'resource' => $resource, 'records' => $records]);
        $texts[$id] = $text;
        $descriptors[] = ['id' => $id, 'workspaceId' => $niWs, 'resource' => $resource,
            'count' => count($records), 'bytes' => strlen($text), 'sha256' => hash('sha256', $text)];
    }
    $manifest = $hrEncode(['format' => 'librefinance.interchange.v1',
        'source' => ['system' => 'generic', 'instanceId' => 'ni-inst', 'version' => '1'],
        'snapshotId' => 'ni-snap', 'cutoff' => '2026-01-31T00:00:00Z',
        'workspaces' => [['id' => $niWs, 'resources' => $resources]],
        'chunks' => $descriptors, 'artifacts' => []]);
    return ['manifest' => $manifest, 'bundleJson' => $hrEncode(['manifest' => $manifest, 'chunks' => $texts])];
};
$niGood = $niBundle('22000');
$niRequest = static fn(array $bundle, array $extra = []): array => ['bundleJson' => $bundle['bundleJson'],
    'sourceWorkspaceId' => $niWs] + $extra;
$t->checkModule('the source instance of the sales-invoice bundle is bound explicitly', $a, $app, 'POST',
    $nbBase . '/source-bindings', $niRequest($niGood) + ['sourceCompanyId' => $niWs,
        'evidenceDigest' => hash('sha256', $niGood['manifest']), 'expectedRevision' => 0], 200);
$t->checkModule('a sales-invoice bundle is not bound in another workspace (cross-workspace denial)', $a, $app, 'POST',
    '/spaces/' . (int)$nbOther['id'] . '/neutral-import/review', $niRequest($niGood), 422);
$t->checkModule('an invoice total that contradicts its tax rules is withheld, never corrected', $a, $app, 'POST',
    $nbBase . '/neutral-import/review', $niRequest($niBundle('21000')), 200,
    static fn(array $v): bool => $v['records']['invoices']['mapped'] === 0
        && count(array_filter($v['diagnostics'], static fn(array $d): bool =>
            $d['code'] === 'incompatible_invoice_layout')) >= 1);
$t->checkModule('a vendor-only contact is never guessed into a customer', $a, $app, 'POST',
    $nbBase . '/neutral-import/review', $niRequest($niBundle('22000', 'vendor')), 200,
    static fn(array $v): bool => $v['records']['invoices']['mapped'] === 0
        && count(array_filter($v['diagnostics'], static fn(array $d): bool =>
            $d['code'] === 'unresolved_reference' && $d['detail'] === 'contact_not_customer')) === 1);
$t->checkModule('a purchase-only payee contact is never eligible as a sales customer', $a, $app, 'POST',
    $nbBase . '/neutral-import/review', $niRequest($niBundle('22000', 'payee')), 200,
    static fn(array $v): bool => $v['records']['invoices']['mapped'] === 0
        && count(array_filter($v['diagnostics'], static fn(array $d): bool =>
            $d['code'] === 'unresolved_reference' && $d['detail'] === 'contact_not_customer')) === 1);
$t->checkModule('a paid status without matching paid evidence is withheld, never inferred', $a, $app, 'POST',
    $nbBase . '/neutral-import/review', $niRequest($niBundle('22000', 'customer', 'paid', '5000')), 200,
    static fn(array $v): bool => $v['records']['invoices']['mapped'] === 0
        && count(array_filter($v['diagnostics'], static fn(array $d): bool =>
            $d['code'] === 'bill_payment_review_required')) === 1);
$niReview = $t->checkModule('the sales-invoice review maps the invoice with exact receivable controls', $a, $app, 'POST',
    $nbBase . '/neutral-import/review', $niRequest($niGood), 200,
    static fn(array $v): bool => $v['records']['invoices'] === ['verified' => 1, 'mapped' => 1, 'withheld' => 0]
        && $v['records']['invoice_lines'] === ['verified' => 1, 'mapped' => 1, 'withheld' => 0]
        && in_array(['control' => 'invoices_total', 'currency' => 'BRL', 'scale' => 2, 'minor' => '22000'],
            $v['controls'], true)
        && in_array(['control' => 'invoices_outstanding', 'currency' => 'BRL', 'scale' => 2, 'minor' => '17000'],
            $v['controls'], true));
$niLast = count($niReview['batches']) - 1;
foreach ($niReview['batches'] as $niBatch) {
    $niIndex = (int)$niBatch['index'];
    $niBinding = $niRequest($niGood, ['batchIndex' => $niIndex, 'mappingHash' => $niReview['mappingHash']]);
    $niPlan = $t->checkModule('the sales-invoice batch ' . $niIndex . ' plans in dependency order', $a, $app, 'POST',
        $nbBase . '/neutral-import/plan', $niBinding, 200,
        static fn(array $v): bool => $v['plan']['writes'] === false
            && ($niIndex < $niLast ? $v['plan']['ready'] === true : true));
    $niApply = $niBinding + ['planHash' => $niPlan['plan']['planHash'], 'confirmed' => true, 'limit' => 100];
    $t->checkModule('a stale mapping hash is refused for the sales-invoice batch ' . $niIndex, $a, $app, 'POST',
        $nbBase . '/neutral-import/apply', ['mappingHash' => str_repeat('0', 64)] + $niApply, 409);
    $t->checkModule('the confirmed sales-invoice batch ' . $niIndex . ' applies', $a, $app, 'POST',
        $nbBase . '/neutral-import/apply', $niApply, 200,
        static fn(array $v): bool => $v['complete'] === true);
    $t->checkModule('the sales-invoice batch ' . $niIndex . ' replays without duplicates', $a, $app, 'POST',
        $nbBase . '/neutral-import/apply', $niApply, 200,
        static fn(array $v): bool => $v['created'] === 0 && $v['complete'] === true);
}
$niJournalsAfter = $t->check('journals after the sales-invoice neutral import', $a, 'GET', $nbBase . '/journals', null, 200);
if ($niJournalsAfter !== $nbJournalsBefore) {
    throw new \RuntimeException('The sales-invoice neutral import posted journal entries.');
}

// Paired transfer, unpaired leg, conflicting allocation and missing document target.
$hrLeg = static fn(string $id, string $type, string $minor, string $account, array $refs, string $reference): array =>
    $hrRecord($id, 'settlement', $hrMoney($minor),
        array_merge([$hrRef('accounts', $account, 'account', 'reference')], $refs),
        ['type' => $type, 'paid_at' => '2024-03-06 10:00:00', 'status' => 'paid', 'reference' => $reference]);
$hrChunks2 = [
    'accounts' => [
        $hrRecord('acc-1', 'master_data', [], [], ['name' => 'Synthetic bank']),
        $hrRecord('acc-2', 'master_data', [], [], ['name' => 'Synthetic savings']),
    ],
    'bills' => [$hrRecord('bill-2', 'commercial_document', $hrMoney('10000'), [],
        ['issued_at' => '2024-03-01', 'status' => 'open'])],
    'settlements' => [
        $hrLeg('tr-out', 'expense_transfer', '3000', 'acc-1', [], 'TRF-1'),
        $hrLeg('tr-in', 'income_transfer', '3000', 'acc-2', [], 'TRF-1'),
        $hrLeg('tr-orphan', 'expense_transfer', '700', 'acc-1', [], 'TRF-ORPHAN'),
        $hrLeg('pay-a', 'expense', '7000', 'acc-1', [$hrRef('bills', 'bill-2', 'bill', 'parent')], 'PAY-A'),
        $hrLeg('pay-b', 'expense', '4000', 'acc-1', [$hrRef('bills', 'bill-2', 'bill', 'parent')], 'PAY-B'),
        $hrLeg('pay-ghost', 'expense', '250', 'acc-1', [$hrRef('invoices', 'inv-ghost', 'invoice', 'parent')], 'PAY-G'),
    ],
];
$hrManifestChunks2 = [];
$hrResources2 = [];
$hrChunkTexts2 = [];
foreach ($hrChunks2 as $resource => $records) {
    $text = $hrEncode(['format' => 'librefinance.interchange.chunk.v1', 'id' => 'c2-' . $resource,
        'workspaceId' => $hrWs, 'resource' => $resource, 'records' => $records]);
    $hrChunkTexts2['c2-' . $resource] = $text;
    $hrManifestChunks2[] = ['id' => 'c2-' . $resource, 'workspaceId' => $hrWs, 'resource' => $resource,
        'count' => count($records), 'bytes' => strlen($text), 'sha256' => hash('sha256', $text)];
    $hrResources2[] = ['resource' => $resource, 'status' => 'complete', 'count' => count($records)];
}
foreach (['payments', 'transfers', 'reconciliations', 'bank_statement_lines'] as $resource) {
    $hrResources2[] = ['resource' => $resource, 'status' => 'empty', 'count' => 0];
}
// The interchange validator rejects a reference to a missing record of a complete collection,
// so the missing document target lives in a truncated collection: absence is not provable.
$hrResources2[] = ['resource' => 'invoices', 'status' => 'truncated', 'count' => null];
$hrManifest2 = $hrEncode(['format' => 'librefinance.interchange.v1',
    'source' => ['system' => 'generic', 'instanceId' => 'hr-inst', 'version' => '1'],
    'snapshotId' => 'hr-snap-2', 'cutoff' => '2024-12-31T00:00:00Z',
    'workspaces' => [['id' => $hrWs, 'resources' => $hrResources2]],
    'chunks' => $hrManifestChunks2, 'artifacts' => []]);
$hrBody2 = ['bundleJson' => $hrEncode(['manifest' => $hrManifest2, 'chunks' => $hrChunkTexts2])];
$hrItem = static function (array $plan, string $resource, string $id): ?array {
    foreach ($plan['items'] as $item) {
        if ($item['resource'] === $resource && $item['id'] === $id) {
            return $item;
        }
    }
    return null;
};
$hrTotal = static function (array $plan, string $account): ?array {
    foreach ($plan['controlTotals'] as $row) {
        if ($row['accountSourceId'] === $account && $row['currency'] === 'BRL') {
            return $row;
        }
    }
    return null;
};
$hrPlan2 = $t->checkModule('paired transfer, unpaired leg and conflicting allocation are classified', $a,
    $app, 'POST', $hrPath, $hrBody2, 200,
    static function(array $v) use ($hrItem, $hrTotal): bool {
        $out = $hrItem($v, 'settlements', 'tr-out');
        $in = $hrItem($v, 'settlements', 'tr-in');
        $orphan = $hrItem($v, 'settlements', 'tr-orphan');
        $a1 = $hrItem($v, 'settlements', 'pay-a');
        $b1 = $hrItem($v, 'settlements', 'pay-b');
        $ghost = $hrItem($v, 'settlements', 'pay-ghost');
        $bill = $hrItem($v, 'bills', 'bill-2');
        if (in_array(null, [$out, $in, $orphan, $a1, $b1, $ghost, $bill], true)) {
            return false;
        }
        $acc1 = $hrTotal($v, 'acc-1');
        $acc2 = $hrTotal($v, 'acc-2');
        return $v['readOnly'] === true && $v['sourceActivated'] === false
            && $out['classification'] === 'transfer_leg' && $in['classification'] === 'transfer_leg'
            && $orphan['classification'] === 'transfer_leg'
            && in_array('paired_transfer', $out['evidence'], true)
            && in_array('paired_transfer', $in['evidence'], true)
            && in_array('transfer_leg_unpaired', $orphan['evidence'], true)
            && !in_array('paired_transfer', $orphan['evidence'], true)
            && $out['counted'] !== $in['counted'] // one economic event, one counted leg
            && $orphan['counted'] === true
            && $a1['classification'] === 'document_settlement'
            && in_array('conflicting_allocation', $a1['evidence'], true)
            && in_array('conflicting_allocation', $b1['evidence'], true)
            && in_array('conflicting_allocation', $bill['evidence'], true)
            && $bill['allocation']['state'] === 'conflict'
            && $bill['allocation']['allocatedMinor'] === '11000'
            && $bill['allocation']['remainingMinor'] === null
            && in_array('document_collection_unknown', $ghost['evidence'], true)
            && !in_array('document_target_unresolved', $ghost['evidence'], true)
            && $v['complete'] === false
            && $v['counts']['transferLegs'] === 3 && $v['counts']['documentSettlements'] === 3
            && $v['counts']['economicEvents'] === 5
            && $acc1 !== null && $acc2 !== null
            && $acc1['outflowMinor'] === '14950' && $acc1['inflowMinor'] === '0'
            && $acc1['netMinor'] === '-14950'
            && $acc2['inflowMinor'] === '3000' && $acc2['outflowMinor'] === '0'
            && $acc2['netMinor'] === '3000';
    });
$t->checkModule('replaying the transfer and allocation bundle keeps the same plan hash', $a, $app,
    'POST', $hrPath, $hrBody2, 200,
    static fn(array $v): bool => $v['planHash'] === $hrPlan2['planHash'] && $v === $hrPlan2);
$t->checkModule('the transfer and allocation bundle differs from the first plan', $a, $app,
    'POST', $hrPath, $hrBody, 200,
    static fn(array $v): bool => $v['planHash'] === $hrPlan['planHash']
        && $v['planHash'] !== $hrPlan2['planHash']);

// Banking destination ids and fingerprints need banking access, not only imports.read.
$hrStates = static function (array $plan): array {
    $out = [];
    foreach ($plan['items'] as $item) {
        if ($item['resource'] === 'settlements') {
            $out[] = $item['destination']['state'] . '|' . var_export($item['destination']['targetId'], true);
        }
    }
    return $out;
};
$t->check('banking enabled control: unmapped movements stay unmapped', $a, 'PUT',
    $hrBase . '/modules/librefinance_banking', ['enabled' => true], 200);
$t->checkModule('banking available: settlements without mapping report unmapped', $a, $app, 'POST',
    $hrPath, $hrBody, 200,
    static fn(array $v): bool => $hrStates($v) === ['unmapped|NULL', 'unmapped|NULL']);
$t->check('disable banking for the relationship preview', $a, 'PUT',
    $hrBase . '/modules/librefinance_banking', ['enabled' => false], 200);
$t->checkModule('banking disabled: the preview reports the banking collection unknown, not unmapped',
    $a, $app, 'POST', $hrPath, $hrBody, 200,
    static fn(array $v): bool => $hrStates($v) === ['mapped_state_unknown|NULL', 'mapped_state_unknown|NULL']
        && !str_contains(json_encode($v), 'payloadHash'));
$t->check('reactivate banking after the relationship preview denial test', $a, 'PUT',
    $hrBase . '/modules/librefinance_banking', ['enabled' => true], 200);

// Neutral custom fields (#442): definitions and typed values travel through the same confirmed,
// durable-mapping batches. Synthetic data only; nothing is posted and nothing is overwritten.
$ncEncode = $hrEncode;
$ncRecord = static fn(string $id, string $layout, array $fields): array => [
    'id' => $id, 'version' => 'v1', 'kind' => 'master_data', 'state' => 'active', 'createdAt' => null,
    'updatedAt' => null, 'money' => [], 'references' => [], 'artifacts' => [],
    'fields' => (object)(['layout' => $layout] + $fields)];
$ncDef = static fn(string $id, string $key, string $type, array $options = [], bool $required = false,
    string $entity = 'contact'): array => $ncRecord($id, 'librefinance.neutral.custom_field_definition.v1',
    ['key' => $key, 'label' => 'Synthetic ' . $key, 'field_type' => $type, 'entity_kind' => $entity,
        'required' => $required] + ($options === [] ? [] : ['options' => $options]));
$ncVal = static fn(string $id, string $entityId, string $key, string $value): array => $ncRecord($id,
    'librefinance.neutral.custom_field_value.v1', ['entity_kind' => 'contact', 'entity_id' => $entityId,
        'definition_key' => $key, 'value' => $value]);
$ncBuild = static function (string $ws, string $contactId, string $contactName, array $definitions, array $values)
    use ($ncEncode, $hrRecord): array {
    $groups = ['contacts' => [$hrRecord($contactId, 'master_data', [], [], ['name' => $contactName, 'kind' => 'customer'])],
        'custom_field_definitions' => $definitions, 'custom_field_values' => $values];
    $resources = [];
    $descriptors = [];
    $texts = [];
    foreach ($groups as $resource => $records) {
        $resources[] = ['resource' => $resource, 'status' => 'complete', 'count' => count($records)];
        $id = 'nc-' . (count($descriptors) + 1);
        $text = $ncEncode(['format' => 'librefinance.interchange.chunk.v1', 'id' => $id,
            'workspaceId' => $ws, 'resource' => $resource, 'records' => $records]);
        $texts[$id] = $text;
        $descriptors[] = ['id' => $id, 'workspaceId' => $ws, 'resource' => $resource,
            'count' => count($records), 'bytes' => strlen($text), 'sha256' => hash('sha256', $text)];
    }
    $manifest = $ncEncode(['format' => 'librefinance.interchange.v1',
        'source' => ['system' => 'generic', 'instanceId' => 'nc-inst-' . $ws, 'version' => '1'],
        'snapshotId' => 'nc-snap', 'cutoff' => '2026-01-31T00:00:00Z',
        'workspaces' => [['id' => $ws, 'resources' => $resources]],
        'chunks' => $descriptors, 'artifacts' => []]);
    return ['manifest' => $manifest, 'bundleJson' => $ncEncode(['manifest' => $manifest, 'chunks' => $texts])];
};
$ncReq = static fn(array $b, string $ws, array $extra = []): array => ['bundleJson' => $b['bundleJson'],
    'sourceWorkspaceId' => $ws] + $extra;
$ncSetup = static function (string $label, array $b, string $ws) use ($t, $a, $app, $nbBase, $ncReq): array {
    $t->checkModule($label . ': the source is bound explicitly', $a, $app, 'POST', $nbBase . '/source-bindings',
        $ncReq($b, $ws) + ['sourceCompanyId' => $ws, 'evidenceDigest' => hash('sha256', $b['manifest']),
            'expectedRevision' => 0], 200);
    return $t->checkModule($label . ': the review is read-only', $a, $app, 'POST',
        $nbBase . '/neutral-import/review', $ncReq($b, $ws), 200, static fn(array $v): bool => $v['writes'] === false);
};
$ncPlan = static fn(string $label, array $b, string $ws, array $review, int $i): array => $t->checkModule($label,
    $a, $app, 'POST', $nbBase . '/neutral-import/plan',
    $ncReq($b, $ws, ['batchIndex' => $i, 'mappingHash' => $review['mappingHash']]), 200);
$ncApply = static fn(string $label, array $b, string $ws, array $review, array $plan, int $i, int $status,
    ?callable $check = null, array $extra = []): mixed => $t->checkModule($label, $a, $app, 'POST',
    $nbBase . '/neutral-import/apply', $ncReq($b, $ws, ['batchIndex' => $i, 'mappingHash' => $review['mappingHash'],
        'planHash' => $plan['plan']['planHash'], 'confirmed' => true] + $extra + ['limit' => 100]), $status, $check);
$ncFields = static fn(): array => array_column($t->check('custom field definitions of contacts', $a, 'GET',
    $nbBase . '/custom-fields/contact', null, 200)['fields'], null, 'key');
$ncFieldsBefore = array_keys($ncFields());

// Source A: a clean bundle with three typed fields, applied through contacts, definitions and values.
$ncA = 'nca-' . $tag;
$ncABundle = $ncBuild($ncA, 'cust-1', 'Synthetic custom-field customer A', [
    $ncDef('d-region', 'ncregion', 'select', ['north', 'south']), $ncDef('d-score', 'ncscore', 'number'),
    $ncDef('d-vip', 'ncvip', 'boolean')], [
    $ncVal('v-region', 'cust-1', 'ncregion', 'north'), $ncVal('v-score', 'cust-1', 'ncscore', '10.50'),
    $ncVal('v-vip', 'cust-1', 'ncvip', 'true')]);
$ncAReview = $ncSetup('custom fields A', $ncABundle, $ncA);
if ($ncAReview['records']['custom_field_definitions'] !== ['verified' => 3, 'mapped' => 3, 'withheld' => 0]
    || $ncAReview['records']['custom_field_values'] !== ['verified' => 3, 'mapped' => 3, 'withheld' => 0]
    || count($ncAReview['batches']) !== 3) {
    throw new \RuntimeException('The custom-field review did not map every definition and value in three batches.');
}
$t->checkModule('an outsider cannot preview custom fields in this workspace', $b, $app, 'POST',
    $nbBase . '/neutral-import/review', $ncReq($ncABundle, $ncA), 404);
$ncAContacts = $ncPlan('custom fields A: the contact batch plans', $ncABundle, $ncA, $ncAReview, 0);
$ncApply('custom fields A: the contact batch applies', $ncABundle, $ncA, $ncAReview, $ncAContacts, 0, 200,
    static fn(array $v): bool => $v['created'] === 1 && $v['complete'] === true);
$t->checkModule('a value batch cannot be planned ready before its definitions are applied', $a, $app, 'POST',
    $nbBase . '/neutral-import/plan', $ncReq($ncABundle, $ncA, ['batchIndex' => 2,
        'mappingHash' => $ncAReview['mappingHash']]), 200,
    static fn(array $v): bool => $v['plan']['ready'] === false && $v['plan']['counts']['missing_relation'] === 3
        && in_array('custom_field_definition_not_imported', $v['plan']['records'][0]['reasons'], true));
$ncADefs = $ncPlan('custom fields A: the definition batch plans', $ncABundle, $ncA, $ncAReview, 1);
if ($ncADefs['plan']['ready'] !== true || $ncADefs['plan']['counts']['create_candidate'] !== 3) {
    throw new \RuntimeException('The clean definition batch is not ready with three create candidates.');
}
$ncApply('a stale mapping hash is refused for the definition batch', $ncABundle, $ncA,
    ['mappingHash' => str_repeat('0', 64)], $ncADefs, 1, 409);
$ncApply('custom fields A: the confirmed definition batch applies', $ncABundle, $ncA, $ncAReview, $ncADefs, 1, 200,
    static fn(array $v): bool => $v['created'] === 3 && $v['complete'] === true);
$ncApply('custom fields A: the definition batch replays without duplicates', $ncABundle, $ncA, $ncAReview, $ncADefs, 1, 200,
    static fn(array $v): bool => $v['created'] === 0 && $v['replayed'] === 3 && $v['complete'] === true);
$ncAValues = $ncPlan('custom fields A: the value batch plans ready', $ncABundle, $ncA, $ncAReview, 2);
if ($ncAValues['plan']['ready'] !== true) {
    throw new \RuntimeException('The value batch is not ready after its definitions were applied.');
}
// Interruption and resume: one value per step; the resumed run repeats nothing.
$ncApply('custom fields A: the first value step stops after one record', $ncABundle, $ncA, $ncAReview, $ncAValues, 2, 200,
    static fn(array $v): bool => $v['created'] === 1 && $v['complete'] === false && $v['nextOffset'] === 1,
    ['limit' => 1]);
$ncApply('custom fields A: the interrupted run resumes at its offset', $ncABundle, $ncA, $ncAReview, $ncAValues, 2, 200,
    static fn(array $v): bool => $v['created'] === 2 && $v['complete'] === true, ['offset' => 1]);
$ncApply('custom fields A: the completed value batch replays without writes', $ncABundle, $ncA, $ncAReview, $ncAValues, 2, 200,
    static fn(array $v): bool => $v['created'] === 0 && $v['replayed'] === 3 && $v['complete'] === true);
$ncFieldsA = $ncFields();
$t->check('typed values keep their exact types and strings', $a, 'GET',
    $nbBase . '/contacts?search=' . rawurlencode('Synthetic custom-field customer A'), null, 200,
    static fn(array $v): bool => count($v['contacts']) === 1
        && ($v['contacts'][0]['custom_fields'][(string)$ncFieldsA['ncregion']['id']] ?? null) === 'north'
        && ($v['contacts'][0]['custom_fields'][(string)$ncFieldsA['ncscore']['id']] ?? null) === '10.50'
        && ($v['contacts'][0]['custom_fields'][(string)$ncFieldsA['ncvip']['id']] ?? null) === true);
$t->checkModule('the imported definitions keep type, options and required flag', $a, $app, 'GET',
    $nbBase . '/coverage?sourceCompanyId=' . $ncA, null, 200, static fn(array $v): bool => $v['kinds']['contact']['mapped'] === 1);
if (($ncFieldsA['ncregion']['type'] ?? null) !== 'select' || ($ncFieldsA['ncregion']['options'] ?? null) !== ['north', 'south']
    || ($ncFieldsA['ncscore']['type'] ?? null) !== 'number' || ($ncFieldsA['ncvip']['required'] ?? null) !== false) {
    throw new \RuntimeException('An imported custom-field definition lost its type, options or required flag.');
}

// Drift after a completed import: a mapped value changed or cleared natively is a conflict, never replayed as unchanged.
$ncAContactId = 0;
$t->check('custom fields A: the mapped contact is found for the drift check', $a, 'GET',
    $nbBase . '/contacts?search=' . rawurlencode('Synthetic custom-field customer A'), null, 200,
    static function (array $v) use (&$ncAContactId): bool {
        $ncAContactId = (int)($v['contacts'][0]['id'] ?? 0);
        return $ncAContactId > 0;
    });
$ncAAll = [(string)$ncFieldsA['ncregion']['id'] => 'north', (string)$ncFieldsA['ncscore']['id'] => '10.50',
    (string)$ncFieldsA['ncvip']['id'] => true];
foreach (['changed' => [(string)$ncFieldsA['ncregion']['id'] => 'south'] + $ncAAll,
    'cleared' => [(string)$ncFieldsA['ncregion']['id'] => null] + $ncAAll] as $ncDriftName => $ncDriftFields) {
    $t->check('custom fields A: a native edit ' . $ncDriftName . ' the mapped value', $a, 'PUT',
        $nbBase . '/contacts/' . $ncAContactId, ['name' => 'Synthetic custom-field customer A', 'kind' => 'customer',
            'customFields' => $ncDriftFields], 200);
    $ncADrift = $ncPlan('custom fields A: the drifted (' . $ncDriftName . ') value batch plans', $ncABundle, $ncA, $ncAReview, 2);
    $ncADriftReasons = [];
    foreach ($ncADrift['plan']['records'] as $ncADriftRecord) {
        foreach ($ncADriftRecord['reasons'] ?? [] as $ncADriftReason) {
            $ncADriftReasons[] = $ncADriftReason;
        }
    }
    if ($ncADrift['plan']['ready'] !== false || $ncADrift['plan']['counts']['conflict'] < 1
        || !in_array('custom_field_value_drifted', $ncADriftReasons, true)) {
        throw new \RuntimeException('A drifted mapped value (' . $ncDriftName . ') was not reported as a conflict.');
    }
    $ncApply('custom fields A: a drifted (' . $ncDriftName . ') mapped value is refused, not replayed', $ncABundle, $ncA,
        $ncAReview, $ncADrift, 2, 409);
}
$t->check('custom fields A: the native value is restored after the drift check', $a, 'PUT',
    $nbBase . '/contacts/' . $ncAContactId, ['name' => 'Synthetic custom-field customer A', 'kind' => 'customer',
        'customFields' => $ncAAll], 200);
$ncApply('custom fields A: the restored value batch replays again', $ncABundle, $ncA, $ncAReview,
    $ncPlan('custom fields A: the restored value batch plans', $ncABundle, $ncA, $ncAReview, 2), 2, 200,
    static fn(array $v): bool => $v['created'] === 0 && $v['replayed'] === 3 && $v['complete'] === true);

// Source B: an identical definition is adopted; an existing different value is a conflict, never overwritten.
$ncB = 'ncb-' . $tag;
$ncBBundle = $ncBuild($ncB, 'cust-b', 'Synthetic custom-field customer B', [
    $ncDef('d-region', 'ncregion', 'select', ['north', 'south'])], [$ncVal('v-region', 'cust-b', 'ncregion', 'north')]);
$ncBReview = $ncSetup('custom fields B', $ncBBundle, $ncB);
$ncBContact = $ncPlan('custom fields B: the contact batch plans', $ncBBundle, $ncB, $ncBReview, 0);
$ncBContactResult = $ncApply('custom fields B: the contact batch applies', $ncBBundle, $ncB, $ncBReview, $ncBContact, 0, 200,
    static fn(array $v): bool => $v['created'] === 1);
$ncBDefs = $ncPlan('custom fields B: an identical definition plans as an adoption', $ncBBundle, $ncB, $ncBReview, 1);
if ($ncBDefs['plan']['ready'] !== true) {
    throw new \RuntimeException('An identical existing definition was not adopted.');
}
$ncApply('custom fields B: the identical definition is adopted, not duplicated', $ncBBundle, $ncB, $ncBReview, $ncBDefs, 1, 200,
    static fn(array $v): bool => $v['created'] === 1 && $v['items'][0]['destinationId'] === (int)$ncFieldsA['ncregion']['id']);
if (array_keys($ncFields()) !== array_keys($ncFieldsA)) {
    throw new \RuntimeException('Adopting a definition created another one.');
}
$ncBContactId = (int)$ncBContactResult['items'][0]['destinationId'];
$t->check('a native edit sets a different value on the imported contact', $a, 'PUT',
    $nbBase . '/contacts/' . $ncBContactId, ['name' => 'Synthetic custom-field customer B', 'kind' => 'customer',
        'customFields' => [(string)$ncFieldsA['ncregion']['id'] => 'south']], 200);
$ncBValues = $ncPlan('custom fields B: the value batch plans', $ncBBundle, $ncB, $ncBReview, 2);
if ($ncBValues['plan']['ready'] !== false || $ncBValues['plan']['counts']['conflict'] !== 1
    || !in_array('custom_field_value_conflict', $ncBValues['plan']['records'][0]['reasons'], true)) {
    throw new \RuntimeException('A conflicting existing value was not reported as a conflict.');
}
$ncApply('custom fields B: a conflicting value is refused', $ncBBundle, $ncB, $ncBReview, $ncBValues, 2, 409);
$t->check('the existing different value was never overwritten', $a, 'GET',
    $nbBase . '/contacts?search=' . rawurlencode('Synthetic custom-field customer B'), null, 200,
    static fn(array $v): bool => ($v['contacts'][0]['custom_fields'][(string)$ncFieldsA['ncregion']['id']] ?? null) === 'south');

// Source C: a conflicting definition, an unsupported type, an unsupported entity and a required-field interaction.
$ncC = 'ncc-' . $tag;
$ncCBundle = $ncBuild($ncC, 'cust-c', 'Synthetic custom-field customer C', [
    $ncDef('d-region', 'ncregion', 'text'), $ncDef('d-ratio', 'ncratio', 'currency'),
    $ncDef('d-company', 'ncnote', 'text', [], false, 'company'), $ncDef('d-must', 'ncmust', 'text', [], true),
    $ncDef('d-other', 'ncother', 'text')], [$ncVal('v-ghost', 'ghost', 'ncother', 'x'),
    $ncVal('v-nodef', 'cust-c', 'ncnone', 'x')]);
$ncCReview = $ncSetup('custom fields C', $ncCBundle, $ncC);
$ncCodes = static fn(array $review, string $code): array => array_values(array_map(
    static fn(array $d): string => $d['resource'] . '/' . $d['recordId'],
    array_filter($review['diagnostics'], static fn(array $d): bool => $d['code'] === $code)));
if ($ncCodes($ncCReview, 'custom_field_type_unsupported') !== ['custom_field_definitions/d-ratio']
    || $ncCodes($ncCReview, 'custom_field_entity_unsupported') !== ['custom_field_definitions/d-company']
    || $ncCodes($ncCReview, 'custom_field_required_interaction') !== ['custom_field_definitions/d-must']
    || $ncCodes($ncCReview, 'custom_field_entity_unmapped') !== ['custom_field_values/v-ghost']
    || $ncCodes($ncCReview, 'custom_field_definition_unmapped') !== ['custom_field_values/v-nodef']) {
    throw new \RuntimeException('The custom-field diagnostics are not distinct and complete.');
}
$ncApply('custom fields C: the contact batch applies', $ncCBundle, $ncC, $ncCReview,
    $ncPlan('custom fields C: the contact batch plans', $ncCBundle, $ncC, $ncCReview, 0), 0, 200);
$ncCDefs = $ncPlan('custom fields C: the definition batch plans', $ncCBundle, $ncC, $ncCReview, 1);
$ncCRegion = array_values(array_filter($ncCDefs['plan']['records'],
    static fn(array $r): bool => $r['sourceId'] === 'd-region'));
if ($ncCDefs['plan']['ready'] !== false || count($ncCRegion) !== 1
    || !in_array('custom_field_definition_conflict', $ncCRegion[0]['reasons'], true)) {
    throw new \RuntimeException('A same-key definition with another type was not reported as a conflict.');
}
$ncApply('custom fields C: a conflicting definition is refused', $ncCBundle, $ncC, $ncCReview, $ncCDefs, 1, 409);
if (array_keys($ncFields()) !== array_keys($ncFieldsA)
    || ($ncFields()['ncregion']['type'] ?? null) !== 'select') {
    throw new \RuntimeException('A conflicting definition changed the existing definition.');
}

// Database compatibility: the mapping tables hold the source identity; the import left no journal behind.
foreach (['customField' => 3, 'customValue' => 3] as $ncKind => $ncMapped) {
    if ($nsCount('lfm_records', ['space_id' => (int)$nbSpace['id']],
        ['record_kind' => $ncKind, 'source_company_id' => $ncA]) !== $ncMapped) {
        throw new \RuntimeException('The durable mapping of ' . $ncKind . ' is incomplete.');
    }
}
$t->check('journals after the custom-field import', $a, 'GET', $nbBase . '/journals', null, 200,
    static fn(array $v): bool => $v === $nbJournalsBefore);

// Success, tampered, viewer, outsider and replay calls left every financial listing unchanged.
$hrAfter = $hrSnapshot('after the relationship preview');
foreach (array_keys($hrBefore) as $hrKey) {
    $t->check('the relationship preview left ' . $hrKey . ' unchanged', $a, 'GET',
        $hrBase . '/contacts', null, 200, static fn(array $v): bool => $hrAfter[$hrKey] === $hrBefore[$hrKey]);
}
$t->checkModule('the preview still created no transaction mapping after every call', $a, $app, 'GET',
    $hrBase . '/movement-coverage?sourceCompanyId=' . $hrWs, null, 200,
    static fn(array $v): bool => ($v['mapped'] ?? null) === 0 && ($v['targetPresent'] ?? null) === 0);
$t->checkModule('the preview still created no transfer mapping after every call', $a, $app, 'GET',
    $hrBase . '/transfer-coverage?sourceCompanyId=' . $hrWs, null, 200,
    static fn(array $v): bool => ($v['mapped'] ?? null) === 0 && ($v['targetPresent'] ?? null) === 0);
$t->checkModule('no source was activated by the preview', $a, $app, 'GET',
    $hrBase . '/coverage?sourceCompanyId=' . $hrWs, null, 200,
    static fn(array $v): bool => array_sum(array_column($v['kinds'], 'mapped')) === 0
        && ($v['sourceInventoryVerified'] ?? null) === false);

// Historical contact profile (#434): complete profile, invalid fields, workspace access, replays.
$cpWorkspace = $t->check('create isolated contact profile import workspace', $a, 'POST', '/spaces', [
    'name' => 'Synthetic contact profile import', 'kind' => 'organization', 'currency' => 'BRL',
], 201);
$cpBase = '/spaces/' . (int)$cpWorkspace['id'];
$cpProfile = ['contactPerson' => 'Pessoa Sintética', 'phone' => '+55 (21) 0000-0000',
    'website' => 'https://example.invalid/contact',
    'billingAddress' => ['line1' => 'Rua Exemplo, 12', 'line2' => null, 'city' => 'São José',
        'region' => 'RJ', 'postalCode' => '00123-000', 'country' => 'BR'],
    'shippingAddress' => ['line1' => 'Synthetic street', 'city' => 'Lisboa',
        'postalCode' => '0000-000', 'country' => 'PT']];
$cpBatch = [
    'format' => 'librefinance.normalized.v1',
    'source' => ['system' => 'generic', 'companyId' => 'profile-' . $tag],
    'contacts' => [
        ['sourceId' => 'cp-1', 'name' => 'Synthetic profile customer', 'kind' => 'customer',
            'email' => null, 'taxId' => null] + $cpProfile,
        ['sourceId' => 'cp-2', 'name' => 'Synthetic legacy customer', 'kind' => 'vendor',
            'email' => null, 'taxId' => null],
    ],
    'categories' => [],
];
$cpRequest = ['exportJson' => json_encode($cpBatch, JSON_THROW_ON_ERROR)];
$t->checkModule('another user cannot preview a contact profile import', $b, $app, 'POST',
    $cpBase . '/preview', $cpRequest, 404);
foreach ([
    'invalid website scheme' => ['website' => 'javascript:alert(1)'],
    'invalid country' => ['billingAddress' => ['country' => 'br']],
    'unknown address field' => ['shippingAddress' => ['regionCode' => 'R']],
    'oversized phone' => ['phone' => str_repeat('1', 61)],
] as $cpLabel => $cpBad) {
    $cpInvalid = $cpBatch;
    $cpInvalid['contacts'][0] = array_replace($cpInvalid['contacts'][0], $cpBad);
    $t->checkModule('invalid contact profile is rejected: ' . $cpLabel, $a, $app, 'POST',
        $cpBase . '/preview', ['exportJson' => json_encode($cpInvalid, JSON_THROW_ON_ERROR)], 422);
}
$cpPreview = $t->checkModule('preview shows the contact profile without writing', $a, $app, 'POST',
    $cpBase . '/preview', $cpRequest, 200, static function (array $v) use ($cpProfile): bool {
        $rows = array_values(array_filter($v['records'] ?? [], static fn(array $r): bool => $r['kind'] === 'contact'));
        $profiles = array_column($rows, 'profile', 'sourceId');
        return ($v['ready'] ?? false) === true && count($rows) === 2
            && ($profiles['cp-1']['billingAddress']['country'] ?? null) === 'BR'
            && ($profiles['cp-1']['shippingAddress']['country'] ?? null) === 'PT'
            && !array_key_exists('line2', $profiles['cp-1']['billingAddress'])
            && !array_key_exists('cp-2', $profiles)
            && $profiles['cp-1']['contactPerson'] === $cpProfile['contactPerson'];
    });
$t->check('contact profile preview left contacts unmodified', $a, 'GET', $cpBase . '/contacts',
    null, 200, static fn(array $v): bool => $v['contacts'] === []);
$t->checkModule('contact profile import writes the complete profile', $a, $app, 'POST',
    $cpBase . '/import', $cpRequest + ['previewHash' => $cpPreview['previewHash'], 'confirmed' => true],
    200, static fn(array $v): bool => ($v['created'] ?? null) === 2 && ($v['skipped'] ?? null) === 0);
$t->check('imported contacts carry the profile; absent fields stay absent', $a, 'GET', $cpBase . '/contacts',
    null, 200, static function (array $v) use ($cpProfile): bool {
        $byName = array_column($v['contacts'] ?? [], null, 'name');
        $p = $byName['Synthetic profile customer']['profile'] ?? null;
        $legacy = $byName['Synthetic legacy customer']['profile'] ?? null;
        return is_array($p) && is_array($legacy)
            && $p['contactPerson'] === $cpProfile['contactPerson']
            && $p['phone'] === $cpProfile['phone'] && $p['website'] === $cpProfile['website']
            && $p['billingAddress']['postalCode'] === '00123-000'
            && $p['billingAddress']['line2'] === null
            && $p['shippingAddress']['line1'] === 'Synthetic street'
            && $p['shippingAddress']['region'] === null
            && $legacy['phone'] === null && $legacy['billingAddress']['country'] === null
            && $legacy['shippingAddress']['city'] === null;
    });
$t->checkModule('identical contact profile replay is idempotent', $a, $app, 'POST',
    $cpBase . '/import', $cpRequest + ['previewHash' => $cpPreview['previewHash'], 'confirmed' => true],
    200, static fn(array $v): bool => ($v['created'] ?? null) === 0 && ($v['skipped'] ?? null) === 2);
$cpConflict = $cpBatch;
$cpConflict['contacts'][0]['phone'] = '+55 (21) 9999-9999';
$cpConflictRequest = ['exportJson' => json_encode($cpConflict, JSON_THROW_ON_ERROR)];
$cpConflictPreview = $t->checkModule('conflicting contact profile replay is a visible conflict', $a, $app,
    'POST', $cpBase . '/preview', $cpConflictRequest, 200, static fn(array $v): bool =>
        ($v['ready'] ?? true) === false && ($v['counts']['conflict'] ?? null) === 1
        && count(array_filter($v['issues'] ?? [], static fn(array $i): bool =>
            $i['sourceId'] === 'cp-1' && $i['reason'] === 'source_record_changed')) === 1);
$t->checkModule('conflicting contact profile replay cannot be applied', $a, $app, 'POST',
    $cpBase . '/import', $cpConflictRequest + ['previewHash' => $cpConflictPreview['previewHash'],
        'confirmed' => true], 409);
$t->check('conflicting replay left the existing contact unchanged', $a, 'GET', $cpBase . '/contacts',
    null, 200, static fn(array $v): bool =>
        (array_column($v['contacts'] ?? [], null, 'name')['Synthetic profile customer']['profile']['phone'] ?? null)
            === '+55 (21) 0000-0000' && count($v['contacts']) === 2);

$t->finish();
