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
$tag = bin2hex(random_bytes(5));
$date = '2026-11-21';
$space = $t->check('create isolated cashflow test workspace', $a, 'POST', '/spaces',
    ['name'=>'Synthetic cashflow workflow', 'kind'=>'organization', 'currency'=>'BRL'], 201);
$id = (int)$space['id'];
$base = '/spaces/' . $id;
$chart = [];
$list = $t->check('read default double entry chart', $a, 'GET', $base.'/accounts', null, 200);
foreach ($list['accounts'] as $row) $chart[$row['code']] = (int)$row['id'];
$receivable = $t->check('create explicit invoice receivable asset account', $a, 'POST',
    $base.'/accounts', ['code'=>'1110','name'=>'Contas a receber sintéticas',
        'class'=>'asset','isBank'=>false], 201);
$contact = $t->check('create synthetic payer', $a, 'POST', $base.'/contacts',
    ['name'=>'Synthetic customer', 'kind'=>'both'], 201);
$contactId = (int)$contact['id'];
$app = 'librefinance_invoicing';
$oblig = 'librefinance_obligations';
$baseDoc = [
    'contactId'=>$contactId, 'issueOn'=>$date, 'dueOn'=>'2026-12-21', 'country'=>'BR',
    'lines'=>[['description'=>'Synthetic services','quantity'=>1,
        'unitPriceMinor'=>10000,'taxRuleId'=>null]],
];
$inv = $t->checkModule('create a draft to be invoiced', $a, $app, 'POST',
    $base.'/invoices', $baseDoc+['number'=>'RCV-'.$tag,'kind'=>'invoice'], 201);
$invoiceId = (int)$inv['id'];
$path = $base.'/invoices/'.$invoiceId.'/cash-payments';
$payment = [
    'bankAccountId'=>$chart['1000'],
    'counterAccountId'=>$chart['4000'],
    'amountMinor'=>2500,'paidOn'=>$date,'operationKey'=>'workflow:invoice:'.$tag,
];
$t->checkModule('cannot pay unissued invoice; journal is rolled back', $a, $app,
    'POST', $path, $payment, 409, static fn(array $r):bool =>
        ($r['error']??null)==='invoice_not_issued');
$t->checkModule('issue invoice into exactly one linked receivable', $a, $app,
    'POST', $base.'/invoices/'.$invoiceId.'/issue', [], 200);
$t->checkModule('source company B cannot pay invoice in A', $b, $app,
    'POST', $path, $payment, 404);
$t->checkModule('missing bank account never posts', $a, $app,
    'POST', $path, array_replace($payment,['bankAccountId'=>999999]), 404);
$t->checkModule('invoice payment cannot clear unrecognized liability', $a, $app,
    'POST', $path, array_replace($payment,['counterAccountId'=>(int)$receivable['id']]), 422,
    static fn(array $r):bool=>($r['error']??null)==='invalid_payment_counterpart');
$first = $t->checkModule('record 25 percent receipt in one transaction', $a, $app,
    'POST', $path, $payment, 201,
    static fn(array $r):bool=>($r['replayed']??null)===false
        && (int)($r['journalId']??0)>0);
$t->checkModule('idempotent receipt retry is not posted twice', $a, $app,
    'POST', $path, $payment, 201,
    static fn(array $r):bool=>($r['replayed']??null)===true
        && (int)($r['journalId']??0)===(int)$first['journalId']);
$t->checkModule('same key cannot post changed amount', $a, $app,
    'POST', $path, array_replace($payment,['amountMinor'=>2501]), 409,
    static fn(array $r):bool=>($r['error']??null)==='idempotency_conflict');
$t->checkModule('first receipt settles exactly a quarter', $a, $app,
    'GET', $base.'/invoices/'.$invoiceId, null, 200,
    static fn(array $r):bool=>($r['invoice']['paid_minor']??null)===2500
        && ($r['invoice']['status']??null)==='partially_paid'
        && count($r['allocations']??[])===1);
$second = $t->checkModule('finish the same receipt without a second title', $a, $app,
    'POST', $path, array_replace($payment, [
        'amountMinor'=>7500,'operationKey'=>'workflow:final:'.$tag]), 201);
$t->checkModule('completed invoice exact retry still replays previous payment', $a, $app,
    'POST', $path, array_replace($payment, [
        'amountMinor'=>7500,'operationKey'=>'workflow:final:'.$tag]), 201,
    static fn(array $r):bool=>($r['replayed']??null)===true
        && (int)$r['journalId']===(int)$second['journalId']);
$t->checkModule('overpayment is rejected without journal', $a, $app, 'POST', $path,
    array_replace($payment,['operationKey'=>'workflow:over:'.$tag]), 409);
$t->checkModule('linked title and invoice are both settled', $a, $app,
    'GET', $base.'/invoices/'.$invoiceId, null, 200,
    static fn(array $r):bool=>($r['invoice']['paid_minor']??null)===10000
        && ($r['invoice']['status']??null)==='paid'
        && count($r['allocations']??[])===2);
$t->check('posted payment cannot be silently reversed', $a, 'POST',
    $base.'/journals/'.(int)$first['journalId'].'/reverse', [], 409);

$bill = $t->checkModule('create purchase document in same company', $a, $app,
    'POST', $base.'/invoices',
    array_replace($baseDoc,['number'=>'PAY-'.$tag,'kind'=>'bill']), 201);
$billId = (int)$bill['id'];
$t->checkModule('issue purchase with linked payable', $a, $app,
    'POST', $base.'/invoices/'.$billId.'/issue', [], 200);
$t->checkModule('supplier payment posts one expense in cash basis', $a, $app,
    'POST', $base.'/invoices/'.$billId.'/cash-payments', [
        'bankAccountId'=>$chart['1000'],'counterAccountId'=>$chart['5000'],
        'amountMinor'=>10000,'paidOn'=>$date,
        'operationKey'=>'workflow:bill:'.$tag,
    ], 201);
$t->checkModule('supplier document settled without duplicate title', $a, $app,
    'GET', $base.'/invoices/'.$billId, null, 200,
    static fn(array $r):bool=>($r['invoice']['status']??null)==='paid'
        && count($r['allocations']??[])===1);

$manual = $t->checkModule('create independent utility expense obligation', $a,
    $oblig, 'POST', $base.'/obligations', [
        'kind'=>'payable','description'=>'Synthetic monthly utility',
        'reference'=>'UTILITY-'.$tag,'amountMinor'=>10000,
        'issuedOn'=>$date,'dueOn'=>'2026-12-21',
    ], 201);
$manualId = (int)$manual['id'];
$manualPath = $base.'/obligations/'.$manualId.'/cash-payments';
$manualPayment = [
    'bankAccountId'=>$chart['1000'],'counterAccountId'=>$chart['5000'],
    'amountMinor'=>4000,'paidOn'=>$date,
    'operationKey'=>'workflow:utility:'.$tag,
];
$partial = $t->checkModule('manual bill payment posts and settles atomically',
    $a, $oblig, 'POST', $manualPath, $manualPayment, 201);
$t->checkModule('manual bill duplicate is a replay', $a, $oblig, 'POST',
    $manualPath, $manualPayment, 201,
    static fn(array $r):bool=>($r['replayed']??null)===true
        && (int)($r['journalId']??0)===(int)$partial['journalId']);
$t->checkModule('standalone bill shows ledger-backed payment without mislabeling it administrative',
    $a, $oblig, 'GET', $base.'/obligations/'.$manualId, null, 200,
    static fn(array $r):bool=>
        ($r['obligation']['paid_minor']??null)===4000
        && ($r['obligation']['ledgerPaidMinor']??null)===4000
        && ($r['obligation']['administrativePaidMinor']??null)===0);
$t->checkModule('manual bill settlement stores actual bank journal', $a, $oblig,
    'GET', $base.'/obligations/'.$manualId.'/settlements', null, 200,
    static fn(array $r):bool=>
        ($r['settlements'][0]['journal_id']??null)===(int)$partial['journalId']
        && ($r['settlements'][0]['amount_minor']??null)===4000);
$t->check('journal claimed by manual bill cannot be reversed', $a, 'POST',
    $base.'/journals/'.(int)$partial['journalId'].'/reverse', [], 409);
$t->checkModule('manually paid bill cannot also receive another zero/over payment',
    $a, $oblig, 'POST', $manualPath,
    array_replace($manualPayment, ['amountMinor'=>7000,
        'operationKey'=>'workflow:utility-over:'.$tag]), 409);
$t->checkModule('manual bill remaining amount can be paid', $a, $oblig, 'POST',
    $manualPath, array_replace($manualPayment, ['amountMinor'=>6000,
        'operationKey'=>'workflow:utility-final:'.$tag]), 201);
$t->checkModule('manual title now has zero balance with two ledger-backed settlements',
    $a, $oblig, 'GET', $base.'/obligations/'.$manualId, null, 200,
    static fn(array $r):bool=>
        ($r['obligation']['paid_minor']??null)===10000
        && ($r['obligation']['status']??null)==='settled'
        && ($r['obligation']['ledgerPaidMinor']??null)===10000
        && ($r['obligation']['administrativePaidMinor']??null)===0);
$already = $t->checkModule('prepare receivable with already posted journal',
    $a, $oblig, 'POST', $base.'/obligations', [
        'kind'=>'receivable', 'description'=>'Synthetic previously received money',
        'reference'=>'POSTED-'.$tag,'amountMinor'=>5000,
        'issuedOn'=>$date,'dueOn'=>'2026-12-21',
    ], 201);
$alreadyId=(int)$already['id'];
$previous=$t->check('post bank receipt BEFORE obligation association', $a,
    'POST', $base.'/journals', [
        'debitId'=>$chart['1000'], 'creditId'=>$chart['4000'],
        'amountMinor'=>5000,'date'=>$date,'memo'=>'Synthetic preexisting receipt',
        'externalKey'=>'existing-receipt:'.$tag,
    ], 201);
$journalCountBefore=$t->check('count posted journals before linking existing receipt',
    $a, 'GET', $base.'/journals', null, 200);
$existingPath=$base.'/obligations/'.$alreadyId.'/existing-journal-payments';
$existingData=[
    'bankAccountId'=>$chart['1000'],'journalId'=>(int)$previous['id'],
    'amountMinor'=>5000, 'paidOn'=>$date,
    'operationKey'=>'workflow:existing:'.$tag,
];
$t->checkModule('existing cash movement links without new posting', $a, $oblig,
    'POST', $existingPath, $existingData, 201,
    static fn(array $r):bool=>($r['journalId']??null)===(int)$previous['id']
        && ($r['replayed']??null)===false);
$t->checkModule('link existing movement is idempotent', $a, $oblig,
    'POST', $existingPath, $existingData, 201,
    static fn(array $r):bool=>($r['journalId']??null)===(int)$previous['id']
        && ($r['replayed']??null)===true);
$t->check('link existing movement creates no second accounting entry',
    $a, 'GET', $base.'/journals', null, 200,
    static fn(array $r):bool=>count($r['journals']??[])
        ===count($journalCountBefore['journals']??[]));
$t->checkModule('link existing movement records journal-backed receipt',
    $a, $oblig, 'GET', $base.'/obligations/'.$alreadyId, null, 200,
    static fn(array $r):bool=>($r['obligation']['ledgerPaidMinor']??null)===5000
        && ($r['obligation']['administrativePaidMinor']??null)===0);
$t->check('already-linked cash journal is protected against silent reversal',
    $a, 'POST', $base.'/journals/'.(int)$previous['id'].'/reverse', [],409);

$racing = $t->checkModule('prepare independent supplier title for concurrency test',
    $a, $oblig, 'POST', $base.'/obligations', [
        'kind'=>'payable', 'description'=>'Synthetic concurrent supplier bill',
        'reference'=>'RACEPAY-'.$tag, 'amountMinor'=>3000,
        'issuedOn'=>$date,'dueOn'=>'2026-12-21',
    ], 201);
$raceId = (int)$racing['id'];
$racePayload = [
    'bankAccountId'=>$chart['1000'], 'counterAccountId'=>$chart['5000'],
    'amountMinor'=>3000, 'paidOn'=>$date, 'operationKey'=>'workflow:race:'.$tag,
];
[$raceFirst,$raceSecond] = $t->parallel(
    ['user'=>$a,'module'=>$oblig,'method'=>'POST',
        'path'=>$base.'/obligations/'.$raceId.'/cash-payments','data'=>$racePayload],
    ['user'=>$a,'module'=>$oblig,'method'=>'POST',
        'path'=>$base.'/obligations/'.$raceId.'/cash-payments','data'=>$racePayload],
);
$codes=[$raceFirst['code'],$raceSecond['code']]; sort($codes);
$t->record('simultaneous identical payments cannot post two full settlements',
    $codes===[201,201] || $codes===[201,409],
    'HTTP '.implode(',',$codes),
    ['first'=>$raceFirst,'second'=>$raceSecond]);
$t->checkModule('concurrent double-submit leaves one journal-backed settlement',
    $a, $oblig, 'GET', $base.'/obligations/'.$raceId, null, 200,
    static fn(array $r):bool=>
        ($r['obligation']['paid_minor']??null)===3000
        && ($r['obligation']['ledgerPaidMinor']??null)===3000
        && ($r['obligation']['administrativePaidMinor']??null)===0);
$t->checkModule('concurrent double-submit stores exactly one settlement',
    $a, $oblig, 'GET', $base.'/obligations/'.$raceId.'/settlements', null, 200,
    static fn(array $r):bool=>count($r['settlements']??[])===1
        && (int)($r['settlements'][0]['journal_id']??0)>0);

$t->checkModule('invoice-linked title cannot use standalone payment API',
    $a, $oblig, 'POST', $base.'/obligations/'.
        (int)$t->checkModule('read invoice linked obligation for denial', $a, $app,
            'GET', $base.'/invoices/'.$invoiceId, null, 200)['obligationId']
        .'/cash-payments', $manualPayment, 409,
    static fn(array $r):bool=>($r['error']??null)==='invoice_payment_via_allocation');

// Currency coherence: a bank account in a unit other than the document and
// ledger currency (synthetic JPY, scale 0) must be denied before any effect.
$writer = \OC::$server->get(\OCA\LibreFinance\Service\WriteService::class);
$dbc = \OC::$server->get(\OCP\IDBConnection::class);
$writer->insert('lf_accounts', ['space_id'=>$id,'code'=>'JPYB-'.strtoupper($tag),
    'name'=>'Synthetic JPY bank','class'=>'asset','currency'=>'JPY','is_bank'=>1,'active'=>1]);
$jpyBank = (int)$dbc->lastInsertId('*PREFIX*lf_accounts');
$mismatch = $t->checkModule('prepare obligation for currency mismatch negatives', $a, $oblig,
    'POST', $base.'/obligations', [
        'kind'=>'payable','description'=>'Synthetic currency coherence bill',
        'reference'=>'CCOH-'.$tag,'amountMinor'=>5000,
        'issuedOn'=>$date,'dueOn'=>'2026-12-21',
    ], 201);
$mismatchId = (int)$mismatch['id'];
$journalsBeforeMismatch = $t->check('count journals before currency mismatch', $a, 'GET',
    $base.'/journals', null, 200);
$t->checkModule('bank account in another currency cannot pay an obligation', $a, $oblig,
    'POST', $base.'/obligations/'.$mismatchId.'/cash-payments', [
        'bankAccountId'=>$jpyBank,'counterAccountId'=>$chart['5000'],
        'amountMinor'=>1000,'paidOn'=>$date,'operationKey'=>'workflow:ccoh1:'.$tag,
    ], 422, static fn(array $r):bool=>($r['error']??null)==='payment_currency_mismatch');
$t->checkModule('bank account in another currency cannot link an existing journal', $a, $oblig,
    'POST', $base.'/obligations/'.$mismatchId.'/existing-journal-payments', [
        'bankAccountId'=>$jpyBank,'journalId'=>(int)$previous['id'],
        'amountMinor'=>1000,'paidOn'=>$date,'operationKey'=>'workflow:ccoh2:'.$tag,
    ], 422, static fn(array $r):bool=>($r['error']??null)==='payment_currency_mismatch');
$t->checkModule('currency mismatch leaves the obligation unpaid', $a, $oblig,
    'GET', $base.'/obligations/'.$mismatchId, null, 200,
    static fn(array $r):bool=>($r['obligation']['paid_minor']??null)===0
        && ($r['obligation']['status']??null)==='open');
$t->check('currency mismatch posts no journal', $a, 'GET', $base.'/journals', null, 200,
    static fn(array $r):bool=>count($r['journals']??[])
        ===count($journalsBeforeMismatch['journals']??[]));
$billMismatch = $t->checkModule('create bill for currency mismatch', $a, $app, 'POST',
    $base.'/invoices', array_replace($baseDoc,['number'=>'CCB-'.$tag,'kind'=>'bill']), 201);
$t->checkModule('issue bill for currency mismatch', $a, $app, 'POST',
    $base.'/invoices/'.(int)$billMismatch['id'].'/issue', [], 200);
$t->checkModule('bank account in another currency cannot pay a bill', $a, $app, 'POST',
    $base.'/invoices/'.(int)$billMismatch['id'].'/cash-payments', [
        'bankAccountId'=>$jpyBank,'counterAccountId'=>$chart['5000'],
        'amountMinor'=>1000,'paidOn'=>$date,'operationKey'=>'workflow:ccoh3:'.$tag,
    ], 422, static fn(array $r):bool=>($r['error']??null)==='payment_currency_mismatch');

// Explicit precision: synthetic qualified books at scale 0 (JPY) and scale 3
// (KWD). The space and its whole chart are retargeted directly in the
// database (activation of new workspace currencies is out of scope), then the
// ordinary HTTP workflows run with independently calculated exact amounts.
foreach (['JPY'=>0, 'KWD'=>3] as $unit=>$scale) {
    $sp = $t->check('create synthetic '.$unit.' scale-'.$scale.' book', $a, 'POST', '/spaces',
        ['name'=>'Synthetic '.$unit.' precision '.$tag,'kind'=>'organization','currency'=>'BRL'], 201);
    $sid = (int)$sp['id'];
    $sb = '/spaces/'.$sid;
    $uq = $dbc->getQueryBuilder();
    $uq->update('lf_accounts')->set('currency', $uq->createNamedParameter($unit))
        ->where($uq->expr()->eq('space_id', $uq->createNamedParameter($sid, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
        ->executeStatement();
    $uq = $dbc->getQueryBuilder();
    $uq->update('lf_spaces')->set('currency', $uq->createNamedParameter($unit))
        ->where($uq->expr()->eq('id', $uq->createNamedParameter($sid, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
        ->executeStatement();
    $ch = [];
    foreach ($t->check('read '.$unit.' chart', $a, 'GET', $sb.'/accounts', null, 200)['accounts'] as $row) {
        $ch[$row['code']] = (int)$row['id'];
    }
    // Bill: 3 x 333 minor units, no tax => exactly 999 (0.999 at scale 3).
    $ct = $t->check('create '.$unit.' supplier', $a, 'POST', $sb.'/contacts',
        ['name'=>'Synthetic supplier '.$unit,'kind'=>'both'], 201);
    $doc = ['contactId'=>(int)$ct['id'],'issueOn'=>$date,'dueOn'=>'2026-12-21','country'=>'BR',
        'lines'=>[['description'=>'Synthetic goods','quantity'=>3,'unitPriceMinor'=>333,'taxRuleId'=>null]]];
    $bl = $t->checkModule('create '.$unit.' bill', $a, $app, 'POST', $sb.'/invoices',
        $doc+['number'=>'P'.$unit.'-'.$tag,'kind'=>'bill'], 201);
    $blId = (int)$bl['id'];
    $t->checkModule('issue '.$unit.' bill', $a, $app, 'POST', $sb.'/invoices/'.$blId.'/issue', [], 200);
    $blPath = $sb.'/invoices/'.$blId.'/cash-payments';
    $blPay = ['bankAccountId'=>$ch['1000'],'counterAccountId'=>$ch['5000'],
        'amountMinor'=>400,'paidOn'=>$date,'operationKey'=>'scale:bill1:'.$unit.':'.$tag];
    $t->checkModule($unit.' bill first partial payment', $a, $app, 'POST', $blPath, $blPay, 201);
    $t->checkModule($unit.' bill partial leaves exact remainder 599', $a, $app, 'GET',
        $sb.'/invoices/'.$blId, null, 200, static fn(array $r):bool=>
            (int)($r['invoice']['total_minor']??0)===999
            && (int)($r['invoice']['paid_minor']??0)===400
            && ($r['invoice']['status']??null)==='partially_paid'
            && ($r['invoice']['currency']??null)===$unit);
    $t->checkModule($unit.' bill overpayment by one minor unit is denied', $a, $app, 'POST',
        $blPath, array_replace($blPay,['amountMinor'=>600,'operationKey'=>'scale:bill2:'.$unit.':'.$tag]), 409,
        static fn(array $r):bool=>($r['error']??null)==='invoice_overpayment');
    $t->checkModule($unit.' bill exact remainder closes at zero', $a, $app, 'POST', $blPath,
        array_replace($blPay,['amountMinor'=>599,'operationKey'=>'scale:bill3:'.$unit.':'.$tag]), 201);
    $t->checkModule($unit.' bill is paid with zero balance', $a, $app, 'GET', $sb.'/invoices/'.$blId,
        null, 200, static fn(array $r):bool=>
            (int)($r['invoice']['paid_minor']??0)===999 && ($r['invoice']['status']??null)==='paid');
    $t->checkModule($unit.' bill allocations are the two exact amounts', $a, $app, 'GET',
        $sb.'/invoices/'.$blId, null, 200, static fn(array $r):bool=>
            array_map('intval', array_column($r['allocations']??[], 'amount_minor')) === [400, 599]
            || array_map('intval', array_column($r['allocations']??[], 'amount_minor')) === [599, 400]);

    // Standalone obligation 10000 minor, paid 4000 + 6000.
    $ob = $t->checkModule('create '.$unit.' obligation', $a, $oblig, 'POST', $sb.'/obligations', [
        'kind'=>'payable','description'=>'Synthetic precision bill','reference'=>'PREC-'.$unit.'-'.$tag,
        'amountMinor'=>10000,'issuedOn'=>$date,'dueOn'=>'2026-12-21'], 201);
    $obPath = $sb.'/obligations/'.(int)$ob['id'].'/cash-payments';
    $obPay = ['bankAccountId'=>$ch['1000'],'counterAccountId'=>$ch['5000'],
        'amountMinor'=>4000,'paidOn'=>$date,'operationKey'=>'scale:ob1:'.$unit.':'.$tag];
    $firstOb = $t->checkModule($unit.' obligation first partial payment', $a, $oblig, 'POST', $obPath, $obPay, 201);
    $t->checkModule($unit.' obligation partial payment replays idempotently', $a, $oblig, 'POST', $obPath,
        $obPay, 201, static fn(array $r):bool=>($r['replayed']??null)===true
            && (int)($r['journalId']??0)===(int)$firstOb['journalId']);
    $t->checkModule($unit.' obligation overpayment is denied', $a, $oblig, 'POST', $obPath,
        array_replace($obPay,['amountMinor'=>6001,'operationKey'=>'scale:ob2:'.$unit.':'.$tag]), 409);
    $t->check($unit.' settled journal cannot be silently reversed', $a, 'POST',
        $sb.'/journals/'.(int)$firstOb['journalId'].'/reverse', [], 409);
    $t->checkModule($unit.' obligation remainder settles at zero', $a, $oblig, 'POST', $obPath,
        array_replace($obPay,['amountMinor'=>6000,'operationKey'=>'scale:ob3:'.$unit.':'.$tag]), 201);
    $t->checkModule($unit.' obligation final state is exact', $a, $oblig, 'GET',
        $sb.'/obligations/'.(int)$ob['id'], null, 200, static fn(array $r):bool=>
            ($r['obligation']['paid_minor']??null)===10000
            && ($r['obligation']['status']??null)==='settled'
            && ($r['obligation']['currency']??null)===$unit);
    $t->checkModule('other user cannot pay in the '.$unit.' book', $b, $oblig, 'POST', $obPath,
        array_replace($obPay,['operationKey'=>'scale:ob4:'.$unit.':'.$tag]), 404);
}
$t->finish();
