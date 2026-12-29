<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
// Module fields end to end: a synthetic module app (tests/integration/fixtures/librefinance_fieldtest,
// mounted beside the core app) registers fields; core keeps them as locked custom fields, fills
// document defaults from the contact, carries item values over draft edits, scopes a movement field
// to outflows, filters lists by them, and hides them while the app is disabled. A field the app
// declares for another module (moduleId) is read and written through FinanceApi by that module only.
require_once dirname(__DIR__, 4) . '/lib/base.php';
require_once __DIR__ . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

// Run again in a child process (which boots with the fixture enabled), it calls FinanceApi as the
// module that the fixture's 'note' field names, and as others, and prints the outcomes as JSON.
if (($argv[1] ?? '') === '--module-values') {
    [$spaceId, $supplier, $other, $billId] = array_map('intval', array_slice($argv, 3, 4));
    Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($argv[2]));
    $api = Server::get(FinanceApi::class);
    $run = static function (callable $fn): mixed {
        try {
            return $fn();
        } catch (\DomainException $e) {
            return $e->getMessage();
        }
    };
    echo json_encode([
        'write' => $run(fn() => $api->setModuleFieldValues($spaceId, 'librefinance_reports', 'note', 'contact',
            [$supplier => 'Kept by reports'])),
        'read' => $run(fn() => $api->moduleFieldValues($spaceId, 'librefinance_reports', 'note', 'contact',
            [$supplier, $other])),
        'otherRead' => $run(fn() => $api->moduleFieldValues($spaceId, 'librefinance_banking', 'note', 'contact',
            [$supplier])),
        'otherWrite' => $run(fn() => $api->setModuleFieldValues($spaceId, 'librefinance_banking', 'note', 'contact',
            [$supplier => 'x'])),
        'ownFieldOfTheApp' => $run(fn() => $api->moduleFieldValues($spaceId, 'librefinance_reports', 'default_sector',
            'contact', [$supplier])),
        'workspaceRead' => $run(fn() => $api->customFieldValues($spaceId, 'librefinance_reports', 'bill', [$billId],
            ['sector', 'tier'])),
    ]), "\n";
    exit(0);
}

$fixture = 'librefinance_fieldtest';
$occ = static function (string ...$args): array {
    exec('php ' . escapeshellarg(\OC::$SERVERROOT . '/occ') . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1',
        $output, $code);
    return [$code, implode("\n", $output)];
};
$t = new TestHarness();
[$code, $out] = $occ('app:enable', $fixture);
$t->record('fixture module app enabled', $code === 0, $out);
try {
    $a = 'lfmaintestA'; $b = 'lfmaintestB'; $app = 'librefinance_invoicing';
    $tag = bin2hex(random_bytes(5));
    $space = $t->check('create module fields workspace', $a, 'POST', '/spaces',
        ['name' => 'Synthetic module fields ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
    $base = '/spaces/' . (int)$space['id'];
    $byKey = static fn(array $v, string $key): ?array => array_values(array_filter($v['fields'] ?? [],
        static fn(array $f): bool => ($f['ownerApp'] ?? null) === 'librefinance_fieldtest' && $f['key'] === $key))[0] ?? null;

    $contactDefs = $t->check('contact definitions list the module field', $a, 'GET', $base . '/custom-fields/contact', null, 200,
        static fn(array $v): bool => ($f = $byKey($v, 'default_sector')) !== null && $f['type'] === 'contact'
            && $f['sectionLabel'] === 'Field test' && $f['help'] === 'New bills of this supplier start with this sector.'
            && $f['appliesTo'] === 'any' && $f['defaultFrom'] === null);
    $contactField = $byKey($contactDefs, 'default_sector');
    $t->check('a module field cannot be changed by the user', $a, 'PUT',
        $base . '/custom-fields/contact/' . (int)$contactField['id'], ['label' => 'Renamed'], 409,
        static fn(array $v): bool => ($v['error'] ?? null) === 'module_field_locked');
    $billDefs = $t->check('bill definitions take the default from the contact', $a, 'GET', $base . '/custom-fields/bill', null, 200,
        static fn(array $v): bool => ($byKey($v, 'sector')['defaultFrom'] ?? null)
            === ['entity' => 'contact', 'key' => 'default_sector', 'fieldId' => (int)$contactField['id']]
            && ($byKey($v, 'tier')['options'] ?? null) === ['Gold', 'Silver']);
    $billField = (int)$byKey($billDefs, 'sector')['id'];
    $tierField = (int)$byKey($billDefs, 'tier')['id'];
    $lineField = (int)$byKey($t->check('bill item definitions list the item field', $a, 'GET',
        $base . '/custom-fields/bill_line', null, 200, static fn(array $v): bool => $byKey($v, 'sector') !== null), 'sector')['id'];
    $journalField = (int)$byKey($t->check('journal definitions scope the field to outflows', $a, 'GET',
        $base . '/custom-fields/journal', null, 200,
        static fn(array $v): bool => ($byKey($v, 'sector')['appliesTo'] ?? null) === 'outflow'), 'sector')['id'];
    $t->check('item fields are not created by users', $a, 'POST', $base . '/custom-fields/bill_line',
        ['key' => 'own_' . $tag, 'label' => 'Own', 'type' => 'text'], 422);

    $supplier = (int)$t->check('create supplier', $a, 'POST', $base . '/contacts',
        ['name' => 'Synthetic supplier ' . $tag, 'kind' => 'vendor'], 201)['id'];
    $sectorA = (int)$t->check('create sector A', $a, 'POST', $base . '/contacts',
        ['name' => 'Synthetic sector A ' . $tag, 'kind' => 'customer'], 201)['id'];
    $sectorB = (int)$t->check('create sector B', $a, 'POST', $base . '/contacts',
        ['name' => 'Synthetic sector B ' . $tag, 'kind' => 'customer'], 201)['id'];
    $values = static fn(string $kind, int $id): string => $base . '/custom-fields/' . $kind . '/values/' . $id;
    $t->check('an unknown contact is refused as a value', $a, 'PUT', $values('contact', $supplier),
        ['values' => [(string)$contactField['id'] => 999999999]], 422);
    $t->check('another user cannot set module values', $b, 'PUT', $values('contact', $supplier),
        ['values' => [(string)$contactField['id'] => $sectorA]], 404);
    $t->check('supplier gets its default sector', $a, 'PUT', $values('contact', $supplier),
        ['values' => [(string)$contactField['id'] => $sectorA]], 200,
        static fn(array $v): bool => ($v['customFields'][(string)$contactField['id']] ?? null) === $sectorA);
    $t->check('a missing record is not found', $a, 'PUT', $values('contact', 999999999),
        ['values' => [(string)$contactField['id'] => $sectorA]], 404);


    $line = static fn(string $description, array $extra = []): array => ['description' => $description,
        'quantity' => 1, 'unitPriceMinor' => 1000, 'taxRuleId' => null] + $extra;
    $bill = $t->checkModule('create bill with one item of another sector', $a, $app, 'POST', $base . '/invoices',
        ['number' => 'MF-' . $tag, 'kind' => 'bill', 'contactId' => $supplier, 'issueOn' => '2026-11-20',
         'dueOn' => '2026-12-20', 'country' => 'BR', 'customFields' => [(string)$tierField => 'Gold'],
         'lines' => [$line('First item'), $line('Second item', ['customFields' => [(string)$lineField => $sectorB]])]], 201);
    $billId = (int)$bill['id'];
    $detail = $t->checkModule('bill takes the supplier sector; the item keeps its own', $a, $app, 'GET',
        $base . '/invoices/' . $billId, null, 200,
        static fn(array $v): bool => ($v['invoice']['custom_fields'][(string)$billField] ?? null) === $sectorA
            && ($v['invoice']['custom_fields'][(string)$tierField] ?? null) === 'Gold'
            && ($v['lines'][0]['custom_fields'] ?? null) === []
            && ($v['lines'][1]['custom_fields'][(string)$lineField] ?? null) === $sectorB);
    [$first, $second] = [$detail['lines'][0], $detail['lines'][1]];
    $edit = static fn(array $lines, array $invoice): array => ['expectedVersion' => (int)$invoice['version'],
        'contactId' => $supplier, 'issueOn' => '2026-11-20', 'dueOn' => '2026-12-20', 'country' => 'BR', 'lines' => $lines];
    $t->checkModule('reorder the items and add one', $a, $app, 'PUT', $base . '/invoices/' . $billId,
        $edit([$line('Second item', ['id' => (int)$second['id']]), $line('First item', ['id' => (int)$first['id']]),
            $line('Third item')], $detail['invoice']), 200);
    $detail = $t->checkModule('item values follow their items across the edit', $a, $app, 'GET',
        $base . '/invoices/' . $billId, null, 200,
        static fn(array $v): bool => count($v['lines']) === 3 && $v['lines'][0]['description'] === 'Second item'
            && ($v['lines'][0]['custom_fields'][(string)$lineField] ?? null) === $sectorB
            && (int)$v['lines'][0]['id'] !== (int)$second['id']
            && $v['lines'][1]['custom_fields'] === [] && $v['lines'][2]['custom_fields'] === []
            && ($v['invoice']['custom_fields'][(string)$billField] ?? null) === $sectorA);
    $t->checkModule('an edit without ids keeps the values by position and clears with null', $a, $app, 'PUT',
        $base . '/invoices/' . $billId, $edit([$line('Second item'),
            $line('First item', ['customFields' => [(string)$lineField => $sectorA]]),
            $line('Third item')], $detail['invoice']), 200);
    $t->checkModule('values after the positional edit', $a, $app, 'GET', $base . '/invoices/' . $billId, null, 200,
        static fn(array $v): bool => ($v['lines'][0]['custom_fields'][(string)$lineField] ?? null) === $sectorB
            && ($v['lines'][1]['custom_fields'][(string)$lineField] ?? null) === $sectorA);
    $detail = $t->checkModule('read the draft again', $a, $app, 'GET', $base . '/invoices/' . $billId, null, 200);
    $t->checkModule('null clears an item value', $a, $app, 'PUT', $base . '/invoices/' . $billId,
        $edit([$line('Second item', ['id' => (int)$detail['lines'][0]['id'], 'customFields' => [(string)$lineField => null]]),
            $line('First item', ['id' => (int)$detail['lines'][1]['id']])], $detail['invoice']), 200);
    $t->checkModule('the cleared item has no value', $a, $app, 'GET', $base . '/invoices/' . $billId, null, 200,
        static fn(array $v): bool => count($v['lines']) === 2 && $v['lines'][0]['custom_fields'] === []
            && ($v['lines'][1]['custom_fields'][(string)$lineField] ?? null) === $sectorA);

    // The fixture declares 'note' for librefinance_reports: that module reads and writes it through
    // FinanceApi, no other module finds it.
    $t->check('the field declared for another module is listed with its app', $a, 'GET', $base . '/custom-fields/contact',
        null, 200, static fn(array $v): bool => ($byKey($v, 'note')['sectionLabel'] ?? null) === 'Field test');
    exec('php ' . escapeshellarg(__FILE__) . ' --module-values ' . escapeshellarg($a) . ' '
        . implode(' ', array_map('intval', [$space['id'], $supplier, $sectorA, $billId])) . ' 2>&1', $lines, $code);
    $api = json_decode((string)end($lines), true) ?? [];
    $expect = static fn(string $name, string $outcome, mixed $want) => $t->record($name,
        $code === 0 && array_key_exists($outcome, $api) && $api[$outcome] === $want,
        json_encode($api[$outcome] ?? implode(' ', $lines), JSON_UNESCAPED_UNICODE));
    $expect('the module it names writes it', 'write', 1);
    $expect('and reads it', 'read', [(string)$supplier => 'Kept by reports']);
    $expect('another module does not find it', 'otherRead', 'custom_field_not_found');
    $expect('nor can it write it', 'otherWrite', 'custom_field_not_found');
    $expect('the named module does not reach the app\'s other fields', 'ownFieldOfTheApp', 'custom_field_not_found');
    $expect('workspace field values leave the module fields out', 'workspaceRead', []);

    // A default naming an archived contact is not carried to a new document.
    $supplierB = (int)$t->check('create a second supplier', $a, 'POST', $base . '/contacts',
        ['name' => 'Synthetic supplier B ' . $tag, 'kind' => 'vendor'], 201)['id'];
    $sectorC = (int)$t->check('create sector C', $a, 'POST', $base . '/contacts',
        ['name' => 'Synthetic sector C ' . $tag, 'kind' => 'customer'], 201)['id'];
    $t->check('the second supplier defaults to sector C', $a, 'PUT', $values('contact', $supplierB),
        ['values' => [(string)$contactField['id'] => $sectorC]], 200);
    $t->check('archive sector C', $a, 'PUT', $base . '/contacts/' . $sectorC,
        ['name' => 'Synthetic sector C ' . $tag, 'kind' => 'customer', 'active' => false], 200);
    $archivedDefault = (int)$t->checkModule('a bill of the second supplier', $a, $app, 'POST', $base . '/invoices',
        ['number' => 'MF-B-' . $tag, 'kind' => 'bill', 'contactId' => $supplierB, 'issueOn' => '2026-11-20',
         'dueOn' => '2026-12-20', 'country' => 'BR', 'lines' => [$line('Item')]], 201)['id'];
    $t->checkModule('does not take the archived default sector', $a, $app, 'GET', $base . '/invoices/' . $archivedDefault,
        null, 200, static fn(array $v): bool => !isset($v['invoice']['custom_fields'][(string)$billField]));

    // A removed draft and its items take no values beside the record.
    $removed = $t->checkModule('create a draft to remove', $a, $app, 'POST', $base . '/invoices',
        ['number' => 'MF-R-' . $tag, 'kind' => 'bill', 'contactId' => $supplier, 'issueOn' => '2026-11-20',
         'dueOn' => '2026-12-20', 'country' => 'BR', 'lines' => [$line('Removed item')]], 201);
    $removedLine = (int)$t->checkModule('read the draft to remove', $a, $app, 'GET', $base . '/invoices/' . (int)$removed['id'],
        null, 200)['lines'][0]['id'];
    $t->checkModule('remove the draft', $a, $app, 'DELETE', $base . '/invoices/' . (int)$removed['id'] . '?expectedVersion=0',
        null, 200);
    $t->check('a removed draft takes no module values', $a, 'PUT', $values('bill', (int)$removed['id']),
        ['values' => [(string)$billField => $sectorA]], 404);
    $t->check('nor do its items', $a, 'PUT', $values('bill_line', $removedLine),
        ['values' => [(string)$lineField => $sectorA]], 404);

    $filter = static fn(int $field, string $value): string => 'customField%5B%5D=' . rawurlencode($field . ':' . $value);
    $listed = static fn(array $v): array => array_map(static fn(array $row): int => (int)$row['id'], $v['invoices'] ?? []);
    $t->checkModule('documents filtered by a module field value', $a, $app, 'GET',
        $base . '/invoices?kind=bill&' . $filter($billField, (string)$sectorA), null, 200,
        static fn(array $v): bool => $listed($v) === [$billId]
            && ($v['invoices'][0]['custom_fields'][(string)$billField] ?? null) === $sectorA);
    $t->checkModule('documents filtered by a select field and "no value"', $a, $app, 'GET',
        $base . '/invoices?kind=bill&' . $filter($tierField, 'Gold') . '&' . $filter($billField, '__none__'), null, 200,
        static fn(array $v): bool => $listed($v) === []);
    $t->checkModule('a filter by an unknown field is refused', $a, $app, 'GET',
        $base . '/invoices?kind=bill&' . $filter(999999999, '__any__'), null, 422);

    $bank = (int)$t->check('create bank account', $a, 'POST', $base . '/accounts',
        ['code' => 'MFB_' . strtoupper($tag), 'name' => 'Synthetic bank', 'class' => 'asset', 'isBank' => true], 201)['id'];
    $chart = [];
    foreach ($t->check('read chart', $a, 'GET', $base . '/accounts', null, 200)['accounts'] as $account) {
        $chart[$account['code']] = (int)$account['id'];
    }
    $journal = static fn(int $debit, int $credit, string $key, array $custom = []): array => ['debitId' => $debit,
        'creditId' => $credit, 'amountMinor' => 2500, 'date' => '2026-11-21', 'memo' => 'Synthetic ' . $key . ' ' . $tag,
        'externalKey' => 'module-fields:' . $key . ':' . $tag] + ($custom === [] ? [] : ['customFields' => $custom]);
    $expense = (int)$t->check('post an outflow with the sector', $a, 'POST', $base . '/journals',
        $journal($chart['5000'], $bank, 'out', [(string)$journalField => $sectorA]), 201)['id'];
    $t->check('an inflow cannot take the outflow field', $a, 'POST', $base . '/journals',
        $journal($bank, $chart['4000'], 'in-refused', [(string)$journalField => $sectorA]), 422,
        static fn(array $v): bool => ($v['error'] ?? null) === 'custom_field_not_applicable');
    $income = (int)$t->check('post an inflow without it', $a, 'POST', $base . '/journals',
        $journal($bank, $chart['4000'], 'in'), 201)['id'];
    $t->check('nor beside a posted inflow', $a, 'PUT', $values('journal', $income),
        ['values' => [(string)$journalField => $sectorA]], 422);
    $t->check('a posted outflow changes sector beside its postings', $a, 'PUT', $values('journal', $expense),
        ['values' => [(string)$journalField => $sectorB]], 200,
        static fn(array $v): bool => ($v['customFields'][(string)$journalField] ?? null) === $sectorB);
    $ids = static fn(array $v): array => array_map(static fn(array $row): string => $row['source'] . ':' . $row['sourceId'],
        $v['items'] ?? []);
    $t->check('movements filtered by the sector', $a, 'GET', $base . '/activity?search=' . $tag . '&' . $filter($journalField, (string)$sectorB),
        null, 200, static fn(array $v): bool => $ids($v) === ['journal:' . $expense]
            && ($v['items'][0]['customFields'][(string)$journalField] ?? null) === $sectorB);
    $t->check('movements without a sector', $a, 'GET', $base . '/activity?search=' . $tag . '&' . $filter($journalField, '__none__'),
        null, 200, static fn(array $v): bool => $ids($v) === ['journal:' . $income]);
    $t->check('a document field is not a movement filter', $a, 'GET', $base . '/activity?' . $filter($billField, '__any__'),
        null, 422);
    $own = (int)$t->check('create a workspace journal field', $a, 'POST', $base . '/custom-fields/journal',
        ['key' => 'own_' . $tag, 'label' => 'Own note', 'type' => 'text'], 201)['id'];
    $t->check('workspace fields are not written beside the record', $a, 'PUT', $values('journal', $expense),
        ['values' => [(string)$own => 'x']], 404);
    $t->check('workspace fields filter the movements too', $a, 'GET',
        $base . '/activity?search=' . $tag . '&' . $filter($own, '__any__'), null, 200,
        static fn(array $v): bool => $ids($v) === []);
} finally {
    [$code, $out] = $occ('app:disable', $fixture);
}
$t->record('fixture module app disabled', $code === 0, $out);
$t->check('a disabled module hides its fields', $a, 'GET', $base . '/custom-fields/bill', null, 200,
    static fn(array $v): bool => $byKey($v, 'sector') === null && $byKey($v, 'tier') === null);
$t->check('nor the field it declared for another module', $a, 'GET', $base . '/custom-fields/contact', null, 200,
    static fn(array $v): bool => $byKey($v, 'note') === null);
// A form that still holds an item value of the disabled app sends it back: the draft saves and the
// stored value is carried.
$stale = $t->checkModule('read the draft while the module is disabled', $a, $app, 'GET', $base . '/invoices/' . $billId, null, 200);
$t->checkModule('a draft edit sending a value of the disabled module saves', $a, $app, 'PUT', $base . '/invoices/' . $billId,
    $edit(array_map(static fn(array $l): array => $line((string)$l['description'],
        ['id' => (int)$l['id'], 'customFields' => [(string)$lineField => $sectorB]]), $stale['lines']), $stale['invoice']), 200);
$saved = $t->checkModule('read the saved draft', $a, $app, 'GET', $base . '/invoices/' . $billId, null, 200);
$q = Server::get(IDBConnection::class)->getQueryBuilder();
$q->select('value_json')->from('lf_custom_values')
    ->where($q->expr()->eq('entity_kind', $q->createNamedParameter('bill_line')))
    ->andWhere($q->expr()->eq('field_id', $q->createNamedParameter($lineField, IQueryBuilder::PARAM_INT)))
    ->andWhere($q->expr()->in('entity_id', $q->createNamedParameter(array_map(static fn(array $l): int => (int)$l['id'],
        $saved['lines']), IQueryBuilder::PARAM_INT_ARRAY)));
$kept = $q->executeQuery()->fetchFirstColumn();
$t->record('the stored item value is carried, not the one sent', $kept === [json_encode($sectorA)], json_encode($kept));
$t->checkModule('its values stay stored but out of the record', $a, $app, 'GET', $base . '/invoices/' . $billId, null, 200,
    static fn(array $v): bool => !isset($v['invoice']['custom_fields'][(string)$billField]));
$t->finish();
