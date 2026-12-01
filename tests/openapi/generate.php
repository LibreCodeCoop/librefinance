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
if (in_array('--native-pilot', $argv, true)) {
    /*
     * TRANSITIONAL (issue #183). Strict check of the native Nextcloud extractor
     * on RateHistoryController only. It never writes openapi.json and is removed
     * at the final native cutover; it is not a second permanent generator.
     */
    exit(nativePilot($core, $project));
}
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
    'librefinance:item#create' => 'sku:s!,name:s!,kind:s!,unitPriceMinor:i!,description:s,customFields:object',
    'librefinance:item#update' => 'name:s,kind:s,sku:s,unitPriceMinor:i,description:s,active:b,customFields:object',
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
        'number:s!,kind:s!,contactId:i!,issueOn:date!,dueOn:date!,country:s!,region:s,lines:array!,customFields:object',
    'librefinance:paymentWorkflow#invoice' =>
        'bankAccountId:i!,counterAccountId:i!,amountMinor:i!,paidOn:date!,operationKey:s!',
    'librefinance:paymentWorkflow#obligation' =>
        'bankAccountId:i!,counterAccountId:i!,amountMinor:i!,paidOn:date!,operationKey:s!',
    'librefinance:paymentWorkflow#existing' =>
        'bankAccountId:i!,journalId:i!,amountMinor:i!,paidOn:date!,operationKey:s!',
    'librefinance:invoice#allocate' =>
        'journalId:i!,bankAccountId:i!,amountMinor:i!',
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
    'librefinance:bankAccountLogo#delete',
    'librefinance:paymentMethod#delete',
    'librefinance:savedReport#deletePermanently',
    'librefinance:journal#reverse',
    'librefinance:obligation#cancel',
    'librefinance:invoice#issue',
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
    'librefinance:invoice#index' => 'afterId:i,kind:s,status:s,issueFrom:date,issueThrough:date',
    'librefinance:invoice#duplicateCandidates' => 'invoiceId:i,kind:s,contactId:i,reference:s,issueOn:date,totalMinor:s,afterId:i',
    'librefinance_nfse:draft#index' => 'afterId:i',
];
$descriptions = [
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
            'sid' => ['type' => ['string', 'integer']],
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
            . 'Every route enforces Nextcloud identity and per-space roles. MCP is read-only; AI is consented.',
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
                    'currency' => ['type' => 'string', 'const' => 'BRL'],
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
                            'currency' => ['type' => 'string', 'const' => 'BRL'],
                        ],
                        'required' => ['id', 'code', 'name', 'class', 'currency'],
                    ],
                    'currency' => ['type' => 'string', 'const' => 'BRL'],
                    'currencyPrecision' => ['type' => 'integer', 'const' => 2],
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
    'librefinance:contact#create' => 'ContactRecord',
    'librefinance:contact#update' => 'ContactRecord',
    'librefinance:space#index' => 'CurrencySpaceList',
    'librefinance:space#archived' => 'CurrencySpaceList',
    'librefinance:saasWorkspace#index' => 'CurrencyManagedWorkspaceList',
    'librefinance:account#index' => 'CurrencyAccountList',
    'librefinance:journal#create' => 'JournalPosted',
    'librefinance:ai#preview' => 'AiPreview',
    'librefinance:ai#analyze' => 'AiTaskQueued',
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

/** Strip the server prefix so legacy and native paths are comparable. */
function pilotPath(string $path): string {
    foreach (['/index.php', '/apps'] as $prefix) {
        if (str_starts_with($path, $prefix . '/')) {
            $path = substr($path, strlen($prefix));
        }
    }
    return $path;
}

/** @param array<string,mixed> $doc @param array<string,mixed> $schema @return array<string,mixed> */
function pilotResolve(array $doc, array $schema): array {
    for ($depth = 0; isset($schema['$ref']) && $depth < 10; ++$depth) {
        $name = substr((string)$schema['$ref'], strlen('#/components/schemas/'));
        $schema = $doc['components']['schemas'][$name] ?? [];
    }
    return $schema;
}

/** Non-null JSON types of a schema, flattening anyOf/oneOf/allOf. @return list<string> */
function pilotTypes(array $schema): array {
    $types = array_map('strval', (array)($schema['type'] ?? []));
    foreach (['anyOf', 'oneOf', 'allOf'] as $key) {
        foreach ($schema[$key] ?? [] as $child) {
            $types = [...$types, ...pilotTypes((array)$child)];
        }
    }
    $types = array_values(array_unique(array_diff($types, ['null'])));
    sort($types);
    return $types;
}

/**
 * Normalized operation view: parameters, body fields, statuses.
 *
 * @param array<string,mixed> $doc
 * @param array<string,mixed> $operation
 * @return array<string,mixed>
 */
function pilotView(array $doc, array $operation): array {
    $parameters = [];
    foreach ($operation['parameters'] ?? [] as $parameter) {
        $parameters[$parameter['in'] . ':' . $parameter['name']] = [
            'required' => (bool)($parameter['required'] ?? false),
            'types' => pilotTypes((array)($parameter['schema'] ?? [])),
        ];
    }
    ksort($parameters);
    $body = ['properties' => [], 'required' => []];
    $schema = $operation['requestBody']['content']['application/json']['schema'] ?? null;
    if (is_array($schema)) {
        $schema = pilotResolve($doc, $schema);
        foreach ($schema['properties'] ?? [] as $name => $property) {
            $body['properties'][$name] = pilotTypes(pilotResolve($doc, (array)$property));
        }
        ksort($body['properties']);
        $body['required'] = array_values((array)($schema['required'] ?? []));
        sort($body['required']);
    }
    $success = [];
    $errors = [];
    $shape = null;
    $headers = [];
    foreach ($operation['responses'] ?? [] as $status => $response) {
        $status = (string)$status;
        if ($status[0] === '2') {
            $success[] = $status;
            $content = $response['content']['application/json']['schema'] ?? null;
            $shape = is_array($content) ? pilotResolve($doc, $content) : null;
            $headers = array_keys((array)($response['headers'] ?? []));
        } else {
            $errors[] = $status;
        }
    }
    sort($success);
    sort($errors);
    return compact('parameters', 'body', 'success', 'errors', 'shape', 'headers');
}

/** Run the strict native extractor on a throwaway projection and compare. */
function nativePilot(string $core, string $project): int {
    $failures = [];
    $base = (string)(getenv('LF_PILOT_TMP') ?: '');
    if ($base === '') {
        $agent = (string)getenv('HOME') . '/projects/.tmp/agent-tmp';
        $base = is_dir($agent) ? $agent : sys_get_temp_dir();
    }
    $work = rtrim($base, '/') . '/lf-native-pilot-' . bin2hex(random_bytes(6));
    $cleanup = static function () use (&$work): void {
        if (!is_dir($work)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($work);
    };
    try {
        if (!mkdir($work . '/projection/lib/Controller', 0700, true)) {
            throw new RuntimeException('Cannot create pilot projection directory');
        }
        $copy = static function (string $from, string $to): void {
            if (!is_file($from) || !copy($from, $to)) {
                throw new RuntimeException('Cannot project ' . $from);
            }
        };
        mkdir($work . '/projection/appinfo', 0700, true);
        foreach (glob($core . '/appinfo/*') ?: [] as $file) {
            if (is_file($file)) {
                $copy($file, $work . '/projection/appinfo/' . basename($file));
            }
        }
        $copy($core . '/lib/Controller/RateHistoryController.php',
            $work . '/projection/lib/Controller/RateHistoryController.php');
        // Base class only, so the controller can be resolved; no behavior is read from it.
        $copy($core . '/lib/Controller/ApiController.php',
            $work . '/projection/lib/Controller/ApiController.php');
        $copy($core . '/lib/ResponseDefinitions.php', $work . '/projection/lib/ResponseDefinitions.php');

        $binary = $core . '/vendor-bin/openapi-extractor/vendor/bin/generate-spec';
        if (!is_file($binary)) {
            throw new RuntimeException('Missing ' . $binary
                . '; run: composer install --working-dir=vendor-bin/openapi-extractor');
        }
        $nativeFile = $work . '/native.json';
        // Strict: no --allow-missing-docs. Any non-zero exit fails the check.
        $process = proc_open([PHP_BINARY, $binary, $work . '/projection', $nativeFile],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start the native extractor');
        }
        $out = (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        if ($exit !== 0) {
            fwrite(STDERR, $out);
            throw new RuntimeException('Native extractor failed strict generation (exit ' . $exit . ')');
        }
        $native = json_decode((string)file_get_contents($nativeFile), true, 512, JSON_THROW_ON_ERROR);
        $legacy = json_decode((string)file_get_contents($core . '/openapi.json'), true, 512, JSON_THROW_ON_ERROR);

        // 1) FrontpageRoute metadata vs routes-expected.json.
        $routes = [];
        $actualNames = [];
        foreach (routesFromControllers('librefinance', $project, $core) as $route) {
            if (str_starts_with($route['name'], 'rateHistory#')) {
                $routes[] = $route['verb'] . ' /librefinance' . $route['url'];
                $actualNames[$route['verb'] . ' /apps/librefinance' . $route['url']]
                    = 'librefinance.ratehistory.' . substr($route['name'], strlen('rateHistory#'));
            }
        }
        sort($routes);
        $expected = json_decode((string)file_get_contents($core . '/tests/ci/routes-expected.json'),
            true, 512, JSON_THROW_ON_ERROR);
        $expectedNames = [];
        foreach ($expected['librefinance'] ?? [] as $entry) {
            if (str_starts_with((string)$entry['route'], 'librefinance.ratehistory.')) {
                $expectedNames[$entry['request'] . ' ' . $entry['path']] = $entry['route'];
            }
        }
        ksort($expectedNames);
        ksort($actualNames);
        if ($routes === [] || $expectedNames !== $actualNames) {
            $failures[] = 'FrontpageRoute metadata differs from tests/ci/routes-expected.json';
        }

        // 2) Native operations vs the current openapi.json and the routes.
        $nativeOps = [];
        foreach ($native['paths'] ?? [] as $path => $item) {
            foreach ($item as $method => $operation) {
                if (is_array($operation) && isset($operation['responses'])) {
                    $nativeOps[strtoupper($method) . ' ' . pilotPath($path)] = $operation;
                }
            }
        }
        $legacyOps = [];
        foreach ($legacy['paths'] ?? [] as $path => $item) {
            foreach ($item as $method => $operation) {
                $key = strtoupper($method) . ' ' . pilotPath($path);
                if (in_array($key, $routes, true)) {
                    $legacyOps[$key] = $operation;
                }
            }
        }
        ksort($nativeOps);
        ksort($legacyOps);
        if (array_keys($nativeOps) !== $routes || array_keys($legacyOps) !== $routes) {
            $failures[] = 'Operation set differs: native=' . implode(',', array_keys($nativeOps))
                . ' legacy=' . implode(',', array_keys($legacyOps)) . ' routes=' . implode(',', $routes);
        }
        foreach ($routes as $key) {
            if (!isset($nativeOps[$key], $legacyOps[$key])) {
                continue;
            }
            $n = pilotView($native, $nativeOps[$key]);
            $l = pilotView($legacy, $legacyOps[$key]);
            // Transitional, exactly-scoped legacy inaccuracies. Each is asserted on BOTH
            // sides, so any other drift still fails; remove with the final cutover.
            // (a) The legacy generator documents POST create as 201; the controller and
            //     tests/integration/currency-rate-history.php return and assert 200.
            if ($key === 'POST /librefinance/api/spaces/{spaceId}/exchange-rates') {
                if ($l['success'] !== ['201']) {
                    $failures[] = $key . ': legacy success status changed unexpectedly';
                }
                $l['success'] = ['200'];
            }
            // (b) Legacy marks sourceMinor required (the service answers 422 when absent);
            //     the PHP signature default makes the native query parameter optional.
            if ($key === 'GET /librefinance/api/spaces/{spaceId}/exchange-rates/{rateId}/preview') {
                if (($l['parameters']['query:sourceMinor']['required'] ?? null) !== true) {
                    $failures[] = $key . ': legacy sourceMinor requirement changed unexpectedly';
                }
                $l['parameters']['query:sourceMinor']['required'] = false;
            }
            // (c) The legacy list omits the 401 that the framework returns for anonymous callers.
            $legacyErrors = $l['errors'];
            $l['errors'] = array_values(array_unique([...$legacyErrors, '401']));
            sort($l['errors']);
            foreach (['parameters', 'body', 'success', 'errors', 'headers'] as $facet) {
                if ($n[$facet] !== $l[$facet]) {
                    $failures[] = $key . ': ' . $facet . ' differ native=' . json_encode($n[$facet])
                        . ' legacy=' . json_encode($l[$facet]);
                }
            }
            // Legacy bodies are the provisional open object; native must be a concrete object.
            if (($l['shape']['type'] ?? null) !== 'object' || ($n['shape']['type'] ?? null) !== 'object'
                || ($n['shape']['properties'] ?? []) === [] || ($n['shape']['required'] ?? []) === []) {
                $failures[] = $key . ': response shape is not a typed JSON object';
            }
        }
    } catch (Throwable $e) {
        $failures[] = $e->getMessage();
    } finally {
        $cleanup();
    }
    if ($failures !== []) {
        fwrite(STDERR, "Native OpenAPI pilot FAILED:\n- " . implode("\n- ", $failures) . "\n");
        return 1;
    }
    echo 'Native OpenAPI pilot matches ' . count($routes) . ' exchange-rate operations' . PHP_EOL;
    return 0;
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
            $isText = in_array($variable, ['uid', 'gid', 'moduleId', 'sourceId', 'environmentId'], true);
            $parameters[] = [
                'name' => $variable, 'in' => 'path', 'required' => true,
                'schema' => $isText ? ['type' => 'string']
                    : ['type' => 'integer', 'minimum' => 1],
            ];
        }
        foreach ($parse($query[$key] ?? '')['properties'] as $variable => $type) {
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
        if ($body !== null) {
            $fields = $parse($body);
            $operation['requestBody'] = [
                'required' => true,
                'content' => ['application/json' => [
                    'schema' => ['type' => 'object',
                        'properties' => $fields['properties'],
                        'required' => $fields['required'],
                        'additionalProperties' => false],
                ]],
            ];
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
