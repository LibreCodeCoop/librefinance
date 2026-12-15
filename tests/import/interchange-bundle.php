<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

use OCA\LibreFinance\Import\Interchange\BundleValidator;

require_once dirname(__DIR__, 2) . '/lib/Import/Source/SourceSystem.php';
require_once dirname(__DIR__, 2) . '/lib/Import/Interchange/BundleValidator.php';
require_once dirname(__DIR__, 2) . '/lib/Domain/Currency/CurrencyMetadata.php';
require_once dirname(__DIR__, 2) . '/lib/Import/Interchange/NeutralRecordLayout.php';
require_once dirname(__DIR__, 2) . '/lib/Import/Interchange/NeutralRecordLayoutValidator.php';

$dir = __DIR__ . '/fixtures/interchange-v1';
$bytes = file_get_contents($dir . '/manifest.json');
$manifest = json_decode($bytes, false, 32, JSON_THROW_ON_ERROR);
$chunks = [];
foreach ($manifest->chunks as $desc) {
    $chunks[$desc->id] = file_get_contents($dir . '/' . $desc->id . '.json');
}
$artifacts = ['evidence-a' => file_get_contents($dir . '/evidence-a.txt')];
$validator = new BundleValidator();
$checks = 0;

function encode(mixed $v): string {
    return json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS);
}
function check(string $message, bool $ok): void {
    global $checks;
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
    ++$checks;
    echo 'PASS: ', $message, PHP_EOL;
}
function reject(string $message, string $expected, callable $fn): void {
    try {
        $fn();
    } catch (DomainException $e) {
        check($message, $e->getMessage() === $expected);
        return;
    }
    throw new RuntimeException('FAILED: accepted ' . $message);
}
function copyManifest(): stdClass {
    global $bytes;
    return json_decode($bytes, false, 32, JSON_THROW_ON_ERROR);
}
function mutate(string $id, callable $change): array {
    global $chunks;
    $m = copyManifest();
    $c = $chunks;
    $v = json_decode($c[$id], false, 32, JSON_THROW_ON_ERROR);
    $change($v);
    $c[$id] = encode($v);
    foreach ($m->chunks as $desc) {
        if ($desc->id === $id) {
            $desc->sha256 = hash('sha256', $c[$id]);
            $desc->bytes = strlen($c[$id]);
        }
    }
    return [encode($m), $c];
}

$full = $validator->inspect($bytes, $chunks, $artifacts);
check('complete two-company bundle with no authority to apply', $full['status'] === 'complete'
    && $full['workspaceCount'] === 2 && $full['observedRecords'] === 7
    && !$full['applyAuthorized'] && !$full['sourceAttested'] && $full['mappingRequired']);
check('same source record ID in separate books is not a duplicate', isset(
    $full['recordIndex']['company-a/accounts/cash'], $full['recordIndex']['company-b/accounts/cash']));
check('distinct historical semantic types and archival state', $full['recordIndex']['company-a/journal_entries/entry-1']['kind'] === 'accounting_entry'
    && $full['recordIndex']['company-a/bank_statements/statement-1']['kind'] === 'bank_evidence'
    && $full['recordIndex']['company-a/obligations/bill-1']['state'] === 'archived'
    && $full['recordIndex']['company-a/fiscal_authorizations/auth-1']['kind'] === 'fiscal_authorization'
    && $full['recordIndex']['company-a/extension.custom/old-1']['state'] === 'deleted');
check('checkpoint includes all verified chunks and artifact', count($full['checkpoint']['verifiedChunks']) === 7
    && count($full['checkpoint']['verifiedArtifacts']) === 1 && $full['checkpoint']['missingChunks'] === []);
$again = $validator->inspect($bytes, array_reverse($chunks, true), $artifacts, $full['checkpoint'], $full);
check('identical replay regardless of delivery map order', $again['unchanged'] === 7 && $again['conflicts'] === 0
    && $again['recordIndex'] === $full['recordIndex']);
$partial = $chunks;
unset($partial['account-a']);
$incomplete = $validator->inspect($bytes, $partial);
check('partial transport is incomplete, not missing-parent proof', $incomplete['status'] === 'incomplete'
    && $incomplete['unverifiedReferences'] === 3 && $incomplete['recordIndex'] === []
    && $incomplete['checkpoint']['missingChunks'] === ['account-a']
    && $incomplete['checkpoint']['missingArtifacts'] === ['evidence-a']);
$resumed = $validator->inspect($bytes, $chunks, $artifacts, $incomplete['checkpoint']);
check('resumption revalidates actual bytes', $resumed === $full);
$empty = $validator->inspect($bytes, [], [], $full['checkpoint']);
check('checkpoint cannot claim absent bytes have been verified', $empty['status'] === 'incomplete'
    && $empty['observedRecords'] === 0 && count($empty['checkpoint']['missingChunks']) === 7);
reject('wrong snapshot checkpoint', 'interchange_checkpoint_mismatch',
    fn() => $validator->inspect($bytes, $chunks, $artifacts, ['manifestSha256' => str_repeat('0',64)]));
$broken = $chunks;
$broken['account-a'] = str_replace('Synthetic cash','Synthetic bank',$broken['account-a']);
reject('changed raw chunk bytes', 'interchange_content_integrity', fn() => $validator->inspect($bytes, $broken, $artifacts));
reject('changed attachment bytes', 'interchange_content_integrity', fn() => $validator->inspect($bytes, $chunks, ['evidence-a'=>'wrong']));
reject('undeclared supplied content', 'interchange_undeclared_content', fn() => $validator->inspect($bytes, $chunks + ['extra'=>'x'], $artifacts));

[$m,$c] = mutate('journal-a', fn($v) => $v->records[0]->references[0]->workspaceId = 'company-b');
reject('cross-company reference even when ID exists', 'interchange_reference_scope_mismatch', fn() => $validator->inspect($m,$c,$artifacts));
[$m,$c] = mutate('journal-a', fn($v) => $v->records[0]->references[0]->id = 'missing');
reject('missing parent with complete collection', 'interchange_missing_reference', fn() => $validator->inspect($m,$c,$artifacts));
$m = copyManifest();
$m->chunks = array_merge([$m->chunks[2]],array_slice($m->chunks,0,2),array_slice($m->chunks,3));
reject('parent must precede child in manifest order','interchange_parent_order',fn() => $validator->inspect(encode($m),$chunks,$artifacts));
[$m,$c] = mutate('journal-a', fn($v) => $v->workspaceId = 'company-b');
reject('chunk descriptor cannot be rebound','interchange_chunk_scope_mismatch',fn() => $validator->inspect($m,$c,$artifacts));
[$m,$c] = mutate('journal-a', fn($v) => $v->records[0]->kind = 'bank_evidence');
reject('bank evidence is not a posted fact','interchange_semantic_kind_mismatch',fn() => $validator->inspect($m,$c,$artifacts));
foreach ([12.34, 1234, '-0','1e3','00',str_repeat('9',39)] as $value) {
    [$m,$c] = mutate('journal-a', fn($v) => $v->records[0]->money[0]->minor = $value);
    reject('reject non-exact minor-unit representation '.get_debug_type($value), 'invalid_interchange_money',fn() => $validator->inspect($m,$c,$artifacts));
}
[$m,$c] = mutate('journal-a', fn($v) => $v->records[0]->money[0]->scale = 10);
reject('unsupported precision','invalid_interchange_money',fn() => $validator->inspect($m,$c,$artifacts));
[$m,$c] = mutate('journal-a', fn($v) => $v->records[0]->updatedAt = '2025-02-30T00:00:00Z');
reject('invalid calendar date','invalid_interchange_record',fn() => $validator->inspect($m,$c,$artifacts));
[$m,$c] = mutate('journal-a', fn($v) => $v->records[0]->updatedAt = "2025-01-02T00:00:0\0Z");
reject('invalid timestamp control character','invalid_interchange_record',fn() => $validator->inspect($m,$c,$artifacts));
[$m,$c] = mutate('journal-a', fn($v) => $v->records[0]->updatedAt = '2025-03-01T00:00:00Z');
reject('record newer than snapshot','invalid_interchange_record',fn() => $validator->inspect($m,$c,$artifacts));
[$m,$c] = mutate('journal-a', fn($v) => $v->records[0]->fields->api_key = 'synthetic');
reject('credential-shaped field is rejected without echoing value','invalid_interchange_fields',fn() => $validator->inspect($m,$c,$artifacts));
$m = copyManifest();
$m->artifacts[0]->workspaceId = 'company-b';
reject('cross-company artifact','interchange_artifact_scope_mismatch',fn() => $validator->inspect(encode($m),$chunks,$artifacts));
$m = copyManifest();
$m->workspaces[0]->resources[0]->count = 2;
reject('manifest count does not match declared chunks','interchange_resource_count_mismatch',fn() => $validator->inspect(encode($m),$chunks,$artifacts));
$m = copyManifest();
$m->workspaces[0]->resources[0]->status = 'access_denied';
$m->workspaces[0]->resources[0]->count = null;
$unknown = $validator->inspect(encode($m),$chunks,$artifacts);
check('unknown collection does not imply completeness even with bytes', $unknown['status']==='incomplete');
$m = copyManifest();
$m->format = 'librefinance.interchange.v2';
reject('unsupported version rejected with actionable code','unsupported_interchange_format',fn() => $validator->inspect(encode($m),[]));
reject('duplicate JSON keys do not normalize silently','invalid_interchange_encoding',
    fn() => $validator->inspect(str_replace('"snapshotId":','"snapshotId":"other","snapshotId":',$bytes),[]));
[$m,$c] = mutate('journal-a', fn($v) => $v->records[0]->money[0]->minor = '123');
$changed = $validator->inspect($m,$c,$artifacts,null,$full);
check('content change without version increase is a conflict, not overwrite', $changed['conflicts'] === 1
    && $changed['unchanged'] === 6 && !$changed['applyAuthorized']);
$m = copyManifest();
$newArtifact = 'New synthetic evidence';
$m->artifacts[0]->bytes = strlen($newArtifact);
$m->artifacts[0]->sha256 = hash('sha256',$newArtifact);
$changed = $validator->inspect(encode($m),$chunks,['evidence-a'=>$newArtifact],null,$full);
check('attachment-only change is a record conflict',$changed['conflicts'] === 1 && $changed['unchanged'] === 6);
$m = copyManifest();
$m->source->instanceId = 'other-instance';
reject('previous index belongs to another source instance','interchange_previous_scope_mismatch',fn() => $validator->inspect(encode($m),$chunks,$artifacts,null,$full));
$previous = $full;
$previous['recordIndex']['company-a/accounts/other'] = $previous['recordIndex']['company-a/accounts/cash'];
reject('previous index cannot forge identity','invalid_interchange_previous_index',fn() => $validator->inspect($bytes,$chunks,$artifacts,null,$previous));
$m = copyManifest();
$m->chunks[] = clone $m->chunks[0];
reject('duplicate chunk declaration','invalid_interchange_chunk_descriptor',fn() => $validator->inspect(encode($m),$chunks,$artifacts));
[$mBytes,$c] = mutate('account-a', function($v) { $v->records[] = clone $v->records[0]; });
$m = json_decode($mBytes);
$m->chunks[0]->count = 2;
$m->workspaces[0]->resources[0]->count = 2;
reject('duplicate record within workspace and resource','interchange_duplicate_identity',fn() => $validator->inspect(encode($m),$c,$artifacts));
$m = copyManifest();
$m->workspaces[0]->resources[0]->count = 0;
$m->workspaces[0]->resources[0]->status = 'empty';
unset($m->chunks[0]);$m->chunks = array_values($m->chunks);
$changed = $chunks;unset($changed['account-a']);
reject('empty parent collection cannot hide references','interchange_missing_reference',fn() => $validator->inspect(encode($m),$changed,$artifacts));

// Neutral record layouts: independent synthetic bundles, never produced by a converter.
// Hand-calculated: bill-1 lines 2x4000-500=7500 and 1x2500=2500, subtotal 10000, tax 1000, total 11000.
$layoutOption = ['limit' => 100];
$lrec = function (string $id, string $kind, string $layout, array $fields, array $money = [], array $refs = []): array {
    return ['id'=>$id,'version'=>'1','kind'=>$kind,'state'=>'active','createdAt'=>null,'updatedAt'=>null,
        'money'=>$money,'references'=>$refs,'artifacts'=>[],'fields'=>(object)(['layout'=>$layout] + $fields)];
};
$lm = fn(string $role, string $minor, string $cur = 'BRL', int $scale = 2): array =>
    ['role'=>$role,'minor'=>$minor,'currency'=>$cur,'scale'=>$scale];
$lref = fn(string $w, string $res, string $id, string $role, string $type = 'reference'): array =>
    ['workspaceId'=>$w,'resource'=>$res,'id'=>$id,'role'=>$role,'type'=>$type];
$layoutSource = function (?callable $mutate = null) use ($lrec, $lm, $lref): array {
    $bill = fn(string $w, string $id, string $cur, int $scale, array $amounts): array => $lrec($id, 'commercial_document',
        'librefinance.neutral.bill.v1', ['number'=>strtoupper($id),'issue_on'=>'2024-03-01','due_on'=>'2024-03-31',
            'status'=>'partial','country'=>'BR'],
        array_map(fn($role, $minor) => $lm($role, $minor, $cur, $scale), array_keys($amounts), array_values($amounts)),
        [$lref($w,'contacts','sup','supplier')]);
    $line = fn(string $w, string $id, string $billId, string $qty, string $unit, string $discount, string $cur, int $scale, bool $tax): array =>
        $lrec($id, 'commercial_document', 'librefinance.neutral.bill_line.v1',
            ['description'=>'Line '.$id,'quantity'=>$qty,'tax_evidence'=>$tax ? 'rules' : 'none'],
            [$lm('unit_price',$unit,$cur,$scale),$lm('discount',$discount,$cur,$scale)],
            array_merge([$lref($w,'bills',$billId,'bill','parent')], $tax ? [$lref($w,'tax_rules','iss','tax_rule')] : []));
    $source = [
        'A' => [
            'contacts' => [$lrec('sup','master_data','librefinance.neutral.contact.v1',['name'=>'Supplier A','contact_kind'=>'vendor'])],
            'tax_rules' => [$lrec('iss','master_data','librefinance.neutral.tax_rule.v1',['code'=>'ISS-SP','label'=>'Synthetic ISS',
                'country'=>'BR','tax_kind'=>'sales','rate_bps'=>1000,'inclusive'=>false,'valid_from'=>'2020-01-01','source_ref'=>'evidence-1'])],
            'bills' => [$bill('A','bill-1','BRL',2,['total'=>'11000','subtotal'=>'10000','tax'=>'1000','paid'=>'4000'])],
            'bill_lines' => [$line('A','line-1','bill-1','2','4000','500','BRL',2,true),
                $line('A','line-2','bill-1','1','2500','0','BRL',2,true)],
        ],
        'B' => [
            'contacts' => [$lrec('sup','master_data','librefinance.neutral.contact.v1',['name'=>'Supplier B','contact_kind'=>'vendor'])],
            'bills' => [$bill('B','bill-k','KWD',3,['total'=>'2500','subtotal'=>'2500','tax'=>'0','paid'=>'0'])],
            'bill_lines' => [$line('B','line-k','bill-k','2','1250','0','KWD',3,false)],
        ],
    ];
    if ($mutate !== null) $mutate($source);
    return $source;
};
$layoutBundle = function (array $source, int $per = 250, ?array $drop = null): array {
    $man = ['format'=>BundleValidator::FORMAT,'source'=>['system'=>'synthetic','instanceId'=>'layout-example','version'=>'1'],
        'snapshotId'=>'s1','cutoff'=>'2025-02-01T00:00:00Z','workspaces'=>[],'chunks'=>[],'artifacts'=>[]];
    $c = [];
    foreach ($source as $w => $byResource) {
        $declared = [];
        foreach ($byResource as $name => $rows) {
            $declared[] = ['resource'=>$name,'status'=>'complete','count'=>count($rows)];
            foreach (array_chunk($rows, $per) as $part) {
                $id = 'k-' . count($c);
                $bytes = encode(['format'=>BundleValidator::CHUNK_FORMAT,'id'=>$id,'workspaceId'=>$w,'resource'=>$name,'records'=>$part]);
                $man['chunks'][] = ['id'=>$id,'workspaceId'=>$w,'resource'=>$name,'count'=>count($part),
                    'bytes'=>strlen($bytes),'sha256'=>hash('sha256',$bytes)];
                if ($drop === null || $drop !== [$w, $name]) $c[$id] = $bytes;
                else $c[$id] = null;
            }
        }
        $man['workspaces'][] = ['id'=>$w,'resources'=>$declared];
    }
    return [encode($man), array_filter($c, fn($v) => $v !== null)];
};
$layoutRun = function (array $source, int $per = 250, ?array $drop = null) use ($layoutBundle, $validator, $layoutOption): array {
    [$mb, $cb] = $layoutBundle($source, $per, $drop);
    return $validator->inspect($mb, $cb, [], null, null, $layoutOption);
};
$litem = function (array $r, string $key): array {
    foreach ($r['records']['items'] as $i) if ($i['key'] === $key) return $i;
    throw new RuntimeException('FAILED: missing ' . $key);
};
$good = $layoutRun($layoutSource());
check('multi-company catalog and bills all qualify, no apply authority', $good['status']==='complete'
    && $good['records']['total']===8 && $good['records']['qualifiedRecords']===8
    && !$good['records']['applyAuthorized'] && !$good['records']['sourceAttested']);
$billMoney = array_column($litem($good,'A/bills/bill-1')['values']['money'], 'minor', 'role');
check('exact independently calculated bill money', $billMoney === ['paid'=>'4000','subtotal'=>'10000','tax'=>'1000','total'=>'11000']
    && 7500 + 2500 === 10000 && 10000 + 1000 === 11000);
check('same company-local IDs and KWD scale 3 stay separate', $litem($good,'B/bills/bill-k')['values']['money'][0]['scale'] === 3
    && $litem($good,'A/contacts/sup')['values']['name'] === 'Supplier A'
    && $litem($good,'B/contacts/sup')['values']['name'] === 'Supplier B');
[$lm1, $lc1] = $layoutBundle($layoutSource());
$plain = $validator->inspect($lm1, $lc1);
$optioned = $validator->inspect($lm1, $lc1, [], null, null, $layoutOption);
unset($optioned['records']);
check('default inspect response is unchanged by the opt-in option', !isset($plain['records']) && $plain === $optioned);
$split = $layoutRun($layoutSource(), 1);
check('equivalent repartition gives identical records and hashes', $split['records'] === $good['records']
    && $split['recordIndex'] === $good['recordIndex']);
$gaps = $layoutRun($layoutSource(function (&$s) {
    unset($s['A']['bill_lines'][0]['fields']->quantity, $s['A']['bill_lines'][1]['fields']->tax_evidence,
        $s['A']['bills'][0]['fields']->status);
    $s['A']['bills'][0]['money'] = array_values(array_filter($s['A']['bills'][0]['money'], fn($m) => $m['role'] !== 'paid'));
}));
check('missing quantity, tax, status and payment evidence is unqualified, never inferred',
    $litem($gaps,'A/bill_lines/line-1')['reasons'] === ['field_missing:quantity']
    && $litem($gaps,'A/bill_lines/line-2')['reasons'] === ['field_missing:tax_evidence']
    && $litem($gaps,'A/bills/bill-1')['reasons'] === ['field_missing:status','line_unqualified','money_missing:paid']
    && $gaps['status'] === 'complete');
$wrong = $layoutRun($layoutSource(function (&$s) use ($lm, $lref) {
    $s['A']['bill_lines'][0]['money'] = [$lm('unit_price','4000','USD'), $lm('discount','500','USD')];
    $s['A']['bills'][0]['references'] = [$lref('A','tax_rules','iss','supplier')];
}));
check('wrong currency and wrong reference are unqualified',
    $litem($wrong,'A/bill_lines/line-1')['reasons'] === ['currency_mismatch_parent']
    && $litem($wrong,'A/bills/bill-1')['reasons'] === ['line_unqualified','reference_invalid:supplier']);
$missingLines = $layoutRun($layoutSource(), 1, ['A','bill_lines']);
check('missing chunks are reported by collection, independent of partition',
    $missingLines['status'] === 'incomplete' && $litem($missingLines,'A/bills/bill-1')['reasons'] === ['lines_unavailable']
    && $missingLines['records']['diagnostics']['unavailableCollections']
        === [['workspaceId'=>'A','resource'=>'bill_lines','status'=>'chunks_missing']]
    && $missingLines['records'] === $layoutRun($layoutSource(), 250, ['A','bill_lines'])['records']);
$legacy = $layoutRun($layoutSource(function (&$s) {
    unset($s['A']['contacts'][0]['fields']->layout);
    $s['B']['taxes'] = [['id'=>'inv','version'=>'1','kind'=>'commercial_document','state'=>'active','createdAt'=>null,
        'updatedAt'=>null,'money'=>[],'references'=>[],'artifacts'=>[],'fields'=>(object)['note'=>'synthetic']]];
    $s['B']['invoices'] = [['id'=>'inv-legacy','version'=>'1','kind'=>'commercial_document','state'=>'active','createdAt'=>null,
        'updatedAt'=>null,'money'=>[],'references'=>[],'artifacts'=>[],'fields'=>(object)['note'=>'synthetic']]];
}));
check('legacy and unsupported-layout records stay valid transport but unqualified', $legacy['status'] === 'complete'
    && $litem($legacy,'A/contacts/sup')['reasons'] === ['layout_missing']
    && $litem($legacy,'B/taxes/inv')['reasons'] === ['layout_unsupported_resource']
    && !$litem($legacy,'B/invoices/inv-legacy')['qualified']
    && in_array('layout_missing', $litem($legacy,'B/invoices/inv-legacy')['reasons'], true)
    && $litem($legacy,'B/invoices/inv-legacy')['layout'] === 'librefinance.neutral.invoice.v1'
    && $legacy['records']['diagnostics']['unsupportedLayouts'] === [['workspaceId'=>'B','resource'=>'taxes','records'=>1]]);
[$cm, $cc] = $layoutBundle($layoutSource());
$cc['k-0'] = str_replace('Supplier A', 'Supplier X', $cc['k-0']);
reject('corrupt chunk keeps the existing integrity error with the option', 'interchange_content_integrity',
    fn() => $validator->inspect($cm, $cc, [], null, null, $layoutOption));
reject('record option is bounded', 'invalid_interchange_records_option',
    fn() => $validator->inspect($lm1, $lc1, [], null, null, ['limit' => 101]));

// Verified record index (#369): full fields and money only for hash-verified chunks,
// returned only by the explicit inspectVerified() entry point.
$vFull = $validator->inspectVerified($bytes, $chunks, $artifacts);
$vIncomplete = $validator->inspectVerified($bytes, $partial);
$vEmpty = $validator->inspectVerified($bytes, [], []);
$vAgain = $validator->inspectVerified($bytes, array_reverse($chunks, true), $artifacts);
check('verified index carries every verified record with money, references and fields',
    count($vFull['verifiedRecords']) === 7
    && array_keys($vFull['verifiedRecords']) === array_keys($full['recordIndex'])
    && isset($vFull['verifiedRecords']['company-a/accounts/cash']['fields'], $vFull['verifiedRecords']['company-a/accounts/cash']['money'],
        $vFull['verifiedRecords']['company-a/accounts/cash']['references'])
    && $vFull['verifiedRecords']['company-a/accounts/cash']['sha256'] === $full['recordIndex']['company-a/accounts/cash']['sha256']);
check('verified index withholds records of an unverified chunk',
    !isset($vIncomplete['verifiedRecords']['company-a/accounts/cash'])
    && count($vIncomplete['verifiedRecords']) < count($vFull['verifiedRecords'])
    && $vIncomplete['recordIndex'] === []);
check('verified index is empty when no chunk bytes were supplied', $vEmpty['verifiedRecords'] === []);
check('verified index is independent of delivery order',
    $vAgain['verifiedRecords'] === $vFull['verifiedRecords']);
check('default and paged inspections never carry the full verified index',
    !array_key_exists('verifiedRecords', $full) && !array_key_exists('verifiedRecords', $incomplete)
    && !array_key_exists('verifiedRecords', $validator->inspect($lm1, $lc1, [], null, null, ['limit' => 1]))
    && count($validator->inspect($lm1, $lc1, [], null, null, ['limit' => 1])['records']['items']) === 1);
// Staged capture: page verification has no total-record or total-byte budget.
// Global identity and relationship verification still belongs to the sealed snapshot.
$streamCount = 0;
$streamBytes = 0;
$streamDigest = hash_init('sha256');
$expectedDigest = hash_init('sha256');
$streamWorkspace = 'stream-company';
for ($start = 1; $start <= 11200; $start += 100) {
    $streamRecords = [];
    for ($n = $start; $n < $start + 100; ++$n) {
        $id = 'contact-' . $n;
        hash_update($expectedDigest, $id . "\n");
        $streamRecords[] = [
            'id' => $id, 'version' => 'v1', 'kind' => 'master_data', 'state' => 'active',
            'createdAt' => null, 'updatedAt' => null, 'money' => [], 'references' => [], 'artifacts' => [],
            'fields' => ['name' => 'Synthetic ' . $n, 'note' => str_repeat('x', 900)],
        ];
    }
    $pageId = 'page-' . $start;
    $page = encode(['format' => BundleValidator::CHUNK_FORMAT, 'id' => $pageId,
        'workspaceId' => $streamWorkspace, 'resource' => 'contacts', 'records' => $streamRecords]);
    $descriptor = ['id' => $pageId, 'workspaceId' => $streamWorkspace, 'resource' => 'contacts',
        'count' => 100, 'bytes' => strlen($page), 'sha256' => hash('sha256', $page)];
    $verified = $validator->verifyChunk($page, $descriptor, $manifest->cutoff);
    foreach ($verified as $record) {
        hash_update($streamDigest, $record->id . "\n");
        ++$streamCount;
    }
    $streamBytes += strlen($page);
}
check('bounded chunk verification traverses >10000 records and >8 MiB without whole-bundle buffering',
    $streamCount === 11200 && $streamBytes > 8388608
    && hash_final($streamDigest) === hash_final($expectedDigest));
reject('staged page refuses changed bytes', 'interchange_content_integrity',
    fn() => $validator->verifyChunk(str_replace('Synthetic', 'Corrupted', $page), $descriptor, $manifest->cutoff));
reject('staged page refuses forged descriptor scope', 'interchange_chunk_scope_mismatch',
    fn() => $validator->verifyChunk($page, array_replace($descriptor, ['workspaceId' => 'wrong-company']), $manifest->cutoff));
reject('staged page refuses a forged cutoff', 'invalid_interchange_source',
    fn() => $validator->verifyChunk($page, $descriptor, 'not-a-cutoff'));
$badPage = json_decode($page, false, 32, JSON_THROW_ON_ERROR);
$badPage->records[1]->id = $badPage->records[0]->id;
$badText = encode($badPage);
reject('staged page refuses duplicate identity within a page', 'interchange_duplicate_identity',
    fn() => $validator->verifyChunk($badText, array_replace($descriptor,
        ['bytes' => strlen($badText), 'sha256' => hash('sha256', $badText)]), $manifest->cutoff));
$badPage = json_decode($page, false, 32, JSON_THROW_ON_ERROR);
$badPage->records[0]->references = [(object)['workspaceId' => 'wrong-company', 'resource' => 'contacts',
    'id' => 'other', 'role' => 'contact', 'type' => 'reference']];
$badText = encode($badPage);
reject('staged page rejects cross-workspace reference', 'interchange_reference_scope_mismatch',
    fn() => $validator->verifyChunk($badText, array_replace($descriptor,
        ['bytes' => strlen($badText), 'sha256' => hash('sha256', $badText)]), $manifest->cutoff));
$badPage = json_decode($page, false, 32, JSON_THROW_ON_ERROR);
$badPage->records[0]->references = [(object)['workspaceId' => $streamWorkspace, 'resource' => 'contacts',
    'id' => $badPage->records[0]->id, 'role' => 'parent', 'type' => 'parent']];
$badText = encode($badPage);
reject('staged page refuses self-parent', 'interchange_parent_order',
    fn() => $validator->verifyChunk($badText, array_replace($descriptor,
        ['bytes' => strlen($badText), 'sha256' => hash('sha256', $badText)]), $manifest->cutoff));

// Vendor-specific conversion coverage lives in the optional adapter app's own tests.
echo "ALL CHECKS PASSED: $checks\n";
