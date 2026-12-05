<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
require_once __DIR__ . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;
$t=new TestHarness();
$a='lfmaintestA'; $b='lfmaintestB'; $tag=bin2hex(random_bytes(4));
$space=$t->check('logo space',$a,'POST','/spaces',
    ['name'=>'Logo test '.$tag,'kind'=>'organization','currency'=>'BRL'],201);
$base='/spaces/'.(int)$space['id'];
$company=$t->check('legal entity without logo',$a,'POST',$base.'/companies',
    ['legalName'=>'Synthetic logo company','country'=>'PT','taxId'=>null],201);
$id=(int)$company['id'];
$api=$base.'/companies/'.$id.'/logo';
$png=trim(file_get_contents(__DIR__.'/fixtures/logo-valid.b64'));
$t->check('stranger denied upload',$b,'POST',$api,['imageBase64'=>$png],404);
$t->check('reject script or SVG upload',$a,'POST',$api,
    ['imageBase64'=>base64_encode('<svg onload=alert(1)>x</svg>')],422);
$t->check('reject malformed base64',$a,'POST',$api,['imageBase64'=>'%%%'],422);
$t->check('reject wrong company ID',$a,'POST',$base.'/companies/999991/logo',
    ['imageBase64'=>$png],404);
$uploaded=$t->check('upload valid scoped logo',$a,'POST',$api,
    ['imageBase64'=>$png],200,
    static fn(array $v):bool=>is_int($v['logoVersion']??null));
$t->check('list companies reveals logo version only',$a,'GET',$base.'/companies',null,200,
    static fn(array $v):bool=>count($v['companies']??[])===1
        && $v['companies'][0]['logo_version']===$uploaded['logoVersion']);
$t->check('viewer B cannot download without membership',$b,'GET',$api,null,404);
$t->check('grant B viewer',$a,'POST',$base.'/members',['uid'=>$b,'role'=>'viewer'],200);
$t->check('viewer cannot remove logo',$b,'DELETE',$api,null,403);
$t->check('owner removes logo',$a,'DELETE',$api,null,200,
    static fn(array $v):bool=>array_key_exists('logoVersion',$v)&&$v['logoVersion']===null);
$t->check('logo version absent from company listing',$a,'GET',$base.'/companies',null,200,
    static fn(array $v):bool=>($v['companies'][0]['logo_version']??'none')==='none');
$t->check('logo returns explicit 404 after deletion',$a,'GET',$api,null,404);

// ---- Financial evidence (issue #189): real Nextcloud Files, synthetic bytes ----
// The same shape serves commercial, statement, import and reporting consumers:
// each only supplies its own subject type and ID; no file provider is mandatory.
$evSpace=$t->check('evidence workspace',$a,'POST','/spaces',
    ['name'=>'Evidence '.$tag,'kind'=>'organization','currency'=>'BRL'],201);
$evId=(int)$evSpace['id'];
$evBase='/spaces/'.$evId;
$evApi='/evidence/v1/spaces/'.$evId.'/evidence';
$otherSpace=$t->check('second workspace for cross-workspace IDs',$a,'POST','/spaces',
    ['name'=>'Evidence other '.$tag,'kind'=>'organization','currency'=>'BRL'],201);
$otherApi='/evidence/v1/spaces/'.(int)$otherSpace['id'].'/evidence';
$fileName='lf-evidence-'.$tag.'.txt';
$bytes1='synthetic evidence original '.$tag;
// Fixture cleanup on success and failure (shutdown also runs after an assertion exit): remove any
// share still open and both synthetic files. The inline unshare/delete checks below stay as the
// assertions; repeating them here is harmless (an already-removed fixture just answers 404).
register_shutdown_function(static function() use ($t,$a,$fileName,&$strangerShare,&$linkShare,&$userShare,&$viewShare):void{
    // Every cleanup step is attempted; an already-absent fixture (404) is success, anything else
    // is retried once and then reported. Failures never mask an earlier assertion failure (that one
    // already printed FAIL); they add their own FAIL line and a non-zero exit so no pass marker counts.
    $problems=[];
    $attempt=static function(callable $operation,array $accepted,string $label) use (&$problems):void{
        for($try=0;$try<2;$try++){
            try{
                if(in_array($operation(),$accepted,true)){
                    return;
                }
            }catch(\Throwable){
                // retried once below, then reported
            }
        }
        $problems[]=$label;
    };
    foreach([&$strangerShare,&$linkShare,&$userShare,&$viewShare] as &$share){
        if(is_array($share)&&(int)($share['id']??0)>0){
            $shareId=(int)$share['id'];
            // A DELETE 404 is ambiguous (absent, or a lock prevented the deletion): it only counts as
            // cleaned up once the share is verified absent; otherwise the attempt is retried.
            $attempt(static function() use ($t,$a,$shareId):int{
                $code=$t->unshare($a,$shareId);
                return $code===200||($code===404&&!$t->shareExists($a,$shareId))?200:$code;
            },[200],'unshare '.$shareId);
        }
    }
    foreach([$fileName,'earlier-'.$fileName] as $name){
        $attempt(static fn():int=>$t->davDelete($a,$name),[200,204,404],'delete '.$name);
    }
    if($problems!==[]){
        echo 'FAIL fixture cleanup -> '.implode(', ',$problems).PHP_EOL;
        exit(1);
    }
});
$put=$t->davPut($a,$fileName,$bytes1);
$t->record('synthetic file stored through native WebDAV',in_array($put['code'],[201,204],true),'HTTP '.$put['code']);
$fileId=$t->davFileId($a,$fileName);
$t->record('native file ID resolved',$fileId>0,'file '.$fileId);
$subject=['subjectType'=>'commercial.invoice','subjectId'=>'inv-'.$tag];
$linkBody=['fileId'=>$fileId]+$subject;
$noContent=static fn(array $v):bool=>!array_key_exists('content',$v)&&!array_key_exists('path',$v)
    &&!array_key_exists('name',$v)&&!array_key_exists('mimetype',$v)&&!str_contains(json_encode($v),$bytes1);

// Redacted reference: only identifiers, state and status; nothing derived from the file or subject.
$redacted=static function(array $v):bool{
    $keys=array_keys($v);
    sort($keys);
    return $keys===['contractVersion','evidenceId','spaceId','state','status'];
};
// Finance access denied: non-member, then a role without the capability.
$t->check('stranger cannot link evidence',$b,'POST',$evApi,$linkBody,404);
// A nonmember who DOES hold native read access to the file is still denied by the workspace check
// (the file check would pass, so only finance access can explain the 404; control: the operator
// without a share below is refused for the file instead).
$strangerShare=$t->share($a,$fileName,0,$b);
$t->record('native read share for a workspace nonmember created',$strangerShare['code']===200&&$strangerShare['id']>0,'HTTP '.$strangerShare['code']);
$t->record('nonmember resolves the shared file natively under the same file ID',
    $t->davFileId($b,$fileName)===$fileId,'dav');
$t->check('nonmember with native file access still cannot link evidence',$b,'POST',$evApi,$linkBody,404,
    static fn(array $v):bool=>($v['error']??null)==='space_not_found');
$t->record('nonmember native read share revoked',$t->unshare($a,$strangerShare['id'])===200,'unshare');
$t->check('grant B viewer in evidence workspace',$a,'POST',$evBase.'/members',['uid'=>$b,'role'=>'viewer'],200);
$t->check('viewer lacks evidence.link',$b,'POST',$evApi,$linkBody,403);
$t->check('viewer lacks evidence.read',$b,'GET',$evApi.'/ev0',null,403);
$t->check('promote B to operator for evidence',$a,'POST',$evBase.'/members',['uid'=>$b,'role'=>'operator'],200);
// File access denied: a financial role alone, a file ID alone and a public link share never grant access.
$t->check('operator without native file access cannot link by file ID',$b,'POST',$evApi,$linkBody,404,
    static fn(array $v):bool=>($v['error']??null)==='file_not_found');
$linkShare=$t->share($a,$fileName,3);
$t->record('public link share created',$linkShare['code']===200&&$linkShare['id']>0,'HTTP '.$linkShare['code']);
$t->check('a share link alone does not let B link financial evidence',$b,'POST',$evApi,$linkBody,404);
$t->check('invalid file ID is a typed 422',$a,'POST',$evApi,['fileId'=>0]+$subject,422);
// A malformed workspace ID is never coerced to a real workspace (control: the same call on the exact ID links below).
$t->check('malformed workspace ID cannot link evidence',$a,'POST','/evidence/v1/spaces/'.$evId.'abc/evidence',$linkBody,404,
    static fn(array $v):bool=>($v['error']??null)==='space_not_found');
// The URL workspace is used and the body member ignored (a distinct subject keeps the
// references asserted below untouched).
$t->check('a body spaceId cannot replace the workspace named by the URL',$a,'POST',$evApi,
    ['spaceId'=>(int)$otherSpace['id'],'fileId'=>$fileId,'subjectType'=>'commercial.invoice','subjectId'=>'body-space-'.$tag],201,
    static fn(array $v):bool=>(int)$v['spaceId']===(int)$evId);
// Control: the actor owns that second workspace too, so naming it in the URL links normally
// (a distinct subject keeps it from touching the references asserted below).
$t->check('control: the second real workspace links when the URL names it',$a,'POST',$otherApi,
    ['fileId'=>$fileId,'subjectType'=>'commercial.invoice','subjectId'=>'scope-control-'.$tag],201,
    static fn(array $v):bool=>(int)$v['spaceId']===(int)$otherSpace['id']);
// A client-supplied urlParams body member is data, not the route array (control: the plain link below succeeds with no such member).
$t->check('a body urlParams cannot replace the workspace named by the URL',$a,'POST','/evidence/v1/spaces/'.$evId.'abc/evidence',
    ['urlParams'=>['spaceId'=>(string)$evId]]+$linkBody,404,
    static fn(array $v):bool=>($v['error']??null)==='space_not_found');
$t->check('malformed workspace ID cannot read evidence',$a,'GET','/evidence/v1/spaces/'.$evId.'abc/evidence/ev0',null,404,
    static fn(array $v):bool=>($v['error']??null)==='space_not_found');
// The dispatcher coerces fileId; the controller must reject values the client never validly named.
// A JSON string is never a file ID, even a canonical one (control: the integer link below succeeds).
$t->check('JSON string fileId is rejected, not coerced',$a,'POST',$evApi,['fileId'=>(string)$fileId]+$subject,422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_evidence_reference');
// Control: an integral JSON number such as 7.0 is a schema-valid integer and links exactly that file.
$t->check('integral float fileId links the exact file',$a,'POST',$evApi,
    ['fileId'=>(float)$fileId,'subjectType'=>'commercial.invoice','subjectId'=>'float-'.$tag],201,
    static fn(array $v):bool=>(int)$v['fileId']===$fileId&&$v['sha256']===hash('sha256',$bytes1));
$t->check('non-integral float fileId is rejected',$a,'POST',$evApi,['fileId'=>$fileId+0.5]+$subject,422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_evidence_reference');
$t->check('boolean fileId is not coerced to a file ID',$a,'POST',$evApi,['fileId'=>true]+$subject,422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_evidence_reference');
$t->check('malformed numeric fileId is not coerced',$a,'POST',$evApi,['fileId'=>$fileId.'abc']+$subject,422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_evidence_reference');
$t->check('omitted fileId is a typed 422, not a framework error',$a,'POST',$evApi,$subject,422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_evidence_reference');
$t->check('null fileId is a typed 422',$a,'POST',$evApi,['fileId'=>null]+$subject,422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_evidence_reference');
$t->check('omitted subjectType is a typed 422',$a,'POST',$evApi,['fileId'=>$fileId,'subjectId'=>$subject['subjectId']],422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_evidence_reference');
$t->check('omitted subjectId is a typed 422',$a,'POST',$evApi,['fileId'=>$fileId,'subjectType'=>$subject['subjectType']],422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_evidence_reference');
$t->check('array fileId is rejected',$a,'POST',$evApi,['fileId'=>[$fileId]]+$subject,422);
$t->check('fractional fileId is rejected',$a,'POST',$evApi,['fileId'=>$fileId+0.5]+$subject,422);
// Non-string values for string parameters are a typed JSON 422 (invalid_request), never a framework TypeError.
foreach(['subjectType','subjectId','kind','derivativeId'] as $field){
    $t->check('array '.$field.' is a typed invalid_request',$a,'POST',$evApi,[$field=>[]]+['fileId'=>$fileId]+$subject,422,
        static fn(array $v):bool=>($v['error']??null)==='invalid_request');
}
$t->check('array subjectId in a nonempty array is a typed invalid_request',$a,'POST',$evApi,['subjectId'=>['x']]+['fileId'=>$fileId]+$subject,422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_request');
$t->check('invalid subject token is a typed 422',$a,'POST',$evApi,['fileId'=>$fileId,'subjectType'=>'../x','subjectId'=>'1'],422);
$t->check('unknown file ID is generic not found',$a,'POST',$evApi,['fileId'=>2147480000]+$subject,404,
    static fn(array $v):bool=>($v['error']??null)==='file_not_found');

// Exact SHA-256 and immutable version recorded server side.
$expectedHash=hash('sha256',$bytes1);
$ev1=$t->check('owner links original evidence',$a,'POST',$evApi,$linkBody,201,
    static fn(array $v):bool=>$v['sha256']===$expectedHash&&$v['kind']==='original'
        &&$v['status']==='available'&&$v['state']==='active'&&$v['derivativeId']===null
        &&(int)$v['spaceId']===$evId&&(int)$v['fileId']===$fileId&&$v['contractVersion']===1
        &&is_string($v['versionId'])&&$v['versionId']!==''&&$noContent($v));
$ev1Url=$evApi.'/'.$ev1['evidenceId'];
$t->check('read returns bounded metadata only',$a,'GET',$ev1Url,null,200,
    static fn(array $v):bool=>$v==$ev1&&$noContent($v));
// Consumers (commercial, statement, import, reporting) reuse the same contract.
foreach (['statement.line'=>'stmt-','import.batch'=>'imp-','reporting.snapshot'=>'rep-'] as $type=>$prefix) {
    $consumer=$t->check('consumer '.$type.' links evidence',$a,'POST',$evApi,
        ['fileId'=>$fileId,'subjectType'=>$type,'subjectId'=>$prefix.$tag],201,
        static fn(array $v):bool=>$v['sha256']===$expectedHash&&$v['status']==='available');
    $t->check('consumer '.$type.' binding is exact',$a,'GET',
        $evApi.'/'.$consumer['evidenceId'].'?subjectType='.$type.'&subjectId='.$prefix.$tag,null,200,
        static fn(array $v):bool=>$v['status']==='available');
    $t->check('consumer '.$type.' cannot reuse another subject',$a,'GET',
        $evApi.'/'.$consumer['evidenceId'].'?subjectType='.$type.'&subjectId=other-'.$tag,null,200,
        static fn(array $v):bool=>$v['status']==='unavailable');
}
$t->check('half a subject binding is rejected',$a,'GET',$ev1Url.'?subjectType=commercial.invoice',null,422);
$halfDownload=$t->requestImage($a,$ev1Url.'/download?subjectType=commercial.invoice');
$t->record('half a subject binding is rejected on download',$halfDownload['code']===422&&!str_contains($halfDownload['body'],$bytes1),'HTTP '.$halfDownload['code']);
$t->check('explicitly empty subject values are rejected, not treated as omitted',$a,'GET',
    $ev1Url.'?subjectType=&subjectId=',null,422,static fn(array $v):bool=>($v['error']??null)==='invalid_evidence_reference');
$t->check('one empty subject value is rejected',$a,'GET',
    $ev1Url.'?subjectType=commercial.invoice&subjectId=',null,422);
$emptyDownload=$t->requestImage($a,$ev1Url.'/download?subjectType=&subjectId=');
$t->record('explicitly empty subject values are rejected on download',$emptyDownload['code']===422&&!str_contains($emptyDownload['body'],$bytes1),'HTTP '.$emptyDownload['code']);
$t->check('omitted subject values keep the stored binding',$a,'GET',$ev1Url,null,200,
    static fn(array $v):bool=>$v['status']==='available');
$t->check('wrong subject binding is unavailable',$a,'GET',$ev1Url.'?subjectType=commercial.invoice&subjectId=other',null,200,
    static fn(array $v):bool=>$v['status']==='unavailable'&&$v['sha256']===$expectedHash);
// Cross-workspace IDs never resolve.
$t->check('evidence ID does not resolve in another workspace',$a,'GET',$otherApi.'/'.$ev1['evidenceId'],null,404);
$t->check('evidence ID in another workspace cannot be revoked',$a,'POST',$otherApi.'/'.$ev1['evidenceId'].'/revoke',null,404);
// A merged body/query evidenceId never replaces the route value (an override would yield 404, a mismatch is a 422;
// control: the unmodified read/revoke routes of the same reference are exercised below).
$t->check('a body evidenceId cannot redirect a revoke',$a,'POST',$evApi.'/'.$ev1['evidenceId'].'/revoke',
    ['evidenceId'=>'ev0unknown'],422,static fn(array $v):bool=>($v['error']??null)==='invalid_request');
// For a query collision the route value wins (urlParams are merged over the query), so the route reference is read.
$t->check('a query evidenceId does not redirect a read: the route value wins',$a,'GET',$evApi.'/'.$ev1['evidenceId'].'?evidenceId=ev0unknown',null,200,
    static fn(array $v):bool=>$v['state']==='active'&&$v['evidenceId']===$ev1['evidenceId']);
$t->check('control: the route evidence is still active and readable',$a,'GET',$evApi.'/'.$ev1['evidenceId'],null,200,
    static fn(array $v):bool=>$v['state']==='active');
// An explicit JSON null kind is not the absent-key default (control: the default kind links in the calls below).
$t->check('explicit null kind is rejected, not defaulted to original',$a,'POST',$evApi,
    ['kind'=>null,'subjectType'=>'commercial.invoice','subjectId'=>'null-kind-'.$tag,'fileId'=>$fileId],422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_request');
$t->check('unknown evidence ID is generic not found',$a,'GET',$evApi.'/ev0unknown',null,404);
// A body member named spaceId (null or another workspace) never replaces the URL workspace
// nor raises a type error before the JSON error contract: the URL workspace is used.
$t->check('body spaceId null keeps the JSON contract',$a,'POST',$evApi.'/ev0unknown/revoke',['spaceId'=>null],404,
    static fn(array $v):bool=>($v['error']??null)==='evidence_not_found');
$t->check('body spaceId of another workspace is ignored',$a,'POST',$evApi.'/ev0unknown/revoke',['spaceId'=>999999],404,
    static fn(array $v):bool=>($v['error']??null)==='evidence_not_found');
// A workspace role alone never grants file access: B is operator but cannot read the file.
$t->check('role without file access sees evidence as unavailable',$b,'GET',$ev1Url,null,200,
    static fn(array $v):bool=>$v['status']==='unavailable'&&$noContent($v)&&$redacted($v)
        &&$v['state']==='active'&&!str_contains(json_encode($v),$expectedHash));
$denied=$t->requestImage($b,$ev1Url.'/download');
$t->record('role without file access cannot download',$denied['code']===409&&!str_contains($denied['body'],$bytes1),'HTTP '.$denied['code']);
$splitDirectives=static function(string $header):array{
    $out=[];$cur='';$quoted=false;$escaped=false;
    foreach(str_split($header) as $ch){
        if($quoted){
            $cur.=$ch;
            if($escaped){$escaped=false;}elseif($ch==='\\'){$escaped=true;}elseif($ch==='"'){$quoted=false;}
            continue;
        }
        if($ch===','){$out[]=$cur;$cur='';continue;}
        if($ch==='"'){$quoted=true;}
        $cur.=$ch;
    }
    $out[]=$cur;
    return $out;
};
// Direct download verifies the exact bytes and hash.
$download=$t->requestImage($a,$ev1Url.'/download');
$t->record('owner downloads exact original bytes',$download['code']===200&&$download['body']===$bytes1
    &&hash('sha256',$download['body'])===$expectedHash,'HTTP '.$download['code']);
$t->record('download is non-cacheable octet stream',strtolower(trim(explode(';',$download['contentType'])[0]))==='application/octet-stream'
    &&in_array('no-store',array_map(static fn(string $d):string=>strtolower(trim($d)),
        // Split on commas outside quoted strings; a backslash escapes the next character
        // inside quotes, so an escaped quote never closes a quoted extension value.
        $splitDirectives(implode(',',$download['cacheControl']))),true),$download['contentType']);
$t->record('directive parser ignores no-store inside an escaped-quote extension',
    !in_array('no-store',array_map(static fn(string $d):string=>strtolower(trim($d)),
        $splitDirectives('ext="a\", no-store, b\""')),true)
    &&in_array('no-store',array_map(static fn(string $d):string=>strtolower(trim($d)),
        $splitDirectives('private, no-store')),true),'parser control');
// A native read-only user share grants file access; finance access still comes from the role.
$userShare=$t->share($a,$fileName,0,$b);
$t->record('native user share created',$userShare['code']===200&&$userShare['id']>0,'HTTP '.$userShare['code']);
$t->check('shared operator with both checks reads available',$b,'GET',$ev1Url,null,200,
    static fn(array $v):bool=>$v['status']==='available');
$sharedDownload=$t->requestImage($b,$ev1Url.'/download');
$t->record('shared operator downloads exact bytes',$sharedDownload['code']===200&&$sharedDownload['body']===$bytes1,'HTTP '.$sharedDownload['code']);
$t->check('operator lacks evidence.revoke',$b,'POST',$ev1Url.'/revoke',null,403);
$t->record('native user share revoked',$t->unshare($a,$userShare['id'])===200,'unshare');
$t->check('unshared evidence is unavailable and redacted',$b,'GET',$ev1Url,null,200,
    static fn(array $v):bool=>$v['status']==='unavailable'&&$redacted($v));
$revokedDownload=$t->requestImage($b,$ev1Url.'/download');
$t->record('unshared download is refused',$revokedDownload['code']===409&&!str_contains($revokedDownload['body'],$bytes1),'HTTP '.$revokedDownload['code']);
// A view-only share (downloads disabled) never releases bytes through evidence; the control
// above (a normal read share) did.
$viewShare=$t->share($a,$fileName,0,$b,true);
$t->record('view-only user share created',$viewShare['code']===200&&$viewShare['id']>0,'HTTP '.$viewShare['code']);
$viewDownload=$t->requestImage($b,$ev1Url.'/download');
$t->record('view-only share does not release bytes',$viewDownload['code']===409&&!str_contains($viewDownload['body'],$bytes1),'HTTP '.$viewDownload['code']);
$t->check('view-only share keeps evidence unavailable and redacted',$b,'GET',$ev1Url,null,200,
    static fn(array $v):bool=>$v['status']==='unavailable'&&$redacted($v));
$t->record('view-only share revoked',$t->unshare($a,$viewShare['id'])===200,'unshare');
// Derivative is its own kind and never replaces the original.
$derivative=$t->check('link derivative of the original',$a,'POST',$evApi,
    $linkBody+['kind'=>'derivative','derivativeId'=>$ev1['evidenceId']],201,
    static fn(array $v):bool=>$v['kind']==='derivative'&&$v['derivativeId']===$ev1['evidenceId']
        &&$v['evidenceId']!==$ev1['evidenceId']);
$t->check('original stays original after derivative',$a,'GET',$ev1Url,null,200,
    static fn(array $v):bool=>$v['kind']==='original'&&$v['derivativeId']===null);
$t->check('derivative of unknown original is not found',$a,'POST',$evApi,
    $linkBody+['kind'=>'derivative','derivativeId'=>'ev0unknown'],404);
$t->check('derivative of another subject is not found',$a,'POST',$evApi,
    ['fileId'=>$fileId,'subjectType'=>'commercial.invoice','subjectId'=>'other-'.$tag,
        'kind'=>'derivative','derivativeId'=>$ev1['evidenceId']],404);
$t->check('original with a derivative ID is rejected',$a,'POST',$evApi,
    $linkBody+['derivativeId'=>$ev1['evidenceId']],422);
$t->check('derivative without original ID is rejected',$a,'POST',$evApi,$linkBody+['kind'=>'derivative'],422);
$t->check('unknown kind is rejected',$a,'POST',$evApi,$linkBody+['kind'=>'copy'],422);
// Control: an exact integral JSON number (written 123.0) is a valid file ID; the lossy
// 7.0000000000000001 form cannot be produced by the encoder here and is rejected by the
// controller's lossless literal check.
$t->check('exact integral float file ID links the same file',$a,'POST',$evApi,
    ['fileId'=>(float)$fileId]+$linkBody,201,static fn(array $v):bool=>$v['fileId']===$fileId);
// Wire-literal controls: an escaped member name resolves like the decoder (7.0 form of the
// real ID is accepted); a literal rounded by float decoding is rejected.
$wireTail=',"subjectType":"commercial.invoice","subjectId":"'.$linkBody['subjectId'].'"}';
$t->check('escaped member name with exact integral literal links',$a,'POST',$evApi,
    '{"file'.chr(92).'u0049d":'.$fileId.'.0'.$wireTail,201,static fn(array $v):bool=>$v['fileId']===$fileId);
$t->check('exponent literal for the exact file ID links',$a,'POST',$evApi,
    '{"fileId":'.$fileId.'e0'.$wireTail,201,static fn(array $v):bool=>$v['fileId']===$fileId);
$t->check('rounded literal for the file ID is rejected',$a,'POST',$evApi,
    '{"file'.chr(92).'u0049d":'.$fileId.'.0000000000000001'.$wireTail,422);
$t->check('long run of trailing fractional zeros is still the exact file ID',$a,'POST',$evApi,
    '{"file'.chr(92).'u0049d":'.$fileId.'.000000000000000000000000'.$wireTail,201,static fn(array $v):bool=>$v['fileId']===$fileId);
// Trailing coefficient zeros move into the exponent: the exact ID written with a long
// coefficient links, while a fractional value that only rounds to it is still rejected.
$t->check('long coefficient with a negative exponent is still the exact file ID',$a,'POST',$evApi,
    '{"fileId":'.$fileId.str_repeat('0',20).'e-20'.$wireTail,201,static fn(array $v):bool=>$v['fileId']===$fileId);
$t->check('fractional coefficient with a negative exponent is rejected',$a,'POST',$evApi,
    '{"fileId":'.$fileId.'1e-1'.$wireTail,422);
// The exponent bound applies to the normalized scale: 21 trailing zeros with e-21 is still exactly
// the file ID (control above: e-20), while a nonzero digit under the same exponent is fractional.
$t->check('exponent beyond twenty is accepted once the coefficient is normalized',$a,'POST',$evApi,
    '{"fileId":'.$fileId.str_repeat('0',21).'e-21'.$wireTail,201,static fn(array $v):bool=>$v['fileId']===$fileId);
$t->check('a hundred-and-one trailing zeros with e-101 is still the exact file ID',$a,'POST',$evApi,
    '{"fileId":'.$fileId.str_repeat('0',101).'e-101'.$wireTail,201,static fn(array $v):bool=>$v['fileId']===$fileId);
// Equivalent exact integer spellings above 2**53 are treated alike (a nonexistent file: generic
// not found, never a 422); a literal that only rounds to the same float stays rejected.
$t->check('large integer file ID reaches the file lookup',$a,'POST',$evApi,
    '{"fileId":9007199254740992'.$wireTail,404,static fn(array $v):bool=>($v['error']??null)==='file_not_found');
$t->check('the same integer written with .0 reaches the file lookup too',$a,'POST',$evApi,
    '{"fileId":9007199254740992.0'.$wireTail,404,static fn(array $v):bool=>($v['error']??null)==='file_not_found');
$t->check('an exact integer above 2**53 written with .0 is parsed exactly, not rounded',$a,'POST',$evApi,
    '{"fileId":9007199254740993.0'.$wireTail,404,static fn(array $v):bool=>($v['error']??null)==='file_not_found');
$t->check('a fractional literal that only rounds to that float is rejected',$a,'POST',$evApi,
    '{"fileId":9007199254740992.0000000000000001'.$wireTail,422,static fn(array $v):bool=>($v['error']??null)==='invalid_evidence_reference');
// Exact normalization before any bound: the fixture's file ID written with a 1000-zero-extended
// coefficient and a matching exponent is exactly that ID, so it links the real file and hash.
$t->check('a long coefficient with a matching negative exponent is the exact fixture ID',$a,'POST',$evApi,
    '{"fileId":'.$fileId.str_repeat('0',1000).'e-1000'.$wireTail,201,
    static fn(array $v):bool=>$v['fileId']===$fileId&&$v['sha256']===$expectedHash);
$t->check('an unknown link body member is rejected, not ignored',$a,'POST',$evApi,
    '{"fileId":'.$fileId.',"subjectType":"commercial.invoice","subjectId":"extra-'.$tag.'","sha256":"'.str_repeat('0',64).'"}',
    422,static fn(array $v):bool=>($v['error']??null)==='invalid_request');
// The documented upper bound is the native 64-bit integer: both spellings of the largest exactly
// representable float below 2**63 reach the file lookup; 2**63 itself and a fractional literal stay rejected.
$t->check('largest exact integer below 2**63 reaches the file lookup',$a,'POST',$evApi,
    '{"fileId":9223372036854774784'.$wireTail,404,static fn(array $v):bool=>($v['error']??null)==='file_not_found');
$t->check('the same largest exact value written with .0 reaches the file lookup too',$a,'POST',$evApi,
    '{"fileId":9223372036854774784.0'.$wireTail,404,static fn(array $v):bool=>($v['error']??null)==='file_not_found');
$t->check('2**63 is rejected',$a,'POST',$evApi,
    '{"fileId":9223372036854775808'.$wireTail,422,static fn(array $v):bool=>($v['error']??null)==='invalid_evidence_reference');
$t->check('2**63 written with .0 is rejected',$a,'POST',$evApi,
    '{"fileId":9223372036854775808.0'.$wireTail,422,static fn(array $v):bool=>($v['error']??null)==='invalid_evidence_reference');
// Omitted subject filters are valid; explicitly empty ones are rejected (no schema default invites them).
$t->check('read with both subject filters omitted succeeds',$a,'GET',$evApi.'/'.$derivative['evidenceId'],null,200);
$t->check('read with explicitly empty subject filters is a 422',$a,'GET',
    $evApi.'/'.$derivative['evidenceId'].'?subjectType=&subjectId=',null,422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_evidence_reference');
// GET filters come from the query string only: a JSON body can neither complete nor supply a pair
// (control: both filters in the query behave as before, asserted above and below).
$bodyFilter=$t->requestWithContentType($a,'GET',$evApi.'/'.$derivative['evidenceId'].'?subjectType=commercial.invoice',
    '{"subjectId":"x"}','application/json');
$t->record('a body subjectId cannot complete a lone query subjectType on read',
    $bodyFilter['code']===422&&($bodyFilter['body']['error']??null)==='invalid_evidence_reference','HTTP '.$bodyFilter['code']);
$bodyDownload=$t->requestWithContentType($a,'GET',$evApi.'/'.$derivative['evidenceId'].'/download?subjectType=commercial.invoice',
    '{"subjectId":"x"}','application/json');
$t->record('a body subjectId cannot complete a lone query subjectType on download',$bodyDownload['code']===422,'HTTP '.$bodyDownload['code']);
// A differently cased JSON media type is the same body: both spellings link identically.
$caseBody=static fn(string $subjectId):string=>'{"fileId":'.$fileId.',"subjectType":"commercial.invoice","subjectId":"'.$subjectId.'"}';
$lower=$t->requestWithContentType($a,'POST',$evApi,$caseBody('case-lower-'.$tag),'application/json');
$mixedCase=$t->requestWithContentType($a,'POST',$evApi,$caseBody('case-mixed-'.$tag),'Application/JSON');
$t->record('JSON media type spelling does not change the link result',
    $lower['code']===201&&$mixedCase['code']===201&&($mixedCase['body']['sha256']??null)===$expectedHash
    &&($mixedCase['body']['fileId']??null)===$fileId&&($mixedCase['body']['subjectId']??null)==='case-mixed-'.$tag,
    'HTTP '.$lower['code'].'/'.$mixedCase['code']);
// A mixed-case type carrying the lowercase text only in a parameter is not decoded by the framework:
// the controller must still decode the body (control: a body without fileId stays a 422).
$profile=$t->requestWithContentType($a,'POST',$evApi,$caseBody('case-profile-'.$tag),'Application/JSON; profile="application/json"');
$t->record('mixed-case media type with a lowercase parameter still links',
    $profile['code']===201&&($profile['body']['fileId']??null)===$fileId,'HTTP '.$profile['code']);
$profileMissing=$t->requestWithContentType($a,'POST',$evApi,'{"subjectType":"commercial.invoice","subjectId":"case-nofile-'.$tag.'"}',
    'Application/JSON; profile="application/json"');
$t->record('mixed-case media type without fileId stays a 422',
    $profileMissing['code']===422&&($profileMissing['body']['error']??null)==='invalid_evidence_reference','HTTP '.$profileMissing['code']);
// A JSON body is the only source of link fields: a query kind never completes a body that omits it
// (control: the same body without the query links the original, asserted above).
$queryKind=$t->requestWithContentType($a,'POST',$evApi.'?kind=derivative',$caseBody('case-querykind-'.$tag),'application/json');
$t->record('a query kind does not override an omitted body kind',
    $queryKind['code']===201&&($queryKind['body']['kind']??null)==='original','HTTP '.$queryKind['code']);
// An oversized subject filter is a validation error, not an unavailable reference.
$longFilter=$t->request($a,'GET',$evApi.'/'.$derivative['evidenceId'].'?subjectType=commercial.invoice&subjectId='.str_repeat('a',97));
$t->record('a 97-character subjectId filter on read is a 422',
    $longFilter['code']===422&&($longFilter['body']['error']??null)==='invalid_evidence_reference','HTTP '.$longFilter['code']);
$longDownload=$t->requestImage($a,$evApi.'/'.$derivative['evidenceId'].'/download?subjectType=commercial.invoice&subjectId='.str_repeat('a',97));
$t->record('a 97-character subjectId filter on download is a 422',$longDownload['code']===422,'HTTP '.$longDownload['code']);
$t->check('fractional value under a large negative exponent is rejected',$a,'POST',$evApi,
    '{"fileId":'.$fileId.str_repeat('0',20).'1e-21'.$wireTail,422);
// The download route serves original content only: a derivative reference (control: the original
// downloads exact bytes above) is refused even though its own file, version and hash would verify.
$derivativeDownload=$t->requestImage($a,$evApi.'/'.$derivative['evidenceId'].'/download');
$t->record('derivative reference is not downloadable as original content',
    $derivativeDownload['code']===409&&!str_contains($derivativeDownload['body'],$bytes1),'HTTP '.$derivativeDownload['code']);
// A half subject pair on a derivative is a validation error (422), not an unavailable reference (409);
// the same pair with both values is the 409 control above.
$derivativeHalf=$t->requestImage($a,$evApi.'/'.$derivative['evidenceId'].'/download?subjectType=commercial.invoice');
$t->record('half a subject pair on a derivative download is a 422, not a refusal',
    $derivativeHalf['code']===422&&!str_contains($derivativeHalf['body'],$bytes1),'HTTP '.$derivativeHalf['code']);
// A query fileId never suppresses a differently cased JSON body: the body wins, the same as with
// the lowercase media type (control).
$queryBody=static fn(string $subjectId):string=>'{"fileId":'.$fileId.',"subjectType":"commercial.invoice","subjectId":"'.$subjectId.'"}';
$queryLower=$t->requestWithContentType($a,'POST',$evApi.'?fileId=999999',$queryBody('qcase-lower-'.$tag),'application/json');
$queryMixed=$t->requestWithContentType($a,'POST',$evApi.'?fileId=999999',$queryBody('qcase-mixed-'.$tag),'Application/JSON');
$t->record('a query fileId does not override the JSON body for either media type spelling',
    $queryLower['code']===201&&$queryMixed['code']===201&&($queryMixed['body']['fileId']??null)===$fileId
    &&($queryLower['body']['fileId']??null)===$fileId,'HTTP '.$queryLower['code'].'/'.$queryMixed['code']);
// Historical integrity: a replaced file never reinterprets the approved reference.
$bytes2='synthetic evidence replacement '.$tag;
$replace=$t->davPut($a,$fileName,$bytes2);
$t->record('file replaced through native Files',in_array($replace['code'],[201,204],true),'HTTP '.$replace['code']);
$t->check('replaced file makes the old evidence unavailable',$a,'GET',$ev1Url,null,200,
    static fn(array $v):bool=>$v['status']==='unavailable'&&$v['sha256']===$expectedHash
        &&$v['versionId']===$ev1['versionId']);
$stale=$t->requestImage($a,$ev1Url.'/download');
$t->record('changed version is not downloadable as the old evidence',$stale['code']===409&&!str_contains($stale['body'],$bytes1)&&!str_contains($stale['body'],$bytes2),'HTTP '.$stale['code']);
$ev2=$t->check('new link records the new immutable version',$a,'POST',$evApi,$linkBody,201,
    static fn(array $v):bool=>$v['sha256']===hash('sha256',$bytes2)&&$v['versionId']!==$ev1['versionId']
        &&$v['status']==='available');
$restore=$t->davPut($a,$fileName,$bytes1);
$t->record('original bytes restored as a later file version',in_array($restore['code'],[201,204],true),'HTTP '.$restore['code']);
$t->check('restored bytes do not revive the old reference',$a,'GET',$ev1Url,null,200,
    static fn(array $v):bool=>$v['status']==='unavailable'&&$v['versionId']===$ev1['versionId']);
$t->check('intermediate version is unavailable too',$a,'GET',$evApi.'/'.$ev2['evidenceId'],null,200,
    static fn(array $v):bool=>$v['status']==='unavailable'&&$v['sha256']===hash('sha256',$bytes2));
// Deleted file and explicit revocation.
$ev3=$t->check('link current version again',$a,'POST',$evApi,$linkBody,201,
    static fn(array $v):bool=>$v['sha256']===$expectedHash&&$v['status']==='available'
        &&$v['evidenceId']!==$ev1['evidenceId']&&$v['evidenceId']!==$ev2['evidenceId']);
// Relinking never rewrites the approved historical reference: it keeps its own version and stays unavailable.
$t->check('relinking leaves the historical reference unavailable with its recorded version',$a,'GET',$ev1Url,null,200,
    static fn(array $v):bool=>$v['status']==='unavailable'&&$v['versionId']===$ev1['versionId']
        &&$v['evidenceId']===$ev1['evidenceId']&&$v['sha256']===$expectedHash);
$ev3Url=$evApi.'/'.$ev3['evidenceId'];
$t->check('owner revokes evidence',$a,'POST',$ev3Url.'/revoke',null,200,
    static fn(array $v):bool=>$v['state']==='revoked'&&$v['status']==='unavailable'&&$redacted($v)
        &&$v['evidenceId']===$ev3['evidenceId']);
$t->check('revocation is idempotent',$a,'POST',$ev3Url.'/revoke',null,200,
    static fn(array $v):bool=>$v['state']==='revoked'&&$redacted($v));
$t->check('reading a revoked reference is redacted even for the owner',$a,'GET',$ev3Url,null,200,
    static fn(array $v):bool=>$v['state']==='revoked'&&$v['status']==='unavailable'&&$redacted($v));
$revoked=$t->requestImage($a,$ev3Url.'/download');
$t->record('revoked evidence is not downloadable',$revoked['code']===409&&!str_contains($revoked['body'],$bytes1)
    &&(json_decode($revoked['body'],true)['error']??null)==='evidence_unavailable','HTTP '.$revoked['code']);
// A derivative of a revoked original is refused (the file still exists, so only the
// original's state can explain the 404); the active-original derivative above is the control.
$t->check('derivative of a revoked original is not found',$a,'POST',$evApi,
    $linkBody+['kind'=>'derivative','derivativeId'=>$ev3['evidenceId']],404);
$ev4=$t->check('link before deletion',$a,'POST',$evApi,$linkBody,201,
    static fn(array $v):bool=>$v['status']==='available'&&$v['evidenceId']!==$ev3['evidenceId']);
$t->check('relinking leaves the revoked reference revoked and redacted',$a,'GET',$ev3Url,null,200,
    static fn(array $v):bool=>$v['state']==='revoked'&&$v['status']==='unavailable'&&$redacted($v)
        &&$v['evidenceId']===$ev3['evidenceId']);
$t->record('synthetic file deleted through native Files',in_array($t->davDelete($a,$fileName),[200,204],true),'delete');
$t->check('deleted file makes evidence unavailable and redacted',$a,'GET',$evApi.'/'.$ev4['evidenceId'],null,200,
    static fn(array $v):bool=>$v['status']==='unavailable'&&$redacted($v)&&$v['state']==='active');
$gone=$t->requestImage($a,$evApi.'/'.$ev4['evidenceId'].'/download');
$t->record('deleted file is not downloadable',$gone['code']===409&&!str_contains($gone['body'],$bytes1)
    &&(json_decode($gone['body'],true)['error']??null)==='evidence_unavailable','HTTP '.$gone['code']);
$t->check('revoking after deletion stays possible',$a,'POST',$evApi.'/'.$ev4['evidenceId'].'/revoke',null,200,
    static fn(array $v):bool=>$v['state']==='revoked'&&$redacted($v));
// A client-set earlier mtime (X-OC-Mtime) is not a content change: the file stays linkable
// and readable with its exact bytes (control: the replaced/restored files above stay unavailable).
$bytes5='synthetic evidence earlier mtime '.$tag;
$old=$t->davPut($a,'earlier-'.$fileName,$bytes5,time()-86400*30);
// The internal file ID comes from native PROPFIND (the OC-FileId header carries the instance ID suffix).
$oldFileId=$t->davFileId($a,'earlier-'.$fileName);
$t->record('file uploaded with an earlier client mtime',in_array($old['code'],[201,204],true)&&$oldFileId>0
    &&$old['mtimeAccepted']===true,'HTTP '.$old['code'].' mtime '.($old['mtimeAccepted']?'accepted':'not accepted'));
$ev5=$t->check('earlier-mtime file links as available',$a,'POST',$evApi,
    ['fileId'=>$oldFileId,'subjectType'=>'commercial.invoice','subjectId'=>'earlier-'.$tag],201,
    static fn(array $v):bool=>$v['status']==='available'&&$v['sha256']===hash('sha256',$bytes5));
$t->check('earlier-mtime evidence stays available on read',$a,'GET',$evApi.'/'.$ev5['evidenceId'],null,200,
    static fn(array $v):bool=>$v['status']==='available');
$earlier=$t->requestImage($a,$evApi.'/'.$ev5['evidenceId'].'/download');
$t->record('earlier-mtime evidence downloads exact bytes',$earlier['code']===200&&$earlier['body']===$bytes5,'HTTP '.$earlier['code']);
$linkUnshare=$t->unshare($a,$linkShare['id']);
$t->record('public link share revoked',$linkUnshare===200||($linkUnshare===404&&!$t->shareExists($a,(int)$linkShare['id'])),
    'unshare HTTP '.$linkUnshare);
// Evidence is additive: financial records created before it remain intact and readable.
$t->check('pre-existing financial records are untouched by evidence',$a,'GET',$base.'/companies',null,200,
    static fn(array $v):bool=>count($v['companies']??[])===1&&(int)$v['companies'][0]['id']===$id);
$t->finish();
