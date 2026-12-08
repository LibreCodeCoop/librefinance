<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

foreach (['SourceSystem', 'DiscoverySource', 'DiscoveryPage', 'DiscoveryInventory'] as $class) {
    require_once dirname(__DIR__, 2) . '/lib/Import/Source/' . $class . '.php';
}
// The legacy Akaunting adapter implements the public import source contract.
require_once dirname(__DIR__, 2) . '/lib/PublicAPI/ImportSourceInterface.php';
require_once dirname(__DIR__, 2) . '/lib/Import/Source/AkauntingRestExportSource.php';
require_once dirname(__DIR__, 2) . '/lib/PublicAPI/ImportSourceRegistry.php';
use OCA\LibreFinance\PublicAPI\ImportSourceInterface;
use OCA\LibreFinance\PublicAPI\ImportSourceRegistry;
use OCA\LibreFinance\Import\Source\AkauntingRestExportSource;
use OCA\LibreFinance\Import\Source\DiscoveryInventory;
use OCA\LibreFinance\Import\Source\DiscoveryPage;
use OCA\LibreFinance\Import\Source\DiscoverySource;

final class FixtureDiscoverySource implements DiscoverySource {
    public int $requests = 0;
    public array $metadata;
    public array $collections = [];
    public array $overrides = [];
    public function __construct() {
        $resources = ['companies', 'currencies', 'taxes', 'accounts', 'bank_accounts', 'categories', 'items', 'contacts',
            'invoices', 'invoice_lines', 'bills', 'bill_lines', 'settlements', 'transactions',
            'transfers', 'reconciliations', 'payments', 'journal_entries', 'journal_lines',
            'employees', 'departments', 'funding_sources', 'budget_lines', 'budget_revisions',
        'dimensions', 'commitments', 'funding_allocations', 'reports',
            'dashboard_settings', 'custom_fields', 'attachments', 'fiscal_artifacts', 'extension.example'];
        $this->metadata = ['sourceSystem' => 'synthetic', 'sourceVersion' => '1.2.3',
            'cutoff' => '2026-11-24T00:00:00Z', 'snapshotId' => 'private-snapshot-token',
            'resources' => array_fill_keys($resources, 'supported'),
            'features' => ['extension.example' => true, 'optional.feature' => false]];
        $this->collections['workspaces'] = [['id' => 'A'], ['id' => 'B'], ['id' => 'C']];
        $this->collections['A/invoices'] = [['id' => 'i1'], ['id' => 'i2'], ['id' => 'i3']];
        $this->collections['A/invoice_lines'] = [
            ['id' => 'l1', 'references' => [['resource' => 'invoices', 'id' => 'i1']]],
            ['id' => 'l2', 'references' => [['resource' => 'invoices', 'id' => 'i2']]],
            ['id' => 'l3', 'references' => [['resource' => 'invoices', 'id' => 'i3']]],
        ];
        $this->collections['B/invoices'] = [['id' => 'i1']];
        $this->collections['B/fiscal_artifacts'] = [
            ['id' => 'f1', 'artifactSha256' => hash('sha256', 'synthetic artifact')],
        ];
        $this->collections['C/extension.example'] = [['id' => 'x1']];
    }
    public function describe(): array {
        return $this->metadata;
    }
    public function workspaces(string $snapshotId, ?string $cursor, int $limit): DiscoveryPage {
        return $this->page('workspaces', $snapshotId, $cursor, $limit);
    }
    public function records(string $snapshotId, string $workspaceId, string $resource,
        ?string $cursor, int $limit): DiscoveryPage {
        return $this->page($workspaceId . '/' . $resource, $snapshotId, $cursor, $limit);
    }
    private function page(string $key, string $snapshotId, ?string $cursor, int $limit): DiscoveryPage {
        ++$this->requests;
        if ($snapshotId !== $this->metadata['snapshotId'] || $limit < 1 || $limit > 250) {
            throw new RuntimeException('Unexpected fixture contract');
        }
        if (isset($this->overrides[$key])) {
            return ($this->overrides[$key])($snapshotId, $cursor, $limit);
        }
        $records = $this->collections[$key] ?? [];
        $offset = $cursor === null ? 0 : (int)$cursor;
        $page = array_slice($records, $offset, $limit);
        $next = $offset + count($page);
        return new DiscoveryPage('ok', $snapshotId, $page, $next < count($records) ? (string)$next : null,
            count($records));
    }
}

$checks = 0;
function check(string $description, bool $ok): void {
    global $checks;
    if (!$ok) {
        throw new RuntimeException('FAILED: ' . $description);
    }
    ++$checks;
    echo 'PASS: ', $description, PHP_EOL;
}
function inventory(FixtureDiscoverySource $source, int $size = 2): array {
    return (new DiscoveryInventory($size))->collect($source);
}
function result(array $manifest, string $workspace, string $resource): array {
    return array_column($manifest['inventory'], 'resources', 'workspaceId')[$workspace][$resource];
}
$source = new FixtureDiscoverySource();
$manifest = inventory($source);
check('three accessible companies, independently paginated', $manifest['complete']
    && $manifest['workspaces']['count'] === 3 && $source->requests > 3 * count($source->metadata['resources']));
check('consistent source metadata and cutoff', $manifest['sourceVersion'] === '1.2.3'
    && $manifest['cutoff'] === '2026-11-24T00:00:00Z' && !$manifest['sourceAttested']
    && $manifest['scope'] === 'accessible_workspaces_only');
check('workspace totals do not combine', result($manifest, 'A', 'invoices')['count'] === 3
    && result($manifest, 'B', 'invoices')['count'] === 1);
check('child references verified within their workspace', result($manifest, 'A', 'invoice_lines')['referenceCount'] === 3
    && result($manifest, 'A', 'invoice_lines')['unresolvedReferences'] === 0);
check('successful empty collection is explicit', result($manifest, 'C', 'invoices')['status'] === 'empty'
    && result($manifest, 'C', 'invoices')['count'] === 0);
check('extension explicitly retained for mapping', result($manifest, 'C', 'extension.example')['mappingRequired']
    && result($manifest, 'C', 'extension.example')['count'] === 1 && $manifest['features']['extension.example']);
check('deterministic digest across page boundaries', inventory(new FixtureDiscoverySource(), 1) === $manifest
    && inventory(new FixtureDiscoverySource(), 250) === $manifest);
check('snapshot token and raw child identifiers not disclosed',
    !str_contains(json_encode($manifest, JSON_THROW_ON_ERROR), 'private-snapshot-token')
    && !str_contains(json_encode($manifest, JSON_THROW_ON_ERROR), '"l1"'));
$changed = new FixtureDiscoverySource();
$changed->collections['B/fiscal_artifacts'][0]['artifactSha256'] = hash('sha256', 'different synthetic artifact');
check('artifact digest coverage is counted without reading artifacts',
    result($manifest, 'B', 'fiscal_artifacts')['artifactDigestCount'] === 1);
check('artifact digest changes integrity evidence',
    result(inventory($changed), 'B', 'fiscal_artifacts')['sha256'] !== result($manifest, 'B', 'fiscal_artifacts')['sha256']);
$changed = new FixtureDiscoverySource();
$changed->collections['A/invoice_lines'][0]['references'][0]['id'] = 'missing';
$m = inventory($changed);
check('missing target in complete collection is unresolved', !$m['complete']
    && result($m, 'A', 'invoice_lines')['unresolvedReferences'] === 1);

$partial = new FixtureDiscoverySource();
unset($partial->metadata['resources']['taxes']);
$partial->metadata['resources']['employees'] = 'unsupported';
$partial->overrides['A/invoices'] = static fn($snapshot) => new DiscoveryPage('access_denied', $snapshot);
$partial->overrides['B/items'] = static fn($snapshot) => new DiscoveryPage('timeout', $snapshot);
$partial->overrides['C/contacts'] = static fn($snapshot) => new DiscoveryPage('unsupported', $snapshot);
$partial->overrides['C/accounts'] = static fn($snapshot) => new DiscoveryPage('ok', $snapshot, [['id' => 'acct']], null, 5);
$m = inventory($partial);
foreach ([
    ['A', 'taxes', 'missing_capability'], ['A', 'employees', 'unsupported'],
    ['A', 'invoices', 'access_denied'], ['B', 'items', 'timeout'],
    ['C', 'contacts', 'unsupported'], ['C', 'accounts', 'truncated'],
] as [$workspace, $resource, $status]) {
    $r = result($m, $workspace, $resource);
    check($status . ' is not successful empty', $r['status'] === $status
        && $r['count'] === null && $r['sha256'] === null && !$m['complete']);
}
check('partial reference target remains unverified, not missing',
    result($m, 'A', 'invoice_lines')['unverifiedReferences'] === 3
    && result($m, 'A', 'invoice_lines')['unresolvedReferences'] === 0);
$excluded = new FixtureDiscoverySource();
$excluded->metadata['resources']['employees'] = 'excluded';
foreach (['A','B','C'] as $workspace) {
    $excluded->overrides[$workspace . '/employees'] = static fn() =>
        throw new RuntimeException('Excluded collection must not be enumerated');
}
$excludedManifest = inventory($excluded);
check('scope exclusion is neither an empty nor a retrieved collection',
    !$excludedManifest['complete'] && result($excludedManifest, 'A', 'employees')['status'] === 'excluded'
    && result($excludedManifest, 'A', 'employees')['count'] === null
    && result($excludedManifest, 'A', 'employees')['sha256'] === null
    && $excluded->requests === $source->requests - 3);
$loop = new FixtureDiscoverySource();
$loop->overrides['A/accounts'] = static fn($snapshot, $cursor) =>
    new DiscoveryPage('ok', $snapshot, [['id' => $cursor === null ? 'one' : 'two']], 'same');
check('repeated cursor is detected', result(inventory($loop), 'A', 'accounts')['status'] === 'truncated');
$drift = new FixtureDiscoverySource();
$drift->overrides['A/accounts'] = static fn() => new DiscoveryPage('ok', 'changed-snapshot', []);
check('snapshot change cannot complete', result(inventory($drift), 'A', 'accounts')['status'] === 'snapshot_changed');
$bad = new FixtureDiscoverySource();
$bad->overrides['A/accounts'] = static fn($snapshot) => new DiscoveryPage('ok', $snapshot,
    [['id' => 'one'], ['id' => 'one']], null, 2);
check('duplicate source ID is invalid', result(inventory($bad), 'A', 'accounts')['status'] === 'invalid_response');

// Source-specific public export profile (#193, partial): synthetic two-company fixture.
$profile = require __DIR__ . '/fixtures/akaunting-profile-v1.php';
$minor = static function (string $amount): int {
    if (preg_match('/^(\d+)\.(\d{2})$/D', $amount, $m) !== 1) {
        throw new RuntimeException('Invalid synthetic money');
    }
    return (int)$m[1] * 100 + (int)$m[2];
};
$profileSource = static function () use ($profile): FixtureDiscoverySource {
    $s = new FixtureDiscoverySource();
    $s->metadata['sourceSystem'] = $profile['profile']['sourceSystem'];
    $s->metadata['sourceVersion'] = $profile['profile']['sourceVersion'];
    $s->metadata['resources'] = ['contacts' => 'supported', 'items' => 'supported',
        'transactions' => 'supported', 'invoices' => 'supported', 'reports' => 'missing_capability'];
    $s->metadata['features'] = [];
    $s->collections = ['workspaces' => []];
    foreach ($profile['companies'] as $company => $resources) {
        $s->collections['workspaces'][] = ['id' => $company];
        foreach ($resources as $resource => $rows) {
            $s->collections[$company . '/' . $resource] = array_map(static function (array $row) use ($resource): array {
                $out = ['id' => $row['id']];
                if ($resource === 'invoices') {
                    $out['references'] = [['resource' => 'contacts', 'id' => $row['contact']]];
                }
                return $out;
            }, $rows);
        }
    }
    return $s;
};
$pm = inventory($profileSource());
check('profile keeps version, format, native ID and field mapping unresolved',
    $profile['profile']['sourceVersion'] === 'unresolved' && $profile['profile']['exportFormat'] === 'unresolved'
    && $profile['profile']['nativeStableId'] === 'unresolved' && $profile['profile']['rawFieldMapping'] === 'unresolved'
    && $profile['remainingVerification'] !== []);
check('no profile resource claims verified layout or mapping',
    array_filter($profile['matrix'], static fn(array $r): bool => $r['layoutVerified'] || $r['mapping'] !== 'unresolved') === []
    && array_filter($profile['matrix'], static fn(array $r): bool => $r['nonActions'] === []) === []);
check('profile inventory has two isolated companies and is complete only for supplied resources',
    $pm['workspaces']['count'] === 2 && $pm['sourceVersion'] === 'unresolved' && !$pm['complete']
    && result($pm, 'company-a', 'reports')['status'] === 'missing_capability'
    && result($pm, 'company-b', 'reports')['status'] === 'missing_capability');
foreach ($profile['controls'] as $company => $control) {
    $rows = $profile['companies'][$company];
    $income = $expense = $sale = $invoice = 0;
    foreach ($rows['transactions'] as $t) {
        $t['type'] === 'income' ? $income += $minor($t['amount']) : $expense += $minor($t['amount']);
    }
    foreach ($rows['items'] as $i) {
        $sale += $minor($i['salePrice']);
    }
    foreach ($rows['invoices'] as $i) {
        $invoice += $minor($i['total']);
    }
    $counts = [];
    foreach (array_keys($control['counts']) as $resource) {
        $counts[$resource] = result($pm, $company, $resource)['count'];
    }
    check($company . ' counts and exact control totals match independent values',
        $counts === $control['counts'] && $income === $control['incomeMinor']
        && $expense === $control['expenseMinor'] && $sale === $control['itemSaleMinor']
        && $invoice === $control['invoiceTotalMinor']
        && result($pm, $company, 'invoices')['unresolvedReferences'] === 0);
}
check('company totals are not combined',
    $profile['controls']['company-a']['incomeMinor'] + $profile['controls']['company-b']['incomeMinor'] === 42560
    && result($pm, 'company-a', 'transactions')['count'] === 3
    && result($pm, 'company-b', 'transactions')['count'] === 3);
$cross = $profileSource();
$cross->collections['company-a/invoices'][0]['references'][0]['id'] = 'b-ct-1';
check('cross-company reference is unresolved',
    result(inventory($cross), 'company-a', 'invoices')['unresolvedReferences'] === 1 && !inventory($cross)['complete']);
$unknown = $profileSource();
$unknown->collections['company-a/transactions'][2]['x_unmapped_flag'] = 'kept-a';
check('unknown field is rejected by the neutral inventory, never silently accepted',
    result(inventory($unknown), 'company-a', 'transactions')['status'] === 'invalid_response');
check('unknown source fields remain preserved in the synthetic fixture content',
    $profile['companies']['company-a']['transactions'][2]['x_unmapped_flag'] === 'kept-a'
    && $profile['companies']['company-a']['invoices'][1]['x_unmapped_note'] === ['nested' => 'kept-b']);
check('inventory output excludes money, names and unknown field values',
    !str_contains(json_encode($pm, JSON_THROW_ON_ERROR), '100.10')
    && !str_contains(json_encode($pm, JSON_THROW_ON_ERROR), 'Synthetic Customer')
    && !str_contains(json_encode($pm, JSON_THROW_ON_ERROR), 'kept-a'));
// Observed 3.3.2 REST JSON profile (#193): two instances with overlapping native IDs.
$obs = $profile['observed'];
check('observed profile declares release, format, hash and public references only',
    $obs['profile']['sourceVersion'] === '3.3.2'
    && $obs['profile']['profile'] === 'akaunting-3.3.2-public-rest-json'
    && str_contains($obs['profile']['exportFormat'], 'not manual spreadsheet export')
    && preg_match('/^[a-f0-9]{64}$/D', $obs['profile']['observationSha256']) === 1
    && preg_match('/^[a-f0-9]{64}$/D', $obs['profile']['archiveSha256']) === 1
    && array_filter($obs['profile']['references'], static fn(string $u): bool =>
        !str_starts_with($u, 'https://akaunting.com/hc/docs/')) === []
    && count($obs['profile']['limitations']) === 5);
check('observed matrix separates rows, empty collections and unverified resources',
    array_keys(array_filter($obs['matrix'], static fn(array $r): bool => $r['status'] === 'observed-empty'))
        === ['invoices', 'taxes', 'transfers', 'reconciliations']
    && array_keys(array_filter($obs['matrix'], static fn(array $r): bool => $r['status'] === 'unverified'))
        === ['reports', 'attachments', 'fiscal_artifacts', 'extension.example']
    && array_filter($obs['matrix'], static fn(array $r): bool =>
        $r['status'] === 'observed-rows' && ($r['endpoint'] === null || ($r['fields'] ?? []) === []
            && !isset($r['note']))) === []
    && array_filter($obs['matrix'], static fn(array $r): bool =>
        $r['status'] !== 'observed-rows' && $r['fields'] !== []) === []);
check('observed operations list native actions and explicit non-actions',
    array_filter($obs['operations'], static fn(array $o): bool => $o['non'] === []) === []
    && $obs['operations']['invoices']['native'] === []
    && in_array('allocate a payment (explicit user action)', $obs['operations']['transactions']['native'], true));
$observedSource = static function () use ($obs): FixtureDiscoverySource {
    $s = new FixtureDiscoverySource();
    $s->metadata['sourceSystem'] = $obs['profile']['sourceSystem'];
    $s->metadata['sourceVersion'] = $obs['profile']['sourceVersion'];
    $s->metadata['resources'] = array_fill_keys(['accounts', 'categories', 'items', 'contacts', 'transactions',
        'bills', 'bill_lines', 'invoices', 'taxes', 'transfers', 'reconciliations'], 'supported')
        + ['reports' => 'missing_capability'];
    $s->metadata['features'] = [];
    $s->collections = ['workspaces' => []];
    foreach ($obs['instances'] as $workspace => $data) {
        $s->collections['workspaces'][] = ['id' => $workspace];
        $id = static fn(string $resource, string $native): string => $workspace . ':' . $resource . ':' . $native;
        $ref = static fn(string $resource, ?string $native): array =>
            $native === null ? [] : [['resource' => $resource, 'id' => $id($resource, $native)]];
        $rows = ['accounts' => [], 'categories' => [], 'items' => [], 'contacts' => [], 'transactions' => [],
            'bills' => [], 'bill_lines' => [], 'invoices' => [], 'taxes' => [], 'transfers' => [],
            'reconciliations' => []];
        foreach (['accounts', 'categories', 'contacts'] as $r) {
            foreach ($data[$r] as $row) {
                $rows[$r][] = ['id' => $id($r, $row['id'])];
            }
        }
        foreach ($data['items'] as $row) {
            $rows['items'][] = ['id' => $id('items', $row['id']), 'references' => $ref('categories', $row['category'])];
        }
        foreach ($data['transactions'] as $row) {
            $rows['transactions'][] = ['id' => $id('transactions', $row['id']), 'references' => array_merge(
                $ref('accounts', $row['account']), $ref('categories', $row['category']),
                $ref('contacts', $row['contact']), $ref('bills', $row['document']))];
        }
        foreach ($data['bills'] as $bill) {
            $rows['bills'][] = ['id' => $id('bills', $bill['id']),
                'references' => array_merge($ref('categories', $bill['category']), $ref('contacts', $bill['contact']))];
            foreach ($bill['lines'] as $line) {
                $rows['bill_lines'][] = ['id' => $id('bill_lines', $line['id']),
                    'references' => array_merge($ref('bills', $bill['id']), $ref('items', $line['item']))];
            }
        }
        foreach ($rows as $r => $list) {
            $s->collections[$workspace . '/' . $r] = $list;
        }
    }
    return $s;
};
$om = inventory($observedSource());
check('observed inventory has two namespaced companies despite overlapping native IDs',
    $om['sourceVersion'] === '3.3.2' && $om['workspaces']['count'] === 2
    && array_column($om['inventory'], 'workspaceId') === ['synthetic-alpha:1', 'synthetic-beta:1']
    && array_keys($obs['instances']) === ['synthetic-alpha:1', 'synthetic-beta:1']
    && $obs['instances']['synthetic-alpha:1']['transactions'][0]['id']
        === $obs['instances']['synthetic-beta:1']['transactions'][0]['id']);
check('observed inventory is not complete: reports and unobserved resources remain missing',
    !$om['complete'] && result($om, 'synthetic-alpha:1', 'reports')['status'] === 'missing_capability'
    && result($om, 'synthetic-beta:1', 'fiscal_artifacts')['status'] === 'missing_capability');
foreach ($obs['instances'] as $workspace => $data) {
    $income = $expense = $linked = $standalone = $billTotal = $sale = 0;
    foreach ($data['transactions'] as $t) {
        if ($t['type'] === 'income') {
            $income += $minor($t['amount']);
        } else {
            $expense += $minor($t['amount']);
            $t['document'] === null ? $standalone += $minor($t['amount']) : $linked += $minor($t['amount']);
        }
    }
    foreach ($data['bills'] as $b) {
        $billTotal += $minor($b['amount']);
        $lines = 0;
        foreach ($b['lines'] as $l) {
            $lines += $minor($l['total']);
        }
        $linesOk = $lines === $minor($b['amount']);
        if (!$linesOk) {
            throw new RuntimeException('Bill lines do not sum to bill total');
        }
    }
    foreach ($data['items'] as $i) {
        $sale += $minor($i['salePrice']);
    }
    $c = $data['controls'];
    $counts = [];
    foreach ($c !== [] ? array_keys($data['counts']) : [] as $resource) {
        $counts[$resource] = result($om, $workspace, $resource)['count'];
    }
    check($workspace . ' observed counts and independent control totals match',
        $counts === $data['counts'] && $income === $c['incomeMinor'] && $expense === $c['expenseMinor']
        && $standalone === $c['standaloneExpenseMinor'] && $linked === $c['linkedPaymentMinor']
        && $billTotal === $c['billMinor'] && $billTotal - $linked === $c['billOutstandingMinor']
        && $income - $expense === $c['netMinor'] && $sale === $c['itemSaleMinor']
        && $expense === $standalone + $linked
        && result($om, $workspace, 'transactions')['unresolvedReferences'] === 0
        && result($om, $workspace, 'bill_lines')['unresolvedReferences'] === 0
        && result($om, $workspace, 'bills')['unresolvedReferences'] === 0
        && result($om, $workspace, 'invoices')['status'] === 'empty');
}
check('observed controls equal the stated seed-input values per company, never combined',
    $obs['instances']['synthetic-alpha:1']['controls']['netMinor'] === 9500
    && $obs['instances']['synthetic-beta:1']['controls']['netMinor'] === 7231
    && $obs['instances']['synthetic-alpha:1']['controls']['billOutstandingMinor'] === 550
    && $obs['instances']['synthetic-beta:1']['controls']['billOutstandingMinor'] === 1050);
// Classification, per-resource operations and the manual-export distinction (#193).
$vocabulary = ['supported', 'preserve-only', 'unavailable', 'excluded', 'unresolved'];
$cls = $obs['classification'];
check('every matrix resource has exactly one classification from the allowed vocabulary',
    array_keys($cls) === array_keys($obs['matrix'])
    && array_filter($cls, static fn(array $c): bool => !in_array($c['classification'], $vocabulary, true)) === []);
check('observed-empty and unverified resources are never supported or complete',
    array_filter($obs['matrix'], static fn(array $r, string $k): bool => $r['status'] !== 'observed-rows'
        && (in_array($cls[$k]['classification'], ['complete', 'supported'], true)
            || !in_array($cls[$k]['classification'], ['unresolved', 'unavailable'], true)
            || $cls[$k]['identity'] !== 'unresolved' || $cls[$k]['requiredFields'] !== []
            || $cls[$k]['lifecycle'] !== [] || $cls[$k]['relations'] !== []), ARRAY_FILTER_USE_BOTH) === []
    && array_filter($cls, static fn(array $c): bool => $c['classification'] === 'complete'
        || $c['classification'] === 'supported') === []
    && str_contains($cls['invoices']['evidence'], 'HTTP 403')
    && str_contains($cls['invoices']['destination'], 'no layout or lifecycle is claimed')
    && $cls['companies']['classification'] === 'preserve-only'
    && $cls['currencies']['classification'] === 'preserve-only');
$emitted = [];
foreach ($observedSource()->collections as $key => $list) {
    if (!str_contains($key, '/')) {
        continue;
    }
    $resource = substr($key, strpos($key, '/') + 1);
    $emitted[$resource] ??= [];
    foreach ($list as $row) {
        foreach ($row['references'] ?? [] as $reference) {
            $emitted[$resource][$reference['resource']] = true;
        }
    }
}
$resourceFields = static fn(string $r): array => $r === 'payments' ? $obs['matrix']['transactions']['fields']
    : $obs['matrix'][$r]['fields'];
$rowsOk = true;
foreach ($obs['matrix'] as $resource => $m) {
    if ($m['status'] !== 'observed-rows') {
        continue;
    }
    $c = $cls[$resource];
    $related = $c['relations'];
    $expected = array_keys($emitted[$resource] ?? []);
    sort($related);
    sort($expected);
    $rowsOk = $rowsOk && in_array($c['classification'], ['unresolved', 'preserve-only'], true)
        && $c['requiredFields'] !== [] && array_diff($c['requiredFields'], $resourceFields($resource)) === []
        && $c['lifecycle'] !== [] && is_array($c['artifacts'])
        && str_contains($c['identity'], '<instanceLabel>:<nativeCompanyId>:')
        && str_contains($c['evidence'], 'https://akaunting.com/hc/docs/')
        && $c['destination'] !== ''
        && ($resource === 'payments' ? in_array('bills', $related, true) : $related === $expected);
}
check('observed-rows resources carry required fields, lifecycle, relations matching the emitted references, and public evidence',
    $rowsOk && $cls['bills']['lifecycle'] === ['status=partial']
    && $cls['transactions']['lifecycle'] === ['type=income', 'type=expense']
    && $cls['payments']['relations'] === ['bills']
    && in_array('document_id', $obs['matrix']['transactions']['fields'], true));
check('operations cover every matrix resource with non-empty non-actions',
    array_diff(array_keys($obs['matrix']), array_keys($obs['operations'])) === []
    && array_filter($obs['operations'], static fn(array $o): bool => $o['non'] === []) === []
    && array_filter(['taxes', 'transfers', 'reconciliations', 'reports', 'attachments', 'fiscal_artifacts',
        'extension.example'], static fn(string $r): bool => $obs['operations'][$r]['native'] !== []) === []);
check('manual spreadsheet export stays a separate unobserved record',
    $obs['manualExport']['observed'] === false && $obs['manualExport']['layoutVerified'] === false
    && $obs['manualExport']['classification'] === 'unresolved'
    && !isset($obs['matrix']['manualExport']) && !isset($cls['manualExport'])
    && str_contains($obs['manualExport']['evidence'], 'https://akaunting.com/hc/docs/'));
check('instances keep separate control totals and zero counts for observed-empty resources',
    array_keys(array_filter($obs['instances'], static fn(array $d): bool => $d['controls'] === [])) === []
    && $obs['instances']['synthetic-alpha:1']['controls'] !== $obs['instances']['synthetic-beta:1']['controls']
    && array_filter($obs['matrix'], static fn(array $r, string $k): bool => $r['status'] === 'observed-empty'
        && array_filter($obs['instances'], static fn(array $d): bool => $d['counts'][$k] !== 0) !== [],
        ARRAY_FILTER_USE_BOTH) === []);
// Bill-line identity is <instance>:<company>:bill_lines:<native line id>; the bill link stays a reference.
$lineIdentity = $observedSource();
foreach ($obs['instances'] as $workspace => $data) {
    $line = $data['bills'][0]['lines'][0];
    $rows = $lineIdentity->collections[$workspace . '/bill_lines'];
    check($workspace . ' bill line uses the documented native identity and keeps the bill reference',
        count($rows) === 1 && $rows[0]['id'] === $workspace . ':bill_lines:' . $line['id']
        && $rows[0]['references'][0] === ['resource' => 'bills', 'id' => $workspace . ':bills:' . $data['bills'][0]['id']]);
}
$crossInstance = $observedSource();
$crossInstance->collections['synthetic-alpha:1/transactions'][2]['references'][2] =
    ['resource' => 'contacts', 'id' => 'synthetic-beta:1:contacts:2'];
check('same native ID in another instance is an unresolved cross-company reference',
    result(inventory($crossInstance), 'synthetic-alpha:1', 'transactions')['unresolvedReferences'] === 1);
$bare = $observedSource();
$bare->collections['synthetic-alpha:1/transactions'][2]['references'][2] =
    ['resource' => 'contacts', 'id' => '2'];
check('un-namespaced native ID does not resolve',
    result(inventory($bare), 'synthetic-alpha:1', 'transactions')['unresolvedReferences'] === 1);
$observedUnknown = $observedSource();
$observedUnknown->collections['synthetic-beta:1/bills'][0]['x_unknown'] = 'kept';
check('unknown observed field is rejected by the neutral inventory',
    result(inventory($observedUnknown), 'synthetic-beta:1', 'bills')['status'] === 'invalid_response');
check('observed inventory output excludes money, numbers, names and native references',
    !str_contains(json_encode($om, JSON_THROW_ON_ERROR), '123.45')
    && !str_contains(json_encode($om, JSON_THROW_ON_ERROR), 'SYN-ALPHA')
    && !str_contains(json_encode($om, JSON_THROW_ON_ERROR), 'Synthetic Beta')
    && !str_contains(json_encode($om, JSON_THROW_ON_ERROR), 'synthetic-alpha:1:transactions'));
// Adapter over the exported REST layout (field names such as category_id), distinct from the
// normalized fixture values above; its inventory must equal the independently built one.
$restBundle = static function (int $pageSize) use ($obs): array {
    $paginate = static function (array $rows) use ($pageSize): array {
        $chunks = $rows === [] ? [[]] : array_chunk($rows, $pageSize);
        $pages = [];
        foreach ($chunks as $i => $chunk) {
            $pages[] = ['cursor' => $i === 0 ? null : 'p' . $i, 'next' => $i + 1 < count($chunks) ? 'p' . ($i + 1) : null,
                'total' => count($rows), 'data' => $chunk];
        }
        return ['pages' => $pages];
    };
    $nullable = static fn(?string $v): ?int => $v === null ? null : (int)$v;
    $instances = [];
    foreach ($obs['instances'] as $workspace => $data) {
        $company = (int)explode(':', $workspace)[1];
        $base = static fn(string $id): array => ['id' => (int)$id, 'company_id' => $company];
        $collections = ['invoices' => [], 'taxes' => [], 'transfers' => [], 'reconciliations' => []];
        foreach ($data['accounts'] as $r) {
            $collections['accounts'][] = $base($r['id']);
        }
        foreach ($data['categories'] as $r) {
            $collections['categories'][] = $base($r['id']) + ['parent_id' => null];
        }
        foreach ($data['items'] as $r) {
            $collections['items'][] = $base($r['id']) + ['category_id' => $nullable($r['category'])];
        }
        foreach ($data['contacts'] as $r) {
            $collections['contacts'][] = $base($r['id']) + ['type' => $r['type']];
        }
        foreach ($data['transactions'] as $r) {
            $collections['transactions'][] = $base($r['id']) + ['type' => $r['type'],
                'account_id' => $nullable($r['account']), 'category_id' => $nullable($r['category']),
                'contact_id' => $nullable($r['contact']), 'document_id' => $nullable($r['document']),
                'parent_id' => null, 'split_id' => null];
        }
        foreach ($data['bills'] as $b) {
            $collections['bills'][] = $base($b['id']) + ['type' => 'bill', 'category_id' => $nullable($b['category']),
                'contact_id' => $nullable($b['contact']), 'items' => ['data' => array_map(static fn(array $l): array =>
                    $base($l['id']) + ['document_id' => (int)$b['id'], 'item_id' => $nullable($l['item'])], $b['lines'])]];
        }
        $instances[$workspace] = ['collections' => array_map($paginate, $collections)];
    }
    return ['profile' => 'akaunting-3.3.2-public-rest-json', 'sourceVersion' => '3.3.2',
        'cutoff' => '2026-12-02T23:23:01Z', 'snapshotId' => 'synthetic-rest-snapshot',
        'unavailable' => ['extension.example'], 'instances' => $instances];
};
$inventory2 = static fn(DiscoverySource $s): array => (new DiscoveryInventory(2))->collect($s);
$restBundleValue = $restBundle(2);
$adapterManifest = (new DiscoveryInventory(1))->collect(new AkauntingRestExportSource($restBundleValue));
$supportedResources = array_flip(['accounts', 'categories', 'items', 'contacts', 'transactions', 'bills',
    'bill_lines', 'invoices', 'taxes', 'transfers', 'reconciliations']);
$restSubset = static fn(array $m): array => array_map(static fn(array $w): array => ['workspaceId' => $w['workspaceId'],
    'resources' => array_intersect_key($w['resources'], $supportedResources)], $m['inventory']);
check('REST adapter inventory equals the independently built inventory (page size independent)',
    $restSubset($adapterManifest) === $restSubset($om) && $adapterManifest['workspaces'] === $om['workspaces']
    && $restSubset((new DiscoveryInventory(250))->collect(new AkauntingRestExportSource($restBundle(1))))
        === $restSubset($om));
check('REST adapter keeps optional resources unavailable or mapping-required, never complete',
    !$adapterManifest['complete']
    && result($adapterManifest, 'synthetic-alpha:1', 'reports')['status'] === 'missing_capability'
    && result($adapterManifest, 'synthetic-alpha:1', 'payments')['status'] === 'excluded'
    && result($adapterManifest, 'synthetic-beta:1', 'extension.example')['mappingRequired']
    && result($adapterManifest, 'synthetic-beta:1', 'invoices')['status'] === 'empty');
$restMissing = $restBundleValue;
unset($restMissing['instances']['synthetic-alpha:1']['collections']['contacts']);
$restPage = $restBundleValue;
$restPage['instances']['synthetic-alpha:1']['collections']['transactions']['pages'][1]['cursor'] = 'p9';
$restDuplicate = $restBundleValue;
$restDuplicate['instances']['synthetic-alpha:1']['collections']['accounts']['pages'][0]['data'][] = ['id' => 1];
$restForeign = $restBundleValue;
$restForeign['instances']['synthetic-alpha:1']['collections']['transactions']['pages'][0]['data'][0]['contact_id'] = 2;
$restForeign['instances']['synthetic-alpha:1']['collections']['contacts'] = ['pages' => [['cursor' => null,
    'next' => null, 'total' => 1, 'data' => [['id' => 1, 'company_id' => 1, 'type' => 'customer']]]]];
$restUnsupported = $restBundleValue;
$restUnsupported['instances']['synthetic-beta:1']['collections']['invoices']['pages'][0]['data'][] = ['id' => 1];
foreach ([
    ['missing collection is unavailable, not empty', $restMissing, 'synthetic-alpha:1', 'contacts', 'unavailable'],
    ['missing continuation page is truncated', $restPage, 'synthetic-alpha:1', 'transactions', 'truncated'],
    ['duplicate native ID is invalid', $restDuplicate, 'synthetic-alpha:1', 'accounts', 'invalid_response'],
    ['unsupported invoice layout is not interpreted', $restUnsupported, 'synthetic-beta:1', 'invoices', 'unsupported'],
] as [$description, $bundleValue, $workspace, $resource, $status]) {
    $r = result($inventory2(new AkauntingRestExportSource($bundleValue)), $workspace, $resource);
    check('REST adapter: ' . $description, $r['status'] === $status && $r['count'] === null && $r['sha256'] === null);
}
$foreignManifest = $inventory2(new AkauntingRestExportSource($restForeign));
check('REST adapter: reference to an id that exists only in another instance is unresolved',
    result($foreignManifest, 'synthetic-alpha:1', 'transactions')['unresolvedReferences'] === 2
    && result($foreignManifest, 'synthetic-beta:1', 'transactions')['unresolvedReferences'] === 0
    && !$foreignManifest['complete']);
try {
    new AkauntingRestExportSource(['profile' => 'akaunting-unknown'] + $restBundleValue);
    check('REST adapter rejects an unknown profile', false);
} catch (InvalidArgumentException $e) {
    check('REST adapter rejects an unknown profile without guessing', true);
}
$restFromJson = AkauntingRestExportSource::fromJson(json_encode($restBundleValue, JSON_THROW_ON_ERROR));
check('REST adapter fromJson accepts the bounded bundle and reports the supported version',
    $restFromJson->describe()['sourceVersion'] === '3.3.2');
foreach (['empty' => '', 'truncated' => '{', 'null' => 'null', 'list' => '[]', 'string' => '"text"',
    'oversize' => str_repeat(' ', AkauntingRestExportSource::MAX_JSON_BYTES + 1)] as $name => $json) {
    try {
        AkauntingRestExportSource::fromJson($json);
        check('REST adapter fromJson rejects ' . $name . ' input', false);
    } catch (InvalidArgumentException $e) {
        check('REST adapter fromJson rejects ' . $name . ' input', true);
    }
}
$restObjectData = json_decode(json_encode($restBundleValue, JSON_THROW_ON_ERROR), false, 32, JSON_THROW_ON_ERROR);
$restObjectData->instances->{'synthetic-alpha:1'}->collections->accounts->pages[0]->data = new stdClass();
try {
    AkauntingRestExportSource::fromJson(json_encode($restObjectData, JSON_THROW_ON_ERROR));
    check('REST adapter rejects a JSON object in place of a page data list', false);
} catch (InvalidArgumentException $e) {
    check('REST adapter rejects a JSON object in place of a page data list', true);
}
$restFloatId = $restBundleValue;
$restFloatId['instances']['synthetic-alpha:1']['collections']['accounts']['pages'][0]['data'][0]['id'] = 1.0;
$restOversizePage = $restBundleValue;
$restOversizePage['instances']['synthetic-alpha:1']['collections']['accounts'] = ['pages' => [['cursor' => null,
    'next' => null, 'total' => 251, 'data' => array_map(
        static fn(int $i): array => ['id' => $i, 'company_id' => 1], range(1, 251))]]];
foreach ([
    ['a float id is invalid, not verified', $restFloatId],
    ['a page above the row bound is invalid, not verified', $restOversizePage],
] as [$description, $bundleValue]) {
    $r = result($inventory2(new AkauntingRestExportSource($bundleValue)), 'synthetic-alpha:1', 'accounts');
    check('REST adapter: ' . $description,
        $r['status'] === 'invalid_response' && $r['count'] === null && $r['sha256'] === null);
}
$restTooMany = $restBundleValue;
$restTooManyPages = [];
for ($p = 0; $p < 81; $p++) {
    $restTooManyPages[] = ['cursor' => $p === 0 ? null : 'p' . $p, 'next' => $p < 80 ? 'p' . ($p + 1) : null,
        'data' => array_map(static fn(int $i): array => ['id' => $p * 250 + $i, 'company_id' => 1], range(1, 250))];
}
$restTooMany['instances']['synthetic-alpha:1']['collections']['accounts'] = ['pages' => $restTooManyPages];
try {
    new AkauntingRestExportSource($restTooMany);
    check('REST adapter rejects an export above the total row bound', false);
} catch (InvalidArgumentException $e) {
    check('REST adapter rejects an export above the total row bound', true);
}
try {
    new AkauntingRestExportSource(['cutoff' => "2026-12-02T23:23:01Z\0"] + $restBundleValue);
    check('REST adapter rejects a cutoff containing a NUL byte', false);
} catch (InvalidArgumentException $e) {
    check('REST adapter rejects a cutoff containing a NUL byte', true);
}
$leak = new FixtureDiscoverySource();
$leak->overrides['A/accounts'] = static function () {
    throw new RuntimeException('private-credential-fixture');
};
$m = inventory($leak);
check('transport exception is sanitized', result($m, 'A', 'accounts')['status'] === 'unavailable'
    && !str_contains(json_encode($m, JSON_THROW_ON_ERROR), 'private-credential-fixture'));
$oversize = new FixtureDiscoverySource();
$oversize->overrides['A/accounts'] = static fn($snapshot) => new DiscoveryPage('ok', $snapshot,
    [['id' => 'one'], ['id' => 'two'], ['id' => 'three']]);
check('adapter cannot exceed requested page size',
    result(inventory($oversize), 'A', 'accounts')['status'] === 'invalid_response');
$payload = new FixtureDiscoverySource();
$payload->overrides['A/accounts'] = static fn($snapshot) => new DiscoveryPage('ok', $snapshot,
    [['id' => 'one', 'secret' => 'never transport raw record bodies']]);
check('record body fields are rejected', result(inventory($payload), 'A', 'accounts')['status'] === 'invalid_response');
$bounded = new FixtureDiscoverySource();
$m = (new DiscoveryInventory(1, 2, 2))->collect($bounded);
check('global request and record caps never imply complete inventory',
    $bounded->requests === 2 && !$m['complete'] && $m['workspaces']['status'] === 'truncated');
$large = new FixtureDiscoverySource();
foreach (['A', 'B', 'C'] as $workspace) {
    foreach ($large->metadata['resources'] as $resource => $capability) {
        $large->collections[$workspace . '/' . $resource] = array_map(
            static fn(int $i): array => ['id' => 'r' . $i], range(1, 101));
    }
}
$m = inventory($large, 100);
check('every declared resource across three workspaces crosses a page boundary',
    $m['complete'] && $large->requests === 1 + 6 * count($large->metadata['resources'])
    && result($m, 'C', 'extension.example')['count'] === 101);
$inconsistent = new FixtureDiscoverySource();
$inconsistent->overrides['A/accounts'] = static fn($snapshot, $cursor) => $cursor === null
    ? new DiscoveryPage('ok', $snapshot, [['id' => 'one']], 'next', 2)
    : new DiscoveryPage('ok', $snapshot, [['id' => 'two']], null, 3);
check('inconsistent source total cannot attest completeness',
    result(inventory($inconsistent), 'A', 'accounts')['status'] === 'invalid_response');
$inconsistent = new FixtureDiscoverySource();
$inconsistent->overrides['A/accounts'] = static fn($snapshot) =>
    new DiscoveryPage('ok', $snapshot, [], 'next');
check('empty page with a continuation is not an empty collection',
    result(inventory($inconsistent), 'A', 'accounts')['status'] === 'truncated');
$bad = new FixtureDiscoverySource();
$bad->metadata['cutoff'] = '2026-02-30T00:00:00Z';
try {
    inventory($bad);
    check('invalid cutoff rejected', false);
} catch (RuntimeException $e) {
    check('invalid cutoff rejected before enumeration',
        $e->getMessage() === 'Invalid source discovery metadata' && $bad->requests === 0);
}
$denied = new FixtureDiscoverySource();
$denied->overrides['workspaces'] = static fn($snapshot) => new DiscoveryPage('access_denied', $snapshot);
$m = inventory($denied);
check('denied workspace listing never enumerates children', $denied->requests === 1
    && !$m['complete'] && $m['workspaces']['status'] === 'access_denied' && $m['inventory'] === []);
$empty = new FixtureDiscoverySource();
$empty->collections['workspaces'] = [];
$m = inventory($empty);
check('empty accessible workspace scope is explicit, never source attestation', $m['complete']
    && $m['workspaces']['status'] === 'empty' && !$m['sourceAttested']);
// Import source registry: synthetic provider and refusal cases (pure classification).
$syntheticProvider = static fn(string $id, int $version = 1, string $app = 'librefinance_synthetic',
    array $capabilities = ['librefinance_import']): ImportSourceInterface =>
    new class($id, $version, $app, $capabilities) implements ImportSourceInterface {
        public function __construct(private string $id, private int $version, private string $app,
            private array $capabilities) {}
        public function sourceId(): string { return $this->id; }
        public function contractVersion(): int { return $this->version; }
        public function appId(): string { return $this->app; }
        public function formats(): array { return ['synthetic-v1']; }
        public function capabilities(): array { return $this->capabilities; }
        public function createSource(string $format, string $bundleJson): DiscoverySource {
            return new FixtureDiscoverySource();
        }
    };
$registryModules = [['id' => 'librefinance_import', 'enabled' => true]];
$statusOf = static function (array $sources, array $apps, array $modules) use ($registryModules): array {
    return array_map(static fn(array $r): string => $r['entry']['status'],
        ImportSourceRegistry::evaluate($sources, static fn(string $a): bool => in_array($a, $apps, true), $modules ?: $registryModules));
};
check('registry: a synthetic provider is available and carries a DiscoverySource factory',
    $statusOf([$syntheticProvider('synthetic')], ['librefinance_synthetic'], []) === ['available']
    && $syntheticProvider('synthetic')->createSource('synthetic-v1', '{}') instanceof DiscoverySource);
check('registry: duplicate IDs are all refused',
    $statusOf([$syntheticProvider('synthetic'), $syntheticProvider('synthetic')], ['librefinance_synthetic'], [])
        === ['duplicate', 'duplicate']);
check('registry: disabled app, incompatible version, unauthorized module and invalid ID are not selectable',
    $statusOf([$syntheticProvider('synthetic')], [], []) === ['disabled']
    && $statusOf([$syntheticProvider('synthetic', 2)], ['librefinance_synthetic'], []) === ['incompatible']
    && $statusOf([$syntheticProvider('synthetic', 1, 'librefinance_synthetic', ['librefinance_hidden'])],
        ['librefinance_synthetic'], []) === ['unauthorized']
    && $statusOf([$syntheticProvider('Bad_ID')], ['librefinance_synthetic'], []) === ['invalid']);
check('registry: the legacy Akaunting adapter is discovered as the historical akaunting identity',
    $statusOf([AkauntingRestExportSource::legacyProvider()], ['librefinance'], []) === ['available']
    && AkauntingRestExportSource::legacyProvider()->sourceId() === 'akaunting'
    && $statusOf([], [], []) === []);
echo 'ALL CHECKS PASSED: ', $checks, PHP_EOL;
