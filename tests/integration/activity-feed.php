<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Runs inside the basic suite (required by journal-reversal.php) with the
// shared harness, or standalone with its own harness and completion marker.
$standalone = !(($t ?? null) instanceof TestHarness);
$harness = $standalone ? new TestHarness() : $t;
(static function (TestHarness $t): void {
$a = 'lfmaintestA'; $b = 'lfmaintestB';
$nonce = bin2hex(random_bytes(5));
$space = $t->check('create isolated activity test space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic money activity ' . $nonce, 'kind' => 'personal', 'currency' => 'BRL'], 201);
$base = '/spaces/' . (int)$space['id'];
$t->check('new workspace has empty activity', $a, 'GET', $base.'/activity', null, 200,
    static fn(array $v): bool => ($v['items'] ?? null) === [] && ($v['nextCursor'] ?? null) === null);
$t->check('unauthorized reader cannot see activity', $b, 'GET', $base.'/activity', null, 404);
foreach (['state=DELETED', 'direction=income;drop', 'accountId=-1',
    'cursor=2026-02-30:3:1', 'cursor=2026-11-20:2:0',
    'from=2026-02-30', 'through=0000-01-01', 'from=2026-11-24&through=2026-11-23',
    'search='.str_repeat('a',121)] as $invalid) {
    $t->check('invalid query rejected '.$invalid[0], $a, 'GET',
        $base.'/activity?'.$invalid, null, 422);
}
$accounts = $t->check('read default chart', $a, 'GET', $base.'/accounts', null, 200);
$chart = [];
foreach ($accounts['accounts'] as $account) $chart[$account['code']] = (int)$account['id'];
$bank = $chart['1000']; $income = $chart['4000']; $expense = $chart['5000'];
$planned = $t->check('create expected income', $a, 'POST', $base.'/obligations',
    ['kind'=>'receivable','description'=>'Scheduled rental payment '.$nonce,
     'reference'=>'ACT-'.$nonce, 'amountMinor'=>15000,
     'issuedOn'=>'2026-11-15','dueOn'=>'2026-11-23'],201);
$category = $t->check('create category of the actual expense', $a, 'POST', $base.'/categories',
    ['code'=>'ACT_'.strtoupper($nonce),'name'=>'Synthetic energy','kind'=>'expense','accountId'=>$expense],201);
$posted = $t->check('create actual expense', $a, 'POST', $base.'/journals',
    ['categoryId'=>(int)$category['id'], 'debitId'=>$expense, 'creditId'=>$bank, 'amountMinor'=>2340,
     'date'=>'2026-11-20','memo'=>'Actual electricity expense '.$nonce,
     'externalKey'=>'activity:expense:'.$nonce],201);
$import = $t->check('import independent bank evidence', $a, 'POST',
    $base.'/imports',
    ['bankAccountId'=>$bank,
     'csv'=>"id,date,amount,description\n"
       . "act-$nonce,2026-11-21,-23.40,Unmatched electricity statement $nonce\n"],201);
$read = $t->check('activity has three distinct source records', $a, 'GET',
    $base.'/activity?search='.$nonce, null, 200,
    static fn(array $v):bool=>count($v['items']??[])===3
        && ($v['items'][0]['state']??null)==='planned'
        && ($v['items'][1]['state']??null)==='pending'
        && ($v['items'][2]['state']??null)==='posted');
$map = [];
foreach($read['items'] as $row) $map[$row['source']]=$row;
$t->record('only journal affects booked cash', $map['journal']['countsAsCash'] === true
        && $map['journal']['amountMinor'] === -2340
        && $map['statement']['countsAsCash'] === false
        && $map['statement']['amountMinor'] === -2340
        && $map['obligation']['countsAsCash'] === false
        && $map['obligation']['amountMinor'] === 15000,
    'cash != imported evidence != future due');
// Native OpenAPI contract (#184): source-specific optional fields and
// nullable links keep exactly the documented types.
$t->record('activity items carry the category of the movement',
    $map['journal']['categoryId'] === (int)$category['id'] && $map['obligation']['categoryId'] === null
        && $map['statement']['categoryId'] === null, 'categorised journal, plain obligation and statement', $map);
$t->record('activity item scalar types match the documented contract',
    is_int($map['journal']['sourceId']) && $map['journal']['accountId'] === $bank
        && $map['journal']['obligationId'] === null && $map['journal']['invoiceId'] === null
        && $map['journal']['reversal'] === false
        && !array_key_exists('totalMinor', $map['journal'])
        && is_int($map['obligation']['obligationId']) && $map['obligation']['accountId'] === null
        && $map['obligation']['invoiceId'] === null && $map['obligation']['totalMinor'] === 15000
        && $map['obligation']['paidMinor'] === 0 && is_string($map['obligation']['reference'])
        && !array_key_exists('reversal', $map['obligation'])
        && $map['statement']['accountId'] === $bank && $map['statement']['obligationId'] === null
        && !array_key_exists('reference', $map['statement']),
    'journal, obligation and statement items', $map);
// Movement details: one journal by id, same shape as the journal list item.
$t->check('movement detail reads the posted journal with both postings', $a, 'GET',
    $base.'/journals/'.$map['journal']['sourceId'], null, 200,
    static fn(array $v): bool => ($v['id'] ?? null) === $map['journal']['sourceId']
        && ($v['memo'] ?? null) === 'Actual electricity expense '.$nonce
        && ($v['effective_on'] ?? null) === '2026-11-20'
        && is_int($v['created_at'] ?? null)
        && array_key_exists('reversed_journal_id', $v) && $v['reversed_journal_id'] === null
        && array_key_exists('notes_md', $v) && array_key_exists('custom_fields', $v)
        && count($v['postings'] ?? []) === 2
        && in_array(['accountId' => $bank, 'amountMinor' => -2340], $v['postings'], true)
        && in_array(['accountId' => $expense, 'amountMinor' => 2340], $v['postings'], true));
$t->check('movement detail of an unknown journal is not found', $a, 'GET',
    $base.'/journals/999999999', null, 404);
$t->check('movement detail is not visible to another user', $b, 'GET',
    $base.'/journals/'.$map['journal']['sourceId'], null, 404);
$other = $t->check('create second activity workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic activity isolation ' . $nonce, 'kind' => 'personal', 'currency' => 'BRL'], 201);
$t->check('journal of another workspace is not found through this one', $a, 'GET',
    '/spaces/' . (int)$other['id'] . '/journals/' . $map['journal']['sourceId'], null, 404);
// Classify a posted movement: only its category changes, never the posting.
$journalPath = $base.'/journals/'.$map['journal']['sourceId'];
$newCategory = static fn(string $suffix, string $kind, int $account, ?int $parent = null): array => $t->check(
    'create category '.$suffix, $a, 'POST', $base.'/categories', ['code'=>$suffix.'_'.strtoupper($nonce),
        'name'=>'Synthetic '.$suffix,'kind'=>$kind,'accountId'=>$account]+($parent===null?[]:['parentId'=>$parent]),201);
$production = $newCategory('PROD', 'expense', $expense);
$sales = $newCategory('SALES', 'income', $income);
$group = $newCategory('GROUP', 'expense', $expense);
$newCategory('CHILD', 'expense', $expense, (int)$group['id']);
$otherExpense = $t->check('create another expense account', $a, 'POST', $base.'/accounts',
    ['code'=>'5'.random_int(1000,9999),'name'=>'Synthetic other expense','class'=>'expense'],201);
$elsewhere = $newCategory('ELSE', 'expense', (int)$otherExpense['id']);
$t->check('classify a posted movement', $a, 'PUT', $journalPath.'/category',
    ['categoryId'=>(int)$production['id']], 200,
    static fn(array $v): bool => $v === ['id'=>$map['journal']['sourceId'],'category_id'=>(int)$production['id']]);
$t->check('the classified movement keeps its postings', $a, 'GET', $journalPath, null, 200,
    static fn(array $v): bool => ($v['category_id'] ?? null) === (int)$production['id']
        && in_array(['accountId' => $bank, 'amountMinor' => -2340], $v['postings'], true)
        && in_array(['accountId' => $expense, 'amountMinor' => 2340], $v['postings'], true));
$t->check('the category filter finds the reclassified movement', $a, 'GET',
    $base.'/activity?categoryId='.(int)$production['id'].'&search='.$nonce, null, 200,
    static fn(array $v): bool => array_column($v['items'] ?? [], 'sourceId') === [$map['journal']['sourceId']]);
$refused = static fn(string $code): \Closure => static fn(array $v): bool => ($v['error'] ?? null) === $code;
$t->check('a category of the other direction is refused', $a, 'PUT', $journalPath.'/category',
    ['categoryId'=>(int)$sales['id']], 422, $refused('category_kind_mismatch'));
$t->check('a category with subcategories is refused', $a, 'PUT', $journalPath.'/category',
    ['categoryId'=>(int)$group['id']], 422, $refused('category_not_leaf'));
$t->check('a category of another ledger account is refused', $a, 'PUT', $journalPath.'/category',
    ['categoryId'=>(int)$elsewhere['id']], 422, $refused('category_account_mismatch'));
$t->check('an unknown category is refused', $a, 'PUT', $journalPath.'/category',
    ['categoryId'=>999999999], 404, $refused('category_not_found'));
$t->check('a missing category key is not a clear', $a, 'PUT', $journalPath.'/category',
    [], 422, $refused('invalid_category'));
$t->check('another user cannot classify the movement', $b, 'PUT', $journalPath.'/category',
    ['categoryId'=>(int)$production['id']], 404);
$t->check('a movement of another workspace is not classified', $a, 'PUT',
    '/spaces/'.(int)$other['id'].'/journals/'.$map['journal']['sourceId'].'/category', ['categoryId'=>null], 404);
$t->check('refused changes kept the category', $a, 'GET', $journalPath, null, 200,
    static fn(array $v): bool => ($v['category_id'] ?? null) === (int)$production['id']);
$t->check('restore the category of the actual expense', $a, 'PUT', $journalPath.'/category',
    ['categoryId'=>(int)$category['id']], 200);
$t->check('account of another workspace never leaks activity', $a, 'GET',
    '/spaces/' . (int)$other['id'] . '/activity?accountId=' . $bank, null, 200,
    static fn(array $v): bool => ($v['items'] ?? null) === [] && array_key_exists('nextCursor', $v) && $v['nextCursor'] === null);
$t->check('bank filter excludes unassigned future obligations', $a,'GET',
    $base.'/activity?accountId='.$bank.'&search='.$nonce,null,200,
    static fn(array $v):bool=>count($v['items']??[])===2
        && !in_array('obligation',array_column($v['items'],'source'),true));
$t->check('realised filter does not include bank evidence', $a,'GET',
    $base.'/activity?state=posted&search='.$nonce,null,200,
    static fn(array $v):bool=>count($v['items']??[])===1
        && ($v['items'][0]['source']??null)==='journal');
$t->check('income filter does not include expense', $a,'GET',
    $base.'/activity?direction=in&search='.$nonce,null,200,
    static fn(array $v):bool=>count($v['items']??[])===1
        && ($v['items'][0]['source']??null)==='obligation');
// Category (with subcategories), contact and amount filters. Their records use
// their own tag and late-November dates so the nonce and period checks below keep their counts.
$tag = bin2hex(random_bytes(5));
$parentCategory = $t->check('create parent expense category', $a, 'POST', $base.'/categories',
    ['code'=>'ACTP_'.$tag,'name'=>'Utilities','kind'=>'expense','accountId'=>$expense], 201);
$childCategory = $t->check('create child expense category', $a, 'POST', $base.'/categories',
    ['code'=>'ACTC_'.$tag,'name'=>'Power','kind'=>'expense','parentId'=>(int)$parentCategory['id']], 201);
$t->check('create categorized expense', $a, 'POST', $base.'/journals',
    ['debitId'=>$expense, 'creditId'=>$bank, 'amountMinor'=>9900,
     'date'=>'2026-11-26','memo'=>'Categorized power bill '.$tag,
     'externalKey'=>'activity:category:'.$tag,'categoryId'=>(int)$childCategory['id']],201);
$t->check('parent category filter includes subcategory movements', $a, 'GET',
    $base.'/activity?search='.$tag.'&categoryId='.(int)$parentCategory['id'], null, 200,
    static fn(array $v): bool => array_column($v['items'], 'description') === ['Categorized power bill '.$tag]);
$t->check('category filter leaves out uncategorized statement lines', $a, 'GET',
    $base.'/activity?search='.$tag.'&categoryId='.(int)$childCategory['id'], null, 200,
    static fn(array $v): bool => array_column($v['items'], 'source') === ['journal']);
$t->check('unknown category matches nothing', $a, 'GET',
    $base.'/activity?search='.$tag.'&categoryId=999999999', null, 200,
    static fn(array $v): bool => $v['items'] === []);
$supplier = $t->check('create activity supplier', $a, 'POST', $base.'/contacts',
    ['name'=>'Synthetic landlord '.$tag,'kind'=>'vendor'], 201);
$t->check('create planned payment to supplier', $a, 'POST', $base.'/obligations',
    ['kind'=>'payable','description'=>'Rent to landlord '.$tag,
     'reference'=>'RENT-'.$tag,'amountMinor'=>50000,
     'issuedOn'=>'2026-11-15','dueOn'=>'2026-11-27','contactId'=>(int)$supplier['id']],201);
$t->check('contact filter returns only that contact', $a, 'GET',
    $base.'/activity?search='.$tag.'&contactId='.(int)$supplier['id'], null, 200,
    static fn(array $v): bool => array_column($v['items'], 'description') === ['Rent to landlord '.$tag]);
$t->check('amount range compares magnitudes of every source', $a, 'GET',
    $base.'/activity?search='.$nonce.'&amountMin=2000&amountMax=2500', null, 200,
    static fn(array $v): bool => array_column($v['items'], 'source') === ['statement', 'journal']
        && array_unique(array_column($v['items'], 'amountMinor')) === [-2340]);
$t->check('minimum amount alone', $a, 'GET',
    $base.'/activity?search='.$nonce.'&amountMin=15000', null, 200,
    static fn(array $v): bool => array_column($v['items'], 'amountMinor') === [15000]);
$t->check('maximum amount alone', $a, 'GET',
    $base.'/activity?search='.$tag.'&amountMax=10000', null, 200,
    static fn(array $v): bool => array_column($v['items'], 'amountMinor') === [-9900]);
$t->check('contact "is not" leaves out that contact and keeps the rest', $a, 'GET',
    $base.'/activity?search='.$tag.'&exclude=contact&contactId='.(int)$supplier['id'], null, 200,
    static fn(array $v): bool => !in_array('Rent to landlord '.$tag, array_column($v['items'], 'description'), true)
        && in_array('Categorized power bill '.$tag, array_column($v['items'], 'description'), true));
$t->check('category "is not" keeps uncategorized items', $a, 'GET',
    $base.'/activity?search='.$tag.'&exclude=category&categoryId='.(int)$parentCategory['id'], null, 200,
    static fn(array $v): bool => !in_array('Categorized power bill '.$tag, array_column($v['items'], 'description'), true)
        && in_array('Rent to landlord '.$tag, array_column($v['items'], 'description'), true));
$t->check('amount "different from" leaves out that exact amount', $a, 'GET',
    $base.'/activity?search='.$nonce.'&exclude=amount&amountMin=2340&amountMax=2340', null, 200,
    static fn(array $v): bool => array_column($v['items'], 'amountMinor') === [15000]);
foreach (['categoryId=-1', 'contactId=-1', 'amountMin=-1', 'amountMin=500&amountMax=100', 'exclude=state'] as $invalid) {
    $t->check('invalid extra filter rejected '.$invalid, $a, 'GET',
        $base.'/activity?'.$invalid, null, 422);
}
$t->check('extra filters cannot grant workspace access', $b, 'GET',
    $base.'/activity?contactId='.(int)$supplier['id'], null, 404);
$t->check('other spaces cannot leak through bank id', $b, 'GET',
    $base.'/activity?accountId='.$bank, null, 404);
for($i=0;$i<55;$i++){
    $t->check('create paginated obligation '.$i, $a,'POST',$base.'/obligations',
      ['kind'=>'payable','description'=>'Future batch '.$nonce.' '.$i,
       'reference'=>'BATCH-'.$nonce.'-'.$i, 'amountMinor'=>1000+$i,
       'issuedOn'=>'2026-11-15', 'dueOn'=>'2026-12-01'],201);
}
$periodPath = $base.'/activity?search='.$nonce.'&from=2026-11-20&through=2026-11-23';
$t->check('period filters all three source dates before pagination', $a, 'GET',
    $periodPath, null, 200,
    static fn(array $v): bool => array_column($v['items'], 'source') === ['obligation', 'statement', 'journal']
        && array_column($v['items'], 'date') === ['2026-11-23', '2026-11-21', '2026-11-20']
        && $v['nextCursor'] === null);
$t->check('single-day period includes only bank evidence', $a, 'GET',
    $base.'/activity?from=2026-11-21&through=2026-11-21', null, 200,
    static fn(array $v): bool => array_column($v['items'], 'source') === ['statement']);
$t->check('activity upper bound is independently optional', $a, 'GET',
    $base.'/activity?through=2026-11-20', null, 200,
    static fn(array $v): bool => array_column($v['items'], 'source') === ['journal']);
$later = $t->check('activity lower bound retains keyset pagination', $a, 'GET',
    $base.'/activity?from=2026-12-01', null, 200,
    static fn(array $v): bool => count($v['items']) === 50
        && array_unique(array_column($v['items'], 'date')) === ['2026-12-01']
        && is_string($v['nextCursor']));
$t->check('period and cursor return the remaining five obligations', $a, 'GET',
    $base.'/activity?from=2026-12-01&cursor='.rawurlencode($later['nextCursor']), null, 200,
    static fn(array $v): bool => count($v['items']) === 5
        && array_unique(array_column($v['items'], 'date')) === ['2026-12-01']
        && $v['nextCursor'] === null);
$t->check('period filter cannot grant workspace access', $b, 'GET', $periodPath, null, 404);
$first=$t->check('keyset first 50 results', $a,'GET',
    $base.'/activity?search='.$nonce,null,200,
    static fn(array $v):bool=>count($v['items']??[])===50
        && is_string($v['nextCursor']??null));
$next=$t->check('keyset remaining results', $a,'GET',
    $base.'/activity?search='.$nonce.'&cursor='.rawurlencode($first['nextCursor']),null,200,
    static fn(array $v):bool=>count($v['items']??[])===8
        && ($v['nextCursor']??null)===null);
$keys=array_map(static fn(array $r)=>$r['source'].':'.$r['sourceId'],
    array_merge($first['items'],$next['items']));
$t->record('no duplicates and date-order complete',count(array_unique($keys))===58
    && count($keys)===58,'58 source identities on 2 pages');
// Typed and imported movements have no bank-told moment, so they carry only their date.
$t->record('movements without a bank time have occurredAt null',
    array_filter(array_merge($first['items'],$next['items']),
        static fn(array $r):bool=>!array_key_exists('occurredAt',$r) || $r['occurredAt']!==null)===[],
    'occurredAt is null on all 58');
// Server-side order across all three sources, kept over pages.
foreach (['amount_desc' => -1, 'amount_asc' => 1, 'date_asc' => 1] as $order => $sign) {
    $field = str_starts_with($order, 'amount') ? 'amountMinor' : 'date';
    $page = $t->check('order '.$order.' first page', $a, 'GET',
        $base.'/activity?search='.$nonce.'&order='.$order, null, 200,
        static fn(array $v): bool => count($v['items']) === 50 && is_string($v['nextCursor']));
    $rest = $t->check('order '.$order.' next page', $a, 'GET',
        $base.'/activity?search='.$nonce.'&order='.$order.'&cursor='.rawurlencode($page['nextCursor']), null, 200,
        static fn(array $v): bool => count($v['items']) === 8 && $v['nextCursor'] === null);
    $all = array_merge($page['items'], $rest['items']);
    $values = array_column($all, $field);
    $sorted = $values;
    $sign < 0 ? rsort($sorted) : sort($sorted);
    $t->record('order '.$order.' is complete and sorted', $values === $sorted
        && count(array_unique(array_map(static fn(array $r) => $r['source'].':'.$r['sourceId'], $all))) === 58,
        '58 items in order');
}
$t->check('largest amount first', $a, 'GET', $base.'/activity?search='.$nonce.'&order=amount_desc', null, 200,
    static fn(array $v): bool => $v['items'][0]['amountMinor'] === 15000);
foreach (['order=amount', 'order=name_asc', 'order=amount_desc&cursor=2026-11-20:3:1'] as $invalid) {
    $t->check('invalid order rejected '.$invalid, $a, 'GET', $base.'/activity?'.$invalid, null, 422);
}
$t->check('disable optional obligation feature for this space', $a,'PUT',
    $base.'/modules/librefinance_obligations',['enabled'=>false],200);
$t->check('core activity still available without obligations', $a,'GET',
    $base.'/activity?search='.$nonce,null,200,
    static fn(array $v):bool=>count($v['items']??[])===2
      && !in_array('obligation',array_column($v['items'],'source'),true));
// Last, so its entries do not change the pages and orders checked above.
$undone = $t->check('create a movement to reverse', $a, 'POST', $base.'/journals',
    ['categoryId'=>(int)$category['id'], 'debitId'=>$expense, 'creditId'=>$bank, 'amountMinor'=>150,
     'date'=>'2026-11-20','memo'=>'Reversed expense','externalKey'=>'activity:reversed:'.$nonce],201);
$reversal = $t->check('reverse it', $a, 'POST', $base.'/journals/'.(int)$undone['id'].'/reverse', null, 200);
$t->check('a reversal is not classified on its own', $a, 'PUT', $base.'/journals/'.(int)$reversal['id'].'/category',
    ['categoryId'=>(int)$production['id']], 409, $refused('journal_is_reversal'));
$t->check('classify the reversed movement', $a, 'PUT', $base.'/journals/'.(int)$undone['id'].'/category',
    ['categoryId'=>(int)$production['id']], 200);
$t->check('the reversal follows the movement it reverses', $a, 'GET', $base.'/journals/'.(int)$reversal['id'], null, 200,
    static fn(array $v): bool => ($v['category_id'] ?? null) === (int)$production['id']);
$t->check('clear the category', $a, 'PUT', $base.'/journals/'.(int)$undone['id'].'/category', ['categoryId'=>null], 200,
    static fn(array $v): bool => array_key_exists('category_id', $v) && $v['category_id'] === null);
})($harness);
if ($standalone) {
    $harness->finish();
}
