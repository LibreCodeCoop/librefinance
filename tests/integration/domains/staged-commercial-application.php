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
$markup = "<script>alert(\"x\")</script> & <b>nota</b>\nCooperado: Teste, CPF: 00000000191, Valor: R$ 1,00";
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
        [$ref('contacts', 'supplier', 'supplier'), $ref('categories', 'child', 'category')], $docMoney),
    $record('bills', 'bill-paid', ['number' => 'STAGED BILL PAID', 'status' => 'paid', 'source_number' => 'Orig PAID/7',
        'order_reference' => 'po-unverified', 'order_reference_verified' => false] + $docFields,
        [$ref('contacts', 'supplier', 'supplier')], array_replace($docMoney, [3 => $money('paid', '990')])),
    // Its category is withheld on its own page (parent with a duplicate key): the bill is kept without it.
    $record('bills', 'bill-adjustment', ['number' => 'STAGED ADJUSTMENT'] + $docFields,
        [$ref('contacts', 'supplier', 'supplier'), $ref('categories', 'blocked-child', 'category')],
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
// Retained source-payment history: derived, read-only records of paid documents. The
// proven pair (purchase out, sale in) must reach the document; each refused sibling
// breaks exactly one rule (direction, source namespace, unmapped destination account).
$histMoney = array_replace($docMoney, [3 => $money('paid', '990')]);
foreach ([['bills', 'bill-history', 'STAGED HISTORY BILL', 'supplier', 'bill_lines', 'bill'],
    ['bills', 'bill-history-dir', 'STAGED HISTORY DIR', 'supplier', 'bill_lines', 'bill'],
    ['bills', 'bill-history-unmapped', 'STAGED HISTORY UNMAPPED', 'supplier', 'bill_lines', 'bill'],
    ['invoices', 'invoice-history', 'STAGED HISTORY SALE', 'customer', 'invoice_lines', 'invoice']] as [$res, $docId, $number, $party, $lineRes, $role]) {
    $records[$res][] = $record($res, $docId, ['number' => $number, 'status' => 'paid'] + $docFields,
        [$ref('contacts', $party, $party)], $histMoney);
    $records[$lineRes][] = $record($lineRes, $docId . '-line', $lineFields,
        [$ref($res, $docId, $role, 'parent'), $ref('tax_rules', 'tax-valid', 'tax_rule')], $lineMoney);
}
$hist = static fn(string $rid, string $res, string $docId, string $dir, string $minor, string $day,
    string $account = 'bank', ?string $workspace = null): array => $record('historical_payments', $rid,
    ['origin_id' => $rid, 'date' => $day, 'direction' => $dir],
    [array_replace($ref('accounts', $account, 'account'), $workspace === null ? [] : ['workspaceId' => $workspace]),
        $ref($res, $docId, $res === 'bills' ? 'bill' : 'invoice')], [$money('amount', $minor)]);
$records['historical_payments'] = [
    $hist('hp-bill-1', 'bills', 'bill-history', 'out', '400', '2026-02-01'),
    $hist('hp-bill-2', 'bills', 'bill-history', 'out', '590', '2026-03-05'),
    $hist('hp-sale-1', 'invoices', 'invoice-history', 'in', '600', '2026-02-02'),
    $hist('hp-sale-2', 'invoices', 'invoice-history', 'in', '390', '2026-03-06'),
    $hist('hp-dir-1', 'bills', 'bill-history-dir', 'in', '990', '2026-02-01'),
    $hist('hp-unmapped-1', 'bills', 'bill-history-unmapped', 'out', '990', '2026-02-01', 'conflict-valid'),
];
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
    // A cross-workspace reference is structurally invalid, not a retained mapping diagnostic.
    // Exercise the real append guard before feeding the otherwise valid capture.
    $foreign = $hist('hp-foreign-1', 'bills', 'bill-history', 'out', '990', '2026-02-01', 'bank', 'other-source');
    $foreignBytes = json_encode(['format' => BundleValidator::CHUNK_FORMAT, 'id' => 'foreign-history',
        'workspaceId' => $source, 'resource' => 'historical_payments', 'records' => [$foreign]], JSON_THROW_ON_ERROR
        | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
    $scopeDenied = false;
    try {
        $stage->append($space, $id, 0, ['id' => 'foreign-history', 'workspaceId' => $source,
            'resource' => 'historical_payments', 'count' => 1, 'bytes' => strlen($foreignBytes),
            'sha256' => hash('sha256', $foreignBytes)], $foreignBytes);
    } catch (DomainException $e) {
        $scopeDenied = $e->getMessage() === 'interchange_reference_scope_mismatch';
    }
    $afterForeign = $stage->status($space, $id);
    $t->record('foreign history reference is refused at capture boundary without mutation',
        $scopeDenied && $afterForeign['rowCount'] === 0 && $afterForeign['chainSha256'] === $run['chainSha256'],
        'cross-source structural denial');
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
    $namespace = ['system' => $e['capture']['source']['system'], 'companyId' => $e['capture']['source']['workspaceId'],
        'instanceId' => $e['capture']['source']['instanceId']];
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
    $historyPages = [];
    $historyApplied = [];
    $historyRefusals = [];
    $refusedPages = [];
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
                foreach ($plan['plan']['records'] as $planned) {
                    if (in_array($planned['sourceId'], ['bill-history', 'invoice-history'], true)) {
                        $historyPages[$planned['sourceId']] = [$resource, $after, $mh, $ph];
                    }
                }
                try {
                    $result = $apply->apply($space, $id, $resource, $after, $mh, $ph, true);
                } catch (DomainException $e) {
                    // The destination account of a history group may be unmapped: refused before any document write.
                    if (!str_starts_with($e->getMessage(), 'historical_payment_')) throw $e;
                    $historyRefusals[] = $e->getMessage();
                    $refusedPages[$resource . ':' . $after] = $e->getMessage();
                    $result = null;
                }
                if ($result !== null) {
                    $totals[$resource]['created'] += $result['created'];
                    $replay = $apply->apply($space, $id, $resource, $after, $mh, $ph, true);
                    foreach (['bill-history', 'invoice-history'] as $historySource) {
                        if (($historyPages[$historySource][2] ?? null) === $mh) {
                            $historyApplied[$historySource] = [$result['historicalPayments'] ?? null, $replay['historicalPayments'] ?? null];
                        }
                    }
                    $t->record('native ' . $resource . ' page ' . $after . ' applies and replays without duplicates',
                        $result['complete'] && $replay['complete'] && $replay['created'] === 0, 'native apply');
                }
            }
            if ($review['nextAfter'] !== null && $review['nextAfter'] <= $after) throw new RuntimeException('invalid continuation');
            $after = $review['nextAfter'];
        } while ($after !== null);
    }
    $expected = ['accounts' => [3, 1], 'contacts' => [52, 52], 'categories' => [5, 2],
        'items' => [7, 5], 'tax_rules' => [4, 2], 'bills' => [12, 5, 4], 'invoices' => [7, 3]];
    foreach ($expected as $resource => $counted) {
        [$verified, $mapped] = $counted;
        // Only the unmapped-account history document is mapped yet refused before any write.
        $created = $counted[2] ?? $mapped;
        $t->record('complete staged ' . $resource . ' review preserves global coverage and conflict withholding',
            $totals[$resource] === ['verified' => $verified, 'mapped' => $mapped,
                'withheld' => $verified - $mapped, 'created' => $created], json_encode($totals[$resource], JSON_THROW_ON_ERROR));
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
        count(array_filter($diagnostics['bills'], static fn(array $d): bool => $d['resource'] === 'bills'
            && $d['detail'] === 'duplicate_destination_key')) >= 2
        && count(array_filter($diagnostics['tax_rules'], static fn(array $d): bool => $d['detail'] === 'duplicate_destination_key')) === 2,
        'global conflicts');
    $q = $db->getQueryBuilder();
    $q->select('number', 'category_id')->from('lfi_invoices')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->in('number', $q->createNamedParameter(['STAGED BILL', 'STAGED ADJUSTMENT'], IQueryBuilder::PARAM_STR_ARRAY)));
    $docCategories = array_column($q->executeQuery()->fetchAllAssociative(), 'category_id', 'number');
    $q = $db->getQueryBuilder();
    $q->select('id')->from('lf_categories')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->eq('code', $q->createNamedParameter('STAGED-CHILD')));
    $childCategory = $q->executeQuery()->fetchOne();
    $t->record('staged documents carry a mapped category and keep the document when its category was withheld',
        count($docCategories) === 2 && $childCategory !== false
        && (int)$docCategories['STAGED BILL'] === (int)$childCategory
        && $docCategories['STAGED ADJUSTMENT'] === null
        && in_array('bill-adjustment', array_column(array_filter($diagnostics['bills'],
            static fn(array $d): bool => ($d['field'] ?? null) === 'category'), 'recordId'), true),
        json_encode($docCategories, JSON_THROW_ON_ERROR));
    $q = $db->getQueryBuilder();
    $q->select('id', 'number', 'kind', 'status', 'subtotal_minor', 'tax_minor', 'withheld_minor', 'total_minor', 'paid_minor')
        ->from('lfi_invoices')->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)))
        ->orderBy('number', 'ASC');
    $destination = $q->executeQuery()->fetchAllAssociative();
    $exact = count($destination) === 7;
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
        $exact && array_column($destination, 'number') === ['STAGED ADJUSTMENT', 'STAGED BILL', 'STAGED BILL PAID',
            'STAGED HISTORY BILL', 'STAGED HISTORY SALE', 'STAGED INVOICE', 'STAGED RETAINED'], 'commercial totals');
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
                $refused = $refusedPages[$resource . ':' . $after] ?? null;
                if ($refused !== null) {
                    // A page refused before any write (unmapped history account) must be
                    // refused again with the same reason, never applied by the replay.
                    try {
                        $apply->apply($space, $id, $resource, $after, $mh, $plan['plan']['planHash'], true);
                        $afterReplay[] = false;
                    } catch (DomainException $e) {
                        $afterReplay[] = $e->getMessage() === $refused;
                    }
                } else {
                    $replayResult = $apply->apply($space, $id, $resource, $after, $mh, $plan['plan']['planHash'], true);
                    $afterReplay[] = $replayResult['created'] === 0;
                }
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
        && count($destination) === 7, 'idempotent replay');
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
    // Staged custom fields of imported bills and invoices. Each capture of the same source is sealed,
    // confirmed and retained; a page is applied only when its plan is ready.
    $sealCapture = static function (string $prefix, array $recs) use ($stage, $bindings, $space, $source, $cutoff): string {
        $run = $stage->start($space, 'akaunting', 'synthetic-commercial-stage', $source, $cutoff, array_keys($recs));
        $seq = 0;
        $n = [];
        foreach ($recs as $resource => $entries) {
            $n[$resource] = count($entries);
            foreach ($entries as $entry) {
                $chunkId = $prefix . '-' . $seq;
                $bytes = json_encode(['format' => BundleValidator::CHUNK_FORMAT, 'id' => $chunkId, 'workspaceId' => $source,
                    'resource' => $resource, 'records' => [$entry]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
                    | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
                $run = $stage->append($space, $run['id'], $seq++, ['id' => $chunkId, 'workspaceId' => $source,
                    'resource' => $resource, 'count' => 1, 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)], $bytes);
            }
        }
        $run = $stage->finishCapture($space, $run['id'], $seq, $run['chainSha256'], $n);
        while ($run['state'] === 'verifying') $run = $stage->verifyNext($space, $run['id']);
        $bindings->confirmCapture($space, $run['id'], $bindings->inspectCaptureEvidence($space, $run['id'])['evidenceDigest']);
        $stage->retain($space, $run['id'], $run['chainSha256'], true);
        return $run['id'];
    };
    $customPage = static function (string $capture, string $resource) use ($apply, $space): array {
        $review = $apply->review($space, $capture, $resource, 0);
        $out = ['mapped' => $review['mapped'], 'withheld' => [], 'ready' => null, 'created' => null];
        foreach ($review['diagnostics'] as $d) {
            if ($d['code'] === 'capture_mapping_conflict') $out['withheld'][$d['recordId']] = $d['detail'];
        }
        ksort($out['withheld']);
        if ($review['mapped'] > 0) {
            $plan = $apply->plan($space, $capture, $resource, 0, $review['mappingHash']);
            $out['ready'] = $plan['plan']['ready'];
            if ($plan['plan']['ready']) {
                $out['created'] = $apply->apply($space, $capture, $resource, 0, $review['mappingHash'],
                    $plan['plan']['planHash'], true)['created'];
            }
        }
        return $out;
    };
    $cfDef = static fn(string $rid, string $key, string $type, string $kind): array => $record('custom_field_definitions',
        $rid, ['key' => $key, 'label' => 'Synthetic ' . $key, 'field_type' => $type, 'entity_kind' => $kind, 'required' => false]);
    $cfVal = static fn(string $rid, string $kind, string $entity, string $key, string $value): array => $record(
        'custom_field_values', $rid, ['entity_kind' => $kind, 'entity_id' => $entity, 'definition_key' => $key, 'value' => $value]);
    $storedValue = static function (string $kind, int $entity, string $key) use ($db, $space): mixed {
        return $db->executeQuery('SELECT v.value_json FROM `*PREFIX*lf_custom_values` v JOIN `*PREFIX*lf_custom_fields` f'
            . ' ON f.id = v.field_id AND f.space_id = v.space_id WHERE v.space_id = ? AND v.entity_kind = ?'
            . ' AND v.entity_id = ? AND f.field_key = ?', [$space, $kind, $entity, $key])->fetchOne();
    };
    $valueRows = static fn(): int => (int)$db->executeQuery('SELECT COUNT(*) FROM `*PREFIX*lf_custom_values` WHERE `space_id` = ?',
        [$space])->fetchOne();
    $firstDefs = [$cfDef('cfd-archive', 'archive', 'boolean', 'bill'),
        $cfDef('cfd-pct', 'discount_percentage', 'number', 'invoice'),
        $cfDef('cfd-taken', 'synthetic_taken', 'text', 'invoice')];
    $cf1 = $sealCapture('cf1', ['custom_field_definitions' => $firstDefs, 'custom_field_values' => [
        $cfVal('cfv-bill', 'bill', 'bill-good', 'archive', 'true'),
        $cfVal('cfv-inv', 'invoice', 'invoice-good', 'discount_percentage', '30')]]);
    $cf1Defs = $customPage($cf1, 'custom_field_definitions');
    $cf1Vals = $customPage($cf1, 'custom_field_values');
    $cf1Again = $customPage($cf1, 'custom_field_values');
    $t->record('staged custom fields land on the imported bill and invoice and an identical replay creates nothing',
        $cf1Defs === ['mapped' => 3, 'withheld' => [], 'ready' => true, 'created' => 3]
        && $cf1Vals === ['mapped' => 2, 'withheld' => [], 'ready' => true, 'created' => 2]
        && $cf1Again === ['mapped' => 2, 'withheld' => [], 'ready' => true, 'created' => 0]
        && $storedValue('bill', (int)$goodBill['id'], 'archive') === 'true'
        && $storedValue('invoice', (int)$goodInvoice['id'], 'discount_percentage') === '"30"' && $valueRows() === 2,
        json_encode([$cf1Defs, $cf1Vals, $cf1Again, $valueRows()]));
    // Second capture of the same source: the bill value changed at the source, and a new definition
    // reuses a destination key with another type, so its definitions page is not ready (never applied).
    // Per value: the changed value and the value of the unimported definition are withheld with their
    // reason (re-review after the cause is resolved), and the rest of the page still applies.
    $cf2 = $sealCapture('cf2', ['custom_field_definitions' => [$firstDefs[0], $firstDefs[1],
        $cfDef('cfd-taken-2', 'synthetic_taken', 'number', 'invoice')], 'custom_field_values' => [
        $cfVal('cfv-bill', 'bill', 'bill-good', 'archive', 'false'),
        $cfVal('cfv-inv', 'invoice', 'invoice-good', 'discount_percentage', '30'),
        $cfVal('cfv-paid', 'bill', 'bill-paid', 'archive', 'true'),
        $cfVal('cfv-taken', 'invoice', 'invoice-good', 'synthetic_taken', '5')]]);
    $cf2Defs = $customPage($cf2, 'custom_field_definitions');
    $cf2Vals = $customPage($cf2, 'custom_field_values');
    $t->record('a changed value and a value of a definition withheld on its page are withheld per value',
        $cf2Defs === ['mapped' => 3, 'withheld' => [], 'ready' => false, 'created' => null]
        && $cf2Vals === ['mapped' => 2, 'withheld' => ['cfv-bill' => 'source_record_changed',
            'cfv-taken' => 'custom_field_definition_not_imported'], 'ready' => true, 'created' => 1]
        && $storedValue('bill', (int)$goodBill['id'], 'archive') === 'true'
        && $storedValue('bill', (int)$paidBill['id'], 'archive') === 'true'
        && $storedValue('invoice', (int)$goodInvoice['id'], 'synthetic_taken') === false && $valueRows() === 3,
        json_encode([$cf2Defs, $cf2Vals, $valueRows()]));
    // Atomic page: a NEW bill whose history claims a source payment already held by another
    // document must leave neither the bill nor any history committed.
    $claimRecords = [
        'accounts' => array_values(array_filter($records['accounts'], static fn($r): bool => $r['id'] === 'bank')),
        'contacts' => [$records['contacts'][0]],
        'bills' => [$record('bills', 'bill-claim', ['number' => 'STAGED CLAIM BILL', 'status' => 'paid'] + $docFields,
            [$ref('contacts', 'supplier', 'supplier')], $histMoney)],
        'bill_lines' => [$record('bill_lines', 'bill-claim-line', $lineFields,
            [$ref('bills', 'bill-claim', 'bill', 'parent'), $ref('tax_rules', 'tax-valid', 'tax_rule')], $lineMoney)],
        'tax_rules' => [$records['tax_rules'][0]],
        'historical_payments' => [$hist('hp-bill-1', 'bills', 'bill-claim', 'out', '400', '2026-02-01'),
            $hist('hp-claim-2', 'bills', 'bill-claim', 'out', '590', '2026-03-05')],
    ];
    $third = $stage->start($space, 'akaunting', 'synthetic-commercial-stage', $source, $cutoff, array_keys($claimRecords));
    $thirdId = $third['id'];
    $sequence3 = 0;
    $counts3 = [];
    foreach ($claimRecords as $resource => $entries) {
        $counts3[$resource] = count($entries);
        foreach ($entries as $entry) {
            $chunkId = 'claim-' . $sequence3;
            $bytes = json_encode(['format' => BundleValidator::CHUNK_FORMAT, 'id' => $chunkId, 'workspaceId' => $source,
                'resource' => $resource, 'records' => [$entry]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
            $third = $stage->append($space, $thirdId, $sequence3++, ['id' => $chunkId, 'workspaceId' => $source,
                'resource' => $resource, 'count' => 1, 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)], $bytes);
        }
    }
    $third = $stage->finishCapture($space, $thirdId, $sequence3, $third['chainSha256'], $counts3);
    while ($third['state'] === 'verifying') $third = $stage->verifyNext($space, $thirdId);
    $thirdEvidence = $bindings->inspectCaptureEvidence($space, $thirdId);
    $bindings->confirmCapture($space, $thirdId, $thirdEvidence['evidenceDigest']);
    $stage->retain($space, $thirdId, $third['chainSha256'], true);
    $histBefore = (int)$db->executeQuery('SELECT COUNT(*) FROM `*PREFIX*lfi_hist_payments` WHERE `space_id` = ?', [$space])->fetchOne();
    $claimReview = $apply->review($space, $thirdId, 'bills', 0);
    $claimError = null;
    if ($claimReview['mapped'] === 1) {
        $claimPlan = $apply->plan($space, $thirdId, 'bills', 0, $claimReview['mappingHash']);
        try {
            $apply->apply($space, $thirdId, 'bills', 0, $claimReview['mappingHash'], $claimPlan['plan']['planHash'], true);
        } catch (DomainException $e) {
            $claimError = $e->getMessage();
        }
    }
    $claimDocs = (int)$db->executeQuery('SELECT COUNT(*) FROM `*PREFIX*lfi_invoices` WHERE `space_id` = ? AND `number` = ?',
        [$space, 'STAGED CLAIM BILL'])->fetchOne();
    $histAfter = (int)$db->executeQuery('SELECT COUNT(*) FROM `*PREFIX*lfi_hist_payments` WHERE `space_id` = ?', [$space])->fetchOne();
    $t->record('a staged page whose history claim conflicts commits neither the document nor its history',
        $claimReview['mapped'] === 1 && $claimError === 'historical_payment_multiply_claimed'
        && $claimDocs === 0 && $histAfter === $histBefore,
        json_encode([$claimReview['mapped'], $claimError, $claimDocs, $histBefore, $histAfter], JSON_THROW_ON_ERROR));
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
        && count($destination) === 7, 'historical data not reactivated');
    $afterJournals = $t->request($a, 'GET', '/spaces/' . $space . '/journals');
    $t->record('staged commercial import does not invent historical cash postings',
        $before['code'] === 200 && $afterJournals['code'] === 200 && $before['body'] === $afterJournals['body'], 'no cash write');
    // Retained source-payment history, observed through the real public invoice detail.
    $docId = static function (string $number) use ($destination): int {
        foreach ($destination as $doc) if ($doc['number'] === $number) return (int)$doc['id'];
        return 0;
    };
    $detail = static function (int $invoice) use ($t, $a, $space): array {
        $r = $t->requestModule($a, 'librefinance_invoicing', 'GET', '/spaces/' . $space . '/invoices/' . $invoice, null);
        return $r['code'] === 200 && is_array($r['body']) ? $r['body'] : [];
    };
    $countRows = static function (string $table, ?int $invoice = null) use ($db, $space): int {
        $q = $db->getQueryBuilder();
        $q->select($q->func()->count('*'))->from($table)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)));
        if ($invoice !== null) $q->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoice, IQueryBuilder::PARAM_INT)));
        return (int)$q->executeQuery()->fetchOne();
    };
    $billId = $docId('STAGED HISTORY BILL');
    $saleId = $docId('STAGED HISTORY SALE');
    $billDetail = $detail($billId);
    $saleDetail = $detail($saleId);
    $project = static fn(?array $h): array => array_map(static fn(array $p): array => [$p['sourceId'], $p['bookingDate'],
        $p['direction'], $p['amountMinor'], $p['currency'], $p['scale']], $h['payments'] ?? []);
    $accountIds = array_unique(array_merge(array_column($billDetail['historicalPayments']['payments'] ?? [], 'accountId'),
        array_column($saleDetail['historicalPayments']['payments'] ?? [], 'accountId')));
    $q = $db->getQueryBuilder();
    $mappedBank = $q->select('target_id')->from('lfm_records')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->eq('record_kind', $q->createNamedParameter('account')))
        ->andWhere($q->expr()->eq('source_record_id', $q->createNamedParameter('bank')))
        ->andWhere($q->expr()->eq('source_instance_id', $q->createNamedParameter($namespace['instanceId'])))
        ->executeQuery()->fetchOne();
    $t->record('retained history apply preserves source payments',
        $billId > 0 && $saleId > 0
        && ($billDetail['historicalPayments']['source'] ?? null) === 'historical'
        && ($billDetail['historicalPayments']['live'] ?? null) === false
        && ($billDetail['historicalPayments']['totalMinor'] ?? null) === 990
        && $project($billDetail['historicalPayments'] ?? null) === [['hp-bill-1', '2026-02-01', 'out', 400, 'BRL', 2],
            ['hp-bill-2', '2026-03-05', 'out', 590, 'BRL', 2]]
        && ($saleDetail['historicalPayments']['totalMinor'] ?? null) === 990
        && $project($saleDetail['historicalPayments'] ?? null) === [['hp-sale-1', '2026-02-02', 'in', 600, 'BRL', 2],
            ['hp-sale-2', '2026-03-06', 'in', 390, 'BRL', 2]]
        && $accountIds === [(int)$mappedBank]
        && ($historyApplied['bill-history'][0]['state'] ?? null) === 'recorded'
        && ($historyApplied['bill-history'][0]['recorded'] ?? null) === 2
        && ($historyApplied['invoice-history'][0]['recorded'] ?? null) === 2,
        json_encode([$billDetail['historicalPayments'] ?? null, $saleDetail['historicalPayments'] ?? null, $historyApplied], JSON_THROW_ON_ERROR));
    $t->record('retained history apply leaves ledger, allocations, settlements and outstanding unchanged',
        $countRows('lfi_allocations') === 0 && $countRows('lfob_settlements') === 0
        && (int)($billDetail['invoice']['paid_minor'] ?? -1) === 0 && (int)($saleDetail['invoice']['paid_minor'] ?? -1) === 0
        && ($billDetail['allocations'] ?? null) === [] && ($saleDetail['allocations'] ?? null) === []
        && (int)($billDetail['invoice']['historical_paid_minor'] ?? -1) === 990
        && (int)($billDetail['invoice']['remaining_minor'] ?? -1) === 0
        && (int)($saleDetail['invoice']['remaining_minor'] ?? -1) === 0
        && array_key_exists('historicalPayments', $detail($docId('STAGED BILL PAID')))
        && $detail($docId('STAGED BILL PAID'))['historicalPayments'] === null
        && $before['body'] === $afterJournals['body'], 'history is evidence only');
    $replayAgain = [];
    foreach (['bill-history', 'invoice-history'] as $historySource) {
        [$hRes, $hAfter, $hMapping, $hPlan] = $historyPages[$historySource];
        $replayAgain[$historySource] = $apply->apply($space, $id, $hRes, $hAfter, $hMapping, $hPlan, true);
    }
    $t->record('retained history replay does not duplicate payments',
        $countRows('lfi_hist_payments') === 4 && $countRows('lfi_hist_payments', $billId) === 2
        && $countRows('lfi_hist_payments', $saleId) === 2
        && ($historyApplied['bill-history'][1]['recorded'] ?? null) === 0
        && ($historyApplied['bill-history'][1]['replayed'] ?? null) === true
        && ($historyApplied['invoice-history'][1]['replayed'] ?? null) === true
        && ($replayAgain['bill-history']['historicalPayments']['recorded'] ?? null) === 0
        && ($replayAgain['bill-history']['historicalPayments']['replayed'] ?? null) === true
        && ($replayAgain['invoice-history']['historicalPayments']['replayed'] ?? null) === true
        && $detail($billId)['historicalPayments'] === $billDetail['historicalPayments']
        && $countRows('lfi_invoices') === 7, 'replay no-op');
    // Negative cases: refused groups never reach the document.
    $billDiagnostics = array_map(static fn(array $d): array => [$d['recordId'], $d['detail']], $diagnostics['bills']);
    $t->record('retained history refuses wrong direction, cross-source and unmapped account without a write',
        in_array(['bill-history-dir', 'capture_mapping_history_direction'], $billDiagnostics, true)
        && $scopeDenied
        && in_array('historical_payment_account_unmapped', $historyRefusals, true)
        && $docId('STAGED HISTORY UNMAPPED') === 0 && $docId('STAGED HISTORY DIR') === 0
        && $countRows('lfi_hist_payments') === 4, json_encode([$billDiagnostics, $historyRefusals], JSON_THROW_ON_ERROR));
    $t->record('retained history reports absent history instead of fabricating it',
        count(array_filter($diagnostics['bills'], static fn(array $d): bool => $d['code'] === 'capture_history_absent'
            && $d['recordId'] === 'bill-paid' && $d['detail'] === 'no_rows')) === 1
        && $countRows('lfi_hist_payments', $docId('STAGED BILL PAID')) === 0, 'absent history');
    $row = static fn(string $sid, string $dir, int $minor, string $day, int $account): array => ['sourceId' => $sid,
        'bookingDate' => $day, 'direction' => $dir, 'amountMinor' => $minor, 'currency' => 'BRL', 'scale' => 2, 'accountId' => $account];
    $bankId = (int)$mappedBank;
    $paidId = $docId('STAGED BILL PAID');
    $expect = static function (string $name, callable $call, string $code) use ($t): void {
        try {
            $call();
            $t->record($name, false, 'unexpected acceptance');
        } catch (DomainException $e) {
            $t->record($name, $e->getMessage() === $code, $e->getMessage());
        }
    };
    $expect('retained history refuses a direct wrong-direction group', static fn() => $invoiceService->recordHistoricalPayments(
        $space, $paidId, [$row('wd-1', 'in', 990, '2026-02-01', $bankId)], $namespace), 'historical_payment_direction_mismatch');
    $expect('retained history refuses a source transaction already claimed by another document',
        static fn() => $invoiceService->recordHistoricalPayments($space, $paidId, [$row('hp-bill-1', 'out', 400, '2026-02-01', $bankId),
            $row('hp-bill-2', 'out', 590, '2026-03-05', $bankId)], $namespace), 'historical_payment_multiply_claimed');
    $expect('retained history refuses a changed group on replay', static fn() => $invoiceService->recordHistoricalPayments(
        $space, $billId, [$row('hp-bill-1', 'out', 500, '2026-02-01', $bankId),
            $row('hp-bill-2', 'out', 490, '2026-03-05', $bankId)], $namespace), 'historical_payment_conflict');
    $expect('retained history refuses an incomplete group', static fn() => $invoiceService->recordHistoricalPayments(
        $space, $paidId, [$row('part-1', 'out', 400, '2026-02-01', $bankId)], $namespace), 'historical_payment_sum_mismatch');
    // Archived source history is read-only: any producer's payment group is refused before a claim.
    $paidStatus = (string)$db->executeQuery('SELECT `status` FROM `*PREFIX*lfi_invoices` WHERE `space_id` = ? AND `id` = ?',
        [$space, $paidId])->fetchOne();
    $db->executeStatement('UPDATE `*PREFIX*lfi_invoices` SET `status` = ? WHERE `space_id` = ? AND `id` = ?', ['archived', $space, $paidId]);
    try {
        $expect('retained history refuses payments on an archived document', static fn() => $invoiceService->recordHistoricalPayments(
            $space, $paidId, [$row('arch-1', 'out', 990, '2026-02-01', $bankId)], $namespace), 'invoice_archived');
    } finally {
        $db->executeStatement('UPDATE `*PREFIX*lfi_invoices` SET `status` = ? WHERE `space_id` = ? AND `id` = ?', [$paidStatus, $space, $paidId]);
    }
    $t->record('retained history refusals leave the stored groups untouched',
        $countRows('lfi_hist_payments') === 4 && $countRows('lfi_hist_payments', $paidId) === 0
        && $detail($billId)['historicalPayments'] === $billDetail['historicalPayments'], 'unchanged after refusals');
} finally {
    if ($stage->status($space, $id)['state'] !== 'retained') {
        $discard = $stage->discardNext($space, $id);
        while ($discard['state'] === 'discarding') $discard = $stage->discardNext($space, $id);
    }
    // The retained synthetic fixture is removed only with the disposable lab.
    $session->setUser($previous);
}

// ---- Archived (inactive) historical supplier: synthetic installed regression ----
// A separate capture keeps every assertion above unchanged. The archived vendor
// is mapped inactive, a verified historical purchase references it through the
// normal staged mapping/apply path, and it is never reactivated.
$session->setUser(Server::get(IUserManager::class)->get($a));
$archSource = 'synthetic-archived-party:1';
$aref = static fn(string $resource, string $id, string $role, string $type = 'reference'): array =>
    ['workspaceId' => $archSource, 'resource' => $resource, 'id' => $id, 'role' => $role, 'type' => $type];
$archBill = static fn(string $id, string $number, array $refs) => $record('bills', $id,
    ['number' => $number, 'issue_on' => '2026-03-01', 'due_on' => '2026-03-31', 'status' => 'open', 'country' => 'BR'],
    $refs, [$money('total', '1000'), $money('subtotal', '1000'), $money('tax', '0'), $money('paid', '0')]);
$archLine = static fn(string $parent) => $record('bill_lines', $parent . '-line',
    ['description' => 'Synthetic archived-party service', 'quantity' => '1', 'tax_evidence' => 'none'],
    [$aref('bills', $parent, 'bill', 'parent')], [$money('unit_price', '1000'), $money('discount', '0')]);
$archRecords = [
    'contacts' => [
        $record('contacts', 'arch-supplier', ['name' => 'Synthetic archived supplier', 'contact_kind' => 'vendor'], [], [], 'archived'),
        $record('contacts', 'live-customer', ['name' => 'Synthetic live customer', 'contact_kind' => 'customer']),
    ],
    'bills' => [
        // Deleted in the source and re-created with the same number, read first: the live bill keeps the number.
        array_replace_recursive($archBill('hist-shadowed-bill', 'ARCH PARTY BILL', [$aref('contacts', 'arch-supplier', 'supplier')]),
            ['state' => 'archived', 'fields' => ['source_deleted_at' => '2026-02-01T08:00:00Z']]),
        $archBill('arch-bill', 'ARCH PARTY BILL', [$aref('contacts', 'arch-supplier', 'supplier')]),
        // Mismatched role: the counterparty is declared as a customer, never guessed as a supplier.
        $archBill('arch-bill-wrong-role', 'ARCH WRONG ROLE', [$aref('contacts', 'arch-supplier', 'customer')]),
        // The producer omits unresolved references; a missing supplier must stay withheld.
        // A dangling reference would fail verification of the entire capture before mapping.
        $archBill('arch-bill-missing-party', 'ARCH MISSING PARTY', []),
        // A bill deleted in the source: archived read-only history with its own archived line.
        array_replace_recursive($archBill('hist-deleted-bill', 'HIST DELETED BILL', [$aref('contacts', 'arch-supplier', 'supplier')]),
            ['state' => 'archived', 'fields' => ['source_deleted_at' => '2026-04-01T08:30:00Z']]),
    ],
    'bill_lines' => [array_replace($archLine('hist-shadowed-bill'), ['state' => 'archived']), $archLine('arch-bill'), $archLine('arch-bill-wrong-role'), $archLine('arch-bill-missing-party'),
        array_replace($archLine('hist-deleted-bill'), ['state' => 'archived'])],
];
$archRun = $stage->start($space, 'akaunting', 'synthetic-archived-party', $archSource, $cutoff, array_keys($archRecords));
$archId = $archRun['id'];
try {
    $sequence = 0;
    $counts = [];
    foreach ($archRecords as $resource => $entries) {
        $counts[$resource] = count($entries);
        foreach ($entries as $entry) {
            $chunkId = 'arch-page-' . $sequence;
            $bytes = json_encode(['format' => BundleValidator::CHUNK_FORMAT, 'id' => $chunkId, 'workspaceId' => $archSource,
                'resource' => $resource, 'records' => [$entry]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
            $archRun = $stage->append($space, $archId, $sequence++, ['id' => $chunkId, 'workspaceId' => $archSource,
                'resource' => $resource, 'count' => 1, 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)], $bytes);
        }
    }
    $archRun = $stage->finishCapture($space, $archId, $sequence, $archRun['chainSha256'], $counts);
    while ($archRun['state'] === 'verifying') $archRun = $stage->verifyNext($space, $archId);
    $e = $bindings->inspectCaptureEvidence($space, $archId);
    $bindings->confirmCapture($space, $archId, $e['evidenceDigest']);
    $stage->retain($space, $archId, $archRun['chainSha256'], true);
    $archTotals = [];
    foreach (['contacts', 'bills'] as $resource) {
        $after = 0;
        $archTotals[$resource] = ['mapped' => 0, 'created' => 0, 'diagnostics' => []];
        do {
            $review = $apply->review($space, $archId, $resource, $after);
            $archTotals[$resource]['mapped'] += $review['mapped'];
            foreach ($review['diagnostics'] as $finding) $archTotals[$resource]['diagnostics'][] = $finding;
            if ($review['mapped'] > 0) {
                $mh = $review['mappingHash'];
                $plan = $apply->plan($space, $archId, $resource, $after, $mh);
                if (!$plan['plan']['ready']) throw new RuntimeException('archived-party plan blocked for ' . $resource
                    . ': ' . json_encode($plan['plan']['records'], JSON_THROW_ON_ERROR));
                $ph = $plan['plan']['planHash'];
                $result = $apply->apply($space, $archId, $resource, $after, $mh, $ph, true);
                $archTotals[$resource]['created'] += $result['created'];
                $replay = $apply->apply($space, $archId, $resource, $after, $mh, $ph, true);
                $t->record('archived-party ' . $resource . ' page ' . $after . ' applies and replays exactly',
                    $result['complete'] && $replay['complete'] && $replay['created'] === 0, 'exact replay');
            }
            if ($review['nextAfter'] !== null && $review['nextAfter'] <= $after) throw new RuntimeException('invalid continuation');
            $after = $review['nextAfter'];
        } while ($after !== null);
    }
    $q = $db->getQueryBuilder();
    $q->select('id', 'name', 'active')->from('lf_contacts')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->in('name', $q->createNamedParameter(
            ['Synthetic archived supplier', 'Synthetic live customer'], IQueryBuilder::PARAM_STR_ARRAY)));
    $archContacts = array_column($q->executeQuery()->fetchAllAssociative(), null, 'name');
    $archContact = $archContacts['Synthetic archived supplier'] ?? [];
    $t->record('imported archived supplier stays inactive and the live contact stays active',
        $archTotals['contacts']['created'] === 2 && !(bool)($archContact['active'] ?? true)
        && (bool)($archContacts['Synthetic live customer']['active'] ?? false), 'inactive identity preserved');
    $q = $db->getQueryBuilder();
    $q->select('id', 'number', 'contact_id', 'kind', 'subtotal_minor', 'tax_minor', 'total_minor', 'paid_minor', 'status')
        ->from('lfi_invoices')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->like('number', $q->createNamedParameter('ARCH %')));
    $archDocs = $q->executeQuery()->fetchAllAssociative();
    $t->record('archived history never takes the number of a live document, whatever the page order',
        count($archDocs) === 1 && ($archDocs[0]['status'] ?? null) !== 'archived'
        && str_contains(json_encode($archTotals['bills']['diagnostics'], JSON_THROW_ON_ERROR), 'archived_number_shadowed'),
        json_encode([$archDocs, $archTotals['bills']['diagnostics']], JSON_THROW_ON_ERROR));
    $t->record('verified historical purchase references the archived supplier with unchanged exact totals',
        count($archDocs) === 1 && $archDocs[0]['number'] === 'ARCH PARTY BILL'
        && (int)$archDocs[0]['contact_id'] === (int)($archContact['id'] ?? -1) && $archDocs[0]['kind'] === 'bill'
        && (int)$archDocs[0]['subtotal_minor'] === 1000 && (int)$archDocs[0]['tax_minor'] === 0
        && (int)$archDocs[0]['total_minor'] === 1000 && (int)$archDocs[0]['paid_minor'] === 0
        && $archTotals['bills']['created'] === 2, 'historical reference to inactive supplier');
    $t->record('mismatched-role and missing-party purchases are withheld, never guessed',
        $archTotals['bills']['mapped'] === 2 && count($archTotals['bills']['diagnostics']) >= 2,
        json_encode($archTotals['bills']['diagnostics'], JSON_THROW_ON_ERROR));
    // The staged path carries a bill deleted in the source as archived history with its archived line only:
    // exact totals, no obligation, no outstanding amount, no source payment history.
    $q = $db->getQueryBuilder();
    $q->select('id', 'status', 'contact_id', 'total_minor', 'paid_minor')
        ->from('lfi_invoices')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->eq('number', $q->createNamedParameter('HIST DELETED BILL')));
    $histDoc = $q->executeQuery()->fetchAllAssociative();
    $histLines = $histDoc === [] ? -1 : (int)$db->executeQuery('SELECT COUNT(*) FROM `*PREFIX*lfi_invoice_lines` WHERE `invoice_id` = ?',
        [(int)$histDoc[0]['id']])->fetchOne();
    $histOrigin = $histDoc === [] ? false : $db->executeQuery('SELECT `source_deleted_at`, `obligation_id`, `outstanding_minor`'
        . ' FROM `*PREFIX*lfi_bill_origins` WHERE `invoice_id` = ?', [(int)$histDoc[0]['id']])->fetchAssociative();
    $t->record('staged archived history keeps its archived line, exact total and deletion instant, with no obligation',
        count($histDoc) === 1 && $histDoc[0]['status'] === 'archived'
        && (int)$histDoc[0]['contact_id'] === (int)($archContact['id'] ?? -1)
        && (int)$histDoc[0]['total_minor'] === 1000 && (int)$histDoc[0]['paid_minor'] === 0
        && $histLines === 1 && is_array($histOrigin) && $histOrigin['source_deleted_at'] === '2026-04-01T08:30:00Z'
        && $histOrigin['obligation_id'] === null && (int)$histOrigin['outstanding_minor'] === 0,
        json_encode([$histDoc, $histLines, $histOrigin], JSON_THROW_ON_ERROR));
    // The replay and later reads never reactivate the contact or change its count.
    $q = $db->getQueryBuilder();
    $stillInactive = $q->select('active')->from('lf_contacts')
        ->where($q->expr()->eq('id', $q->createNamedParameter((int)($archContact['id'] ?? 0), IQueryBuilder::PARAM_INT)))
        ->executeQuery()->fetchOne();
    $t->record('archived supplier is not reactivated by the historical reference', !(bool)$stillInactive, 'never reactivated');

    // Native live draft must still require an active supplier.
    $invoiceService = Server::get(\OCA\LibreFinance\Domain\Invoicing\InvoiceService::class);
    $liveLine = [['description' => 'Live', 'quantity' => 1, 'unitPriceMinor' => 1000]];
    try {
        $invoiceService->create($space, 'LIVE ARCH BILL', 'bill', (int)($archContact['id'] ?? 0),
            '2026-03-01', '2026-03-31', $liveLine, 'BR');
        $t->record('native live draft with archived supplier fails', false, 'unexpected acceptance');
    } catch (DomainException $e) {
        $t->record('native live draft with archived supplier fails', $e->getMessage() === 'contact_not_found', $e->getMessage());
    }
    // Wrong workspace: the same contact id is not visible from another workspace.
    $otherSpace = (int)$t->check('create disposable foreign workspace', $a, 'POST', '/spaces',
        ['name' => 'Synthetic foreign workspace', 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
    try {
        $invoiceService->create($otherSpace, 'FOREIGN ARCH BILL', 'bill', (int)($archContact['id'] ?? 0),
            '2026-03-01', '2026-03-31', $liveLine, 'BR');
        $t->record('contact of another workspace is rejected', false, 'unexpected acceptance');
    } catch (DomainException $e) {
        $t->record('contact of another workspace is rejected', $e->getMessage() === 'contact_not_found', $e->getMessage());
    }
    try {
        Server::get(\OCA\LibreFinance\PublicAPI\FinanceApi::class)->requireHistoricalContact(
            $otherSpace, 'librefinance_invoicing', (int)($archContact['id'] ?? 0));
        $t->record('historical reference to a contact of another workspace is rejected', false, 'unexpected acceptance');
    } catch (DomainException $e) {
        $t->record('historical reference to a contact of another workspace is rejected',
            $e->getMessage() === 'contact_not_found', $e->getMessage());
    }

    // Purchase-only payee: accepted for purchases, denied for sales, active and archived.
    $financeApi = Server::get(\OCA\LibreFinance\PublicAPI\FinanceApi::class);
    $payeeActive = (int)$t->check('create active payee contact', $a, 'POST', '/spaces/' . $space . '/contacts',
        ['name' => 'Synthetic active payee', 'kind' => 'payee'], 201)['id'];
    $payeeArchived = (int)$t->check('create payee contact to archive', $a, 'POST', '/spaces/' . $space . '/contacts',
        ['name' => 'Synthetic archived payee', 'kind' => 'payee'], 201)['id'];
    $t->check('archive the payee contact', $a, 'PUT', '/spaces/' . $space . '/contacts/' . $payeeArchived,
        ['name' => 'Synthetic archived payee', 'kind' => 'payee', 'active' => false], 200);
    $payeeOutcome = static function (callable $call): string {
        try {
            $call();
            return 'accepted';
        } catch (DomainException $e) {
            return $e->getMessage();
        }
    };
    $mod = 'librefinance_invoicing';
    $t->record('active payee is accepted for a live purchase and denied for a live sale',
        $payeeOutcome(static fn() => $financeApi->requireActiveContact($space, $mod, $payeeActive, 'bill')) === 'accepted'
        && $payeeOutcome(static fn() => $financeApi->requireActiveContact($space, $mod, $payeeActive, 'invoice')) === 'contact_not_customer',
        'active payee');
    $t->record('archived payee is rejected for live purchase and sale documents',
        $payeeOutcome(static fn() => $financeApi->requireActiveContact($space, $mod, $payeeArchived, 'bill')) === 'contact_not_found'
        && $payeeOutcome(static fn() => $financeApi->requireActiveContact($space, $mod, $payeeArchived, 'invoice')) === 'contact_not_found',
        'archived payee live');
    $t->record('active and archived payee are accepted as historical purchase parties and denied as historical customers',
        $payeeOutcome(static fn() => $financeApi->requireHistoricalContact($space, $mod, $payeeActive, 'bill')) === 'accepted'
        && $payeeOutcome(static fn() => $financeApi->requireHistoricalContact($space, $mod, $payeeArchived, 'bill')) === 'accepted'
        && $payeeOutcome(static fn() => $financeApi->requireHistoricalContact($space, $mod, $payeeActive, 'invoice')) === 'contact_not_customer'
        && $payeeOutcome(static fn() => $financeApi->requireHistoricalContact($space, $mod, $payeeArchived, 'invoice')) === 'contact_not_customer',
        'payee historical');
} finally {
    if ($stage->status($space, $archId)['state'] !== 'retained') {
        $discard = $stage->discardNext($space, $archId);
        while ($discard['state'] === 'discarding') $discard = $stage->discardNext($space, $archId);
    }
    $session->setUser($previous);
}
$t->finish();
