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

// ---- Contact logo or photo: same private storage, contact capabilities ----
$contact=$t->check('contact without logo',$a,'POST',$base.'/contacts',
    ['name'=>'Synthetic logo contact','kind'=>'customer'],201,
    static fn(array $v):bool=>array_key_exists('logo_version',$v)&&$v['logo_version']===null);
$contactApi=$base.'/contacts/'.(int)$contact['id'].'/logo';
$t->check('contact without logo answers 404',$a,'GET',$contactApi,null,404);
$t->check('viewer cannot upload a contact logo',$b,'POST',$contactApi,['imageBase64'=>$png],403);
$t->check('reject SVG contact logo',$a,'POST',$contactApi,
    ['imageBase64'=>base64_encode('<svg onload=alert(1)>x</svg>')],422);
$t->check('reject wrong contact ID',$a,'POST',$base.'/contacts/999991/logo',['imageBase64'=>$png],404);
$contactLogo=$t->check('upload contact logo',$a,'POST',$contactApi,['imageBase64'=>$png],200,
    static fn(array $v):bool=>is_int($v['logoVersion']??null));
$t->check('contact list reveals logo version only',$a,'GET',$base.'/contacts',null,200,
    static fn(array $v):bool=>$v['contacts'][0]['logo_version']===$contactLogo['logoVersion']);
$t->check('editing the contact keeps its logo',$a,'PUT',$base.'/contacts/'.(int)$contact['id'],
    ['name'=>'Synthetic logo contact 2','kind'=>'customer'],200,
    static fn(array $v):bool=>$v['logo_version']===$contactLogo['logoVersion']);
$t->check('viewer cannot remove contact logo',$b,'DELETE',$contactApi,null,403);
$t->check('owner removes contact logo',$a,'DELETE',$contactApi,null,200,
    static fn(array $v):bool=>array_key_exists('logoVersion',$v)&&$v['logoVersion']===null);
$t->check('contact logo returns 404 after deletion',$a,'GET',$contactApi,null,404);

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
$cleanupRan=false;
// File ID recorded when each synthetic fixture was created; cleanup only acts on a path that still
// resolves to that ID, so a different file that took the name is never unshared or deleted.
$fixtureIds=[];
// Fixture names whose creation this test actually attempted (set just before the upload), and file
// IDs whose deletion was confirmed (HTTP 200/204 for that very ID). Cleanup never touches a path
// the test did not attempt to create, and an empty old path only proves deletion of a recorded
// file when its deletion was confirmed.
$attempted=[];
$confirmedDeleted=[];
// Opaque OC-FileId of each successful create-only PUT, saved before the first identity lookup so
// cleanup can still prove ownership when that lookup failed.
$putOpaqueIds=[];
// A 201 is recorded apart from the opaque ID: OC-FileId can be absent on a created file.
$putCreated=[];
$putUnknown=[];
// Teardown of the alternate-grant fixtures (set once they exist). PHP skips later shutdown functions
// after exit(1), so the main cleanup runs it first, before the evidence file is deleted.
$altCleanupHook=null;
$cleanup=static function() use (&$altCleanupHook,$t,$a,$fileName,&$strangerShare,&$linkShare,&$userShare,&$viewShare,&$cleanupRan,&$fixtureIds,&$attempted,&$confirmedDeleted,&$putOpaqueIds,&$putUnknown,&$putCreated):void{
    // The normal path runs this before the success marker; the shutdown fallback then skips it.
    if($cleanupRan){
        return;
    }
    $cleanupRan=true;
    // Every cleanup step is attempted; an already-absent fixture (404) is success, anything else
    // is retried once and then reported. Failures never mask an earlier assertion failure (that one
    // already printed FAIL); they add their own FAIL line and a non-zero exit so no pass marker counts.
    $problems=[];
    if(is_callable($altCleanupHook)){
        try{
            foreach($altCleanupHook() as $altKey=>$altProblem){
                $problems['alt:'.$altKey]='alternate-grant fixture: '.$altProblem;
            }
        }catch(\Throwable $altFailure){
            $problems['alt']='alternate-grant cleanup failed: '.get_class($altFailure);
        }
    }
    $attempt=static function(callable $operation,array $accepted,string $label) use (&$problems):void{
        for($try=0;$try<2;$try++){
            try{
                if(in_array($operation(),$accepted,true)){
                    // A later success clears an earlier failure recorded under the same stable key.
                    unset($problems[$label]);
                    return;
                }
            }catch(\Throwable){
                // retried once below, then reported
            }
        }
        $problems[$label]=$label;
    };
    // A PUT whose first identity lookup failed has no recorded ID: retry the lookup and adopt the
    // file only when its opaque ID equals the one the PUT returned. Missing or different stays untouched.
    foreach([$fileName,'earlier-'.$fileName] as $name){
        if((int)($fixtureIds[$name]??0)>0||($putOpaqueIds[$name]??'')===''){
            continue;
        }
        for($try=0;$try<2;$try++){
            try{
                $identity=$t->davIdentity($a,$name);
                if($identity['fileId']>0&&$identity['ocId']===$putOpaqueIds[$name]){
                    $fixtureIds[$name]=$identity['fileId'];
                }
                // A different opaque ID leaves the file untouched; no further retry is useful.
                break;
            }catch(\Throwable){
                // retried once, then still unconfirmed: reported below as before
            }
        }
    }
    // Shares whose create response was lost are removed by their per-call marker; any marker still
    // pending after the retry is reported.
    try{
        // Bounded retry: one transient listing failure must not leave a marker pending. Only the
        // final attempt is conclusive (an empty 200 listing then clears the marker).
        $pendingMarkers=[];
        for($pendingTry=1;$pendingTry<=3;$pendingTry++){
            $pendingMarkers=$t->recoverPendingShares($pendingTry===3);
            if($pendingMarkers===[]){
                break;
            }
            if($pendingTry<3){
                usleep(200000);
            }
        }
        foreach($pendingMarkers as $pendingMarker){
            $problems['pending-share:'.$pendingMarker]='share with marker '.$pendingMarker.' not confirmed removed';
        }
    }catch(\Throwable){
        $problems['pending-share']='pending share markers could not be checked';
    }
    foreach([&$strangerShare,&$linkShare,&$userShare,&$viewShare] as &$share){
        if(is_array($share)&&(int)($share['id']??0)>0){
            $shareId=(int)$share['id'];
            if($t->shareDeletionConfirmed($a,$shareId)){
                // Already removed and confirmed inline: nothing pending; an unknown or failed
                // outcome never reaches this branch and stays in the cleanup below.
                continue;
            }
            // A DELETE 404 is ambiguous (absent, or a lock prevented the deletion): it only counts as
            // cleaned up once the share is verified absent; otherwise the attempt is retried.
            $attempt(static function() use ($t,$a,$shareId):int{
                $code=$t->unshare($a,$shareId);
                return $code===200||($code===404&&!$t->shareExists($a,$shareId))?200:$code;
            },[200],'share:'.$shareId);
        }
    }
    // A share whose create response was lost has no recorded ID: recover it by the path-scoped
    // native listing of each fixture file, before the files are deleted.
    // Whether the fixture path may be acted on: no recorded ID (creation never completed), an absent
    // file (nothing to act on) or the very file that was created. A different file at the path is
    // reported as unresolved and left untouched.
    $unsafe=[];
    foreach([$fileName,'earlier-'.$fileName] as $name){
        $expected=(int)($fixtureIds[$name]??0);
        if($expected<=0){
            continue;
        }
        try{
            $current=$t->davFileId($a,$name);
        }catch(\Throwable){
            // Inconclusive lookup: not a mismatch. The deletion step retries the lookup and keeps
            // refusing to delete if it fails again or names a different file.
            continue;
        }
        if($current!==0&&$current!==$expected){
            $unsafe[$name]=true;
            $problems['moved:'.$name]='fixture '.$name.' no longer resolves to its file ID';
        }
    }
    foreach([$fileName,'earlier-'.$fileName] as $name){
        // Native Sharing is bound to the file ID, not the path: with a recorded ID the owner's full
        // listing is searched by item_source even when the path no longer resolves (renamed or
        // moved). The path-scoped listing is only used while the path still resolves to the
        // recorded ID, or when no ID was recorded and the path currently resolves to a file.
        $expected=(int)($fixtureIds[$name]??0);
        if(!isset($attempted[$name])){
            // The test never tried to create this fixture: whatever sits at the path is not ours.
            continue;
        }
        if($expected<=0){
            // Creation was attempted but no file ID was ever recorded, so ownership of anything at
            // the path cannot be proven: nothing is unshared or deleted; an existing file is reported.
            try{
                if($t->davFileId($a,$name)>0){
                    $problems['unconfirmed:'.$name]='fixture '.$name.' exists without a recorded file ID';
                }elseif(isset($putUnknown[$name])){
                    // The create-only PUT never answered definitively: the server may still
                    // commit it, so an empty path proves nothing. Reported, never deleted by name.
                    $problems['unconfirmed:'.$name]='fixture '.$name.' create outcome is unknown';
                }elseif(($putOpaqueIds[$name]??'')!==''||isset($putCreated[$name])){
                    // The create-only PUT returned an opaque ID but identity recovery failed and the
                    // path is empty: the upload may have moved, so it is reported, never deleted by name.
                    $problems['unconfirmed:'.$name]='fixture '.$name.' was uploaded but its identity could not be recovered';
                }
            }catch(\Throwable){
                $problems['unconfirmed:'.$name]='fixture '.$name.' state unknown';
            }
            continue;
        }
        // IDs found are kept across attempts; completion of every required lookup is tracked apart.
        $found=[];
        $complete=false;
        $ownerOk=false;
        $scopedOk=false;
        for($try=0;$try<2&&!$complete;$try++){
            try{
                if(!isset($attempted['share:'.$name])){
                    // No share was ever created for this fixture: Sharing API recovery is not needed.
                    $complete=true;
                    continue;
                }
                $unconfirmedShare=false;
                foreach(array_keys($problems) as $problemKey){
                    if(str_starts_with((string)$problemKey,'share:')){
                        $unconfirmedShare=true;
                    }
                }
                if(!$unconfirmedShare&&!$t->hasPendingShareMarkers()){
                    // Every create outcome is resolved and every recorded removal is confirmed:
                    // there is nothing to discover, so a failing owner listing cannot fail cleanup.
                    $complete=true;
                    continue;
                }
                // The two lookups are independent: a failing owner-wide listing never prevents the
                // path-scoped one (which also records exact marker ownership), and IDs from
                // whichever succeeds are kept. Completion needs the owner-wide lookup plus a scoped
                // lookup that succeeded or is not applicable (the path no longer resolves to the
                // fixture); an empty scoped result never proves absence on its own.
                if(!$ownerOk){
                    try{
                        $found=array_merge($found,$t->sharesForFileId($a,$expected,$name));
                        $ownerOk=true;
                    }catch(\Throwable){
                        // owner-wide listing inconclusive: retried once, then reported
                    }
                }
                if(!$scopedOk){
                    try{
                        if($t->davFileId($a,$name)===$expected){
                            // Only entries whose item_source is this very file: another file may have taken the path.
                            $found=array_merge($found,$t->sharesForFile($a,$name,$expected));
                        }
                        $scopedOk=true;
                    }catch(\Throwable){
                        // scoped listing inconclusive: retried once, then reported
                    }
                }
                $complete=$ownerOk&&$scopedOk;
            }catch(\Throwable){
                // inconclusive (for example a locked file): retried once, then reported
            }
        }
        $recovered=array_values(array_unique($found));
        if(!$complete){
            $problems['listing:'.$name]='share listing '.$name;
        }else{
            unset($problems['listing:'.$name]);
        }
        if($complete&&$name===$fileName){
            // The path listing only discovers share IDs. A known failed share is cleared solely by
            // an ID-based confirmation (its own lookup plus the user's share listing): the fixture
            // path may have moved, and an empty path listing then proves nothing about the ID.
            foreach(array_keys($problems) as $key){
                if(str_starts_with($key,'share:')&&!in_array((int)substr($key,6),$recovered,true)){
                    try{
                        if(!$t->shareExists($a,(int)substr($key,6))){
                            unset($problems[$key]);
                        }
                    }catch(\Throwable){
                        // inconclusive: the failure stays recorded under its share ID
                    }
                }
            }
        }
        foreach($recovered as $shareId){
            if($t->shareDeletionConfirmed($a,$shareId)){
                continue;
            }
            if(!$t->shareOwned($a,$shareId)){
                // Found by file ID only: not recorded and not carrying one of this run's exact
                // markers, so it may be an independent share and is never deleted here.
                continue;
            }
            $attempt(static function() use ($t,$a,$shareId):int{
                $code=$t->unshare($a,$shareId);
                return $code===200||($code===404&&!$t->shareExists($a,$shareId))?200:$code;
            },[200],'share:'.$shareId);
        }
    }
    // The file-ID recovery above may have removed a share whose marker removal failed earlier:
    // re-check the markers once more (final, conclusive pass) and clear only the pending-share
    // problems of markers that are no longer pending. Markers still pending stay reported.
    $pendingKeys=array_filter(array_keys($problems),static fn($key):bool=>str_starts_with((string)$key,'pending-share:'));
    $listingKeys=array_filter(array_keys($problems),static fn($key):bool=>str_starts_with((string)$key,'listing:'));
    // Listing failures are reconciled too when no create marker was ever pending: deletions by ID
    // may have resolved every share that the failed listing was meant to discover.
    if($pendingKeys!==[]||$listingKeys!==[]){
        try{
            $stillPending=$t->recoverPendingShares(true);
            foreach($pendingKeys as $pendingKey){
                if(!in_array(substr((string)$pendingKey,strlen('pending-share:')),$stillPending,true)){
                    unset($problems[$pendingKey]);
                }
            }
            // A share whose per-ID removal failed earlier may have been deleted by this final
            // retry: clear only the failures whose deletion is now confirmed.
            foreach(array_keys($problems) as $problemKey){
                if(str_starts_with((string)$problemKey,'share:')
                    &&$t->shareDeletionConfirmed($a,(int)substr((string)$problemKey,6))){
                    unset($problems[$problemKey]);
                }
            }
            // The share cleanup may now be fully resolved: a listing failure only mattered while a
            // marker or a recorded removal was open. Recomputed here; kept while anything is open.
            $shareCleanupOpen=$t->hasPendingShareMarkers();
            foreach(array_keys($problems) as $problemKey){
                if(str_starts_with((string)$problemKey,'share:')||str_starts_with((string)$problemKey,'pending-share:')){
                    $shareCleanupOpen=true;
                }
            }
            if(!$shareCleanupOpen){
                foreach(array_keys($problems) as $problemKey){
                    if(str_starts_with((string)$problemKey,'listing:')){
                        unset($problems[$problemKey]);
                    }
                }
            }
        }catch(\Throwable){
            // inconclusive: the pending-share problems stay recorded
        }
    }
    foreach([$fileName,'earlier-'.$fileName] as $name){
        $expected=(int)($fixtureIds[$name]??0);
        if(!isset($attempted[$name])||$expected<=0){
            // Untouched or unrecorded paths are never deleted. A path flagged unsafe by the
            // preliminary probe is still passed to the bound deletion, whose fresh file ID check
            // refuses a replacement (-1) and deletes only the recorded fixture.
            continue;
        }
        if(isset($confirmedDeleted[$expected])){
            // Deletion of this very file ID is already confirmed: a different file may now use the
            // name, and it is neither probed nor deleted. Shares were handled separately above.
            unset($problems['moved:'.$name]);
            continue;
        }
        $shareOpen=isset($problems['listing:'.$name]);
        foreach(array_keys($problems) as $problemKey){
            if($name===$fileName&&(str_starts_with((string)$problemKey,'share:')
                ||str_starts_with((string)$problemKey,'pending-share'))){
                // Shares (and their creation markers) are only ever created for the shared fixture
                // ($fileName): the earlier-mtime fixture never owns one and is still deleted, bound.
                $shareOpen=true;
            }
        }
        if($shareOpen){
            // A share of this fixture could not be listed or removed: deleting the file now could
            // remove the only way to discover it, so the file stays for a retry of the cleanup.
            $problems['retained:'.$name]='fixture '.$name.' (file ID '.$expected.') kept because its share cleanup is unresolved';
            continue;
        }
        // The DELETE is bound to the recorded file on the server: the harness reads the current ID
        // and ETag and sends the ETag as If-Match, so a replacement that took the name after the
        // lookup is refused (412, retried with a fresh lookup) rather than deleted. A failed lookup
        // throws, so only the lookup is retried. A DELETE 404 on a path that had just resolved is
        // inconclusive (-404, not accepted); 404 means a confirmed empty path.
        $attempt(static function() use ($t,$a,$name,$expected,&$problems,&$confirmedDeleted):int{
            $code=$t->davDeleteBound($a,$name,$expected);
            if($code===404){
                // An empty path only proves the file is gone when its deletion was confirmed; a
                // renamed or moved fixture leaves the old path empty too.
                if(!isset($confirmedDeleted[$expected])){
                    $problems['moved:'.$name]='fixture '.$name.' path is empty but deletion of its file ID is unconfirmed';
                }else{
                    unset($problems['moved:'.$name]);
                }
                return 404;
            }
            if($code===-1){
                $problems['moved:'.$name]='fixture '.$name.' no longer resolves to its file ID';
                return 404;
            }
            if($code===200||$code===204){
                $confirmedDeleted[$expected]=true;
                unset($problems['moved:'.$name]);
            }
            return $code;
        },[200,204,404],'file:'.$name);
    }
    if($problems!==[]){
        echo 'FAIL fixture cleanup -> '.implode(', ',$problems).PHP_EOL;
        exit(1);
    }
};
register_shutdown_function($cleanup);
$attempted[$fileName]=true;
// Unknown until the PUT answers definitively (a 201, or a 4xx that proves nothing was created):
// a thrown request, a timeout or a 5xx may still be committed by the server after cleanup.
$putUnknown[$fileName]=true;
$put=$t->davPut($a,$fileName,$bytes1,null,true);
if($put['code']===201||($put['code']>=400&&$put['code']<500&&$put['code']!==408&&$put['code']!==423)){
    unset($putUnknown[$fileName]);
}
$t->record('synthetic file created through native WebDAV',$put['code']===201,'HTTP '.$put['code']);
// Cleanup ownership comes from the successful create-only PUT; PROPFIND only confirms the path still resolves to it.
// The full OC-FileId header is compared with the PROPFIND oc:id of the same path; the internal ID comes from oc:fileid.
$putOcId=$put['code']===201?$put['ocId']:'';
if($put['code']===201){
    $putCreated[$fileName]=true;
}
if($putOcId!==''){
    $putOpaqueIds[$fileName]=$putOcId;
}
$putIdentity=$putOcId!==''?$t->davIdentity($a,$fileName):['fileId'=>0,'etag'=>'','ocId'=>''];
$putId=$putIdentity['ocId']===$putOcId?$putIdentity['fileId']:0;
if($putId>0){
    $fixtureIds[$fileName]=$putId;
}
$fileId=$putId;
if($putId<=0){
    // Without a confirmed match between the PUT and PROPFIND identities the file at this path is
    // not known to be the fixture: stop before any share, link or overwrite touches it.
    echo 'FAIL fixture identity not confirmed -> HTTP '.$put['code'].PHP_EOL;
    exit(1);
}
$t->record('native file ID resolved',$fileId>0,'file '.$fileId);
$subject=['subjectType'=>'commercial.invoice','subjectId'=>'inv-'.$tag];
$linkBody=['fileId'=>$fileId]+$subject;
// Only the published metadata keys may appear (any extra key, such as a native file name under
// another spelling, fails); the check is independent of key order.
$allowedKeys=['contractVersion','spaceId','evidenceId','subjectType','subjectId','fileId','versionId',
    'sha256','kind','derivativeId','state','status','createdBy','createdAt'];
$noContent=static fn(array $v):bool=>array_diff(array_keys($v),$allowedKeys)===[]
    &&!array_key_exists('content',$v)&&!array_key_exists('path',$v)
    &&!array_key_exists('name',$v)&&!array_key_exists('mimetype',$v)&&!str_contains(json_encode($v),$bytes1);
// Full response: the complete required key set (reduced responses keep their own exact set).
$fullKeys=static function(array $v) use ($allowedKeys):bool{
    $keys=array_keys($v);
    $expected=$allowedKeys;
    sort($keys);
    sort($expected);
    return $keys===$expected&&is_string($v['createdBy'])&&$v['createdBy']!==''&&is_int($v['createdAt']);
};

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
$attempted['share:'.$fileName]=true;
$strangerShare=$t->share($a,$fileName,0,$b,false,(int)($fixtureIds[$fileName]??0));
$t->record('native read share for a workspace nonmember created',$strangerShare['code']===200&&$strangerShare['id']>0,'HTTP '.$strangerShare['code']);
$t->record('nonmember resolves the shared file natively under the same file ID',
    $t->incomingShareFileId($b,$strangerShare['id'])===$fileId,'dav');
// Control: the recipient can really read the shared bytes natively, so the finance refusal below is
// not explained by a missing file read.
$strangerRead=$t->incomingShareContent($b,$strangerShare['id']);
$t->record('nonmember reads the exact shared bytes through native WebDAV',
    $strangerRead['code']===200&&$strangerRead['body']===$bytes1,'HTTP '.$strangerRead['code']);
$t->check('nonmember with native file access still cannot link evidence',$b,'POST',$evApi,$linkBody,404,
    static fn(array $v):bool=>($v['error']??null)==='space_not_found');
$t->record('nonmember native read share revoked',$t->unshare($a,$strangerShare['id'])===200,'unshare');
$t->check('grant B viewer in evidence workspace',$a,'POST',$evBase.'/members',['uid'=>$b,'role'=>'viewer'],200);
$t->check('viewer lacks evidence.link',$b,'POST',$evApi,$linkBody,403);
// The read denial is asserted against a real reference (a distinct subject keeps the later
// references untouched): A reads it, then the viewer B is refused on the very same URL.
$viewerRef=$t->check('A links a reference for the viewer read control',$a,'POST',$evApi,
    ['fileId'=>$fileId,'subjectType'=>'commercial.invoice','subjectId'=>'viewer-read-'.$tag],201,
    static fn(array $v):bool=>$v['status']==='available');
$t->check('control: A reads the reference the viewer is refused',$a,'GET',$evApi.'/'.$viewerRef['evidenceId'],null,200,
    static fn(array $v):bool=>$v['status']==='available');
$t->check('viewer lacks evidence.read',$b,'GET',$evApi.'/'.$viewerRef['evidenceId'],null,403);
$t->check('promote B to operator for evidence',$a,'POST',$evBase.'/members',['uid'=>$b,'role'=>'operator'],200);
// File access denied: a financial role alone, a file ID alone and a public link share never grant access.
$t->check('operator without native file access cannot link by file ID',$b,'POST',$evApi,$linkBody,404,
    static fn(array $v):bool=>($v['error']??null)==='file_not_found');
$attempted['share:'.$fileName]=true;
$linkShare=$t->share($a,$fileName,3,null,false,(int)($fixtureIds[$fileName]??0));
$t->record('public link share created',$linkShare['code']===200&&$linkShare['id']>0,'HTTP '.$linkShare['code']);
$t->check('a share link alone does not let B link financial evidence',$b,'POST',$evApi,$linkBody,404);
$t->check('invalid file ID is a typed 422',$a,'POST',$evApi,['fileId'=>0]+$subject,422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_evidence_reference');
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
$t->check('invalid subject token is a typed 422',$a,'POST',$evApi,['fileId'=>$fileId,'subjectType'=>'../x','subjectId'=>'1'],422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_evidence_reference');
$t->check('unknown file ID is generic not found',$a,'POST',$evApi,['fileId'=>2147480000]+$subject,404,
    static fn(array $v):bool=>($v['error']??null)==='file_not_found');

// Exact SHA-256 and immutable version recorded server side.
$expectedHash=hash('sha256',$bytes1);
$ev1=$t->check('owner links original evidence',$a,'POST',$evApi,$linkBody,201,
    static fn(array $v):bool=>$v['sha256']===$expectedHash&&$v['kind']==='original'
        &&$v['status']==='available'&&$v['state']==='active'&&$v['derivativeId']===null
        &&(int)$v['spaceId']===$evId&&(int)$v['fileId']===$fileId&&$v['contractVersion']===1
        &&is_string($v['versionId'])&&$v['versionId']!==''&&$noContent($v)&&$fullKeys($v));
$ev1Url=$evApi.'/'.$ev1['evidenceId'];
$t->check('read returns bounded metadata only',$a,'GET',$ev1Url,null,200,
    static function(array $v) use ($ev1,$noContent,$fullKeys):bool{
        // Member order is irrelevant; values and their types are compared strictly.
        $sort=static function(array $x) use (&$sort):array{
            ksort($x);
            foreach($x as $k=>$item){
                if(is_array($item)){
                    $x[$k]=$sort($item);
                }
            }
            return $x;
        };
        return $sort($v)===$sort($ev1)&&$noContent($v)&&$fullKeys($v);
    });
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
        &&$v['contractVersion']===1&&(int)$v['spaceId']===$evId&&$v['evidenceId']===$ev1['evidenceId']
        &&$v['state']==='active'&&!str_contains(json_encode($v),$expectedHash));
$denied=$t->requestImage($b,$ev1Url.'/download');
$t->record('role without file access cannot download',$denied['code']===409&&json_decode($denied['body'],true)===['error'=>'evidence_unavailable']&&!str_contains($denied['body'],$bytes1),'HTTP '.$denied['code']);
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
// Audit rows of the reference are counted directly (the integration script runs inside Nextcloud).
// This script is HTTP-only (no Nextcloud bootstrap), so the download audit-row counts live in
// saas-image-responses.php, which runs inside Nextcloud. Here only the HTTP behaviour is checked.
// Direct download verifies the exact bytes and hash.
$download=$t->requestImage($a,$ev1Url.'/download');
$t->record('owner downloads exact original bytes',$download['code']===200&&$download['body']===$bytes1
    &&hash('sha256',$download['body'])===$expectedHash,'HTTP '.$download['code']);
// HEAD transfers no bytes: the router would dispatch it to the GET route, so it is refused with 405
// before the service (and therefore before any download audit record). Control: GET stays 200.
$head=$t->requestHead($a,$ev1Url.'/download');
$t->record('HEAD on the download route is refused with 405 and Allow: GET',
    $head['code']===405&&array_map('strtoupper',array_map('trim',$head['allow']))===['GET'],'HTTP '.$head['code']);
$afterHead=$t->requestImage($a,$ev1Url.'/download');
$t->record('GET download after a refused HEAD still returns the exact bytes',
    $afterHead['code']===200&&$afterHead['body']===$bytes1,'HTTP '.$afterHead['code']);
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
$attempted['share:'.$fileName]=true;
$userShare=$t->share($a,$fileName,0,$b,false,(int)($fixtureIds[$fileName]??0));
$t->record('native user share created',$userShare['code']===200&&$userShare['id']>0,'HTTP '.$userShare['code']);
$t->check('shared operator with both checks reads available',$b,'GET',$ev1Url,null,200,
    static fn(array $v):bool=>$v['status']==='available');
$sharedDownload=$t->requestImage($b,$ev1Url.'/download');
$t->record('shared operator downloads exact bytes',$sharedDownload['code']===200&&$sharedDownload['body']===$bytes1,'HTTP '.$sharedDownload['code']);
$t->record('shared operator download is non-cacheable',
    in_array('no-store',array_map(static fn(string $d):string=>strtolower(trim($d)),
        $splitDirectives(implode(',',$sharedDownload['cacheControl']))),true),$sharedDownload['contentType']);
$t->check('operator lacks evidence.revoke',$b,'POST',$ev1Url.'/revoke',null,403);
$t->record('native user share revoked',$t->unshare($a,$userShare['id'])===200,'unshare');
$t->check('unshared evidence is unavailable and redacted',$b,'GET',$ev1Url,null,200,
    static fn(array $v):bool=>$v['status']==='unavailable'&&$redacted($v));
$revokedDownload=$t->requestImage($b,$ev1Url.'/download');
$t->record('unshared download is refused',$revokedDownload['code']===409&&json_decode($revokedDownload['body'],true)===['error'=>'evidence_unavailable']&&!str_contains($revokedDownload['body'],$bytes1),'HTTP '.$revokedDownload['code']);
// A view-only share (downloads disabled) never releases bytes through evidence; the control
// above (a normal read share) did.
$attempted['share:'.$fileName]=true;
$viewShare=$t->share($a,$fileName,0,$b,true,(int)($fixtureIds[$fileName]??0));
$t->record('view-only user share created',$viewShare['code']===200&&$viewShare['id']>0,'HTTP '.$viewShare['code']);
// Control: B really has a mount for the view-only share, so the refusal below is caused by the
// view-only restriction and not by a missing share.
$t->record('view-only share resolves to the evidence file for the recipient',
    $t->incomingShareFileId($b,$viewShare['id'])===$fileId,'dav');
// Control: the share really stores permissions/download=false (read back natively), so the refusal
// below is the view-only restriction and not an unrelated access failure.
$t->record('view-only share stores permissions/download=false',
    $t->incomingShareDownloadDisabled($b,$viewShare['id']),'attributes');
$viewDownload=$t->requestImage($b,$ev1Url.'/download');
$t->record('view-only share does not release bytes',$viewDownload['code']===409&&json_decode($viewDownload['body'],true)===['error'=>'evidence_unavailable']&&!str_contains($viewDownload['body'],$bytes1),'HTTP '.$viewDownload['code']);
$t->check('view-only share keeps evidence unavailable and redacted',$b,'GET',$ev1Url,null,200,
    static fn(array $v):bool=>$v['status']==='unavailable'&&$redacted($v));
// The subject list gives a view-only-only actor the same redacted core as read() (no file identity).
$t->check('view-only share list discloses only the redacted core',$b,'GET',
    $evApi.'?subjectType='.rawurlencode((string)$ev1['subjectType']).'&subjectId='.rawurlencode((string)$ev1['subjectId']),null,200,
    static function(array $v) use ($ev1,$redacted):bool{
        foreach($v['evidence']??[] as $entry){
            if(($entry['evidenceId']??null)===$ev1['evidenceId']){
                return $redacted($entry)&&!isset($entry['fileId'],$entry['versionId'],$entry['sha256']);
            }
        }
        return false;
    });
$t->record('view-only share revoked',$t->unshare($a,$viewShare['id'])===200,'unshare');
// Alternate download grant: B holds a view-only direct share of the file AND a downloadable share
// of the folder that contains it. The folder share is the only effective download grant, and it
// must still cover the file at the time of the download. Controls: intact grant downloads exact bytes.
$altDir='lf-evidence-dir-'.bin2hex(random_bytes(4));
$altState=['view'=>0,'folder'=>0,'inDir'=>false,'dirMade'=>false,'dirId'=>0,'done'=>false,'problems'=>[]];
$altCleanup=static function() use ($t,$a,$altDir,$fileName,$fileId,&$altState):void{
    if($altState['done']){
        return;
    }
    // Each step is confirmed by Nextcloud; a failed step is recorded, never swallowed, and the
    // cleanup stays retryable (done is only set when nothing is unresolved).
    $problems=[];
    try{
        foreach(['folder','view'] as $key){
            $shareId=(int)$altState[$key];
            if($shareId>0&&!$t->shareDeletionConfirmed($a,$shareId)){
                $code=$t->unshare($a,$shareId);
                if($code===200||($code===404&&!$t->shareExists($a,$shareId))){
                    $altState[$key]=0;
                }else{
                    $problems[$key]='share '.$shareId.' not confirmed removed (HTTP '.$code.')';
                }
            }else{
                $altState[$key]=0;
            }
        }
        // The evidence file is located by its native file ID, never inferred from MOVE status codes.
        $locate=static function() use ($t,$a,$altDir,$fileName,$fileId):array{
            return [$t->davFileIdAt($a,$altDir.'/'.$fileName)===$fileId,$t->davFileIdAt($a,$fileName)===$fileId];
        };
        [$inFolder,$atRoot]=$locate();
        $altState['inDir']=$inFolder;
        $dirSeen=$altState['dirId']>0&&$t->davFileIdAt($a,$altDir)===(int)$altState['dirId'];
        if($inFolder&&!$atRoot){
            $code=$t->davMove($a,$altDir.'/'.$fileName,$fileName);
            [$inFolder,$atRoot]=$locate();
            $altState['inDir']=$inFolder;
            if($inFolder||!$atRoot){
                $problems['move']='evidence file not confirmed back at the root (HTTP '.$code.')';
            }
        }elseif($inFolder&&$atRoot){
            $problems['move']='evidence file ID resolves in both places; folder left untouched';
        }elseif(!$atRoot){
            $problems['file']='evidence file not found at the recorded ID; folder left untouched';
        }
        // The folder is deleted only while it is still the recorded folder (ID), only when it is
        // empty, and only once the evidence file is confirmed outside it.
        if($altState['dirMade']&&!$altState['inDir']&&!isset($problems['move'])&&!isset($problems['file'])&&!isset($problems['folder'])&&!isset($problems['view'])
        &&(int)$altState['folder']===0&&(int)$altState['view']===0&&!$t->hasPendingShareMarkers()){
            if($altState['dirId']<=0){
                $problems['dir']='folder ID was not recorded; folder left untouched';
            }else{
                $code=$t->davDeleteDirBound($a,$altDir,(int)$altState['dirId']);
                if(in_array($code,[200,202,204],true)||(in_array($code,[404,-404],true)&&$dirSeen)){
                    $altState['dirMade']=false;
                }else{
                    $problems['dir']='folder not confirmed removed (status '.$code.')';
                }
            }
        }
        // Skipping the deletion (pending share markers, unconfirmed shares) is an unresolved
        // problem, never a pass: the folder is still present and must be retried.
        if($altState['dirMade']&&$problems===[]){
            $problems['dir']='folder retained; deletion deferred until shares and markers are resolved';
        }
    }catch(\Throwable $e){
        $problems['exception']=get_class($e).': '.$e->getMessage();
    }
    $altState['problems']=$problems;
    if($problems===[]){
        $altState['done']=true;
    }else{
        fwrite(STDERR,'Alternate-grant fixture cleanup unresolved: '.implode('; ',$problems).PHP_EOL);
    }
};
$altCleanupHook=static function() use ($altCleanup,&$altState):array{
    $altCleanup();
    return $altState['done']?[]:$altState['problems'];
};
register_shutdown_function($altCleanup);
$attempted['share:'.$fileName]=true;
$altView=$t->share($a,$fileName,0,$b,true,(int)($fixtureIds[$fileName]??0));
$altState['view']=$altView['id'];
$t->record('alternate-grant view-only direct share created',$altView['code']===200&&$altView['id']>0,'HTTP '.$altView['code']);
$altMkcol=$t->davMkcol($a,$altDir);
$altState['dirMade']=in_array($altMkcol,[201,405],true)&&$altMkcol===201;
$t->record('alternate-grant folder created',$altMkcol===201,'HTTP '.$altMkcol);
$altMove=$t->davMove($a,$fileName,$altDir.'/'.$fileName);
$altState['inDir']=$t->davFileIdAt($a,$altDir.'/'.$fileName)===$fileId;
$t->record('evidence file moved into the folder keeps its file ID',$altState['inDir'],'HTTP '.$altMove);
$altDirId=$t->davFileIdAt($a,$altDir);
$altState['dirId']=$altDirId;
$attempted['share:'.$altDir]=true;
$altFolder=$t->share($a,$altDir,0,$b,false,$altDirId);
$altState['folder']=$altFolder['id'];
$t->record('alternate-grant downloadable folder share created',$altFolder['code']===200&&$altFolder['id']>0,'HTTP '.$altFolder['code']);
$t->record('view-only direct share still stores download=false',$t->incomingShareDownloadDisabled($b,$altView['id']),'attributes');
$altOk=$t->requestImage($b,$ev1Url.'/download');
$t->record('control: downloadable folder grant behind a view-only mount downloads exact bytes',
    $altOk['code']===200&&$altOk['body']===$bytes1,'HTTP '.$altOk['code']);
$t->record('alternate folder share revoked',$t->unshare($a,$altFolder['id'])===200,'unshare');
$altState['folder']=0;
$altRevoked=$t->requestImage($b,$ev1Url.'/download');
$t->record('revoked alternate grant releases no bytes',$altRevoked['code']===409
    &&json_decode($altRevoked['body'],true)===['error'=>'evidence_unavailable']&&!str_contains($altRevoked['body'],$bytes1),
    'HTTP '.$altRevoked['code']);
$altFolder2=$t->share($a,$altDir,0,$b,false,$altDirId);
$altState['folder']=$altFolder2['id'];
$t->record('alternate-grant folder share recreated',$altFolder2['code']===200&&$altFolder2['id']>0,'HTTP '.$altFolder2['code']);
$altAgain=$t->requestImage($b,$ev1Url.'/download');
$t->record('control: restored folder grant downloads exact bytes again',
    $altAgain['code']===200&&$altAgain['body']===$bytes1,'HTTP '.$altAgain['code']);
$altOut=$t->davMove($a,$altDir.'/'.$fileName,$fileName);
$altState['inDir']=$t->davFileIdAt($a,$altDir.'/'.$fileName)===$fileId;
$t->record('evidence file moved out of the shared folder',!$altState['inDir']
    &&$t->davFileIdAt($a,$fileName)===$fileId,'HTTP '.$altOut);
$altMoved=$t->requestImage($b,$ev1Url.'/download');
$t->record('file moved out of the shared folder releases no bytes through the view-only mount',
    $altMoved['code']===409&&json_decode($altMoved['body'],true)===['error'=>'evidence_unavailable']
    &&!str_contains($altMoved['body'],$bytes1),'HTTP '.$altMoved['code']);
$altCleanup();
$t->record('alternate-grant fixtures removed',$altState['done']&&!$altState['inDir']&&!$altState['dirMade']&&$altState['problems']===[],
    $altState['problems']===[]?'cleanup':implode('; ',$altState['problems']));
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
// HTTP cannot tell 2**53+1 from its rounded neighbor (neither file exists, so both are a generic
// not found); the exact-versus-rounded distinction is asserted on the parser's returned integer in
// saas-image-responses.php. This check only covers the end-to-end route for that literal.
// The exact ID reaching the lookup is not observable over HTTP (a not-found answer does not echo it):
// exactness is asserted on the parser in saas-image-responses.php (9007199254740993.0 stays ...993) and
// the fixture-ID control with a long coefficient below; this check only pins the route's 404 lookup answer.
$t->check('an integer above 2**53 written with .0 is accepted by the route and answers a file lookup 404',$a,'POST',$evApi,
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
$t->check('the largest float-representable integer below 2**63 (...4784) reaches the file lookup',$a,'POST',$evApi,
    '{"fileId":9223372036854774784'.$wireTail,404,static fn(array $v):bool=>($v['error']??null)==='file_not_found');
$t->check('...4784 written with .0 reaches the file lookup too',$a,'POST',$evApi,
    '{"fileId":9223372036854774784.0'.$wireTail,404,static fn(array $v):bool=>($v['error']??null)==='file_not_found');
$t->check('the largest 64-bit integer (2**63-1) reaches the file lookup',$a,'POST',$evApi,
    '{"fileId":9223372036854775807'.$wireTail,404,static fn(array $v):bool=>($v['error']??null)==='file_not_found');
$t->check('2**63-1 written with .0 reaches the file lookup too',$a,'POST',$evApi,
    '{"fileId":9223372036854775807.0'.$wireTail,404,static fn(array $v):bool=>($v['error']??null)==='file_not_found');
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
// Control: the exact stored subject pair on the download route is accepted for an original and
// serves its exact bytes (a route that rejected every supplied filter would fail here).
$pairDownload=$t->requestImage($a,$ev1Url.'/download?subjectType='.rawurlencode((string)$ev1['subjectType'])
    .'&subjectId='.rawurlencode((string)$ev1['subjectId']));
$t->record('original download with its exact stored subject pair serves the exact bytes',
    $pairDownload['code']===200&&$pairDownload['body']===$bytes1,'HTTP '.$pairDownload['code']);
// The derivative control sends both of its own stored filter values, so the 409 is the refusal of a
// derivative, not an effect of a missing filter.
$derivativeDownload=$t->requestImage($a,$evApi.'/'.$derivative['evidenceId'].'/download?subjectType='
    .rawurlencode((string)$derivative['subjectType']).'&subjectId='.rawurlencode((string)$derivative['subjectId']));
$t->record('derivative reference is not downloadable as original content',
    $derivativeDownload['code']===409&&json_decode($derivativeDownload['body'],true)===['error'=>'evidence_unavailable']&&!str_contains($derivativeDownload['body'],$bytes1),'HTTP '.$derivativeDownload['code']);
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
// Overwrite only the fixture this test created: the ID must still match and the ETag is a write precondition.
$before=$t->davIdentity($a,$fileName);
$replace=$before['fileId']===$fileId
    ?$t->davPut($a,$fileName,$bytes2,null,false,$before['etag']):['code'=>0,'ocId'=>'','mtimeAccepted'=>false];
$t->record('file replaced through native Files',in_array($replace['code'],[201,204],true),'HTTP '.$replace['code']);
$t->check('replaced file makes the old evidence unavailable',$a,'GET',$ev1Url,null,200,
    static fn(array $v):bool=>$v['status']==='unavailable'&&$v['sha256']===$expectedHash
        &&$v['versionId']===$ev1['versionId']);
$stale=$t->requestImage($a,$ev1Url.'/download');
$t->record('changed version is not downloadable as the old evidence',$stale['code']===409&&json_decode($stale['body'],true)===['error'=>'evidence_unavailable']&&!str_contains($stale['body'],$bytes1)&&!str_contains($stale['body'],$bytes2),'HTTP '.$stale['code']);
$ev2=$t->check('new link records the new immutable version',$a,'POST',$evApi,$linkBody,201,
    static fn(array $v):bool=>$v['sha256']===hash('sha256',$bytes2)&&$v['versionId']!==$ev1['versionId']
        &&$v['status']==='available');
$beforeRestore=$t->davIdentity($a,$fileName);
$restore=$beforeRestore['fileId']===$fileId
    ?$t->davPut($a,$fileName,$bytes1,time()+120,false,$beforeRestore['etag']):['code'=>0,'ocId'=>'','mtimeAccepted'=>false];
// An explicit, distinct mtime keeps the restored version identity from repeating the first upload's
// (same-second writes would otherwise share mtime and ETag).
$t->record('original bytes restored as a later file version',in_array($restore['code'],[201,204],true)&&($restore['mtimeAccepted']??false)===true,'HTTP '.$restore['code'].' mtime '.(($restore['mtimeAccepted']??false)?'accepted':'not accepted'));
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
    &&json_decode($revoked['body'],true)===['error'=>'evidence_unavailable'],'HTTP '.$revoked['code']);
// A derivative of a revoked original is refused (the file still exists, so only the
// original's state can explain the 404); the active-original derivative above is the control.
$t->check('derivative of a revoked original is not found',$a,'POST',$evApi,
    $linkBody+['kind'=>'derivative','derivativeId'=>$ev3['evidenceId']],404);
$ev4=$t->check('link before deletion',$a,'POST',$evApi,$linkBody,201,
    static fn(array $v):bool=>$v['status']==='available'&&$v['evidenceId']!==$ev3['evidenceId']);
$t->check('relinking leaves the revoked reference revoked and redacted',$a,'GET',$ev3Url,null,200,
    static fn(array $v):bool=>$v['state']==='revoked'&&$v['status']==='unavailable'&&$redacted($v)
        &&$v['evidenceId']===$ev3['evidenceId']);
// The public link is revoked while the file still exists, so a lost DELETE response can still be
// verified through the path-scoped share listing during cleanup.
$linkUnshare=$t->unshare($a,$linkShare['id']);
$t->record('public link share revoked',$linkUnshare===200||($linkUnshare===404&&!$t->shareExists($a,(int)$linkShare['id'])),
    'unshare HTTP '.$linkUnshare);
// Bound to the recorded file ID and ETag (server-side If-Match), never to the name alone.
$deleteCode=$fileId>0?$t->davDeleteBound($a,$fileName,$fileId):-1;
if(in_array($deleteCode,[200,204],true)&&$fileId>0){
    $confirmedDeleted[$fileId]=true;
}
$t->record('synthetic file deleted through native Files',in_array($deleteCode,[200,204],true),'delete');
$t->check('deleted file makes evidence unavailable and redacted',$a,'GET',$evApi.'/'.$ev4['evidenceId'],null,200,
    static fn(array $v):bool=>$v['status']==='unavailable'&&$redacted($v)&&$v['state']==='active');
$gone=$t->requestImage($a,$evApi.'/'.$ev4['evidenceId'].'/download');
$t->record('deleted file is not downloadable',$gone['code']===409&&!str_contains($gone['body'],$bytes1)
    &&json_decode($gone['body'],true)===['error'=>'evidence_unavailable'],'HTTP '.$gone['code']);
$t->check('revoking after deletion stays possible',$a,'POST',$evApi.'/'.$ev4['evidenceId'].'/revoke',null,200,
    static fn(array $v):bool=>$v['state']==='revoked'&&$redacted($v));
// A client-set earlier mtime (X-OC-Mtime) is not a content change: the file stays linkable
// and readable with its exact bytes (control: the replaced/restored files above stay unavailable).
$bytes5='synthetic evidence earlier mtime '.$tag;
$attempted['earlier-'.$fileName]=true;
$putUnknown['earlier-'.$fileName]=true;
$old=$t->davPut($a,'earlier-'.$fileName,$bytes5,time()-86400*30,true);
if($old['code']===201||($old['code']>=400&&$old['code']<500&&$old['code']!==408&&$old['code']!==423)){
    unset($putUnknown['earlier-'.$fileName]);
}
// Ownership comes from the create-only PUT; native PROPFIND only confirms the path still resolves to it.
$oldPutOcId=$old['code']===201?$old['ocId']:'';
if($old['code']===201){
    $putCreated['earlier-'.$fileName]=true;
}
if($oldPutOcId!==''){
    $putOpaqueIds['earlier-'.$fileName]=$oldPutOcId;
}
$oldIdentity=$oldPutOcId!==''?$t->davIdentity($a,'earlier-'.$fileName):['fileId'=>0,'etag'=>'','ocId'=>''];
$oldPutId=$oldIdentity['ocId']===$oldPutOcId?$oldIdentity['fileId']:0;
if($oldPutId>0){
    $fixtureIds['earlier-'.$fileName]=$oldPutId;
}
$oldFileId=$oldPutId;
if($oldPutId<=0){
    echo 'FAIL earlier fixture identity not confirmed -> HTTP '.$old['code'].PHP_EOL;
    exit(1);
}
$t->record('file uploaded with an earlier client mtime',$old['code']===201&&$oldFileId>0
    &&$old['mtimeAccepted']===true,'HTTP '.$old['code'].' mtime '.($old['mtimeAccepted']?'accepted':'not accepted'));
$ev5=$t->check('earlier-mtime file links as available',$a,'POST',$evApi,
    ['fileId'=>$oldFileId,'subjectType'=>'commercial.invoice','subjectId'=>'earlier-'.$tag],201,
    static fn(array $v):bool=>$v['status']==='available'&&$v['sha256']===hash('sha256',$bytes5));
$t->check('earlier-mtime evidence stays available on read',$a,'GET',$evApi.'/'.$ev5['evidenceId'],null,200,
    static fn(array $v):bool=>$v['status']==='available');
$earlier=$t->requestImage($a,$evApi.'/'.$ev5['evidenceId'].'/download');
$t->record('earlier-mtime evidence downloads exact bytes',$earlier['code']===200&&$earlier['body']===$bytes5,'HTTP '.$earlier['code']);
// ---- Bulk preview and confirm (issue #201): stateless preview, revalidating confirm ----
$prevApi=$evApi.'/preview';
$confApi=$evApi.'/confirm';
$bulkSubject='bulk-'.$tag;
// Persisted references of a subject, counted through the authorized subject-scoped list (this
// suite is HTTP-only: it has no Nextcloud runtime to reach the database). The list includes
// active and revoked references of that workspace and subject, so any new row is counted.
$evCount=static function(string $subject) use ($t,$a,$evApi):int{
    $v=$t->check('count persisted references of '.$subject,$a,'GET',
        $evApi.'?subjectType=commercial.invoice&subjectId='.rawurlencode($subject),null,200,
        static fn(array $r):bool=>is_array($r['evidence']??null));
    return count($v['evidence']);
};
$countStart=$evCount($bulkSubject);
$t->record('the bulk subject starts with no persisted reference',$countStart===0,'count '.$countStart);
$noNames=static fn(string $json):bool=>!str_contains($json,$fileName)&&!str_contains($json,$bytes5)
    &&!str_contains($json,'"name"')&&!str_contains($json,'"path"')&&!str_contains($json,'"content"');
$prev=$t->check('preview classifies an exact explicit file ID as ok',$a,'POST',$prevApi,
    ['items'=>[['fileId'=>$oldFileId,'subjectType'=>'commercial.invoice','subjectId'=>$bulkSubject],
        ['fileId'=>$oldFileId+9000000,'subjectType'=>'commercial.invoice','subjectId'=>'missing-'.$tag]]],200,
    static fn(array $v):bool=>$v['summary']===['ok'=>1,'missing'=>1,'ambiguous'=>0,'unavailable'=>0]
        &&$v['entries'][0]['status']==='ok'&&$v['entries'][0]['sha256']===hash('sha256',$bytes5)
        &&$v['entries'][0]['expectedRevision']===$v['entries'][0]['versionId'].':'.$v['entries'][0]['sha256']
        &&$v['entries'][1]['status']==='missing'&&$v['entries'][1]['expectedRevision']===null
        &&is_string($v['workspaceRevision'])&&(int)$v['spaceId']===$evId&&$noNames(json_encode($v)));
$t->check('preview never resolves an ambiguous repeated file ID',$a,'POST',$prevApi,
    ['items'=>[['fileId'=>$oldFileId,'subjectType'=>'commercial.invoice','subjectId'=>'amb-a-'.$tag],
        ['fileId'=>$oldFileId,'subjectType'=>'commercial.invoice','subjectId'=>'amb-b-'.$tag]]],200,
    static fn(array $v):bool=>$v['summary']['ambiguous']===2&&$v['summary']['ok']===0
        &&$v['entries'][0]['sha256']===null&&$v['entries'][1]['expectedRevision']===null);
$t->record('preview persisted nothing for the bulk subject',$evCount($bulkSubject)===0,'count '.$evCount($bulkSubject));
$t->check('preview writes nothing: the bulk subject has no reference yet',$a,'GET',
    $evApi.'/'.$ev5['evidenceId'].'?subjectType=commercial.invoice&subjectId='.$bulkSubject,null,200,
    static fn(array $v):bool=>$v['status']==='unavailable');
$bPrev=$t->check('operator without native file access previews the file as missing',$b,'POST',$prevApi,
    ['items'=>[['fileId'=>$oldFileId,'subjectType'=>'commercial.invoice','subjectId'=>$bulkSubject]]],200,
    static fn(array $v):bool=>$v['summary']['missing']===1&&$v['entries'][0]['versionId']===null
        &&$v['entries'][0]['sha256']===null&&$noNames(json_encode($v)));
$t->check('a non-member of another workspace cannot preview there',$b,'POST',$otherApi.'/preview',
    ['items'=>[['fileId'=>$oldFileId,'subjectType'=>'commercial.invoice','subjectId'=>$bulkSubject]]],404,
    static fn(array $v):bool=>($v['error']??null)==='space_not_found');
$t->check('preview rejects an empty list',$a,'POST',$prevApi,['items'=>[]],422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_evidence_reference');
$t->check('preview rejects an unknown member',$a,'POST',$prevApi,
    ['items'=>[['fileId'=>$oldFileId,'subjectType'=>'commercial.invoice','subjectId'=>$bulkSubject,'name'=>'x']]],422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_evidence_reference');
$t->check('preview rejects a non-positive file ID',$a,'POST',$prevApi,
    ['items'=>[['fileId'=>0,'subjectType'=>'commercial.invoice','subjectId'=>$bulkSubject]]],422);
$t->check('malformed workspace cannot preview',$a,'POST','/evidence/v1/spaces/'.$evId.'abc/evidence/preview',
    ['items'=>[['fileId'=>$oldFileId,'subjectType'=>'commercial.invoice','subjectId'=>$bulkSubject]]],404,
    static fn(array $v):bool=>($v['error']??null)==='space_not_found');
// An object-valued items member plus a NUL-prefixed sibling key must be refused like the plain object.
$nulItem='{"fileId":'.$oldFileId.',"subjectType":"commercial.invoice","subjectId":'.json_encode((string)$bulkSubject).'}';
foreach (['preview'=>$prevApi,'confirm'=>$confApi] as $nulName=>$nulUrl) {
    // confirm requires a string workspaceRevision before the items are read, so it is supplied
    // here to reach the items-shape refusal (not the missing-revision invalid_request).
    $nulBody='{"workspaceRevision":'.json_encode((string)$prev['workspaceRevision'])
        .',"items":{"0":'.$nulItem.'},"\u0000k":1}';
    $nulRes=$t->requestWithContentType($a,'POST',$nulUrl,$nulBody,'application/json');
    $t->record($nulName.' refuses an object-valued items with a NUL sibling key',$nulRes['code']===422
        &&($nulRes['body']['error']??null)==='invalid_evidence_reference','HTTP '.$nulRes['code'],$nulRes['body']);
}
$entry=$prev['entries'][0];
// Bulk preview and confirm are JSON-only: form-encoded input cannot carry an exact integer fileId.
$formItems='items%5B0%5D%5BfileId%5D='.$oldFileId.'&items%5B0%5D%5BsubjectType%5D=commercial.invoice'
    .'&items%5B0%5D%5BsubjectId%5D='.rawurlencode((string)$bulkSubject);
$formPrev=$t->requestWithContentType($a,'POST',$prevApi,$formItems,'application/x-www-form-urlencoded');
$t->record('form-encoded preview is refused',$formPrev['code']===422
    &&($formPrev['body']['error']??null)==='invalid_evidence_reference','HTTP '.$formPrev['code'],$formPrev['body']);
$formConf=$t->requestWithContentType($a,'POST',$confApi,
    'workspaceRevision='.rawurlencode((string)$prev['workspaceRevision']).'&'.$formItems,
    'application/x-www-form-urlencoded');
$t->record('form-encoded confirm is refused and writes nothing',$formConf['code']===422
    &&($formConf['body']['error']??null)==='invalid_evidence_reference','HTTP '.$formConf['code'],$formConf['body']);
// The unsupported media type is refused before the revision comparison: a stale revision gives the same code.
$formStale=$t->requestWithContentType($a,'POST',$confApi,'workspaceRevision=wstale&'.$formItems,
    'application/x-www-form-urlencoded');
$t->record('form-encoded confirm with a stale revision gets the same refusal',$formStale['code']===422
    &&($formStale['body']['error']??null)==='invalid_evidence_reference','HTTP '.$formStale['code'],$formStale['body']);
$confirmItem=['fileId'=>$oldFileId,'subjectType'=>'commercial.invoice','subjectId'=>$bulkSubject,
    'expectedRevision'=>$entry['expectedRevision']];
$t->check('confirm refuses a stale workspace revision and writes nothing',$a,'POST',$confApi,
    ['workspaceRevision'=>'wstale','items'=>[$confirmItem]],409,
    static fn(array $v):bool=>($v['error']??null)==='evidence_stale_workspace');
$t->check('confirm refuses a changed expected revision and writes nothing',$a,'POST',$confApi,
    ['workspaceRevision'=>$prev['workspaceRevision'],
        'items'=>[['expectedRevision'=>$entry['versionId'].':'.str_repeat('0',64)]+$confirmItem]],409,
    static fn(array $v):bool=>($v['error']??null)==='evidence_stale_revision');
// The workspace token is scoped to the caller's role: B must present the token of B's own preview.
$t->check('a token issued to another actor is a stale workspace scope for B',$b,'POST',$confApi,
    ['workspaceRevision'=>$prev['workspaceRevision'],'items'=>[$confirmItem]],409,
    static fn(array $v):bool=>($v['error']??null)==='evidence_stale_workspace');
$t->check('confirm refuses an unreadable file',$b,'POST',$confApi,
    ['workspaceRevision'=>$bPrev['workspaceRevision'],'items'=>[$confirmItem]],404,
    static fn(array $v):bool=>($v['error']??null)==='file_not_found');
$t->check('confirm refuses a repeated file ID',$a,'POST',$confApi,
    ['workspaceRevision'=>$prev['workspaceRevision'],'items'=>[$confirmItem,$confirmItem]],422,
    static fn(array $v):bool=>($v['error']??null)==='evidence_ambiguous_selection');
$t->check('confirm requires the expected revision token',$a,'POST',$confApi,
    ['workspaceRevision'=>$prev['workspaceRevision'],'items'=>[array_diff_key($confirmItem,['expectedRevision'=>1])]],422);
$t->record('refused confirmations persisted nothing for the bulk subject',$evCount($bulkSubject)===0,'count '.$evCount($bulkSubject));
// Exact integral JSON file IDs (7.0, 7e0) are the integer they denote; inexact or non-integral
// literals are rejected and nothing is linked for a rejected batch.
$rawItems=static fn(string $literal,string $extra=''):string=>'{'.$extra.'"items":[{"fileId":'.$literal
    .',"subjectType":"commercial.invoice","subjectId":"'.$bulkSubject.'"}]}';
$floatOk=$t->requestWithContentType($a,'POST',$prevApi,$rawItems($oldFileId.'.0'),'application/json');
$t->record('preview accepts an exact integral literal like an integer',
    $floatOk['code']===200&&($floatOk['body']['entries'][0]['status']??'')==='ok'
        &&($floatOk['body']['entries'][0]['fileId']??0)===$oldFileId,'HTTP '.$floatOk['code']);
$expOk=$t->requestWithContentType($a,'POST',$prevApi,$rawItems($oldFileId.'e0'),'application/json');
$t->record('preview accepts an exponent form of the exact ID',
    $expOk['code']===200&&($expOk['body']['entries'][0]['fileId']??0)===$oldFileId,'HTTP '.$expOk['code']);
foreach(['7.5','7.00000000000000001','1e400','0.0'] as $badLiteral){
    $badFloat=$t->requestWithContentType($a,'POST',$prevApi,$rawItems($badLiteral),'application/json');
    $t->record('preview rejects the inexact literal '.$badLiteral,
        $badFloat['code']===422&&($badFloat['body']['error']??'')==='invalid_evidence_reference','HTTP '.$badFloat['code']);
}
$floatConfirm=$t->requestWithContentType($a,'POST',$confApi,
    '{"workspaceRevision":"'.$prev['workspaceRevision'].'","items":[{"fileId":7.5,"subjectType":"commercial.invoice","subjectId":"'
    .$bulkSubject.'","expectedRevision":"'.$entry['expectedRevision'].'"}]}','application/json');
$t->record('confirm rejects a non-integral file ID literal',
    $floatConfirm['code']===422&&($floatConfirm['body']['error']??'')==='invalid_evidence_reference','HTTP '.$floatConfirm['code']);
// The contract is a JSON array: an object member is refused, the same item in an array still previews.
$objItems=$t->requestWithContentType($a,'POST',$prevApi,
    '{"items":{"0":{"fileId":'.$oldFileId.',"subjectType":"commercial.invoice","subjectId":"'.$bulkSubject.'"}}}','application/json');
$t->record('preview rejects an object items member',
    $objItems['code']===422&&($objItems['body']['error']??'')==='invalid_evidence_reference','HTTP '.$objItems['code']);
$objConfirm=$t->requestWithContentType($a,'POST',$confApi,
    '{"workspaceRevision":"'.$prev['workspaceRevision'].'","items":{"0":{"fileId":'.$oldFileId
    .',"subjectType":"commercial.invoice","subjectId":"'.$bulkSubject.'","expectedRevision":"'.$entry['expectedRevision'].'"}}}','application/json');
$t->record('confirm rejects an object items member',
    $objConfirm['code']===422&&($objConfirm['body']['error']??'')==='invalid_evidence_reference','HTTP '.$objConfirm['code']);
$t->record('rejected batches persisted nothing',$evCount($bulkSubject)===0,'count '.$evCount($bulkSubject));
$t->check('nothing was linked by the refused confirmations',$a,'GET',
    $evApi.'/'.$ev5['evidenceId'].'?subjectType=commercial.invoice&subjectId='.$bulkSubject,null,200,
    static fn(array $v):bool=>$v['status']==='unavailable');
$t->check('confirm links exactly the accepted pair through link()',$a,'POST',$confApi,
    ['workspaceRevision'=>$prev['workspaceRevision'],'items'=>[$confirmItem]],200,
    static fn(array $v):bool=>count($v['results'])===1&&$v['results'][0]['result']==='linked'
        &&$v['results'][0]['evidence']['sha256']===hash('sha256',$bytes5)
        &&$v['results'][0]['evidence']['subjectId']===$bulkSubject
        &&$v['results'][0]['evidence']['versionId']===$entry['versionId']);
$t->record('the accepted confirm persisted exactly one reference',$evCount($bulkSubject)===1,'count '.$evCount($bulkSubject));
// A retried identical confirm is idempotent: the committed reference is returned, never duplicated.
$retry=$t->check('retrying the identical confirm links nothing twice',$a,'POST',$confApi,
    ['workspaceRevision'=>$prev['workspaceRevision'],'items'=>[$confirmItem]],200,
    static fn(array $v):bool=>count($v['results'])===1&&$v['results'][0]['result']==='linked'
        &&$v['results'][0]['evidence']['sha256']===hash('sha256',$bytes5));
$t->record('the retry kept a single active reference',$evCount($bulkSubject)===1,'count '.$evCount($bulkSubject));
// The replay is a committed-read idempotency: the same reference ID comes back, never a second
// active original and never a refusal for a pair that is already committed.
$replayList=$t->check('the replayed confirm returns the committed reference ID',$a,'GET',
    $evApi.'?subjectType=commercial.invoice&subjectId='.rawurlencode($bulkSubject),null,200,
    static fn(array $v):bool=>count($v['evidence'])===1);
$t->record('the retry returned the same reference ID as the committed original',
    ($retry['results'][0]['evidence']['evidenceId']??null)===($replayList['evidence'][0]['evidenceId']??0),
    'retry '.json_encode($retry['results'][0]['evidence']['evidenceId']??null));
// A different subject for the same approved file still creates its own link.
$otherSubject='bulk-other-'.$tag;
$t->check('a different subject still links the approved file',$a,'POST',$confApi,
    ['workspaceRevision'=>$prev['workspaceRevision'],'items'=>[['subjectId'=>$otherSubject]+$confirmItem]],200,
    static fn(array $v):bool=>$v['results'][0]['result']==='linked');
$t->record('the other subject has its own single reference',$evCount($otherSubject)===1,'count '.$evCount($otherSubject));
// The subject-scoped list returns only the references of that workspace and subject.
$listed=$t->check('list returns only the references of the subject',$a,'GET',
    $evApi.'?subjectType=commercial.invoice&subjectId='.$bulkSubject,null,200,
    static fn(array $v):bool=>count($v['evidence'])===1&&$v['evidence'][0]['subjectId']===$bulkSubject
        &&$v['evidence'][0]['sha256']===hash('sha256',$bytes5));
$t->check('list requires both subject filters',$a,'GET',$evApi.'?subjectType=commercial.invoice',null,422);
$t->check('list is not available across workspaces',$b,'GET',
    $otherApi.'?subjectType=commercial.invoice&subjectId='.$bulkSubject,null,404);
$t->check('list reveals no file data to an actor without native file access',$b,'GET',
    $evApi.'?subjectType=commercial.invoice&subjectId='.$bulkSubject,null,200,
    static fn(array $v):bool=>count($v['evidence'])===1&&!isset($v['evidence'][0]['sha256'])
        &&!isset($v['evidence'][0]['fileId'])&&$noNames(json_encode($v)));
// The list is a cheap, unverified, newest-first page: no content hashing, a cursor shape, and a
// strict page-size validation. The exact status stays with the single-reference read.
$t->check('list entries are unverified stored metadata with a page cursor',$a,'GET',
    $evApi.'?subjectType=commercial.invoice&subjectId='.rawurlencode($bulkSubject).'&limit=1',null,200,
    static fn(array $v):bool=>count($v['evidence'])===1&&$v['evidence'][0]['status']==='unverified'
        &&$v['hasMore']===false&&$v['nextCursor']===null
        &&$v['evidence'][0]['sha256']===hash('sha256',$bytes5));
$t->check('list rejects a page size above 50',$a,'GET',
    $evApi.'?subjectType=commercial.invoice&subjectId='.rawurlencode($bulkSubject).'&limit=51',null,422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_evidence_reference');
$t->check('list rejects a non-numeric cursor',$a,'GET',
    $evApi.'?subjectType=commercial.invoice&subjectId='.rawurlencode($bulkSubject).'&beforeId=abc',null,422);
$t->check('an explicit read still reports the exact status',$a,'GET',
    $evApi.'/'.$listed['evidence'][0]['evidenceId'],null,200,
    static fn(array $v):bool=>$v['status']==='available');
// Subject tokens are case-sensitive: a case variant is a distinct record, never reused or listed.
$variantSubject='Bulk-'.$tag;
$variantItem=['subjectId'=>$variantSubject]+$confirmItem;
$t->check('a case-variant subject links as its own reference',$a,'POST',$confApi,
    ['workspaceRevision'=>$prev['workspaceRevision'],'items'=>[$variantItem]],200,
    static fn(array $v):bool=>$v['results'][0]['result']==='linked'
        &&$v['results'][0]['evidence']['subjectId']===$variantSubject);
$t->record('the case variant has exactly its own reference',$evCount($variantSubject)===1,'count '.$evCount($variantSubject));
$t->record('the original subject list did not gain the case variant',$evCount($bulkSubject)===1,'count '.$evCount($bulkSubject));
$t->check('retrying the case variant stays idempotent',$a,'POST',$confApi,
    ['workspaceRevision'=>$prev['workspaceRevision'],'items'=>[$variantItem]],200,
    static fn(array $v):bool=>$v['results'][0]['result']==='linked');
$t->record('the case-variant retry kept one reference',$evCount($variantSubject)===1,'count '.$evCount($variantSubject));
// The workspace revision of a JSON confirm comes from the body only, never from the query.
$noBodyRevision=$t->requestWithContentType($a,'POST',$confApi.'?workspaceRevision='.rawurlencode($prev['workspaceRevision']),
    '{"items":[{"fileId":'.$oldFileId.',"subjectType":"commercial.invoice","subjectId":"nobody-'.$tag
    .'","expectedRevision":"'.$entry['expectedRevision'].'"}]}','application/json');
$t->record('a JSON confirm without a body revision is refused despite a query revision',
    $noBodyRevision['code']===422&&($noBodyRevision['body']['error']??'')==='invalid_request','HTTP '.$noBodyRevision['code']);
$t->record('the refused confirm persisted nothing',$evCount('nobody-'.$tag)===0,'count '.$evCount('nobody-'.$tag));
// The items list is body-authoritative too: a query-string list never fills a JSON body that omits it.
$queryItems=http_build_query(['items'=>[['fileId'=>$oldFileId,'subjectType'=>'commercial.invoice',
    'subjectId'=>'qitems-'.$tag,'expectedRevision'=>$entry['expectedRevision']]]]);
$noBodyItems=$t->requestWithContentType($a,'POST',$confApi.'?'.$queryItems,
    '{"workspaceRevision":"'.$prev['workspaceRevision'].'"}','application/json');
$t->record('a JSON confirm without body items is refused despite query items',
    $noBodyItems['code']===422&&($noBodyItems['body']['error']??'')==='invalid_evidence_reference','HTTP '.$noBodyItems['code']);
$t->record('the confirm with query-only items persisted nothing',$evCount('qitems-'.$tag)===0,'count '.$evCount('qitems-'.$tag));
$noBodyPreview=$t->requestWithContentType($a,'POST',$prevApi.'?'
    .http_build_query(['items'=>[['fileId'=>$oldFileId,'subjectType'=>'commercial.invoice','subjectId'=>'qitems-'.$tag]]]),
    '{}','application/json');
$t->record('a JSON preview without body items is refused despite query items',
    $noBodyPreview['code']===422&&($noBodyPreview['body']['error']??'')==='invalid_evidence_reference','HTTP '.$noBodyPreview['code']);
// Paging comes from the raw query only: a JSON body on a GET never supplies or moves it.
$bodyPaging=$t->requestWithContentType($a,'GET',
    $evApi.'?subjectType=commercial.invoice&subjectId='.rawurlencode($bulkSubject),
    '{"beforeId":1,"limit":0}','application/json');
$t->record('a GET body cannot move the cursor or change the page size',
    $bodyPaging['code']===200&&count($bodyPaging['body']['evidence']??[])===1,'HTTP '.$bodyPaging['code']);
$t->check('a query page size of zero is still refused',$a,'GET',
    $evApi.'?subjectType=commercial.invoice&subjectId='.rawurlencode($bulkSubject).'&limit=0',null,422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_evidence_reference');
// Preview and confirm share one validity decision on the original body: a leading zero is
// invalid JSON and is never made valid by the exact-integral rewriting of 7.0 or 7e0.
// Preview takes only `items`; confirm adds its own members. Each pair differs only by the zero,
// and the zero-free bodies are the controls proving the zero is the sole cause of the refusal.
$zeroItem=static fn(string $fileLiteral):string=>'{"fileId":'.$fileLiteral
    .',"subjectType":"commercial.invoice","subjectId":"zero-'.$tag.'"';
$zeroPreviewBody=static fn(string $fileLiteral):string=>'{"items":['.$zeroItem($fileLiteral).'}]}';
$zeroConfirmBody=static fn(string $fileLiteral):string=>'{"workspaceRevision":"'.$prev['workspaceRevision']
    .'","items":['.$zeroItem($fileLiteral).',"expectedRevision":"'.$entry['expectedRevision'].'"}]}';
$zeroPreviewControl=$t->requestWithContentType($a,'POST',$prevApi,$zeroPreviewBody((string)$oldFileId),'application/json');
$zeroPreview=$t->requestWithContentType($a,'POST',$prevApi,$zeroPreviewBody('0'.$oldFileId.'.0'),'application/json');
$t->record('preview accepts the zero-free body and refuses only the leading-zero fileId literal',
    $zeroPreviewControl['code']===200&&$zeroPreview['code']===422,
    'HTTP '.$zeroPreviewControl['code'].'/'.$zeroPreview['code']);
$zeroConfirm=$t->requestWithContentType($a,'POST',$confApi,$zeroConfirmBody('0'.$oldFileId.'.0'),'application/json');
$t->record('confirm refuses the leading-zero fileId literal',$zeroConfirm['code']===422,
    'HTTP '.$zeroConfirm['code']);
$t->record('the refused leading-zero confirm persisted nothing',$evCount('zero-'.$tag)===0,'count '.$evCount('zero-'.$tag));
$zeroConfirmControl=$t->requestWithContentType($a,'POST',$confApi,$zeroConfirmBody((string)$oldFileId),'application/json');
$t->record('the same confirm body without the zero is otherwise valid',
    $zeroConfirmControl['code']===200,'HTTP '.$zeroConfirmControl['code']);
// Replay limit: an identical confirmation repeated after the file changed fails the current
// preflight (409) before any idempotent reuse; the original link stays listed, and the redacted
// or full view never carries a hash the actor may no longer see. The unchanged replay above is the control.
// The overwrite is conditional: the path must still name the fixture and the observed ETag is required.
$changeIdentity=$t->davIdentity($a,'earlier-'.$fileName);
$sameFixture=$changeIdentity['fileId']===$oldFileId&&$changeIdentity['etag']!=='';
$t->record('the confirmed fixture path still names the linked file',$sameFixture,
    'file '.$changeIdentity['fileId'].' expected '.$oldFileId);
$changed=$sameFixture
    ?$t->davPut($a,'earlier-'.$fileName,'synthetic changed after confirm '.$tag,time(),false,$changeIdentity['etag'])
    :['code'=>0];
$t->record('the confirmed file was modified through native Files',in_array($changed['code'],[200,201,204],true),
    'HTTP '.$changed['code']);
$t->check('an identical replay after a file change is refused as stale',$a,'POST',$confApi,
    ['workspaceRevision'=>$prev['workspaceRevision'],'items'=>[$confirmItem]],409,
    static fn(array $v):bool=>($v['error']??null)==='evidence_stale_revision');
$t->record('the stale replay kept the original link listed once',$evCount($bulkSubject)===1,'count '.$evCount($bulkSubject));
$t->check('the original link keeps its historical hash after the change',$a,'GET',
    $evApi.'?subjectType=commercial.invoice&subjectId='.rawurlencode($bulkSubject),null,200,
    static fn(array $v):bool=>count($v['evidence'])===1&&isset($v['evidence'][0]['sha256'])&&$v['evidence'][0]['sha256']===hash('sha256',$bytes5));
// Evidence is additive: financial records created before it remain intact and readable.
$t->check('pre-existing financial records are untouched by evidence',$a,'GET',$base.'/companies',null,200,
    static fn(array $v):bool=>count($v['companies']??[])===1&&(int)$v['companies'][0]['id']===$id);
// Cleanup first, so a failed fixture removal is reported before (and instead of) the success marker.
$cleanup();
$t->finish();
