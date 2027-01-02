<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;
$t=new TestHarness();
$a='lfmaintestA';$b='lfmaintestB';$app='librefinance_invoicing';
$tag=bin2hex(random_bytes(5));$date='2026-11-20';
$space=$t->check('create invoicing workspace',$a,'POST','/spaces',
    ['name'=>'Synthetic invoicing','kind'=>'organization','currency'=>'BRL'],201);
$id=(int)$space['id'];$base='/spaces/'.$id;
$t->check('discover invoicing extension',$a,'GET',$base.'/modules',null,200,
    static fn(array $v):bool=>count(array_filter($v['modules']??[],
        static fn(array $m):bool=>$m['id']==='librefinance_invoicing'))===1);
$t->checkModule('B cannot list tax rules',$b,$app,'GET',$base.'/tax-rules',null,404);
$contact=$t->check('create invoice client',$a,'POST',$base.'/contacts',
    ['name'=>'Synthetic invoice contact','kind'=>'both'],201);
$cId=(int)$contact['id'];
$accounts=$t->check('read invoice chart',$a,'GET',$base.'/accounts',null,200);
$chart=[];
foreach($accounts['accounts'] as $acc){$chart[$acc['code']]=(int)$acc['id'];}
$baseTax=['code'=>'VAT_'.$tag,'label'=>'Synthetic VAT','country'=>'GB',
    'kind'=>'vat','rateBps'=>2000,'inclusive'=>false,'validFrom'=>'2026-01-01',
    'validThrough'=>'2026-12-31','sourceRef'=>'synthetic:tax-rule-v1'];
$vat=$t->checkModule('create 20 percent exclusive rule',$a,$app,'POST',
    $base.'/tax-rules',$baseTax,201);
$t->checkModule('overlapping tax periods rejected',$a,$app,'POST',$base.'/tax-rules',
    array_replace($baseTax,['validFrom'=>'2026-05-01']),409);
$t->checkModule('future tax revision permitted',$a,$app,'POST',$base.'/tax-rules',
    array_replace($baseTax,['validFrom'=>'2027-01-01','validThrough'=>null,'rateBps'=>2100]),201);
$inclusive=$t->checkModule('create inclusive VAT rule',$a,$app,'POST',$base.'/tax-rules',
    array_replace($baseTax,['code'=>'INCL_'.$tag,'inclusive'=>true]),201);
$withholding=$t->checkModule('create withholding rule',$a,$app,'POST',$base.'/tax-rules',
    array_replace($baseTax,['code'=>'WHT_'.$tag,'country'=>'BR','kind'=>'withholding','rateBps'=>500]),201);
$t->checkModule('withholding cannot be inclusive',$a,$app,'POST',$base.'/tax-rules',
    array_replace($baseTax,['code'=>'BAD_'.$tag,'kind'=>'withholding','inclusive'=>true]),422);
$t->checkModule('tax source required',$a,$app,'POST',$base.'/tax-rules',
    array_replace($baseTax,['code'=>'NOSRC_'.$tag,'sourceRef'=>'']),422);
$t->checkModule('tax list includes three active rules',$a,$app,'GET',$base.'/tax-rules',null,200,
    static fn(array $v):bool=>count($v['rules']??[])===4);
$raceCode='RACE_'.$tag;
$raceA=array_replace($baseTax,['code'=>$raceCode,'validFrom'=>'2025-01-01','validThrough'=>'2027-12-31']);
$raceB=array_replace($baseTax,['code'=>$raceCode,'validFrom'=>'2026-01-01','validThrough'=>'2026-12-31']);
[$ra,$rb]=$t->parallel(
    ['user'=>$a,'method'=>'POST','path'=>$base.'/tax-rules','data'=>$raceA,'module'=>$app],
    ['user'=>$a,'method'=>'POST','path'=>$base.'/tax-rules','data'=>$raceB,'module'=>$app],
);
$codes=[$ra['code'],$rb['code']];sort($codes);
$t->record('overlapping tax revisions under concurrency yield 201 and 409',
    $codes===[201,409],'codes '.implode(',',$codes),['one'=>$ra,'two'=>$rb]);
$invoicePayload=['number'=>'INV-'.$tag,'kind'=>'invoice','contactId'=>$cId,
    'issueOn'=>$date,'dueOn'=>'2026-12-20','country'=>'GB',
    'lines'=>[['description'=>'Synthetic consultation','quantity'=>1,
        'unitPriceMinor'=>10000,'taxRuleId'=>(int)$vat['id']]]];
$inv=$t->checkModule('create draft with 20 percent tax',$a,$app,'POST',
    $base.'/invoices',$invoicePayload,201,static fn(array $v):bool=>
    ($v['status']??null)==='draft' && ($v['totalMinor']??null)===12000
    && ($v['taxMinor']??null)===2000);
$invoiceId=(int)$inv['id'];
$bill=$t->checkModule('create supplier bill in the same account space', $a, $app,
    'POST', $base.'/invoices', array_replace($invoicePayload, [
        'number'=>'BILL-'.$tag, 'kind'=>'bill',
        'lines'=>[['description'=>'Supplier material','quantity'=>1,
            'unitPriceMinor'=>1000,'taxRuleId'=>null]],
    ]), 201, static fn(array $v):bool=>($v['status']??null)==='draft'
        && ($v['totalMinor']??null)===1000);
$t->checkModule('sales query excludes supplier bills before pagination', $a, $app,
    'GET', $base.'/invoices?kind=invoice', null, 200,
    static fn(array $v):bool=>count(array_filter($v['invoices']??[],
        static fn(array $row):bool=>$row['kind']!=='invoice'))===0
        && count($v['invoices']??[])===1);
$t->checkModule('supplier bills query excludes sales before pagination', $a, $app,
    'GET', $base.'/invoices?kind=bill', null, 200,
    static fn(array $v):bool=>count($v['invoices']??[])===1
        && (int)$v['invoices'][0]['id']===(int)$bill['id']);
$t->checkModule('backward-compatible unfiltered invoices endpoint', $a, $app,
    'GET', $base.'/invoices', null, 200,
    static fn(array $v):bool=>count($v['invoices']??[])===2);
$t->checkModule('work queue sees both original drafts but no invented payment', $a, $app,
    'GET', $base.'/invoices?status=draft', null, 200,
    static fn(array $v):bool=>count($v['invoices']??[])===2
        && count(array_filter($v['invoices'],
            static fn(array $row):bool=>$row['status']!=='draft'))===0);
$t->checkModule('work queue filters sales drafts before pagination', $a, $app,
    'GET', $base.'/invoices?kind=invoice&status=draft', null, 200,
    static fn(array $v):bool=>count($v['invoices']??[])===1
        && $v['invoices'][0]['kind']==='invoice');
$t->checkModule('attention projection includes current drafts before issuing', $a, $app,
    'GET', $base.'/invoices?status=attention', null, 200,
    static fn(array $v):bool=>count($v['invoices']??[])===2);
$t->checkModule('unsupported work queue status rejected by server', $a, $app,
    'GET', $base.'/invoices?status=deleted', null, 422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_invoice_status');
$t->checkModule('other space denied filtered draft list', $b, $app,
    'GET', $base.'/invoices?status=draft', null, 404);
$t->checkModule('other space denied action queue projection', $b, $app,
    'GET', $base.'/invoices?status=attention', null, 404);

$t->checkModule('invalid commercial document kind rejected', $a, $app,
    'GET', $base.'/invoices?kind=untrusted', null, 422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_invoice_kind');

$t->checkModule('duplicate invoice reference rejected',$a,$app,'POST',
    $base.'/invoices',$invoicePayload,409);
$t->checkModule('B cannot inspect another space invoice',$b,$app,'GET',
    $base.'/invoices/'.$invoiceId,null,404);
$detail=$t->checkModule('draft retains tax snapshot',$a,$app,'GET',
    $base.'/invoices/'.$invoiceId,null,200,
    static fn(array $v):bool=>(int)$v['lines'][0]['tax_snapshot']['rate_bps']===2000);
$t->checkModule('future rule not applicable today',$a,$app,'POST',
    $base.'/invoices',array_replace($invoicePayload,[
        'number'=>'FUT-'.$tag,
        'lines'=>[['description'=>'Future','quantity'=>1,'unitPriceMinor'=>10000,
            'taxRuleId'=>(int)$vat['id']+1]]]),422);
$t->checkModule('operator cannot link draft',$a,$app,'POST',
    $base.'/invoices/'.$invoiceId.'/allocations',
    ['journalId'=>999,'bankAccountId'=>$chart['1000'],'amountMinor'=>12000],409);
$t->checkModule('issue commercial invoice',$a,$app,'POST',
    $base.'/invoices/'.$invoiceId.'/issue',null,200,
    static fn(array $v):bool=>($v['status']??null)==='issued'
        && ($v['isFiscalDocument']??true)===false);
$t->checkModule('confirmed invoice disappears from work queue without deleting it', $a, $app,
    'GET', $base.'/invoices?status=draft', null, 200,
    static fn(array $v):bool=>count($v['invoices']??[])===1
        && $v['invoices'][0]['kind']==='bill');
$t->checkModule('confirmed invoice still listed as commercial source document', $a, $app,
    'GET', $base.'/invoices?status=issued', null, 200,
    static fn(array $v):bool=>count($v['invoices']??[])===1
        && $v['invoices'][0]['kind']==='invoice');
$t->checkModule('confirmed invoice removed from attention when obligation linked', $a, $app,
    'GET', $base.'/invoices?status=attention', null, 200,
    static fn(array $v):bool=>count($v['invoices']??[])===1
        && $v['invoices'][0]['kind']==='bill');

$t->checkModule('taxed commercial invoice blocks gross cash-as-revenue posting',
    $a, $app, 'POST', $base.'/invoices/'.$invoiceId.'/cash-payments',
    [
        'bankAccountId'=>$chart['1000'], 'counterAccountId'=>$chart['4000'],
        'amountMinor'=>12000, 'paidOn'=>$date,
        'operationKey'=>'workflow:tax-block:'.$tag,
    ], 409, static fn(array $r): bool =>
        ($r['error']??null)==='invoice_tax_allocation_required');
$t->checkModule('rejected gross tax posting did not pay the commercial invoice',
    $a, $app, 'GET', $base.'/invoices/'.$invoiceId, null, 200,
    static fn(array $r):bool=>
        ($r['invoice']['paid_minor']??null)===0
        && count($r['allocations']??[])===0);
$linked = $t->checkModule('commercial invoice creates a linked receivable', $a,
    'librefinance_obligations', 'GET', $base.'/obligations', null, 200,
    static fn(array $v): bool =>
        count(array_filter($v['obligations'] ?? [],
            static fn(array $row): bool =>
                ($row['linkedInvoiceId'] ?? null) === $invoiceId
                && ($row['kind'] ?? null) === 'receivable'
                && ($row['paid_minor'] ?? -1) === 0
                && ($row['amount_minor'] ?? null) === 12000)) === 1);
$linkedRows = array_values(array_filter($linked['obligations'] ?? [],
    static fn(array $row): bool => ($row['linkedInvoiceId'] ?? null) === $invoiceId));
$obligationId = (int)$linkedRows[0]['id'];
$t->checkModule('linked obligation detail exposes exactly one originating invoice',
    $a, 'librefinance_obligations', 'GET',
    $base.'/obligations/'.$obligationId, null, 200,
    static fn(array $v): bool =>
        ($v['obligation']['linkedInvoiceId'] ?? null) === $invoiceId
        && ($v['obligation']['kind'] ?? null) === 'receivable');
$t->checkModule('issued invoice shows its linked obligation ID', $a, $app, 'GET',
    $base.'/invoices/'.$invoiceId, null, 200,
    static fn(array $v): bool => ($v['obligationId'] ?? null) === $obligationId);
$t->checkModule('cannot bypass invoice ledger allocation with manual settlement', $a,
    'librefinance_obligations', 'POST',
    $base.'/obligations/'.$obligationId.'/settlements',
    ['amountMinor'=>100,'paidOn'=>$date,'operationKey'=>'invoice-test-direct-'.$tag],409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invoice_payment_via_allocation');
$t->checkModule('cannot cancel a live invoice receivable independently', $a,
    'librefinance_obligations', 'POST',
    $base.'/obligations/'.$obligationId.'/cancel', [],409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invoice_payment_via_allocation');
$t->checkModule('cannot issue same invoice twice',$a,$app,'POST',
    $base.'/invoices/'.$invoiceId.'/issue',null,409);
// Immutable party identity snapshot (issue #445): captured in the issue
// transaction, retains the stable contact reference, separate from live data.
// A dedicated contact is archived so the shared fixture contact stays active.
$snapContact=$t->check('create snapshot party contact',$a,'POST',$base.'/contacts',
    ['name'=>'Snapshot party '.$tag,'kind'=>'customer'],201);
$snapContactId=(int)$snapContact['id'];
$snapDraft=$t->checkModule('create draft for the snapshot party',$a,$app,'POST',$base.'/invoices',
    array_replace($invoicePayload,['number'=>'SNAP-'.$tag,'contactId'=>$snapContactId,
        'lines'=>[['description'=>'Snapshot item','quantity'=>1,'unitPriceMinor'=>1000,
            'taxRuleId'=>null]]]),201);
$snapId=(int)$snapDraft['id'];
$t->checkModule('a draft has no verified party snapshot',$a,$app,'GET',
    $base.'/invoices/'.$snapId.'/party-snapshot',null,200,
    static fn(array $v):bool=>($v['status']??null)==='unknown'&&array_key_exists('snapshot',$v)&&$v['snapshot']===null);
$t->checkModule('issue the snapshot party invoice',$a,$app,'POST',
    $base.'/invoices/'.$snapId.'/issue',null,200);
$partySnap=$t->checkModule('issued invoice exposes a verified party snapshot',$a,$app,'GET',
    $base.'/invoices/'.$snapId.'/party-snapshot',null,200,
    static fn(array $v):bool=>($v['status']??null)==='verified'
        && (int)($v['snapshot']['contactId']??0)===$snapContactId
        && ($v['snapshot']['name']??null)==='Snapshot party '.$tag
        && (int)($v['snapshot']['version']??0)===1
        && strlen((string)($v['snapshot']['contentHash']??''))===64);
$snapPartyBefore=$partySnap['snapshot']??null;
$t->check('edit and archive the live contact after issue',$a,'PUT',$base.'/contacts/'.$snapContactId,
    ['name'=>'Renamed after issue '.$tag,'kind'=>'customer','active'=>false],200);
$t->checkModule('party snapshot is unchanged by contact edit and archival',$a,$app,'GET',
    $base.'/invoices/'.$snapId.'/party-snapshot',null,200,
    static fn(array $v):bool=>($v['snapshot']??null)===$snapPartyBefore
        && ($v['snapshot']['name']??null)==='Snapshot party '.$tag);
$t->checkModule('retrying an issued document is rejected',$a,$app,'POST',
    $base.'/invoices/'.$snapId.'/issue',null,409);
$t->checkModule('retry wrote no second snapshot or changed it',$a,$app,'GET',
    $base.'/invoices/'.$snapId.'/party-snapshot',null,200,
    static fn(array $v):bool=>($v['snapshot']??null)===$snapPartyBefore);
$t->checkModule('other space cannot read the party snapshot',$b,$app,'GET',
    $base.'/invoices/'.$snapId.'/party-snapshot',null,404);
$t->checkModule('unknown document has no party snapshot',$a,$app,'GET',
    $base.'/invoices/999999999/party-snapshot',null,404);
// Conflicting issuance (issue #445): a stale expectedVersion and a pre-existing
// snapshot row for the same (space, invoice) both roll the whole issue back.
$conc=$t->checkModule('create disposable draft for conflicting issuance',$a,$app,'POST',$base.'/invoices',
    array_replace($invoicePayload,['number'=>'CONC-'.$tag,
        'lines'=>[['description'=>'Conflict item','quantity'=>1,'unitPriceMinor'=>1000,
            'taxRuleId'=>null]]]),201);
$concId=(int)$conc['id'];
$concState=function() use($t,$a,$app,$base,$concId):array{
    $r=$t->requestModule($a,$app,'GET',$base.'/invoices/'.$concId);
    return ['code'=>$r['code'],'status'=>$r['body']['invoice']['status']??null,
        'version'=>$r['body']['invoice']['version']??null,
        'obligationId'=>$r['body']['obligationId']??null,
        'obligationKey'=>$r['body']['invoice']['obligation_id']??null];
};
$concBefore=$concState();
$t->record('disposable draft is a draft without obligation',
    $concBefore['status']==='draft'&&$concBefore['obligationId']===null,'state',$concBefore);
$t->checkModule('stale expectedVersion issue is a concurrent change',$a,$app,'POST',
    $base.'/invoices/'.$concId.'/issue',['expectedVersion'=>((int)$concBefore['version'])+7],409,
    static fn(array $v):bool=>($v['error']??null)==='invoice_concurrent_change');
$t->record('stale expectedVersion left the draft untouched',$concState()===$concBefore,'state',
    [$concBefore,$concState()]);
$psDb=\OC::$server->get(\OCP\IDBConnection::class);
$psQ=$psDb->getQueryBuilder();
$psInt=\OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT;
$psInserted=$psQ->insert('lfi_party_snapshots')->values([
    'space_id'=>$psQ->createNamedParameter($id,$psInt),
    'invoice_id'=>$psQ->createNamedParameter($concId,$psInt),
    'contact_id'=>$psQ->createNamedParameter((int)$snapContactId,$psInt),
    'snapshot_version'=>$psQ->createNamedParameter(1,$psInt),
    'identity'=>$psQ->createNamedParameter('{}'),
    'content_hash'=>$psQ->createNamedParameter(str_repeat('0',64)),
    'created_by'=>$psQ->createNamedParameter('synthetic-collision'),
    'created_at'=>$psQ->createNamedParameter(time(),$psInt),
])->executeStatement();
$t->record('synthetic pre-existing snapshot row injected to force the unique key',$psInserted===1,
    'inserted rows '.$psInserted);
$t->checkModule('issue colliding with an existing snapshot is a concurrent change',$a,$app,'POST',
    $base.'/invoices/'.$concId.'/issue',null,409,
    static fn(array $v):bool=>($v['error']??null)==='invoice_concurrent_change');
$t->record('colliding issue rolled back: still a draft, no obligation, same version',
    $concState()===$concBefore,'state',[$concBefore,$concState()]);
$psQ=$psDb->getQueryBuilder();
$psRemoved=$psQ->delete('lfi_party_snapshots')
    ->where($psQ->expr()->eq('space_id',$psQ->createNamedParameter($id,$psInt)))
    ->andWhere($psQ->expr()->eq('invoice_id',$psQ->createNamedParameter($concId,$psInt)))
    ->andWhere($psQ->expr()->eq('created_by',$psQ->createNamedParameter('synthetic-collision')))
    ->executeStatement();
$t->record('injected collision row removed',$psRemoved===1,'removed rows '.$psRemoved);
$payment=$t->check('post synthetic invoice bank deposit',$a,'POST',
    $base.'/journals',['debitId'=>$chart['1000'],'creditId'=>$chart['4000'],
        'amountMinor'=>12000,'date'=>$date,'memo'=>'Synthetic invoice settlement',
        'externalKey'=>'inv:bank:'.$tag],201);
$t->checkModule('cannot allocate wrong amount',$a,$app,'POST',
    $base.'/invoices/'.$invoiceId.'/allocations',
    ['journalId'=>(int)$payment['id'],'bankAccountId'=>$chart['1000'],'amountMinor'=>11000],404);
// Period closure (issue #166): an allocation takes the covering period lock
// before the bank account reservation; a new allocation into a closed period
// is denied atomically and leaves the invoice and receivable untouched.
$closeYear=$t->check('define synthetic fiscal year for allocation closure',$a,'POST',$base.'/fiscal-years',
    ['key'=>'fy-2026-inv','label'=>'Synthetic invoicing FY 2026','startsOn'=>'2026-01-01',
        'endsOn'=>'2026-12-31'],201)['year'];
$closeYear=$t->check('define its single period',$a,'POST',$base.'/fiscal-years/'.$closeYear['id'].'/periods',
    ['key'=>'fy-2026-inv-p','label'=>'Synthetic invoicing 2026','startsOn'=>'2026-01-01',
        'endsOn'=>'2026-12-31','expectedRevision'=>$closeYear['revision']],201)['year'];
$closeYear=$t->check('prepare the year for closure',$a,'POST',$base.'/fiscal-years/'.$closeYear['id'].'/prepare',
    ['expectedRevision'=>$closeYear['revision']],200)['year'];
$closePeriod=$closeYear['periods'][0];
$t->check('close the period containing the settlement',$a,'POST',
    $base.'/fiscal-periods/'.$closePeriod['id'].'/close',
    ['expectedRevision'=>$closePeriod['revision'],'reason'=>'Synthetic allocation close'],200);
$t->checkModule('allocation into a closed period is denied',$a,$app,'POST',
    $base.'/invoices/'.$invoiceId.'/allocations',
    ['journalId'=>(int)$payment['id'],'bankAccountId'=>$chart['1000'],'amountMinor'=>12000],409,
    static fn(array $v):bool=>($v['error']??null)==='fiscal_period_closed');
$t->checkModule('denied allocation left the invoice unpaid',$a,$app,'GET',
    $base.'/invoices/'.$invoiceId,null,200,
    static fn(array $v):bool=>($v['invoice']['paid_minor']??null)===0
        && count($v['allocations']??[])===0);
$t->check('reopen so the allocation workflow continues',$a,'POST',
    $base.'/fiscal-periods/'.$closePeriod['id'].'/reopen',
    ['expectedRevision'=>$closePeriod['revision']+1,'reason'=>'Synthetic allocation reopen'],200);
$t->checkModule('link posted bank transaction to invoice',$a,$app,'POST',
    $base.'/invoices/'.$invoiceId.'/allocations',
    ['journalId'=>(int)$payment['id'],'bankAccountId'=>$chart['1000'],'amountMinor'=>12000],201,
    static fn(array $v):bool=>($v['status']??null)==='paid' && ($v['paidMinor']??null)===12000);
$t->checkModule('ledger allocation closes the exact linked receivable', $a,
    'librefinance_obligations', 'GET', $base.'/obligations', null, 200,
    static fn(array $v): bool =>
        count(array_filter($v['obligations'] ?? [],
            static fn(array $row): bool =>
                ($row['linkedInvoiceId'] ?? null) === $invoiceId
                && ($row['status'] ?? null) === 'settled'
                && ($row['paid_minor'] ?? null) === 12000)) === 1);
$t->checkModule('one obligation settlement points to exact ledger journal', $a,
    'librefinance_obligations', 'GET',
    $base.'/obligations/'.$obligationId.'/settlements', null, 200,
    static fn(array $v): bool => count($v['settlements'] ?? []) === 1
        && ($v['settlements'][0]['amount_minor'] ?? null) === 12000
        && ($v['settlements'][0]['journal_id'] ?? null) === (int)$payment['id']);
$t->check('journal linked to commercial invoice cannot be reversed silently',$a,'POST',
    $base.'/journals/'.(int)$payment['id'].'/reverse',null,409,
    static fn(array $v):bool=>($v['error']??null)==='journal_claimed');
$t->checkModule('paid invoice cannot be allocated again',$a,$app,'POST',
    $base.'/invoices/'.$invoiceId.'/allocations',
    ['journalId'=>(int)$payment['id'],'bankAccountId'=>$chart['1000'],'amountMinor'=>12000],409);
$t->checkModule('invoice detail retains journal link',$a,$app,'GET',
    $base.'/invoices/'.$invoiceId,null,200,
    static fn(array $v):bool=>count($v['allocations']??[])===1
        && $v['invoice']['status']==='paid');
// Idempotent allocation retry (issue #378): partial then full payment of a fresh invoice.
$rk=$t->checkModule('create invoice for allocation replay',$a,$app,'POST',
    $base.'/invoices',array_replace($invoicePayload,[
        'number'=>'REPLAY-'.$tag,'lines'=>[['description'=>'Replay','quantity'=>1,
            'unitPriceMinor'=>10000,'taxRuleId'=>(int)$inclusive['id']]]]),201);
$rkId=(int)$rk['id'];
$t->checkModule('issue replay invoice',$a,$app,'POST',$base.'/invoices/'.$rkId.'/issue',null,200);
$depA=$t->check('post partial replay deposit',$a,'POST',$base.'/journals',
    ['debitId'=>$chart['1000'],'creditId'=>$chart['4000'],'amountMinor'=>4000,'date'=>$date,
        'memo'=>'Synthetic replay partial','externalKey'=>'inv:replay:a:'.$tag],201);
$depB=$t->check('post final replay deposit',$a,'POST',$base.'/journals',
    ['debitId'=>$chart['1000'],'creditId'=>$chart['4000'],'amountMinor'=>6000,'date'=>$date,
        'memo'=>'Synthetic replay final','externalKey'=>'inv:replay:b:'.$tag],201);
$keyA='alloc:replay-a-'.$tag;$keyB='alloc:replay-b-'.$tag;
$allocA=['journalId'=>(int)$depA['id'],'bankAccountId'=>$chart['1000'],'amountMinor'=>4000];
$t->checkModule('invalid idempotency key rejected',$a,$app,'POST',
    $base.'/invoices/'.$rkId.'/allocations',$allocA+['operationKey'=>'short'],422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_idempotency_key');
$t->checkModule('other workspace member cannot use the key',$b,$app,'POST',
    $base.'/invoices/'.$rkId.'/allocations',$allocA+['operationKey'=>$keyA],404);
$first=$t->checkModule('keyed partial allocation is created',$a,$app,'POST',
    $base.'/invoices/'.$rkId.'/allocations',$allocA+['operationKey'=>$keyA],201,
    static fn(array $v):bool=>($v['status']??null)==='partially_paid'&&($v['replayed']??null)===false);
$t->checkModule('exact partial replay returns the original allocation',$a,$app,'POST',
    $base.'/invoices/'.$rkId.'/allocations',$allocA+['operationKey'=>$keyA],200,
    static fn(array $v):bool=>($v['replayed']??null)===true&&($v['id']??null)===$first['id']
        &&($v['paidMinor']??null)===4000);
$t->checkModule('changed amount under the same key conflicts',$a,$app,'POST',
    $base.'/invoices/'.$rkId.'/allocations',
    ['amountMinor'=>3999]+$allocA+['operationKey'=>$keyA],409,
    static fn(array $v):bool=>($v['error']??null)==='idempotency_conflict');
$t->checkModule('same key for another journal conflicts',$a,$app,'POST',
    $base.'/invoices/'.$rkId.'/allocations',
    ['journalId'=>(int)$depB['id'],'amountMinor'=>6000]+$allocA+['operationKey'=>$keyA],409,
    static fn(array $v):bool=>($v['error']??null)==='idempotency_conflict');
$t->checkModule('genuine journal conflict keeps its error for a new key',$a,$app,'POST',
    $base.'/invoices/'.$rkId.'/allocations',$allocA+['operationKey'=>'alloc:other-'.$tag],409,
    static fn(array $v):bool=>in_array($v['error']??null,['journal_already_allocated','journal_already_claimed','journal_not_available'],true));
$missingId=$rkId+100000;
$t->checkModule('keyless allocation to a missing document is 404',$a,$app,'POST',
    $base.'/invoices/'.$missingId.'/allocations',$allocA,404,
    static fn(array $v):bool=>($v['error']??null)==='invoice_not_found');
$t->checkModule('new-key allocation to a missing document is 404',$a,$app,'POST',
    $base.'/invoices/'.$missingId.'/allocations',$allocA+['operationKey'=>'alloc:missing-'.$tag],404,
    static fn(array $v):bool=>($v['error']??null)==='invoice_not_found');
$allocB=['journalId'=>(int)$depB['id'],'bankAccountId'=>$chart['1000'],'amountMinor'=>6000];
[$pa,$pb]=$t->parallel(
    ['user'=>$a,'method'=>'POST','path'=>$base.'/invoices/'.$rkId.'/allocations','data'=>$allocB+['operationKey'=>$keyB],'module'=>$app],
    ['user'=>$a,'method'=>'POST','path'=>$base.'/invoices/'.$rkId.'/allocations','data'=>$allocB+['operationKey'=>$keyB],'module'=>$app],
);
$pc=[$pa['code'],$pb['code']];sort($pc);
$t->record('concurrent identical keyed allocations create exactly one allocation',
    $pc===[200,201]
        &&((($pa['code']===200?$pa:$pb)['body']['replayed']??null)===true)
        &&((($pa['code']===201?$pa:$pb)['body']['replayed']??null)===false),'codes '.implode(',',$pc),['one'=>$pa,'two'=>$pb]);
$t->checkModule('replay after full payment is still a replay',$a,$app,'POST',
    $base.'/invoices/'.$rkId.'/allocations',$allocB+['operationKey'=>$keyB],200,
    static fn(array $v):bool=>($v['replayed']??null)===true&&($v['status']??null)==='paid');
$t->checkModule('replay changed nothing: two allocations, paid in full',$a,$app,'GET',
    $base.'/invoices/'.$rkId,null,200,
    static fn(array $v):bool=>count($v['allocations']??[])===2
        &&($v['invoice']['paid_minor']??null)===10000&&$v['invoice']['status']==='paid');
// Replay is side-effect free: audit rows, allocations, version, paid amount and status
// are compared before and after, including a replay inside a closed fiscal period.
$rdb=\OC::$server->get(\OCP\IDBConnection::class);$rInt=\OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT;
$rkState=static function() use($rdb,$rInt,$id,$rkId):array{
    $count=static function(string $table) use($rdb,$rInt,$id,$rkId):int{
        $q=$rdb->getQueryBuilder();
        $q->select($q->func()->count('*','n'))->from($table)
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($id,$rInt)))
            ->andWhere($q->expr()->eq('invoice_id',$q->createNamedParameter($rkId,$rInt)));
        return (int)$q->executeQuery()->fetchOne();
    };
    $q=$rdb->getQueryBuilder();
    $q->select('version','paid_minor','status')->from('lfi_invoices')
        ->where($q->expr()->eq('id',$q->createNamedParameter($rkId,$rInt)))
        ->andWhere($q->expr()->eq('space_id',$q->createNamedParameter($id,$rInt)));
    $row=$q->executeQuery()->fetchAssociative()?:[];
    return ['audit'=>$count('lfi_audit'),'allocations'=>$count('lfi_allocations'),
        'version'=>(int)($row['version']??-1),'paid'=>(int)($row['paid_minor']??-1),
        'status'=>(string)($row['status']??'')];
};
$rkBefore=$rkState();
$t->record('replay baseline has two allocations and a paid invoice',
    $rkBefore['allocations']===2&&$rkBefore['paid']===10000&&$rkBefore['status']==='paid'&&$rkBefore['audit']>=2,
    'state',$rkBefore);
$t->checkModule('exact replay of the first key leaves the invoice untouched',$a,$app,'POST',
    $base.'/invoices/'.$rkId.'/allocations',$allocA+['operationKey'=>$keyA],200,
    static fn(array $v):bool=>($v['replayed']??null)===true&&($v['id']??null)===$first['id']);
$t->record('replay changed no audit row, allocation, version, amount or status',
    $rkState()===$rkBefore,'state',[$rkBefore,$rkState()]);
// Replay after the covering fiscal period is closed: the stored allocation is
// returned (200, replayed=true) and nothing is written.
$t->check('close the covering period again before replaying',$a,'POST',
    $base.'/fiscal-periods/'.$closePeriod['id'].'/close',
    ['expectedRevision'=>$closePeriod['revision']+2,'reason'=>'Synthetic replay close'],200);
$t->checkModule('keyed replay after period closure returns the original allocation',$a,$app,'POST',
    $base.'/invoices/'.$rkId.'/allocations',$allocA+['operationKey'=>$keyA],200,
    static fn(array $v):bool=>($v['replayed']??null)===true&&($v['id']??null)===$first['id']);
$t->checkModule('final-allocation replay after period closure is still a replay',$a,$app,'POST',
    $base.'/invoices/'.$rkId.'/allocations',$allocB+['operationKey'=>$keyB],200,
    static fn(array $v):bool=>($v['replayed']??null)===true&&($v['status']??null)==='paid');
$t->checkModule('changed payload after period closure still conflicts',$a,$app,'POST',
    $base.'/invoices/'.$rkId.'/allocations',['amountMinor'=>3999]+$allocA+['operationKey'=>$keyA],409,
    static fn(array $v):bool=>($v['error']??null)==='idempotency_conflict');
$t->record('replays inside a closed period changed no audit, allocation, version, amount or status',
    $rkState()===$rkBefore,'state',[$rkBefore,$rkState()]);
$t->check('reopen the covering period after the replay check',$a,'POST',
    $base.'/fiscal-periods/'.$closePeriod['id'].'/reopen',
    ['expectedRevision'=>$closePeriod['revision']+3,'reason'=>'Synthetic replay reopen'],200);
$t->checkModule('inclusive VAT decomposed without float',$a,$app,'POST',
    $base.'/invoices',array_replace($invoicePayload,[
        'number'=>'INCL-'.$tag,'lines'=>[['description'=>'Inclusive','quantity'=>1,
            'unitPriceMinor'=>10000,'taxRuleId'=>(int)$inclusive['id']]]]),201,
    static fn(array $v):bool=>($v['totalMinor']??null)===10000
        && ($v['taxMinor']??null)===1667 && ($v['subtotalMinor']??null)===8333);
$t->checkModule('withholding reduces net amount',$a,$app,'POST',
    $base.'/invoices',array_replace($invoicePayload,[
        'number'=>'WHT-'.$tag,'country'=>'BR','lines'=>[['description'=>'Withheld','quantity'=>1,
            'unitPriceMinor'=>10000,'taxRuleId'=>(int)$withholding['id']]]]),201,
    static fn(array $v):bool=>($v['totalMinor']??null)===9500
        && ($v['withheldMinor']??null)===500);
$t->checkModule('tax jurisdiction mismatch denied',$a,$app,'POST',
    $base.'/invoices',array_replace($invoicePayload,[
        'number'=>'REGION-'.$tag,'country'=>'BR']),422,
    static fn(array $v):bool=>($v['error']??null)==='tax_jurisdiction_mismatch');
$t->checkModule('invalid issue date rejected',$a,$app,'POST',
    $base.'/invoices',array_replace($invoicePayload,[
        'number'=>'DATE-'.$tag,'issueOn'=>'2026-02-30']),422);
$t->checkModule('cross-space contact denied',$a,$app,'POST',
    $base.'/invoices',array_replace($invoicePayload,[
        'number'=>'CONTACT-'.$tag,'contactId'=>999999]),404);
$t->checkModule('B denied creating invoice',$b,$app,'POST',$base.'/invoices',
    array_replace($invoicePayload,['number'=>'INTRUDER-'.$tag]),404);
$t->check('grant invoice viewer',$a,'POST',$base.'/members',['uid'=>$b,'role'=>'viewer'],200);
$t->checkModule('viewer sees invoices',$b,$app,'GET',$base.'/invoices',null,200);
$t->checkModule('viewer cannot create tax rules',$b,$app,'POST',
    $base.'/tax-rules',array_replace($baseTax,['code'=>'VIEW_'.$tag]),403);
$t->checkModule('viewer cannot issue invoice',$b,$app,'POST',
    $base.'/invoices/'.$invoiceId.'/issue',null,403);
// A viewer holding a valid key is denied before any replay lookup: no allocation is returned.
$t->checkModule('viewer cannot replay a keyed allocation',$b,$app,'POST',
    $base.'/invoices/'.$rkId.'/allocations',$allocA+['operationKey'=>$keyA],403,
    static fn(array $v):bool=>!array_key_exists('id',$v)&&!array_key_exists('replayed',$v));
$t->checkModule('viewer cannot create a new keyed allocation',$b,$app,'POST',
    $base.'/invoices/'.$rkId.'/allocations',$allocB+['operationKey'=>'alloc:viewer-'.$tag],403,
    static fn(array $v):bool=>!array_key_exists('id',$v)&&!array_key_exists('replayed',$v));
// No role below viewer exists, so invoice.read is denied through the module gate.
$t->check('disable invoicing to deny party snapshot reads',$a,'PUT',$base.'/modules/'.$app,
    ['enabled'=>false],200);
$noSnapshotLeak=static fn(array $v):bool=>($v['error']??null)==='module_disabled'
    &&!array_key_exists('snapshot',$v)&&!array_key_exists('status',$v)
    &&!array_key_exists('contactId',$v)&&!array_key_exists('name',$v)
    &&!array_key_exists('taxId',$v)&&!array_key_exists('email',$v);
$t->checkModule('owner denied party snapshot while invoicing is disabled',$a,$app,'GET',
    $base.'/invoices/'.$snapId.'/party-snapshot',null,403,$noSnapshotLeak);
$t->checkModule('viewer denied party snapshot while invoicing is disabled',$b,$app,'GET',
    $base.'/invoices/'.$snapId.'/party-snapshot',null,403,$noSnapshotLeak);
$t->check('reactivate invoicing after party snapshot denial',$a,'PUT',$base.'/modules/'.$app,
    ['enabled'=>true],200);
$t->checkModule('party snapshot readable again after reactivation',$b,$app,'GET',
    $base.'/invoices/'.$snapId.'/party-snapshot',null,200,
    static fn(array $v):bool=>($v['status']??null)==='verified');
$t->check('revoke invoice viewer',$a,'DELETE',$base.'/members/'.$b,null,200);
$t->checkModule('revoked viewer cannot see invoices',$b,$app,'GET',$base.'/invoices',null,404);
$t->checkModule('revoked member cannot read the party snapshot',$b,$app,'GET',
    $base.'/invoices/'.$snapId.'/party-snapshot',null,404,
    static fn(array $v):bool=>!array_key_exists('snapshot',$v)&&!array_key_exists('status',$v));
$t->checkModule('revoked member cannot replay a keyed allocation',$b,$app,'POST',
    $base.'/invoices/'.$rkId.'/allocations',$allocA+['operationKey'=>$keyA],404,
    static fn(array $v):bool=>!array_key_exists('id',$v)&&!array_key_exists('replayed',$v));
$t->record('denied callers changed no audit, allocation, version, amount or status',
    $rkState()===$rkBefore,'state',[$rkBefore,$rkState()]);

// A commercial document issued in the historical seven-app layout must
// NOT be guessed into an unrelated title/settlement. Simulate the exact
// legacy state by creating a valid draft and upgrading its state directly
// in this disposable test database, without executing the new issue path.
$old = $t->checkModule('make synthetic pre-consolidation invoice draft',
    $a, $app, 'POST', $base.'/invoices',
    array_replace($invoicePayload, ['number'=>'LEG-'.$tag,
        'lines'=>[['description'=>'Legacy item','quantity'=>1,
            'unitPriceMinor'=>1000,'taxRuleId'=>null]]]), 201);

$db = \OC::$server->get(\OCP\IDBConnection::class);
$q = $db->getQueryBuilder();
$changed = $q->update('lfi_invoices')
    ->set('status', $q->createNamedParameter('issued'))
    ->set('version', $q->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
    ->set('issued_at', $q->createNamedParameter(time(), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
    ->where($q->expr()->eq('id',
        $q->createNamedParameter((int)$old['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->andWhere($q->expr()->eq('space_id',
        $q->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->andWhere($q->expr()->eq('status', $q->createNamedParameter('draft')))
    ->executeStatement();
$t->record('legacy issued invoice state created only in synthetic database',
    $changed===1, 'updated rows '.$changed);
$t->checkModule('historical issued invoice has no invented link', $a, $app,
    'GET', $base.'/invoices/'.$old['id'], null, 200,
    static fn(array $v): bool => ($v['obligationId'] ?? null) === null
        && $v['invoice']['status'] === 'issued'
        && $v['allocations'] === []);
// No backfill from the live contact: a legacy issued document stays unknown.
$t->checkModule('legacy issued invoice party snapshot is unknown without identity', $a, $app,
    'GET', $base.'/invoices/'.$old['id'].'/party-snapshot', null, 200,
    static fn(array $v): bool => ($v['status'] ?? null) === 'unknown'
        && array_key_exists('snapshot', $v) && $v['snapshot'] === null);
$t->checkModule('legacy unlinked issued invoice remains actionable without invented debt',
    $a, $app, 'GET', $base.'/invoices?status=attention', null, 200,
    static fn(array $v):bool=>count(array_filter($v['invoices']??[],
        static fn(array $row):bool=>(int)$row['id']===(int)$old['id']
            && $row['status']==='issued'))===1
        && count(array_filter($v['invoices']??[],
            static fn(array $row):bool=>(int)$row['id']===$invoiceId))===0);
$oldJournal = $t->check('post distinct legacy bank settlement candidate',
    $a, 'POST', $base.'/journals',
    ['debitId'=>$chart['1000'],'creditId'=>$chart['4000'],
        'amountMinor'=>1000,'date'=>$date,'memo'=>'Legacy invoice candidate',
        'externalKey'=>'legacy:bank:'.$tag], 201);
$t->checkModule('legacy invoice cannot allocate without verified obligation', $a,
    $app, 'POST', $base.'/invoices/'.$old['id'].'/allocations',
    ['journalId'=>(int)$oldJournal['id'], 'bankAccountId'=>$chart['1000'],
        'amountMinor'=>1000], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invoice_obligation_unlinked');
$t->checkModule('rejected allocation does not modify legacy invoice or ledger refs',
    $a, $app, 'GET', $base.'/invoices/'.$old['id'], null, 200,
    static fn(array $v): bool => $v['invoice']['paid_minor'] === 0
        && $v['allocations'] === []);
$t->check('failed legacy allocation did not claim the bank journal', $a,
    'POST', $base.'/journals/'.(int)$oldJournal['id'].'/reverse',
    null, 200, static fn(array $v): bool => ($v['replayed'] ?? null) === false);

$periodSpace = $t->check('create period workspace', $a, 'POST', '/spaces', [
    'name' => 'Synthetic invoice period',
    'kind' => 'organization',
    'currency' => 'BRL',
], 201);
$periodBase = '/spaces/' . (int)$periodSpace['id'];

$periodClient = $t->check('create period client', $a, 'POST', $periodBase . '/contacts', [
    'name' => 'Period client',
    'kind' => 'both',
], 201);
$periodClientDid = (int)$periodClient['id'];

$periodPayload1 = [
    'number' => 'PINV1-' . $tag,
    'kind' => 'invoice',
    'contactId' => $periodClientDid,
    'issueOn' => '2026-03-10',
    'dueOn' => '2026-12-20',
    'country' => 'GB',
    'lines' => [
        ['description' => 'Synthetic consultation 1', 'quantity' => 1, 'unitPriceMinor' => 10000, 'taxRuleId' => null],
    ],
];

$periodPayload2 = [
    'number' => 'PINV2-' . $tag,
    'kind' => 'invoice',
    'contactId' => $periodClientDid,
    'issueOn' => '2026-03-20',
    'dueOn' => '2026-12-20',
    'country' => 'GB',
    'lines' => [
        ['description' => 'Synthetic consultation 2', 'quantity' => 1, 'unitPriceMinor' => 10000, 'taxRuleId' => null],
    ],
];

$inv1 = $t->checkModule('create period invoice one', $a, $app, 'POST', $periodBase . '/invoices', $periodPayload1, 201,
    static fn(array $v): bool => ($v['status'] ?? null) === 'draft' && ($v['totalMinor'] ?? null) === 10000);
$inv2 = $t->checkModule('create period invoice two', $a, $app, 'POST', $periodBase . '/invoices', $periodPayload2, 201,
    static fn(array $v): bool => ($v['status'] ?? null) === 'draft' && ($v['totalMinor'] ?? null) === 10000);

$inv1Id = (int)$inv1['id'];
$inv2Id = (int)$inv2['id'];

$t->checkModule('period inclusive same day match', $a, $app, 'GET',
    $periodBase . '/invoices?issueFrom=2026-03-10&issueThrough=2026-03-10', null, 200,
    static fn(array $v): bool => count($v['invoices'] ?? []) === 1 && (int)$v['invoices'][0]['id'] === $inv1Id);

$t->checkModule('period both bounds match both', $a, $app, 'GET',
    $periodBase . '/invoices?issueFrom=2026-03-01&issueThrough=2026-03-31', null, 200,
    static fn(array $v): bool => count($v['invoices'] ?? []) === 2);

$t->checkModule('period from only bound', $a, $app, 'GET',
    $periodBase . '/invoices?issueFrom=2026-03-15', null, 200,
    static fn(array $v): bool => count($v['invoices'] ?? []) === 1 && (int)$v['invoices'][0]['id'] === $inv2Id);

$t->checkModule('period through only bound', $a, $app, 'GET',
    $periodBase . '/invoices?issueThrough=2026-03-15', null, 200,
    static fn(array $v): bool => count($v['invoices'] ?? []) === 1 && (int)$v['invoices'][0]['id'] === $inv1Id);

$t->checkModule('period composition with kind status and afterId cursor', $a, $app, 'GET',
    $periodBase . '/invoices?kind=invoice&status=draft&issueFrom=2026-03-01&afterId=' . $inv1Id, null, 200,
    static fn(array $v): bool => count($v['invoices'] ?? []) === 1 && (int)$v['invoices'][0]['id'] === $inv2Id);

$t->checkModule('invalid issueFrom date format', $a, $app, 'GET',
    $periodBase . '/invoices?issueFrom=2026-02-30', null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_invoice_period');

$t->checkModule('year zero issueThrough date rejected', $a, $app, 'GET',
    $periodBase . '/invoices?issueThrough=0000-01-01', null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_invoice_period');

$t->checkModule('reversed issue period bounds rejected', $a, $app, 'GET',
    $periodBase . '/invoices?issueFrom=2026-03-25&issueThrough=2026-03-10', null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_invoice_period');

$t->checkModule('outsider denied period space invoices with bounds', $b, $app, 'GET',
    $periodBase . '/invoices?issueFrom=2026-03-01', null, 404);

$t->checkModule('terminal newline date rejected', $a, $app, 'GET',
    $periodBase . '/invoices?issueFrom=2026-03-10%0A', null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_invoice_period');


// List filters beyond kind, status and issue period; all applied before pagination.
$secondClient = $t->check('create second period client', $a, 'POST', $periodBase . '/contacts', [
    'name' => 'Synthetic Second Client',
    'kind' => 'both',
], 201);
$inv3 = $t->checkModule('create larger invoice for another client', $a, $app, 'POST', $periodBase . '/invoices',
    array_replace($periodPayload1, ['number' => 'PINV3-' . $tag, 'contactId' => (int)$secondClient['id'],
        'issueOn' => '2026-04-05', 'dueOn' => '2027-01-15',
        'lines' => [['description' => 'Synthetic project', 'quantity' => 1, 'unitPriceMinor' => 25000, 'taxRuleId' => null]]]),
    201, static fn(array $v): bool => ($v['totalMinor'] ?? null) === 25000);
$inv3Id = (int)$inv3['id'];
$listIds = static fn(array $v): array => array_map(static fn(array $row): int => (int)$row['id'], $v['invoices'] ?? []);
$t->checkModule('search finds the document number', $a, $app, 'GET',
    $periodBase . '/invoices?search=' . rawurlencode('pinv2-' . $tag), null, 200,
    static fn(array $v): bool => $listIds($v) === [$inv2Id]);
$t->checkModule('search finds the contact name, ignoring case', $a, $app, 'GET',
    $periodBase . '/invoices?search=second%20client', null, 200,
    static fn(array $v): bool => $listIds($v) === [$inv3Id]);
$t->checkModule('contact filter', $a, $app, 'GET',
    $periodBase . '/invoices?contactId=' . $periodClientDid, null, 200,
    static fn(array $v): bool => $listIds($v) === [$inv1Id, $inv2Id]);
$t->checkModule('due period from', $a, $app, 'GET',
    $periodBase . '/invoices?dueFrom=2027-01-01', null, 200,
    static fn(array $v): bool => $listIds($v) === [$inv3Id]);
$t->checkModule('due period through', $a, $app, 'GET',
    $periodBase . '/invoices?dueThrough=2026-12-31', null, 200,
    static fn(array $v): bool => $listIds($v) === [$inv1Id, $inv2Id]);
$t->checkModule('minimum total', $a, $app, 'GET',
    $periodBase . '/invoices?amountMin=20000', null, 200,
    static fn(array $v): bool => $listIds($v) === [$inv3Id]);
$t->checkModule('maximum total composes with search and cursor', $a, $app, 'GET',
    $periodBase . '/invoices?amountMax=15000&search=pinv&afterId=' . $inv1Id, null, 200,
    static fn(array $v): bool => $listIds($v) === [$inv2Id]);
$t->checkModule('contact "is not" keeps the other documents', $a, $app, 'GET',
    $periodBase . '/invoices?exclude=contact&contactId=' . $periodClientDid, null, 200,
    static fn(array $v): bool => $listIds($v) === [$inv3Id]);
$t->checkModule('total "not between" keeps the documents outside the range', $a, $app, 'GET',
    $periodBase . '/invoices?exclude=amount&amountMin=20000', null, 200,
    static fn(array $v): bool => $listIds($v) === [$inv1Id, $inv2Id]);
$t->checkModule('an exclusion without its filter changes nothing', $a, $app, 'GET',
    $periodBase . '/invoices?exclude=category', null, 200,
    static fn(array $v): bool => $listIds($v) === [$inv1Id, $inv2Id, $inv3Id]);
$t->checkModule('an unknown exclusion is rejected', $a, $app, 'GET',
    $periodBase . '/invoices?exclude=status', null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_invoice_filter');
$t->checkModule('reversed amount range rejected', $a, $app, 'GET',
    $periodBase . '/invoices?amountMin=30000&amountMax=1000', null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_invoice_filter');
$t->checkModule('negative contact rejected', $a, $app, 'GET',
    $periodBase . '/invoices?contactId=-1', null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_invoice_filter');
$t->checkModule('overlong search rejected', $a, $app, 'GET',
    $periodBase . '/invoices?search=' . str_repeat('x', 121), null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_invoice_filter');
$t->checkModule('reversed due period rejected', $a, $app, 'GET',
    $periodBase . '/invoices?dueFrom=2027-02-01&dueThrough=2027-01-01', null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_invoice_period');
$t->checkModule('outsider denied filtered invoices', $b, $app, 'GET',
    $periodBase . '/invoices?contactId=' . $periodClientDid, null, 404);

// Latest due date first, ties by id; the cursor carries the last due date and id.
$t->checkModule('recent order lists the latest due date first', $a, $app, 'GET',
    $periodBase . '/invoices?order=recent&search=pinv', null, 200,
    static fn(array $v): bool => $listIds($v) === [$inv3Id, $inv2Id, $inv1Id]
        && array_key_exists('nextAfterDue', $v) && $v['nextAfterDue'] === null);
$t->checkModule('recent order continues after the due date and id cursor', $a, $app, 'GET',
    $periodBase . '/invoices?order=recent&search=pinv&afterId=' . $inv2Id . '&afterDue=2026-12-20', null, 200,
    static fn(array $v): bool => $listIds($v) === [$inv1Id]);
$t->checkModule('recent order cursor needs its due date', $a, $app, 'GET',
    $periodBase . '/invoices?order=recent&afterId=' . $inv2Id, null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_cursor');
// Any listed column sorts on the server, either way; ties by id in the same direction.
foreach ([
    'total_desc' => [$inv3Id, $inv2Id, $inv1Id], 'total_asc' => [$inv1Id, $inv2Id, $inv3Id],
    'issue_asc' => [$inv1Id, $inv2Id, $inv3Id], 'number_desc' => [$inv3Id, $inv2Id, $inv1Id],
    'due_asc' => [$inv1Id, $inv2Id, $inv3Id], 'due_desc' => [$inv3Id, $inv2Id, $inv1Id],
    'paid_asc' => [$inv1Id, $inv2Id, $inv3Id],
] as $order => $expected) {
    $t->checkModule('order ' . $order, $a, $app, 'GET',
        $periodBase . '/invoices?order=' . $order . '&search=pinv', null, 200,
        static fn(array $v): bool => $listIds($v) === $expected && $v['nextAfterKey'] === null);
}
$t->checkModule('total order continues after the total and id cursor', $a, $app, 'GET',
    $periodBase . '/invoices?order=total_asc&search=pinv&afterId=' . $inv1Id . '&afterKey=10000', null, 200,
    static fn(array $v): bool => $listIds($v) === [$inv2Id, $inv3Id]);
$t->checkModule('number order continues after the number cursor', $a, $app, 'GET',
    $periodBase . '/invoices?order=number_desc&search=pinv&afterId=' . $inv3Id . '&afterKey='
        . rawurlencode(strtoupper('PINV3-' . $tag)), null, 200,
    static fn(array $v): bool => $listIds($v) === [$inv2Id, $inv1Id]);
// Names sort by the contact's name; equal keys keep the id order of the direction.
$t->checkModule('order by customer or supplier', $a, $app, 'GET',
    $periodBase . '/invoices?order=contact_asc&search=pinv', null, 200,
    static fn(array $v): bool => $listIds($v) === [$inv1Id, $inv2Id, $inv3Id]);
$t->checkModule('order by customer or supplier, descending', $a, $app, 'GET',
    $periodBase . '/invoices?order=contact_desc&search=pinv', null, 200,
    static fn(array $v): bool => $listIds($v) === [$inv3Id, $inv2Id, $inv1Id]);
$t->checkModule('contact order continues after the name cursor', $a, $app, 'GET',
    $periodBase . '/invoices?order=contact_asc&search=pinv&afterId=' . $inv2Id . '&afterKey=period%20client', null, 200,
    static fn(array $v): bool => $listIds($v) === [$inv3Id]);
foreach (['kind_desc' => [$inv3Id, $inv2Id, $inv1Id], 'status_asc' => [$inv1Id, $inv2Id, $inv3Id],
    'category_desc' => [$inv3Id, $inv2Id, $inv1Id]] as $order => $expected) {
    $t->checkModule('order ' . $order . ' with equal keys', $a, $app, 'GET',
        $periodBase . '/invoices?order=' . $order . '&search=pinv', null, 200,
        static fn(array $v): bool => $listIds($v) === $expected);
}
$t->checkModule('a status cursor is a workflow step', $a, $app, 'GET',
    $periodBase . '/invoices?order=status_asc&afterId=' . $inv1Id . '&afterKey=draft', null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_cursor');
$t->checkModule('a total cursor must be a number', $a, $app, 'GET',
    $periodBase . '/invoices?order=total_asc&afterId=' . $inv1Id . '&afterKey=ten', null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_cursor');
$t->checkModule('unknown order rejected', $a, $app, 'GET',
    $periodBase . '/invoices?order=total', null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_invoice_filter');


// Commercial duplicate review is advisory and scoped before pagination.
$dupSpace = $t->check('create duplicate review workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic duplicate review', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$dupBase = '/spaces/' . $dupSpace['id'];
$party = $t->check('create duplicate review supplier', $a, 'POST', $dupBase . '/contacts',
    ['name' => 'Synthetic supplier A', 'kind' => 'vendor'], 201);
$otherParty = $t->check('create independent supplier', $a, 'POST', $dupBase . '/contacts',
    ['name' => 'Synthetic supplier B', 'kind' => 'vendor'], 201);
$dupPayload = [
    'number' => 'REFERENCE-A', 'kind' => 'bill', 'contactId' => (int)$party['id'],
    'issueOn' => '2026-11-20', 'dueOn' => '2026-12-20', 'country' => 'BR',
    'lines' => [['description' => 'Synthetic supplier document', 'quantity' => 1,
        'unitPriceMinor' => 12345, 'taxRuleId' => null]],
];
$original = $t->checkModule('create original supplier document', $a, $app, 'POST',
    $dupBase . '/invoices', $dupPayload, 201);
$near = $t->checkModule('same party exact total at inclusive lower date boundary', $a, $app, 'POST',
    $dupBase . '/invoices', array_replace($dupPayload,
        ['number' => 'REFERENCE-B', 'issueOn' => '2026-11-17']), 201);
$far = $t->checkModule('same party total outside date window', $a, $app, 'POST',
    $dupBase . '/invoices', array_replace($dupPayload,
        ['number' => 'REFERENCE-FAR', 'issueOn' => '2026-11-16']), 201);
$distinct = $t->checkModule('same date different amount', $a, $app, 'POST',
    $dupBase . '/invoices', array_replace($dupPayload, [
        'number' => 'REFERENCE-DISTINCT',
        'lines' => [['description' => 'Synthetic distinct purchase', 'quantity' => 1, 'unitPriceMinor' => 12346]],
    ]), 201);
$unrelated = $t->checkModule('different supplier same amount and date', $a, $app, 'POST',
    $dupBase . '/invoices', array_replace($dupPayload,
        ['number' => 'REFERENCE-OTHER', 'contactId' => (int)$otherParty['id']]), 201);
$wrongKind = $t->checkModule('different commercial kind same reference and amount', $a, $app, 'POST',
    $dupBase . '/invoices', array_replace($dupPayload, ['kind' => 'invoice']), 201);
$evidence = ['kind' => 'bill', 'contactId' => (int)$party['id'], 'reference' => 'reference-a',
    'issueOn' => '2026-11-20', 'totalMinor' => '12345'];
$lookup = static fn(array $fields): string => $dupBase . '/invoice-duplicate-candidates?' . http_build_query($fields);
$t->checkModule('same reference is advisory, not an origin identity', $a, $app, 'GET',
    $lookup($evidence), null, 200, static fn(array $v): bool =>
        $v['status'] === 'candidates' && $v['knownDocumentId'] === null
        && $v['originIdentityStatus'] === 'not_supplied' && $v['originMatch'] === null
        && $v['candidates'][0]['origin'] === ['status' => 'unknown', 'identities' => []]
        && array_column($v['candidates'], 'id') === [$original['id'], $near['id']]
        && $v['candidates'][0]['classification'] === 'possible_duplicate'
        && $v['candidates'][0]['matchReasons'] === ['same_reference', 'same_total', 'same_issue_date']
        && $v['candidates'][1]['matchReasons'] === ['same_total', 'near_issue_date']);
$t->checkModule('same reference alone can find a candidate even with different date and total', $a, $app, 'GET',
    $lookup(array_replace($evidence, ['issueOn' => '2026-12-01', 'totalMinor' => '555'])), null, 200,
    static fn(array $v): bool => array_column($v['candidates'], 'id') === [$original['id']]
        && $v['candidates'][0]['matchReasons'] === ['same_reference']);
$t->checkModule('same reference with different supplier never returns the original', $a, $app, 'GET',
    $lookup(array_replace($evidence, ['contactId' => (int)$otherParty['id']])), null, 200,
    static fn(array $v): bool => array_column($v['candidates'], 'id') === [$unrelated['id']]);
$t->checkModule('different supplier reference-only lookup has no candidate', $a, $app, 'GET',
    $lookup(['kind' => 'bill', 'contactId' => (int)$otherParty['id'], 'reference' => 'REFERENCE-A']), null, 200,
    static fn(array $v): bool => $v['status'] === 'no_candidate' && $v['candidates'] === []);
$t->checkModule('distinct reference and amount is not automatically suspicious', $a, $app, 'GET',
    $lookup(array_replace($evidence, ['reference' => 'NEW-REFERENCE', 'totalMinor' => '999'])), null, 200,
    static fn(array $v): bool => $v['status'] === 'no_candidate' && $v['candidates'] === []);
$t->checkModule('missing party is incomplete evidence', $a, $app, 'GET',
    $lookup(['kind' => 'bill', 'reference' => 'REFERENCE-A']), null, 200,
    static fn(array $v): bool => $v['status'] === 'incomplete_evidence' && $v['candidates'] === []);
$t->checkModule('date alone is incomplete evidence', $a, $app, 'GET',
    $lookup(['kind' => 'bill', 'contactId' => (int)$party['id'], 'issueOn' => '2026-11-20']), null, 200,
    static fn(array $v): bool => $v['status'] === 'incomplete_evidence');
$t->checkModule('detail mode derives stored evidence and excludes itself', $a, $app, 'GET',
    $lookup(['invoiceId' => $original['id']]), null, 200,
    static fn(array $v): bool => $v['knownDocumentId'] === $original['id']
        && array_column($v['candidates'], 'id') === [$near['id']]);
$t->checkModule('detail mode rejects evidence overrides', $a, $app, 'GET',
    $lookup(['invoiceId' => $original['id'], 'contactId' => $otherParty['id']]), null, 422);
$t->checkModule('cross-workspace document ID denied', $a, $app, 'GET',
    $lookup(['invoiceId' => $invoiceId]), null, 404);
$t->checkModule('cross-workspace contact ID denied', $a, $app, 'GET',
    $lookup(array_replace($evidence, ['contactId' => $cId])), null, 404);
$t->checkModule('outsider denied duplicate evidence lookup', $b, $app, 'GET',
    $lookup($evidence), null, 404);
$t->checkModule('outsider denied duplicate detail lookup', $b, $app, 'GET',
    $lookup(['invoiceId' => $original['id']]), null, 404);
foreach (['1.25', '-1', '9000000000001', '01', '0', '1e2'] as $invalid) {
    $t->checkModule('reject noncanonical or out-of-range amount ' . $invalid, $a, $app, 'GET',
        $lookup(array_replace($evidence, ['totalMinor' => $invalid])), null, 422);
}
foreach (['2026-02-30', '0000-01-01', "2026-11-20\n"] as $invalid) {
    $t->checkModule('reject invalid calendar date ' . json_encode($invalid), $a, $app, 'GET',
        $lookup(array_replace($evidence, ['issueOn' => $invalid])), null, 422);
}
$t->checkModule('negative cursor rejected', $a, $app, 'GET',
    $lookup($evidence + ['afterId' => -1]), null, 422);
$t->checkModule('calendar lower bound is supported without year zero', $a, $app, 'GET',
    $lookup(array_replace($evidence, ['reference' => '', 'issueOn' => '0001-01-01'])), null, 200,
    static fn(array $v): bool => $v['status'] === 'no_candidate');
$t->checkModule('calendar upper bound is supported without year 10000', $a, $app, 'GET',
    $lookup(array_replace($evidence, ['reference' => '', 'issueOn' => '9999-12-31'])), null, 200,
    static fn(array $v): bool => $v['status'] === 'no_candidate');

$expectedIds = [(int)$original['id'], (int)$near['id']];
for ($i = 0; $i < 49; $i++) {
    $candidate = $t->checkModule('create scoped candidate ' . $i, $a, $app, 'POST',
        $dupBase . '/invoices', array_replace($dupPayload, ['number' => 'REFERENCE-PAGE-' . $i]), 201);
    $expectedIds[] = (int)$candidate['id'];
}
$readState = static function () use ($t, $a, $app, $dupBase, $original): array {
    $documents = [];
    $cursor = 0;
    do {
        $page = $t->requestModule($a, $app, 'GET', $dupBase . '/invoices?afterId=' . $cursor);
        if ($page['code'] !== 200) {
            throw new RuntimeException('Cannot read synthetic document state');
        }
        $documents = [...$documents, ...$page['body']['invoices']];
        $cursor = $page['body']['nextAfterId'];
    } while ($cursor !== null);
    return [
        'documents' => $documents,
        'detail' => $t->requestModule($a, $app, 'GET', $dupBase . '/invoices/' . $original['id']),
        'journals' => $t->request($a, 'GET', $dupBase . '/journals'),
        'accounts' => $t->request($a, 'GET', $dupBase . '/accounts'),
        'obligations' => $t->request($a, 'GET', $dupBase . '/obligations'),
    ];
};
// Origin identities are recorded through the native endpoint before the
// before/after snapshot; identity and native document ID stay separate.
$originKey = ['sourceNamespace' => 'erp', 'sourceCompany' => 'COMP-1', 'resource' => 'bill',
    'sourceRecordId' => 'SRC-100'];
$recordedOrigin = $t->checkModule('record origin identity of the original', $a, $app, 'POST',
    $dupBase . '/invoices/' . $original['id'] . '/origin-identity', $originKey, 201);
$t->checkModule('record origin identity of the other supplier document', $a, $app, 'POST',
    $dupBase . '/invoices/' . $unrelated['id'] . '/origin-identity',
    array_replace($originKey, ['sourceRecordId' => 'SRC-200']), 201);
$beforeReview = $readState();
$t->checkModule('exact origin match is verified and separate from possible duplicates', $a, $app, 'GET',
    $lookup($evidence + $originKey), null, 200, static fn(array $v): bool =>
        $v['originIdentityStatus'] === 'verified_exact'
        && $v['originMatch']['invoiceId'] === $original['id']
        && $v['originMatch']['identity']['sourceRecordId'] === 'SRC-100'
        && $v['originMatch']['identity']['id'] === $recordedOrigin['identity']['id']
        && !in_array($original['id'], array_column($v['candidates'], 'id'), true)
        && $v['candidates'][0]['classification'] === 'possible_duplicate'
        && $v['candidates'][0]['origin'] === ['status' => 'unknown', 'identities' => []]);
$t->checkModule('exact origin match is not hidden by incomplete evidence', $a, $app, 'GET',
    $lookup($originKey), null, 200, static fn(array $v): bool =>
        $v['originIdentityStatus'] === 'verified_exact' && $v['status'] === 'no_candidate'
        && $v['originMatch']['invoiceId'] === $original['id']);
foreach (['sourceCompany' => 'COMP-2', 'sourceNamespace' => 'other', 'resource' => 'invoice',
    'sourceRecordId' => 'SRC-101'] as $part => $wrong) {
    $t->checkModule('wrong origin ' . $part . ' is not found', $a, $app, 'GET',
        $lookup($evidence + array_replace($originKey, [$part => $wrong])), null, 200,
        static fn(array $v): bool => $v['originIdentityStatus'] === 'not_found'
            && $v['originMatch'] === null && $v['candidates'] !== []
            && $v['candidates'][0]['classification'] === 'possible_duplicate');
}
$t->checkModule('same reference of a different supplier stays possible only', $a, $app, 'GET',
    $lookup(array_replace($evidence, ['contactId' => (int)$otherParty['id']]) + $originKey), null, 200,
    static fn(array $v): bool => $v['originIdentityStatus'] === 'verified_exact'
        && array_column($v['candidates'], 'id') === [$unrelated['id']]
        && $v['candidates'][0]['origin']['status'] === 'verified'
        && $v['candidates'][0]['origin']['identities'][0]['sourceRecordId'] === 'SRC-200');
$t->checkModule('partial origin key rejected', $a, $app, 'GET',
    $lookup($evidence + ['sourceNamespace' => 'erp', 'sourceCompany' => 'COMP-1']), null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_duplicate_evidence');
$t->checkModule('origin key rejected in detail mode', $a, $app, 'GET',
    $lookup(['invoiceId' => $original['id']] + $originKey), null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_duplicate_evidence');
$t->checkModule('detail mode reports verified origin of the known document', $a, $app, 'GET',
    $lookup(['invoiceId' => $original['id']]), null, 200, static fn(array $v): bool =>
        $v['originIdentityStatus'] === 'verified'
        && $v['knownDocumentOrigin']['identities'][0]['sourceRecordId'] === 'SRC-100');
$t->checkModule('detail mode reports unknown origin without identity', $a, $app, 'GET',
    $lookup(['invoiceId' => $distinct['id']]), null, 200, static fn(array $v): bool =>
        $v['originIdentityStatus'] === 'unknown'
        && $v['knownDocumentOrigin'] === ['status' => 'unknown', 'identities' => []]);
$t->checkModule('outsider denied origin-key lookup', $b, $app, 'GET',
    $lookup($evidence + $originKey), null, 404);
$t->checkModule('origin match cursor spans more than 50 candidates', $a, $app, 'GET',
    $lookup(array_replace($evidence, ['contactId' => (int)$party['id']])
        + array_replace($originKey, ['sourceRecordId' => 'SRC-200'])), null, 200,
    static fn(array $v): bool => $v['originIdentityStatus'] === 'verified_exact'
        && $v['originMatch']['invoiceId'] === $unrelated['id']
        && count($v['candidates']) === 50 && $v['nextAfterId'] !== null);
$page1 = $t->checkModule('duplicate lookup filters before stable 50-row pagination', $a, $app, 'GET',
    $lookup($evidence), null, 200, static fn(array $v): bool =>
        array_column($v['candidates'], 'id') === array_slice($expectedIds, 0, 50)
        && $v['nextAfterId'] === $expectedIds[49]);
$t->checkModule('duplicate lookup returns remaining candidate exactly once', $a, $app, 'GET',
    $lookup($evidence + ['afterId' => $page1['nextAfterId'] ?? 0]), null, 200,
    static fn(array $v): bool => array_column($v['candidates'], 'id') === [$expectedIds[50]]
        && $v['nextAfterId'] === null);
$t->record('duplicate review changes no documents, journals, accounts or obligations',
    $readState() === $beforeReview, 'before/after authorized reads');
// Versioned multi-component draft contract (synthetic, hand-calculated):
// gross 10000 - discount 1000 = base 9000; VAT 20% = 1800; withholding 5% = 450;
// total = 9000 + 1800 - 450 = 10350.
$whtGb = $t->checkModule('create GB withholding rule for components', $a, $app, 'POST', $base . '/tax-rules',
    array_replace($baseTax, ['code' => 'WHTGB_' . $tag, 'kind' => 'withholding', 'rateBps' => 500]), 201);
$componentLine = static fn(array $extra): array => array_replace($invoicePayload, [
    'number' => 'CMP-' . bin2hex(random_bytes(4)),
    'lines' => [['description' => 'Synthetic components', 'quantity' => 1,
        'unitPriceMinor' => 10000] + $extra],
]);
$componentInvoice = $t->checkModule('multi-component draft keeps exact amounts', $a, $app, 'POST',
    $base . '/invoices', $componentLine(['discountMinor' => 1000,
        'taxRuleIds' => [(int)$vat['id'], (int)$whtGb['id']]]), 201,
    static fn(array $v): bool => $v['subtotalMinor'] === 9000 && $v['taxMinor'] === 1800
        && $v['withheldMinor'] === 450 && $v['totalMinor'] === 10350);
$t->checkModule('multi-component snapshot preserves each component', $a, $app, 'GET',
    $base . '/invoices/' . (int)$componentInvoice['id'], null, 200,
    static function (array $v): bool {
        $line = $v['lines'][0];
        $s = $line['tax_snapshot'];
        return $line['tax_rule_id'] === null && $line['base_minor'] === 9000
            && $line['tax_minor'] === 1800 && $line['withheld_minor'] === 450
            && $line['total_minor'] === 10350
            && $s['contractVersion'] === 'librefinance.commercial-calculation.v1'
            && $s['isFiscalDocument'] === false && $s['discountMinor'] === 1000
            && count($s['components']) === 2 && $s['components'][0]['amountMinor'] === 1800
            && $s['components'][1]['amountMinor'] === 450
            && $s['components'][1]['kind'] === 'withholding';
    });
$t->checkModule('component rule outside jurisdiction rejected', $a, $app, 'POST',
    $base . '/invoices', $componentLine(['taxRuleIds' => [(int)$withholding['id']]]), 422);
$t->checkModule('component rule outside effective date rejected', $a, $app, 'POST',
    $base . '/invoices', $componentLine(['taxRuleIds' => [(int)$vat['id'] + 1]]), 422);
$t->checkModule('duplicate component rules rejected', $a, $app, 'POST',
    $base . '/invoices', $componentLine(['taxRuleIds' => [(int)$vat['id'], (int)$vat['id']]]), 422);
$t->checkModule('discount above gross rejected', $a, $app, 'POST',
    $base . '/invoices', $componentLine(['discountMinor' => 10001, 'taxRuleIds' => [(int)$vat['id']]]), 422);
$t->checkModule('legacy and component rule fields cannot mix', $a, $app, 'POST',
    $base . '/invoices', $componentLine(['taxRuleId' => (int)$vat['id'],
        'taxRuleIds' => [(int)$vat['id']]]), 422);
$t->checkModule('other space cannot create component draft', $b, $app, 'POST',
    $base . '/invoices', $componentLine(['taxRuleIds' => [(int)$vat['id']]]), 404);
// Native draft editor contract (issue #444): legacy single-rule line, exact component
// round trip through PUT, and rejected invalid discounts and rules without writes.
$legacyDraft = $t->checkModule('create legacy single-rule draft', $a, $app, 'POST', $base . '/invoices',
    array_replace($invoicePayload, ['number' => 'LEG-' . bin2hex(random_bytes(4)), 'lines' => [[
        'description' => 'Legacy rule', 'quantity' => 1, 'unitPriceMinor' => 10000,
        'taxRuleId' => (int)$vat['id']]]]), 201,
    static fn(array $v): bool => $v['subtotalMinor'] === 10000 && $v['taxMinor'] === 2000
        && $v['totalMinor'] === 12000);
$t->checkModule('legacy single-rule line keeps its rule and has no component snapshot', $a, $app, 'GET',
    $base . '/invoices/' . (int)$legacyDraft['id'], null, 200, static fn(array $v): bool =>
        $v['lines'][0]['tax_rule_id'] === (int)$vat['id']
        && !isset($v['lines'][0]['tax_snapshot']['components'])
        && !isset($v['lines'][0]['tax_snapshot']['discountMinor']));
$roundTrip = $t->checkModule('create component draft for editor round trip', $a, $app, 'POST',
    $base . '/invoices', $componentLine(['discountMinor' => 1000,
        'taxRuleIds' => [(int)$vat['id'], (int)$whtGb['id']]]), 201,
    static fn(array $v): bool => $v['totalMinor'] === 10350);
$rid = (int)$roundTrip['id'];
$stored = $t->checkModule('component draft reloads every rule and the discount', $a, $app, 'GET',
    $base . '/invoices/' . $rid, null, 200, static fn(array $v): bool =>
        $v['lines'][0]['tax_snapshot']['discountMinor'] === 1000
        && array_column($v['lines'][0]['tax_snapshot']['components'], 'ruleId')
            === [(int)$vat['id'], (int)$whtGb['id']]);
$storedLine = $stored['lines'][0];
$roundLine = [[
    'description' => $storedLine['description'], 'quantity' => $storedLine['quantity'],
    'unitPriceMinor' => $storedLine['unit_price_minor'],
    'discountMinor' => $storedLine['tax_snapshot']['discountMinor'],
    'taxRuleIds' => array_map(static fn(array $c): int => (int)$c['ruleId'],
        $storedLine['tax_snapshot']['components']),
]];
$roundBody = static fn(int $version, array $lines): array => [
    'expectedVersion' => $version, 'contactId' => $cId, 'issueOn' => $date,
    'dueOn' => '2026-12-22', 'country' => 'GB', 'lines' => $lines];
$t->checkModule('component draft saved from its own reload keeps exact amounts', $a, $app, 'PUT',
    $base . '/invoices/' . $rid, $roundBody(0, $roundLine), 200, static fn(array $v): bool =>
        $v['subtotalMinor'] === 9000 && $v['taxMinor'] === 1800 && $v['withheldMinor'] === 450
        && $v['totalMinor'] === 10350 && $v['version'] === 1);
$t->checkModule('round trip preserves component amounts and rule order', $a, $app, 'GET',
    $base . '/invoices/' . $rid, null, 200, static fn(array $v): bool =>
        $v['lines'][0]['base_minor'] === 9000 && $v['lines'][0]['tax_minor'] === 1800
        && $v['lines'][0]['withheld_minor'] === 450 && $v['lines'][0]['tax_snapshot']['discountMinor'] === 1000
        && array_column($v['lines'][0]['tax_snapshot']['components'], 'amountMinor') === [1800, 450]);
$badLine = static fn(array $extra): array => [[
    'description' => 'Synthetic components', 'quantity' => 1, 'unitPriceMinor' => 10000] + $extra];
$t->checkModule('negative discount rejected on create', $a, $app, 'POST', $base . '/invoices',
    $componentLine(['discountMinor' => -1, 'taxRuleIds' => [(int)$vat['id']]]), 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_discount');
$t->checkModule('negative discount rejected on update', $a, $app, 'PUT', $base . '/invoices/' . $rid,
    $roundBody(1, $badLine(['discountMinor' => -1, 'taxRuleIds' => [(int)$vat['id']]])), 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_discount');
$t->checkModule('discount above gross rejected on update', $a, $app, 'PUT', $base . '/invoices/' . $rid,
    $roundBody(1, $badLine(['discountMinor' => 10001, 'taxRuleIds' => [(int)$vat['id']]])), 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_discount');
$t->checkModule('non-integer discount rejected on update', $a, $app, 'PUT', $base . '/invoices/' . $rid,
    $roundBody(1, $badLine(['discountMinor' => '10', 'taxRuleIds' => [(int)$vat['id']]])), 422);
$t->checkModule('rule outside jurisdiction rejected on update', $a, $app, 'PUT', $base . '/invoices/' . $rid,
    $roundBody(1, $badLine(['taxRuleIds' => [(int)$withholding['id']]])), 422);
$t->checkModule('mixed legacy and component fields rejected on update', $a, $app, 'PUT',
    $base . '/invoices/' . $rid, $roundBody(1, $badLine(['taxRuleId' => (int)$vat['id'],
        'taxRuleIds' => [(int)$vat['id']]])), 422);
$t->checkModule('other space cannot update component draft', $b, $app, 'PUT', $base . '/invoices/' . $rid,
    $roundBody(1, $roundLine), 404);
$t->checkModule('rejected updates wrote nothing', $a, $app, 'GET', $base . '/invoices/' . $rid,
    null, 200, static fn(array $v): bool => $v['invoice']['version'] === 1
        && (int)$v['invoice']['total_minor'] === 10350
        && $v['lines'][0]['tax_snapshot']['discountMinor'] === 1000);
// Service-level revisioned draft update (no HTTP endpoint exists yet). Uses the
// synthetic actors and restores the original session user afterwards.
\OC_App::loadApp('librefinance');
$sessionService = \OC::$server->get(\OCP\IUserSession::class);
$userManager = \OC::$server->get(\OCP\IUserManager::class);
$invoiceService = \OC::$server->get(\OCA\LibreFinance\Domain\Invoicing\InvoiceService::class);
$previousUser = $sessionService->getUser();
$actAs = static function (string $uid) use ($sessionService, $userManager): void {
    $user = $userManager->get($uid);
    if ($user === null) { throw new \RuntimeException('Synthetic account not found'); }
    $sessionService->setUser($user);
};
$domainResult = static function (callable $op): string {
    try { $op(); return 'allowed'; } catch (\DomainException $e) { return $e->getMessage(); }
};
$obligationCount = static fn(): int => count($t->checkModule('count obligations', $a,
    'librefinance_obligations', 'GET', $base . '/obligations', null, 200)['obligations'] ?? []);
$editable = $t->checkModule('create draft for service-level correction', $a, $app, 'POST',
    $base . '/invoices', $componentLine(['taxRuleIds' => [(int)$vat['id']]]), 201,
    static fn(array $v): bool => $v['totalMinor'] === 12000);
$editId = (int)$editable['id'];
$editLines = [['description' => 'Corrected components', 'quantity' => 1, 'unitPriceMinor' => 10000,
    'discountMinor' => 1000, 'taxRuleIds' => [(int)$vat['id'], (int)$whtGb['id']]]];
$obligationsBefore = $obligationCount();
try {
    $actAs($a);
    $updated = $invoiceService->update($id, $editId, 0, $cId, $date, '2026-12-21', $editLines, 'GB');
    $t->record('draft update recomputes exact total and bumps revision',
        $updated['totalMinor'] === 10350 && $updated['subtotalMinor'] === 9000
        && $updated['taxMinor'] === 1800 && $updated['withheldMinor'] === 450
        && $updated['version'] === 1 && $updated['id'] === $editId
        && $updated['number'] === $editable['number'], json_encode($updated));
    $detail = $invoiceService->show($id, $editId);
    $snap = $detail['lines'][0]['tax_snapshot'] ?? [];
    $t->record('updated draft keeps one line with component snapshot and same identity',
        count($detail['lines']) === 1 && $detail['invoice']['status'] === 'draft'
        && $detail['invoice']['due_on'] === '2026-12-21' && count($snap['components'] ?? []) === 2
        && ($snap['components'][1]['kind'] ?? null) === 'withholding'
        && $detail['lines'][0]['total_minor'] === 10350 && $detail['obligationId'] === null,
        json_encode($detail['lines']));
    $t->record('stale revision rejected without writes',
        $domainResult(static fn() => $invoiceService->update($id, $editId, 0, $cId, $date,
            '2026-12-22', $editLines, 'GB')) === 'invoice_concurrent_change'
        && $invoiceService->show($id, $editId)['invoice']['due_on'] === '2026-12-21', 'stale');
    $t->record('invalid data rejected before any write',
        $domainResult(static fn() => $invoiceService->update($id, $editId, 1, $cId, $date,
            '2026-12-22', [['description' => '', 'quantity' => 1, 'unitPriceMinor' => 1]], 'GB'))
            === 'invalid_invoice_lines'
        && $invoiceService->show($id, $editId)['invoice']['version'] === 1, 'invalid');
    $t->record('draft update leaves obligations unchanged', $obligationCount() === $obligationsBefore,
        'obligations unchanged');
    $actAs($b);
    $denied = $domainResult(static fn() => $invoiceService->update($id, $editId, 1, $cId, $date,
        '2026-12-23', $editLines, 'GB'));
    $actAs($a);
    $t->record('unauthorized actor cannot update draft', $denied !== 'allowed'
        && $invoiceService->show($id, $editId)['invoice']['version'] === 1, $denied);
    $t->record('issued invoice cannot be updated',
        $domainResult(static fn() => $invoiceService->update($id, $invoiceId, 0, $cId, $date,
            '2026-12-24', $editLines, 'GB')) === 'invoice_not_draft'
        && $invoiceService->show($id, $invoiceId)['invoice']['total_minor'] === 12000, 'issued');
} finally {
    $sessionService->setUser($previousUser);
}

// Authoritative origin identities (synthetic records only).
$ns = 'synthetic.erp';
$originKey = static fn(string $record, string $company = 'company-a', string $resource = 'bill',
    string $namespace = 'synthetic.erp'): array => ['sourceNamespace' => $namespace,
        'sourceCompany' => $company, 'resource' => $resource, 'sourceRecordId' => $record];
$originLookup = static fn(string $space, array $key): string => $space . '/invoice-origin-identities?' . http_build_query($key);
$strip = static function (array $detail): array { unset($detail['invoice']['origin']); return $detail; };
$mkDoc = static fn(string $number): array => $t->checkModule('create origin document ' . $number, $a, $app, 'POST',
    $base . '/invoices', array_replace($invoicePayload, ['number' => $number . '-' . $tag, 'kind' => 'bill',
        'lines' => [['description' => 'Synthetic origin document', 'quantity' => 1,
            'unitPriceMinor' => 4321, 'taxRuleId' => null]]]), 201);
$histA = $mkDoc('ORIGIN-A');
$histB = $mkDoc('ORIGIN-B');
$histC = $mkDoc('ORIGIN-C');
$t->checkModule('historical document without provenance is unknown', $a, $app, 'GET',
    $base . '/invoices/' . $histA['id'], null, 200, static fn(array $v): bool =>
        $v['invoice']['origin'] === ['status' => 'unknown', 'identities' => []]);
$t->checkModule('historical paid invoice stays unknown without guessing', $a, $app, 'GET',
    $base . '/invoices/' . $invoiceId, null, 200, static fn(array $v): bool =>
        $v['invoice']['origin']['status'] === 'unknown' && $v['invoice']['paid_minor'] === 12000);
$t->checkModule('list projects unknown origin for every row', $a, $app, 'GET',
    $base . '/invoices?kind=bill', null, 200, static fn(array $v): bool =>
        count(array_filter($v['invoices'], static fn(array $r): bool => $r['origin']['status'] !== 'unknown')) === 0);
$t->checkModule('lookup of unrecorded identity is not found', $a, $app, 'GET',
    $originLookup($base, $originKey('100')), null, 404,
    static fn(array $v): bool => ($v['error'] ?? null) === 'origin_identity_not_found');
$beforeDetail = $strip($t->checkModule('read document before recording', $a, $app, 'GET', $base . '/invoices/' . $histA['id'], null, 200));
$first = $t->checkModule('record verified identity (historical upgrade)', $a, $app, 'POST',
    $base . '/invoices/' . $histA['id'] . '/origin-identity', $originKey('100'), 201,
    static fn(array $v): bool => $v['replayed'] === false && $v['identity']['invoiceId'] === (int)$histA['id']
        && $v['identity']['sourceRecordId'] === '100');
$t->checkModule('recorded document is verified', $a, $app, 'GET', $base . '/invoices/' . $histA['id'], null, 200,
    static fn(array $v): bool => $v['invoice']['origin']['status'] === 'verified'
        && count($v['invoice']['origin']['identities']) === 1);
$t->checkModule('other historical documents remain unknown', $a, $app, 'GET', $base . '/invoices/' . $histB['id'], null, 200,
    static fn(array $v): bool => $v['invoice']['origin']['status'] === 'unknown');
$t->record('recording changes no monetary field or document state',
    $strip($t->requestModule($a, $app, 'GET', $base . '/invoices/' . $histA['id'])['body']) === $beforeDetail, 'unchanged');
$t->checkModule('exact lookup returns the document', $a, $app, 'GET', $originLookup($base, $originKey('100')), null, 200,
    static fn(array $v): bool => $v['status'] === 'verified' && $v['invoiceId'] === (int)$histA['id']);
$t->checkModule('lookup normalizes namespace and resource case', $a, $app, 'GET',
    $originLookup($base, $originKey('100', 'company-a', 'BILL', 'SYNTHETIC.ERP')), null, 200,
    static fn(array $v): bool => $v['invoiceId'] === (int)$histA['id']);
$t->checkModule('replay returns the same identity without writing', $a, $app, 'POST',
    $base . '/invoices/' . $histA['id'] . '/origin-identity', $originKey('100'), 200,
    static fn(array $v): bool => $v['replayed'] === true && $v['identity']['id'] === $first['identity']['id']);
$t->checkModule('same record ID for another document is a conflict', $a, $app, 'POST',
    $base . '/invoices/' . $histB['id'] . '/origin-identity', $originKey('100'), 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'origin_identity_conflict');
$t->checkModule('second identity for same namespace and company is a conflict', $a, $app, 'POST',
    $base . '/invoices/' . $histA['id'] . '/origin-identity', $originKey('101'), 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'origin_identity_conflict');
$t->checkModule('conflicting mapping did not alter the owner', $a, $app, 'GET', $originLookup($base, $originKey('100')), null, 200,
    static fn(array $v): bool => $v['invoiceId'] === (int)$histA['id']);
$t->checkModule('distinct source company with the same record ID is a distinct identity', $a, $app, 'POST',
    $base . '/invoices/' . $histB['id'] . '/origin-identity', $originKey('100', 'company-b'), 201);
$t->checkModule('distinct source namespace with the same record ID is a distinct identity', $a, $app, 'POST',
    $base . '/invoices/' . $histC['id'] . '/origin-identity', $originKey('100', 'company-a', 'bill', 'other.erp'), 201);
$t->checkModule('distinct resource with the same record ID is distinct', $a, $app, 'GET',
    $originLookup($base, $originKey('100', 'company-a', 'invoice')), null, 404);
$t->checkModule('invalid identity component rejected', $a, $app, 'POST',
    $base . '/invoices/' . $histC['id'] . '/origin-identity', $originKey("bad\nid", 'company-z'), 422);
$t->checkModule('unknown document is not found', $a, $app, 'POST',
    $base . '/invoices/999999999/origin-identity', $originKey('900'), 404);
$t->checkModule('existing key with a document outside the workspace is not found, not a conflict', $a, $app, 'POST',
    $base . '/invoices/999999999/origin-identity', $originKey('100'), 404,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invoice_not_found');
$originRaceA = $mkDoc('ORIGIN-RACE-A');
$originRaceB = $mkDoc('ORIGIN-RACE-B');
$replayPath = $base . '/invoices/' . $originRaceA['id'] . '/origin-identity';
[$r1, $r2] = $t->parallel(
    ['user' => $a, 'method' => 'POST', 'path' => $replayPath, 'data' => $originKey('RACE-1'), 'module' => $app],
    ['user' => $a, 'method' => 'POST', 'path' => $replayPath, 'data' => $originKey('RACE-1'), 'module' => $app]);
$codes = [$r1['code'], $r2['code']]; sort($codes);
$t->record('concurrent replay yields one creation and one replay', $codes === [200, 201]
    && $r1['body']['identity']['id'] === $r2['body']['identity']['id'], 'codes ' . implode(',', $codes));
[$c1, $c2] = $t->parallel(
    ['user' => $a, 'method' => 'POST', 'path' => $base . '/invoices/' . $originRaceA['id'] . '/origin-identity',
        'data' => $originKey('RACE-2', 'company-race'), 'module' => $app],
    ['user' => $a, 'method' => 'POST', 'path' => $base . '/invoices/' . $originRaceB['id'] . '/origin-identity',
        'data' => $originKey('RACE-2', 'company-race'), 'module' => $app]);
$codes = [$c1['code'], $c2['code']]; sort($codes);
$t->record('concurrent conflicting mappings yield one winner and one conflict', $codes === [201, 409], 'codes ' . implode(',', $codes));
$t->checkModule('outsider cannot record an identity', $b, $app, 'POST',
    $base . '/invoices/' . $histA['id'] . '/origin-identity', $originKey('B-1'), 404);
$t->checkModule('outsider cannot look up an identity', $b, $app, 'GET', $originLookup($base, $originKey('100')), null, 404);
$otherSpace = $t->check('create second workspace for isolation', $a, 'POST', '/spaces',
    ['name' => 'Synthetic origin isolation', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$otherBase = '/spaces/' . (int)$otherSpace['id'];
$t->checkModule('identity is invisible in another workspace', $a, $app, 'GET',
    $originLookup($otherBase, $originKey('100')), null, 404,
    static fn(array $v): bool => ($v['error'] ?? null) === 'origin_identity_not_found');
$t->checkModule('cannot attach a foreign workspace document', $a, $app, 'POST',
    $otherBase . '/invoices/' . $histA['id'] . '/origin-identity', $originKey('X-1'), 404);
$t->checkModule('issued and paid invoice accepts an identity without changing amounts', $a, $app, 'POST',
    $base . '/invoices/' . $invoiceId . '/origin-identity', $originKey('ISSUED-1', 'company-issued', 'invoice'), 201);
$t->checkModule('issued invoice keeps exact totals and status', $a, $app, 'GET', $base . '/invoices/' . $invoiceId, null, 200,
    static fn(array $v): bool => $v['invoice']['total_minor'] === 12000 && $v['invoice']['paid_minor'] === 12000
        && $v['invoice']['status'] === 'paid' && $v['invoice']['origin']['status'] === 'verified');
$t->checkModule('invoice number uniqueness still enforced', $a, $app, 'POST', $base . '/invoices', $invoicePayload, 409);
// Lines per document: only a technical ceiling (1000), no business limit.
$manyLines = static fn(int $n): array => array_fill(0, $n, ['description' => 'Synthetic item', 'quantity' => 1,
    'unitPriceMinor' => 100, 'taxRuleId' => null]);
$t->checkModule('a document with 22 lines is accepted', $a, $app, 'POST', $base . '/invoices',
    array_replace($invoicePayload, ['number' => 'MANY-' . bin2hex(random_bytes(4)), 'lines' => $manyLines(22)]), 201,
    static fn(array $v): bool => count($v['lines'] ?? []) === 22 || (int)($v['id'] ?? 0) > 0);
$t->checkModule('more lines than the technical ceiling are rejected', $a, $app, 'POST', $base . '/invoices',
    array_replace($invoicePayload, ['number' => 'MAXL-' . bin2hex(random_bytes(4)), 'lines' => $manyLines(1001)]), 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_invoice_lines');

// HTTP draft correction and removal (real routes, controller mapping and server authorization).
$journalCount = static fn(): int => count($t->check('count journals', $a, 'GET',
    $base . '/journals', null, 200)['journals'] ?? []);
$journalsBefore = $journalCount();
$obligationsBeforeHttp = $obligationCount();
// Stable id-ordered row snapshots so a changed amount or posting is detected even at equal counts.
$rowSnapshot = static function (string $label, string $path, string $key) use ($t, $a, $base): string {
    $rows = ($key === 'obligations'
        ? $t->checkModule($label, $a, 'librefinance_obligations', 'GET', $base . $path, null, 200)
        : $t->check($label, $a, 'GET', $base . $path, null, 200))[$key] ?? [];
    usort($rows, static fn(array $x, array $y): int => (int)($x['id'] ?? 0) <=> (int)($y['id'] ?? 0));
    return json_encode($rows, JSON_THROW_ON_ERROR);
};
$journalSnapshotBefore = $rowSnapshot('journal snapshot before', '/journals', 'journals');
$obligationSnapshotBefore = $rowSnapshot('obligation snapshot before', '/obligations', 'obligations');
$httpLines = [['description' => 'HTTP corrected', 'quantity' => 2, 'unitPriceMinor' => 6000,
    'taxRuleId' => (int)$vat['id']]];
$putBody = static fn(int $version, array $extra = []): array => array_replace([
    'expectedVersion' => $version, 'contactId' => $cId, 'issueOn' => $date,
    'dueOn' => '2026-12-22', 'country' => 'GB', 'lines' => $httpLines], $extra);
$httpDraft = $t->checkModule('create draft for HTTP correction', $a, $app, 'POST', $base . '/invoices',
    array_replace($invoicePayload, ['number' => 'HTTP-' . $tag]), 201);
$hid = (int)$httpDraft['id'];
$t->checkModule('HTTP update recomputes total from validated lines', $a, $app, 'PUT',
    $base . '/invoices/' . $hid, $putBody(0), 200, static fn(array $v): bool =>
        $v['totalMinor'] === 14400 && $v['subtotalMinor'] === 12000 && $v['taxMinor'] === 2400
        && $v['version'] === 1 && $v['status'] === 'draft' && $v['id'] === $hid);
$t->checkModule('HTTP stale revision returns conflict', $a, $app, 'PUT', $base . '/invoices/' . $hid,
    $putBody(0, ['dueOn' => '2026-12-23']), 409, static fn(array $v): bool =>
        ($v['error'] ?? null) === 'invoice_concurrent_change');
$t->checkModule('HTTP stale revision wrote nothing', $a, $app, 'GET', $base . '/invoices/' . $hid,
    null, 200, static fn(array $v): bool => $v['invoice']['due_on'] === '2026-12-22'
        && $v['invoice']['version'] === 1);
$t->checkModule('HTTP invalid line rejected before write', $a, $app, 'PUT', $base . '/invoices/' . $hid,
    $putBody(1, ['lines' => [['description' => '', 'quantity' => 1, 'unitPriceMinor' => 1]]]), 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_invoice_lines');
$t->checkModule('HTTP unauthorized actor cannot update', $b, $app, 'PUT', $base . '/invoices/' . $hid,
    $putBody(1), 404);
$t->checkModule('HTTP unauthorized actor cannot remove', $b, $app, 'DELETE',
    $base . '/invoices/' . $hid . '?expectedVersion=1', null, 404);
$t->checkModule('HTTP issued invoice cannot be updated', $a, $app, 'PUT',
    $base . '/invoices/' . $invoiceId, $putBody(1), 409, static fn(array $v): bool =>
        ($v['error'] ?? null) === 'invoice_not_draft');
$t->checkModule('HTTP issued invoice cannot be removed', $a, $app, 'DELETE',
    $base . '/invoices/' . $invoiceId . '?expectedVersion=1', null, 409, static fn(array $v): bool =>
        ($v['error'] ?? null) === 'invoice_not_draft');
$t->checkModule('HTTP paid invoice remains paid', $a, $app, 'GET', $base . '/invoices/' . $invoiceId,
    null, 200, static fn(array $v): bool => $v['invoice']['status'] === 'paid'
        && (int)$v['invoice']['total_minor'] === 12000);
$t->checkModule('HTTP stale removal conflicts', $a, $app, 'DELETE',
    $base . '/invoices/' . $hid . '?expectedVersion=0', null, 409, static fn(array $v): bool =>
        ($v['error'] ?? null) === 'invoice_concurrent_change');
$t->checkModule('HTTP removal creates tombstone', $a, $app, 'DELETE',
    $base . '/invoices/' . $hid . '?expectedVersion=1', null, 200, static fn(array $v): bool =>
        $v['status'] === 'removed' && $v['id'] === $hid && $v['version'] === 2
        && $v['disposition'] === 'tombstone');
$t->checkModule('tombstone keeps stable identity and number', $a, $app, 'GET', $base . '/invoices/' . $hid,
    null, 200, static fn(array $v): bool => $v['invoice']['status'] === 'removed'
        && $v['invoice']['number'] === strtoupper('HTTP-' . $tag) && count($v['lines']) === 1);
$t->checkModule('removed draft leaves active worklist', $a, $app, 'GET', $base . '/invoices?status=draft',
    null, 200, static fn(array $v): bool => count(array_filter($v['invoices'],
        static fn(array $r): bool => (int)$r['id'] === $hid)) === 0);
$t->checkModule('removed draft leaves unfiltered list', $a, $app, 'GET',
    $base . '/invoices', null, 200, static fn(array $v): bool =>
        count(array_filter($v['invoices'], static fn(array $r): bool => (int)$r['id'] === $hid)) === 0);
$t->checkModule('removed draft leaves unfiltered and attention lists', $a, $app, 'GET',
    $base . '/invoices?status=attention', null, 200, static fn(array $v): bool =>
        count(array_filter($v['invoices'], static fn(array $r): bool => (int)$r['id'] === $hid)) === 0);
$t->checkModule('malformed expectedVersion is rejected before removal', $a, $app, 'DELETE',
    $base . '/invoices/' . $hid . '?expectedVersion=invalid', null, 422, static fn(array $v): bool =>
        ($v['error'] ?? null) === 'invalid_expected_version');
$t->checkModule('explicit null expectedVersion is rejected on issue', $a, $app, 'POST',
    $base . '/invoices/' . $hid . '/issue', ['expectedVersion' => null], 422, static fn(array $v): bool =>
        ($v['error'] ?? null) === 'invalid_expected_version');
$invalidRevision = static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_expected_version';
$t->checkModule('PUT without expectedVersion is 422', $a, $app, 'PUT', $base . '/invoices/' . $hid,
    array_diff_key($putBody(1), ['expectedVersion' => true]), 422, $invalidRevision);
$t->checkModule('PUT with null expectedVersion is 422', $a, $app, 'PUT', $base . '/invoices/' . $hid,
    array_replace($putBody(1), ['expectedVersion' => null]), 422, $invalidRevision);
$t->checkModule('PUT with negative expectedVersion is 422', $a, $app, 'PUT', $base . '/invoices/' . $hid,
    array_replace($putBody(1), ['expectedVersion' => -1]), 422, $invalidRevision);
$t->checkModule('PUT with non-numeric expectedVersion is 422', $a, $app, 'PUT', $base . '/invoices/' . $hid,
    array_replace($putBody(1), ['expectedVersion' => 'abc']), 422, $invalidRevision);
$t->checkModule('DELETE without expectedVersion is 422', $a, $app, 'DELETE',
    $base . '/invoices/' . $hid, null, 422, $invalidRevision);
$t->checkModule('DELETE with negative expectedVersion is 422', $a, $app, 'DELETE',
    $base . '/invoices/' . $hid . '?expectedVersion=-1', null, 422, $invalidRevision);
$t->checkModule('removed draft cannot be issued', $a, $app, 'POST', $base . '/invoices/' . $hid . '/issue',
    null, 409, static fn(array $v): bool => ($v['error'] ?? null) === 'invoice_not_draft');
$t->checkModule('removed draft cannot be updated', $a, $app, 'PUT', $base . '/invoices/' . $hid,
    $putBody(2), 409, static fn(array $v): bool => ($v['error'] ?? null) === 'invoice_not_draft');
$t->checkModule('removed draft cannot be removed again', $a, $app, 'DELETE',
    $base . '/invoices/' . $hid . '?expectedVersion=2', null, 409);
$t->checkModule('removed number remains reserved', $a, $app, 'POST', $base . '/invoices',
    array_replace($invoicePayload, ['number' => 'HTTP-' . $tag]), 409);
$t->record('draft correction and removal leave ledger and obligations unchanged',
    $journalCount() === $journalsBefore && $obligationCount() === $obligationsBeforeHttp
    && $rowSnapshot('journal snapshot after', '/journals', 'journals') === $journalSnapshotBefore
    && $rowSnapshot('obligation snapshot after', '/obligations', 'obligations') === $obligationSnapshotBefore,
    'unchanged');
// Issue-versus-edit and issue-versus-delete races: serialized outcomes, never a duplicate or orphan.
$linkedFor = static fn(int $invoice): int => count(array_filter($t->checkModule('linked obligations', $a,
    'librefinance_obligations', 'GET', $base . '/obligations', null, 200)['obligations'] ?? [],
    static fn(array $row): bool => ($row['linkedInvoiceId'] ?? null) === $invoice));
$linkedAmountsFor = static fn(int $invoice): array => array_values(array_map(
    static fn(array $row): int => (int)$row['amount_minor'],
    array_filter($t->checkModule('linked obligation amounts', $a,
        'librefinance_obligations', 'GET', $base . '/obligations', null, 200)['obligations'] ?? [],
        static fn(array $row): bool => ($row['linkedInvoiceId'] ?? null) === $invoice)));
// Every obligation row (linked or not) so an extra unlinked orphan is also detected.
$obligationRows = static fn(): array => $t->checkModule('all obligations snapshot', $a,
    'librefinance_obligations', 'GET', $base . '/obligations', null, 200)['obligations'] ?? [];
$obligationIds = static fn(): array => array_map(static fn(array $row): int => (int)$row['id'], $obligationRows());
$newObligations = static fn(array $before): array => array_values(array_filter($obligationRows(),
    static fn(array $row): bool => !in_array((int)$row['id'], $before, true)));
// Amounts of the obligations created since a snapshot that are linked to the given invoice.
$newLinkedAmounts = static fn(array $before, int $invoice): array => array_values(array_map(
    static fn(array $row): int => (int)$row['amount_minor'],
    array_filter($newObligations($before),
        static fn(array $row): bool => ($row['linkedInvoiceId'] ?? null) === $invoice)));
$raceEdit = $t->checkModule('create draft for issue/edit race', $a, $app, 'POST', $base . '/invoices',
    array_replace($invoicePayload, ['number' => 'RACE-E-' . $tag]), 201);
$re = (int)$raceEdit['id'];
$obligationsBeforeEditRace = $obligationIds();
[$editResult, $issueResult] = $t->parallel(
    ['user' => $a, 'method' => 'PUT', 'path' => $base . '/invoices/' . $re, 'data' => $putBody(0), 'module' => $app],
    ['user' => $a, 'method' => 'POST', 'path' => $base . '/invoices/' . $re . '/issue', 'data' => null, 'module' => $app],
);
$finalRace = $t->checkModule('race document readable', $a, $app, 'GET', $base . '/invoices/' . $re, null, 200);
$t->record('issue versus edit has a serialized outcome without duplicate obligation',
    ($issueResult['code'] === 200 && in_array($editResult['code'], [200, 409], true)
        && $finalRace['invoice']['status'] === 'issued'
        && ($editResult['code'] === 200
            ? $finalRace['invoice']['total_minor'] === 14400 && $finalRace['invoice']['version'] === 2
            : $finalRace['invoice']['version'] === 1
                && $finalRace['invoice']['total_minor'] === 12000)
        && $linkedFor($re) === 1
        && $linkedAmountsFor($re) === [$editResult['code'] === 200 ? 14400 : 12000]
        && count($newObligations($obligationsBeforeEditRace)) === 1
        && $newLinkedAmounts($obligationsBeforeEditRace, $re) === [$editResult['code'] === 200 ? 14400 : 12000])
    // Permitted outcome: the edit committed first and the stale issuance was rejected.
    || ($editResult['code'] === 200 && $issueResult['code'] === 409
        && ($issueResult['body']['error'] ?? null) === 'invoice_concurrent_change'
        && $finalRace['invoice']['status'] === 'draft'
        && $finalRace['invoice']['version'] === 1
        && $finalRace['invoice']['total_minor'] === 14400
        && $linkedFor($re) === 0
        && $newObligations($obligationsBeforeEditRace) === []),
    'edit ' . $editResult['code'] . ' issue ' . $issueResult['code'], $finalRace);
$raceDelete = $t->checkModule('create draft for issue/delete race', $a, $app, 'POST', $base . '/invoices',
    array_replace($invoicePayload, ['number' => 'RACE-D-' . $tag]), 201);
$rd = (int)$raceDelete['id'];
$obligationsBeforeDeleteRace = $obligationIds();
[$deleteResult, $issueResult2] = $t->parallel(
    ['user' => $a, 'method' => 'DELETE', 'path' => $base . '/invoices/' . $rd . '?expectedVersion=0', 'data' => null, 'module' => $app],
    ['user' => $a, 'method' => 'POST', 'path' => $base . '/invoices/' . $rd . '/issue', 'data' => null, 'module' => $app],
);
$finalDelete = $t->checkModule('delete race document readable', $a, $app, 'GET', $base . '/invoices/' . $rd, null, 200);
$deleteWon = $deleteResult['code'] === 200;
$t->record('issue versus delete has exactly one winner and no orphaned obligation',
    ($deleteWon xor $issueResult2['code'] === 200)
        && ($deleteWon ? $issueResult2['code'] === 409 && $finalDelete['invoice']['status'] === 'removed'
            && $linkedFor($rd) === 0 && $newObligations($obligationsBeforeDeleteRace) === []
            : $deleteResult['code'] === 409 && $finalDelete['invoice']['status'] === 'issued'
            && $linkedFor($rd) === 1 && count($newObligations($obligationsBeforeDeleteRace)) === 1
            && $newLinkedAmounts($obligationsBeforeDeleteRace, $rd) === [12000]),
    'delete ' . $deleteResult['code'] . ' issue ' . $issueResult2['code'], $finalDelete);
// Two concurrent issuers of the same reviewed draft must produce exactly one immutable snapshot (#445).
$raceParty = $t->checkModule('create draft for concurrent party snapshot issuance', $a, $app, 'POST',
    $base . '/invoices', array_replace($invoicePayload, ['number' => 'RACE-P-' . $tag]), 201);
$rp = (int)$raceParty['id'];
$partyObligationsBefore = $obligationIds();
$partyRequest = ['user' => $a, 'method' => 'POST', 'path' => $base . '/invoices/' . $rp . '/issue',
    'data' => ['expectedVersion' => 0], 'module' => $app];
[$partyFirst, $partySecond] = $t->parallel($partyRequest, $partyRequest);
$partyCodes = [$partyFirst['code'], $partySecond['code']];
sort($partyCodes);
$partyLoser = $partyFirst['code'] === 200 ? $partySecond : $partyFirst;
$t->record('concurrent issuance admits exactly one issuer and one conflict',
    $partyCodes === [200, 409]
        && in_array($partyLoser['body']['error'] ?? null, ['invoice_concurrent_change', 'invoice_not_draft'], true)
        && $linkedFor($rp) === 1 && count($newObligations($partyObligationsBefore)) === 1,
    'codes ' . implode(',', $partyCodes));
$partyRows = $db->getQueryBuilder();
$partySnapshotRows = $partyRows->select('id')->from('lfi_party_snapshots')
    ->where($partyRows->expr()->eq('space_id', $partyRows->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->andWhere($partyRows->expr()->eq('invoice_id', $partyRows->createNamedParameter($rp, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->executeQuery()->fetchFirstColumn();
$t->record('concurrent issuance persists exactly one party snapshot', count($partySnapshotRows) === 1,
    'snapshot count ' . count($partySnapshotRows));
$t->checkModule('winning issuance exposes its verified party identity', $a, $app, 'GET',
    $base . '/invoices/' . $rp . '/party-snapshot', null, 200, static fn(array $v): bool =>
        ($v['status'] ?? null) === 'verified' && (int)($v['snapshot']['contactId'] ?? 0) === $cId);

// Confirmation bound to the reviewed revision: a correction committed after review blocks issuance.
$bound = $t->checkModule('create draft for revision-bound issue', $a, $app, 'POST', $base . '/invoices',
    array_replace($invoicePayload, ['number' => 'BOUND-' . $tag]), 201);
$bid = (int)$bound['id'];
$t->checkModule('correction commits after review', $a, $app, 'PUT', $base . '/invoices/' . $bid,
    $putBody(0), 200, static fn(array $v): bool => $v['version'] === 1);
$t->checkModule('issue with the reviewed stale revision conflicts', $a, $app, 'POST',
    $base . '/invoices/' . $bid . '/issue', ['expectedVersion' => 0], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invoice_concurrent_change');
$t->checkModule('stale-revision issue left draft untouched and unlinked', $a, $app, 'GET',
    $base . '/invoices/' . $bid, null, 200, static fn(array $v): bool =>
        $v['invoice']['status'] === 'draft' && $v['invoice']['version'] === 1
        && $v['obligationId'] === null && $linkedFor($bid) === 0);
$t->checkModule('issue with the current revision succeeds', $a, $app, 'POST',
    $base . '/invoices/' . $bid . '/issue', ['expectedVersion' => 1], 200,
    static fn(array $v): bool => $v['status'] === 'issued');
$t->record('revision-bound issue creates exactly one obligation', $linkedFor($bid) === 1, 'linked');

// Exact tax/total snapshots per scale. The amounts are minor units, so 999 is
// JPY 999 at scale 0, R$ 9.99 at scale 2 and KWD 0.999 at scale 3. Expected
// values are hand-calculated:
//   20% exclusive VAT: 999 * 0.20 = 199.8 -> 200, total 1199
//   5% withholding:    999 * 0.05 = 49.95 -> 50 withheld, total 949
//   20% inclusive VAT: gross 1200 -> base 1000, tax 200, total 1200
$dbi = \OC::$server->get(\OCP\IDBConnection::class);
$scaleChecks = static function (string $sb, string $unit, int $contact, array $rules) use ($t, $a, $app, $tag, $date, $dbi): void {
    $cases = [
        ['vat', 'GB', 3, 333, 'vat', 999, 200, 0, 1199],
        ['wht', 'BR', 3, 333, 'wht', 999, 0, 50, 949],
        ['incl', 'GB', 1, 1200, 'incl', 1000, 200, 0, 1200],
    ];
    foreach ($cases as [$label, $country, $qty, $price, $ruleKey, $base0, $tax0, $held0, $total0]) {
        $payload = ['number'=>'SC-'.strtoupper($label).'-'.$unit.'-'.$tag,'kind'=>'invoice','contactId'=>$contact,
            'issueOn'=>$date,'dueOn'=>'2026-12-20','country'=>$country,
            'lines'=>[['description'=>'Synthetic scale line','quantity'=>$qty,
                'unitPriceMinor'=>$price,'taxRuleId'=>$rules[$ruleKey]]]];
        $draft = $t->checkModule($unit.' '.$label.' draft totals are exact', $a, $app, 'POST',
            $sb.'/invoices', $payload, 201, static fn(array $v):bool=>
                ($v['totalMinor']??null)===$total0 && ($v['taxMinor']??null)===$tax0);
        $docId = (int)$draft['id'];
        $exact = static fn(array $v):bool=>
            (int)$v['invoice']['tax_minor']===$tax0 && (int)$v['invoice']['withheld_minor']===$held0
            && (int)$v['invoice']['total_minor']===$total0
            && (int)$v['lines'][0]['base_minor']===$base0 && (int)$v['lines'][0]['tax_minor']===$tax0
            && (int)$v['lines'][0]['withheld_minor']===$held0 && (int)$v['lines'][0]['total_minor']===$total0;
        $before = $t->checkModule($unit.' '.$label.' stored snapshot is exact', $a, $app, 'GET',
            $sb.'/invoices/'.$docId, null, 200, $exact);
        $t->checkModule($unit.' '.$label.' issues', $a, $app, 'POST',
            $sb.'/invoices/'.$docId.'/issue', [], 200);
        $t->checkModule($unit.' '.$label.' issued snapshot and totals are unchanged', $a, $app, 'GET',
            $sb.'/invoices/'.$docId, null, 200, static fn(array $v):bool=>
                $exact($v) && $v['lines'][0]['tax_snapshot'] === $before['lines'][0]['tax_snapshot']
                && ($v['invoice']['currency']??null)===$unit);
    }
    // A draft whose stored currency differs from the ledger cannot be issued.
    $bad = $t->checkModule($unit.' draft for currency mismatch', $a, $app, 'POST', $sb.'/invoices', [
        'number'=>'SC-MM-'.$unit.'-'.$tag,'kind'=>'invoice','contactId'=>$contact,'issueOn'=>$date,
        'dueOn'=>'2026-12-20','country'=>'GB','lines'=>[['description'=>'Synthetic scale line',
            'quantity'=>1,'unitPriceMinor'=>500,'taxRuleId'=>null]]], 201);
    $uq = $dbi->getQueryBuilder();
    $uq->update('lfi_invoices')->set('currency', $uq->createNamedParameter('USD'))
        ->where($uq->expr()->eq('id', $uq->createNamedParameter((int)$bad['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
        ->executeStatement();
    $t->checkModule($unit.' issue with a mismatched document currency is denied', $a, $app, 'POST',
        $sb.'/invoices/'.(int)$bad['id'].'/issue', [], 422,
        static fn(array $v):bool=>($v['error']??null)==='invoice_currency_mismatch');
    $t->checkModule($unit.' denied issue leaves a draft with no obligation', $a, $app, 'GET',
        $sb.'/invoices/'.(int)$bad['id'], null, 200, static fn(array $v):bool=>
            $v['invoice']['status']==='draft' && $v['obligationId']===null);
};
$scaleChecks($base, 'BRL', $cId, ['vat'=>(int)$vat['id'],'wht'=>(int)$withholding['id'],'incl'=>(int)$inclusive['id']]);
foreach (['JPY', 'KWD'] as $unit) {
    $sp = $t->check('create synthetic '.$unit.' invoicing book', $a, 'POST', '/spaces',
        ['name'=>'Synthetic '.$unit.' invoicing '.$tag,'kind'=>'organization','currency'=>'BRL'], 201);
    $sb = '/spaces/'.(int)$sp['id'];
    $uq = $dbi->getQueryBuilder();
    $uq->update('lf_spaces')->set('currency', $uq->createNamedParameter($unit))
        ->where($uq->expr()->eq('id', $uq->createNamedParameter((int)$sp['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
        ->executeStatement();
    $ct = $t->check('create '.$unit.' invoicing contact', $a, 'POST', $sb.'/contacts',
        ['name'=>'Synthetic '.$unit.' contact','kind'=>'both'], 201);
    $rules = [];
    foreach ([
        'vat'=>array_replace($baseTax, ['code'=>'V_'.$unit]),
        'wht'=>array_replace($baseTax, ['code'=>'W_'.$unit,'country'=>'BR','kind'=>'withholding','rateBps'=>500]),
        'incl'=>array_replace($baseTax, ['code'=>'I_'.$unit,'inclusive'=>true]),
    ] as $key => $rule) {
        $rules[$key] = (int)$t->checkModule('create '.$unit.' '.$key.' rule', $a, $app, 'POST',
            $sb.'/tax-rules', $rule, 201)['id'];
    }
    $scaleChecks($sb, $unit, (int)$ct['id'], $rules);
    $outsiderDraft = $t->checkModule('create '.$unit.' draft for outsider issue denial', $a, $app, 'POST',
        $sb.'/invoices', [
            'number'=>'SC-OUT-'.$unit.'-'.$tag,'kind'=>'invoice','contactId'=>(int)$ct['id'],
            'issueOn'=>$date,'dueOn'=>'2026-12-20','country'=>'GB',
            'lines'=>[['description'=>'Synthetic outsider line','quantity'=>1,
                'unitPriceMinor'=>500,'taxRuleId'=>null]]], 201);
    $t->checkModule('B cannot issue in the '.$unit.' book', $b, $app, 'POST',
        $sb.'/invoices/'.(int)$outsiderDraft['id'].'/issue', [], 404);
    $t->checkModule('outsider issue denial leaves the '.$unit.' draft unissued', $a, $app, 'GET',
        $sb.'/invoices/'.(int)$outsiderDraft['id'], null, 200,
        static fn(array $v):bool=>($v['invoice']['status']??null)==='draft');
}

// Commercial cancellation of an issued unpaid document (issue #374). It is an
// audited status change of the document and its linked obligation only: lines,
// totals, snapshots, issue date and origin identity stay, and no journal,
// posting or claim is created or changed.
$qInt = \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT;
$ledgerState = static function () use ($dbi, $id, $qInt): array {
    $state = [];
    foreach (['lf_journals', 'lf_postings', 'lf_journal_claims'] as $table) {
        $q = $dbi->getQueryBuilder();
        $q->select($q->func()->count('*'))->from($table)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($id, $qInt)));
        $state[$table] = (int)$q->executeQuery()->fetchOne();
    }
    return $state;
};
$cxSeq = 0;
$issueDocument = static function (string $label, string $kind, int $minor) use ($t, $a, $app, $base, $cId, $tag, $date, &$cxSeq): array {
    $number = 'CX-' . strtoupper(substr($kind, 0, 1)) . (++$cxSeq) . '-' . $tag;
    $draft = $t->checkModule($label . ' draft', $a, $app, 'POST', $base . '/invoices', [
        'number' => $number, 'kind' => $kind, 'contactId' => $cId, 'issueOn' => $date,
        'dueOn' => '2026-12-20', 'country' => 'GB',
        'lines' => [['description' => 'Synthetic cancellable line', 'quantity' => 1,
            'unitPriceMinor' => $minor, 'taxRuleId' => null]]], 201);
    $docId = (int)$draft['id'];
    $t->checkModule($label . ' issues', $a, $app, 'POST', $base . '/invoices/' . $docId . '/issue',
        ['expectedVersion' => 0], 200, static fn(array $v): bool => ($v['status'] ?? null) === 'issued');
    return [$docId, $t->checkModule($label . ' readable', $a, $app, 'GET', $base . '/invoices/' . $docId, null, 200)];
};
$obligationOf = static function (int $docId) use ($t, $a, $base): ?array {
    $r = $t->requestModule($a, 'librefinance_obligations', 'GET', $base . '/obligations', null);
    foreach (($r['body']['obligations'] ?? []) as $row) {
        if (($row['linkedInvoiceId'] ?? null) === $docId) {
            return $row;
        }
    }
    return null;
};
$auditReasons = static function (int $docId) use ($dbi, $id, $qInt): array {
    $q = $dbi->getQueryBuilder();
    $q->select('reason')->from('lfi_audit')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($id, $qInt)))
        ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($docId, $qInt)))
        ->andWhere($q->expr()->eq('action', $q->createNamedParameter('invoice.cancelled')));
    return $q->executeQuery()->fetchFirstColumn();
};
$postDeposit = static function (string $key, int $minor) use ($t, $a, $base, $chart, $date, $tag): int {
    $journal = $t->check('post synthetic cancellation-case deposit ' . $key, $a, 'POST', $base . '/journals', [
        'debitId' => $chart['1000'], 'creditId' => $chart['4000'], 'amountMinor' => $minor,
        'date' => $date, 'memo' => 'Synthetic cancellation case', 'externalKey' => 'cx:' . $key . ':' . $tag], 201);
    return (int)$journal['id'];
};

// Successful unpaid invoice cancellation.
[$cxInvoice, $cxBefore] = $issueDocument('cancellable invoice', 'invoice', 7000);
$cxObligationBefore = $obligationOf($cxInvoice);
$t->record('issued invoice has an open linked obligation before cancellation',
    $cxObligationBefore !== null && $cxObligationBefore['status'] === 'open' && $cxObligationBefore['paid_minor'] === 0,
    'obligation', $cxObligationBefore ?? []);
$ledgerBefore = $ledgerState();
$cancelPath = $base . '/invoices/' . $cxInvoice . '/cancel';
$t->checkModule('cancel without a reason is rejected', $a, $app, 'POST', $cancelPath,
    ['expectedVersion' => 1], 422, static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_cancellation_reason');
$t->checkModule('cancel with a blank reason is rejected', $a, $app, 'POST', $cancelPath,
    ['expectedVersion' => 1, 'reason' => "   "], 422, static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_cancellation_reason');
$t->checkModule('cancel with an oversized reason is rejected', $a, $app, 'POST', $cancelPath,
    ['expectedVersion' => 1, 'reason' => str_repeat('x', 501)], 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_cancellation_reason');
$t->checkModule('cancel with a control character in the reason is rejected', $a, $app, 'POST', $cancelPath,
    ['expectedVersion' => 1, 'reason' => "bad\x07reason"], 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_cancellation_reason');
$t->checkModule('cancel without an expected revision is rejected', $a, $app, 'POST', $cancelPath,
    ['reason' => 'Customer withdrew'], 422, static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_expected_version');
$t->checkModule('cancel with a stale revision conflicts', $a, $app, 'POST', $cancelPath,
    ['expectedVersion' => 0, 'reason' => 'Customer withdrew'], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invoice_concurrent_change');
$t->checkModule('cross-workspace user cannot cancel the invoice', $b, $app, 'POST', $cancelPath,
    ['expectedVersion' => 1, 'reason' => 'Customer withdrew'], 404);
$t->checkModule('denied cancellations left the invoice issued and its obligation open', $a, $app, 'GET',
    $base . '/invoices/' . $cxInvoice, null, 200, static fn(array $v): bool =>
        $v['invoice']['status'] === 'issued' && $v['invoice']['version'] === 1 && $v['cancellation'] === null
        && ($obligationOf($cxInvoice)['status'] ?? null) === 'open');
$cxResult = $t->checkModule('authorized operator cancels the unpaid invoice with a reason', $a, $app, 'POST', $cancelPath,
    ['expectedVersion' => 1, 'reason' => '  Customer withdrew the order  '], 200,
    static fn(array $v): bool => ($v['status'] ?? null) === 'cancelled' && $v['version'] === 2
        && $v['obligationStatus'] === 'cancelled' && $v['obligationVersion'] === $cxObligationBefore['version'] + 1
        && $v['reason'] === 'Customer withdrew the order' && $v['fiscalCancellation'] === false
        && $v['kind'] === 'invoice');
$cxAfter = $t->checkModule('cancelled invoice keeps its content and shows the cancellation', $a, $app, 'GET',
    $base . '/invoices/' . $cxInvoice, null, 200, static fn(array $v): bool =>
        $v['invoice']['status'] === 'cancelled' && $v['invoice']['version'] === 2
        && $v['invoice']['remaining_minor'] === 0
        && $v['invoice']['subtotal_minor'] === $cxBefore['invoice']['subtotal_minor']
        && $v['invoice']['tax_minor'] === $cxBefore['invoice']['tax_minor']
        && $v['invoice']['withheld_minor'] === $cxBefore['invoice']['withheld_minor']
        && $v['invoice']['total_minor'] === $cxBefore['invoice']['total_minor']
        && $v['invoice']['issue_on'] === $cxBefore['invoice']['issue_on']
        && $v['invoice']['due_on'] === $cxBefore['invoice']['due_on']
        && (string)$v['invoice']['issued_at'] === (string)$cxBefore['invoice']['issued_at']
        && $v['invoice']['origin'] === $cxBefore['invoice']['origin']
        && $v['lines'] === $cxBefore['lines'] && $v['allocations'] === []
        && $v['obligationId'] === $cxBefore['obligationId']
        && ($v['cancellation']['reason'] ?? null) === 'Customer withdrew the order'
        && ($v['cancellation']['fiscalCancellation'] ?? null) === false);
$cxObligationAfter = $obligationOf($cxInvoice);
$t->record('linked obligation is cancelled, unpaid and keeps its amount',
    $cxObligationAfter !== null && $cxObligationAfter['status'] === 'cancelled'
    && $cxObligationAfter['paid_minor'] === 0 && $cxObligationAfter['amount_minor'] === $cxObligationBefore['amount_minor'],
    'obligation', $cxObligationAfter ?? []);
$t->record('cancellation changed no journal, posting or journal claim', $ledgerState() === $ledgerBefore,
    'ledger', ['before' => $ledgerBefore, 'after' => $ledgerState()]);
$t->record('the audit row stores the trimmed reason', $auditReasons($cxInvoice) === ['Customer withdrew the order'], 'audit');
$t->checkModule('cancelled invoice is listed under the cancelled status', $a, $app, 'GET',
    $base . '/invoices?status=cancelled', null, 200, static fn(array $v): bool =>
        count(array_filter($v['invoices'], static fn(array $row): bool => (int)$row['id'] === $cxInvoice
            && $row['status'] === 'cancelled')) === 1);
$t->checkModule('cancelling a cancelled document again conflicts', $a, $app, 'POST', $cancelPath,
    ['expectedVersion' => 2, 'reason' => 'Again'], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invoice_not_cancellable');
$cxJournal = $postDeposit('after-cancel', 7000);
$t->checkModule('allocation against a cancelled invoice is rejected', $a, $app, 'POST',
    $base . '/invoices/' . $cxInvoice . '/allocations',
    ['journalId' => $cxJournal, 'bankAccountId' => $chart['1000'], 'amountMinor' => 7000], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invoice_not_issued');
$t->checkModule('the linked obligation of a cancelled invoice still refuses a direct settlement', $a,
    'librefinance_obligations', 'POST', $base . '/obligations/' . $cxObligationBefore['id'] . '/settlements',
    ['amountMinor' => 7000, 'paidOn' => $date, 'operationKey' => 'cx-direct-' . $tag . '-01'], 409);
$t->checkModule('the standalone obligation cancel route still refuses a linked obligation', $a,
    'librefinance_obligations', 'POST', $base . '/obligations/' . $cxObligationBefore['id'] . '/cancel', [], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invoice_payment_via_allocation');

// Successful unpaid bill cancellation.
[$cxBill, $cxBillBefore] = $issueDocument('cancellable bill', 'bill', 3000);
$ledgerBeforeBill = $ledgerState();
$t->checkModule('authorized operator cancels the unpaid bill', $a, $app, 'POST',
    $base . '/invoices/' . $cxBill . '/cancel', ['expectedVersion' => 1, 'reason' => 'Supplier order withdrawn'], 200,
    static fn(array $v): bool => ($v['status'] ?? null) === 'cancelled' && ($v['kind'] ?? null) === 'bill'
        && $v['obligationStatus'] === 'cancelled');
$cxBillObligation = $obligationOf($cxBill);
$t->record('cancelled bill obligation is a cancelled payable and the ledger is untouched',
    $cxBillObligation !== null && $cxBillObligation['kind'] === 'payable'
    && $cxBillObligation['status'] === 'cancelled' && $cxBillObligation['paid_minor'] === 0
    && $ledgerState() === $ledgerBeforeBill, 'obligation', $cxBillObligation ?? []);

// Denied: partial receipt.
[$cxPartial] = $issueDocument('partially paid invoice', 'invoice', 5000);
$partialJournal = $postDeposit('partial', 2000);
$t->checkModule('partial allocation is recorded', $a, $app, 'POST', $base . '/invoices/' . $cxPartial . '/allocations',
    ['journalId' => $partialJournal, 'bankAccountId' => $chart['1000'], 'amountMinor' => 2000], 201,
    static fn(array $v): bool => ($v['status'] ?? null) === 'partially_paid');
$ledgerBeforeDenied = $ledgerState();
$t->checkModule('a partially paid invoice cannot be cancelled', $a, $app, 'POST',
    $base . '/invoices/' . $cxPartial . '/cancel', ['expectedVersion' => 2, 'reason' => 'Too late'], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invoice_not_cancellable');
$t->checkModule('the denied partial cancellation changed nothing', $a, $app, 'GET', $base . '/invoices/' . $cxPartial,
    null, 200, static fn(array $v): bool => $v['invoice']['status'] === 'partially_paid'
        && $v['invoice']['paid_minor'] === 2000 && $v['cancellation'] === null
        && ($obligationOf($cxPartial)['status'] ?? null) === 'partial' && $ledgerState() === $ledgerBeforeDenied);

// Denied: fully paid.
[$cxPaid] = $issueDocument('paid invoice', 'invoice', 4000);
$paidJournal = $postDeposit('paid', 4000);
$t->checkModule('full allocation is recorded', $a, $app, 'POST', $base . '/invoices/' . $cxPaid . '/allocations',
    ['journalId' => $paidJournal, 'bankAccountId' => $chart['1000'], 'amountMinor' => 4000], 201,
    static fn(array $v): bool => ($v['status'] ?? null) === 'paid');
$t->checkModule('a paid invoice cannot be cancelled', $a, $app, 'POST', $base . '/invoices/' . $cxPaid . '/cancel',
    ['expectedVersion' => 2, 'reason' => 'Too late'], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invoice_not_cancellable');
$t->checkModule('the denied paid cancellation left the settled obligation', $a, $app, 'GET',
    $base . '/invoices/' . $cxPaid, null, 200, static fn(array $v): bool => $v['invoice']['status'] === 'paid'
        && ($obligationOf($cxPaid)['status'] ?? null) === 'settled' && count($v['allocations']) === 1);

// Denied: historical paid evidence on an otherwise issued, unallocated bill.
[$cxHistorical, $cxHistoricalDoc] = $issueDocument('bill with historical evidence', 'bill', 6000);
$evidence = $dbi->getQueryBuilder();
$evidence->insert('lfi_bill_origins')->values([
    'space_id' => $evidence->createNamedParameter($id, $qInt),
    'invoice_id' => $evidence->createNamedParameter($cxHistorical, $qInt),
    'obligation_id' => $evidence->createNamedParameter((int)$cxHistoricalDoc['obligationId'], $qInt),
    'source_status' => $evidence->createNamedParameter('partially_paid'),
    'source_reference' => $evidence->createNamedParameter('synthetic:historical:' . $tag),
    'source_total_minor' => $evidence->createNamedParameter(6000, $qInt),
    'source_paid_minor' => $evidence->createNamedParameter(1000, $qInt),
    'outstanding_minor' => $evidence->createNamedParameter(5000, $qInt),
    'created_by' => $evidence->createNamedParameter('lfmaintestA'),
    'created_at' => $evidence->createNamedParameter(time(), $qInt),
])->executeStatement();
$t->checkModule('a bill with historical paid evidence cannot be cancelled', $a, $app, 'POST',
    $base . '/invoices/' . $cxHistorical . '/cancel', ['expectedVersion' => 1, 'reason' => 'Imported history'], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invoice_has_dependents');
$t->checkModule('the denied historical cancellation left the bill issued', $a, $app, 'GET',
    $base . '/invoices/' . $cxHistorical, null, 200, static fn(array $v): bool =>
        $v['invoice']['status'] === 'issued' && ($obligationOf($cxHistorical)['status'] ?? null) === 'open');

// Original-document evidence (#435): exact preservation, legacy null, escaped markup, authorization.
[$evLegacy] = $issueDocument('document without imported evidence', 'bill', 3000);
$t->checkModule('a document that was never imported has no source evidence', $a, $app, 'GET',
    $base . '/invoices/' . $evLegacy, null, 200,
    static fn(array $v): bool => array_key_exists('sourceEvidence', $v) && $v['sourceEvidence'] === null);
$t->checkModule('legacy origin rows without the new columns read null evidence', $a, $app, 'GET',
    $base . '/invoices/' . $cxHistorical, null, 200, static fn(array $v): bool =>
        $v['sourceEvidence'] === ['number' => null, 'notes' => null, 'orderReference' => null,
            'status' => 'partially_paid', 'reference' => 'synthetic:historical:' . $tag]);
[$evDoc, $evDocument] = $issueDocument('bill with original evidence', 'bill', 7000);
$evMarkup = '<script>alert("x")</script> & <b>nota</b>';
$evNumber = ' Orig-Nº 00042/a ';
$evInsert = $dbi->getQueryBuilder();
$evInsert->insert('lfi_bill_origins')->values([
    'space_id' => $evInsert->createNamedParameter($id, $qInt),
    'invoice_id' => $evInsert->createNamedParameter($evDoc, $qInt),
    'obligation_id' => $evInsert->createNamedParameter((int)$evDocument['obligationId'], $qInt),
    'source_status' => $evInsert->createNamedParameter('open'),
    'source_reference' => $evInsert->createNamedParameter('ref-' . $tag),
    'source_number' => $evInsert->createNamedParameter($evNumber),
    'source_notes' => $evInsert->createNamedParameter($evMarkup),
    'source_order_reference' => $evInsert->createNamedParameter('po-9001'),
    'source_total_minor' => $evInsert->createNamedParameter(7000, $qInt),
    'source_paid_minor' => $evInsert->createNamedParameter(0, $qInt),
    'outstanding_minor' => $evInsert->createNamedParameter(7000, $qInt),
    'created_by' => $evInsert->createNamedParameter('lfmaintestA'),
    'created_at' => $evInsert->createNamedParameter(time(), $qInt),
])->executeStatement();
$ledgerBeforeEvidence = $ledgerState();
$t->checkModule('source evidence is returned verbatim and the native number is untouched', $a, $app, 'GET',
    $base . '/invoices/' . $evDoc, null, 200, static fn(array $v): bool =>
        $v['sourceEvidence'] === ['number' => $evNumber, 'notes' => $evMarkup, 'orderReference' => 'po-9001',
            'status' => 'open', 'reference' => 'ref-' . $tag]
        && $v['invoice']['total_minor'] === 7000 && $v['invoice']['status'] === 'issued'
        && !str_contains((string)$v['invoice']['number'], 'Orig'));
$t->checkModule('reading source evidence is read-only for the ledger', $a, $app, 'GET',
    $base . '/invoices/' . $evDoc, null, 200, static fn(array $v): bool => $ledgerState() === $ledgerBeforeEvidence);
$t->checkModule('a space without invoice access cannot read source evidence', $b, $app, 'GET',
    $base . '/invoices/' . $evDoc, null, 404,
    static fn(array $v): bool => !array_key_exists('sourceEvidence', $v));

// Source-payment history (#401): dated read-only detail bound to the immutable source_paid_minor.
// Synthetic rows are seeded directly; they must never act as allocations, journals or balances.
$seedHistory = static function (int $docId, array $doc, string $sourceStatus, int $total, int $paid, array $rows, ?int $rowSpace = null)
    use ($dbi, $id, $qInt, $tag): void {
    $o = $dbi->getQueryBuilder();
    $o->insert('lfi_bill_origins')->values([
        'space_id' => $o->createNamedParameter($id, $qInt),
        'invoice_id' => $o->createNamedParameter($docId, $qInt),
        'obligation_id' => $o->createNamedParameter((int)$doc['obligationId'], $qInt),
        'source_status' => $o->createNamedParameter($sourceStatus),
        'source_reference' => $o->createNamedParameter('synthetic:history:' . $tag),
        'source_total_minor' => $o->createNamedParameter($total, $qInt),
        'source_paid_minor' => $o->createNamedParameter($paid, $qInt),
        'outstanding_minor' => $o->createNamedParameter($total - $paid, $qInt),
        'created_by' => $o->createNamedParameter('lfmaintestA'),
        'created_at' => $o->createNamedParameter(time(), $qInt),
    ])->executeStatement();
    // Mirror ObligationService::linkIssuedInvoice for an imported partial document:
    // the obligation keeps the total and holds the historical paid portion with no settlement.
    if ($paid > 0) {
        $ob = $dbi->getQueryBuilder();
        $ob->update('lfob_obligations')
            ->set('paid_minor', $ob->createNamedParameter($paid, $qInt))
            ->set('status', $ob->createNamedParameter($paid < $total ? 'partial' : 'settled'))
            ->where($ob->expr()->eq('id', $ob->createNamedParameter((int)$doc['obligationId'], $qInt)))
            ->andWhere($ob->expr()->eq('space_id', $ob->createNamedParameter($id, $qInt)))
            ->executeStatement();
    }
    foreach ($rows as [$tx, $day, $direction, $amount]) {
        $h = $dbi->getQueryBuilder();
        $h->insert('lfi_hist_payments')->values([
            'space_id' => $h->createNamedParameter($rowSpace ?? $id, $qInt),
            'invoice_id' => $h->createNamedParameter($docId, $qInt),
            'source_tx_id' => $h->createNamedParameter($tx . '-' . $tag),
            'booking_date' => $h->createNamedParameter($day),
            'direction' => $h->createNamedParameter($direction),
            'amount_minor' => $h->createNamedParameter($amount, $qInt),
            'currency' => $h->createNamedParameter((string)$doc['invoice']['currency']),
            'scale' => $h->createNamedParameter(2, $qInt),
            'account_id' => $h->createNamedParameter(1, $qInt),
            'source_system' => $h->createNamedParameter('synthetic'),
            'source_company_id' => $h->createNamedParameter('synthetic-company'),
            'source_instance_id' => $h->createNamedParameter('synthetic-instance'),
            'claim_hash' => $h->createNamedParameter(hash('sha256', 'synthetic-claim|' . $tx . '-' . $tag)),
            'created_by' => $h->createNamedParameter('lfmaintestA'),
            'created_at' => $h->createNamedParameter(time(), $qInt),
        ])->executeStatement();
    }
};
// Purchase, partial: two dated disbursements prove the exact source-paid amount.
[$hpBill, $hpBillDoc] = $issueDocument('purchase with source payment history', 'bill', 6000);
$seedHistory($hpBill, $hpBillDoc, 'partial', 6000, 1500,
    [['hp-b2', '2026-02-10', 'out', 500], ['hp-b1', '2026-01-05', 'out', 1000]]);
$hpLedger = $ledgerState();
$t->checkModule('purchase history is dated, ordered, read-only and not live', $a, $app, 'GET', $base . '/invoices/' . $hpBill,
    null, 200, static fn(array $v): bool => ($v['historicalPayments']['live'] ?? null) === false
        && $v['historicalPayments']['totalMinor'] === 1500
        && array_column($v['historicalPayments']['payments'], 'bookingDate') === ['2026-01-05', '2026-02-10']
        && array_column($v['historicalPayments']['payments'], 'direction') === ['out', 'out']
        && $v['invoice']['paid_minor'] === 0 && $v['allocations'] === []
        && $v['invoice']['remaining_minor'] === 4500 && $ledgerState() === $hpLedger);
// Sale, partial: one receipt; a later live allocation covers only the outstanding amount.
[$hpInv, $hpInvDoc] = $issueDocument('sale with source receipt history', 'invoice', 4000);
$seedHistory($hpInv, $hpInvDoc, 'partial', 4000, 1000, [['hp-r1', '2026-03-01', 'in', 1000]]);
$t->checkModule('sale history shows the dated receipt', $a, $app, 'GET', $base . '/invoices/' . $hpInv, null, 200,
    static fn(array $v): bool => count($v['historicalPayments']['payments'] ?? []) === 1
        && $v['historicalPayments']['payments'][0]['direction'] === 'in'
        && $v['invoice']['remaining_minor'] === 3000);
$hpJournal = $postDeposit('hp-live', 3000);
$t->checkModule('live allocation covers only the outstanding amount', $a, $app, 'POST',
    $base . '/invoices/' . $hpInv . '/allocations',
    ['journalId' => $hpJournal, 'bankAccountId' => $chart['1000'], 'amountMinor' => 3000], 201);
$t->checkModule('history is unchanged after the live allocation and is not counted again', $a, $app, 'GET',
    $base . '/invoices/' . $hpInv, null, 200, static fn(array $v): bool =>
        $v['invoice']['paid_minor'] === 3000 && count($v['allocations']) === 1
        && $v['historicalPayments']['totalMinor'] === 1000 && $v['invoice']['remaining_minor'] === 0);
// Wrong direction: a purchase with an inbound row is never shown.
[$hpDir, $hpDirDoc] = $issueDocument('purchase with wrong-direction history', 'bill', 3000);
$seedHistory($hpDir, $hpDirDoc, 'partial', 3000, 500, [['hp-d1', '2026-01-02', 'in', 500]]);
$t->checkModule('a wrong-direction history group is not exposed', $a, $app, 'GET', $base . '/invoices/' . $hpDir, null, 200,
    static fn(array $v): bool => array_key_exists('historicalPayments', $v) && $v['historicalPayments'] === null);
// Sum refusal: an incomplete group (does not equal source_paid_minor) is not exposed.
[$hpSum, $hpSumDoc] = $issueDocument('purchase with incomplete history', 'bill', 3000);
$seedHistory($hpSum, $hpSumDoc, 'partial', 3000, 1500, [['hp-s1', '2026-01-02', 'out', 1000]]);
$t->checkModule('an incomplete history group is not exposed', $a, $app, 'GET', $base . '/invoices/' . $hpSum, null, 200,
    static fn(array $v): bool => array_key_exists('historicalPayments', $v) && $v['historicalPayments'] === null && $v['invoice']['remaining_minor'] === 1500);
// Cross-space: rows stored under another space never attach to this document.
[$hpSpace, $hpSpaceDoc] = $issueDocument('purchase with foreign-space history', 'bill', 3000);
$seedHistory($hpSpace, $hpSpaceDoc, 'partial', 3000, 500, [['hp-x1', '2026-01-02', 'out', 500]], $id + 1000000);
$t->checkModule('history stored under another space is not exposed', $a, $app, 'GET', $base . '/invoices/' . $hpSpace, null, 200,
    static fn(array $v): bool => array_key_exists('historicalPayments', $v) && $v['historicalPayments'] === null);
$t->checkModule('a space without invoice access cannot read source history', $b, $app, 'GET',
    $base . '/invoices/' . $hpBill, null, 404, static fn(array $v): bool => !array_key_exists('historicalPayments', $v));
// Duplicate replay: one source transaction can be claimed by one document of the space only.
$hpDuplicate = false;
try {
    $dup = $dbi->getQueryBuilder();
    $dup->insert('lfi_hist_payments')->values([
        'space_id' => $dup->createNamedParameter($id, $qInt),
        'invoice_id' => $dup->createNamedParameter($hpSpace, $qInt),
        'source_tx_id' => $dup->createNamedParameter('hp-b1-' . $tag),
        'booking_date' => $dup->createNamedParameter('2026-01-05'),
        'direction' => $dup->createNamedParameter('out'),
        'amount_minor' => $dup->createNamedParameter(500, $qInt),
        'currency' => $dup->createNamedParameter((string)$hpSpaceDoc['invoice']['currency']),
        'scale' => $dup->createNamedParameter(2, $qInt),
        'account_id' => $dup->createNamedParameter(1, $qInt),
        'source_system' => $dup->createNamedParameter('synthetic'),
        'source_company_id' => $dup->createNamedParameter('synthetic-company'),
        'source_instance_id' => $dup->createNamedParameter('synthetic-instance'),
        'claim_hash' => $dup->createNamedParameter(hash('sha256', 'synthetic-claim|hp-b1-' . $tag)),
        'created_by' => $dup->createNamedParameter('lfmaintestA'),
        'created_at' => $dup->createNamedParameter(time(), $qInt),
    ])->executeStatement();
} catch (\Throwable) {
    $hpDuplicate = true;
}
$t->record('a source transaction claimed twice in the same space is refused by the unique key', $hpDuplicate,
    'source_tx_id', ['claimed' => 'hp-b1']);

// Concurrent allocation against the same revision: exactly one writer wins.
[$cxRace] = $issueDocument('cancel versus allocate race', 'invoice', 4500);
$raceJournal = $postDeposit('race', 4500);
$raceLedgerBefore = $ledgerState();
[$raceCancel, $raceAllocate] = $t->parallel(
    ['user' => $a, 'method' => 'POST', 'path' => $base . '/invoices/' . $cxRace . '/cancel',
        'data' => ['expectedVersion' => 1, 'reason' => 'Race cancellation'], 'module' => $app],
    ['user' => $a, 'method' => 'POST', 'path' => $base . '/invoices/' . $cxRace . '/allocations',
        'data' => ['journalId' => $raceJournal, 'bankAccountId' => $chart['1000'], 'amountMinor' => 4500], 'module' => $app],
);
$raceFinal = $t->checkModule('race document readable', $a, $app, 'GET', $base . '/invoices/' . $cxRace, null, 200);
$raceObligation = $obligationOf($cxRace);
$cancelWon = $raceCancel['code'] === 200;
$t->record('cancel versus allocation has exactly one winner and consistent projections',
    ($cancelWon xor $raceAllocate['code'] === 201)
    && ($cancelWon
        ? $raceAllocate['code'] === 409 && $raceFinal['invoice']['status'] === 'cancelled'
            && $raceFinal['allocations'] === [] && ($raceObligation['status'] ?? null) === 'cancelled'
            && ($raceObligation['paid_minor'] ?? null) === 0 && $ledgerState() === $raceLedgerBefore
        : in_array($raceCancel['code'], [409], true) && $raceFinal['invoice']['status'] === 'paid'
            && count($raceFinal['allocations']) === 1 && ($raceObligation['status'] ?? null) === 'settled'
            && $auditReasons($cxRace) === []),
    'cancel ' . $raceCancel['code'] . ' allocate ' . $raceAllocate['code'], $raceFinal);

// Draft removal and existing workflows are unchanged.
$cxDraft = $t->checkModule('draft for the unchanged removal workflow', $a, $app, 'POST', $base . '/invoices',
    array_replace($invoicePayload, ['number' => 'CX-DRAFT-' . $tag]), 201);
$t->checkModule('a draft cannot be cancelled commercially', $a, $app, 'POST',
    $base . '/invoices/' . (int)$cxDraft['id'] . '/cancel', ['expectedVersion' => 0, 'reason' => 'Not issued'], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invoice_not_cancellable');
$t->checkModule('draft removal still produces an audited tombstone', $a, $app, 'DELETE',
    $base . '/invoices/' . (int)$cxDraft['id'] . '?expectedVersion=0', null, 200,
    static fn(array $v): bool => ($v['status'] ?? null) === 'removed');
$standalone = $t->checkModule('standalone obligation for the unchanged cancel workflow', $a,
    'librefinance_obligations', 'POST', $base . '/obligations', [
        'kind' => 'payable', 'description' => 'Synthetic standalone ' . $tag, 'reference' => 'CX-STANDALONE-' . $tag,
        'amountMinor' => 1500,
        'issuedOn' => $date, 'dueOn' => '2026-12-20'], 201);
$t->checkModule('standalone obligation cancellation is unchanged', $a, 'librefinance_obligations', 'POST',
    $base . '/obligations/' . (int)$standalone['id'] . '/cancel', [], 200,
    static fn(array $v): bool => ($v['status'] ?? null) === 'cancelled');

// Imported historical sales invoices (issue #400): the neutral import hands the same confirmed
// salesInvoices contract to the native invoicing service. Hand-computed: 2 x 5000 plus 10 percent
// = 11000 total (open, outstanding 11000) and 20000 total with 5000 evidenced paid (outstanding 15000).
// No payment, allocation, settlement or journal may exist after the import or its replay.
$isSpace = $t->check('create workspace for imported sales invoices', $a, 'POST', '/spaces',
    ['name' => 'Synthetic imported sales', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$isBase = '/spaces/' . (int)$isSpace['id'];
$isCo = 'isale-' . $tag;
$isFixture = static fn(array $extra): array => array_replace([
    'format' => 'librefinance.normalized.v1', 'source' => ['system' => 'generic', 'companyId' => $isCo],
    'contacts' => [], 'categories' => []], $extra);
$isCatalog = json_encode($isFixture(['contacts' => [['sourceId' => 'cust-1', 'name' => 'Synthetic imported customer',
    'kind' => 'customer', 'email' => null, 'taxId' => null]],
    'taxRules' => [['sourceId' => 'vat-1', 'code' => 'ISVAT' . strtoupper($tag), 'label' => 'Synthetic VAT',
        'country' => 'BR', 'region' => null, 'kind' => 'vat', 'rateBps' => 1000, 'inclusive' => false,
        'validFrom' => '2020-01-01', 'validThrough' => null, 'sourceRef' => 'synthetic-evidence']]]),
    JSON_THROW_ON_ERROR);
$isCatalogPlan = $t->checkModule('imported sales catalog plan', $a, 'librefinance', 'POST',
    $isBase . '/mapping-plan', ['exportJson' => $isCatalog], 200, static fn(array $v): bool => ($v['ready'] ?? null) === true);
$isCatalogPreview = $t->checkModule('imported sales catalog preview', $a, 'librefinance', 'POST',
    $isBase . '/preview', ['exportJson' => $isCatalog], 200);
$t->checkModule('imported sales catalog applies', $a, 'librefinance', 'POST', $isBase . '/import',
    ['exportJson' => $isCatalog, 'previewHash' => $isCatalogPreview['previewHash'],
        'planHash' => $isCatalogPlan['planHash'], 'confirmed' => true], 200,
    static fn(array $v): bool => $v['created'] === 2 && $v['complete'] === true);
$isRow = static fn(string $id, int $total, int $subtotal, int $tax, int $paid, string $status, array $lines): array => [
    'sourceId' => $id, 'number' => 'IS-' . strtoupper($id) . '-' . $tag, 'customerSourceId' => 'cust-1',
    'issueOn' => '2024-03-10', 'dueOn' => '2024-04-10', 'reference' => null, 'currency' => 'BRL',
    'currencyScale' => 2, 'status' => $status, 'totalMinor' => $total, 'subtotalMinor' => $subtotal,
    'taxMinor' => $tax, 'paidMinor' => $paid, 'country' => 'BR', 'region' => null, 'unmappedFields' => [],
    'lines' => $lines];
$isJson = json_encode($isFixture(['salesInvoices' => [
    $isRow('open', 11000, 10000, 1000, 0, 'open', [['sourceId' => 'open-l1', 'description' => 'Synthetic goods',
        'quantity' => 2, 'unitPriceMinor' => 5000, 'discountMinor' => 0, 'taxRuleSourceIds' => ['vat-1']]]),
    $isRow('part', 20000, 20000, 0, 5000, 'partial', [['sourceId' => 'part-l1', 'description' => 'Synthetic services',
        'quantity' => 1, 'unitPriceMinor' => 20000, 'discountMinor' => 0, 'taxRuleSourceIds' => []]]),
]]), JSON_THROW_ON_ERROR);
$isBad = json_encode($isFixture(['salesInvoices' => [
    $isRow('wrong', 11001, 10000, 1000, 0, 'open', [['sourceId' => 'wrong-l1', 'description' => 'Synthetic goods',
        'quantity' => 2, 'unitPriceMinor' => 5000, 'discountMinor' => 0, 'taxRuleSourceIds' => ['vat-1']]]),
]]), JSON_THROW_ON_ERROR);
$t->checkModule('a total contradicting the native tax calculation is never imported', $a, 'librefinance', 'POST',
    $isBase . '/mapping-plan', ['exportJson' => $isBad], 200,
    static fn(array $v): bool => ($v['ready'] ?? null) === false);
$isPlan = $t->checkModule('imported sales invoices plan ready', $a, 'librefinance', 'POST',
    $isBase . '/mapping-plan', ['exportJson' => $isJson], 200, static fn(array $v): bool => ($v['ready'] ?? null) === true);
$isPreview = $t->checkModule('imported sales invoices preview', $a, 'librefinance', 'POST',
    $isBase . '/preview', ['exportJson' => $isJson], 200);
$isApply = ['exportJson' => $isJson, 'previewHash' => $isPreview['previewHash'],
    'planHash' => $isPlan['planHash'], 'confirmed' => true];
$t->checkModule('another user cannot apply imported sales invoices', $b, 'librefinance', 'POST',
    $isBase . '/import', $isApply, 404);
$t->checkModule('imported sales invoices apply', $a, 'librefinance', 'POST', $isBase . '/import', $isApply, 200,
    static fn(array $v): bool => $v['created'] === 2 && $v['complete'] === true);
$t->check('imported invoices keep their exact totals', $a, 'GET', $isBase . '/invoices?kind=invoice', null, 200,
    static function (array $v): bool {
        $totals = array_map(static fn(array $r): int => (int)$r['total_minor'], $v['invoices']);
        sort($totals);
        return $totals === [11000, 20000];
    });
$t->checkModule('imported receivables carry exactly the evidenced outstanding amounts', $a,
    'librefinance_obligations', 'GET', $isBase . '/obligations?kind=receivable', null, 200,
    static function (array $v): bool {
        $remaining = array_map(static fn(array $r): int => (int)$r['amount_minor'] - (int)$r['paid_minor'],
            $v['obligations']);
        sort($remaining);
        return $remaining === [11000, 15000];
    });
$t->check('importing sales invoices created no journal', $a, 'GET', $isBase . '/journals', null, 200,
    static fn(array $v): bool => ($v['journals'] ?? null) === []);
$t->checkModule('imported sales invoices replay without duplicates', $a, 'librefinance', 'POST',
    $isBase . '/import', $isApply, 200, static fn(array $v): bool => $v['created'] === 0 && $v['replayed'] === 2);
$t->check('replay left exactly two imported invoices', $a, 'GET', $isBase . '/invoices?kind=invoice', null, 200,
    static fn(array $v): bool => count($v['invoices']) === 2);

// Approved recurring invoice and bill templates (#418): drafts only, exact dates and amounts,
// idempotent retries, claims, revoked approvers, number conflicts and unchanged balances.
$rcSpace = $t->check('create recurring documents workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic recurring documents', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$rcId = (int)$rcSpace['id'];
$rcBase = '/spaces/' . $rcId;
$rcContact = $t->check('create recurring client', $a, 'POST', $rcBase . '/contacts',
    ['name' => 'Synthetic recurring client', 'kind' => 'both'], 201);
$rcTemplates = $rcBase . '/invoice-recurring-templates';
$rcDbConn = \OC::$server->get(\OCP\IDBConnection::class);
$rcInt = \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT;
$rcService = \OC::$server->get(\OCA\LibreFinance\Domain\Invoicing\RecurringInvoiceTemplateService::class);
$rcLines = [['description' => 'Synthetic retainer', 'quantity' => 1, 'unitPriceMinor' => 1000, 'taxRuleId' => null]];
$rcSpec = static fn(array $o = []): array => $o + ['kind' => 'invoice', 'contactId' => (int)$rcContact['id'],
    'country' => 'BR', 'lines' => $rcLines, 'startOn' => '2027-01-31', 'count' => 3, 'stepMonths' => 1,
    'endOfMonth' => 'clamp', 'dueDays' => 10, 'numberPrefix' => 'REC'];
$rcBody = static fn(array $spec, array $preview, string $key): array => $spec + ['requestKey' => $key,
    'approvedIssueOn' => array_column($preview['occurrences'], 'issueOn'),
    'approvedTotalsMinor' => array_column($preview['occurrences'], 'totalMinor')];
$rcDocuments = static fn(string $prefix): array => array_values(array_filter(
    $t->checkModule('list recurring documents', $a, $app, 'GET', $rcBase . '/invoices', null, 200)['invoices'],
    static fn(array $i): bool => str_starts_with((string)$i['number'], $prefix)));
$rcRows = static function (int $templateId) use ($rcDbConn, $rcInt): array {
    $q = $rcDbConn->getQueryBuilder();
    $q->select('*')->from('lfi_rec_occurrences')
        ->where($q->expr()->eq('template_id', $q->createNamedParameter($templateId, $rcInt)))
        ->orderBy('occurrence_index', 'ASC');
    return $q->executeQuery()->fetchAllAssociative();
};
$rcUpdateRow = static function (int $templateId, int $index, array $set) use ($rcDbConn, $rcInt): void {
    $q = $rcDbConn->getQueryBuilder();
    $q->update('lfi_rec_occurrences');
    foreach ($set as $column => $value) { $q->set($column, $q->createNamedParameter($value, is_int($value) ? $rcInt : \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR)); }
    $q->where($q->expr()->eq('template_id', $q->createNamedParameter($templateId, $rcInt)))
        ->andWhere($q->expr()->eq('occurrence_index', $q->createNamedParameter($index, $rcInt)))
        ->executeStatement();
};
$rcStatuses = static fn(array $rows): array => array_column($rows, 'status');
$rcJournals = static fn(): array => $t->check('recurring workspace journals', $a, 'GET', $rcBase . '/journals', null, 200)['journals'];
$rcObligations = static fn(): array => $t->checkModule('recurring workspace obligations', $a, 'librefinance_obligations',
    'GET', $rcBase . '/obligations', null, 200)['obligations'];

// Preview: month-end clamp, exact amounts, no write, no access for outsiders.
$rcPreview = $t->checkModule('preview month-end dates and exact amounts', $a, $app, 'POST', $rcTemplates . '/preview',
    $rcSpec(), 200, static fn(array $v): bool => array_column($v['occurrences'], 'issueOn') === ['2027-01-31', '2027-02-28', '2027-03-31']
        && array_column($v['occurrences'], 'dueOn') === ['2027-02-10', '2027-03-10', '2027-04-10']
        && array_column($v['occurrences'], 'totalMinor') === [1000, 1000, 1000] && $v['totalMinor'] === 3000);
$t->checkModule('preview wrote no template', $a, $app, 'GET', $rcTemplates, null, 200,
    static fn(array $v): bool => $v['templates'] === []);
$t->checkModule('leap-year preview clamps to the 29th and recovers the 31st', $a, $app, 'POST', $rcTemplates . '/preview',
    $rcSpec(['startOn' => '2028-01-31']), 200, static fn(array $v): bool =>
        array_column($v['occurrences'], 'issueOn') === ['2028-01-31', '2028-02-29', '2028-03-31']);
$t->checkModule('reject mode refuses a missing month-end day', $a, $app, 'POST', $rcTemplates . '/preview',
    $rcSpec(['endOfMonth' => 'reject']), 422);
$t->checkModule('outsider cannot preview', $b, $app, 'POST', $rcTemplates . '/preview', $rcSpec(), 404);

// Approval: only the reviewed preview, idempotent retry, drafts-only generation.
$rcBefore = ['journals' => $rcJournals(), 'obligations' => $rcObligations()];
$t->checkModule('a stale preview is refused', $a, $app, 'POST', $rcTemplates,
    array_replace($rcBody($rcSpec(), $rcPreview, 'rc-stale-' . $tag), ['approvedTotalsMinor' => [1, 1, 1]]), 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'preview_changed');
$rcTemplate = $t->checkModule('approve exactly the reviewed preview', $a, $app, 'POST', $rcTemplates,
    $rcBody($rcSpec(), $rcPreview, 'rc-main-' . $tag), 201, static fn(array $v): bool => $v['status'] === 'active'
        && $v['approvedBy'] === $a && $v['approvedAt'] > 0 && $rcStatuses($v['occurrences']) === ['pending', 'pending', 'pending']);
$rcTid = (int)$rcTemplate['id'];
$t->checkModule('a retried approval returns the stored template', $a, $app, 'POST', $rcTemplates,
    $rcBody($rcSpec(), $rcPreview, 'rc-main-' . $tag), 201, static fn(array $v): bool => (int)$v['id'] === $rcTid);
$t->checkModule('the retry created no second template', $a, $app, 'GET', $rcTemplates, null, 200,
    static fn(array $v): bool => count($v['templates']) === 1);
$t->checkModule('outsider cannot approve', $b, $app, 'POST', $rcTemplates,
    $rcBody($rcSpec(), $rcPreview, 'rc-outsider-' . $tag), 404);
$t->record('approval alone generates no draft', $rcDocuments('REC-') === [], 'local assertion', []);

// Generation: only the due date, never twice, never more than a draft.
$rcRun = $rcService->generateDue('2027-01-31', 50);
$rcDrafts = $rcDocuments('REC-' . $rcTid . '-');
$t->record('the first due date creates exactly one draft', $rcRun['created'] === 1 && count($rcDrafts) === 1
    && $rcDrafts[0]['status'] === 'draft' && (int)$rcDrafts[0]['total_minor'] === 1000
    && $rcDrafts[0]['number'] === 'REC-' . $rcTid . '-1' && $rcDrafts[0]['issue_on'] === '2027-01-31', 'local assertion', $rcRun);
$rcRetry = $rcService->generateDue('2027-01-31', 50);
$t->record('a retried run creates nothing', $rcRetry['processed'] === 0 && count($rcDocuments('REC-' . $rcTid . '-')) === 1,
    'local assertion', $rcRetry);
$t->checkModule('occurrence identity is recorded through the origin identity key', $a, $app, 'GET', $rcBase
    . '/invoice-origin-identities?' . http_build_query(['sourceNamespace' => 'librefinance.recurrence',
        'sourceCompany' => 'template-' . $rcTid, 'resource' => 'invoice', 'sourceRecordId' => 'occurrence-1']), null, 200,
    static fn(array $v): bool => (int)($v['invoiceId'] ?? 0) === (int)$rcDrafts[0]['id']);

// Concurrent workers: a fresh claim by another worker is respected; a stale claim is recovered once.
$rcUpdateRow($rcTid, 2, ['status' => 'claimed', 'updated_at' => time()]);
$rcBusy = $rcService->generateDue('2027-02-28', 50);
$t->record('an occurrence claimed by another worker is not generated twice', $rcBusy['created'] === 0
    && count($rcDocuments('REC-' . $rcTid . '-')) === 1, 'local assertion', $rcBusy);
$rcUpdateRow($rcTid, 2, ['updated_at' => time() - 7200]);
$rcRecovered = $rcService->generateDue('2027-02-28', 50);
$rcAgain = $rcService->generateDue('2027-02-28', 50);
$t->record('a stale claim is recovered exactly once', $rcRecovered['created'] === 1 && $rcAgain['created'] === 0
    && count($rcDocuments('REC-' . $rcTid . '-')) === 2, 'local assertion', ['run' => $rcRecovered, 'again' => $rcAgain]);
$rcDuplicate = 'inserted';
try {
    $q = $rcDbConn->getQueryBuilder();
    $q->insert('lfi_rec_occurrences')->values(['space_id' => $q->createNamedParameter($rcId, $rcInt),
        'template_id' => $q->createNamedParameter($rcTid, $rcInt), 'occurrence_index' => $q->createNamedParameter(1, $rcInt),
        'issue_on' => $q->createNamedParameter('2027-01-31'), 'due_on' => $q->createNamedParameter('2027-02-10'),
        'expected_total_minor' => $q->createNamedParameter(1000, $rcInt), 'status' => $q->createNamedParameter('pending'),
        'attempts' => $q->createNamedParameter(0, $rcInt), 'created_at' => $q->createNamedParameter(time(), $rcInt),
        'updated_at' => $q->createNamedParameter(time(), $rcInt)])->executeStatement();
} catch (\OCP\DB\Exception $e) {
    $rcDuplicate = $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION ? 'unique' : 'other';
}
$t->record('the unique (template, occurrence) key rejects a duplicate identity', $rcDuplicate === 'unique', $rcDuplicate, []);

// Number conflict: a foreign document with the number blocks the occurrence without a duplicate draft.
$t->checkModule('a foreign draft takes the next recurring number', $a, $app, 'POST', $rcBase . '/invoices', [
    'number' => 'REC-' . $rcTid . '-3', 'kind' => 'invoice', 'contactId' => (int)$rcContact['id'],
    'issueOn' => '2027-03-30', 'dueOn' => '2027-04-30', 'country' => 'BR', 'lines' => $rcLines], 201);
$rcConflict = $rcService->generateDue('2027-03-31', 50);
$rcConflictRows = $rcRows($rcTid);
$t->record('a number conflict blocks the occurrence and creates no duplicate', $rcConflict['blocked'] === 1
    && $rcConflictRows[2]['status'] === 'blocked' && $rcConflictRows[2]['blocked_reason'] === 'invoice_number_conflict'
    && count($rcDocuments('REC-' . $rcTid . '-3')) === 1, 'local assertion', $rcConflict);

// Crash recovery: an exactly matching unidentified draft is adopted, never duplicated.
$rcAdoptPreview = $t->checkModule('preview adoption template', $a, $app, 'POST', $rcTemplates . '/preview',
    $rcSpec(['startOn' => '2027-06-15', 'count' => 1, 'numberPrefix' => 'ADOPT']), 200);
$rcAdopt = $t->checkModule('approve adoption template', $a, $app, 'POST', $rcTemplates,
    $rcBody($rcSpec(['startOn' => '2027-06-15', 'count' => 1, 'numberPrefix' => 'ADOPT']), $rcAdoptPreview, 'rc-adopt-' . $tag), 201);
$rcAdoptId = (int)$rcAdopt['id'];
$rcOrphan = $t->checkModule('a draft left by a crashed attempt exists', $a, $app, 'POST', $rcBase . '/invoices', [
    'number' => 'ADOPT-' . $rcAdoptId . '-1', 'kind' => 'invoice', 'contactId' => (int)$rcContact['id'],
    'issueOn' => '2027-06-15', 'dueOn' => '2027-06-25', 'country' => 'BR', 'lines' => $rcLines], 201);
$rcAdopted = $rcService->generateDue('2027-06-15', 50);
$rcAdoptRows = $rcRows($rcAdoptId);
$t->record('the matching draft is adopted instead of duplicated', $rcAdopted['created'] === 1
    && (int)$rcAdoptRows[0]['invoice_id'] === (int)$rcOrphan['id']
    && count($rcDocuments('ADOPT-' . $rcAdoptId . '-')) === 1, 'local assertion', $rcAdopted);

// Pause, resume and stop; leap-year schedule; bills.
$rcLifePreview = $t->checkModule('preview a leap-year purchase schedule', $a, $app, 'POST', $rcTemplates . '/preview',
    $rcSpec(['kind' => 'bill', 'startOn' => '2028-01-31', 'numberPrefix' => 'LIFE']), 200,
    static fn(array $v): bool => array_column($v['occurrences'], 'issueOn') === ['2028-01-31', '2028-02-29', '2028-03-31']);
$rcLife = $t->checkModule('approve the purchase schedule', $a, $app, 'POST', $rcTemplates,
    $rcBody($rcSpec(['kind' => 'bill', 'startOn' => '2028-01-31', 'numberPrefix' => 'LIFE']), $rcLifePreview, 'rc-life-' . $tag), 201);
$rcLifeId = (int)$rcLife['id'];
$t->checkModule('pause the schedule', $a, $app, 'POST', $rcTemplates . '/' . $rcLifeId . '/pause', [], 200,
    static fn(array $v): bool => $v['status'] === 'paused');
$rcPaused = $rcService->generateDue('2028-03-31', 50);
$t->record('a paused schedule generates nothing', $rcPaused['created'] === 0 && $rcDocuments('LIFE-') === [], 'local assertion', $rcPaused);
$t->checkModule('pausing twice is idempotent', $a, $app, 'POST', $rcTemplates . '/' . $rcLifeId . '/pause', [], 200);
$t->checkModule('resume the schedule', $a, $app, 'POST', $rcTemplates . '/' . $rcLifeId . '/resume', [], 200,
    static fn(array $v): bool => $v['status'] === 'active');
$rcResumed = $rcService->generateDue('2028-01-31', 50);
$rcLifeDrafts = $rcDocuments('LIFE-' . $rcLifeId . '-');
$t->record('a resumed schedule generates the purchase draft once', $rcResumed['created'] === 1
    && count($rcLifeDrafts) === 1 && $rcLifeDrafts[0]['kind'] === 'bill' && $rcLifeDrafts[0]['status'] === 'draft', 'local assertion', $rcResumed);
$t->checkModule('outsider cannot stop', $b, $app, 'POST', $rcTemplates . '/' . $rcLifeId . '/stop', [], 404);
$t->checkModule('stop the schedule', $a, $app, 'POST', $rcTemplates . '/' . $rcLifeId . '/stop', [], 200,
    static fn(array $v): bool => $v['status'] === 'stopped'
        && $rcStatuses($v['occurrences']) === ['created', 'cancelled', 'cancelled']);
$rcStopped = $rcService->generateDue('2028-03-31', 50);
$t->record('a stopped schedule generates nothing and keeps the draft', $rcStopped['created'] === 0
    && count($rcDocuments('LIFE-' . $rcLifeId . '-')) === 1, 'local assertion', $rcStopped);
$t->checkModule('stopping twice is idempotent', $a, $app, 'POST', $rcTemplates . '/' . $rcLifeId . '/stop', [], 200);
$t->checkModule('a stopped schedule cannot resume', $a, $app, 'POST', $rcTemplates . '/' . $rcLifeId . '/resume', [], 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'recurrence_stopped');
$t->checkModule('unknown template is not found', $a, $app, 'POST', $rcTemplates . '/99999999/pause', [], 404);

// Revoked approver: the occurrence is blocked, never created; a resume by an authorized user retries it.
$t->check('grant B manager on the recurring workspace', $a, 'POST', $rcBase . '/members', ['uid' => $b, 'role' => 'manager'], 200);
$rcRevokedSpec = $rcSpec(['startOn' => '2029-05-10', 'count' => 1, 'numberPrefix' => 'REVOKED']);
$rcRevokedPreview = $t->checkModule('manager B previews', $b, $app, 'POST', $rcTemplates . '/preview', $rcRevokedSpec, 200);
$rcRevoked = $t->checkModule('manager B approves', $b, $app, 'POST', $rcTemplates,
    $rcBody($rcRevokedSpec, $rcRevokedPreview, 'rc-revoked-' . $tag), 201, static fn(array $v): bool => $v['approvedBy'] === $b);
$rcRevokedId = (int)$rcRevoked['id'];
$t->check('revoke manager B', $a, 'DELETE', $rcBase . '/members/' . $b, null, 200);
$rcDenied = $rcService->generateDue('2029-05-10', 50);
$rcDeniedRows = $rcRows($rcRevokedId);
$t->record('a revoked approver blocks the occurrence without creating a draft', $rcDenied['blocked'] === 1
    && $rcDenied['created'] === 0 && $rcDeniedRows[0]['status'] === 'blocked'
    && in_array($rcDeniedRows[0]['blocked_reason'], ['space_not_found', 'permission_denied'], true)
    && $rcDocuments('REVOKED-') === [], 'local assertion', $rcDenied);
$t->checkModule('an authorized owner resumes and becomes the approver', $a, $app, 'POST',
    $rcTemplates . '/' . $rcRevokedId . '/pause', [], 200);
$t->checkModule('resume retries blocked dates', $a, $app, 'POST', $rcTemplates . '/' . $rcRevokedId . '/resume', [], 200,
    static fn(array $v): bool => $v['approvedBy'] === $a && $rcStatuses($v['occurrences']) === ['pending']);
$rcRetried = $rcService->generateDue('2029-05-10', 50);
$t->record('the retry creates the draft once', $rcRetried['created'] === 1 && count($rcDocuments('REVOKED-')) === 1,
    'local assertion', $rcRetried);

// Resume on an ACTIVE template retries blocked occurrences without a prior pause; with nothing
// blocked it stays an idempotent no-op.
$rcDirectSpec = $rcSpec(['startOn' => '2031-03-01', 'count' => 1, 'numberPrefix' => 'DIRECT']);
$rcDirectPreview = $t->checkModule('preview direct-resume template', $a, $app, 'POST', $rcTemplates . '/preview', $rcDirectSpec, 200);
$rcDirect = $t->checkModule('approve direct-resume template', $a, $app, 'POST', $rcTemplates,
    $rcBody($rcDirectSpec, $rcDirectPreview, 'rc-direct-' . $tag), 201);
$rcDirectId = (int)$rcDirect['id'];
$t->checkModule('resume with nothing blocked is a no-op', $a, $app, 'POST', $rcTemplates . '/' . $rcDirectId . '/resume', [], 200,
    static fn(array $v): bool => $v['version'] === 0 && $rcStatuses($v['occurrences']) === ['pending']);
$q = $rcDbConn->getQueryBuilder();
$q->update('lf_spaces')->set('currency', $q->createNamedParameter('USD'))
    ->where($q->expr()->eq('id', $q->createNamedParameter($rcId, $rcInt)))->executeStatement();
$rcDirectBlocked = $rcService->generateDue('2031-03-01', 50);
$q = $rcDbConn->getQueryBuilder();
$q->update('lf_spaces')->set('currency', $q->createNamedParameter('BRL'))
    ->where($q->expr()->eq('id', $q->createNamedParameter($rcId, $rcInt)))->executeStatement();
$t->record('the direct-resume occurrence is blocked while the template stays active', $rcDirectBlocked['blocked'] === 1
    && $rcRows($rcDirectId)[0]['status'] === 'blocked' && $rcDocuments('DIRECT-') === [], 'local assertion', $rcDirectBlocked);
$t->checkModule('resume on the active template returns blocked dates to pending', $a, $app, 'POST',
    $rcTemplates . '/' . $rcDirectId . '/resume', [], 200, static fn(array $v): bool => $v['status'] === 'active'
        && $v['approvedBy'] === $a && $rcStatuses($v['occurrences']) === ['pending']);
$rcDirectRun = $rcService->generateDue('2031-03-01', 50);
$t->record('the retry after a direct resume creates the draft once', $rcDirectRun['created'] === 1
    && count($rcDocuments('DIRECT-')) === 1, 'local assertion', $rcDirectRun);

// A currency change after approval blocks instead of creating a wrong draft.
$rcCurrencySpec = $rcSpec(['startOn' => '2030-02-01', 'count' => 1, 'numberPrefix' => 'CUR']);
$rcCurrencyPreview = $t->checkModule('preview currency template', $a, $app, 'POST', $rcTemplates . '/preview', $rcCurrencySpec, 200);
$rcCurrency = $t->checkModule('approve currency template', $a, $app, 'POST', $rcTemplates,
    $rcBody($rcCurrencySpec, $rcCurrencyPreview, 'rc-cur-' . $tag), 201);
$q = $rcDbConn->getQueryBuilder();
$q->update('lf_spaces')->set('currency', $q->createNamedParameter('USD'))
    ->where($q->expr()->eq('id', $q->createNamedParameter($rcId, $rcInt)))->executeStatement();
$rcCurrencyRun = $rcService->generateDue('2030-02-01', 50);
$rcCurrencyRows = $rcRows((int)$rcCurrency['id']);
$q = $rcDbConn->getQueryBuilder();
$q->update('lf_spaces')->set('currency', $q->createNamedParameter('BRL'))
    ->where($q->expr()->eq('id', $q->createNamedParameter($rcId, $rcInt)))->executeStatement();
$t->record('a changed currency blocks the occurrence', $rcCurrencyRun['blocked'] === 1
    && $rcCurrencyRows[0]['blocked_reason'] === 'currency_mismatch' && $rcDocuments('CUR-') === [], 'local assertion', $rcCurrencyRun);

// Financial balances are untouched: drafts only, no journal, obligation, allocation or payment.
$t->record('generation posted no journal and created no obligation', $rcJournals() === $rcBefore['journals']
    && $rcObligations() === $rcBefore['obligations'], 'local assertion', []);
$t->record('every generated document is an unpaid draft', array_reduce($rcDocuments(''), static fn(bool $ok, array $i): bool =>
    $ok && $i['status'] === 'draft' && (int)$i['paid_minor'] === 0, true), 'local assertion', []);

// Repetition rules for documents: weekly until a date, lead days and opt-in automatic issue.
$rcRuleSpec = $rcSpec(['startOn' => '2032-03-01', 'count' => 0, 'frequency' => 'weekly', 'limitBy' => 'until',
    'untilOn' => '2032-03-15', 'leadDays' => 2, 'autoIssue' => true, 'numberPrefix' => 'WK']);
$rcRulePreview = $t->checkModule('preview a weekly rule until a date', $a, $app, 'POST', $rcTemplates . '/preview',
    $rcRuleSpec, 200, static fn(array $v): bool =>
        array_column($v['occurrences'], 'issueOn') === ['2032-03-01', '2032-03-08', '2032-03-15']
        && $v['occurrences'][0]['generateOn'] === '2032-02-28' && $v['complete'] === true
        && $v['autoIssue'] === true && $v['rule']['rrule'] === 'FREQ=WEEKLY;INTERVAL=1;UNTIL=20320315');
$rcRule = $t->checkModule('approve the weekly rule with automatic issue', $a, $app, 'POST', $rcTemplates,
    $rcBody($rcRuleSpec, $rcRulePreview, 'rc-rule-' . $tag), 201,
    static fn(array $v): bool => $v['autoIssue'] === true && $v['rule']['limitBy'] === 'until');
$rcRuleTid = (int)$rcRule['id'];
$rcService->generateDue('2032-02-27', 50);
$t->record('lead days: no draft before the creation date', $rcDocuments('WK-') === [], 'local assertion', []);
$rcService->generateDue('2032-02-28', 50);
$rcRuleDocs = $rcDocuments('WK-' . $rcRuleTid . '-');
$t->record('lead days: the draft exists two days early and is not issued before its date',
    count($rcRuleDocs) === 1 && $rcRuleDocs[0]['status'] === 'draft'
    && $rcRows($rcRuleTid)[0]['auto_issue_state'] === 'pending', 'local assertion', $rcRuleDocs);
$rcService->generateDue('2032-03-01', 50);
$rcRuleDocs = $rcDocuments('WK-' . $rcRuleTid . '-1');
$t->record('automatic issue: the draft is issued on its issue date',
    count($rcRuleDocs) === 1 && $rcRuleDocs[0]['status'] === 'issued'
    && $rcRows($rcRuleTid)[0]['auto_issue_state'] === 'issued', 'local assertion', $rcRuleDocs);
$rcNever = $t->checkModule('a monthly rule without end lists the dates up to the horizon', $a, $app, 'POST',
    $rcTemplates . '/preview', $rcSpec(['startOn' => '2033-01-10', 'count' => 0, 'limitBy' => 'never']), 200,
    static fn(array $v): bool => $v['complete'] === false && count($v['occurrences']) >= 25
        && $v['occurrences'][1]['issueOn'] === '2033-02-10');
$t->checkModule('an until date before the start is refused', $a, $app, 'POST', $rcTemplates . '/preview',
    $rcSpec(['startOn' => '2033-01-10', 'limitBy' => 'until', 'untilOn' => '2032-12-31']), 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_recurrence');
$t->checkModule('automatic issue is refused for a start in the past', $a, $app, 'POST', $rcTemplates . '/preview',
    $rcSpec(['startOn' => '2020-01-06', 'count' => 2, 'autoIssue' => true]), 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'auto_issue_past_start');
$t->checkModule('a rule without end cannot start in the past', $a, $app, 'POST', $rcTemplates . '/preview',
    $rcSpec(['startOn' => '2020-01-06', 'count' => 0, 'frequency' => 'weekly', 'limitBy' => 'never']), 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'recurrence_start_in_past');
// A draft edited after generation is not issued automatically: a person reviews it.
$rcChgSpec = $rcSpec(['startOn' => '2032-05-03', 'count' => 1, 'leadDays' => 1, 'autoIssue' => true, 'numberPrefix' => 'CHG']);
$rcChgPreview = $t->checkModule('preview an automatic issue template', $a, $app, 'POST', $rcTemplates . '/preview', $rcChgSpec, 200);
$rcChg = $t->checkModule('approve an automatic issue template', $a, $app, 'POST', $rcTemplates,
    $rcBody($rcChgSpec, $rcChgPreview, 'rc-chg-' . $tag), 201);
$rcChgId = (int)$rcChg['id'];
$rcService->generateDue('2032-05-02', 50);
$q = $rcDbConn->getQueryBuilder();
$q->update('lfi_invoices')->set('version', $q->createFunction('version + 1'))
    ->where($q->expr()->eq('space_id', $q->createNamedParameter($rcId, $rcInt)))
    ->andWhere($q->expr()->like('number', $q->createNamedParameter('CHG-' . $rcChgId . '-%')))->executeStatement();
$rcService->generateDue('2032-05-03', 50);
$rcChgRow = $rcRows($rcChgId)[0];
$t->record('automatic issue refuses a draft edited after generation', $rcChgRow['auto_issue_state'] === 'failed'
    && $rcChgRow['issue_error'] === 'draft_changed' && $rcDocuments('CHG-' . $rcChgId . '-')[0]['status'] === 'draft',
    'local assertion', $rcChgRow);
// ---- Document category: only a leaf of the document's nature classifies it, bound to the version.
$catIncomeRoot=$t->check('category: income group',$a,'POST',$base.'/categories',
    ['code'=>'DCI_'.$tag,'name'=>'Synthetic income group','kind'=>'income','accountId'=>$chart['4000']],201);
$catIncomeLeaf=$t->check('category: income leaf',$a,'POST',$base.'/categories',
    ['code'=>'DCL_'.$tag,'name'=>'Synthetic income leaf','kind'=>'income','parentId'=>(int)$catIncomeRoot['id']],201);
$catExpense=$t->check('category: expense leaf',$a,'POST',$base.'/categories',
    ['code'=>'DCE_'.$tag,'name'=>'Synthetic expense leaf','kind'=>'expense','accountId'=>$chart['5000']],201);
$catInvoice=$t->checkModule('category: separate sales draft',$a,$app,'POST',$base.'/invoices',
    array_replace($invoicePayload,['number'=>'CAT-'.$tag,'lines'=>[['description'=>'Classified service',
        'quantity'=>1,'unitPriceMinor'=>500,'taxRuleId'=>null]]]),201);
$catInvoiceId=(int)$catInvoice['id'];
$catVersion=static function() use($t,$a,$app,$base,$catInvoiceId):int{
    $r=$t->requestModule($a,$app,'GET',$base.'/invoices/'.$catInvoiceId,null);
    return (int)($r['body']['invoice']['version']??-1);
};
$v0=$catVersion();
$t->checkModule('category: parent category never classifies a document',$a,$app,'PUT',
    $base.'/invoices/'.$catInvoiceId.'/category',['categoryId'=>(int)$catIncomeRoot['id'],'expectedVersion'=>$v0],422,
    static fn(array $v):bool=>($v['error']??null)==='category_not_leaf');
$t->checkModule('category: expense category never classifies a sale',$a,$app,'PUT',
    $base.'/invoices/'.$catInvoiceId.'/category',['categoryId'=>(int)$catExpense['id'],'expectedVersion'=>$v0],422,
    static fn(array $v):bool=>($v['error']??null)==='category_kind_mismatch');
$t->checkModule('category: unknown category is not found',$a,$app,'PUT',
    $base.'/invoices/'.$catInvoiceId.'/category',['categoryId'=>999999999,'expectedVersion'=>$v0],404);
$t->checkModule('category: viewer B cannot classify',$b,$app,'PUT',
    $base.'/invoices/'.$catInvoiceId.'/category',['categoryId'=>(int)$catIncomeLeaf['id'],'expectedVersion'=>$v0],404);
$t->checkModule('category: income leaf classifies the sale and bumps the version',$a,$app,'PUT',
    $base.'/invoices/'.$catInvoiceId.'/category',['categoryId'=>(int)$catIncomeLeaf['id'],'expectedVersion'=>$v0],200,
    static fn(array $v):bool=>($v['category_id']??null)===(int)$catIncomeLeaf['id'] && ($v['version']??null)===$v0+1);
$t->checkModule('category: stale version conflicts',$a,$app,'PUT',
    $base.'/invoices/'.$catInvoiceId.'/category',['categoryId'=>null,'expectedVersion'=>$v0],409,
    static fn(array $v):bool=>($v['error']??null)==='invoice_concurrent_change');
$t->checkModule('category: detail and list carry the classification',$a,$app,'GET',
    $base.'/invoices?kind=invoice&status=draft',null,200,
    static fn(array $v):bool=>count(array_filter($v['invoices']??[],static fn(array $r):bool=>
        (int)$r['id']===$catInvoiceId && ($r['category_id']??null)===(int)$catIncomeLeaf['id']))===1);
$t->checkModule('category: a group filter includes documents of its subcategories',$a,$app,'GET',
    $base.'/invoices?categoryId='.(int)$catIncomeRoot['id'],null,200,
    static fn(array $v):bool=>array_map(static fn(array $r):int=>(int)$r['id'],$v['invoices']??[])===[$catInvoiceId]);
$t->checkModule('category: another category filters the document out',$a,$app,'GET',
    $base.'/invoices?categoryId='.(int)$catExpense['id'],null,200,
    static fn(array $v):bool=>($v['invoices']??null)===[]);
$t->check('category: a used category cannot receive subcategories',$a,'POST',$base.'/categories',
    ['code'=>'DCS_'.$tag,'name'=>'Too late','kind'=>'income','parentId'=>(int)$catIncomeLeaf['id']],409,
    static fn(array $v):bool=>($v['error']??null)==='category_in_use');
$t->check('category: a used category cannot be deleted',$a,'DELETE',$base.'/categories/'.(int)$catIncomeLeaf['id'],null,409,
    static fn(array $v):bool=>($v['error']??null)==='category_in_use');
$t->check('category: a used category cannot change its nature',$a,'PUT',$base.'/categories/'.(int)$catIncomeLeaf['id'],
    ['name'=>'Synthetic income leaf','color'=>'#123456','kind'=>'expense'],409,
    static fn(array $v):bool=>($v['error']??null)==='category_in_use');
$t->checkModule('category: clearing the classification',$a,$app,'PUT',
    $base.'/invoices/'.$catInvoiceId.'/category',['categoryId'=>null,'expectedVersion'=>$v0+1],200,
    static fn(array $v):bool=>array_key_exists('category_id',$v) && $v['category_id']===null && ($v['version']??null)===$v0+2);
$t->check('category: once unused it can be deleted',$a,'DELETE',$base.'/categories/'.(int)$catIncomeLeaf['id'],null,200,
    static fn(array $v):bool=>($v['deleted']??null)===true);
$t->checkModule('category: a deleted category no longer classifies',$a,$app,'PUT',
    $base.'/invoices/'.$catInvoiceId.'/category',['categoryId'=>(int)$catIncomeLeaf['id'],'expectedVersion'=>$v0+2],404);
// Several drafts at once: each one is confirmed or removed alone (issue #46).
$sevSpace = $t->check('create a space for several drafts', $a, 'POST', '/spaces', ['name' => 'Synthetic several drafts', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$sevBase = '/spaces/' . (int)$sevSpace['id'];
$sevContact = (int)$t->check('create its customer', $a, 'POST', $sevBase . '/contacts', ['name' => 'Synthetic several customer', 'kind' => 'customer'], 201)['id'];
$sevDraft = static fn(string $number): array => ['expectedVersion' => 0, 'id' => (int)$t->checkModule('draft ' . $number, $a, $app, 'POST', $sevBase . '/invoices',
    ['number' => 'SEV-' . $number, 'kind' => 'invoice', 'contactId' => $sevContact, 'issueOn' => '2026-11-01', 'dueOn' => '2026-12-10', 'country' => 'BR',
        'lines' => [['description' => 'Synthetic', 'quantity' => 1, 'unitPriceMinor' => 1000]]], 201)['id']];
[$sevOne, $sevTwo, $sevThree] = [$sevDraft('1'), $sevDraft('2'), $sevDraft('3')];
$sevCall = static fn(string $label, string $action, array $rows, int $status = 200, ?callable $test = null, string $who = 'lfmaintestA'): array
    => $t->checkModule($label, $who, $app, 'POST', $sevBase . '/invoices/drafts', ['action' => $action, 'documents' => $rows], $status, $test);
$sevStatus = static fn(): array => array_column($t->checkModule('read the documents', $a, $app, 'GET', $sevBase . '/invoices', null, 200)['invoices'], 'status', 'id');
$sevCall('a stranger confirms nothing', 'issue', [$sevOne], 404, null, $b);
$t->check('let B only read', $a, 'POST', $sevBase . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$sevCall('a reader confirms nothing', 'issue', [$sevOne], 403, null, $b);
$sevCall('a reader removes nothing', 'remove', [$sevOne], 403, null, $b);
$sevCall('a document twice is refused', 'issue', [$sevOne, $sevOne], 422);
$sevCall('another action is refused', 'cancel', [$sevOne], 422);
$t->record('refused lists change nothing', array_unique(array_values($sevStatus())) === ['draft'], 'drafts');
$sevForeign = ['id' => $catInvoiceId, 'expectedVersion' => 0];
$sevCall('good drafts are confirmed and the others say why not', 'issue', [$sevOne, ['expectedVersion' => 9] + $sevTwo, $sevForeign, $sevThree], 200,
    static fn(array $v): bool => $v['done'] === 2 && $v['refused'] === 2 && array_column($v['results'], 'error') === [null, 'invoice_concurrent_change', 'invoice_not_found', null]);
$sevBills = $t->checkModule('read the receivables', $a, 'librefinance_obligations', 'GET', $sevBase . '/obligations', null, 200)['obligations'];
$t->record('each confirmed draft has one receivable', count($sevBills) === 2, (string)count($sevBills));
$sevCall('confirming again changes nothing', 'issue', [$sevOne, $sevThree], 200,
    static fn(array $v): bool => $v['done'] === 0 && array_column($v['results'], 'error') === ['invoice_not_draft', 'invoice_not_draft']);
$sevCall('a confirmed document is never removed', 'remove', [$sevOne, $sevTwo], 200,
    static fn(array $v): bool => array_column($v['results'], 'done') === [false, true]);
$sevFound = $sevStatus();
$t->record('the draft left the list and the others stay', ($sevFound[$sevOne['id']] ?? null) === 'issued' && ($sevFound[$sevThree['id']] ?? null) === 'issued'
    && !isset($sevFound[$sevTwo['id']]), json_encode($sevFound));
// Another due date for several drafts: nothing else of them changes.
$dueOld = ['expectedVersion' => 0, 'id' => (int)$t->checkModule('a draft issued later', $a, $app, 'POST', $sevBase . '/invoices',
    ['number' => 'SEV-LATE', 'kind' => 'invoice', 'contactId' => $sevContact, 'issueOn' => '2026-12-20', 'dueOn' => '2026-12-30', 'country' => 'BR',
        'lines' => [['description' => 'Synthetic', 'quantity' => 1, 'unitPriceMinor' => 1000]]], 201)['id']];
[$dueOne, $dueTwo] = [$sevDraft('4'), $sevDraft('5')];
$dueCall = static fn(string $label, array $body, int $status = 200, ?callable $test = null, string $who = 'lfmaintestA'): array
    => $t->checkModule($label, $who, $app, 'POST', $sevBase . '/invoices/drafts', $body + ['action' => 'due', 'documents' => [$dueOne]], $status, $test);
$dueRead = static fn(array $row): array => $t->checkModule('read one draft', $a, $app, 'GET', $sevBase . '/invoices/' . $row['id'], null, 200)['invoice'];
$dueBefore = $dueRead($dueOne);
$dueCall('a reader changes no due date', ['dueOn' => '2026-12-15'], 403, null, $b);
$dueCall('the date is required', [], 422);
$dueCall('a day that does not exist is refused', ['dueOn' => '2026-02-30'], 422);
$dueCall('confirming never takes a date', ['action' => 'issue', 'dueOn' => '2026-12-15'], 422);
$t->record('refused requests change nothing', $dueRead($dueOne) == $dueBefore, 'draft');
$dueCall('each draft takes the date or says why not', ['dueOn' => '2026-12-15', 'documents' => [$dueOne, $dueOld, ['expectedVersion' => 9] + $dueTwo, $sevOne, $sevForeign]], 200,
    static fn(array $v): bool => array_column($v['results'], 'error') === [null, 'invalid_invoice_period', 'invoice_concurrent_change', 'invoice_not_draft', 'invoice_not_found']);
$dueAfter = $dueRead($dueOne);
$dueDiff = array_keys(array_filter($dueAfter, static fn(mixed $v, string $k): bool => $v != ($dueBefore[$k] ?? null), ARRAY_FILTER_USE_BOTH));
sort($dueDiff);
$t->record('only the due date and the revision changed', $dueAfter['due_on'] === '2026-12-15' && $dueAfter['version'] === 1 && $dueDiff === ['due_on', 'version'], json_encode($dueDiff));
$dueCall('the earlier revision no longer counts', ['dueOn' => '2026-12-16'], 200, static fn(array $v): bool => $v['results'][0]['error'] === 'invoice_concurrent_change');
$sevCall('the draft is confirmed with the new date', 'issue', [['expectedVersion' => 1] + $dueOne], 200, static fn(array $v): bool => $v['done'] === 1);
$dueDates = array_column($t->checkModule('read the receivables again', $a, 'librefinance_obligations', 'GET', $sevBase . '/obligations', null, 200)['obligations'], 'due_on');
$t->record('the receivable follows it', in_array('2026-12-15', $dueDates, true), json_encode($dueDates));
$t->finish();
