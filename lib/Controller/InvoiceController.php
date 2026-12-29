<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use DomainException;
use OCA\LibreFinance\Domain\Invoicing\InvoiceService;
use OCA\LibreFinance\Domain\Invoicing\OriginIdentityService;
use OCA\LibreFinance\Domain\Invoicing\RecurringInvoiceTemplateService;
use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\AttributedCustomerService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 *
 * @psalm-import-type LibreFinanceInvoiceDraftUpdated from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoiceAttributedContactUpdated from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoiceDraftRemoved from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoiceCancelled from ResponseDefinitions
 * @psalm-import-type LibreFinanceCustomFieldValues from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoiceLineInput from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoiceList from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoiceDetail from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoiceDuplicateCandidates from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoiceCreated from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoiceIssued from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoiceAllocated from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoicePartySnapshot from ResponseDefinitions
 * @psalm-import-type LibreFinanceOriginIdentityRecorded from ResponseDefinitions
 * @psalm-import-type LibreFinanceOriginIdentityMatch from ResponseDefinitions
 * @psalm-import-type LibreFinanceRecurringInvoicePreview from ResponseDefinitions
 * @psalm-import-type LibreFinanceRecurringInvoiceTemplate from ResponseDefinitions
 * @psalm-import-type LibreFinanceRecurringInvoiceTemplateList from ResponseDefinitions
 */
final class InvoiceController extends Controller {
    public function __construct(string $appName,IRequest $request,private InvoiceService $service,
        private OriginIdentityService $origins,private RecurringInvoiceTemplateService $recurring) {
        parent::__construct($appName,$request);
    }
    /**
     * List the invoices and bills of a workspace, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param int $afterId Cursor: only documents with a greater identifier
     * @param string $kind Optional kind filter: invoice or bill; empty for all
     * @param string $status Optional status filter: draft, issued, partially_paid, paid, cancelled, attention or archived (history of documents deleted in the source system, listed only when requested); empty for all live documents
     * @param string $issueFrom Optional inclusive first issue date (YYYY-MM-DD)
     * @param string $issueThrough Optional inclusive last issue date (YYYY-MM-DD)
     * @param string $search Optional text found in the document number or the contact name (at most 120 characters)
     * @param int $contactId Optional contact filter; 0 for all contacts
     * @param int $categoryId Optional category filter, subcategories included; 0 for all categories
     * @param string $dueFrom Optional inclusive first due date (YYYY-MM-DD)
     * @param string $dueThrough Optional inclusive last due date (YYYY-MM-DD)
     * @param int $amountMin Optional minimum total in minor units; 0 for no minimum
     * @param int $amountMax Optional maximum total in minor units; 0 for no maximum
     * @param string $order Page order: id (oldest identifier first, the default), or a key and direction: number_asc, number_desc, kind_asc, kind_desc, status_asc, status_desc (workflow order), contact_asc, contact_desc, category_asc, category_desc (by name), issue_asc, issue_desc, due_asc, due_desc, total_asc, total_desc, paid_asc, paid_desc; recent is due_desc
     * @param string $afterDue Cursor for the due date orders: due date of the last document of the previous page, sent with afterId
     * @param string $afterKey Cursor for the other orders: nextAfterKey of the previous page, sent with afterId
     * @param string $exclude Comma-separated filters to invert (is not, not between): contact, category, amount
     * @param list<string> $customField Filters by custom field of sales invoices or bills, each "<fieldId>:<value>": __any__ (some value), __none__ (no value; documents of the other kind included) or a value of the field's type (true or false, a contact by id); at most 5
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvoiceList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of invoices
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid cursor, kind, status, period or filter
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/invoices')]
    public function index(int $spaceId,int $afterId=0,string $kind='',string $status='',string $issueFrom='',string $issueThrough='',
        string $search='',int $contactId=0,int $categoryId=0,string $dueFrom='',string $dueThrough='',
        int $amountMin=0,int $amountMax=0,string $order='id',string $afterDue='',
        string $exclude='',string $afterKey='',array $customField=[]):JSONResponse {
        return $this->respond(fn()=>$this->service->list($spaceId,$afterId,$kind,$status,$issueFrom,$issueThrough,
            $search,$contactId,$categoryId,$dueFrom,$dueThrough,$amountMin,$amountMax,$order,$afterDue,$exclude,$afterKey,
            array_values($customField)));
    }
    /**
     * Read-only advisory duplicate candidates and exact origin match
     *
     * Never creates, cancels, settles, merges or deletes documents. A number or
     * reference is never an origin identity; the origin key is optional, must be
     * complete and is rejected together with invoiceId.
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Known native document whose evidence is used (detail mode); 0 to use the explicit evidence below. A value greater than 0 excludes the explicit evidence fields kind, contactId, reference, issueOn and totalMinor (they are rejected with invalid_duplicate_evidence)
     * @param string $kind Document kind: invoice or bill
     * @param int $contactId Contact identifier
     * @param string $reference Document reference
     * @param string $issueOn Issue date (YYYY-MM-DD)
     * @param string $totalMinor Exact total in minor units, as a decimal string
     * @param int $afterId Cursor: only candidates with a greater identifier (last candidate id of the previous page)
     * @param string $sourceNamespace Origin source namespace (all four origin parts or none)
     * @param string $sourceCompany Origin source company
     * @param string $resource Origin document resource
     * @param string $sourceRecordId Origin source record identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvoiceDuplicateCandidates, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Candidates, exact origin match or incomplete evidence
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace, module, document or contact not found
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
    /**
     * Get an invoice with its lines, allocations, linked obligation and read-only imported source evidence
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Document identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvoiceDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Document detail
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace, module or document not found
     * 409: invoice_concurrent_change when the document keeps changing during the read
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
     * @param list<LibreFinanceInvoiceLineInput> $lines One to 1000 lines; quantities and amounts are integers in minor units
     * @param string $country ISO 3166-1 alpha-2 country
     * @param ?string $region Optional region code
     * @param LibreFinanceCustomFieldValues $customFields Custom field values keyed by field identifier
     * @param int|null $attributedContactId Customer whose cost (bill) or revenue (invoice) this document is, when not its own contact; omitted, a bill takes the supplier's default customer
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceInvoiceCreated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Draft created
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace, module, contact or tax rule not found
     * 409: Document number already used for this kind
     * 422: Invalid number, kind, jurisdiction, dates, lines, totals, custom fields or attributed customer (attributed_contact_same_as_document when it is the document's own contact)
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/invoices')]
    public function create(int $spaceId,string $number,string $kind,int $contactId,
        string $issueOn,string $dueOn,array $lines,string $country,?string $region=null,
        array $customFields=[],?int $attributedContactId=null):JSONResponse {
        return $this->respond(function() use($spaceId,$number,$kind,$contactId,$issueOn,$dueOn,$lines,$country,$region,$customFields){
            [$given,$attributed]=$this->rawAttributedContact();
            return $this->service->create($spaceId,$number,$kind,
                $contactId,$issueOn,$dueOn,$lines,$country,$region,$customFields,$attributed,$given);
        },201);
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
     * @param list<LibreFinanceInvoiceLineInput> $lines Document lines; quantities and amounts are integers in minor units. A line names the stored line it edits by id so its item field values follow it (by position when no line has an id); customFields sets item field values
     * @param string $country Tax country
     * @param ?string $region Tax region
     * @param LibreFinanceCustomFieldValues $customFields Custom field values keyed by field identifier
     * @param int|null $attributedContactId Customer whose cost or revenue this document is, or null for none; omitted keeps the current one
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
        array $customFields=[],?int $attributedContactId=null):JSONResponse {
        return $this->respond(function() use($spaceId,$invoiceId,$contactId,$issueOn,$dueOn,$lines,$country,$region,$customFields){
            $expectedVersion=$this->rawExpectedVersion(false);
            [$given,$attributed]=$this->rawAttributedContact();
            return $this->service->update($spaceId,$invoiceId,(int)$expectedVersion,
                $contactId,$issueOn,$dueOn,$lines,$country,$region,$customFields,$attributed,$given);
        });
    }
    /**
     * Classify an invoice or bill with a category of its kind, or clear it (classification only)
     *
     * Income categories classify sales invoices and expense categories classify
     * bills. No amount, status, obligation, allocation or journal changes. Any
     * status except a removed draft; bound to the revision the caller reviewed.
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Document identifier
     * @param int $expectedVersion Document revision the caller reviewed (required; validated from the raw request)
     * @param int|null $categoryId Active category of the document's kind, or null to clear
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvoiceCategoryUpdated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Category set or cleared
     * 401: Authentication required
     * 403: Capability invoice.manage or categories.read denied
     * 404: Workspace, document or category not found
     * 409: invoice_concurrent_change for a stale revision; invoice_archived for read-only archived history
     * 422: Invalid expectedVersion or category of the other kind
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/category')]
    public function setCategory(int $spaceId,int $invoiceId,?int $expectedVersion,?int $categoryId=null):JSONResponse {
        return $this->respond(function() use($spaceId,$invoiceId,$categoryId){
            return $this->service->setCategory($spaceId,$invoiceId,$categoryId,
                (int)$this->rawExpectedVersion(false));
        });
    }
    /**
     * Attribute an invoice or bill to a customer other than its own contact, or clear it
     *
     * The attributed customer is the one whose cost (bill) or revenue (sales invoice) the document is,
     * for example a hosting bill demanded by one customer. Management information only: no amount,
     * status, obligation, allocation or journal changes. Lines keep their own exceptions. Any status
     * except a removed draft or archived history; bound to the revision the caller reviewed.
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Document identifier
     * @param int $expectedVersion Document revision the caller reviewed (required; validated from the raw request)
     * @param int|null $attributedContactId Active contact of the workspace other than the document's own, or null to clear; required (a missing key is refused, not a clear)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvoiceAttributedContactUpdated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Attributed customer set or cleared
     * 401: Authentication required
     * 403: Capability invoice.manage denied
     * 404: Workspace, document or attributed contact not found (or archived)
     * 409: invoice_concurrent_change for a stale revision; invoice_archived for read-only archived history
     * 422: Invalid expectedVersion, missing or invalid attributed contact; attributed_contact_same_as_document when it is the document's own contact
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/attributed-contact')]
    public function setAttributedContact(int $spaceId,int $invoiceId,?int $expectedVersion,?int $attributedContactId):JSONResponse {
        return $this->respond(function() use($spaceId,$invoiceId){
            $version=(int)$this->rawExpectedVersion(false);
            $attributed=AttributedCustomerService::requiredId($this->request->getParams());
            return $this->service->setAttributedContact($spaceId,$invoiceId,$attributed,$version);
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
     * Cancel an issued, unpaid document and its linked obligation with an audited reason (commercial cancellation only; no ledger posting, refund, reversal, deletion or fiscal transmission)
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Issued document identifier
     * @param int $expectedVersion Document revision the operator reviewed (required; validated from the raw request)
     * @param string $reason Cancellation reason, 1 to 500 characters without control characters
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvoiceCancelled, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Document and obligation cancelled
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace or document not found
     * 409: invoice_concurrent_change for a stale revision; invoice_not_cancellable when the document is not an issued unpaid document; invoice_has_dependents when an allocation, settlement, journal claim or historical paid evidence exists; invoice_obligation_unlinked or invoice_obligation_mismatch when the linked obligation is not open and unpaid
     * 422: Invalid expectedVersion or cancellation reason
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/cancel')]
    public function cancel(int $spaceId,int $invoiceId,?int $expectedVersion,?string $reason):JSONResponse {
        return $this->respond(fn()=>$this->service->cancel($spaceId,$invoiceId,
            (int)$this->rawExpectedVersion(false),(string)($reason ?? '')));
    }
    /**
     * Nextcloud casts scalar int parameters with settype(), turning malformed
     * input into 0. Validate the raw request value so only a decimal integer
     * (0 included) is ever treated as a revision.
     */
    /**
     * Whether the request names an attributed customer, and which one (null for none), validated from
     * the raw value so a malformed one is refused instead of becoming 0.
     *
     * @return array{0:bool,1:?int}
     */
    private function rawAttributedContact():array {
        $params=$this->request->getParams();
        if(!array_key_exists('attributedContactId',$params)){return [false,null];}
        return [true,AttributedCustomerService::parseId($params['attributedContactId'])];
    }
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
    /**
     * Link an existing bank journal to an issued document as a payment allocation
     *
     * Records that a payment already happened; it never instructs a bank. The
     * optional operationKey makes an interrupted request safe to retry: an exact
     * replay returns the original allocation with replayed=true and no new effect.
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Document identifier
     * @param int $bankAccountId Bank account identifier
     * @param int $journalId Posted journal identifier
     * @param int $amountMinor Allocated amount in minor units
     * @param ?string $operationKey Optional idempotency key (12 to 64 characters of letters, digits, underscore, dot, colon or hyphen)
     * @return JSONResponse<Http::STATUS_OK|Http::STATUS_CREATED, LibreFinanceInvoiceAllocated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Identical allocation already recorded (replay)
     * 201: Allocation recorded
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace, module, document, bank account or journal posting not found
     * 409: Not issued, overpayment, journal already allocated or claimed, concurrent change, or idempotency_conflict for a changed payload under the same key
     * 422: Invalid allocation or invalid idempotency key
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/allocations')]
    public function allocate(int $spaceId,int $invoiceId,int $bankAccountId,
        int $journalId,int $amountMinor,?string $operationKey=null):JSONResponse {
        $response=$this->respond(fn()=>$this->service->allocate($spaceId,$invoiceId,
            $bankAccountId,$journalId,$amountMinor,$operationKey),201);
        $data=$response->getData();
        if($response->getStatus()===201 && is_array($data) && ($data['replayed']??false)===true){
            $response->setStatus(200);
        }
        return $response;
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
     * Read the immutable customer or supplier identity captured when a document was issued
     *
     * It is separate from the live contact. A document without a verified snapshot
     * (issued before snapshots existed, or imported) has status unknown and no identity.
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Native document identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvoicePartySnapshot, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Snapshot or explicit unknown status
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace or document not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/party-snapshot')]
    public function partySnapshot(int $spaceId,int $invoiceId):JSONResponse {
        return $this->respond(fn()=>$this->service->partySnapshot($spaceId,$invoiceId));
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
    /**
     * List approved recurring invoice and bill templates with their occurrences, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param int $afterId Cursor: only templates with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceRecurringInvoiceTemplateList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of templates
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/invoice-recurring-templates')]
    public function recurringIndex(int $spaceId,int $afterId=0):JSONResponse {
        return $this->respond(fn()=>$this->recurring->list($spaceId,$afterId));
    }
    /**
     * Preview the dates and exact amounts of a recurring invoice or bill (writes nothing)
     *
     * @param int $spaceId Workspace identifier
     * @param string $kind Document kind: invoice or bill
     * @param int $contactId Active contact identifier
     * @param string $country ISO 3166-1 alpha-2 country
     * @param ?string $region Optional region code
     * @param list<LibreFinanceInvoiceLineInput> $lines One to 1000 lines; quantities and amounts are integers in minor units
     * @param string $startOn Issue date of the first occurrence (YYYY-MM-DD)
     * @param int $count Number of occurrences: 1 to 24 in the monthly count form, 1 to 999 with limitBy count
     * @param int $stepMonths Months between occurrences, 1 to 12
     * @param string $endOfMonth Month-end rule: clamp or reject
     * @param int $dueDays Days from each issue date to its due date, 0 to 365
     * @param string $numberPrefix Document number prefix (letters and digits)
     * @param string $frequency Repetition: daily, weekly, monthly or yearly; empty keeps the monthly count form
     * @param int $interval Every N units of the frequency (0 = stepMonths for monthly, else 1)
     * @param string $limitBy End of the rule: count, until or never; empty means count
     * @param string $untilOn Last possible issue date (YYYY-MM-DD) when limitBy is until
     * @param int $leadDays Create each draft this many days before its issue date, 0 to 365
     * @param bool $autoIssue Issue each draft automatically on its issue date (off by default)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceRecurringInvoicePreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Dates and exact amounts per occurrence
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace, module, contact or tax rule not found
     * 422: Invalid schedule, dates, lines or totals
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/invoice-recurring-templates/preview')]
    public function recurringPreview(int $spaceId,string $kind,int $contactId,string $country,
        array $lines,string $startOn,int $count=0,int $stepMonths=1,string $endOfMonth='clamp',
        int $dueDays=0,string $numberPrefix='REC',?string $region=null,string $frequency='',int $interval=0,
        string $limitBy='',string $untilOn='',int $leadDays=0,bool $autoIssue=false):JSONResponse {
        // Built outside the closure: compact() inside an arrow function sees no captured variables.
        $spec=['kind'=>$kind,'contactId'=>$contactId,'country'=>$country,'region'=>$region,
            'lines'=>$lines,'startOn'=>$startOn,'count'=>$count,'stepMonths'=>$stepMonths,
            'endOfMonth'=>$endOfMonth,'dueDays'=>$dueDays,'numberPrefix'=>$numberPrefix,
            'frequency'=>$frequency,'interval'=>$interval,'limitBy'=>$limitBy,'untilOn'=>$untilOn,
            'leadDays'=>$leadDays,'autoIssue'=>$autoIssue];
        return $this->respond(fn()=>$this->recurring->preview($spaceId,$spec));
    }
    /**
     * Approve a recurring template that matches the reviewed preview (drafts only; nothing is issued, posted or paid)
     *
     * @param int $spaceId Workspace identifier
     * @param string $requestKey Client idempotency key, 8 to 64 characters; a retry returns the stored template
     * @param string $kind Document kind: invoice or bill
     * @param int $contactId Active contact identifier
     * @param string $country ISO 3166-1 alpha-2 country
     * @param list<LibreFinanceInvoiceLineInput> $lines One to 1000 lines; quantities and amounts are integers in minor units
     * @param string $startOn Issue date of the first occurrence (YYYY-MM-DD)
     * @param int $count Number of occurrences: 1 to 24 in the monthly count form, 1 to 999 with limitBy count
     * @param list<string> $approvedIssueOn Issue dates the approver reviewed
     * @param list<int> $approvedTotalsMinor Exact totals the approver reviewed, per occurrence
     * @param int $stepMonths Months between occurrences, 1 to 12
     * @param string $endOfMonth Month-end rule: clamp or reject
     * @param int $dueDays Days from each issue date to its due date, 0 to 365
     * @param string $numberPrefix Document number prefix (letters and digits)
     * @param ?string $region Optional region code
     * @param string $frequency Repetition: daily, weekly, monthly or yearly; empty keeps the monthly count form
     * @param int $interval Every N units of the frequency (0 = stepMonths for monthly, else 1)
     * @param string $limitBy End of the rule: count, until or never; empty means count
     * @param string $untilOn Last possible issue date (YYYY-MM-DD) when limitBy is until
     * @param int $leadDays Create each draft this many days before its issue date, 0 to 365
     * @param bool $autoIssue Issue each draft automatically on its issue date (off by default)
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceRecurringInvoiceTemplate, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Template approved (or the stored template of a retried request)
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace, module, contact or tax rule not found
     * 409: preview_changed when the reviewed preview no longer matches
     * 422: Invalid request key, schedule, dates, lines or totals
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/invoice-recurring-templates')]
    public function recurringApprove(int $spaceId,string $requestKey,string $kind,int $contactId,
        string $country,array $lines,string $startOn,array $approvedIssueOn,
        array $approvedTotalsMinor,int $count=0,int $stepMonths=1,string $endOfMonth='clamp',int $dueDays=0,
        string $numberPrefix='REC',?string $region=null,string $frequency='',int $interval=0,
        string $limitBy='',string $untilOn='',int $leadDays=0,bool $autoIssue=false):JSONResponse {
        // Built outside the closure: compact() inside an arrow function sees no captured variables.
        $spec=['kind'=>$kind,'contactId'=>$contactId,'country'=>$country,'region'=>$region,
            'lines'=>$lines,'startOn'=>$startOn,'count'=>$count,'stepMonths'=>$stepMonths,
            'endOfMonth'=>$endOfMonth,'dueDays'=>$dueDays,'numberPrefix'=>$numberPrefix,
            'frequency'=>$frequency,'interval'=>$interval,'limitBy'=>$limitBy,'untilOn'=>$untilOn,
            'leadDays'=>$leadDays,'autoIssue'=>$autoIssue];
        return $this->respond(fn()=>$this->recurring->approve($spaceId,$requestKey,$spec,
            $approvedIssueOn,$approvedTotalsMinor),201);
    }
    /**
     * Pause a recurring template; pending occurrences are kept and not generated
     *
     * @param int $spaceId Workspace identifier
     * @param int $templateId Template identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceRecurringInvoiceTemplate, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: Template paused (idempotent)
     * 401: Authentication required
     * 403: Capability invoice.manage denied
     * 404: Workspace or template not found
     * 409: recurrence_stopped when the template is stopped
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/invoice-recurring-templates/{templateId}/pause')]
    public function recurringPause(int $spaceId,int $templateId):JSONResponse {
        return $this->respond(fn()=>$this->recurring->pause($spaceId,$templateId));
    }
    /**
     * Resume a paused template; the caller becomes the approver and blocked occurrences are retried
     *
     * @param int $spaceId Workspace identifier
     * @param int $templateId Template identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceRecurringInvoiceTemplate, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: Template active (idempotent)
     * 401: Authentication required
     * 403: Capability invoice.manage denied
     * 404: Workspace or template not found
     * 409: recurrence_stopped when the template is stopped
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/invoice-recurring-templates/{templateId}/resume')]
    public function recurringResume(int $spaceId,int $templateId):JSONResponse {
        return $this->respond(fn()=>$this->recurring->resume($spaceId,$templateId));
    }
    /**
     * Stop a recurring template permanently; open occurrences are cancelled and generated drafts are kept
     *
     * @param int $spaceId Workspace identifier
     * @param int $templateId Template identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceRecurringInvoiceTemplate, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: Template stopped (idempotent)
     * 401: Authentication required
     * 403: Capability invoice.manage denied
     * 404: Workspace or template not found
     * 409: recurrence_stopped when the template cannot change state
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/invoice-recurring-templates/{templateId}/stop')]
    public function recurringStop(int $spaceId,int $templateId):JSONResponse {
        return $this->respond(fn()=>$this->recurring->stop($spaceId,$templateId));
    }
    private function respond(callable $fn,int $status=200):JSONResponse {
        try {return new JSONResponse($fn(),$status);}
        catch(DomainException $e){
            $code=$e->getMessage();
            return new JSONResponse(['error'=>$code],match($code){
                'invoice_not_found','space_not_found','module_not_found',
                'contact_not_found','tax_rule_not_found','bank_account_not_found',
                'journal_posting_not_found','origin_identity_not_found',
                'recurring_template_not_found','category_not_found','attributed_contact_not_found'=>404,
                'permission_denied','module_disabled'=>403,
                'invoice_not_draft','invoice_concurrent_change','invoice_overpayment',
                'invoice_not_issued','invoice_number_conflict','journal_already_allocated',
                'journal_reversed','allocation_reversed',
                'account_reference_busy',
                'journal_already_claimed','journal_not_available',
                'invoice_obligation_unlinked', 'invoice_obligation_mismatch',
                'invoice_already_linked','origin_identity_conflict',
                'invoice_has_dependents','invoice_dependency_unknown',
                'invoice_not_cancellable','invoice_archived','idempotency_conflict',
                'fiscal_period_closed','preview_changed','recurrence_stopped' => 409,
                'authentication_required'=>401,
                default=>422,
            });
        }
    }
}
