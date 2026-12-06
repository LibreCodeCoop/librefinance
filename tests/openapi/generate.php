<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Explicit, reviewable OpenAPI documentation compiled from every actual
 * Nextcloud controller route attribute. A write route without a request
 * contract breaks this generator. --check detects stale committed JSON.
 *
 * Limit: response object schemas are structural at this development stage.
 * Use the real HTTP/Behat tests for response and denial contract evidence.
 */
// Generate core OpenAPI from core controllers without optional apps.
$core = (string)(getenv('LF_OPENAPI_CORE') ?: dirname(__DIR__, 2));
$project = dirname($core);
$includeExtensions = in_array('--check-extensions', $argv, true);
$apps = $includeExtensions ? ['librefinance', 'librefinance_nfse'] : ['librefinance'];
$info = simplexml_load_file($core . '/appinfo/info.xml');
if ($info === false || (string)$info->id !== 'librefinance'
    || trim((string)$info->version) === '') {
    throw new RuntimeException('Invalid LibreFinance application manifest');
}
$appVersion = (string)$info->version;
// Single source of truth for contact country codes: CompanyService::COUNTRIES (private; read from source, not copied).
$companySource = file_get_contents($core . '/lib/Service/CompanyService.php');
if ($companySource === false
    || preg_match("/const COUNTRIES = '([A-Z ]+)';/", $companySource, $countryMatch) !== 1) {
    throw new RuntimeException('CompanyService country allowlist not found');
}
$contactCountries = explode(' ', $countryMatch[1]);
$appRoots = [
    'librefinance' => $core,
    'librefinance_nfse' => (string)(getenv('LF_OPENAPI_NFSE') ?: $project . '/librefinance_nfse'),
];

/**
 * Format: field:type! (required), ? optional; types s/i/b/date/array/object.
 * Each spec describes the controller JSON contract, NOT Akaunting's database.
 */
$writeForms = [
     'librefinance:space#create' => 'name:s!,kind:s!,currency:s!,color:s',
     'librefinance:space#rename' => 'name:s!,color:s',
    'librefinance:saasPolicy#write' => 'valueJson:s!,expectedRevision:i!',
    'librefinance:saasPolicy#writeEnvironment' => 'valueJson:s!,expectedRevision:i!',
    'librefinance:saasPolicy#writeWorkspace' => 'valueJson:s!,expectedRevision:i!',
    'librefinance:saasPolicy#writeUser' => 'valueJson:s!,expectedRevision:i!',
    'librefinance:saasExternalInvitation#create' => 'recipientUid:s!,role:s!,expiresAt:i!,expectedRevision:i',
    'librefinance:saasExternalInvitation#accept' => 'expectedRevision:i!',
    'librefinance:environment#enable' => 'enabled:b!',
    'librefinance:environment#recoverGroup' => 'reasonCode:s!',
    'librefinance:saasWorkspace#create' => 'name:s!,ownerUid:s!,idempotencyKey:s!,kind:s,currency:s,color:s,legalName:s,companyCountry:s,companyTaxId:s',
    'librefinance:governance#configure' => 'managed:b!',
    'librefinance:governance#provision' => 'name:s!,kind:s!,gid:s!,currency:s',
    'librefinance:governance#bind' => 'gid:s!',
    'librefinance:governance#grantDelegate' => 'uid:s!',
    'librefinance:space#share' => 'uid:s!,role:s!,expectedRevision:i',
    'librefinance:space#shareGroup' => 'gid:s!,role:s!',
    'librefinance:account#create' => 'code:s!,name:s!,class:s!,isBank:b,bankDetails:object',
    'librefinance:companyLogo#upload' => 'imageBase64:s!',
    'librefinance:bankAccountLogo#upload' => 'imageBase64:s!',
    'librefinance:evidence#link' => 'fileId:i!,subjectType:s!,subjectId:s!,kind:s,derivativeId:s',
    'librefinance:rateHistory#record' => 'sourceCurrency:s!,targetCurrency:s!,rate:s!,effectiveOn:date!,sourceType:s!,sourceRef:s!',
    'librefinance:fiscalPeriod#createYear' => 'key:s!,label:s!,startsOn:date!,endsOn:date!',
    'librefinance:fiscalPeriod#updateYear' => 'label:s!,startsOn:date!,endsOn:date!,expectedRevision:i!',
    'librefinance:fiscalPeriod#prepareYear' => 'expectedRevision:i!',
    'librefinance:fiscalPeriod#reopenYear' => 'expectedRevision:i!',
    'librefinance:fiscalPeriod#createPeriod' => 'key:s!,label:s!,startsOn:date!,endsOn:date!,expectedRevision:i!',
    'librefinance:fiscalPeriod#updatePeriod' => 'label:s!,startsOn:date!,endsOn:date!,expectedRevision:i!',
    'librefinance:paymentMethod#create' => 'name:s!,kind:s!,bankAccountId:i',
    'librefinance:paymentMethod#update' => 'name:s!,bankAccountId:i,active:b',
    'librefinance:account#update' => 'name:s!,active:b,bankDetails:object',
    'librefinance:category#create' => 'code:s!,name:s!,kind:s!,parentId:i,accountId:i,color:s',
    'librefinance:category#update' => 'name:s!,color:s!,active:b',
    'librefinance:dimension#create' => 'code:s!,label:s!,spaceId:i',
    'librefinance:dimension#createValue' => 'code:s!,label:s!,parentId:nsid,effectiveFrom:ns,effectiveTo:ns',
    'librefinance:dimension#revise' => 'label:s!,expectedRevision:i!,parentId:nsid',
    'librefinance:dimension#archive' => 'archived:b!,expectedRevision:i!',
    'librefinance:dimension#archiveDefinition' => 'archived:b!,expectedRevision:i!',
     'librefinance:company#create' => 'legalName:s!,country:s!,taxId:s,tradeName:s,municipalRegistration:s,stateRegistration:s,customFields:object,profile:object',
     'librefinance:company#update' => 'legalName:s!,country:s!,taxId:s,tradeName:s,municipalRegistration:s,stateRegistration:s,active:b,customFields:object,profile:object',
    'librefinance:customField#create' => 'key:s!,label:s!,type:s!,required:b,options:array,visible:b,apiVisible:b,help:s,sortOrder:i,columnSpan:i',
    'librefinance:customField#createForEntity' => 'key:s!,label:s!,type:s!,required:b,options:array,visible:b,apiVisible:b,help:s,sortOrder:i,columnSpan:i',
    'librefinance:customField#updateForEntity' => 'label:s!,required:b,active:b,visible:b,apiVisible:b,help:s,sortOrder:i,columnSpan:i',
    'librefinance:customField#update' => 'label:s!,required:b,active:b,visible:b,apiVisible:b,help:s,sortOrder:i,columnSpan:i',
    'librefinance:savedReport#create' => 'name:s!,kind:s!,from:date,through:date!,columns:array,accountClass:s',
    'librefinance:savedReport#update' => 'name:s!,kind:s!,from:date,through:date!,columns:array,accountClass:s',
    'librefinance:contact#create' => 'name:s!,kind:s!,email:s,taxId:s,customFields:object,profile:contactProfile',
    'librefinance:contact#update' => 'name:s,kind:s,email:s,taxId:s,active:b,customFields:object,profile:contactProfile',
    'librefinance:item#create' => 'sku:s!,name:s!,kind:s!,unitPriceMinor:i!,description:s,customFields:object,unitCode:ns,unitLabel:ns,salePriceMinor:ni,purchasePriceMinor:ni',
    'librefinance:item#update' => 'name:s!,kind:s!,sku:s!,unitPriceMinor:i!,description:s,active:b,customFields:object,unitCode:ns,unitLabel:ns,salePriceMinor:ni,purchasePriceMinor:ni',
    'librefinance:dashboardLayout#save' => 'widgets:array!',
    'librefinance:module#toggle' => 'enabled:b!',
    'librefinance:journal#create' =>
        'debitId:i!,creditId:i!,amountMinor:i!,date:date!,memo:s!,externalKey:s!,categoryId:i,customFields:object,notesMarkdown:s,paymentMethodId:i',
    'librefinance:ai#analyze' => 'from:date!,through:date!,consent:b!,previewHash:s!',
    'librefinance:mcp#handle' => 'jsonrpc:s!,id:sid,method:s!,params:object',
    'librefinance:obligation#create' =>
        'kind:s!,description:s!,amountMinor:i!,issuedOn:date!,dueOn:date!,reference:s,contactId:i',
    'librefinance:obligation#settle' =>
        'amountMinor:i!,paidOn:date!,operationKey:s!,note:s',
    'librefinance:banking#import' => 'bankAccountId:i!,format:s,csv:s,ofx:s,previewHash:s',
    'librefinance:banking#previewImport' => 'bankAccountId:i!,format:s,csv:s,ofx:s',
    'librefinance:banking#match' => 'journalId:i!',
    'librefinance:tax#create' =>
        'code:s!,label:s!,country:s!,region:s,kind:s!,rateBps:i!,inclusive:b!,validFrom:date!,validThrough:date,sourceRef:s!',
    'librefinance:invoice#create' =>
        'number:s!,kind:s!,contactId:i!,issueOn:date!,dueOn:date!,country:s!,region:ns,lines:array!,customFields:object',
    'librefinance:invoice#update' =>
        'expectedVersion:i!,contactId:i!,issueOn:date!,dueOn:date!,country:s!,region:ns,lines:array!,customFields:object',
    'librefinance:paymentWorkflow#invoice' =>
        'bankAccountId:i!,counterAccountId:i!,amountMinor:i!,paidOn:date!,operationKey:s!',
    'librefinance:paymentWorkflow#obligation' =>
        'bankAccountId:i!,counterAccountId:i!,amountMinor:i!,paidOn:date!,operationKey:s!',
    'librefinance:paymentWorkflow#existing' =>
        'bankAccountId:i!,journalId:i!,amountMinor:i!,paidOn:date!,operationKey:s!',
    'librefinance:invoice#issue' => 'expectedVersion:i',
    'librefinance:invoice#allocate' =>
        'journalId:i!,bankAccountId:i!,amountMinor:i!',
    'librefinance:invoice#recordOriginIdentity' =>
        'sourceNamespace:s!,sourceCompany:s!,resource:s!,sourceRecordId:s!',
    'librefinance_nfse:draft#create' =>
        'operationKey:s!,issuerCnpj:s!,municipalityCode:s!,competence:date!,serviceCode:s!,description:s!,amountMinor:i!,companyId:i',
    'librefinance:import#preview' => 'exportJson:s!',
    'librefinance:import#apply' => 'exportJson:s!,previewHash:s!,confirmed:b!',
    'librefinance:movement#preview' => 'exportJson:s!',
    'librefinance:movement#apply' => 'exportJson:s!,previewHash:s!,confirmed:b!',
    'librefinance:transfer#preview' => 'exportJson:s!',
    'librefinance:transfer#apply' => 'exportJson:s!,previewHash:s!,confirmed:b!',
    'librefinance:inventory#preview' => 'inventoryJson:s!',
];
$noBody = [
    'librefinance:environment#provision',
    'librefinance:governance#archive',
    'librefinance:governance#restore',
    'librefinance:space#archive',
    'librefinance:space#restore',
    'librefinance:dashboardLayout#reset',
    'librefinance:account#delete',
    'librefinance:companyLogo#delete',
    'librefinance:evidence#revoke',
    'librefinance:bankAccountLogo#delete',
    'librefinance:paymentMethod#delete',
    'librefinance:savedReport#deletePermanently',
    'librefinance:journal#reverse',
    'librefinance:obligation#cancel',
];
$query = [
    'librefinance:saasWorkspace#index' => 'afterId:i',
    'librefinance:space#unshare' => 'expectedRevision:i',
    'librefinance:saasPolicy#clear' => 'expectedRevision:i!',
    'librefinance:saasPolicy#clearEnvironment' => 'expectedRevision:i!',
    'librefinance:saasPolicy#clearWorkspace' => 'expectedRevision:i!',
    'librefinance:saasPolicy#clearUser' => 'expectedRevision:i!',
    'librefinance:saasExternalInvitation#revoke' => 'expectedRevision:i!',
    'librefinance:saasExternalInvitation#index' => 'afterId:i',
    'librefinance:saasExternalInvitation#inbox' => 'afterId:i',
    'librefinance:saasExternalInvitation#history' => 'afterId:i',
    'librefinance:saasPolicyAudit#instance' => 'beforeId:i',
    'librefinance:saasPolicyAudit#environment' => 'beforeId:i',
    'librefinance:saasPolicyAudit#workspace' => 'beforeId:i',
    'librefinance:saasPolicyAudit#user' => 'beforeId:i',
    'librefinance:evidence#read' => 'subjectType:s,subjectId:s',
    'librefinance:evidence#download' => 'subjectType:s,subjectId:s',
    'librefinance:governance#groups' => 'search:s,offset:i',
    'librefinance:environment#adminGroups' => 'search:s,offset:i',
    'librefinance:environment#audit' => 'beforeId:i',
    'librefinance:import#coverage' => 'sourceCompanyId:s!,sourceSystem:s',
    'librefinance:import#accounts' => 'sourceCompanyId:s!,sourceSystem:s,afterId:i',
    'librefinance:movement#coverage' => 'sourceCompanyId:s!,sourceSystem:s',
    'librefinance:movement#reconciliation' => 'sourceCompanyId:s!,sourceSystem:s,afterId:i',
    'librefinance:transfer#coverage' => 'sourceCompanyId:s!,sourceSystem:s',
    'librefinance:banking#transfers' => 'afterId:i',
    'librefinance:search#index' => 'query:s!,type:s',
    'librefinance:journal#index' => 'beforeId:i',
    'librefinance:activity#index' => 'cursor:s,direction:s,state:s,accountId:i,search:s,from:date,through:date',
    'librefinance:ai#preview' => 'from:date!,through:date!',
    'librefinance:category#index' => 'afterId:i',
    'librefinance:dimension#index' => 'afterId:i',
    'librefinance:dimension#values' => 'afterId:i,includeArchived:b',
    'librefinance:dimension#resolve' => 'forNewFact:b,onDate:date',
    'librefinance:company#index' => 'afterId:i',
    'librefinance:paymentMethod#index' => 'afterId:i',
    'librefinance:fiscalPeriod#index' => 'afterId:i',
    'librefinance:fiscalPeriod#lookup' => 'date:date!',
    'librefinance:fiscalPeriod#deleteYear' => 'expectedRevision:i!',
    'librefinance:fiscalPeriod#deletePeriod' => 'expectedRevision:i!',
    'librefinance:rateHistory#index' => 'afterId:i,sourceCurrency:s,targetCurrency:s,asOf:date,sourceType:s',
    'librefinance:rateHistory#preview' => 'sourceMinor:s!,sourceCurrency:s,targetCurrency:s,asOf:date,sourceType:s',
    'librefinance:contact#index' => 'afterId:i,search:s',
    'librefinance:item#index' => 'afterId:i',
    'librefinance:report#profitLoss' => 'from:date!,through:date!',
    'librefinance:report#trialBalance' => 'through:date!,afterId:i,accountClass:s',
    'librefinance:report#cashFlow' => 'from:date!,through:date!,bankAccountId:i',
    'librefinance:report#generalLedger' => 'accountId:i!,from:date!,through:date!,snapshot:s,afterDate:date,afterId:i',
    'librefinance:report#generalLedgerExport' => 'accountId:i!,from:date!,through:date!,snapshot:s!,afterDate:date,afterId:i',
    'librefinance:savedReport#index' => 'afterId:i',
    'librefinance:obligation#index' => 'afterId:i,status:s,kind:s,dueRange:s,search:s,sortBy:s,sortDirection:s,referenceDate:s',
    'librefinance:obligation#recurrencePreview' => 'count:i!,stepMonths:i!,endOfMonth:s!',
    'librefinance:obligation#settlements' => 'afterId:i',
    'librefinance:banking#index' => 'bankAccountId:i,status:s,afterId:i,from:date,through:date',
    'librefinance:reconciliation#candidates' => 'windowDays:i,afterId:i',
    'librefinance:tax#index' => 'afterId:i',
    'librefinance:invoice#remove' => 'expectedVersion:i!',
    'librefinance:invoice#index' => 'afterId:i,kind:s,status:s,issueFrom:date,issueThrough:date',
    'librefinance:invoice#duplicateCandidates' => 'invoiceId:i,kind:s,contactId:i,reference:s,issueOn:date,totalMinor:s,afterId:i,sourceNamespace:s,sourceCompany:s,resource:s,sourceRecordId:s',
    'librefinance:invoice#originIdentities' => 'sourceNamespace:s!,sourceCompany:s!,resource:s!,sourceRecordId:s!',
    'librefinance_nfse:draft#index' => 'afterId:i',
];
$descriptions = [
    'librefinance:dimension#index' => 'Bounded keyset list of organizational dimension definitions (project, cost center, department, funding source, purpose). Requires categories.read; a definition grants no access to records.',
    'librefinance:dimension#create' => 'Requires categories.manage. Creates a scoped definition with a stable ID and case-insensitively unique stable code; code and ID never change.',
    'librefinance:dimension#values' => 'Bounded keyset lookup of one definition\'s values with stable string IDs and display labels. Archived values are omitted unless includeArchived is true. Requires categories.read.',
    'librefinance:dimension#createValue' => 'Requires categories.manage. Creates a value with optional parent and inclusive effective dates; rejects cycles, duplicate stable codes, archived parents and parents of another definition or workspace.',
    'librefinance:dimension#resolve' => 'Typed lookup/validation contract for postings, reports and migration. Without forNewFact any existing value resolves, so historical facts stay valid. With forNewFact (requires categories.use) archived, archived-ancestor or ineffective (onDate) values are rejected. Persists nothing; no allocations.',
    'librefinance:dimension#revise' => 'Requires categories.manage. Revision-guarded relabel (label is required) with an optional reparent; the stable ID and code never change and no value can be deleted. Omitting parentId keeps the current parent; moving a value to the top level requires an explicit null parentId in the JSON body. Stale revision returns 409.',
    'librefinance:dimension#archiveDefinition' => 'Requires categories.manage. Revision-guarded archive or restore of a definition; it is never deleted and its values stay resolvable for referenced facts, but values cannot be added or changed and forNewFact validation is rejected (dimension_definition_archived) until restored.',
    'librefinance:dimension#archive' => 'Requires categories.manage. Revision-guarded archive or restore; archived values remain resolvable for referenced historical facts.',
    'librefinance:rateHistory#index' => 'Read-only scoped rate history. For dated selection supply sourceCurrency, targetCurrency and asOf together; optional sourceType. Returns all eligible immutable candidates in ID cursor order, never chooses a rate.',
    'librefinance:rateHistory#preview' => 'Read-only conversion using one explicit workspace rate snapshot and stored precisions; optional sourceCurrency, targetCurrency, asOf and sourceType apply the same eligibility predicate as history. A nonqualifying snapshot returns 404; no posting.',
    'librefinance:fiscalPeriod#index' => 'Capability workspace.configure. Cursor-paginated accounting period DEFINITIONS (inclusive Y-m-d bounds). Defining a period does not block posting.',
    'librefinance:fiscalPeriod#lookup' => 'Capability workspace.configure. Resolve the year and period definition covering an inclusive date; null when none. Informational only; no posting lock exists.',
    'librefinance:fiscalPeriod#prepareYear' => 'Capability workspace.configure. Revision-guarded draft to ready_for_closure for a fully contiguous year. Non-locking; posting is unchanged.',
    'librefinance:fiscalPeriod#reopenYear' => 'Capability workspace.configure. Revision-guarded ready_for_closure back to draft.',
    'librefinance:environment#index' => 'Authenticated group member may discover eligible environments only, without finance data.',
    'librefinance:environment#enable' => 'Instance admin only. Enable or suspend an individual Nextcloud group without granting ledger rights.',
    'librefinance:environment#adminGroups' => 'Instance admin only. Paginated Nextcloud groups with SaaS readiness, without financial metadata.',
    'librefinance:environment#audit' => 'Instance admin only. Cursor-paginated, append-only SaaS lifecycle audit by stored group binding; no ledger records.',
    'librefinance:environment#recoverGroup' => 'Instance admin only. Restore suspended environment to pending after audited enum recovery reason; no ledger grants.',
    'librefinance:environment#provision' => 'Qualified current group admin or delegate only. Idempotently activate an existing enabled SaaS environment.',
    'librefinance:saasWorkspace#index' => 'Qualified environment manager only. List selected tenant workspace administrative metadata, not financial journals.',
    'librefinance:saasWorkspace#create' => 'Qualified current group manager. Atomically create an independent ledger with an explicit financial owner, idempotency and restrictive quota. Optional legalName, companyCountry and companyTaxId create one linked legal identity in the SAME transaction; no automatic fiscal registration.',
    'librefinance:saasPolicy#index' => 'Instance admin only. List typed policy definitions and effective instance values; never an access grant.',
    'librefinance:saasPolicy#read' => 'Instance admin only. Read source and revision of one typed policy.',
    'librefinance:saasPolicy#write' => 'Instance admin only. Compare-and-set an instance policy using canonical JSON string, typed backend validation and audit.',
    'librefinance:saasPolicy#clear' => 'Instance admin only. Revision-guarded clear restores registry inheritance and records audit.',
    'librefinance:saasPolicy#effective' => 'Qualified environment manager only. Typed effective policies, inherited sources, blocking ancestor and revisions.',
    'librefinance:saasPolicy#readEnvironment' => 'Qualified environment manager only. One effective policy scoped to current tenant, no financial grants.',
    'librefinance:saasPolicy#writeEnvironment' => 'Qualified environment manager. Compare-and-set a child policy only within parent restrictions; audited.',
    'librefinance:saasPolicy#clearEnvironment' => 'Qualified environment manager. Revision-guarded clear inherits parent restrictions.',
    'librefinance:saasPolicy#effectiveWorkspace' => 'Current financial member only. List effective restrictions for this exact independent ledger.',
    'librefinance:saasPolicy#readWorkspace' => 'Current financial member only. Read restrictive workspace policy and authoritative source.',
    'librefinance:saasPolicy#writeWorkspace' => 'Financial workspace manager or owner only. Revision-guarded child restriction; environment administrators have no implied ledger role.',
    'librefinance:saasPolicy#clearWorkspace' => 'Financial workspace manager or owner only. Clear own restriction and inherit environment/instance policy.',
    'librefinance:saasPolicy#effectiveUser' => 'Current financially authorized actor only. Discover effective self-user presentation policies for one confirmed workspace.',
    'librefinance:saasPolicy#readUser' => 'Current actor only. Read source, inherited values and revision of a user presentation policy, no arbitrary target UID.',
    'librefinance:saasPolicy#writeUser' => 'Current internal financial actor only. Revise a self-user presentation restriction without loosening workspace or environment parents.',
    'librefinance:saasPolicy#clearUser' => 'Current internal financial actor only. Compare-and-set self-user policy clearing with append-only audit.',
    'librefinance:saasExternalInvitation#create' => 'Financial owner only. Invite an existing out-of-group Nextcloud account for an expiring, read-only financial grant when restrictive policy permits.',
    'librefinance:saasExternalInvitation#accept' => 'Invitation recipient only. Explicit revision-guarded consent before access; no tenant group membership.',
    'librefinance:saasExternalInvitation#revoke' => 'Financial owner only. Immediate revision-guarded revocation; no deletion of audit history.',
    'librefinance:saasExternalInvitation#index' => 'Financial owner only. Paginated external-grant status and expiry for one ledger.',
    'librefinance:saasExternalInvitation#inbox' => 'Authenticated invitee only. Pending and accepted invitations to that exact Nextcloud UID.',
    'librefinance:saasExternalInvitation#history' => 'Financial owner only. Cursor-paginated immutable external-grant audit.',
    'librefinance:saasPolicyAudit#instance' => 'Instance administrator only. Cursor-paginated history for global policies; no financial ledger access.',
    'librefinance:saasPolicyAudit#environment' => 'Current qualified environment manager only. Immutable history of one active SaaS environment.',
    'librefinance:saasPolicyAudit#workspace' => 'Financial owner or manager only. Cursor-paginated policy history of an independent ledger.',
    'librefinance:saasPolicyAudit#user' => 'Current financial actor only. History of its own user policy in one permitted workspace.',
    'librefinance:evidence#link' => 'Capability evidence.link plus native Nextcloud read access to the file that permits download (a view-only share with downloads disabled does not count and the link returns 404 file_not_found). The server computes the SHA-256 and immutable version; no path, name or bytes are stored. A derivative is its own kind and never the original. The file must not exceed 16 MiB (16777216 bytes); a larger file is rejected with 422 evidence_too_large. The 201 is the full reference, or only the redacted core (contractVersion, spaceId, evidenceId, state, status unavailable) when native file access or the active state can no longer be confirmed after the commit; the link exists either way, so do not retry.',
    'librefinance:evidence#read' => 'Requires capability evidence.read; only the full metadata response additionally requires native read access to the file (a view-only share with downloads disabled does not count and yields the redacted response). Bounded metadata and explicit status available or unavailable; never content. An actor with the capability but without native file access (or a deleted, unshared or revoked reference) receives a redacted 200 with only contractVersion, spaceId, evidenceId, state and status, not an access error. A changed, deleted, revoked or unshared file is unavailable. subjectType and subjectId are optional but must be sent together (both nonempty) or both omitted; sending only one returns 422 invalid_evidence_reference.',
    'librefinance:evidence#revoke' => 'Capability evidence.revoke. Idempotent; the reference stays recorded and reads as unavailable.',
    'librefinance:evidence#download' => 'Explicit original-content download. Only original evidence can be downloaded: a valid download request (subjectType and subjectId both sent or both omitted) for a derivative reference returns 409 evidence_unavailable (retrying cannot succeed), and its metadata stays readable through read. Capability evidence.read plus native file access (a view-only share with downloads disabled does not count: the recipient gets 409 evidence_unavailable); the exact SHA-256 is re-verified before streaming, otherwise 409 evidence_unavailable. subjectType and subjectId are optional but must be sent together (both nonempty) or both omitted; sending only one returns 422 invalid_evidence_reference.',
    'librefinance:governance#show' => 'Instance-admin only. Read current global provisioning mode.',
    'librefinance:governance#configure' => 'Instance-admin only. Enable or disable managed provisioning.',
    'librefinance:governance#contexts' => 'Instance-admin only. List scoped finance contexts and binding status.',
    'librefinance:governance#provision' => 'Instance-admin only. Atomically provision a new finance context governed by an existing Nextcloud group.',
    'librefinance:governance#bind' => 'Instance-admin only. Bind a pre-existing finance context to a Nextcloud group; no ledger mutation.',
    'librefinance:governance#capabilities' => 'Authenticated user. Read whether context creation is permitted.',
    'librefinance:mcp#handle' => 'MCP read-only JSON-RPC; clients must use an authenticated Nextcloud app password and the negotiated 2025-06-18 protocol.',
    'librefinance:ai#analyze' => 'TaskProcessing: only aggregate totals, read-only, requires human consent; provider may be external.',
    'librefinance:invoice#duplicateCandidates' => 'Read-only advisory candidates in an authorized workspace, kind, party and currency. Match an explicit normalized reference or exact total and issue date within three calendar days; use invoiceId alone to derive evidence from an existing document. Never treats a reference as an origin identity or modifies documents. Returns incomplete evidence separately from no candidate.',
    'librefinance:invoice#issue' => 'Internal commercial issue status only. This is NOT a fiscal authorization.',
    'librefinance:invoice#recordOriginIdentity' => 'Capability invoice.manage. Atomically and idempotently record one verified origin identity (namespace, company, resource, record ID) for a document of this workspace. Replaying the same mapping returns 200; mapping the identity elsewhere is a 409 conflict. Never merges or modifies documents.',
    'librefinance:invoice#originIdentities' => 'Capability invoice.read. Exact match by the complete origin identity inside this workspace only. A miss returns 404 and never reveals other workspaces.',
    'librefinance:invoice#update' => 'Draft-only revisioned correction; number, kind and ID never change. Totals are recomputed from validated lines and a stale expectedVersion returns 409 invoice_concurrent_change before any write. Issued documents are refused with invoice_not_draft.',
    'librefinance:invoice#remove' => 'Draft-only revisioned removal from the active worklist. The row is kept as an audited tombstone (status removed) with its ID and number; nothing is physically deleted. Refused with invoice_not_draft for issued documents and invoice_has_dependents when obligation, allocation, journal or settlement evidence exists.',
    'librefinance:space#rename' => 'Only the owner may rename an active finance space.',
    'librefinance:space#archive' => 'Owner-only reversible archival. Preserves all accounting records and suspends other access.',
    'librefinance:space#restore' => 'Owner-only restore of an archived finance space and its historical records.',
    'librefinance:space#archived' => 'Only workspaces owned by the authenticated caller that are archived.',
    'librefinance:paymentWorkflow#invoice' => 'One atomic, idempotent cash journal and allocation to a confirmed invoice, with explicit cash-basis revenue/expense classification. No remote bank transfer.',
    'librefinance:paymentWorkflow#obligation' => 'One atomic, idempotent cash journal and settlement to a standalone obligation. The posted journal is claimed and cannot be silently reversed.',
    'librefinance:paymentWorkflow#existing' => 'Claims and links a pre-existing posted bank journal to a standalone obligation, without creating a second cash journal. Effective dates must match.',
    'librefinance_nfse:draft#create' => 'Staging only. Does not issue DPS, NFS-e, DANFSe or authorized XML.',
    'librefinance:import#apply' => 'Explicitly confirmed normalized JSON only; no direct source API access or automatic ledger posting.',
    'librefinance:movement#apply' => 'Explicitly approved historical bank movement import. Creates pending bank statements only, never ledger postings or transfers.',
    'librefinance:transfer#apply' => 'Stages linked source bank transfers without duplicating statement lines or ledger postings. Source transfer legs remain unmatched.',
    'librefinance:inventory#preview' => 'Read-only coverage audit against an externally supplied untrusted source inventory. Count parity is never proof of financial or fiscal functional parity.',
    'librefinance:banking#import' => 'CSV/OFX pending evidence import. Optional previewHash binds the authorized normalized input and current replay/conflict state; legacy callers may omit it. No bank synchronization or journal posting.',
    'librefinance:banking#previewImport' => 'Read-only CSV/OFX review with the same parser, account, policy and currency checks as import. Returns new/replayed/conflicting rows and a fingerprint only when ready; strict parser failures return a file diagnostic without partial rows.',
    'librefinance:report#generalLedger' => 'Authorized posted account ledger, debit positive, inclusive period. Minor units are exact decimal strings. Scope-bound snapshot and date/posting cursor; 409 if relevant immutable facts change.',
    'librefinance:report#generalLedgerExport' => 'Same complete snapshot as general-ledger, in bounded pages of up to 250 rows; independently requires reports.export. Start at the beginning and follow nextCursor; no truncated export.',
    'librefinance:report#generalLedgerJournal' => 'Read-only, independently authorized posted journal and account sides in the selected workspace.',
    'librefinance:reconciliation#candidates' => 'Read-only advisory candidates for one pending bank evidence item, exact signed amount/account, inclusive zero-to-thirty-day window. Excludes bank claims and reversals; cursor continuation. Never matches automatically; confirmation revalidates existing authority.',
];

/** @return array{properties:array<string,mixed>,required:list<string>} */
$parse = static function (string $schema): array {
    $properties = [];
    $required = [];
    foreach (array_filter(explode(',', $schema)) as $part) {
        [$name, $kind] = explode(':', trim($part), 2);
        $mandatory = str_ends_with($kind, '!');
        $kind = rtrim($kind, '!');
        $value = match ($kind) {
            's' => ['type' => 'string'],
            'i' => ['type' => 'integer'],
            'ns' => ['type' => ['string', 'null']],
            'ni' => ['type' => ['integer', 'null']],
            'sid' => ['type' => ['string', 'integer']],
            'nsid' => ['anyOf' => [
                ['type' => 'integer', 'minimum' => 1],
                ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,17}$'],
                ['type' => 'null'],
            ]],
            'b' => ['type' => 'boolean'],
            'date' => ['type' => 'string', 'format' => 'date'],
            'array' => ['type' => 'array', 'items' => ['type' => 'object']],
            'object' => ['type' => 'object', 'additionalProperties' => true],
            'contactProfile' => ['$ref' => '#/components/schemas/ContactProfile'],
            default => throw new RuntimeException('Unknown schema type ' . $kind),
        };
        if (in_array($name, ['spaceId', 'accountId', 'journalId', 'amountMinor',
            'beforeId', 'afterId', 'taskId'], true)) {
            $value['minimum'] = $name === 'amountMinor' ? 0 : 1;
        }
        if ($name === 'expectedVersion') {
            $value['minimum'] = 0; // Revision 0 is valid; negatives are 422 invalid_expected_version.
        }
        if (in_array($name, ['salePriceMinor', 'purchasePriceMinor'], true)) {
            $value['minimum'] = 0;
            $value['maximum'] = 9000000000000;
        }
        if ($name === 'previewHash') {
            $value['pattern'] = '^[0-9a-f]{64}$';
            $value['minLength'] = 64;
            $value['maxLength'] = 64;
        }
        if ($name === 'consent' || $name === 'confirmed') {
            $value['const'] = true;
        }
        $properties[$name] = $value;
        if ($mandatory) {
            $required[] = $name;
        }
    }
    return compact('properties', 'required');
};
$spec = [
    'openapi' => '3.1.0',
    'info' => [
        'title' => 'LibreFinance — native Nextcloud application APIs',
        'version' => $appVersion,
        'description' => 'Original AGPL application contracts. Structural response schemas are provisional and require full OCS/OpenAPI extractor adoption. '
            . 'Every route enforces Nextcloud identity and per-space roles. MCP is read-only; AI is consented. '
            . 'The machine-readable security requirements describe app-password (Basic) clients only; signed-in browser session flows (installation-specific cookie names, requesttoken or OCS-APIRequest for CSRF) are outside this machine-readable contract and are described in prose and in docs/OPENAPI.md.',
    ],
    'servers' => [['url' => '/index.php/apps']],
    'security' => [['NextcloudAppPassword' => []]],
    'tags' => [],
    'paths' => [],
    'components' => [
        'securitySchemes' => [
            'NextcloudAppPassword' => [
                'type' => 'http', 'scheme' => 'basic',
                'description' => 'Nextcloud app password or authenticated session with Nextcloud CSRF protection.',
            ],
            'OcsApiRequest' => [
                'type' => 'apiKey', 'in' => 'header', 'name' => 'OCS-APIRequest',
                'description' => 'Send true together with an app password (Basic) on evidence link, read and revoke; the framework answers 412 when this header and a valid request token are both absent. The supported wire value is exactly true. A signed-in browser session (its existing authenticated cookie jar; cookie names are installation-specific and not declared here) may instead send this header or a valid Nextcloud requesttoken header: neither authenticates on its own. The explicit download operation needs no request token and accepts the same already-authenticated cookie jar; it is never anonymous.',
            ],
        ],
        'schemas' => [
            'ContactAddress' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'line1' => ['type' => ['string', 'null'], 'maxLength' => 255],
                    'line2' => ['type' => ['string', 'null'], 'maxLength' => 255],
                    'city' => ['type' => ['string', 'null'], 'maxLength' => 120],
                    'region' => ['type' => ['string', 'null'], 'maxLength' => 120],
                    'postalCode' => ['type' => ['string', 'null'], 'maxLength' => 32],
                    'country' => ['type' => ['string', 'null'], 'enum' => [...$contactCountries, null]],
                ],
            ],
            'ContactProfile' => [
                'type' => 'object',
                'additionalProperties' => false,
                'description' => 'Optional contact data; omitted fields are preserved on update, null clears a field, null address clears that address only.',
                'properties' => [
                    'contactPerson' => ['type' => ['string', 'null'], 'maxLength' => 160],
                    'phone' => ['type' => ['string', 'null'], 'maxLength' => 60],
                    'website' => ['type' => ['string', 'null'], 'maxLength' => 255, 'format' => 'uri',
                        'pattern' => '^[Hh][Tt][Tt][Pp][Ss]?://'],
                    'billingAddress' => ['oneOf' => [['$ref' => '#/components/schemas/ContactAddress'], ['type' => 'null']]],
                    'shippingAddress' => ['oneOf' => [['$ref' => '#/components/schemas/ContactAddress'], ['type' => 'null']]],
                ],
            ],
            'ContactRecord' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'minimum' => 1],
                    'name' => ['type' => 'string'],
                    'kind' => ['type' => 'string', 'enum' => ['customer', 'vendor', 'both']],
                    'email' => ['type' => ['string', 'null']],
                    'tax_id' => ['type' => ['string', 'null']],
                    'active' => ['type' => 'boolean'],
                    'created_at' => ['type' => ['integer', 'string']],
                    'custom_fields' => ['type' => ['object', 'array']],
                    'profile' => ['$ref' => '#/components/schemas/ContactProfile'],
                ],
                'required' => ['id', 'name', 'kind', 'email', 'tax_id', 'active', 'custom_fields', 'profile'],
            ],
            'ContactPage' => [
                'type' => 'object',
                'properties' => [
                    'contacts' => ['type' => 'array', 'maxItems' => 50,
                        'items' => ['$ref' => '#/components/schemas/ContactRecord']],
                    'nextAfterId' => ['type' => ['integer', 'null'], 'minimum' => 1],
                ],
                'required' => ['contacts', 'nextAfterId'],
            ],
            'ItemRecord' => [
                'type' => 'object',
                'description' => 'Catalog item. unit_price_minor is the legacy price and is never copied into sale_price_minor or purchase_price_minor; null means missing, 0 means free.',
                'properties' => [
                    'id' => ['type' => 'integer', 'minimum' => 1],
                    'sku' => ['type' => 'string'],
                    'name' => ['type' => 'string'],
                    'kind' => ['type' => 'string', 'enum' => ['product', 'service']],
                    'description' => ['type' => ['string', 'null']],
                    'unit_price_minor' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9000000000000],
                    'currency' => ['type' => 'string'],
                    'active' => ['type' => 'boolean'],
                    'unit_code' => ['type' => ['string', 'null'], 'maxLength' => 16],
                    'unit_label' => ['type' => ['string', 'null'], 'maxLength' => 40],
                    'sale_price_minor' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 9000000000000],
                    'purchase_price_minor' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 9000000000000],
                    'pricing_mapping' => ['type' => 'string', 'const' => 'catalog-item-pricing.v1', 'readOnly' => true],
                    'custom_fields' => ['type' => ['object', 'array']],
                ],
                'required' => ['id', 'sku', 'name', 'kind', 'unit_price_minor', 'currency', 'active',
                    'unit_code', 'unit_label', 'sale_price_minor', 'purchase_price_minor', 'pricing_mapping'],
            ],
            'ItemPage' => [
                'type' => 'object',
                'properties' => [
                    'items' => ['type' => 'array', 'maxItems' => 50,
                        'items' => ['$ref' => '#/components/schemas/ItemRecord']],
                    'nextAfterId' => ['type' => ['integer', 'null'], 'minimum' => 1],
                ],
                'required' => ['items', 'nextAfterId'],
            ],
            'DimensionDefinitionPage' => [
                'type' => 'object',
                'properties' => [
                    'definitions' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'object']],
                    'nextAfterId' => ['type' => ['integer', 'null'], 'minimum' => 1,
                        'description' => 'Pass as afterId to fetch the next page; null means the last page.'],
                ],
                'required' => ['definitions', 'nextAfterId'],
            ],
            'DimensionValuePage' => [
                'type' => 'object',
                'properties' => [
                    'values' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'object']],
                    'nextAfterId' => ['type' => ['integer', 'null'], 'minimum' => 1,
                        'description' => 'Pass as afterId to fetch the next page; null means the last page.'],
                ],
                'required' => ['values', 'nextAfterId'],
            ],
            'Error' => ['type' => 'object',
                'properties' => ['error' => ['type' => 'string']],
                'required' => ['error']],
            'JsonObject' => ['type' => 'object', 'additionalProperties' => true],
            'CurrencyReadMetadata' => [
                'type' => 'object',
                'properties' => [
                    'currency' => ['type' => 'string', 'description' => 'Stored currency code, unchanged even when unsupported.'],
                    'currencyPrecision' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 3,
                        'description' => 'Scale in the current registry, or null when the stored code is unsupported.'],
                    'currencyMetadataVersion' => ['type' => 'integer', 'minimum' => 1,
                        'description' => 'Version of the consulted registry, not a stored historical precision snapshot.'],
                ],
                'required' => ['currency', 'currencyPrecision', 'currencyMetadataVersion'],
                'additionalProperties' => true,
            ],
            'CurrencySpaceList' => [
                'type' => 'object',
                'properties' => ['spaces' => ['type' => 'array',
                    'items' => ['$ref' => '#/components/schemas/CurrencyReadMetadata']]],
                'required' => ['spaces'],
            ],
            'CurrencyManagedWorkspaceList' => [
                'type' => 'object',
                'properties' => [
                    'workspaces' => ['type' => 'array',
                        'items' => ['$ref' => '#/components/schemas/CurrencyReadMetadata']],
                    'nextAfterId' => ['type' => ['integer', 'null'], 'minimum' => 1],
                ],
                'required' => ['workspaces', 'nextAfterId'],
            ],
            'CurrencyAccountList' => [
                'type' => 'object',
                'properties' => ['accounts' => ['type' => 'array',
                    'items' => ['$ref' => '#/components/schemas/CurrencyReadMetadata']]],
                'required' => ['accounts'],
            ],
            'ProfitLoss' => [
                'type' => 'object',
                'properties' => [
                    'from' => ['type' => 'string', 'format' => 'date'],
                    'through' => ['type' => 'string', 'format' => 'date'],
                    'revenueMinor' => ['type' => 'integer'],
                    'expenseMinor' => ['type' => 'integer'],
                    'resultMinor' => ['type' => 'integer'],
                ],
                'required' => ['from', 'through', 'revenueMinor',
                    'expenseMinor', 'resultMinor'],
            ],
            'CashFlow' => [
                'type' => 'object',
                'properties' => [
                    'from' => ['type' => 'string', 'format' => 'date'],
                    'through' => ['type' => 'string', 'format' => 'date'],
                    'currency' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$'],
                    'bankAccountId' => ['type' => 'integer', 'minimum' => 0],
                    'openingMinor' => ['type' => 'integer'],
                    'netMinor' => ['type' => 'integer'],
                    'closingMinor' => ['type' => 'integer'],
                    'months' => ['type' => 'array', 'items' => [
                        'type' => 'object',
                        'properties' => [
                            'month' => ['type' => 'string', 'pattern' => '^[0-9]{4}-[0-9]{2}$'],
                            'netMinor' => ['type' => 'integer'],
                        ],
                        'required' => ['month', 'netMinor'],
                    ]],
                    'basis' => ['type' => 'string', 'const' => 'realized_bank_postings'],
                    'isForecast' => ['type' => 'boolean', 'const' => false],
                ],
                'required' => ['from', 'through', 'currency', 'bankAccountId', 'openingMinor',
                    'months', 'netMinor', 'closingMinor', 'basis', 'isForecast'],
            ],
            'GeneralLedgerMinor' => [
                'type' => 'string', 'pattern' => '^-?(0|[1-9][0-9]*)$',
                'description' => 'Exact signed integer minor units, serialized without floating point.',
            ],
            'GeneralLedgerCursor' => [
                'type' => 'object',
                'properties' => [
                    'afterDate' => ['type' => 'string', 'format' => 'date'],
                    'afterId' => ['type' => 'integer', 'minimum' => 1],
                ],
                'required' => ['afterDate', 'afterId'],
            ],
            'GeneralLedgerRow' => [
                'type' => 'object',
                'properties' => [
                    'postingId' => ['type' => 'integer', 'minimum' => 1],
                    'journalId' => ['type' => 'integer', 'minimum' => 1],
                    'reversedJournalId' => ['type' => ['integer', 'null'], 'minimum' => 1],
                    'date' => ['type' => 'string', 'format' => 'date'],
                    'memo' => ['type' => 'string'],
                    'currency' => ['type' => 'string', 'enum' => ['BRL', 'JPY', 'KWD']],
                    'amountMinor' => ['$ref' => '#/components/schemas/GeneralLedgerMinor'],
                    'debitMinor' => ['type' => 'string', 'pattern' => '^(0|[1-9][0-9]*)$'],
                    'creditMinor' => ['type' => 'string', 'pattern' => '^(0|[1-9][0-9]*)$'],
                    'runningMinor' => ['$ref' => '#/components/schemas/GeneralLedgerMinor'],
                ],
                'required' => ['postingId', 'journalId', 'reversedJournalId', 'date', 'memo',
                    'currency', 'amountMinor', 'debitMinor', 'creditMinor', 'runningMinor'],
            ],
            'GeneralLedgerPage' => [
                'type' => 'object',
                'properties' => [
                    'basis' => ['type' => 'string', 'const' => 'posted_debit_positive'],
                    'account' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer', 'minimum' => 1],
                            'code' => ['type' => 'string'],
                            'name' => ['type' => 'string'],
                            'class' => ['type' => 'string'],
                            'currency' => ['type' => 'string', 'enum' => ['BRL', 'JPY', 'KWD']],
                        ],
                        'required' => ['id', 'code', 'name', 'class', 'currency'],
                    ],
                    // Creatable currencies and their registry precisions: BRL 2, JPY 0, KWD 3.
                    'currency' => ['type' => 'string', 'enum' => ['BRL', 'JPY', 'KWD']],
                    'currencyPrecision' => ['type' => 'integer', 'enum' => [0, 2, 3]],
                    'from' => ['type' => 'string', 'format' => 'date'],
                    'through' => ['type' => 'string', 'format' => 'date'],
                    'snapshot' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                    'openingMinor' => ['$ref' => '#/components/schemas/GeneralLedgerMinor'],
                    'closingMinor' => ['$ref' => '#/components/schemas/GeneralLedgerMinor'],
                    'pageOpeningMinor' => ['$ref' => '#/components/schemas/GeneralLedgerMinor'],
                    'rowCount' => ['type' => 'integer', 'minimum' => 0],
                    'rows' => ['type' => 'array', 'maxItems' => 50,
                        'items' => ['$ref' => '#/components/schemas/GeneralLedgerRow']],
                    'nextCursor' => ['oneOf' => [
                        ['$ref' => '#/components/schemas/GeneralLedgerCursor'],
                        ['type' => 'null'],
                    ]],
                ],
                'required' => ['basis', 'account', 'currency', 'currencyPrecision', 'from', 'through',
                    'snapshot', 'openingMinor', 'closingMinor', 'pageOpeningMinor', 'rowCount', 'rows', 'nextCursor'],
                // Each currency is paired with its registry precision.
                'oneOf' => [
                    ['properties' => ['currency' => ['const' => 'BRL'], 'currencyPrecision' => ['const' => 2]]],
                    ['properties' => ['currency' => ['const' => 'JPY'], 'currencyPrecision' => ['const' => 0]]],
                    ['properties' => ['currency' => ['const' => 'KWD'], 'currencyPrecision' => ['const' => 3]]],
                ],
            ],
            'GeneralLedgerJournal' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'minimum' => 1],
                    'date' => ['type' => 'string', 'format' => 'date'],
                    'memo' => ['type' => 'string'],
                    'reversedJournalId' => ['type' => ['integer', 'null'], 'minimum' => 1],
                    'postings' => ['type' => 'array', 'items' => [
                        'type' => 'object',
                        'properties' => [
                            'accountId' => ['type' => 'integer', 'minimum' => 1],
                            'code' => ['type' => 'string'],
                            'name' => ['type' => 'string'],
                            'currency' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$'],
                            'amountMinor' => ['$ref' => '#/components/schemas/GeneralLedgerMinor'],
                        ],
                        'required' => ['accountId', 'code', 'name', 'currency', 'amountMinor'],
                    ]],
                ],
                'required' => ['id', 'date', 'memo', 'reversedJournalId', 'postings'],
            ],
            'ReconciliationCandidate' => [
                'type' => 'object',
                'properties' => [
                    'journalId' => ['type' => 'integer', 'minimum' => 1],
                    'effectiveOn' => ['type' => 'string', 'format' => 'date'],
                    'description' => ['type' => 'string'],
                    'accountId' => ['type' => 'integer', 'minimum' => 1],
                    'amountMinor' => ['type' => 'integer'],
                    'currency' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$'],
                    'reasons' => ['type' => 'array', 'minItems' => 3, 'maxItems' => 3,
                        'items' => ['type' => 'string', 'enum' => ['same_account', 'exact_signed_amount',
                            'same_booking_date', 'within_date_window']]],
                ],
                'required' => ['journalId', 'effectiveOn', 'description', 'accountId',
                    'amountMinor', 'currency', 'reasons'],
            ],
            'ReconciliationCandidatePage' => [
                'type' => 'object',
                'properties' => [
                    'contractVersion' => ['type' => 'integer', 'const' => 1],
                    'transactionId' => ['type' => 'integer', 'minimum' => 1],
                    'evidence' => [
                        'type' => 'object',
                        'properties' => [
                            'accountId' => ['type' => 'integer', 'minimum' => 1],
                            'amountMinor' => ['type' => 'integer'],
                            'currency' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$'],
                            'bookingDate' => ['type' => 'string', 'format' => 'date'],
                            'sourceReference' => ['type' => 'string'],
                            'sourceReferenceComparison' => ['type' => 'string', 'const' => 'unavailable'],
                            'windowDays' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 30],
                            'from' => ['type' => 'string', 'format' => 'date'],
                            'through' => ['type' => 'string', 'format' => 'date'],
                        ],
                        'required' => ['accountId', 'amountMinor', 'currency', 'bookingDate',
                            'sourceReference', 'sourceReferenceComparison', 'windowDays', 'from', 'through'],
                    ],
                    'status' => ['type' => 'string', 'enum' => ['unique', 'ambiguous',
                        'no_candidate', 'incomplete_lookup']],
                    'candidateStatus' => ['type' => 'string', 'enum' => ['unique', 'ambiguous',
                        'no_candidate', 'unconfirmed']],
                    'candidates' => ['type' => 'array', 'maxItems' => 50,
                        'items' => ['$ref' => '#/components/schemas/ReconciliationCandidate']],
                    'nextAfterId' => ['type' => ['integer', 'null'], 'minimum' => 1],
                ],
                'required' => ['contractVersion', 'transactionId', 'evidence', 'status',
                    'candidateStatus', 'candidates', 'nextAfterId'],
            ],
            'AiPreview' => [
                'type' => 'object',
                'properties' => [
                    'periodStart' => ['type' => 'string', 'format' => 'date'],
                    'periodEnd' => ['type' => 'string', 'format' => 'date'],
                    'currency' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$'],
                    'revenueMinor' => ['type' => 'integer'],
                    'expenseMinor' => ['type' => 'integer'],
                    'resultMinor' => ['type' => 'integer'],
                    'previewHash' => ['type' => 'string',
                        'pattern' => '^[0-9a-f]{64}$', 'minLength' => 64, 'maxLength' => 64],
                ],
                'required' => ['periodStart', 'periodEnd', 'currency',
                    'revenueMinor', 'expenseMinor', 'resultMinor', 'previewHash'],
            ],
            'AiTaskQueued' => [
                'type' => 'object',
                'properties' => [
                    'taskId' => ['type' => 'integer', 'minimum' => 1],
                    'status' => ['type' => 'string', 'const' => 'scheduled'],
                    'scope' => ['type' => 'string', 'const' => 'aggregated_totals_only'],
                ],
                'required' => ['taskId', 'status', 'scope'],
            ],
            'EvidenceLinked' => [
                'type' => 'object',
                'properties' => [
                    'contractVersion' => ['type' => 'integer', 'const' => 1],
                    'spaceId' => ['type' => 'integer', 'format' => 'int32', 'minimum' => 1, 'maximum' => 2147483647],
                    'evidenceId' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 96],
                    // The same bounded token as the request (EvidenceReference::TOKEN).
                    'subjectType' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 96,
                        'pattern' => '^[A-Za-z0-9][A-Za-z0-9_.:-]{0,95}$'],
                    'subjectId' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 96,
                        'pattern' => '^[A-Za-z0-9][A-Za-z0-9_.:-]{0,95}$'],
                    'fileId' => ['type' => 'integer', 'format' => 'int64', 'minimum' => 1,
                        'maximum' => 9223372036854775807],
                    'versionId' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 96],
                    'sha256' => ['type' => 'string', 'pattern' => '^[0-9a-f]{64}$'],
                    'kind' => ['type' => 'string', 'enum' => ['original', 'derivative']],
                    'derivativeId' => ['type' => ['string', 'null'], 'maxLength' => 96],
                    'state' => ['type' => 'string', 'const' => 'active'],
                    'status' => ['type' => 'string', 'enum' => ['available', 'unavailable']],
                    'createdBy' => ['type' => 'string'],
                    'createdAt' => ['type' => 'integer', 'minimum' => 0],
                ],
                'required' => ['contractVersion', 'spaceId', 'evidenceId', 'subjectType', 'subjectId',
                    'fileId', 'versionId', 'sha256', 'kind', 'derivativeId', 'state', 'status',
                    'createdBy', 'createdAt'],
                'additionalProperties' => false,
                // An original carries null; a derivative always names its original reference.
                'oneOf' => [
                    ['properties' => ['kind' => ['const' => 'original'], 'derivativeId' => ['type' => 'null']]],
                    ['properties' => ['kind' => ['const' => 'derivative'],
                        'derivativeId' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 96,
                            'pattern' => '^[A-Za-z0-9][A-Za-z0-9_.:-]{0,95}$']]],
                ],
            ],
            // Read: the full shape for an actor with native file access and an active reference,
            // otherwise only the redacted core. Revoke always returns the redacted core.
            // Exclusive variants: the full shape (an active reference the actor can read natively,
            // available or unavailable) or the redacted core (any other case, including every
            // revoked reference). A revoked reference never carries file-derived fields.
            'EvidenceReference' => [
                'oneOf' => [
                    ['$ref' => '#/components/schemas/EvidenceLinked'],
                    ['$ref' => '#/components/schemas/EvidenceRedacted'],
                ],
            ],
            'EvidenceRedacted' => [
                'type' => 'object',
                'properties' => [
                    'contractVersion' => ['type' => 'integer', 'const' => 1],
                    'spaceId' => ['type' => 'integer', 'format' => 'int32', 'minimum' => 1, 'maximum' => 2147483647],
                    'evidenceId' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 96],
                    'state' => ['type' => 'string', 'enum' => ['active', 'revoked']],
                    'status' => ['type' => 'string', 'const' => 'unavailable'],
                ],
                'required' => ['contractVersion', 'spaceId', 'evidenceId', 'state', 'status'],
                'additionalProperties' => false,
            ],
            // A successful revoke always yields a revoked reference.
            'EvidenceRevoked' => [
                'type' => 'object',
                'properties' => [
                    'contractVersion' => ['type' => 'integer', 'const' => 1],
                    'spaceId' => ['type' => 'integer', 'format' => 'int32', 'minimum' => 1, 'maximum' => 2147483647],
                    'evidenceId' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 96],
                    'state' => ['type' => 'string', 'const' => 'revoked'],
                    'status' => ['type' => 'string', 'const' => 'unavailable'],
                ],
                'required' => ['contractVersion', 'spaceId', 'evidenceId', 'state', 'status'],
                'additionalProperties' => false,
            ],
            'JournalPosted' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'minimum' => 1],
                    'replayed' => ['type' => 'boolean'],
                ],
                'required' => ['id', 'replayed'],
            ],
            'McpJsonRpc' => [
                'type' => 'object',
                'properties' => [
                    'jsonrpc' => ['type' => 'string', 'const' => '2.0'],
                    'id' => ['type' => ['string', 'integer', 'null']],
                    'result' => ['type' => ['object', 'null']],
                    'error' => ['type' => ['object', 'null']],
                ],
                'required' => ['jsonrpc', 'id'],
            ],
        ],
    ],
];
// Same monetary and cursor contract; only the bounded export batch differs.
$spec['components']['schemas']['GeneralLedgerExportPage'] = $spec['components']['schemas']['GeneralLedgerPage'];
$spec['components']['schemas']['GeneralLedgerExportPage']['properties']['rows']['maxItems'] = 250;
$responseSchemas = [
    'librefinance:contact#index' => 'ContactPage',
    'librefinance:dimension#index' => 'DimensionDefinitionPage',
    'librefinance:dimension#values' => 'DimensionValuePage',
    'librefinance:contact#create' => 'ContactRecord',
    'librefinance:contact#update' => 'ContactRecord',
    'librefinance:item#index' => 'ItemPage',
    'librefinance:item#create' => 'ItemRecord',
    'librefinance:item#update' => 'ItemRecord',
    'librefinance:space#index' => 'CurrencySpaceList',
    'librefinance:space#archived' => 'CurrencySpaceList',
    'librefinance:saasWorkspace#index' => 'CurrencyManagedWorkspaceList',
    'librefinance:account#index' => 'CurrencyAccountList',
    'librefinance:journal#create' => 'JournalPosted',
    'librefinance:ai#preview' => 'AiPreview',
    'librefinance:ai#analyze' => 'AiTaskQueued',
    'librefinance:evidence#link' => 'EvidenceReference',
    'librefinance:evidence#read' => 'EvidenceReference',
    'librefinance:evidence#revoke' => 'EvidenceRevoked',
    'librefinance:mcp#handle' => 'McpJsonRpc',
    'librefinance:report#profitLoss' => 'ProfitLoss',
    'librefinance:report#cashFlow' => 'CashFlow',
    'librefinance:report#generalLedger' => 'GeneralLedgerPage',
    'librefinance:report#generalLedgerExport' => 'GeneralLedgerExportPage',
    'librefinance:report#generalLedgerJournal' => 'GeneralLedgerJournal',
    'librefinance:reconciliation#candidates' => 'ReconciliationCandidatePage',
];
/**
 * Read the source of truth from controller attributes without bootstrapping a
 * Nextcloud server during standalone OpenAPI generation. This is restricted
 * to explicit FrontpageRoute declarations; other attribute syntaxes must be
 * implemented here and tested before they can be used to add API operations.
 *
 * @return list<array{name:string,url:string,verb:string}>
 */
function routesFromControllers(string $app, string $project, string $appRoot): array {
    $dir = $appRoot . '/lib/Controller';
    if (!is_dir($dir)) {
        throw new RuntimeException('Missing source app checkout ' . $app);
    }
    $files = glob($dir . '/*Controller.php');
    if ($files === false || $files === []) {
        throw new RuntimeException('Missing Nextcloud controllers for ' . $app);
    }
    sort($files, SORT_STRING);
    $routes = [];
    foreach ($files as $file) {
        $source = file_get_contents($file);
        if ($source === false) {
            throw new RuntimeException('Unreadable controller ' . $file);
        }
        $controller = lcfirst(substr(basename($file), 0, -strlen('Controller.php')));
        preg_match_all(
            "/#\\[FrontpageRoute\\(verb: *'([A-Z]+)', *url: *'([^']+)'\\)\\]\\s*public\\s+function\\s+([A-Za-z_][A-Za-z0-9_]*)\\s*\\(/",
            $source,
            $matches,
            PREG_SET_ORDER,
        );
        if (count($matches) !== substr_count($source, '#[FrontpageRoute(')) {
            throw new RuntimeException('Unrecognized controller route attribute in ' . $file);
        }
        foreach ($matches as $match) {
            $routes[] = [
                'name' => $controller . '#' . $match[3],
                'url' => $match[2],
                'verb' => $match[1],
            ];
        }
    }
    return $routes;
}

$operationCount = 0;
foreach ($apps as $app) {
    $spec['tags'][] = ['name' => $app, 'description' => 'Nextcloud optional app / native module'];
    foreach (routesFromControllers($app, $project, $appRoots[$app]) as $route) {
        $url = $route['url'] ?? '';
        if (!str_starts_with($url, '/api/')) {
            continue; // HTML app pages are not JSON APIs.
        }
        $name = $route['name'];
        $key = $app . ':' . $name;
        $method = strtolower($route['verb']);
        $path = '/' . $app . $url;
        $parameters = [];
        preg_match_all('/\\{([a-zA-Z][a-zA-Z0-9]*)\\}/', $url, $matches);
        foreach ($matches[1] as $variable) {
            $isText = in_array($variable, ['uid', 'gid', 'moduleId', 'sourceId', 'environmentId', 'evidenceId'], true);
            $schema = $isText ? ['type' => 'string'] : ['type' => 'integer', 'minimum' => 1];
            if ($variable === 'spaceId' && str_starts_with($name, 'evidence#')) {
                $schema['format'] = 'int32';
                $schema['maximum'] = 2147483647; // the workspace ID range the controller accepts
            }
            $parameters[] = [
                'name' => $variable, 'in' => 'path', 'required' => true,
                'schema' => $schema,
            ];
        }
        foreach ($parse($query[$key] ?? '')['properties'] as $variable => $type) {
            if (in_array($key, [
                'librefinance:fiscalPeriod#index',
                'librefinance:dimension#index',
                'librefinance:dimension#values',
            ], true) && $variable === 'afterId') {
                $type['minimum'] = 0; // Initial cursor is 0 (controller default).
            }
            if (in_array($key, ['librefinance:evidence#read', 'librefinance:evidence#download'], true)) {
                // Optional pair; a supplied value is the same bounded token the link accepts.
                $type['minLength'] = 1;
                $type['maxLength'] = 96;
                $type['pattern'] = '^[A-Za-z0-9][A-Za-z0-9_.:-]{0,95}$';
            }
            $parameters[] = [
                'name' => $variable, 'in' => 'query',
                'required' => in_array($variable, $parse($query[$key])['required'], true),
                'schema' => $type,
            ];
        }
        $body = $writeForms[$key] ?? null;
        if (in_array($method, ['post', 'put', 'patch'], true)
            && $body === null && !in_array($key, $noBody, true)) {
            throw new RuntimeException('Undocumented mutating route ' . $key);
        }
        $resultCode = match (true) {
            $key === 'librefinance:ai#analyze' => '202',
            $key === 'librefinance:mcp#handle' => '200',
            in_array($key, [
                'librefinance:import#preview',
                'librefinance:import#apply',
                'librefinance:movement#preview',
                'librefinance:movement#apply',
                'librefinance:transfer#preview',
                'librefinance:transfer#apply',
                'librefinance:inventory#preview',
                'librefinance:banking#previewImport',
                'librefinance:banking#match',
                'librefinance:module#toggle',
                'librefinance:fiscalPeriod#prepareYear',
                'librefinance:fiscalPeriod#reopenYear',
                'librefinance:invoice#issue',
            ], true) => '200',
            $method === 'post' && $body !== null => '201',
            default => '200',
        };
        $operation = [
            'operationId' => preg_replace('/[^A-Za-z0-9_]/', '_', $app . '_' . $name),
            'tags' => [$app],
            'summary' => str_replace(['#', '-'], ' ', $name),
            'description' => $descriptions[$key] ??
                'Nextcloud-authenticated and company-scoped; permissions enforced server-side.',
            'parameters' => $parameters,
            'security' => [['NextcloudAppPassword' => []]],
            'responses' => [
                $resultCode => ['description' => 'Successful operation (response schema remains provisional)',
                    'content' => ['application/json' =>
                        ['schema' => ['$ref' => '#/components/schemas/' .
                            ($responseSchemas[$key] ?? 'JsonObject')]]]],
                '403' => ['description' => 'Authenticated user cannot perform this operation'],
                '404' => ['description' => 'Company not visible or resource unavailable'],
                '409' => ['description' => 'State or idempotency conflict'],
                '422' => ['description' => 'Invalid business inputs'],
            ],
        ];
        if (in_array($key, ['librefinance:report#generalLedger', 'librefinance:report#generalLedgerExport'], true)) {
            $operation['responses']['429'] = [
                'description' => 'Workspace ledger query budget exhausted; retry without changing snapshot or cursor',
                'headers' => ['Retry-After' => ['schema' => ['type' => 'integer', 'const' => 5]]],
            ];
        }
        if ($key === 'librefinance:evidence#download') {
            // Never anonymous: Basic credentials, or the client's already-authenticated cookie
            // jar (described in text; no cookie name is declared) without a CSRF token.
            $operation['security'] = [['NextcloudAppPassword' => []]];
            $operation['description'] .= ' Authentication: Basic credentials, or the signed-in Nextcloud session carried by the client\'s existing authenticated cookie jar; no request token is needed and the operation is never anonymous.';
            // Original bytes, never JSON; error responses keep their descriptions.
            // Raw bytes of any type: an empty Media Type Object, no string schema.
            $operation['responses'][$resultCode]['content'] = ['application/octet-stream' => (object)[]];
            $operation['responses'][$resultCode]['headers'] = [
                'Cache-Control' => ['required' => true, 'description' => 'Must contain both the private and the no-store directives, in any order.', 'schema' => ['type' => 'string', 'pattern' => '^(?=(?:(?:[^",]|"(?:[^"\\\\]|\\\\.)*")*,)*\s*[Pp][Rr][Ii][Vv][Aa][Tt][Ee]\s*(?:,|$))(?=(?:(?:[^",]|"(?:[^"\\\\]|\\\\.)*")*,)*\s*[Nn][Oo]-[Ss][Tt][Oo][Rr][Ee]\s*(?:,|$)).*$', 'example' => 'private, no-store']],
                'X-Content-Type-Options' => ['required' => true, 'schema' => ['type' => 'string', 'enum' => ['nosniff']]],
                'Content-Disposition' => ['required' => true, 'description' => 'Attachment disposition (the file name is not part of the contract)', 'schema' => ['type' => 'string', 'pattern' => '^[Aa][Tt][Tt][Aa][Cc][Hh][Mm][Ee][Nn][Tt]\s*(;.*)?$']],
            ];
            // HEAD is dispatched to this GET route by the router: described in prose only (it is not a
            // response of the GET operation).
            $operation['description'] .= ' Once the framework checks (authentication, strict cookie) pass, the action refuses a HEAD request to this route with 405 and Allow: GET; a HEAD request never transfers bytes and never writes a download audit record.';
            // Unavailable evidence is a JSON error body, not bytes.
            $operation['responses']['409'] = [
                'description' => 'Evidence unavailable (changed, deleted, revoked, unshared, hash mismatch or a derivative reference, which is never downloadable)',
                'content' => ['application/json' => ['schema' => [
                    'type' => 'object',
                    'properties' => ['error' => ['type' => 'string', 'enum' => ['evidence_unavailable']]],
                    'required' => ['error'],
                    'additionalProperties' => false]]],
            ];
        }
        if (str_starts_with($key, 'librefinance:evidence#')) {
            // Only the download returns 409 (evidence_unavailable, declared above): link, read and
            // revoke never answer a conflict, so the generic one is not published for them.
            if ($key !== 'librefinance:evidence#download') {
                unset($operation['responses']['409']);
            }
            // Evidence operations document the framework's unauthenticated rejection.
            // Framework rejection carries only "message"; the controller path carries "error".
            $operation['responses']['401'] = [
                'description' => 'Authentication required: rejected credentials (the framework answers with the JSON message, or with an HTML page for a client that accepts HTML) or the controller authentication_required error',
                'content' => [
                    'application/json' => ['schema' => ['oneOf' => [
                        ['type' => 'object',
                            'properties' => ['message' => ['type' => 'string']],
                            'required' => ['message'],
                            'additionalProperties' => false],
                        ['type' => 'object',
                            'properties' => ['error' => ['type' => 'string', 'enum' => ['authentication_required']]],
                            'required' => ['error'],
                            'additionalProperties' => false],
                    ]]],
                    'text/html' => ['schema' => ['type' => 'string']],
                ],
            ];
            // Authentication throttling happens in the front controller before any action runs.
            $operation['responses']['429'] = [
                'description' => 'Authentication throttled: repeated rejected credentials (for example an expired app password) reached the brute-force threshold before the action ran. The front controller answers with a JSON message, or with an HTML error page for a client whose Accept header includes html. Distinct from the 401 contract.',
                'content' => [
                    'application/json' => ['schema' => [
                        'type' => 'object',
                        'properties' => ['message' => ['type' => 'string']],
                        'required' => ['message'],
                        'additionalProperties' => false]],
                    'text/html' => ['schema' => ['type' => 'string']],
                ],
            ];
            // Capability denial from the controller (the framework's app-access denial is a 412).
            $operation['responses']['403'] = [
                'description' => 'Authenticated user cannot perform this operation (controller capability denial, with error), or the framework rejects the request before the controller runs, for example an app password scoped away from this app: a request whose Accept header includes html receives a 403 with no body, any other request receives the JSON message',
                'content' => ['application/json' => ['schema' => ['oneOf' => [
                    ['type' => 'object',
                        'properties' => ['error' => ['type' => 'string', 'enum' => ['permission_denied']]],
                        'required' => ['error'],
                        'additionalProperties' => false],
                    ['type' => 'object',
                        'properties' => ['message' => ['type' => 'string']],
                        'required' => ['message'],
                        'additionalProperties' => false],
                ]]]],
            ];
            // The framework denies an app that is not enabled for the user with 412 before the
            // controller runs, on every evidence route (the download is exempt from CSRF only).
            $operation['responses']['412'] = [
                'description' => 'The app is not enabled for the user (framework denial). API clients receive the JSON message; a browser requesting HTML receives the framework error page.',
                'content' => [
                    'application/json' => ['schema' => [
                        'type' => 'object',
                        'properties' => ['message' => ['type' => 'string']],
                        'required' => ['message'],
                        'additionalProperties' => false]],
                    'text/html' => ['schema' => ['type' => 'string']],
                ],
            ];
            // Typed validation error body: the codes EvidenceController::failure() can emit.
            $operation['responses']['422'] = [
                'description' => 'Invalid business inputs',
                'content' => ['application/json' => ['schema' => [
                    'type' => 'object',
                    'properties' => ['error' => ['type' => 'string', 'enum' => [
                        'invalid_evidence_reference', 'invalid_evidence_hash',
                        'invalid_evidence_kind', 'evidence_too_large', 'invalid_request']]],
                    'required' => ['error'],
                    'additionalProperties' => false]]],
            ];
        }
        if (str_starts_with($key, 'librefinance:evidence#')) {
            // Typed 404 body: the codes EvidenceController::failure() maps to 404 for this operation.
            $operation['responses']['404'] = [
                'description' => 'Company not visible or resource unavailable',
                'content' => ['application/json' => ['schema' => [
                    'type' => 'object',
                    'properties' => ['error' => ['type' => 'string', 'enum' =>
                        $key === 'librefinance:evidence#link'
                            ? ['space_not_found', 'file_not_found', 'evidence_not_found']
                            : ['space_not_found', 'evidence_not_found']]],
                    'required' => ['error'],
                    'additionalProperties' => false]]],
            ];
        }
        if (str_starts_with($key, 'librefinance:evidence#')) {
            // Browser navigation (HTML Accept) is redirected to sign-in by the framework
            // before any CSRF check, for every evidence action; other requests get the 401 above.
            $operation['responses']['303'] = [
                'description' => 'Two cases. (1) Signed-out browser navigation (Accept includes html) is redirected to the sign-in page; a request that sends a session cookie without the lax same-site cookie is first redirected to the same URL (302) and then follows this rule only if the follow-up request still matches an evidence route (a client may turn a redirected POST into a GET). Signed-out requests whose Accept header does not include html receive 401.'
                    . ' (2) A signed-in client that fails the strict-cookie check is redirected to the Nextcloud root and the action did not run'
                    . ($key === 'librefinance:evidence#download'
                        ? ' (the download is exempt from the CSRF token but separately requires the strict cookie for ordinary browser-session requests that do not send OCS-APIRequest: true: such a request that fails that check does not run the action and writes no download audit record; Basic-credential requests carry no session cookie and are not affected); a redirect-following client must base its decision on the final response: a successful download after following the redirect is complete and must not be repeated; if the client stops at the redirect or ends on the root page, restore the lax and strict cookies and resend the original request'
                        : (in_array($key, ['librefinance:evidence#link', 'librefinance:evidence#revoke'], true)
                            ? '; a redirect-following client must base its decision on the final response: a preserved POST that returns an evidence success response (including a redacted 201) is complete and must not be repeated; if the client stops at the redirect, ends on the root page or the POST became a GET, restore the lax and strict cookies and resend the original POST'
                            : '; if the client followed the redirect and received a successful evidence response, accept it; otherwise restore the lax and strict cookies and resend the original request')),
                'headers' => ['Location' => ['required' => true, 'schema' => ['type' => 'string']]],
            ];
            // A valid request token without the same-site cookie is redirected before the action runs.
            $operation['responses']['302'] = [
                'description' => in_array($key, ['librefinance:evidence#link', 'librefinance:evidence#revoke'], true)
                    ? 'The same-site cookie is missing: the action did not run. A redirect-following client may turn this POST into a GET, so the mutation is not applied; if the client followed the redirect with the POST preserved and received an evidence success response (including a redacted 201), accept it and do not repeat it; otherwise (redirect not followed or POST rewritten to GET) refresh the cookie jar and retry the original request'
                    : 'The same-site cookie is missing: the action did not run at this response; if the client followed the redirect and received a successful evidence response (for a download, the file), accept it and do not repeat the request; otherwise refresh the cookie jar and retry the original request',
                'headers' => ['Location' => ['required' => true, 'schema' => ['type' => 'string']]],
            ];
        }
        if (in_array($key, ['librefinance:evidence#link', 'librefinance:evidence#read',
            'librefinance:evidence#revoke'], true)) {
            // CSRF protection stays on: a request with neither OCS-APIRequest nor a valid
            // request token is rejected by the framework middleware with a JSON message.
            $operation['responses']['412'] = [
                'description' => 'The app is not enabled for the user, or the CSRF check failed because neither the OCS-APIRequest header nor a valid request token was sent. API clients receive the JSON message; a signed-in browser requesting HTML receives the framework error page. A failed strict-cookie check may redirect instead.',
                'content' => [
                    'application/json' => ['schema' => [
                        'type' => 'object',
                        'properties' => ['message' => ['type' => 'string']],
                        'required' => ['message'],
                        'additionalProperties' => false]],
                    'text/html' => ['schema' => ['type' => 'string']],
                ],
            ];
            // Basic authentication and the OCS-APIRequest header form one requirement (both
            // must be sent); the browser-session request token is the separate alternative.
            $operation['security'] = [
                ['NextcloudAppPassword' => [], 'OcsApiRequest' => []],
            ];
            $operation['parameters'][] = [
                'name' => 'OCS-APIRequest', 'in' => 'header',
                'required' => false, 'schema' => ['type' => 'boolean', 'const' => true],
                'description' => 'Documented client recipe for app-password (Basic) clients: send OCS-APIRequest: true. The framework CSRF check stays enabled and rejects the request before the action runs when neither accepted mechanism passes (a non-empty OCS-APIRequest header, or a valid Nextcloud requesttoken from a signed-in browser session), so the header is not unconditionally required by the schema. A non-empty OCS-APIRequest passes the check without any token being selected. For a request without OCS-APIRequest the framework validates a single requesttoken, taken in the order query string, form body, then header: a stale query or form token is rejected even when the header token is valid, so such browser clients must omit stale query and form tokens. Not used by the explicit download operation.',
            ];
        }
        if ($body !== null) {
            $fields = $parse($body);
            $operation['requestBody'] = [
                'required' => $key !== 'librefinance:invoice#issue',
                'content' => ['application/json' => [
                    'schema' => ['type' => 'object',
                        'properties' => $fields['properties'],
                        'required' => $fields['required'],
                        'additionalProperties' => false],
                ]],
            ];
            if ($key === 'librefinance:evidence#link') {
                // Exactly the shapes the server accepts: an original (kind absent or
                // original, no derivativeId) or a derivative (kind and derivativeId).
                $base = $operation['requestBody']['content']['application/json']['schema'];
                $base['properties']['fileId']['minimum'] = 1;
                $base['properties']['fileId']['format'] = 'int64';
                $base['properties']['fileId']['description'] = 'Resource limits on a JSON number literal, each answered with 422 invalid_evidence_reference before normalization: more than 100000 integer-part digits, more than 100000 fractional digits after trailing fractional zeros are trimmed (excess trailing zeros are trimmed first and do not count), or an exponent of magnitude above 100000. Clients must parse and serialize file IDs above 9007199254740991 (Number.MAX_SAFE_INTEGER) losslessly, for example with a BigInt-aware or decimal-preserving JSON codec: a client that first converts the ID to an IEEE 754 double sends a different ID, which the server cannot recover.';
                // Compatibility exception outside the closed schema: the server tolerates and
                // ignores a body member named spaceId; the workspace of the URL always wins.
                // Declared so a request validator accepts what the server accepts; never read.
                $base['properties']['spaceId'] = ['description' =>
                    'Compatibility member: accepted and ignored; the workspace in the URL always wins.'];
                // Largest value a native 64-bit PHP integer (and the server's exact conversion) supports.
                $base['properties']['fileId']['maximum'] = 9223372036854775807;
                // The same bounded token the server enforces (EvidenceReference::TOKEN).
                $token = ['type' => 'string', 'minLength' => 1, 'maxLength' => 96,
                    'pattern' => '^[A-Za-z0-9][A-Za-z0-9_.:-]{0,95}$'];
                $base['properties']['subjectType'] = $token;
                $base['properties']['subjectId'] = $token;
                $original = $base;
                $original['properties']['kind'] = ['type' => 'string', 'enum' => ['original']];
                $original['properties']['derivativeId'] = ['type' => 'null'];
                $derivative = $base;
                $derivative['properties']['kind'] = ['type' => 'string', 'enum' => ['derivative']];
                $derivative['properties']['derivativeId'] = $token + ['description' =>
                    'The evidenceId of an active original reference in the same workspace with the same subjectType and subjectId; it is not a file ID. The actor also needs native read access to that original file that permits download (a view-only share does not count). Otherwise the link is rejected with 404 evidence_not_found.'];
                $derivative['required'] = array_values(array_unique([...$base['required'], 'kind', 'derivativeId']));
                $operation['requestBody']['content']['application/json']['schema'] =
                    ['oneOf' => [$original, $derivative]];
            }
        }
        if (in_array($key, ['librefinance:space#share', 'librefinance:space#unshare'], true)) {
            $operation['responses']['428'] = [
                'description' => 'A SaaS internal grant mutation requires the current grant revision',
            ];
        }
        if ($key === 'librefinance:mcp#handle') {
            $operation['parameters'][] = [
                'name' => 'MCP-Protocol-Version', 'in' => 'header',
                'required' => true, 'schema' => [
                    'type' => 'string', 'const' => '2025-06-18'],
            ];
            $operation['parameters'][] = [
                'name' => 'OCS-APIREQUEST', 'in' => 'header',
                'required' => true, 'schema' => ['type' => 'string', 'const' => 'true'],
            ];
            $operation['x-read-only-tools'] = true;
        }
        if ($key === 'librefinance:invoice#recordOriginIdentity') {
            // Replay of an identical mapping is a successful 200; creation stays 201.
            $operation['responses']['200'] = [
                'description' => 'Identical mapping already recorded (replay); nothing created',
                'content' => $operation['responses'][$resultCode]['content'],
            ];
        }
        if ($key === 'librefinance:ai#analyze') {
            $operation['responses']['503'] = [
                'description' => 'No Nextcloud TaskProcessing provider configured',
            ];
        }
        if (isset($spec['paths'][$path][$method])) {
            throw new RuntimeException('Duplicate method + route ' . $method . $path);
        }
        $spec['paths'][$path][$method] = $operation;
        ++$operationCount;
    }
}
ksort($spec['paths']);
foreach ($spec['paths'] as &$entry) {
    ksort($entry);
}
unset($entry);
$json = json_encode($spec, JSON_THROW_ON_ERROR
    | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
$output = $core . '/openapi.json';
if ($includeExtensions) {
    // Verify optional contracts separately, without shipping their paths in core.
    if ($operationCount < 2 || !array_filter(array_keys($spec['paths']),
        static fn(string $path): bool => str_starts_with($path, '/librefinance_nfse/api/'))) {
        throw new RuntimeException('No optional NFS-e API routes were extracted');
    }
    echo 'Validated ' . $operationCount . ' combined core and extension route contracts' . PHP_EOL;
} elseif (in_array('--stdout', $argv, true)) {
    echo $json;
} elseif (in_array('--check', $argv, true)) {
    if (!is_file($output) || file_get_contents($output) !== $json) {
        fwrite(STDERR, "OpenAPI route/contract drift: regenerate openapi.json\n");
        exit(1);
    }
    echo 'OpenAPI matches ' . $operationCount . ' actual Nextcloud core API routes' . PHP_EOL;
} else {
    if (file_put_contents($output, $json) === false) {
        throw new RuntimeException('Cannot write application-root openapi.json');
    }
    echo 'Wrote app-root OpenAPI schema for ' . $operationCount . ' API operations' . PHP_EOL;
}
