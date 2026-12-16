<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || !is_string(getenv('LF_TEST_USER_PASS')) || getenv('LF_TEST_USER_PASS') === '') {
    fwrite(STDERR, "BLOCKED: requires the disposable integration lab\n");
    exit(2);
}
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Import\Interchange\BundleValidator;
use OCA\LibreFinance\Import\Interchange\NeutralRecordLayout;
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
$space = (int)$t->check('create disposable staged-commercial workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic staged commercial application', 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$session = Server::get(IUserSession::class);
$previous = $session->getUser();
$session->setUser(Server::get(IUserManager::class)->get($a));
$stage = Server::get(StagedSnapshotService::class);
$bindings = Server::get(SourceInstanceBindingService::class);
$apply = Server::get(StagedImportService::class);
$db = Server::get(IDBConnection::class);
$source = 'synthetic-commercial-stage:1';
$cutoff = '2026-12-01T00:00:00Z';
$money = static fn(string $role, string $minor): array => ['role' => $role, 'minor' => $minor, 'currency' => 'BRL', 'scale' => 2];
$ref = static fn(string $resource, string $id, string $role, string $type = 'reference'): array =>
    ['workspaceId' => $source, 'resource' => $resource, 'id' => $id, 'role' => $role, 'type' => $type];
$record = static function (string $resource, string $id, array $fields, array $refs = [], array $money = [], string $state = 'active'): array {
    $layout = NeutralRecordLayout::forResource($resource);
    return ['id' => $id, 'version' => 'v1', 'kind' => $layout['kind'], 'state' => $state,
        'createdAt' => null, 'updatedAt' => null, 'money' => $money, 'references' => $refs, 'artifacts' => [],
        'fields' => ['layout' => $layout['id']] + $fields];
};
$records = [];
$records['contacts'] = [
    $record('contacts', 'supplier', ['name' => 'Synthetic supplier', 'contact_kind' => 'vendor']),
    $record('contacts', 'customer', ['name' => 'Synthetic customer', 'contact_kind' => 'customer']),
];
// A page of valid full-length multibyte profiles may exceed the native
// normalized batch byte budget, despite fitting the sealed reader page.
$wide = str_repeat("\u{754C}", 255);
for ($n = 0; $n < 50; ++$n) {
    $records['contacts'][] = $record('contacts', 'wide-' . str_pad((string)$n, 2, '0', STR_PAD_LEFT), [
        'name' => str_repeat("\u{754C}", 147) . str_pad((string)$n, 3, '0', STR_PAD_LEFT),
        'contact_kind' => 'vendor', 'billing_line1' => $wide, 'billing_line2' => $wide,
        'shipping_line1' => $wide, 'shipping_line2' => $wide,
    ]);
}
$records['accounts'] = [
    $record('accounts', 'bank', ['code' => 'STAGED-BANK', 'name' => 'Synthetic staged bank', 'account_kind' => 'bank',
        'enabled' => true, 'balance_as_of' => '2026-12-01'], [], [$money('opening_balance', '1000'), $money('current_balance', '3000')]),
];
$records['accounts'][] = $record('accounts', 'conflict-valid', ['code' => 'STAGED-CONFLICT',
    'name' => 'Valid collision claimant', 'account_kind' => 'bank', 'enabled' => true,
    'balance_as_of' => '2026-12-01'], [], [$money('opening_balance', '1000'), $money('current_balance', '3000')]);
$records['accounts'][] = array_replace($record('accounts', 'conflict-wrong-kind', ['code' => 'STAGED-CONFLICT',
    'name' => 'Malformed collision claimant', 'account_kind' => 'bank', 'enabled' => true,
    'balance_as_of' => '2026-12-01'], [], [$money('opening_balance', '1000'), $money('current_balance', '3000')]),
    ['kind' => 'commercial_document']);
$records['categories'] = [
    $record('categories', 'child', ['code' => 'STAGED-CHILD', 'name' => 'Synthetic child', 'category_kind' => 'expense'],
        [$ref('categories', 'parent', 'parent_category')]),
    $record('categories', 'parent', ['code' => 'STAGED-PARENT', 'name' => 'Synthetic parent', 'category_kind' => 'expense']),
    $record('categories', 'dupe-a', ['code' => 'STAGED-DUP', 'name' => 'Synthetic duplicate A', 'category_kind' => 'expense']),
    $record('categories', 'dupe-b', ['code' => 'STAGED-DUP', 'name' => 'Synthetic duplicate B', 'category_kind' => 'expense']),
    $record('categories', 'blocked-child', ['code' => 'STAGED-BLOCKED', 'name' => 'Synthetic blocked child', 'category_kind' => 'expense'],
        [$ref('categories', 'dupe-b', 'parent_category')]),
];
$records['items'] = [];
for ($n = 1; $n <= 7; ++$n) {
    $sku = in_array($n, [1, 7], true) ? 'STAGED-ITEM-DUP' : 'STAGED-ITEM-' . $n;
    $records['items'][] = $record('items', 'item-' . $n, ['sku' => $sku, 'name' => 'Synthetic item ' . $n,
        'item_kind' => 'service', 'enabled' => true], [], [$money('unit_price', '500')]);
}
$taxFields = ['label' => 'Synthetic tax', 'country' => 'BR', 'tax_kind' => 'vat', 'rate_bps' => 1000,
    'inclusive' => false, 'source_ref' => 'synthetic-test-evidence'];
$records['tax_rules'] = [
    $record('tax_rules', 'tax-valid', ['code' => 'STAGED-TAX', 'valid_from' => '2026-01-01', 'valid_through' => '2026-12-31'] + $taxFields),
    $record('tax_rules', 'tax-old', ['code' => 'STAGED-TAX', 'valid_from' => '2025-01-01', 'valid_through' => '2025-12-31'] + $taxFields),
    $record('tax_rules', 'tax-dupe-a', ['code' => 'STAGED-TAX-DUP', 'valid_from' => '2026-01-01'] + $taxFields),
    $record('tax_rules', 'tax-dupe-b', ['code' => 'STAGED-TAX-DUP', 'valid_from' => '2026-07-01'] + $taxFields),
];
$docFields = ['issue_on' => '2026-03-01', 'due_on' => '2026-03-31', 'status' => 'open', 'country' => 'BR'];
$docMoney = [$money('total', '990'), $money('subtotal', '900'), $money('tax', '90'), $money('paid', '0')];
// Original document evidence (#435): exact text (case, inner spacing, markup) kept verbatim and
// never rewritten into the native number; the order reference counts only when source-verified.
$markup = '<script>alert("x")</script> & <b>nota</b>';
$evidenceBill = ['source_number' => 'Orig-Nº 00042/a', 'notes' => $markup,
    'order_reference' => 'po-9001', 'order_reference_verified' => true];
$evidenceInvoice = ['source_number' => 'Orig-Inv 7/b', 'notes' => $markup . ' venda',
    'order_reference' => 'so-7001', 'order_reference_verified' => true];
$lineFields = ['description' => 'Synthetic two-unit service', 'quantity' => '2', 'tax_evidence' => 'rules'];
$lineMoney = [$money('unit_price', '500'), $money('discount', '100')];
$records['bills'] = [
    $record('bills', 'bill-deleted', ['number' => 'STAGED BILL',
        'observed' => ['document_number' => 'STAGED BILL', 'deleted_at' => '2026-04-01 08:30:00']] + $docFields,
        [$ref('contacts', 'supplier', 'supplier')], $docMoney, 'deleted'),
    $record('bills', 'bill-good', ['number' => 'STAGED BILL'] + $evidenceBill + $docFields,
        [$ref('contacts', 'supplier', 'supplier')], $docMoney),
    $record('bills', 'bill-paid', ['number' => 'STAGED BILL PAID', 'status' => 'paid', 'source_number' => 'Orig PAID/7',
        'order_reference' => 'po-unverified', 'order_reference_verified' => false] + $docFields,
        [$ref('contacts', 'supplier', 'supplier')], array_replace($docMoney, [3 => $money('paid', '990')])),
    $record('bills', 'bill-adjustment', ['number' => 'STAGED ADJUSTMENT'] + $docFields,
        [$ref('contacts', 'supplier', 'supplier')],
        [$money('total', '790'), $money('subtotal', '700'), $money('tax', '90'), $money('paid', '0')]),
    $record('bills', 'bill-bad-paid', ['number' => 'STAGED-BAD-PAID', 'status' => 'paid'] + $docFields,
        [$ref('contacts', 'supplier', 'supplier')], array_replace($docMoney, [3 => $money('paid', '989')])),
    $record('bills', 'bill-bad-child', ['number' => 'STAGED-BAD-CHILD'] + $docFields,
        [$ref('contacts', 'supplier', 'supplier')], $docMoney),
    $record('bills', 'bill-bad-reference', ['number' => 'STAGED-BAD-REFERENCE'] + $docFields,
        [$ref('contacts', 'supplier', 'supplier')], $docMoney),
    $record('bills', 'bill-dup-a', ['number' => 'STAGED BILL DUP'] + $docFields,
        [$ref('contacts', 'supplier', 'supplier')], $docMoney),
    $record('bills', 'bill-dup-b', ['number' => 'STAGED BILL DUP'] + $docFields,
        [$ref('contacts', 'supplier', 'supplier')], $docMoney),
];
$retainedMoney = [$money('total', '850'), $money('subtotal', '1000'), $money('tax', '0'),
    $money('paid', '0'), $money('withheld', '150')];
$recordedComponents = [
    ['source_id' => 'retained-1', 'tax_id' => 'historic-tax-a', 'label' => 'Synthetic A',
        'rate_bps' => 1000, 'amount_minor' => 99],
    ['source_id' => 'retained-2', 'tax_id' => 'historic-tax-b', 'label' => 'Synthetic B',
        'rate_bps' => 500, 'amount_minor' => 51],
];
$records['invoices'] = [
    $record('invoices', 'invoice-inactive-heavy', ['number' => 'STAGED INACTIVE HEAVY'] + $docFields,
        [$ref('contacts', 'customer', 'customer')], $docMoney),
    $record('invoices', 'invoice-oversized', ['number' => 'STAGED OVERSIZED'] + $docFields,
        [$ref('contacts', 'customer', 'customer')], [$money('total', '19800'), $money('subtotal', '20000'),
            $money('tax', '0'), $money('paid', '0'), $money('withheld', '200')]),
    $record('invoices', 'invoice-retained', ['number' => 'STAGED RETAINED'] + $docFields,
        [$ref('contacts', 'customer', 'customer')], $retainedMoney),
    $record('invoices', 'invoice-retained-bad', ['number' => 'STAGED RETAINED BAD'] + $docFields,
        [$ref('contacts', 'customer', 'customer')], array_replace($retainedMoney, [4 => $money('withheld', '149')])),
    $record('invoices', 'invoice-retained-duplicate', ['number' => 'STAGED RETAINED DUP'] + $docFields,
        [$ref('contacts', 'customer', 'customer')],
        [$money('total', '1700'), $money('subtotal', '2000'), $money('tax', '0'),
            $money('paid', '0'), $money('withheld', '300')]),
    $record('invoices', 'invoice-good', ['number' => 'STAGED INVOICE'] + $evidenceInvoice + $docFields,
        [$ref('contacts', 'customer', 'customer')], $docMoney),
];
$records['bill_lines'] = [];
foreach (['bill-good', 'bill-paid', 'bill-adjustment', 'bill-bad-paid', 'bill-bad-child', 'bill-bad-reference', 'bill-dup-a', 'bill-dup-b'] as $parent) {
    $records['bill_lines'][] = $record('bill_lines', $parent . '-line', $lineFields,
        [$ref('bills', $parent, 'bill', 'parent'), $ref('tax_rules', 'tax-valid', 'tax_rule')], $lineMoney);
}
$records['bill_lines'][] = $record('bill_lines', 'deleted-bill-line',
    ['observed' => ['deleted_at' => '2026-04-01 08:30:00']] + $lineFields,
    [$ref('bills', 'bill-deleted', 'bill', 'parent'), $ref('tax_rules', 'tax-valid', 'tax_rule')], $lineMoney, 'deleted');
$records['bill_lines'][] = $record('bill_lines', 'adjustment-line',
    ['description' => 'Synthetic untaxed adjustment', 'quantity' => '-1', 'tax_evidence' => 'none'],
    [$ref('bills', 'bill-adjustment', 'bill', 'parent')],
    [$money('unit_price', '200'), $money('discount', '0')]);
// A deleted historical child remains in source staging, but is not a live
// commercial line. An active unqualified child must never disappear.
$records['bill_lines'][] = $record('bill_lines', 'deleted-line', $lineFields,
    [$ref('bills', 'bill-good', 'bill', 'parent'), $ref('tax_rules', 'tax-valid', 'tax_rule')], $lineMoney, 'deleted');
$raw = $record('bill_lines', 'raw-child', $lineFields, [$ref('bills', 'bill-bad-child', 'document', 'parent')], $lineMoney);
unset($raw['fields']['layout']);
$records['bill_lines'][] = $raw;
// The transport accepts reference-type relationships. A raw live sibling
// must not be lost before the owning-relation qualification check. Two
// differently declared references to one parent still identify one child.
$rawReference = $record('bill_lines', 'raw-reference-child', $lineFields,
    [$ref('bills', 'bill-bad-reference', 'bill', 'reference'),
        $ref('bills', 'bill-bad-reference', 'document', 'reference')], $lineMoney);
unset($rawReference['fields']['layout']);
$records['bill_lines'][] = $rawReference;
$records['invoice_lines'] = [
    $record('invoice_lines', 'invoice-line', $lineFields,
        [$ref('invoices', 'invoice-good', 'invoice', 'parent'), $ref('tax_rules', 'tax-valid', 'tax_rule')], $lineMoney),
];
for ($i = 0; $i < 20; ++$i) {
    $parts = [];
    for ($j = 0; $j < 10; ++$j) {
        $parts[] = ['source_id' => str_pad($i . '-' . $j, 80, 'x'), 'tax_id' => str_repeat('t', 80),
            'label' => str_repeat('\\', 255), 'rate_bps' => 1, 'amount_minor' => 1];
    }
    $records['invoice_lines'][] = $record('invoice_lines', 'oversized-' . $i,
        ['description' => 'Large atomic document', 'quantity' => '1', 'tax_evidence' => 'recorded_withholding',
            'recorded_withholdings' => $parts], [$ref('invoices', 'invoice-oversized', 'invoice', 'parent')],
        [$money('unit_price', '1000'), $money('discount', '0')]);
}
$records['invoice_lines'][] = $record('invoice_lines', 'inactive-heavy-active', $lineFields,
    [$ref('invoices', 'invoice-inactive-heavy', 'invoice', 'parent'), $ref('tax_rules', 'tax-valid', 'tax_rule')], $lineMoney);
// One active line plus 250 inactive children must never authorize a truncated group.
for ($i = 0; $i < 250; ++$i) {
    $records['invoice_lines'][] = $record('invoice_lines', 'inactive-heavy-' . $i, $lineFields,
        [$ref('invoices', 'invoice-inactive-heavy', 'invoice', 'parent'), $ref('tax_rules', 'tax-valid', 'tax_rule')], $lineMoney, 'deleted');
}
foreach (['invoice-retained', 'invoice-retained-bad', 'invoice-retained-duplicate'] as $parent) {
    $fields = ['description' => 'Synthetic recorded withholding', 'quantity' => '1',
        'tax_evidence' => 'recorded_withholding', 'recorded_withholdings' => $recordedComponents];
    $records['invoice_lines'][] = $record('invoice_lines', $parent . '-line', $fields,
        [$ref('invoices', $parent, 'invoice', 'parent')], [$money('unit_price', '1000'), $money('discount', '0')]);
    if ($parent === 'invoice-retained-duplicate') {
        $records['invoice_lines'][] = $record('invoice_lines', $parent . '-duplicate', $fields,
            [$ref('invoices', $parent, 'invoice', 'parent')], [$money('unit_price', '1000'), $money('discount', '0')]);
    }
}
$validKey = json_decode(json_encode($records['accounts'][1], JSON_THROW_ON_ERROR));
$wrongKey = json_decode(json_encode($records['accounts'][2], JSON_THROW_ON_ERROR));
$keyClass = \OCA\LibreFinance\Import\Interchange\NativeMappingKey::class;
$t->record('old key projection stays reproducible while new index counts malformed declarations',
    $keyClass::project('accounts', $wrongKey, 1)['native_key'] === null
    && $keyClass::project('accounts', $wrongKey)['native_key'] !== null
    && $keyClass::project('accounts', $wrongKey) === $keyClass::project('accounts', $validKey), 'index version boundary');
$run = $stage->start($space, 'akaunting', 'synthetic-commercial-stage', $source, $cutoff, array_keys($records));
$id = $run['id'];
try {
    $sequence = 0;
    $counts = [];
    foreach ($records as $resource => $entries) {
        $counts[$resource] = count($entries);
        // Every row arrives on its own page, forcing cross-page relationships.
        foreach ($entries as $entry) {
            $chunkId = 'page-' . $sequence;
            $bytes = json_encode(['format' => BundleValidator::CHUNK_FORMAT, 'id' => $chunkId, 'workspaceId' => $source,
                'resource' => $resource, 'records' => [$entry]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
            $run = $stage->append($space, $id, $sequence++, ['id' => $chunkId, 'workspaceId' => $source,
                'resource' => $resource, 'count' => 1, 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)], $bytes);
        }
    }
    $run = $stage->finishCapture($space, $id, $sequence, $run['chainSha256'], $counts);
    while ($run['state'] === 'verifying') $run = $stage->verifyNext($space, $id);
    $t->record('complete capture verifies cross-page reference and native-key evidence',
        $run['state'] === 'sealed' && $run['rowCount'] === array_sum($counts) && $run['keyVersion'] === 3, 'sealed');
    $children = $stage->children($space, $id, 'bill_lines', 'bills', 'bill-bad-child', 0, 1);
    $more = $stage->children($space, $id, 'bill_lines', 'bills', 'bill-bad-child', $children['nextAfter'], 1);
    $t->record('indexed children include both canonical and unqualified parent roles on separate pages',
        $children['nextAfter'] !== null && $more['nextAfter'] === null
        && $children['records'][0]['record']->id === 'bill-bad-child-line'
        && $more['records'][0]['record']->id === 'raw-child', 'child index');
    $referenceChildren = $stage->children($space, $id, 'bill_lines', 'bills', 'bill-bad-reference', 0, 1);
    $referenceMore = $referenceChildren['nextAfter'] === null ? ['records' => [], 'nextAfter' => null]
        : $stage->children($space, $id, 'bill_lines', 'bills', 'bill-bad-reference', $referenceChildren['nextAfter'], 1);
    $t->record('child keyset paging includes a reference-type sibling once and excludes other parents',
        $referenceChildren['nextAfter'] !== null && $referenceMore['nextAfter'] === null
        && count($referenceChildren['records']) === 1 && count($referenceMore['records']) === 1
        && $referenceChildren['records'][0]['record']->id === 'bill-bad-reference-line'
        && $referenceMore['records'][0]['record']->id === 'raw-reference-child', 'type-agnostic child index');
    $e = $bindings->inspectCaptureEvidence($space, $id);
    $bindings->confirmCapture($space, $id, $e['evidenceDigest']);
    $stage->retain($space, $id, $run['chainSha256'], true);
    $wideReview = $apply->review($space, $id, 'contacts', 0);
    $wideReplay = $apply->review($space, $id, 'contacts', 0);
    $t->record('large valid contact page returns a deterministic advancing byte-safe cursor',
        $wideReview['verified'] > 0 && $wideReview['verified'] < 50 && $wideReview['mapped'] === $wideReview['verified']
        && $wideReview['nextAfter'] !== null && $wideReview['nextAfter'] > 0
        && $wideReplay['mappingHash'] === $wideReview['mappingHash'] && $wideReplay['nextAfter'] === $wideReview['nextAfter'],
        'byte-safe staged page');
    $heavy = $apply->review($space, $id, 'invoices', 0);
    $heavyAgain = $apply->review($space, $id, 'invoices', 0);
    $t->record('inactive child scan is bounded and never offers partial document',
        $heavy['verified'] === 1 && $heavy['mapped'] === 0 && $heavy['withheld'] === 1
        && $heavy['batchSha256'] === null && $heavy['nextAfter'] !== null && $heavy['nextAfter'] > 0
        && in_array('capture_mapping_group_limit', array_column($heavy['diagnostics'], 'detail'), true)
        && $heavyAgain['mappingHash'] === $heavy['mappingHash'], 'inactive child limit');
    if ($heavy['mapped'] !== 0) throw new RuntimeException('inactive child group improperly offered');
    try {
        $apply->plan($space, $id, 'invoices', 0, $heavy['mappingHash']);
        $t->record('inactive-heavy group cannot be planned', false, 'unexpected plan');
    } catch (DomainException $e) {
        $t->record('inactive-heavy group cannot be planned', $e->getMessage() === 'capture_page_no_mapping', $e->getMessage());
    }
    $large = $apply->review($space, $id, 'invoices', $heavy['nextAfter']);
    $largeAgain = $apply->review($space, $id, 'invoices', $heavy['nextAfter']);
    $t->record('oversized first document is withheld with an advancing repeatable cursor',
        $large['verified'] === 1 && $large['mapped'] === 0 && $large['withheld'] === 1
        && $large['batchSha256'] === null && $large['nextAfter'] !== null && $large['nextAfter'] > 0
        && in_array('capture_mapping_group_too_large', array_column($large['diagnostics'], 'code'), true)
        && $largeAgain['mappingHash'] === $large['mappingHash'] && $largeAgain['nextAfter'] === $large['nextAfter'],
        'oversized group withheld');
    try {
        $apply->plan($space, $id, 'invoices', $heavy['nextAfter'], $large['mappingHash']);
        $t->record('oversized group cannot be planned', false, 'unexpected plan');
    } catch (DomainException $e) {
        $t->record('oversized group cannot be planned', $e->getMessage() === 'capture_page_no_mapping', $e->getMessage());
    }
    $before = $t->request($a, 'GET', '/spaces/' . $space . '/journals');
    $totals = [];
    $diagnostics = [];
    foreach (['accounts', 'contacts', 'categories', 'items', 'tax_rules', 'bills', 'invoices'] as $resource) {
        $after = 0;
        $totals[$resource] = ['verified' => 0, 'mapped' => 0, 'withheld' => 0, 'created' => 0];
        do {
            $review = $apply->review($space, $id, $resource, $after);
            foreach (['verified', 'mapped', 'withheld'] as $field) $totals[$resource][$field] += $review[$field];
            foreach ($review['diagnostics'] as $finding) $diagnostics[$resource][] = $finding;
            if ($review['mapped'] > 0) {
                $mh = $review['mappingHash'];
                $plan = $apply->plan($space, $id, $resource, $after, $mh);
                if (!$plan['plan']['ready']) throw new RuntimeException('native plan blocked for ' . $resource
                    . ': ' . json_encode($plan['plan']['records'], JSON_THROW_ON_ERROR));
                $ph = $plan['plan']['planHash'];
                $result = $apply->apply($space, $id, $resource, $after, $mh, $ph, true);
                $totals[$resource]['created'] += $result['created'];
                $replay = $apply->apply($space, $id, $resource, $after, $mh, $ph, true);
                $t->record('native ' . $resource . ' page ' . $after . ' applies and replays without duplicates',
                    $result['complete'] && $replay['complete'] && $replay['created'] === 0, 'native apply');
            }
            if ($review['nextAfter'] !== null && $review['nextAfter'] <= $after) throw new RuntimeException('invalid continuation');
            $after = $review['nextAfter'];
        } while ($after !== null);
    }
    $expected = ['accounts' => [3, 1], 'contacts' => [52, 52], 'categories' => [5, 2],
        'items' => [7, 5], 'tax_rules' => [4, 2], 'bills' => [9, 3], 'invoices' => [6, 2]];
    foreach ($expected as $resource => [$verified, $mapped]) {
        $t->record('complete staged ' . $resource . ' review preserves global coverage and conflict withholding',
            $totals[$resource] === ['verified' => $verified, 'mapped' => $mapped,
                'withheld' => $verified - $mapped, 'created' => $mapped], json_encode($totals[$resource], JSON_THROW_ON_ERROR));
    }
    $t->record('wrong-kind active declaration blocks otherwise valid same-key account',
        in_array('conflict-valid', array_column(array_filter($diagnostics['accounts'],
            static fn(array $d): bool => $d['detail'] === 'duplicate_destination_key'), 'recordId'), true),
        'global key collision');
    $t->record('active unqualified child blocks document rather than silently dropping it',
        count(array_intersect(['bill-bad-child', 'bill-bad-reference'],
            array_column(array_filter($diagnostics['bills'],
                static fn(array $d): bool => $d['detail'] === 'capture_mapping_child_unqualified'), 'recordId'))) === 2,
        'explicit incomplete document');
    $t->record('duplicate numbers and tax periods across the entire capture are not applied',
        count(array_filter($diagnostics['bills'], static fn(array $d): bool => $d['detail'] === 'duplicate_destination_key')) >= 2
        && count(array_filter($diagnostics['tax_rules'], static fn(array $d): bool => $d['detail'] === 'duplicate_destination_key')) === 2,
        'global conflicts');
    $q = $db->getQueryBuilder();
    $q->select('id', 'number', 'kind', 'status', 'subtotal_minor', 'tax_minor', 'withheld_minor', 'total_minor', 'paid_minor')
        ->from('lfi_invoices')->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)))
        ->orderBy('number', 'ASC');
    $destination = $q->executeQuery()->fetchAllAssociative();
    $exact = count($destination) === 5;
    foreach ($destination as $doc) {
        $adjusted = $doc['number'] === 'STAGED ADJUSTMENT';
        $retained = $doc['number'] === 'STAGED RETAINED';
        $exact = $exact && (int)$doc['subtotal_minor'] === ($retained ? 1000 : ($adjusted ? 700 : 900))
            && (int)$doc['tax_minor'] === ($retained ? 0 : 90)
            && (int)$doc['withheld_minor'] === ($retained ? 150 : 0)
            && (int)$doc['total_minor'] === ($retained ? 850 : ($adjusted ? 790 : 990))
            && (int)$doc['paid_minor'] === 0;
    }
    $t->record('staged purchase and sales documents preserve independently calculated tax and discount totals',
        $exact && array_column($destination, 'number') === ['STAGED ADJUSTMENT', 'STAGED BILL', 'STAGED BILL PAID', 'STAGED INVOICE', 'STAGED RETAINED'], 'commercial totals');
    $adjustedBill = array_values(array_filter($destination, static fn(array $doc): bool => $doc['number'] === 'STAGED ADJUSTMENT'))[0] ?? [];
    $q = $db->getQueryBuilder();
    $signedLine = $q->select('quantity', 'unit_price_minor', 'base_minor', 'tax_minor', 'withheld_minor', 'total_minor', 'tax_snapshot')
        ->from('lfi_invoice_lines')->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter((int)($adjustedBill['id'] ?? 0), IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->lt('quantity', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
        ->executeQuery()->fetchAssociative();
    $t->record('historical adjustment retains its sign and independently reconciles in reports',
        is_array($signedLine) && (int)$signedLine['quantity'] === -1 && (int)$signedLine['total_minor'] === -200
        && \OCA\LibreFinance\Domain\Invoicing\TaxCalculator::reconcileLine($signedLine)
            === ['discountMinor' => 0, 'components' => []], 'signed line storage');
    $retainedDoc = array_values(array_filter($destination,
        static fn(array $doc): bool => $doc['number'] === 'STAGED RETAINED'))[0] ?? [];
    $q = $db->getQueryBuilder();
    $retainedLine = $q->select('quantity', 'unit_price_minor', 'base_minor', 'tax_minor', 'withheld_minor', 'total_minor', 'tax_snapshot')
        ->from('lfi_invoice_lines')->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter((int)($retainedDoc['id'] ?? 0), IQueryBuilder::PARAM_INT)))
        ->executeQuery()->fetchAssociative();
    $snapshot = is_array($retainedLine) ? json_decode($retainedLine['tax_snapshot'], true, flags: JSON_THROW_ON_ERROR) : [];
    $reconciled = is_array($retainedLine) ? \OCA\LibreFinance\Domain\Invoicing\TaxCalculator::reconcileLine($retainedLine) : null;
    $t->record('staged recorded retention preserves historical component identities and exact independent amounts',
        ($snapshot['recordedWithholdings'] ?? null) === $recordedComponents
        && array_column($reconciled['components'] ?? [], 'amountMinor') === [99, 51]
        && (int)($retainedLine['total_minor'] ?? -1) === 850, 'historical retention evidence');
    $invoiceService = Server::get(\OCA\LibreFinance\Domain\Invoicing\InvoiceService::class);
    try {
        $invoiceService->previewTotals($space, '2026-03-01', [
            ['description' => 'Historical', 'quantity' => 1, 'unitPriceMinor' => 1000,
                'recordedWithholdings' => $recordedComponents]], 'BR');
        $t->record('ordinary draft rejects historical recorded tax evidence', false, 'unexpected acceptance');
    } catch (DomainException $e) {
        $t->record('ordinary draft rejects historical recorded tax evidence',
            $e->getMessage() === 'invalid_historical_withholding', $e->getMessage());
    }
    try {
        $invoiceService->previewTotals($space, '2026-03-01',
            [['description' => 'Positive', 'quantity' => 1, 'unitPriceMinor' => 500],
                ['description' => 'Negative', 'quantity' => -1, 'unitPriceMinor' => 100]], 'BR');
        $t->record('ordinary draft calculation rejects historical-only negative quantity', false, 'unexpected acceptance');
    } catch (DomainException $e) {
        $t->record('ordinary draft calculation rejects historical-only negative quantity',
            $e->getMessage() === 'invalid_line_amount', $e->getMessage());
    }
    $max = \OCA\LibreFinance\Domain\Invoicing\TaxCalculator::MAX_MINOR;
    $big = ['description' => 'Maximum', 'quantity' => 1, 'unitPriceMinor' => $max];
    $plus = ['description' => 'Positive', 'quantity' => 1, 'unitPriceMinor' => 1];
    $negative = ['description' => 'Adjustment', 'quantity' => -1, 'unitPriceMinor' => 1];
    foreach ([[], ['discountMinor' => 0], ['taxRuleIds' => []],
        ['discountMinor' => null, 'taxRuleIds' => []], ['discountMinor' => 0, 'taxRuleIds' => null],
        ['discountMinor' => 5, 'taxRuleIds' => []], ['discountMinor' => 0, 'taxRuleIds' => [7]]] as $index => $evidence) {
        try {
            $invoiceService->previewTotals($space, '2026-03-01', [$plus, $negative + $evidence], 'BR', null, true);
            $t->record('historical adjustment rejects unproven evidence ' . $index, false, 'unexpected acceptance');
        } catch (DomainException $e) {
            $t->record('historical adjustment rejects unproven evidence ' . $index,
                $e->getMessage() === 'invalid_historical_adjustment', $e->getMessage());
        }
    }
    $minus = $negative + ['discountMinor' => 0, 'taxRuleIds' => []];
    $aTotals = $invoiceService->previewTotals($space, '2026-03-01', [$big, $plus, $minus], 'BR', null, true);
    $bTotals = $invoiceService->previewTotals($space, '2026-03-01', [$big, $minus, $plus], 'BR', null, true);
    $t->record('historical document final bounds do not depend on line order',
        $aTotals === $bTotals && $aTotals['totalMinor'] === $max && $aTotals['baseMinor'] === $max, 'signed final total');
    try {
        $invoiceService->previewTotals($space, '2026-03-01', [$big, $plus], 'BR', null, true);
        $t->record('historical final total above bound is still rejected', false, 'unexpected acceptance');
    } catch (DomainException $e) {
        $t->record('historical final total above bound is still rejected', $e->getMessage() === 'invalid_invoice_total', $e->getMessage());
    }
    $paidBill = array_values(array_filter($destination, static fn(array $doc): bool => $doc['number'] === 'STAGED BILL PAID'))[0] ?? [];
    $q = $db->getQueryBuilder();
    $evidence = $q->select('source_status', 'source_paid_minor', 'outstanding_minor', 'obligation_id')
        ->from('lfi_bill_origins')->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter((int)($paidBill['id'] ?? 0), IQueryBuilder::PARAM_INT)))
        ->executeQuery()->fetchAssociative();
    $q = $db->getQueryBuilder();
    $payable = $q->select('kind', 'status', 'paid_minor')->from('lfob_obligations')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->eq('id', $q->createNamedParameter((int)($evidence['obligation_id'] ?? 0), IQueryBuilder::PARAM_INT)))
        ->executeQuery()->fetchAssociative();
    $q = $db->getQueryBuilder();
    $settlements = $q->select($q->func()->count('*'))->from('lfob_settlements')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)))
        ->executeQuery()->fetchOne();
    $t->record('paid purchase preserves zero outstanding by evidence only',
        ($paidBill['status'] ?? null) === 'paid' && ($evidence['source_status'] ?? null) === 'paid'
        && (int)($evidence['source_paid_minor'] ?? -1) === 990 && (int)($evidence['outstanding_minor'] ?? -1) === 0
        && ($payable['kind'] ?? null) === 'payable' && ($payable['status'] ?? null) === 'settled'
        && (int)($payable['paid_minor'] ?? -1) === 990 && (int)$settlements === 0, 'no repeated settlement');
    // Source evidence (#435) through the staged path. Exact-case text is compared as PHP strings,
    // never through SQL collation, so the assertion count is identical on every supported database.
    $goodBill = array_values(array_filter($destination, static fn(array $doc): bool => $doc['number'] === 'STAGED BILL'))[0] ?? [];
    $goodInvoice = array_values(array_filter($destination, static fn(array $doc): bool => $doc['number'] === 'STAGED INVOICE'))[0] ?? [];
    $detail = static function (int $invoiceId) use ($invoiceService, $space): array {
        return $invoiceService->show($space, $invoiceId);
    };
    $billDetail = $detail((int)($goodBill['id'] ?? 0));
    $invoiceDetail = $detail((int)($goodInvoice['id'] ?? 0));
    $paidDetail = $detail((int)($paidBill['id'] ?? 0));
    $adjustmentDoc = array_values(array_filter($destination, static fn(array $doc): bool => $doc['number'] === 'STAGED ADJUSTMENT'))[0] ?? [];
    $adjustmentDetail = $detail((int)($adjustmentDoc['id'] ?? 0));
    $billEvidence = ['number' => 'Orig-Nº 00042/a', 'notes' => $markup, 'orderReference' => 'po-9001',
        'status' => 'open', 'reference' => null];
    $invoiceEvidence = ['number' => 'Orig-Inv 7/b', 'notes' => $markup . ' venda', 'orderReference' => 'so-7001',
        'status' => 'open', 'reference' => null];
    $t->record('staged bill carries the exact source evidence and its native number is untouched',
        $billDetail['sourceEvidence'] === $billEvidence && $billDetail['invoice']['number'] === 'STAGED BILL'
        && (int)$billDetail['invoice']['total_minor'] === 990 && (int)$billDetail['invoice']['subtotal_minor'] === 900
        && $billDetail['invoice']['issue_on'] === '2026-03-01' && $billDetail['invoice']['due_on'] === '2026-03-31'
        && (int)$billDetail['invoice']['remaining_minor'] === 990 && (int)$billDetail['invoice']['paid_minor'] === 0
        && $billDetail['invoice']['status'] === 'issued', 'staged bill evidence');
    $t->record('staged sales invoice carries the exact source evidence and its native number is untouched',
        $invoiceDetail['sourceEvidence'] === $invoiceEvidence && $invoiceDetail['invoice']['number'] === 'STAGED INVOICE'
        && (int)$invoiceDetail['invoice']['total_minor'] === 990 && (int)$invoiceDetail['invoice']['subtotal_minor'] === 900
        && $invoiceDetail['invoice']['issue_on'] === '2026-03-01' && $invoiceDetail['invoice']['due_on'] === '2026-03-31'
        && (int)$invoiceDetail['invoice']['remaining_minor'] === 990 && (int)$invoiceDetail['invoice']['paid_minor'] === 0
        && $invoiceDetail['invoice']['status'] === 'issued', 'staged invoice evidence');
    $t->record('markup in notes round-trips as verbatim text',
        $billDetail['sourceEvidence']['notes'] === $markup && $invoiceDetail['sourceEvidence']['notes'] === $markup . ' venda',
        'escaped text');
    $t->record('unverified order reference is dropped while other evidence and the paid state are preserved',
        $paidDetail['sourceEvidence'] === ['number' => 'Orig PAID/7', 'notes' => null, 'orderReference' => null,
            'status' => 'paid', 'reference' => null]
        && $paidDetail['invoice']['status'] === 'paid' && (int)$paidDetail['invoice']['remaining_minor'] === 0
        && (int)$paidDetail['invoice']['total_minor'] === 990, 'unverified order reference');
    $t->record('a staged document without source evidence reports null evidence fields',
        $adjustmentDetail['sourceEvidence'] === ['number' => null, 'notes' => null, 'orderReference' => null,
            'status' => 'open', 'reference' => null], 'legacy-shaped evidence');
    $t->checkModule('a user without invoice access cannot read the staged source evidence', 'lfmaintestB',
        'librefinance_invoicing', 'GET', '/spaces/' . $space . '/invoices/' . (int)($goodBill['id'] ?? 0), null, 404,
        static fn(array $v): bool => !array_key_exists('sourceEvidence', $v));
    // Identical replay: the already-applied bills page is a no-op that leaves the evidence untouched.
    $evidenceSnapshot = [$billDetail['sourceEvidence'], $invoiceDetail['sourceEvidence'], $paidDetail['sourceEvidence']];
    $afterReplay = [];
    foreach (['bills', 'invoices'] as $resource) {
        $after = 0;
        do {
            $review = $apply->review($space, $id, $resource, $after);
            if ($review['mapped'] > 0) {
                $mh = $review['mappingHash'];
                $plan = $apply->plan($space, $id, $resource, $after, $mh);
                $replayResult = $apply->apply($space, $id, $resource, $after, $mh, $plan['plan']['planHash'], true);
                $afterReplay[] = $replayResult['created'] === 0;
            }
            $after = $review['nextAfter'];
        } while ($after !== null);
    }
    $rereadBill = $detail((int)$goodBill['id']);
    $rereadInvoice = $detail((int)$goodInvoice['id']);
    $rereadPaid = $detail((int)$paidBill['id']);
    $t->record('identical staged replay creates nothing and leaves the source evidence unchanged',
        $afterReplay !== [] && !in_array(false, $afterReplay, true)
        && [$rereadBill['sourceEvidence'], $rereadInvoice['sourceEvidence'], $rereadPaid['sourceEvidence']] === $evidenceSnapshot
        && count($destination) === 5, 'idempotent replay');
    // Conflicting replay: a second capture of the SAME source record with changed evidence is rejected.
    $conflictRecords = [
        'contacts' => [$records['contacts'][0]],
        'bills' => [$record('bills', 'bill-good', ['number' => 'STAGED BILL', 'source_number' => 'OTHER-1',
            'notes' => 'changed', 'order_reference' => 'po-1', 'order_reference_verified' => true] + $docFields,
            [$ref('contacts', 'supplier', 'supplier')], $docMoney)],
        'bill_lines' => [$record('bill_lines', 'bill-good-line', $lineFields,
            [$ref('bills', 'bill-good', 'bill', 'parent'), $ref('tax_rules', 'tax-valid', 'tax_rule')], $lineMoney)],
        'tax_rules' => [$records['tax_rules'][0]],
    ];
    $second = $stage->start($space, 'akaunting', 'synthetic-commercial-stage', $source, $cutoff, array_keys($conflictRecords));
    $secondId = $second['id'];
    $sequence2 = 0;
    $counts2 = [];
    foreach ($conflictRecords as $resource => $entries) {
        $counts2[$resource] = count($entries);
        foreach ($entries as $entry) {
            $chunkId = 'conflict-' . $sequence2;
            $bytes = json_encode(['format' => BundleValidator::CHUNK_FORMAT, 'id' => $chunkId, 'workspaceId' => $source,
                'resource' => $resource, 'records' => [$entry]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
            $second = $stage->append($space, $secondId, $sequence2++, ['id' => $chunkId, 'workspaceId' => $source,
                'resource' => $resource, 'count' => 1, 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)], $bytes);
        }
    }
    $second = $stage->finishCapture($space, $secondId, $sequence2, $second['chainSha256'], $counts2);
    while ($second['state'] === 'verifying') $second = $stage->verifyNext($space, $secondId);
    $secondEvidence = $bindings->inspectCaptureEvidence($space, $secondId);
    $bindings->confirmCapture($space, $secondId, $secondEvidence['evidenceDigest']);
    $stage->retain($space, $secondId, $second['chainSha256'], true);
    $conflictRejected = false;
    $conflictReview = $apply->review($space, $secondId, 'bills', 0);
    if ($conflictReview['mapped'] === 0) {
        $conflictRejected = true;
    } else {
        try {
            $conflictPlan = $apply->plan($space, $secondId, 'bills', 0, $conflictReview['mappingHash']);
            if (!$conflictPlan['plan']['ready']) {
                $conflictRejected = true;
            } else {
                $apply->apply($space, $secondId, 'bills', 0, $conflictReview['mappingHash'],
                    $conflictPlan['plan']['planHash'], true);
            }
        } catch (DomainException $e) {
            $conflictRejected = true;
        }
    }
    $afterConflict = $detail((int)$goodBill['id']);
    $t->record('a conflicting staged replay is rejected and the stored evidence is unchanged',
        $conflictRejected && $afterConflict['sourceEvidence'] === $billEvidence
        && (int)$afterConflict['invoice']['total_minor'] === 990 && (int)$afterConflict['invoice']['remaining_minor'] === 990
        && $afterConflict['invoice']['status'] === 'issued', 'conflicting replay');
    $deletedBills = array_values(array_filter($stage->readRetained($space, $id, 'bills')['records'],
        static fn(array $r): bool => $r['record']->id === 'bill-deleted'));
    $deletedLines = array_values(array_filter($stage->readRetained($space, $id, 'bill_lines')['records'],
        static fn(array $r): bool => $r['record']->id === 'deleted-bill-line'));
    $t->record('deleted document and its deleted line remain retained with exact original amounts, date and relationships',
        count($deletedBills) === 1 && count($deletedLines) === 1
        && $deletedBills[0]['record']->state === 'deleted'
        && $deletedBills[0]['record']->fields->observed->deleted_at === '2026-04-01 08:30:00'
        && array_column($deletedBills[0]['record']->money, 'minor', 'role') ===
            ['total' => '990', 'subtotal' => '900', 'tax' => '90', 'paid' => '0']
        && $deletedLines[0]['record']->state === 'deleted'
        && $deletedLines[0]['record']->references[0]->id === 'bill-deleted'
        && $deletedLines[0]['record']->fields->observed->deleted_at === '2026-04-01 08:30:00'
        && count($destination) === 5, 'historical data not reactivated');
    $afterJournals = $t->request($a, 'GET', '/spaces/' . $space . '/journals');
    $t->record('staged commercial import does not invent historical cash postings',
        $before['code'] === 200 && $afterJournals['code'] === 200 && $before['body'] === $afterJournals['body'], 'no cash write');
} finally {
    if ($stage->status($space, $id)['state'] !== 'retained') {
        $discard = $stage->discardNext($space, $id);
        while ($discard['state'] === 'discarding') $discard = $stage->discardNext($space, $id);
    }
    // The retained synthetic fixture is removed only with the disposable lab.
    $session->setUser($previous);
}
$t->finish();
