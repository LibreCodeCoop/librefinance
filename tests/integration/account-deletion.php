<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
// The HTTP checks need no Nextcloud internals. The direct service and migration checks run
// only inside the bootstrapped basic suite, where the harness and the local database are the
// same instance. A standalone run never loads a local server tree: LF_BASE_URL may point to a
// different instance, whose workspace ids are unknown (or foreign) to a local database.
require_once __DIR__ . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;
// Runs inside the basic suite (required by journal-reversal.php) with the
// shared harness, or standalone with its own harness and completion marker.
$standalone = !(($t ?? null) instanceof TestHarness);
$harness = $standalone ? new TestHarness() : $t;
(static function (TestHarness $t): void {
$a='lfmaintestA'; $b='lfmaintestB'; $tag=bin2hex(random_bytes(5));
$space=$t->check('create delete-test space', $a, 'POST', '/spaces',
    ['name'=>'Account deletion '.$tag,'kind'=>'organization','currency'=>'BRL'], 201);
$base='/spaces/'.(int)$space['id'];
$plan=$t->check('load original chart', $a, 'GET', $base.'/accounts',null,200);
$byCode=array_column($plan['accounts'],'id','code');
$created=$t->check('create new unused account',$a,'POST',$base.'/accounts',
    ['code'=>'TEST_'.strtoupper($tag),'name'=>'Disposable account','class'=>'asset','isBank'=>true],201);
$unused=(int)$created['id'];
$t->check('stranger cannot preview',$b,'GET',$base.'/accounts/'.$unused.'/deletion',null,404);
$t->check('unused account preflight',$a,'GET',$base.'/accounts/'.$unused.'/deletion',null,200,
    static fn(array $v):bool=>($v['canDelete']??null)===true && $v['reasons']===[]);
$t->check('stranger denied account deletion',$b,'DELETE',$base.'/accounts/'.$unused,null,404);
$t->check('delete unused account',$a,'DELETE',$base.'/accounts/'.$unused,null,200,
    static fn(array $v):bool=>($v['deleted']??false)===true);
$t->check('repeat delete is not found',$a,'DELETE',$base.'/accounts/'.$unused,null,404);
$t->check('unused account absent from list',$a,'GET',$base.'/accounts',null,200,
    static fn(array $v):bool=>count(array_filter($v['accounts'],
        static fn(array $x):bool=>$x['id']===$unused))===0);
$t->check('create category referencing account',$a,'POST',$base.'/categories',
    ['code'=>'LINK_'.$tag,'name'=>'Linked expense','kind'=>'expense',
      'accountId'=>(int)$byCode['5000']],201);
$t->check('account with category is blocked',$a,'GET',$base.'/accounts/'.$byCode['5000'].'/deletion',null,200,
    static fn(array $v):bool=>in_array('category_links',$v['reasons'],true));
$t->check('reject category-linked deletion',$a,'DELETE',$base.'/accounts/'.$byCode['5000'],null,409,
    static fn(array $v):bool=>($v['error']??null)==='account_in_use');
$hist=$t->check('create account for historical reversal',$a,'POST',$base.'/accounts',
    ['code'=>'HIST_'.strtoupper($tag),'name'=>'History account','class'=>'asset','isBank'=>true],201);
$hid=(int)$hist['id'];
$post=$t->check('post historical entry',$a,'POST',$base.'/journals',
    ['debitId'=>(int)$byCode['5000'],'creditId'=>$hid,
      'amountMinor'=>2599,'date'=>'2026-11-21','memo'=>'Posted then reversed',
      'externalKey'=>'hist:'.$tag.':A'],201);
$t->check('reverse entry and net balance',$a,'POST',$base.'/journals/'.(int)$post['id'].'/reverse',null,200);
$t->check('zero-balance account still has activity',$a,'GET',$base.'/accounts/'.$hid.'/deletion',null,200,
    static fn(array $v):bool=>in_array('journal_entries',$v['reasons'],true));
$t->check('zero-balance historical account cannot be deleted',$a,'DELETE',$base.'/accounts/'.$hid,null,409);
$t->check('enable banking',$a,'PUT',$base.'/modules/librefinance_banking',['enabled'=>true],200);
$bank=$t->check('create bank for pending statement',$a,'POST',$base.'/accounts',
    ['code'=>'STMT_'.strtoupper($tag),'name'=>'Pending statement','class'=>'asset','isBank'=>true],201);
$bid=(int)$bank['id'];
$csv="id,date,amount,description\n".$tag.",2026-11-21,1.00,Synthetic bank statement\n";
$t->checkModule('import unmatched statement',$a,'librefinance_banking','POST',$base.'/imports',
    ['bankAccountId'=>$bid,'csv'=>$csv],201);
$t->check('unposted statement blocks deletion',$a,'GET',$base.'/accounts/'.$bid.'/deletion',null,200,
    static fn(array $v):bool=>in_array('bank_transactions',$v['reasons'],true));
$t->check('unposted bank transaction prevents deletion',$a,'DELETE',$base.'/accounts/'.$bid,null,409);
$t->check('share viewer for ACL',$a,'POST',$base.'/members',['uid'=>$b,'role'=>'viewer'],200);
// Native OpenAPI contract (#184): exact account scalar types, workspace
// isolation of account identifiers and the manage capability on every mutation.
$t->check('account list scalar types',$a,'GET',$base.'/accounts',null,200,
    static fn(array $v):bool=>array_reduce($v['accounts']??[],
        static fn(bool $ok,array $x):bool=>$ok && is_int($x['id']) && is_bool($x['is_bank'])
            && is_bool($x['active']) && is_int($x['balance_minor'])
            && is_string($x['currency']) && array_key_exists('iban',$x)
            && array_key_exists('logo_version',$x)
            && ($x['logo_version']===null || is_int($x['logo_version'])),true));
$foreign=$t->check('create second workspace for isolation',$a,'POST','/spaces',
    ['name'=>'Account isolation '.$tag,'kind'=>'organization','currency'=>'BRL'],201);
$fbase='/spaces/'.(int)$foreign['id'];
$t->check('account id of another workspace is not found for preview',$a,'GET',
    $fbase.'/accounts/'.$bid.'/deletion',null,404,
    static fn(array $v):bool=>($v['error']??null)==='account_not_found');
$t->check('account id of another workspace is not found for update',$a,'PUT',
    $fbase.'/accounts/'.$bid,['name'=>'Leaked'],404,
    static fn(array $v):bool=>($v['error']??null)==='account_not_found');
$t->check('account id of another workspace is not found for delete',$a,'DELETE',
    $fbase.'/accounts/'.$bid,null,404,
    static fn(array $v):bool=>($v['error']??null)==='account_not_found');
$t->check('viewer denied deletion preflight',$b,'GET',$base.'/accounts/'.$bid.'/deletion',null,403);
$t->check('viewer cannot create account',$b,'POST',$base.'/accounts',
    ['code'=>'VIEW_'.strtoupper($tag),'name'=>'Viewer account','class'=>'asset'],403,
    static fn(array $v):bool=>($v['error']??null)==='permission_denied');
$t->check('viewer cannot update account',$b,'PUT',$base.'/accounts/'.$bid,['name'=>'Changed'],403,
    static fn(array $v):bool=>($v['error']??null)==='permission_denied');
$t->check('viewer denied DELETE',$b,'DELETE',$base.'/accounts/'.$bid,null,403);
$t->check('owner retains account after rejected DELETE',$a,'GET',$base.'/accounts',null,200,
    static fn(array $v):bool=>count(array_filter($v['accounts'],
      static fn(array $x):bool=>$x['id']===$bid && $x['active']))===1);
// HTTP-only hierarchy and template cases with their own HTTP fixtures: they need no
// Nextcloud internals, so they run in the standalone and in the bootstrapped run. Codes
// avoid the TPL- prefix, and nothing here applies a template, so later counts stay exact.
$hg=$t->check('http hierarchy: create group',$a,'POST',$base.'/accounts',
    ['code'=>'HG_'.$tag,'name'=>'HTTP group','class'=>'expense','kind'=>'group'],201);
$hl=$t->check('http hierarchy: create leaf under group',$a,'POST',$base.'/accounts',
    ['code'=>'HL_'.$tag,'name'=>'HTTP leaf','class'=>'expense','parentId'=>(int)$hg['id']],201,
    static fn(array $v):bool=>$v['kind']==='leaf' && $v['parent_id']===(int)$hg['id']);
$t->check('http hierarchy: category cannot link to a group',$a,'POST',$base.'/categories',
    ['code'=>'HGC_'.$tag,'name'=>'HTTP group category','kind'=>'expense','accountId'=>(int)$hg['id']],422,
    static fn(array $v):bool=>($v['error']??null)==='category_account_incompatible');
$hsub=$t->check('http hierarchy: create a child group under the group',$a,'POST',$base.'/accounts',
    ['code'=>'HS_'.$tag,'name'=>'HTTP sub group','class'=>'expense','kind'=>'group','parentId'=>(int)$hg['id']],201);
$t->check('http hierarchy: group cannot move under its own descendant group',$a,'PUT',$base.'/accounts/'.(int)$hg['id'].'/parent',
    ['parentId'=>(int)$hsub['id']],422,static fn(array $v):bool=>($v['error']??null)==='hierarchy_cycle');
// A same-class root leaf that is NOT a descendant of the moved group, so the ancestry walk
// cannot report a cycle first: the refusal is the parent-kind check alone.
$hx=$t->check('http hierarchy: create a same-class root leaf',$a,'POST',$base.'/accounts',
    ['code'=>'HX_'.$tag,'name'=>'HTTP root leaf','class'=>'expense'],201,
    static fn(array $v):bool=>$v['kind']==='leaf' && $v['parent_id']===null);
$t->check('http hierarchy: a leaf is not a valid parent (control)',$a,'PUT',$base.'/accounts/'.(int)$hg['id'].'/parent',
    ['parentId'=>(int)$hx['id']],422,static fn(array $v):bool=>($v['error']??null)==='parent_not_group');
$t->check('http hierarchy: group with a child cannot be deleted',$a,'DELETE',$base.'/accounts/'.(int)$hg['id'],null,409,
    static fn(array $v):bool=>($v['error']??null)==='account_in_use');
$t->check('http hierarchy: viewer cannot move',$b,'PUT',$base.'/accounts/'.(int)$hl['id'].'/parent',
    ['parentId'=>null],403);
$t->check('http template: catalog readable',$a,'GET',$base.'/account-templates',null,200,
    static fn(array $v):bool=>in_array('starter-business',array_column($v['templates'],'id'),true));
$hp=$t->check('http template: preview is read-only and needs confirmation',$a,'POST',
    $base.'/account-templates/starter-business/preview',null,200,
    static fn(array $v):bool=>$v['requires_confirmation']===true && preg_match('/^[0-9a-f]{64}$/',$v['digest'])===1);
$t->check('http template: apply without confirmation is rejected',$a,'POST',
    $base.'/account-templates/starter-business/apply',['previewHash'=>$hp['digest'],'confirmed'=>false],422,
    static fn(array $v):bool=>($v['error']??null)==='confirmation_required');
$t->check('http template: viewer cannot apply',$b,'POST',$base.'/account-templates/starter-business/apply',
    ['previewHash'=>$hp['digest'],'confirmed'=>true],403);
$t->check('http template: nothing was created',$a,'GET',$base.'/accounts',null,200,
    static fn(array $v):bool=>count(array_filter($v['accounts'],static fn(array $x):bool=>str_starts_with($x['code'],'TPL-')))===0);
if (!class_exists('OC')) {
    // Standalone HTTP client outside an installed Nextcloud tree: the service-level and
    // migration checks below are executed by the bootstrapped basic suite instead.
    fwrite(STDERR, "account-deletion: direct service and migration checks not run (no server bootstrap)\n");
    $t->check('revoke viewer',$a,'DELETE',$base.'/members/'.$b,null,200);
    return;
}
// Service-level hierarchy assertions (no HTTP endpoint exists for this stage).
\OC_App::loadApp('librefinance');
$users=\OC::$server->get(\OCP\IUserManager::class);
$session=\OC::$server->get(\OCP\IUserSession::class);
$ledger=\OC::$server->get(\OCA\LibreFinance\Service\LedgerService::class);
$sid=(int)$space['id'];
$denied=static function(callable $fn):string{
    try { $fn(); return 'no_exception'; } catch (\DomainException $e) { return $e->getMessage(); }
};
$find=static function(array $accounts,int $id):?array{
    foreach($accounts as $x){ if((int)$x['id']===$id){ return $x; } }
    return null;
};
$session->setUser($users->get($a));
$before=$ledger->accounts($sid);
$legacy=$find($before,(int)$byCode['5000']);
$t->record('hierarchy: existing flat account is a parentless leaf',
    $legacy!==null && $legacy['kind']==='leaf' && $legacy['parent_id']===null,
    json_encode([$legacy['kind']??null,$legacy['parent_id']??null]));
$balHist=$find($before,$hid)['balance_minor'];
$bal5000=$find($before,(int)$byCode['5000'])['balance_minor'];

$g1=$ledger->createAccount($sid,'G1_'.$tag,'Group one','expense',false,true,[],'group');
$g2=$ledger->createAccount($sid,'G2_'.$tag,'Group two','expense',false,true,[],'group',(int)$g1['id']);
$leaf=$ledger->createAccount($sid,'L1_'.$tag,'Leaf one','expense',false,true,[],'leaf',(int)$g2['id']);
$t->record('hierarchy: group and nested leaf created',
    $g1['kind']==='group' && $g2['parent_id']===(int)$g1['id'] && $leaf['parent_id']===(int)$g2['id'],'created');
$t->check('hierarchy: category cannot link to a group',$a,'POST',$base.'/categories',
    ['code'=>'GRPCAT_'.$tag,'name'=>'Group category','kind'=>'expense','accountId'=>(int)$g1['id']],422,
    static fn(array $v):bool=>($v['error']??null)==='category_account_incompatible');
$t->check('hierarchy: category can link to an active expense leaf',$a,'POST',$base.'/categories',
    ['code'=>'LEAFCAT_'.$tag,'name'=>'Leaf category','kind'=>'expense','accountId'=>(int)$leaf['id']],201,
    static fn(array $v):bool=>($v['account_id']??null)===(int)$leaf['id']);
$t->record('hierarchy: group cannot be a bank account',
    $denied(fn()=>$ledger->createAccount($sid,'GB_'.$tag,'Bad group','asset',true,true,[],'group'))==='invalid_group_account','denied');
$t->record('hierarchy: leaf is not a valid parent',
    $denied(fn()=>$ledger->createAccount($sid,'LP_'.$tag,'Under leaf','expense',false,true,[],'leaf',(int)$leaf['id']))==='parent_not_group','denied');
$t->record('hierarchy: parent class mismatch is rejected',
    $denied(fn()=>$ledger->createAccount($sid,'CM_'.$tag,'Wrong class','asset',false,true,[],'leaf',(int)$g1['id']))==='parent_class_mismatch','denied');
$t->record('hierarchy: group denies posting',
    $denied(fn()=>$ledger->createJournal($sid,(int)$g1['id'],(int)$byCode['5000'],100,'2026-11-22','Group posting','grp:'.$tag.':A'))==='account_not_postable','denied');
$t->record('hierarchy: leaf under group still posts',
    isset($ledger->createJournal($sid,(int)$leaf['id'],$hid,100,'2026-11-22','Leaf posting','grp:'.$tag.':B')['id']),'posted');

$foreignSpace=$t->check('hierarchy: create foreign workspace',$a,'POST','/spaces',
    ['name'=>'Foreign hierarchy '.$tag,'kind'=>'organization','currency'=>'BRL'],201);
$fid=(int)$foreignSpace['id'];
$foreignGroup=$ledger->createAccount($fid,'FG_'.$tag,'Foreign group','expense',false,true,[],'group');
$t->record('hierarchy: foreign-workspace parent is rejected',
    $denied(fn()=>$ledger->createAccount($sid,'FP_'.$tag,'Foreign child','expense',false,true,[],'leaf',(int)$foreignGroup['id']))==='invalid_parent','denied');
$t->record('hierarchy: foreign-workspace move is rejected',
    $denied(fn()=>$ledger->moveAccount($sid,(int)$leaf['id'],(int)$foreignGroup['id']))==='invalid_parent','denied');

$t->record('hierarchy: self parent is rejected',
    $denied(fn()=>$ledger->moveAccount($sid,(int)$g1['id'],(int)$g1['id']))==='hierarchy_cycle','denied');
$t->record('hierarchy: descendant parent cycle is rejected',
    $denied(fn()=>$ledger->moveAccount($sid,(int)$g1['id'],(int)$g2['id']))==='hierarchy_cycle','denied');
$t->record('hierarchy: valid move to root and back',
    $ledger->moveAccount($sid,(int)$leaf['id'],null)['parent_id']===null
    && $ledger->moveAccount($sid,(int)$leaf['id'],(int)$g2['id'])['parent_id']===(int)$g2['id'],'moved');

$inactiveGroup=$ledger->createAccount($sid,'IG_'.$tag,'Inactive group','expense',false,true,[],'group');
$moveLeaf=$ledger->createAccount($sid,'IL_'.$tag,'Move leaf','expense',false,true,[],'leaf');
$ledger->updateAccount($sid,(int)$inactiveGroup['id'],'Inactive group',false);
$t->record('hierarchy: move under inactive group is invalid_parent',
    $denied(fn()=>$ledger->moveAccount($sid,(int)$moveLeaf['id'],(int)$inactiveGroup['id']))==='invalid_parent','denied');
$t->check('hierarchy: inactive-parent move over HTTP returns 422',$a,'PUT',$base.'/accounts/'.(int)$moveLeaf['id'].'/parent',
    ['parentId'=>(int)$inactiveGroup['id']],422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_parent');
$t->record('hierarchy: move to active same-class group still succeeds',
    $ledger->moveAccount($sid,(int)$moveLeaf['id'],(int)$g2['id'])['parent_id']===(int)$g2['id'],'moved');

$t->record('hierarchy: group with active child cannot be inactivated',
    $denied(fn()=>$ledger->updateAccount($sid,(int)$g2['id'],'Group two',false))==='account_has_children','denied');
$t->check('hierarchy: group with child reports child_accounts',$a,'GET',$base.'/accounts/'.(int)$g2['id'].'/deletion',null,200,
    static fn(array $v):bool=>in_array('child_accounts',$v['reasons'],true));
$t->check('hierarchy: group with child cannot be deleted',$a,'DELETE',$base.'/accounts/'.(int)$g2['id'],null,409,
    static fn(array $v):bool=>($v['error']??null)==='account_in_use');
$t->record('hierarchy: group with child cannot become leaf',
    $denied(fn()=>$ledger->setAccountKind($sid,(int)$g2['id'],'leaf'))==='account_has_children','denied');
$t->record('hierarchy: referenced legacy account cannot become group',
    $denied(fn()=>$ledger->setAccountKind($sid,(int)$byCode['5000'],'group'))==='account_in_use','denied');
$nbAcct=$ledger->createAccount($sid,'NB_'.$tag,'Non-bank history','asset',false);
$nbId=(int)$nbAcct['id'];
$ledger->createJournal($sid,(int)$byCode['5000'],$nbId,50,'2026-11-22','Non-bank history','nbh:'.$tag.':A');
$t->record('hierarchy: historical non-bank account cannot become group',
    $denied(fn()=>$ledger->setAccountKind($sid,$nbId,'group'))==='account_in_use','denied');
$t->record('hierarchy: bank account cannot become group',
    $denied(fn()=>$ledger->setAccountKind($sid,$hid,'group'))==='invalid_group_account','denied');
$t->record('hierarchy: unused leaf converts to group and back',
    $ledger->setAccountKind($sid,$unusedLeafId=(int)$ledger->createAccount($sid,'CV_'.$tag,'Convertible','expense',false)['id'],'group')['kind']==='group'
    && $ledger->setAccountKind($sid,$unusedLeafId,'leaf')['kind']==='leaf','converted');

// Reactivation takes the workspace hierarchy lock before the row lock and must
// never leave an active child under an inactive group.
$rgGroup=$ledger->createAccount($sid,'RG_'.$tag,'React group','expense',false,true,[],'group');
$rgChild=$ledger->createAccount($sid,'RC_'.$tag,'React child','expense',false,true,[],'leaf',(int)$rgGroup['id']);
$ledger->updateAccount($sid,(int)$rgChild['id'],'React child',false);
$ledger->updateAccount($sid,(int)$rgGroup['id'],'React group',false);
$t->record('hierarchy: child cannot be reactivated under an inactive group',
    $denied(fn()=>$ledger->updateAccount($sid,(int)$rgChild['id'],'React child',true))==='invalid_parent','denied');
// A standalone move still fails; combined reactivation and root move
// validates the final tree in the same transaction.
$t->check('atomic: inactive child cannot move alone',$a,'PUT',$base.'/accounts/'.(int)$rgChild['id'].'/parent',
    ['parentId'=>null],404,static fn(array $v):bool=>($v['error']??null)==='account_not_found');
$t->check('atomic: inactive child cannot reactivate under inactive destination',$a,'PUT',$base.'/accounts/'.(int)$rgChild['id'],
    ['active'=>true,'parentId'=>(int)$rgGroup['id']],422,static fn(array $v):bool=>($v['error']??null)==='invalid_parent');
$t->check('atomic: reactivate inactive child at root',$a,'PUT',$base.'/accounts/'.(int)$rgChild['id'],
    ['active'=>true,'parentId'=>null],200,static fn(array $v):bool=>$v['active']===true && array_key_exists('parent_id',$v) && $v['parent_id']===null);
$ledger->updateAccount($sid,(int)$rgGroup['id'],'React group',true);
$ledger->moveAccount($sid,(int)$rgChild['id'],(int)$rgGroup['id']);
$ledger->updateAccount($sid,(int)$rgChild['id'],'React child',false);
$ledger->updateAccount($sid,(int)$rgGroup['id'],'React group',false);
$t->record('hierarchy: reactivation succeeds in parent-first order and active updates keep lock order',
    $ledger->updateAccount($sid,(int)$rgGroup['id'],'React group',true)['active']===true
    && $ledger->updateAccount($sid,(int)$rgChild['id'],'React child',true)['active']===true
    && $ledger->updateAccount($sid,(int)$rgChild['id'],'React child renamed',true)['name']==='React child renamed','reactivated');

// Rollups count each posting once per ancestor, never parent plus children.
$rolled=$ledger->accounts($sid);
$rg1=$find($rolled,(int)$g1['id']); $rg2=$find($rolled,(int)$g2['id']); $rleaf=$find($rolled,(int)$leaf['id']);
$t->record('hierarchy: group rollup equals leaf once and groups carry no own balance',
    $rleaf['balance_minor']===100 && $rleaf['rollup_minor']===100
    && $rg2['balance_minor']===0 && $rg2['rollup_minor']===100
    && $rg1['balance_minor']===0 && $rg1['rollup_minor']===100,
    json_encode([$rleaf['rollup_minor'],$rg2['rollup_minor'],$rg1['rollup_minor']]));
$t->record('hierarchy: flat legacy account rollup equals its own balance',
    $find($rolled,(int)$byCode['5000'])['rollup_minor']===$find($rolled,(int)$byCode['5000'])['balance_minor'],'legacy');

// Template preview, explicit confirmation, replay and unchanged history.
$balancesBefore=array_column($rolled,'balance_minor','id');
$t->check('template: catalog readable',$a,'GET',$base.'/account-templates',null,200,
    static fn(array $v):bool=>in_array('starter-business',array_column($v['templates'],'id'),true));
$t->check('template: unknown id is rejected',$a,'POST',$base.'/account-templates/nope/preview',null,422,
    static fn(array $v):bool=>($v['error']??null)==='template_not_found');
$prev=$t->check('template: preview writes nothing',$a,'POST',$base.'/account-templates/starter-business/preview',null,200,
    static fn(array $v):bool=>count($v['create'])===14 && $v['unchanged']===[] && $v['requires_confirmation']===true
        && preg_match('/^[0-9a-f]{64}$/',$v['digest'])===1);
$t->check('template: preview did not create accounts',$a,'GET',$base.'/accounts',null,200,
    static fn(array $v):bool=>count(array_filter($v['accounts'],static fn(array $x):bool=>str_starts_with($x['code'],'TPL-')))===0);
$t->check('template: apply without confirmation is rejected',$a,'POST',$base.'/account-templates/starter-business/apply',
    ['previewHash'=>$prev['digest'],'confirmed'=>false],422,static fn(array $v):bool=>($v['error']??null)==='confirmation_required');
$t->check('template: wrong digest is rejected',$a,'POST',$base.'/account-templates/starter-business/apply',
    ['previewHash'=>str_repeat('0',64),'confirmed'=>true],422,static fn(array $v):bool=>($v['error']??null)==='preview_stale');
$t->check('template: viewer cannot preview',$b,'POST',$base.'/account-templates/starter-business/preview',null,403);
$t->check('template: viewer cannot apply',$b,'POST',$base.'/account-templates/starter-business/apply',
    ['previewHash'=>$prev['digest'],'confirmed'=>true],403);
$t->check('template: stranger sees no workspace',$b,'GET','/spaces/'.$fid.'/account-templates',null,404);
$applied=$t->check('template: confirmed apply creates accounts',$a,'POST',$base.'/account-templates/starter-business/apply',
    ['previewHash'=>$prev['digest'],'confirmed'=>true],201,static fn(array $v):bool=>count($v['created'])===14);
$t->check('template: replay with stale digest creates nothing',$a,'POST',$base.'/account-templates/starter-business/apply',
    ['previewHash'=>$prev['digest'],'confirmed'=>true],422,static fn(array $v):bool=>($v['error']??null)==='preview_stale');
$prev2=$t->check('template: replay preview is empty',$a,'POST',$base.'/account-templates/starter-business/preview',null,200,
    static fn(array $v):bool=>$v['create']===[] && count($v['unchanged'])===14);
$t->check('template: replay apply is a no-op',$a,'POST',$base.'/account-templates/starter-business/apply',
    ['previewHash'=>$prev2['digest'],'confirmed'=>true],200,static fn(array $v):bool=>$v['created']===[]);
$tplAccounts=array_values(array_filter($ledger->accounts($sid),static fn(array $x):bool=>str_starts_with($x['code'],'TPL-')));
$tplCodes=array_column($tplAccounts,'code');
$tplById=array_column($tplAccounts,null,'code');
$t->record('template: replay left unique codes and hierarchy',
    count($tplCodes)===14 && count(array_unique($tplCodes))===14
    && $tplById['TPL-ASSETS']['kind']==='group' && $tplById['TPL-CASH']['kind']==='leaf'
    && $tplById['TPL-CASH']['parent_id']===(int)$tplById['TPL-ASSETS']['id'],'unique');
$balancesAfter=array_column(array_filter($ledger->accounts($sid),
    static fn(array $x):bool=>isset($balancesBefore[$x['id']])),'balance_minor','id');
ksort($balancesAfter); $sortedBefore=$balancesBefore; ksort($sortedBefore);
$t->record('template: pre-existing balances unchanged by apply and replay',$balancesAfter===$sortedBefore,'balances');
$offset=$ledger->createAccount($sid,'TO_'.$tag,'Template offset','asset',false);
$t->record('template: group from template denies posting',
    $denied(fn()=>$ledger->createJournal($sid,(int)$tplById['TPL-EXPENSES']['id'],(int)$offset['id'],100,'2026-11-23','Template group','tpl:'.$tag.':A'))==='account_not_postable','denied');
$t->record('template: template leaf posts and rolls up once',
    isset($ledger->createJournal($sid,(int)$tplById['TPL-RENT']['id'],(int)$offset['id'],250,'2026-11-23','Template leaf','tpl:'.$tag.':B')['id'])
    && $find($ledger->accounts($sid),(int)$tplById['TPL-EXPENSES']['id'])['rollup_minor']===250,'rollup');
// Typed multi-leg postings: every leg account is checked, a group in any position is rejected,
// and a mixed own-unit/functional state never leaks into group rollups.
$typedBefore=$ledger->accounts($sid);
// A rejected typed request must not leave a journal header that occupies its idempotency key.
$typedKeyCount=static function(array $keys) use ($sid):int{
    $q=\OC::$server->get(\OCP\IDBConnection::class)->getQueryBuilder();
    $q->selectAlias($q->createFunction('COUNT(*)'),'total')->from('lf_journals')
        ->where($q->expr()->eq('space_id',$q->createNamedParameter($sid,\OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->in('external_key',$q->createNamedParameter($keys,\OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)));
    return (int)$q->executeQuery()->fetchOne();
};
$typedKeys=['typ:'.$tag.':A','typ:'.$tag.':B'];
// Exact rollups keyed by account id; null when any account lacks a string exact rollup, so a
// dropped field can never make two reads compare equal.
$typedExactRollups=static function(array $accounts) use ($typedBefore):?array{
    $byId=[];
    foreach($accounts as $row){ $byId[(int)$row['id']]=$row; }
    $out=[];
    foreach($typedBefore as $expected){
        $id=(int)$expected['id'];
        if(!isset($byId[$id]) || !array_key_exists('rollup_minor_exact',$byId[$id]) || !is_string($byId[$id]['rollup_minor_exact'])){
            return null;
        }
        $out[$id]=$byId[$id]['rollup_minor_exact'];
    }
    return $out;
};
$t->record('typed posting: a group leg in any position is rejected without writes',
    $denied(fn()=>$ledger->postJournal($sid,'2026-11-24','Typed group first','typ:'.$tag.':A',[
        ['accountId'=>(int)$tplById['TPL-EXPENSES']['id'],'functionalMinor'=>100,'kind'=>'conversion'],
        ['accountId'=>(int)$offset['id'],'functionalMinor'=>-100,'kind'=>'conversion']]))==='account_not_postable'
    && $denied(fn()=>$ledger->postJournal($sid,'2026-11-24','Typed group last','typ:'.$tag.':B',[
        // $leaf and $hid predate TPL-EXPENSES, so with ascending-id checks the group is the third one verified.
        ['accountId'=>(int)$leaf['id'],'functionalMinor'=>40,'kind'=>'conversion'],
        ['accountId'=>$hid,'functionalMinor'=>-100,'kind'=>'conversion'],
        ['accountId'=>(int)$tplById['TPL-EXPENSES']['id'],'functionalMinor'=>60,'kind'=>'conversion']]))==='account_not_postable'
    && $typedExactRollups($typedBefore)!==null
    && $typedExactRollups($ledger->accounts($sid))!==null
    && $typedExactRollups($ledger->accounts($sid))===$typedExactRollups($typedBefore)
    && $typedKeyCount($typedKeys)===0,'typed');
$typedRent=$find($ledger->accounts($sid),(int)$tplById['TPL-RENT']['id']);
$t->record('typed posting: functional balance is exposed next to the own-unit balance',
    array_key_exists('functional_balance_minor',$typedRent) && $typedRent['functional_balance_minor']===$typedRent['balance_minor'],'functional');
$hhPrev=$t->check('template: household preview before the conflict is valid',$a,'POST',$base.'/account-templates/starter-household/preview',null,200,
    static fn(array $v):bool=>preg_match('/^[0-9a-f]{64}$/',$v['digest'])===1 && count($v['create'])===7);
$t->check('template: conflicting existing code rejects the template',$a,'POST',$base.'/accounts',
    ['code'=>'HH-ASSETS','name'=>'Flat account','class'=>'asset','isBank'=>false],201);
$t->check('template: conflicting preview is rejected without partial data',$a,'POST',$base.'/account-templates/starter-household/preview',null,422,
    static fn(array $v):bool=>($v['error']??null)==='template_code_conflict');
$t->check('template: conflicting apply creates nothing',$a,'POST',$base.'/account-templates/starter-household/apply',
    ['previewHash'=>$hhPrev['digest'],'confirmed'=>true],422,
    static fn(array $v):bool=>($v['error']??null)==='template_code_conflict');
$t->check('template: no household account leaked from rejected template',$a,'GET',$base.'/accounts',null,200,
    static fn(array $v):bool=>count(array_filter($v['accounts'],static fn(array $x):bool=>str_starts_with($x['code'],'HH-')))===1);

// HTTP hierarchy routes use the same server-side rules.
$hg=$t->check('hierarchy http: create group with kind',$a,'POST',$base.'/accounts',
    ['code'=>'HR_'.$tag,'name'=>'HTTP revenue group','class'=>'revenue','kind'=>'group'],201,static fn(array $v):bool=>$v['kind']==='group');
$hcAccount=$t->check('hierarchy http: child under group',$a,'POST',$base.'/accounts',
    ['code'=>'HC_'.$tag,'name'=>'HTTP child','class'=>'revenue','parentId'=>(int)$hg['id']],201,
    static fn(array $v):bool=>$v['parent_id']===(int)$hg['id']);
$hcId=(int)$hcAccount['id'];
$t->check('hierarchy http: move without parentId is rejected',$a,'PUT',$base.'/accounts/'.$hcId.'/parent',[],422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_parent');
$t->record('hierarchy http: rejected move kept the parent',
    array_values(array_filter($ledger->accounts($sid),static fn(array $x):bool=>$x['id']===$hcId))[0]['parent_id']===(int)$hg['id'],'parent');
$eg=$t->check('hierarchy http: empty group for inactive conversion',$a,'POST',$base.'/accounts',
    ['code'=>'EG_'.$tag,'name'=>'Empty group','class'=>'revenue','kind'=>'group'],201);
$t->check('hierarchy http: deactivate empty group',$a,'PUT',$base.'/accounts/'.(int)$eg['id'],['name'=>'Empty group','active'=>false],200);
$t->check('hierarchy http: inactive empty group converts to leaf',$a,'PUT',$base.'/accounts/'.(int)$eg['id'].'/kind',['kind'=>'leaf'],200,
    static fn(array $v):bool=>$v['kind']==='leaf');
$t->check('hierarchy http: omitted active keeps an inactive account inactive',$a,'PUT',$base.'/accounts/'.(int)$eg['id'],['name'=>'Empty group renamed'],200,
    static fn(array $v):bool=>$v['active']===false && $v['name']==='Empty group renamed');
// An inactive group may restate its current kind in an atomic edit; converting an inactive leaf to a group stays denied.
$eg2=$t->check('hierarchy http: second empty group',$a,'POST',$base.'/accounts',
    ['code'=>'EH_'.$tag,'name'=>'Empty group two','class'=>'revenue','kind'=>'group'],201);
$t->check('hierarchy http: deactivate second group',$a,'PUT',$base.'/accounts/'.(int)$eg2['id'],['name'=>'Empty group two','active'=>false],200);
$t->check('hierarchy http: inactive group keeps kind=group in an atomic rename',$a,'PUT',$base.'/accounts/'.(int)$eg2['id'],
    ['name'=>'Empty group two renamed','kind'=>'group'],200,
    static fn(array $v):bool=>$v['kind']==='group' && $v['active']===false && $v['name']==='Empty group two renamed');
$el=$t->check('hierarchy http: empty leaf for inactive conversion control',$a,'POST',$base.'/accounts',
    ['code'=>'EL_'.$tag,'name'=>'Empty leaf','class'=>'revenue','isBank'=>false],201);
$t->check('hierarchy http: deactivate the control leaf',$a,'PUT',$base.'/accounts/'.(int)$el['id'],['name'=>'Empty leaf','active'=>false],200);
$t->check('hierarchy http: inactive leaf cannot become a group',$a,'PUT',$base.'/accounts/'.(int)$el['id'].'/kind',['kind'=>'group'],404,
    static fn(array $v):bool=>($v['error']??null)==='account_not_found');
$t->check('hierarchy http: cycle rejected',$a,'PUT',$base.'/accounts/'.(int)$g1['id'].'/parent',['parentId'=>(int)$g2['id']],422,
    static fn(array $v):bool=>($v['error']??null)==='hierarchy_cycle');
$t->check('hierarchy http: cross-class parent rejected',$a,'PUT',$base.'/accounts/'.(int)$leaf['id'].'/parent',['parentId'=>(int)$hg['id']],422,
    static fn(array $v):bool=>($v['error']??null)==='parent_class_mismatch');
$t->check('hierarchy http: viewer cannot change kind',$b,'PUT',$base.'/accounts/'.(int)$hg['id'].'/kind',['kind'=>'leaf'],403);
$t->check('hierarchy http: viewer cannot move',$b,'PUT',$base.'/accounts/'.(int)$leaf['id'].'/parent',['parentId'=>null],403);
$t->check('hierarchy http: referenced account cannot become group',$a,'PUT',$base.'/accounts/'.$nbId.'/kind',['kind'=>'group'],409,
    static fn(array $v):bool=>($v['error']??null)==='account_in_use');
$t->check('hierarchy http: bank account cannot become group',$a,'PUT',$base.'/accounts/'.$hid.'/kind',['kind'=>'group'],422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_group_account');

// Atomic account edit: name/status/kind/parent travel through ONE update and commit or
// roll back together; a failure leaves the original values and writes no audit rows.
$atomicCount=static function() use ($sid):int{
    $q=\OC::$server->get(\OCP\IDBConnection::class)->getQueryBuilder();
    $q->selectAlias($q->createFunction('COUNT(*)'),'total')->from('lf_audit')
        ->where($q->expr()->eq('space_id',$q->createNamedParameter($sid,\OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
    return (int)$q->executeQuery()->fetchOne();
};
$atomicState=static function(int $id) use ($ledger,$sid):array{
    return array_values(array_filter($ledger->accounts($sid),static fn(array $x):bool=>(int)$x['id']===$id))[0];
};
$agA=$t->check('atomic: create group A',$a,'POST',$base.'/accounts',
    ['code'=>'AGA_'.$tag,'name'=>'Atomic group A','class'=>'revenue','kind'=>'group'],201);
$agB=$t->check('atomic: create group B',$a,'POST',$base.'/accounts',
    ['code'=>'AGB_'.$tag,'name'=>'Atomic group B','class'=>'revenue','kind'=>'group'],201);
$alf=$t->check('atomic: create leaf under A',$a,'POST',$base.'/accounts',
    ['code'=>'ALF_'.$tag,'name'=>'Atomic leaf','class'=>'revenue','parentId'=>(int)$agA['id']],201);
$alfId=(int)$alf['id'];
$t->check('atomic: combined rename and move succeeds in one request',$a,'PUT',$base.'/accounts/'.$alfId,
    ['name'=>'Atomic leaf renamed','parentId'=>(int)$agB['id']],200,
    static fn(array $v):bool=>$v['name']==='Atomic leaf renamed' && $v['parent_id']===(int)$agB['id'] && $v['kind']==='leaf');
$auditBefore=$atomicCount();
$t->check('atomic: invalid parent after a valid rename is rejected',$a,'PUT',$base.'/accounts/'.$alfId,
    ['name'=>'Must not persist','parentId'=>999999999],422,static fn(array $v):bool=>($v['error']??null)==='invalid_parent');
$state=$atomicState($alfId);
$t->record('atomic: rejected move leaves name, parent and audit unchanged',
    $state['name']==='Atomic leaf renamed' && $state['parent_id']===(int)$agB['id'] && $atomicCount()===$auditBefore,'rollback');
// Force a mutation BEFORE the invalid move: the kind conversion and its audit
// must also roll back, not merely the later rename.
$t->check('atomic: invalid move rolls back an earlier kind conversion',$a,'PUT',$base.'/accounts/'.$alfId,
    ['name'=>'Must not persist','kind'=>'group','parentId'=>999999999],422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_parent');
$state=$atomicState($alfId);
$t->record('atomic: earlier kind conversion and audit rolled back',
    $state['kind']==='leaf' && $state['parent_id']===(int)$agB['id'] && $state['name']==='Atomic leaf renamed' && $atomicCount()===$auditBefore,'rollback');
$t->check('atomic: deactivation blocked by an active child rolls back the rename',$a,'PUT',$base.'/accounts/'.(int)$agB['id'],
    ['name'=>'Must not persist','active'=>false],409,static fn(array $v):bool=>($v['error']??null)==='account_has_children');
$state=$atomicState((int)$agB['id']);
$t->record('atomic: failed deactivation leaves name, status, kind and audit unchanged',
    $state['name']==='Atomic group B' && $state['active']===true && $state['kind']==='group' && $atomicCount()===$auditBefore,'rollback');
$t->check('atomic: kind change that is blocked rolls back the rename and move',$a,'PUT',$base.'/accounts/'.(int)$agB['id'],
    ['name'=>'Must not persist','kind'=>'leaf','parentId'=>(int)$agA['id']],409,static fn(array $v):bool=>($v['error']??null)==='account_has_children');
$t->record('atomic: blocked kind change left the group untouched',
    $atomicState((int)$agB['id'])['name']==='Atomic group B' && $atomicState((int)$agB['id'])['kind']==='group'
    && $atomicState((int)$agB['id'])['parent_id']===null
    && $atomicCount()===$auditBefore,'rollback');
$t->check('atomic: omitted parentId keeps the parent',$a,'PUT',$base.'/accounts/'.$alfId,['name'=>'Atomic keep'],200,
    static fn(array $v):bool=>$v['parent_id']===(int)$agB['id']);
$t->check('atomic: explicit null parentId moves to the root',$a,'PUT',$base.'/accounts/'.$alfId,
    ['name'=>'Atomic root','parentId'=>null],200,static fn(array $v):bool=>array_key_exists('parent_id',$v) && $v['parent_id']===null && $v['name']==='Atomic root');
// Every rejected token is checked on its own against the state captured before it (all stored
// fields and the audit count), so a later request cannot hide a write made by an earlier one.
$tokenBefore=$atomicState($alfId);
$tokenAuditBefore=$atomicCount();
$tokenUnchanged=static fn():bool=>$atomicState($alfId)===$tokenBefore && $atomicCount()===$tokenAuditBefore;
$t->check('atomic: fractional parentId token is rejected before any write',$a,'PUT',$base.'/accounts/'.$alfId,
    ['name'=>'Must not persist','parentId'=>(int)$agA['id']+0.5],422,static fn(array $v):bool=>($v['error']??null)==='invalid_parent');
$t->record('atomic: fractional token left every field and the audit count unchanged',$tokenUnchanged(),'rollback');
// Integer control: a bare integer token above the shared safe-integer range hits the integer guard.
// The harness encodes without JSON_PRESERVE_ZERO_FRACTION, so a float with a whole value near
// 2^53 could serialize as a bare integer. 1.0E+25 always serializes as the decimal exponent token
// 1.0e+25, which the endpoint decodes as a float: it exercises the separate float guard.
$t->check('atomic: oversized integer parentId is invalid_parent',$a,'PUT',$base.'/accounts/'.$alfId,
    ['name'=>'Must not persist','parentId'=>9007199254740992],422,static fn(array $v):bool=>($v['error']??null)==='invalid_parent');
$t->record('atomic: oversized integer token left every field and the audit count unchanged',$tokenUnchanged(),'rollback');
$t->check('atomic: oversized decimal-token parentId is invalid_parent',$a,'PUT',$base.'/accounts/'.$alfId,
    ['name'=>'Must not persist','parentId'=>1.0E+25],422,static fn(array $v):bool=>($v['error']??null)==='invalid_parent');
$t->record('atomic: oversized decimal token left every field and the audit count unchanged',$tokenUnchanged(),'rollback');
$t->record('atomic: rejected token kept the name',$atomicState($alfId)['name']==='Atomic root','rollback');
// Create idempotency: a retry after a lost response returns the stored account and writes nothing.
$reqToken='req-'.$tag;
$reqBody=['code'=>'IDEM_'.$tag,'name'=>'Idempotent group','class'=>'expense','kind'=>'group','clientRequestId'=>$reqToken];
$idemFirst=$t->check('create token: first create succeeds',$a,'POST',$base.'/accounts',$reqBody,201);
$t->check('create token: replay returns the same account and no new row',$a,'POST',$base.'/accounts',$reqBody,201,
    static fn(array $v):bool=>$v['id']===$idemFirst['id'] && $v['code']===$idemFirst['code']);
$t->check('create token: replay created exactly one row',$a,'GET',$base.'/accounts',null,200,
    static fn(array $v):bool=>count(array_filter($v['accounts'],static fn(array $x):bool=>$x['code']==='IDEM_'.strtoupper($tag)))===1);
$t->check('create token: same token with different fields conflicts',$a,'POST',$base.'/accounts',
    ['code'=>'IDEM2_'.$tag]+$reqBody,409,static fn(array $v):bool=>($v['error']??null)==='idempotency_conflict');
// A different token with the same code is a normal duplicate-code failure: nothing is adopted.
$dup=$t->check('create token: a different token gets the duplicate-code conflict and adopts nothing',$a,'POST',
    $base.'/accounts',['clientRequestId'=>'other-'.$tag]+$reqBody,409,
    static fn(array $v):bool=>($v['error']??null)==='account_code_conflict' && !array_key_exists('id',$v));
$t->check('create token: still exactly one row after the foreign token attempt',$a,'GET',$base.'/accounts',null,200,
    static fn(array $v):bool=>count(array_filter($v['accounts'],static fn(array $x):bool=>$x['code']==='IDEM_'.strtoupper($tag)))===1);
// The fingerprint is immutable: a later rename must not turn an exact retry into a conflict,
// and the retry must not revert the rename.
$t->check('create token: rename the created group',$a,'PUT',$base.'/accounts/'.(int)$idemFirst['id'],
    ['name'=>'Idempotent group renamed'],200);
$t->check('create token: exact retry after a rename returns the stored account unchanged',$a,'POST',$base.'/accounts',$reqBody,201,
    static fn(array $v):bool=>$v['id']===$idemFirst['id'] && $v['name']==='Idempotent group renamed');
$t->check('create token: the rename was not reverted by the retry',$a,'GET',$base.'/accounts',null,200,
    static fn(array $v):bool=>count(array_filter($v['accounts'],static fn(array $x):bool=>$x['id']===$idemFirst['id']
        && $x['name']==='Idempotent group renamed'))===1);
// The replay is one consistent current representation: an account that received a posting
// after creation reports its current balance, not the creation-time zero.
$balBody=['code'=>'IDEMB_'.$tag,'name'=>'Idempotent balance','class'=>'expense','clientRequestId'=>'balance-'.$tag];
$balFirst=$t->check('create token: leaf with a token is created',$a,'POST',$base.'/accounts',$balBody,201);
// A dedicated counter account keeps the balances asserted later in this file untouched.
$balCounter=$t->check('create token: counter account for the posting',$a,'POST',$base.'/accounts',
    ['code'=>'IDEMC_'.$tag,'name'=>'Idempotent counter','class'=>'asset'],201);
$t->check('create token: post to the created leaf',$a,'POST',$base.'/journals',
    ['debitId'=>(int)$balFirst['id'],'creditId'=>(int)$balCounter['id'],'amountMinor'=>100,'date'=>'2026-11-22',
        'memo'=>'Token balance','externalKey'=>'tokbal:'.$tag],201);
$t->check('create token: exact retry reports the current balance',$a,'POST',$base.'/accounts',$balBody,201,
    static fn(array $v):bool=>$v['id']===$balFirst['id'] && $v['balance_minor']===100);
// The replay shares the account list's query and normalization: every field it reports,
// including the own-unit balance, equals the corresponding list row.
$balReplay=$t->check('create token: replay for the list comparison',$a,'POST',$base.'/accounts',$balBody,201);
$t->check('create token: replay equals the account list row',$a,'GET',$base.'/accounts',null,200,
    static function(array $v) use ($balReplay):bool{
        foreach($v['accounts'] as $x){
            if($x['id']!==$balReplay['id']) continue;
            // Every field the create/replay contract promises (rollup_minor_exact belongs to the
            // list contract only): the key must exist on both sides, so a null fallback cannot hide a gap.
            foreach(['id','code','name','class','currency','is_bank','active','kind','parent_id','balance_minor'] as $k){
                if(!array_key_exists($k,$x)||!array_key_exists($k,$balReplay)) return false;
                if($x[$k]!==$balReplay[$k]) return false;
            }
            return true;
        }
        return false;
    });
// An explicitly cleared bank field keeps its key (null) on an exact retry, exactly as in the first
// response; a field the caller never supplied stays omitted.
$bankBody=['code'=>'IDEMK_'.$tag,'name'=>'Idempotent bank','class'=>'asset','isBank'=>true,
    'bankDetails'=>['iban'=>'','institutionName'=>'Synthetic Bank'],'clientRequestId'=>'bank-'.$tag];
$bankFirst=$t->check('create token: bank account with a cleared field is created',$a,'POST',$base.'/accounts',$bankBody,201,
    static fn(array $v):bool=>array_key_exists('iban',$v) && $v['iban']===null && $v['institution_name']==='Synthetic Bank');
$t->check('create token: exact retry keeps the cleared field key and omits unsupplied ones',$a,'POST',$base.'/accounts',$bankBody,201,
    static fn(array $v):bool=>$v['id']===$bankFirst['id'] && array_key_exists('iban',$v) && $v['iban']===null
        && $v['institution_name']==='Synthetic Bank' && !array_key_exists('swift_bic',$v) && !array_key_exists('branch_number',$v));
// The request record outlives the account: after the unused account is deleted, a late retry is
// terminal and never creates a second account.
$t->check('create token: delete the unused created group',$a,'DELETE',$base.'/accounts/'.(int)$idemFirst['id'],null,200);
$t->check('create token: a late retry after deletion creates nothing',$a,'POST',$base.'/accounts',$reqBody,409,
    static fn(array $v):bool=>($v['error']??null)==='account_create_request_consumed');
$t->check('create token: no account was recreated',$a,'GET',$base.'/accounts',null,200,
    static fn(array $v):bool=>count(array_filter($v['accounts'],static fn(array $x):bool=>$x['code']==='IDEM_'.strtoupper($tag)))===0);
$t->check('create token: malformed token is rejected',$a,'POST',$base.'/accounts',
    ['code'=>'IDEM3_'.$tag,'name'=>'Bad token','class'=>'expense','clientRequestId'=>'x'],422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_client_request_id');
$t->check('create token: tokenless create behaves as before',$a,'POST',$base.'/accounts',
    ['code'=>'IDEM4_'.$tag,'name'=>'No token','class'=>'expense'],201);
$t->check('create token: viewer cannot create with a token',$b,'POST',$base.'/accounts',
    ['code'=>'IDEM5_'.$tag,'name'=>'Viewer token','class'=>'expense','clientRequestId'=>'viewer-'.$tag],403);
// `active` is validated against the raw request: a value the dispatcher would cast to a
// bool must not be mistaken for an explicit deactivation.
$actAcc=$t->check('active: create a zero-balance account',$a,'POST',$base.'/accounts',
    ['code'=>'ACT_'.$tag,'name'=>'Active validation','class'=>'expense'],201);
$actPath=$base.'/accounts/'.(int)$actAcc['id'];
$actStatus=static function(array $v) use ($actAcc):?bool{
    foreach($v['accounts'] as $x){ if($x['id']===(int)$actAcc['id']) return $x['active']; }
    return null;
};
foreach(['array'=>[],'string false'=>'false','zero'=>0,'text'=>'abc','object'=>['x'=>1]] as $label=>$bad){
    $t->check('active: invalid value ('.$label.') is rejected',$a,'PUT',$actPath,['active'=>$bad],422,
        static fn(array $v):bool=>($v['error']??null)==='invalid_account');
    $t->check('active: account stays active after invalid value ('.$label.')',$a,'GET',$base.'/accounts',null,200,
        static fn(array $v):bool=>$actStatus($v)===true);
}
$t->check('active: omitted status keeps the account (control)',$a,'PUT',$actPath,['name'=>'Active validation x'],200);
$t->check('active: false deactivates (control)',$a,'PUT',$actPath,['active'=>false],200,
    static fn(array $v):bool=>$v['active']===false);
// An explicit null means "not provided": on an inactive account it must not reactivate it.
$t->check('active: null status keeps the inactive account inactive',$a,'PUT',$actPath,['active'=>null],200,
    static fn(array $v):bool=>$v['active']===false);
$t->check('active: account is still inactive after the null status',$a,'GET',$base.'/accounts',null,200,
    static fn(array $v):bool=>$actStatus($v)===false);
$t->check('active: true reactivates the inactive account (control)',$a,'PUT',$actPath,['active'=>true],200,
    static fn(array $v):bool=>$v['active']===true);
$t->check('active: null status on the active account keeps it active',$a,'PUT',$actPath,['active'=>null],200,
    static fn(array $v):bool=>$v['active']===true);
$t->check('active: false deactivates again (control)',$a,'PUT',$actPath,['active'=>false],200,
    static fn(array $v):bool=>$v['active']===false);
$t->check('active: true reactivates (control)',$a,'PUT',$actPath,['active'=>true],200,
    static fn(array $v):bool=>$v['active']===true);
$t->check('atomic: viewer cannot use the combined edit',$b,'PUT',$base.'/accounts/'.$alfId,
    ['name'=>'Viewer','parentId'=>(int)$agA['id']],403);

$session->setUser($users->get($b));
$t->record('hierarchy: viewer cannot create group',
    $denied(fn()=>$ledger->createAccount($sid,'VG_'.$tag,'Viewer group','expense',false,true,[],'group'))==='permission_denied','denied');
$t->record('hierarchy: viewer cannot move account',
    $denied(fn()=>$ledger->moveAccount($sid,(int)$leaf['id'],null))==='permission_denied','denied');
$t->record('hierarchy: viewer cannot change kind',
    $denied(fn()=>$ledger->setAccountKind($sid,$unusedLeafId,'group'))==='permission_denied','denied');
$session->setUser($users->get($a));

$after=$ledger->accounts($sid);
$t->record('hierarchy: historical balances unchanged',
    $find($after,$hid)['balance_minor']===$balHist-100 && $find($after,(int)$byCode['5000'])['balance_minor']===$bal5000+50,
    'balances');
$t->record('hierarchy: leaf delete after hierarchy still guarded by references',
    $denied(fn()=>$ledger->deleteAccount($sid,$hid))==='account_in_use','denied');

// Historical-schema regression: the additive migration applied to a pre-hierarchy
// lf_accounts definition adds only kind (default leaf) and a nullable parent, and
// is idempotent. Runs on an in-memory schema object; no real table is altered.
try {
    $conn=\OC::$server->get(\OC\DB\Connection::class);
    $prefix=$conn->getPrefix();
    $legacySchema=new \Doctrine\DBAL\Schema\Schema();
    $legacyTable=$legacySchema->createTable($prefix.'lf_accounts');
    $legacyTable->addColumn('id','bigint',['autoincrement'=>true]);
    $legacyTable->addColumn('space_id','bigint',['notnull'=>true]);
    $legacyTable->addColumn('code','string',['length'=>32]);
    $legacyTable->setPrimaryKey(['id']);
    $wrapper=new \OC\DB\SchemaWrapper($conn,$legacySchema);
    $step=new \OCA\LibreFinance\Migration\Version002600Date20261206193142();
    $out=new \OC\Migration\SimpleOutput(\OC::$server->get(\Psr\Log\LoggerInterface::class),'librefinance');
    $first=$step->changeSchema($out,static fn()=>$wrapper,[]);
    $col=$legacyTable->getColumn('kind');
    $par=$legacyTable->getColumn('parent_id');
    $t->record('migration: historical schema gains leaf-default kind and nullable parent',
        $first!==null && $col->getDefault()==='leaf' && $col->getNotnull() && !$par->getNotnull()
        && $legacyTable->hasIndex('lf_a_sp_parent'),'schema');
    $reqTable=$legacySchema->hasTable($prefix.'lf_acct_requests') ? $legacySchema->getTable($prefix.'lf_acct_requests') : null;
    $t->record('migration: creation requests live in their own workspace-scoped unique table',
        $reqTable!==null && !$legacyTable->hasColumn('client_request_id')
        && $reqTable->getIndex('lf_ar_sp_req')->isUnique()
        && array_map('strtolower',$reqTable->getIndex('lf_ar_sp_req')->getColumns())===['space_id','client_request_id']
        && $reqTable->getColumn('request_hash')->getNotnull() && $reqTable->getColumn('account_id')->getNotnull(),'requests');
    $t->record('migration: replay is a no-op',$step->changeSchema($out,static fn()=>$wrapper,[])===null,'idempotent');
} catch (\Throwable $e) {
    $t->record('migration: historical schema regression',false,get_class($e).': '.$e->getMessage());
}
$chartByCode=[];
foreach ($ledger->accounts($sid) as $x) { $chartByCode[$x['code']]=$x; }
$t->record('fresh chart: default accounts 5000 and 1000 are postable parentless leaves',
    isset($chartByCode['5000'],$chartByCode['1000'])
    && count(array_filter([$chartByCode['5000'],$chartByCode['1000']],
        static fn(array $x):bool=>$x['kind']==='leaf' && $x['parent_id']===null && ($x['active']??null)===true))===2,'fresh-chart');

$t->check('revoke viewer',$a,'DELETE',$base.'/members/'.$b,null,200);
})($harness);
if ($standalone) {
    $harness->finish();
}
