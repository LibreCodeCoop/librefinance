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
 * @psalm-import-type LibreFinanceCustomFieldValues from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoiceLineInput from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoiceList from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoiceDetail from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoiceDuplicateCandidates from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoiceCreated from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoiceIssued from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoiceAllocated from ResponseDefinitions
 * @psalm-import-type LibreFinanceOriginIdentityRecorded from ResponseDefinitions
 * @psalm-import-type LibreFinanceOriginIdentityMatch from ResponseDefinitions
 */
final class InvoiceController extends Controller {
    public function __construct(string $appName,IRequest $request,private InvoiceService $service,
        private OriginIdentityService $origins) {
        parent::__construct($appName,$request);
    }
    /**
     * List the invoices and bills of a workspace, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param int $afterId Cursor: only documents with a greater identifier
     * @param string $kind Optional kind filter: invoice or bill; empty for all
     * @param string $status Optional status filter: draft, issued, partially_paid, paid or attention; empty for all
     * @param string $issueFrom Optional inclusive first issue date (YYYY-MM-DD)
     * @param string $issueThrough Optional inclusive last issue date (YYYY-MM-DD)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvoiceList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of invoices
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid cursor, kind, status or period
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/invoices')]
    public function index(int $spaceId,int $afterId=0,string $kind='',string $status='',string $issueFrom='',string $issueThrough=''):JSONResponse {
        return $this->respond(fn()=>$this->service->list($spaceId,$afterId,$kind,$status,$issueFrom,$issueThrough));
    }
    /**
     * Look up advisory duplicate candidates for a document (read-only)
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Existing document to compare; 0 to use the explicit evidence below. A value greater than 0 excludes the explicit evidence fields kind, contactId, reference, issueOn and totalMinor (they are rejected with invalid_duplicate_evidence)
     * @param string $kind Document kind: invoice or bill
     * @param int $contactId Contact identifier
     * @param string $reference Document number
     * @param string $issueOn Issue date (YYYY-MM-DD)
     * @param string $totalMinor Exact total in minor units, as a decimal string
     * @param int $afterId Cursor: only candidates with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvoiceDuplicateCandidates, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Candidate lookup result
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace, module, document or contact not found
     * 422: Invalid evidence
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/invoice-duplicate-candidates')]
    public function duplicateCandidates(int $spaceId, int $invoiceId = 0, string $kind = '',
        int $contactId = 0, string $reference = '', string $issueOn = '',
        string $totalMinor = '', int $afterId = 0): JSONResponse {
        return $this->respond(fn() => $this->service->duplicateCandidates(
            $spaceId, $invoiceId, $kind, $contactId, $reference, $issueOn, $totalMinor, $afterId));
    }
    /**
     * Get an invoice with its lines, allocations and linked obligation
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Document identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvoiceDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Document detail
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace, module or document not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/invoices/{invoiceId}')]
    public function show(int $spaceId,int $invoiceId):JSONResponse {
        return $this->respond(fn()=>$this->service->show($spaceId,$invoiceId));
    }
    /**
     * Create a draft invoice or bill (no journal is posted, no fiscal document issued)
     *
     * @param int $spaceId Workspace identifier
     * @param string $number Document number, 2 to 80 characters (upper-cased)
     * @param string $kind Document kind: invoice or bill
     * @param int $contactId Active contact identifier
     * @param string $issueOn Issue date (YYYY-MM-DD)
     * @param string $dueOn Due date (YYYY-MM-DD), not before the issue date
     * @param list<LibreFinanceInvoiceLineInput> $lines One to 20 lines; quantities and amounts are integers in minor units
     * @param string $country ISO 3166-1 alpha-2 country
     * @param ?string $region Optional region code
     * @param LibreFinanceCustomFieldValues $customFields Custom field values keyed by field identifier
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceInvoiceCreated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Draft created
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace, module, contact or tax rule not found
     * 409: Document number already used for this kind
     * 422: Invalid number, kind, jurisdiction, dates, lines, totals or custom fields
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/invoices')]
    public function create(int $spaceId,string $number,string $kind,int $contactId,
        string $issueOn,string $dueOn,array $lines,string $country,?string $region=null,
        array $customFields=[]):JSONResponse {
        return $this->respond(fn()=>$this->service->create($spaceId,$number,$kind,
            $contactId,$issueOn,$dueOn,$lines,$country,$region,$customFields),201);
    }
    /**
     * Issue a draft and create its linked receivable or payable
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Document identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvoiceIssued, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Document issued
     * 401: Authentication required
     * 403: Capability invoice.issue denied or module disabled
     * 404: Workspace, module or document not found
     * 409: Document is not a draft, already linked, or changed concurrently
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/issue')]
    public function issue(int $spaceId,int $invoiceId):JSONResponse {
        return $this->respond(fn()=>$this->service->issue($spaceId,$invoiceId));
    }
    /**
     * Link an existing bank journal to an issued document as a payment allocation
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Document identifier
     * @param int $bankAccountId Bank account identifier
     * @param int $journalId Posted journal identifier
     * @param int $amountMinor Allocated amount in minor units
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceInvoiceAllocated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Allocation recorded
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace, module, document, bank account or journal posting not found
     * 409: Not issued, overpayment, journal already allocated or claimed, or concurrent change
     * 422: Invalid allocation
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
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
                'invoice_already_linked','origin_identity_conflict' => 409,
                'authentication_required'=>401,
                default=>422,
            });
        }
    }
}
