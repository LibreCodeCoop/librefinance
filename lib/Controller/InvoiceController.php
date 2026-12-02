<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use DomainException;
use OCA\LibreFinance\Domain\Invoicing\InvoiceService;
use OCA\LibreFinance\Domain\Invoicing\OriginIdentityService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 *
 * @psalm-type LibreFinanceOriginIdentity = array{
 *     id: int,
 *     sourceNamespace: string,
 *     sourceCompany: string,
 *     resource: string,
 *     sourceRecordId: string,
 *     invoiceId: int,
 *     recordedBy: string,
 *     recordedAt: int,
 * }
 *
 * @psalm-type LibreFinanceOriginState = array{
 *     status: 'verified'|'unknown',
 *     identities: list<LibreFinanceOriginIdentity>,
 * }
 *
 * @psalm-type LibreFinanceDuplicateOriginMatch = array{
 *     invoiceId: int,
 *     identity: LibreFinanceOriginIdentity,
 * }
 *
 * @psalm-type LibreFinanceDuplicateEvidence = array{
 *     kind: string,
 *     contactId: ?int,
 *     currency: string,
 *     reference: ?string,
 *     issueOn: ?string,
 *     totalMinor: ?int,
 *     dateToleranceDays: int,
 * }
 *
 * @psalm-type LibreFinanceDuplicateCandidate = array{
 *     id: int,
 *     reference: string,
 *     kind: string,
 *     contactId: int,
 *     currency: string,
 *     status: string,
 *     issueOn: string,
 *     totalMinor: int,
 *     matchReasons: list<string>,
 *     classification: 'possible_duplicate',
 *     origin: LibreFinanceOriginState,
 * }
 *
 * @psalm-type LibreFinanceDuplicateCandidates = array{
 *     contractVersion: int,
 *     knownDocumentId: ?int,
 *     originIdentityStatus: 'verified_exact'|'not_found'|'not_supplied'|'verified'|'unknown',
 *     originMatch: ?LibreFinanceDuplicateOriginMatch,
 *     knownDocumentOrigin: ?LibreFinanceOriginState,
 *     evidence: LibreFinanceDuplicateEvidence,
 *     status: 'candidates'|'no_candidate'|'incomplete_evidence',
 *     candidates: list<LibreFinanceDuplicateCandidate>,
 *     nextAfterId: ?int,
 * }
 *
 * @psalm-type LibreFinanceOriginIdentityRecorded = array{
 *     replayed: bool,
 *     identity: LibreFinanceOriginIdentity,
 * }
 *
 * @psalm-type LibreFinanceOriginIdentityMatch = array{
 *     status: 'verified',
 *     invoiceId: int,
 *     identity: LibreFinanceOriginIdentity,
 * }
 *
 * @psalm-type LibreFinanceInvoiceDraftUpdated = array{
 *     id: int,
 *     number: string,
 *     status: 'draft',
 *     version: int,
 *     currency: string,
 *     country: string,
 *     region: ?string,
 *     subtotalMinor: int,
 *     taxMinor: int,
 *     withheldMinor: int,
 *     totalMinor: int,
 * }
 *
 * @psalm-type LibreFinanceInvoiceDraftRemoved = array{
 *     id: int,
 *     number: string,
 *     status: 'removed',
 *     version: int,
 *     disposition: string,
 * }
 *
 * @psalm-type LibreFinanceInvoiceIssued = array{
 *     id: int,
 *     status: 'issued',
 *     isFiscalDocument: bool,
 * }
 */
final class InvoiceController extends Controller {
    public function __construct(string $appName,IRequest $request,private InvoiceService $service,
        private OriginIdentityService $origins) {
        parent::__construct($appName,$request);
    }
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/invoices')]
    public function index(int $spaceId,int $afterId=0,string $kind='',string $status='',string $issueFrom='',string $issueThrough=''):JSONResponse {
        return $this->respond(fn()=>$this->service->list($spaceId,$afterId,$kind,$status,$issueFrom,$issueThrough));
    }
    /**
     * Read-only advisory duplicate candidates and exact origin match
     *
     * Never creates, cancels, settles, merges or deletes documents. A number or
     * reference is never an origin identity; the origin key is optional, must be
     * complete and is rejected together with invoiceId.
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Known native document whose evidence is used (detail mode)
     * @param string $kind Document kind (invoice or bill)
     * @param int $contactId Party identifier
     * @param string $reference Document reference
     * @param string $issueOn Issue date (YYYY-MM-DD)
     * @param string $totalMinor Exact total in minor units
     * @param int $afterId Cursor (last candidate id of the previous page)
     * @param string $sourceNamespace Origin source namespace (all four origin parts or none)
     * @param string $sourceCompany Origin source company
     * @param string $resource Origin document resource
     * @param string $sourceRecordId Origin source record identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceDuplicateCandidates, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Candidates, exact origin match or incomplete evidence
     * 401: Authentication required
     * 403: Capability invoice.read denied
     * 404: Workspace, document or contact not found
     * 422: Invalid or partial evidence
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/invoice-duplicate-candidates')]
    public function duplicateCandidates(int $spaceId, int $invoiceId = 0, string $kind = '',
        int $contactId = 0, string $reference = '', string $issueOn = '',
        string $totalMinor = '', int $afterId = 0, string $sourceNamespace = '',
        string $sourceCompany = '', string $resource = '', string $sourceRecordId = ''): JSONResponse {
        return $this->respond(fn() => $this->service->duplicateCandidates(
            $spaceId, $invoiceId, $kind, $contactId, $reference, $issueOn, $totalMinor, $afterId,
            $sourceNamespace, $sourceCompany, $resource, $sourceRecordId));
    }
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/invoices/{invoiceId}')]
    public function show(int $spaceId,int $invoiceId):JSONResponse {
        return $this->respond(fn()=>$this->service->show($spaceId,$invoiceId));
    }
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/invoices')]
    public function create(int $spaceId,string $number,string $kind,int $contactId,
        string $issueOn,string $dueOn,array $lines,string $country,?string $region=null,
        array $customFields=[]):JSONResponse {
        return $this->respond(fn()=>$this->service->create($spaceId,$number,$kind,
            $contactId,$issueOn,$dueOn,$lines,$country,$region,$customFields),201);
    }
    /**
     * Correct a draft invoice or bill (revisioned, draft-only)
     *
     * Totals are recomputed from the validated lines. The number, kind and ID
     * never change. A stale expectedVersion is rejected before any write.
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Draft document identifier
     * @param int $expectedVersion Draft revision the caller reviewed (required; validated from the raw request)
     * @param int $contactId Party identifier
     * @param string $issueOn Issue date (YYYY-MM-DD)
     * @param string $dueOn Due date (YYYY-MM-DD)
     * @param list<array<string,mixed>> $lines Document lines
     * @param string $country Tax country
     * @param string|null $region Tax region
     * @param array<string,mixed> $customFields Custom field values
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvoiceDraftUpdated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Draft updated
     * 401: Authentication required
     * 403: Capability invoice.manage denied
     * 404: Workspace, document or contact not found
     * 409: invoice_concurrent_change for a stale revision of a still-draft document; invoice_not_draft when it is no longer a draft
     * 422: Invalid data
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/invoices/{invoiceId}')]
    public function update(int $spaceId,int $invoiceId,?int $expectedVersion,int $contactId,
        string $issueOn,string $dueOn,array $lines,string $country,?string $region=null,
        array $customFields=[]):JSONResponse {
        return $this->respond(function() use($spaceId,$invoiceId,$contactId,$issueOn,$dueOn,$lines,$country,$region,$customFields){
            $expectedVersion=$this->rawExpectedVersion(false);
            return $this->service->update($spaceId,$invoiceId,(int)$expectedVersion,
                $contactId,$issueOn,$dueOn,$lines,$country,$region,$customFields);
        });
    }
    /**
     * Remove a draft from the active worklist (audited tombstone, never a physical delete)
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Draft document identifier
     * @param int $expectedVersion Draft revision the caller reviewed (required; validated from the raw request)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvoiceDraftRemoved, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Draft removed
     * 401: Authentication required
     * 403: Capability invoice.manage denied
     * 404: Workspace or document not found
     * 409: invoice_concurrent_change for a stale revision of a still-draft document; invoice_not_draft when no longer a draft; invoice_has_dependents or invoice_dependency_unknown when dependent evidence exists
     * 422: Invalid expectedVersion
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/invoices/{invoiceId}')]
    public function remove(int $spaceId,int $invoiceId,?int $expectedVersion):JSONResponse {
        return $this->respond(function() use($spaceId,$invoiceId){
            return $this->service->remove($spaceId,$invoiceId,(int)$this->rawExpectedVersion(false));
        });
    }
    /**
     * Issue a draft (creates the payable or receivable obligation once; no journal entry is posted)
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Draft document identifier
     * @param int|null $expectedVersion Optional draft revision the approver reviewed
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvoiceIssued, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Draft issued
     * 401: Authentication required
     * 403: Capability invoice.issue denied
     * 404: Workspace or document not found
     * 409: invoice_concurrent_change for a stale revision of a still-draft document; invoice_not_draft when no longer a draft
     * 422: Invalid expectedVersion
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/issue')]
    public function issue(int $spaceId,int $invoiceId,?int $expectedVersion=null):JSONResponse {
        return $this->respond(fn()=>$this->service->issue($spaceId,$invoiceId,$this->rawExpectedVersion(true)));
    }
    /**
     * Nextcloud casts scalar int parameters with settype(), turning malformed
     * input into 0. Validate the raw request value so only a decimal integer
     * (0 included) is ever treated as a revision.
     */
    private function rawExpectedVersion(bool $optional):?int {
        $params=$this->request->getParams();
        if(!array_key_exists('expectedVersion',$params)){
            if($optional){return null;}
            throw new DomainException('invalid_expected_version');
        }
        $raw=$params['expectedVersion'];
        if($raw===null){throw new DomainException('invalid_expected_version');}
        if(is_int($raw)&&$raw>=0){return $raw;}
        if(is_string($raw)&&preg_match('/^\d{1,18}\z/',$raw)===1){return (int)$raw;}
        throw new DomainException('invalid_expected_version');
    }
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/allocations')]
    public function allocate(int $spaceId,int $invoiceId,int $bankAccountId,
        int $journalId,int $amountMinor):JSONResponse {
        return $this->respond(fn()=>$this->service->allocate($spaceId,$invoiceId,
            $bankAccountId,$journalId,$amountMinor),201);
    }
    /**
     * Record a verified origin identity for a native document (idempotent replay)
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Native document identifier
     * @param string $sourceNamespace Trusted source namespace
     * @param string $sourceCompany Source company identifier
     * @param string $resource Source document resource type
     * @param string $sourceRecordId Source record identifier
     * @return JSONResponse<Http::STATUS_OK|Http::STATUS_CREATED, LibreFinanceOriginIdentityRecorded, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Identical mapping already recorded (replay)
     * 201: Identity recorded
     * 401: Authentication required
     * 403: Capability invoice.manage denied
     * 404: Workspace or document not found
     * 409: Identity or document already mapped differently
     * 422: Invalid identity component
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/origin-identity')]
    public function recordOriginIdentity(int $spaceId,int $invoiceId,string $sourceNamespace,
        string $sourceCompany,string $resource,string $sourceRecordId):JSONResponse {
        $response=$this->respond(fn()=>$this->origins->record($spaceId,$invoiceId,
            $sourceNamespace,$sourceCompany,$resource,$sourceRecordId),201);
        $data=$response->getData();
        if($response->getStatus()===201 && is_array($data) && ($data['replayed']??false)===true){
            $response->setStatus(200);
        }
        return $response;
    }
    /**
     * Find the native document of an exact origin identity within one workspace
     *
     * @param int $spaceId Workspace identifier
     * @param string $sourceNamespace Trusted source namespace
     * @param string $sourceCompany Source company identifier
     * @param string $resource Source document resource type
     * @param string $sourceRecordId Source record identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceOriginIdentityMatch, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Exact match
     * 401: Authentication required
     * 403: Capability invoice.read denied
     * 404: Workspace or identity not found
     * 409: State conflict
     * 422: Invalid identity component
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/invoice-origin-identities')]
    public function originIdentities(int $spaceId,string $sourceNamespace,string $sourceCompany,
        string $resource,string $sourceRecordId):JSONResponse {
        return $this->respond(fn()=>$this->origins->lookup($spaceId,$sourceNamespace,
            $sourceCompany,$resource,$sourceRecordId));
    }
    private function respond(callable $fn,int $status=200):JSONResponse {
        try {return new JSONResponse($fn(),$status);}
        catch(DomainException $e){
            $code=$e->getMessage();
            return new JSONResponse(['error'=>$code],match($code){
                'invoice_not_found','space_not_found','module_not_found',
                'contact_not_found','tax_rule_not_found','bank_account_not_found',
                'journal_posting_not_found','origin_identity_not_found'=>404,
                'permission_denied','module_disabled'=>403,
                'invoice_not_draft','invoice_concurrent_change','invoice_overpayment',
                'invoice_not_issued','invoice_number_conflict','journal_already_allocated',
                'account_reference_busy',
                'journal_already_claimed','journal_not_available',
                'invoice_obligation_unlinked', 'invoice_obligation_mismatch',
                'invoice_already_linked','origin_identity_conflict',
                'invoice_has_dependents','invoice_dependency_unknown' => 409,
                'authentication_required'=>401,
                default=>422,
            });
        }
    }
}
