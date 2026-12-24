<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
require_once dirname(__DIR__, 4) . '/lib/base.php';
require_once __DIR__ . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;

$t=new TestHarness();
$a='lfmaintestA';
$b='lfmaintestB';
$tag=bin2hex(random_bytes(5));
$s=$t->check('category space',$a,'POST','/spaces',
    ['name'=>'Synthetic category taxonomy','kind'=>'collective','currency'=>'BRL'],201);
$id=(int)$s['id']; $base='/spaces/'.$id;
$acct=$t->check('category plan accounts',$a,'GET',$base.'/accounts',null,200);
$byCode=[];
foreach ($acct['accounts'] as $account){$byCode[$account['code']]=(int)$account['id'];}
$t->check('empty category list',$a,'GET',$base.'/categories',null,200,
    static fn(array $v):bool=>($v['categories']??null)===[]);
$parent=$t->check('create income parent',$a,'POST',$base.'/categories',
    ['code'=>'SALES_'.$tag,'name'=>'Sales','kind'=>'income','accountId'=>$byCode['4000']],201);
$p=(int)$parent['id'];
$child=$t->check('child inherits income account',$a,'POST',$base.'/categories',
    ['code'=>'CONSULT_'.$tag,'name'=>'Consulting','kind'=>'income','parentId'=>$p],201,
    static fn(array $v):bool=>($v['effective_account_id']??null)!==null);
$grandchild=$t->check('grandchild inherits original account',$a,'POST',$base.'/categories',
    ['code'=>'ADVICE_'.$tag,'name'=>'Advice','kind'=>'income','parentId'=>(int)$child['id']],201,
    static fn(array $v):bool=>(int)$v['effective_account_id']>0);
$t->check('cannot mix expense under income',$a,'POST',$base.'/categories',
    ['code'=>'INVALID_'.$tag,'name'=>'Cross kind','kind'=>'expense','parentId'=>$p],422);
$t->check('cannot inherit parent of another space',$b,'POST',$base.'/categories',
    ['code'=>'FOREIGN_'.$tag,'name'=>'Outside','kind'=>'income','parentId'=>$p],404);
$t->check('duplicate category code rejected',$a,'POST',$base.'/categories',
    ['code'=>'SALES_'.$tag,'name'=>'Another','kind'=>'income'],409);
$t->check('invalid account class rejected',$a,'POST',$base.'/categories',
    ['code'=>'ACC_'.$tag,'name'=>'Wrong account','kind'=>'income','accountId'=>$byCode['5000']],422);
$t->check('list shows resolved account',$a,'GET',$base.'/categories',null,200,
    static fn(array $v):bool=>count($v['categories']??[])===3
        && (int)$v['categories'][2]['effective_account_id']>0);
$t->check('unauthorized category list denied',$b,'GET',$base.'/categories',null,404);
$t->check('grant B viewer categories',$a,'POST',$base.'/members',['uid'=>$b,'role'=>'viewer'],200);
$t->check('viewer can read categories',$b,'GET',$base.'/categories',null,200);
$t->check('viewer cannot create categories',$b,'POST',$base.'/categories',
    ['code'=>'VIEW_'.$tag,'name'=>'Viewer','kind'=>'income'],403);
$t->check('revoke category viewer',$a,'DELETE',$base.'/members/'.$b,null,200);
$t->check('revoked category viewer blocked',$b,'GET',$base.'/categories',null,404);
$posting=$t->check('post journal with inherited category account',$a,'POST',
    $base.'/journals',['debitId'=>$byCode['1000'],'creditId'=>$byCode['4000'],
        'amountMinor'=>444,'date'=>'2026-11-20','memo'=>'Category tagged credit',
        'externalKey'=>'category:post:'.$tag,'categoryId'=>(int)$grandchild['id']],201);
$t->check('wrong category account denied',$a,'POST',$base.'/journals',
    ['debitId'=>$byCode['5000'],'creditId'=>$byCode['1000'],'amountMinor'=>111,
        'date'=>'2026-11-20','memo'=>'Wrong category assignment',
        'externalKey'=>'category:wrong:'.$tag,'categoryId'=>(int)$grandchild['id']],422,
    static fn(array $v):bool=>($v['error']??null)==='category_account_mismatch');
$t->check('journal list contains category reference',$a,'GET',$base.'/journals',null,200,
    static fn(array $v):bool=>count($v['journals']??[])===1
        && ($v['journals'][0]['category_id']??null)===(int)$grandchild['id']);
$t->check('reverse categorized journal',$a,'POST',
    $base.'/journals/'.(int)$posting['id'].'/reverse',null,200);
$t->check('reversal retains immutable category classification',$a,'GET',$base.'/journals',null,200,
    static fn(array $v):bool=>count($v['journals']??[])===2
        && ($v['journals'][0]['category_id']??null)===(int)$grandchild['id']
        && ($v['journals'][1]['category_id']??null)===(int)$grandchild['id']);
// ---- Only leaf categories classify; editing and deleting follow the use of the category.
$t->check('parent category never classifies a journal',$a,'POST',$base.'/journals',
    ['debitId'=>$byCode['1000'],'creditId'=>$byCode['4000'],'amountMinor'=>100,'date'=>'2026-11-20',
        'memo'=>'Parent category','externalKey'=>'category:parent:'.$tag,'categoryId'=>$p],422,
    static fn(array $v):bool=>($v['error']??null)==='category_not_leaf');
$t->check('a category used by journals receives no subcategory',$a,'POST',$base.'/categories',
    ['code'=>'UNDER_'.$tag,'name'=>'Below used','kind'=>'income','parentId'=>(int)$grandchild['id']],409,
    static fn(array $v):bool=>($v['error']??null)==='category_in_use');
$t->check('a category with subcategories cannot be deleted',$a,'DELETE',$base.'/categories/'.$p,null,409,
    static fn(array $v):bool=>($v['error']??null)==='category_in_use');
$t->check('a category used by journals cannot be deleted',$a,'DELETE',$base.'/categories/'.(int)$grandchild['id'],null,409);
$e1=$t->check('expense group',$a,'POST',$base.'/categories',
    ['code'=>'EG_'.$tag,'name'=>'Expense group','kind'=>'expense','accountId'=>$byCode['5000']],201);
$e2=$t->check('expense item',$a,'POST',$base.'/categories',
    ['code'=>'EI_'.$tag,'name'=>'Expense item','kind'=>'expense'],201);
$t->check('move a category below another of the same nature',$a,'PUT',$base.'/categories/'.(int)$e2['id'],
    ['name'=>'Expense item','color'=>'#112233','parentId'=>(int)$e1['id']],200,
    static fn(array $v):bool=>($v['parent_id']??null)===(int)$e1['id']
        && ($v['effective_account_id']??null)===$byCode['5000']);
$t->check('a category with children keeps its nature',$a,'PUT',$base.'/categories/'.(int)$e1['id'],
    ['name'=>'Expense group','color'=>'#112233','kind'=>'income','accountId'=>0],409,
    static fn(array $v):bool=>($v['error']??null)==='category_in_use');
$t->check('a move that would create a cycle is rejected',$a,'PUT',$base.'/categories/'.(int)$e1['id'],
    ['name'=>'Expense group','color'=>'#112233','parentId'=>(int)$e2['id']],422,
    static fn(array $v):bool=>($v['error']??null)==='category_cycle');
$t->check('a category is never its own parent',$a,'PUT',$base.'/categories/'.(int)$e1['id'],
    ['name'=>'Expense group','color'=>'#112233','parentId'=>(int)$e1['id']],422,
    static fn(array $v):bool=>($v['error']??null)==='category_cycle');
$t->check('a move below the other nature is rejected',$a,'PUT',$base.'/categories/'.(int)$e2['id'],
    ['name'=>'Expense item','color'=>'#112233','parentId'=>$p],422,
    static fn(array $v):bool=>($v['error']??null)==='category_parent_incompatible');
$t->check('omitted fields keep the parent; code and name change',$a,'PUT',$base.'/categories/'.(int)$e2['id'],
    ['name'=>'Renamed item','color'=>'#445566','code'=>'ren_'.$tag],200,
    static fn(array $v):bool=>($v['parent_id']??null)===(int)$e1['id'] && ($v['code']??null)===strtoupper('ren_'.$tag)
        && ($v['name']??null)==='Renamed item');
$t->check('a renamed code still must be unique',$a,'PUT',$base.'/categories/'.(int)$e2['id'],
    ['name'=>'Renamed item','color'=>'#445566','code'=>'SALES_'.$tag],409);
$t->check('parent 0 makes it a root category again',$a,'PUT',$base.'/categories/'.(int)$e2['id'],
    ['name'=>'Renamed item','color'=>'#445566','parentId'=>0],200,
    static fn(array $v):bool=>array_key_exists('parent_id',$v) && $v['parent_id']===null);
$t->check('an unused root can change its nature with a compatible account',$a,'PUT',$base.'/categories/'.(int)$e2['id'],
    ['name'=>'Renamed item','color'=>'#445566','kind'=>'income','accountId'=>$byCode['4000']],200,
    static fn(array $v):bool=>($v['kind']??null)==='income' && ($v['account_id']??null)===$byCode['4000']);
$t->check('a nature change keeps the account compatible',$a,'PUT',$base.'/categories/'.(int)$e2['id'],
    ['name'=>'Renamed item','color'=>'#445566','kind'=>'expense'],422,
    static fn(array $v):bool=>($v['error']??null)==='category_account_incompatible');
// ---- Neither revenue nor expense: the category points to a balance sheet account.
$capitalAccount=$t->check('member capital account',$a,'POST',$base.'/accounts',
    ['code'=>'CAP-'.$tag,'name'=>'Member capital','class'=>'equity','isBank'=>false],201);
$capital=$t->check('an income category may point to an equity account',$a,'POST',$base.'/categories',
    ['code'=>'CAPITAL_'.$tag,'name'=>'Member capital','kind'=>'income','accountId'=>(int)$capitalAccount['id']],201,
    static fn(array $v):bool=>($v['effective_account_id']??null)===(int)$capitalAccount['id']);
$t->check('an expense category may point to the same equity account',$a,'POST',$base.'/categories',
    ['code'=>'REFUND_'.$tag,'name'=>'Capital refund','kind'=>'expense','accountId'=>(int)$capitalAccount['id']],201);
$t->check('a category never points to a bank account',$a,'POST',$base.'/categories',
    ['code'=>'BANK_'.$tag,'name'=>'Bank','kind'=>'income','accountId'=>$byCode['1000']],422,
    static fn(array $v):bool=>($v['error']??null)==='category_account_incompatible');
$t->check('a capital receipt posts to the equity account',$a,'POST',$base.'/journals',
    ['debitId'=>$byCode['1000'],'creditId'=>(int)$capitalAccount['id'],'amountMinor'=>700,'date'=>'2026-11-20',
        'memo'=>'Synthetic capital','externalKey'=>'category:capital:'.$tag,'categoryId'=>(int)$capital['id']],201);
$t->check('an unused category is deleted',$a,'DELETE',$base.'/categories/'.(int)$e2['id'],null,200,
    static fn(array $v):bool=>($v['deleted']??null)===true);
$t->check('a deleted category is gone',$a,'DELETE',$base.'/categories/'.(int)$e2['id'],null,404);
$t->check('a non-member cannot delete categories',$b,'DELETE',$base.'/categories/'.(int)$e1['id'],null,404);

// ---- Financial dimensions (service level; synthetic data only) ----
// Exercise the real installed DimensionService and database through the
// Nextcloud container with the synthetic identities; HTTP checks follow below.
\OC_App::loadApp('librefinance');
$users=\OC::$server->get(\OCP\IUserManager::class);
$session=\OC::$server->get(\OCP\IUserSession::class);
$as=static function (string $uid) use ($users,$session): void {
    $user=$users->get($uid);
    if ($user===null) {throw new \RuntimeException('Synthetic account not found');}
    $session->setUser($user);
};
$dimensionService=\OC::$server->get(\OCA\LibreFinance\Service\DimensionService::class);
// Adapter keeps the original scenario names while calling the dedicated service.
$dim=new class($dimensionService) {
    private const METHODS=['createDimensionDefinition'=>'createDefinition','listDimensionDefinitions'=>'listDefinitions',
        'createDimensionValue'=>'createValue','reviseDimensionValue'=>'reviseValue',
        'setDimensionValueArchived'=>'setValueArchived','listDimensionValues'=>'listValues',
        'resolveDimensionValue'=>'resolveValue'];
    public function __construct(private \OCA\LibreFinance\Service\DimensionService $service) {}
    public function __call(string $name,array $args): mixed {
        return $this->service->{self::METHODS[$name]}(...$args);
    }
};
$outcome=static function (callable $op): string {
    try { $op(); return 'allowed'; } catch (\DomainException $e) { return $e->getMessage(); }
};
$expect=static function (string $name,callable $op,string $expected) use ($t,$outcome): void {
    $actual=$outcome($op);
    $t->record($name,$actual===$expected,$actual);
};
$foreign=$t->check('create foreign synthetic space',$b,'POST','/spaces',
    ['name'=>'Synthetic foreign dimensions','kind'=>'collective','currency'=>'BRL'],201);
$fid=(int)$foreign['id'];

$as($a);
$def=$dim->createDimensionDefinition($id,'PROJECT_'.$tag,'Projects');
$defId=(int)$def['id'];
$t->record('dimension definition has stable string ID and revision',
    $def['id']===(string)$defId && $def['status']==='active' && $def['revision']===1,'created');
$expect('duplicate definition code rejected case-insensitively',
    static fn()=>$dim->createDimensionDefinition($id,'project_'.$tag,'Other'),'dimension_code_conflict');
$root=$dim->createDimensionValue($id,$defId,'ROOT_'.$tag,'Root');
$kid=$dim->createDimensionValue($id,$defId,'KID_'.$tag,'Child',(int)$root['id'],'2026-01-01','2026-12-31');
$leaf=$dim->createDimensionValue($id,$defId,'LEAF_'.$tag,'Leaf',(int)$kid['id']);
$t->record('valid hierarchy keeps parent relationships',
    $kid['parentId']===$root['id'] && $leaf['parentId']===$kid['id'] && $leaf['revision']===1,'created');
$expect('duplicate value code rejected case-insensitively',
    static fn()=>$dim->createDimensionValue($id,$defId,'root_'.$tag,'Dup'),'dimension_duplicate_code');
$expect('cycle rejected on reparent',
    static fn()=>$dim->reviseDimensionValue($id,(int)$root['id'],'Root',(int)$leaf['id'],1),
    'dimension_hierarchy_cycle');
$expect('NUL byte in definition label rejected',
    static fn()=>$dim->createDimensionDefinition($id,'NULDEF_'.$tag,"Pro\0ject"),'dimension_invalid_label');
$expect('NUL byte in value label rejected',
    static fn()=>$dim->createDimensionValue($id,$defId,'NULV_'.$tag,"La\0bel"),'dimension_invalid_label');
$expect('NUL byte in revised label rejected',
    static fn()=>$dim->reviseDimensionValue($id,(int)$root['id'],"Ro\0ot",null,1),'dimension_invalid_label');
$expect('boundary NUL byte in definition label rejected',
    static fn()=>$dim->createDimensionDefinition($id,'NULBD_'.$tag,"Project\0"),'dimension_invalid_label');
$expect('boundary NUL byte in definition code rejected',
    static fn()=>$dim->createDimensionDefinition($id,"NULBC_".$tag."\0",'Project'),'dimension_invalid_code');
$expect('boundary NUL byte in value label rejected',
    static fn()=>$dim->createDimensionValue($id,$defId,'NULBV_'.$tag,"\0Label"),'dimension_invalid_label');
$expect('boundary NUL byte in value code rejected',
    static fn()=>$dim->createDimensionValue($id,$defId,"NULBVC_".$tag."\0",'Label'),'dimension_invalid_code');
$expect('boundary NUL byte in revised label rejected',
    static fn()=>$dim->reviseDimensionValue($id,(int)$root['id'],"Root\0",null,1),'dimension_invalid_label');
$t->record('rejected NUL label leaves value revision and label unchanged',
    $dim->resolveDimensionValue($id,$defId,(int)$root['id'])['revision']===1
    && $dim->resolveDimensionValue($id,$defId,(int)$root['id'])['label']==='Root','unchanged');

$otherDef=$dim->createDimensionDefinition($id,'FUND_'.$tag,'Funding');
$otherValue=$dim->createDimensionValue($id,(int)$otherDef['id'],'FUND1_'.$tag,'Fund one');
$sameCode=$dim->createDimensionValue($id,(int)$otherDef['id'],'ROOT_'.$tag,'Same code, other definition');
$t->record('same value code allowed under a different definition with a distinct id',
    $sameCode['code']==='ROOT_'.$tag && $sameCode['id']!==$root['id'],'scoped per definition');
$expect('duplicate value code within the same other definition rejected',
    static fn()=>$dim->createDimensionValue($id,(int)$otherDef['id'],'root_'.$tag,'Dup'),'dimension_duplicate_code');
$expect('parent from another definition rejected',
    static fn()=>$dim->createDimensionValue($id,$defId,'X1_'.$tag,'X',(int)$otherValue['id']),'dimension_foreign_parent');
$as($b);
$foreignDef=$dim->createDimensionDefinition($fid,'PROJECT_'.$tag,'Foreign projects');
$foreignValue=$dim->createDimensionValue($fid,(int)$foreignDef['id'],'F_'.$tag,'Foreign');
$t->record('same code allowed in another workspace',$foreignDef['code']==='PROJECT_'.$tag,'created');
$as($a);
$expect('parent from another workspace rejected',
    static fn()=>$dim->createDimensionValue($id,$defId,'X2_'.$tag,'X',(int)$foreignValue['id']),'dimension_foreign_parent');
$expect('foreign definition not usable in this workspace',
    static fn()=>$dim->createDimensionValue($id,(int)$foreignDef['id'],'X3_'.$tag,'X'),'dimension_definition_not_found');
$expect('foreign value cannot be resolved through this workspace',
    static fn()=>$dim->resolveDimensionValue($id,$defId,(int)$foreignValue['id']),'dimension_value_not_found');
$expect('foreign value cannot be revised through this workspace',
    static fn()=>$dim->reviseDimensionValue($id,(int)$foreignValue['id'],'Hijack',null,1),'dimension_value_not_found');

$relabel=$dim->reviseDimensionValue($id,(int)$kid['id'],'Renamed child',(int)$root['id'],1);
$t->record('relabel keeps stable ID and code and bumps revision',
    $relabel['id']===$kid['id'] && $relabel['code']==='KID_'.$tag && $relabel['revision']===2
    && $relabel['label']==='Renamed child','revised');
$expect('stale revision rejected',
    static fn()=>$dim->reviseDimensionValue($id,(int)$kid['id'],'Stale',(int)$root['id'],1),'dimension_stale_revision');
$t->record('stale write did not change the label',
    $dim->resolveDimensionValue($id,$defId,(int)$kid['id'])['label']==='Renamed child','unchanged');

// Omitting parentId (keepParent) must keep the current parent; it must not detach the value.
$keepChild=$dim->createDimensionValue($id,$defId,'KEEP_'.$tag,'Keep child',(int)$root['id']);
$kept=$dim->reviseDimensionValue($id,(int)$keepChild['id'],'Keep child renamed',null,1,true);
$t->record('relabel without parentId keeps the current parent',
    $kept['parentId']===$root['id'] && $kept['revision']===2,'kept');
$top=$dim->reviseDimensionValue($id,(int)$keepChild['id'],'Keep child renamed',null,2);
$t->record('explicit null parent moves the value to the top level',
    $top['parentId']===null && $top['revision']===3,'top-level');

$archived=$dim->setDimensionValueArchived($id,(int)$kid['id'],true,2);
$t->record('archive bumps revision and keeps value',$archived['status']==='archived' && $archived['revision']===3,'archived');
$expect('archived value rejected for new facts',
    static fn()=>$dim->resolveDimensionValue($id,$defId,(int)$kid['id'],true),'dimension_value_archived');
$expect('descendant of archived value rejected for new facts',
    static fn()=>$dim->resolveDimensionValue($id,$defId,(int)$leaf['id'],true),'dimension_value_archived');
$history=$dim->resolveDimensionValue($id,$defId,(int)$kid['id']);
$t->record('archived value still resolves for historical facts',
    $history['id']===$kid['id'] && $history['status']==='archived' && $history['selectable']===false,'resolved');
$expect('new child under archived parent rejected',
    static fn()=>$dim->createDimensionValue($id,$defId,'X4_'.$tag,'X',(int)$kid['id']),'dimension_parent_archived');
$expect('archive with stale revision rejected',
    static fn()=>$dim->setDimensionValueArchived($id,(int)$kid['id'],false,2),'dimension_stale_revision');
$activeIds=array_column($dim->listDimensionValues($id,$defId)['values'],'id');
$allIds=array_column($dim->listDimensionValues($id,$defId,0,true)['values'],'id');
$t->record('lookup hides archived by default and can include them',
    !in_array($kid['id'],$activeIds,true) && in_array($kid['id'],$allIds,true),'listed');
$restored=$dim->setDimensionValueArchived($id,(int)$kid['id'],false,3);
$t->record('restore returns value to selectable',
    $restored['status']==='active' && $dim->resolveDimensionValue($id,$defId,(int)$kid['id'],true)['selectable']===true,'restored');
$expect('value outside effective range rejected for new facts',
    static fn()=>$dim->resolveDimensionValue($id,$defId,(int)$kid['id'],true,'2027-01-01'),'dimension_value_not_effective');
$t->record('forNewFact without onDate does not check effectiveness',
    $dim->resolveDimensionValue($id,$defId,(int)$kid['id'],true)['selectable']===true,'no date, no effectiveness check');
$expect('invalid cursor rejected',static fn()=>$dim->listDimensionValues($id,$defId,-1),'invalid_cursor');
$t->record('definition lookup is bounded and scoped',
    count($dim->listDimensionDefinitions($id)['definitions'])===2,'listed');

// Capability checks reuse existing categories.* rights; definitions grant no access.
$t->check('grant B viewer for dimensions',$a,'POST',$base.'/members',['uid'=>$b,'role'=>'viewer'],200);
$as($b);
$t->record('viewer can read dimension lookup',count($dim->listDimensionDefinitions($id)['definitions'])===2,'authorized');
$expect('viewer cannot create dimension definition',
    static fn()=>$dim->createDimensionDefinition($id,'DENY_'.$tag,'Denied'),'permission_denied');
$expect('viewer cannot create dimension value',
    static fn()=>$dim->createDimensionValue($id,$defId,'DENY_'.$tag,'Denied'),'permission_denied');
$expect('viewer cannot archive dimension value',
    static fn()=>$dim->setDimensionValueArchived($id,(int)$root['id'],true,1),'permission_denied');
$as($a);
$t->check('revoke dimension viewer',$a,'DELETE',$base.'/members/'.$b,null,200);
$as($b);
$t->record('revoked member cannot read dimension lookup',
    $outcome(static fn()=>$dim->listDimensionDefinitions($id))!=='allowed','denied');
$as($a);

// ---- Native HTTP contract for dimensions (synthetic data only) ----
$hd=$t->check('http create dimension definition',$a,'POST',$base.'/dimensions',
    ['code'=>'HTTPDEP_'.$tag,'label'=>'Synthetic departments'],201,
    static fn(array $v):bool=>is_string($v['id']??null)&&($v['revision']??null)===1);
$hdId=(string)$hd['id'];
$t->check('http duplicate definition code conflicts',$a,'POST',$base.'/dimensions',
    ['code'=>'httpdep_'.$tag,'label'=>'Duplicate'],409);
$t->check('http definition create rejects body spaceId conflicting with URL',$a,'POST',$base.'/dimensions',
    ['spaceId'=>$fid,'code'=>'HTTPMIS_'.$tag,'label'=>'Mismatched workspace'],422,
    static fn(array $v):bool=>($v['error']??null)==='dimension_route_parameter_mismatch');
$t->check('http definition create accepts body spaceId equal to URL',$a,'POST',$base.'/dimensions',
    ['spaceId'=>$id,'code'=>'HTTPSAME_'.$tag,'label'=>'Same workspace'],201,
    static fn(array $v):bool=>is_string($v['id']??null));
$t->check('http value create requires code',$a,'POST',$base.'/dimensions/'.$hdId.'/values',
    ['label'=>'Missing code'],422,static fn(array $v):bool=>($v['error']??null)==='dimension_invalid_code');
$t->check('http value create requires label',$a,'POST',$base.'/dimensions/'.$hdId.'/values',
    ['code'=>'HROOT_'.$tag],422,static fn(array $v):bool=>($v['error']??null)==='dimension_invalid_label');
$hRoot=$t->check('http create root value',$a,'POST',$base.'/dimensions/'.$hdId.'/values',
    ['code'=>'HROOT_'.$tag,'label'=>'Operations'],201);
$hKid=$t->check('http create child value',$a,'POST',$base.'/dimensions/'.$hdId.'/values',
    ['code'=>'HKID_'.$tag,'label'=>'Logistics','parentId'=>(int)$hRoot['id'],
        'effectiveFrom'=>'2026-01-01','effectiveTo'=>'2026-12-31'],201,
    static fn(array $v):bool=>($v['parentId']??null)===(string)$hRoot['id']);
$t->check('http duplicate value code conflicts',$a,'POST',$base.'/dimensions/'.$hdId.'/values',
    ['code'=>'hroot_'.$tag,'label'=>'Duplicate'],409);
$t->check('http reparent cycle rejected',$a,'PUT',$base.'/dimension-values/'.(int)$hRoot['id'],
    ['label'=>'Operations','parentId'=>(int)$hKid['id'],'expectedRevision'=>1],422,
    static fn(array $v):bool=>($v['error']??null)==='dimension_hierarchy_cycle');
$t->check('http foreign-definition parent rejected',$a,'POST',$base.'/dimensions/'.$hdId.'/values',
    ['code'=>'HX_'.$tag,'label'=>'X','parentId'=>(int)$otherValue['id']],422,
    static fn(array $v):bool=>($v['error']??null)==='dimension_foreign_parent');
$t->check('http value revise requires label',$a,'PUT',$base.'/dimension-values/'.(int)$hKid['id'],
    ['expectedRevision'=>1],422,static fn(array $v):bool=>($v['error']??null)==='dimension_invalid_label');
$t->check('http relabel keeps stable id and code',$a,'PUT',$base.'/dimension-values/'.(int)$hKid['id'],
    ['label'=>'Renamed logistics','parentId'=>(int)$hRoot['id'],'expectedRevision'=>1],200,
    static fn(array $v):bool=>$v['id']===$hKid['id']&&$v['code']==='HKID_'.$tag&&$v['revision']===2);
$t->check('http stale revision conflicts',$a,'PUT',$base.'/dimension-values/'.(int)$hKid['id'],
    ['label'=>'Stale','parentId'=>(int)$hRoot['id'],'expectedRevision'=>1],409);
$hDefsBefore=$t->check('http list definitions before value archive',$a,'GET',$base.'/dimensions',null,200);
$hRevisionOf=static function(array $response) use ($hdId): ?int {
    foreach ($response['definitions'] ?? [] as $candidateDef) {
        if ($candidateDef['id']===$hdId) { return (int)$candidateDef['revision']; }
    }
    return null;
};
$hRevBefore=$hRevisionOf($hDefsBefore);
$t->record('target definition exists before value archive',$hRevBefore!==null && $hRevBefore>0,'Observed revision');
$t->check('http archive value',$a,'PUT',$base.'/dimension-values/'.(int)$hKid['id'].'/archive',
    ['archived'=>true,'expectedRevision'=>2],200,static fn(array $v):bool=>$v['status']==='archived');
$t->check('http archived value resolves for historical facts',$a,'GET',
    $base.'/dimensions/'.$hdId.'/values/'.(int)$hKid['id'],null,200,
    static fn(array $v):bool=>$v['selectable']===false&&$v['label']==='Renamed logistics');
$t->check('http archived value rejected for new facts',$a,'GET',
    $base.'/dimensions/'.$hdId.'/values/'.(int)$hKid['id'].'?forNewFact=1',null,422,
    static fn(array $v):bool=>($v['error']??null)==='dimension_value_archived');
$t->check('http lookup hides archived values',$a,'GET',$base.'/dimensions/'.$hdId.'/values',null,200,
    static fn(array $v):bool=>count($v['values']??[])===1);
$t->check('http lookup can include archived values',$a,'GET',
    $base.'/dimensions/'.$hdId.'/values?includeArchived=1',null,200,
    static fn(array $v):bool=>count($v['values']??[])===2);
$t->check('http includeArchived=False is rejected, not coerced to true',$a,'GET',
    $base.'/dimensions/'.$hdId.'/values?includeArchived=False',null,422,
    static fn(array $v):bool=>($v['error']??null)==='dimension_invalid_flag');
$t->check('http includeArchived=false hides archived values',$a,'GET',
    $base.'/dimensions/'.$hdId.'/values?includeArchived=false',null,200,
    static fn(array $v):bool=>count($v['values']??[])===1);
$t->check('http forNewFact=0 resolves archived value historically',$a,'GET',
    $base.'/dimensions/'.$hdId.'/values/'.(int)$hKid['id'].'?forNewFact=0',null,200,
    static fn(array $v):bool=>$v['selectable']===false);
$t->check('http forNewFact=FALSE is rejected',$a,'GET',
    $base.'/dimensions/'.$hdId.'/values/'.(int)$hKid['id'].'?forNewFact=FALSE',null,422,
    static fn(array $v):bool=>($v['error']??null)==='dimension_invalid_flag');
$t->check('http value resolve rejects body valueId conflicting with URL',$a,'GET',
    $base.'/dimensions/'.$hdId.'/values/'.(int)$hKid['id'],['valueId'=>(int)$hRoot['id']],422,
    static fn(array $v):bool=>($v['error']??null)==='dimension_route_parameter_mismatch');
$t->check('http value resolve rejects body definitionId conflicting with URL',$a,'GET',
    $base.'/dimensions/'.$hdId.'/values/'.(int)$hKid['id'],['definitionId'=>(int)$hdId+1],422,
    static fn(array $v):bool=>($v['error']??null)==='dimension_route_parameter_mismatch');
$t->check('http value list rejects body definitionId conflicting with URL',$a,'GET',
    $base.'/dimensions/'.$hdId.'/values',['definitionId'=>(int)$hdId+1],422,
    static fn(array $v):bool=>($v['error']??null)==='dimension_route_parameter_mismatch');
$t->check('http definition list rejects body spaceId conflicting with URL',$a,'GET',
    $base.'/dimensions',['spaceId'=>$fid],422,
    static fn(array $v):bool=>($v['error']??null)==='dimension_route_parameter_mismatch');
$t->check('http value resolve accepts body ids equal to URL',$a,'GET',
    $base.'/dimensions/'.$hdId.'/values/'.(int)$hKid['id'],['valueId'=>(int)$hKid['id']],200,
    static fn(array $v):bool=>$v['id']===$hKid['id']);
$hDefs=$t->check('http list definitions for revision',$a,'GET',$base.'/dimensions',null,200);
$hRev=$hRevisionOf($hDefs);
$t->record('value archive advanced the target definition revision',$hRev!==null && $hRev>$hRevBefore,'Observed revision');
$t->check('http stale definition archive conflicts',$a,'PUT',$base.'/dimensions/'.$hdId.'/archive',
    ['archived'=>true,'expectedRevision'=>$hRevBefore],409,
    static fn(array $v):bool=>($v['error']??null)==='dimension_stale_revision');
$t->check('http archive definition',$a,'PUT',$base.'/dimensions/'.$hdId.'/archive',
    ['archived'=>true,'expectedRevision'=>$hRev],200,
    static fn(array $v):bool=>$v['status']==='archived'&&$v['id']===$hdId&&$v['revision']===$hRev+1);
$t->check('http archived definition rejects new values',$a,'POST',$base.'/dimensions/'.$hdId.'/values',
    ['code'=>'HARCH_'.$tag,'label'=>'Blocked'],409,
    static fn(array $v):bool=>($v['error']??null)==='dimension_definition_archived');
$t->check('http archived definition values resolve for historical facts',$a,'GET',
    $base.'/dimensions/'.$hdId.'/values/'.(int)$hKid['id'],null,200,
    static fn(array $v):bool=>$v['label']==='Renamed logistics');
$t->check('http archived definition rejected for new facts',$a,'GET',
    $base.'/dimensions/'.$hdId.'/values/'.(int)$hRoot['id'].'?forNewFact=1',null,409,
    static fn(array $v):bool=>($v['error']??null)==='dimension_definition_archived');
$t->check('http restore definition',$a,'PUT',$base.'/dimensions/'.$hdId.'/archive',
    ['archived'=>false,'expectedRevision'=>$hRev+1],200,
    static fn(array $v):bool=>$v['status']==='active');
$t->check('http restored definition accepts values again',$a,'POST',$base.'/dimensions/'.$hdId.'/values',
    ['code'=>'HREST_'.$tag,'label'=>'Allowed'],201);
$t->check('http non-member cannot read definitions',$b,'GET',$base.'/dimensions',null,404);
$t->check('http non-member cannot create definition',$b,'POST',$base.'/dimensions',
    ['code'=>'NOPE_'.$tag,'label'=>'Denied'],404);
$t->check('http foreign workspace cannot resolve this value',$b,'GET',
    '/spaces/'.$fid.'/dimensions/'.$hdId.'/values/'.(int)$hKid['id'],null,404);
$t->check('http grant viewer for dimensions',$a,'POST',$base.'/members',['uid'=>$b,'role'=>'viewer'],200);
$t->check('http viewer can read dimension lookup',$b,'GET',$base.'/dimensions',null,200);
$t->check('http viewer cannot create dimension value',$b,'POST',$base.'/dimensions/'.$hdId.'/values',
    ['code'=>'VDENY_'.$tag,'label'=>'Denied'],403);
$t->check('http viewer cannot archive dimension value',$b,'PUT',
    $base.'/dimension-values/'.(int)$hRoot['id'].'/archive',['archived'=>true,'expectedRevision'=>1],403);
$t->check('http viewer cannot archive dimension definition',$b,'PUT',
    $base.'/dimensions/'.$hdId.'/archive',['archived'=>true,'expectedRevision'=>1],403);
$t->check('http revoke dimension viewer',$a,'DELETE',$base.'/members/'.$b,null,200);
$t->check('http revoked viewer blocked',$b,'GET',$base.'/dimensions',null,404);

// ---- Historical-schema regression (in-memory schema only; nothing is written to the database) ----
// Any unexpected core/DB exception is surfaced as a named failure with its class and message,
// instead of an opaque uncaught error; harness assertion failures are re-thrown unchanged.
try {
// Resolve the inner schema-capable connection through the public IDBConnection adapter.
$connection=\OC::$server->get(\OCP\IDBConnection::class);
if (method_exists($connection,'getInner')) { $connection=$connection->getInner(); }
$migration=new \OCA\LibreFinance\Migration\Version002300Date20261202235845();
// Core's own IOutput implementation avoids drift when the interface gains methods.
$migrationOutput=new \OC\Migration\SimpleOutput(\OC::$server->get(\Psr\Log\LoggerInterface::class),'librefinance');
$liveSchema=new \OC\DB\SchemaWrapper($connection);
// getTableNames() returns prefixed names while getTable()/hasTable() add the prefix again.
$financialTables=array_values(array_filter($liveSchema->getTableNamesWithoutPrefix(),
    static fn(string $n):bool=>preg_match('/^(lf|lfr|lfob|lfb|lfi|lfm)_/',$n)===1&&!str_starts_with($n,'lf_dim_')));
// Full table definitions: columns (type, nullability, default, size), indexes and foreign keys.
$columnsOf=static function (\OCP\DB\ISchemaWrapper $s,array $tables): array {
    $out=[];
    foreach ($tables as $n) {
        $table=$s->getTable($n);
        $cols=[];
        foreach ($table->getColumns() as $c) {
            $type=$c->getType();
            $cols[$c->getName()]=[$type instanceof \BackedEnum?$type->value:$type->getName(),$c->getNotnull(),$c->getDefault(),$c->getLength(),
                $c->getPrecision(),$c->getScale(),$c->getAutoincrement(),$c->getUnsigned(),$c->getFixed()];
        }
        ksort($cols);
        $idx=[];
        foreach ($table->getIndexes() as $i) { $idx[]=[$i->getName(),$i->getColumns(),$i->isUnique(),$i->isPrimary()]; }
        sort($idx);
        $fks=[];
        foreach ($table->getForeignKeys() as $f) {
            // Newer Nextcloud returns wrappers exposing only getName(); read the details from the
            // underlying DBAL foreign-key constraint they hold.
            if (!method_exists($f,'getLocalColumns')) {
                $inner=null;
                foreach ((new \ReflectionObject($f))->getProperties() as $p) {
                    $p->setAccessible(true);
                    $v=$p->isInitialized($f)?$p->getValue($f):null;
                    if (is_object($v)&&method_exists($v,'getLocalColumns')) { $inner=$v; break; }
                }
                if ($inner===null) { throw new \RuntimeException('foreign-key metadata unavailable'); }
                $f=$inner;
            }
            $fks[]=[$f->getName(),$f->getLocalColumns(),$f->getForeignTableName(),$f->getForeignColumns(),
                method_exists($f,'onDelete')?$f->onDelete():($f->hasOption('onDelete')?$f->getOption('onDelete'):null),
                method_exists($f,'onUpdate')?$f->onUpdate():($f->hasOption('onUpdate')?$f->getOption('onUpdate'):null)];
        }
        sort($fks);
        $out[$n]=['columns'=>$cols,'indexes'=>$idx,'foreignKeys'=>$fks];
    }
    ksort($out);
    return $out;
};
// Every financial family (lf, lfr, lfob, lfb, lfi, lfm) plus the two dimension tables.
$familyTables=static fn(\OCP\DB\ISchemaWrapper $s):array=>array_values(array_filter($s->getTableNamesWithoutPrefix(),
    static fn(string $n):bool=>preg_match('/^(lf|lfr|lfob|lfb|lfi|lfm)_/',$n)===1));
$allLfTables=$familyTables($liveSchema);
$beforeAll=$columnsOf($liveSchema,$allLfTables);
$before=$columnsOf($liveSchema,$financialTables);
$t->record('historical financial tables exist alongside dimension tables',
    count($financialTables)>0&&$liveSchema->hasTable('lf_dim_defs')&&$liveSchema->hasTable('lf_dim_values'),'present');
// Re-running on the current schema is a no-op (idempotent, guarded by hasTable).
$rerun=$migration->changeSchema($migrationOutput,static fn()=>$liveSchema,[]);
$t->record('migration is idempotent on an already migrated schema',
    $rerun!==null&&$columnsOf($rerun,$familyTables($rerun))===$beforeAll,'unchanged');
// Negative control: the snapshot must detect an FK re-created with the same name but a different ON DELETE rule.
// The live schema has no foreign keys, so the control builds its own synthetic self-referencing key
// in memory (nothing is written to the database).
$fkTable=$financialTables[0]??null;
$fkColumn=null;
if ($fkTable!==null) {
    $pk=$liveSchema->getTable($fkTable)->getPrimaryKey();
    $fkColumn=$pk!==null?($pk->getColumns()[0]??null):null;
}
$t->record('foreign-key control has a financial table with a primary-key column',$fkTable!==null&&$fkColumn!==null,'present');
if ($fkTable!==null&&$fkColumn!==null) {
    $withRule=static function (string $rule) use ($connection,$fkTable,$fkColumn) {
        $s=new \OC\DB\SchemaWrapper($connection);
        $tbl=$s->getTable($fkTable);
        $tbl->addForeignKeyConstraint($tbl->getName(),[$fkColumn],[$fkColumn],['onDelete'=>$rule],'lf_synthetic_fk_ctl');
        return $s;
    };
    $cascadeA=$withRule('CASCADE');
    $cascadeB=$withRule('CASCADE');
    $setNull=$withRule('SET NULL');
    $t->record('foreign-key snapshot detects a changed ON DELETE rule',
        $columnsOf($setNull,$financialTables)!==$columnsOf($cascadeA,$financialTables),'differs');
    $t->record('identical synthetic foreign keys give equal snapshots',
        $columnsOf($cascadeA,$financialTables)===$columnsOf($cascadeB,$financialTables),'equal');
}
// Simulate a pre-migration schema by dropping only the dimension tables in memory.
$historical=new \OC\DB\SchemaWrapper($connection);
$historical->dropTable('lf_dim_values');
$historical->dropTable('lf_dim_defs');
$t->record('simulated historical schema lacks dimension tables',
    !$historical->hasTable('lf_dim_defs')&&!$historical->hasTable('lf_dim_values'),'simulated');
$upgraded=$migration->changeSchema($migrationOutput,static fn()=>$historical,[]);
$t->record('migration adds dimension tables without altering existing financial tables',
    $upgraded!==null&&$upgraded->hasTable('lf_dim_defs')&&$upgraded->hasTable('lf_dim_values')
    &&$columnsOf($upgraded,$financialTables)===$before
    &&!$upgraded->getTable('lf_dim_values')->hasColumn('allocation'),'upgraded');
} catch (\Throwable $e) {
    if (str_starts_with($e->getMessage(),'Test failed:')) { throw $e; }
    $t->record('historical-schema regression ran without error',false,get_class($e),
        ['message'=>$e->getMessage(),'at'=>basename($e->getFile()).':'.$e->getLine()]);
}
$t->finish();
