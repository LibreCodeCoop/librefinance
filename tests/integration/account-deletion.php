<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
require_once dirname(__DIR__, 4) . '/lib/base.php';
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
    ['active'=>true,'parentId'=>null],200,static fn(array $v):bool=>$v['active']===true && $v['parent_id']===null);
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
    ['code'=>'HG_'.$tag,'name'=>'HTTP group','class'=>'revenue','kind'=>'group'],201,static fn(array $v):bool=>$v['kind']==='group');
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
    ['name'=>'Must not persist','kind'=>'leaf'],409,static fn(array $v):bool=>($v['error']??null)==='account_has_children');
$t->record('atomic: blocked kind change left the group untouched',
    $atomicState((int)$agB['id'])['name']==='Atomic group B' && $atomicCount()===$auditBefore,'rollback');
$t->check('atomic: omitted parentId keeps the parent',$a,'PUT',$base.'/accounts/'.$alfId,['name'=>'Atomic keep'],200,
    static fn(array $v):bool=>$v['parent_id']===(int)$agB['id']);
$t->check('atomic: explicit null parentId moves to the root',$a,'PUT',$base.'/accounts/'.$alfId,
    ['name'=>'Atomic root','parentId'=>null],200,static fn(array $v):bool=>$v['parent_id']===null && $v['name']==='Atomic root');
$t->check('atomic: fractional parentId token is rejected before any write',$a,'PUT',$base.'/accounts/'.$alfId,
    ['name'=>'Must not persist','parentId'=>1.5],422,static fn(array $v):bool=>($v['error']??null)==='invalid_parent');
$t->record('atomic: rejected token kept the name',$atomicState($alfId)['name']==='Atomic root','rollback');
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
    $step=new \OCA\LibreFinance\Migration\Version002400Date20261203013140();
    $out=new \OC\Migration\SimpleOutput(\OC::$server->get(\Psr\Log\LoggerInterface::class),'librefinance');
    $first=$step->changeSchema($out,static fn()=>$wrapper,[]);
    $col=$legacyTable->getColumn('kind');
    $par=$legacyTable->getColumn('parent_id');
    $t->record('migration: historical schema gains leaf-default kind and nullable parent',
        $first!==null && $col->getDefault()==='leaf' && $col->getNotnull() && !$par->getNotnull()
        && $legacyTable->hasIndex('lf_a_sp_parent'),'schema');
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
