<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Contracts\ContractService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoiceLineInput from ResponseDefinitions
 * @psalm-import-type LibreFinanceContractTerms from ResponseDefinitions
 * @psalm-import-type LibreFinanceContractList from ResponseDefinitions
 * @psalm-import-type LibreFinanceContractDetail from ResponseDefinitions
 * @psalm-import-type LibreFinanceContractBillingPreview from ResponseDefinitions
 * @psalm-import-type LibreFinanceContractAmendmentPreview from ResponseDefinitions
 */
final class ContractController extends ApiController {
    public function __construct(string $appName, IRequest $request, private ContractService $contracts) {
        parent::__construct($appName, $request);
    }

    /**
     * List customer and supplier contracts with their totals, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param string $status Only this status: draft, active, suspended or ended; empty for all
     * @param string $kind Only customer or supplier contracts; empty for all
     * @param bool $expiring Only contracts in force whose notice day has arrived
     * @param int $afterId Cursor: only contracts with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceContractList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of contracts
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid filter or cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/contracts')]
    public function index(int $spaceId, string $status = '', string $kind = '', bool $expiring = false,
        int $afterId = 0): JSONResponse {
        return $this->respond(fn(): array => $this->contracts->list($spaceId, $status, $kind, $expiring, $afterId));
    }

    /**
     * Read a contract with its periods, documents and every version
     *
     * @param int $spaceId Workspace identifier
     * @param int $contractId Contract identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceContractDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Contract, periods and versions, newest version first
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace, module or contract not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/contracts/{contractId}')]
    public function show(int $spaceId, int $contractId): JSONResponse {
        return $this->respond(fn(): array => $this->contracts->get($spaceId, $contractId));
    }

    /**
     * Register a contract as a draft
     *
     * @param int $spaceId Workspace identifier
     * @param string $kind customer (bills sales invoices) or supplier (bills purchases)
     * @param string $number Contract number, unique per kind in the workspace, 1 to 60 characters
     * @param int $contactId Active contact of the workspace
     * @param string $title What the contract is about, 1 to 200 characters
     * @param string $startsOn First day of the contract (YYYY-MM-DD)
     * @param ?string $endsOn Last day of the contract; null when it has no end
     * @param ?string $notes Free notes, up to 10000 characters
     * @param ?string $responsible Person responsible, up to 120 characters
     * @param string $renewal Renewal written in the contract: none, manual or automatic; nothing is renewed by the app
     * @param int $noticeDays Days of notice before the end, 0 to 730
     * @param ?LibreFinanceContractTerms $terms Billing terms; null for a contract without recurring billing
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceContractDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Draft registered
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace, module or contact not found
     * 409: contract_number_conflict when the number is already used
     * 422: Invalid details, period or billing terms
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/contracts')]
    public function create(int $spaceId, string $kind, string $number, int $contactId, string $title, string $startsOn,
        ?string $endsOn = null, ?string $notes = null, ?string $responsible = null, string $renewal = 'none',
        int $noticeDays = 0, ?array $terms = null): JSONResponse {
        return $this->respond(fn(): array => $this->contracts->create($spaceId, [
            'kind' => $kind, 'number' => $number, 'contactId' => $contactId, 'title' => $title, 'startsOn' =>
            $startsOn, 'endsOn' => $endsOn, 'notes' => $notes, 'responsible' => $responsible,
            'renewal' => $renewal, 'noticeDays' => $noticeDays, 'terms' => $terms]), 201);
    }

    /**
     * Edit a contract; once active, the party, dates and billing terms only change by amendment
     *
     * @param int $spaceId Workspace identifier
     * @param int $contractId Contract identifier
     * @param int $expectedVersion Version of the contract the change was made on
     * @param string $kind customer (bills sales invoices) or supplier (bills purchases)
     * @param string $number Contract number, unique per kind in the workspace, 1 to 60 characters
     * @param int $contactId Active contact of the workspace
     * @param string $title What the contract is about, 1 to 200 characters
     * @param string $startsOn First day of the contract (YYYY-MM-DD)
     * @param ?string $endsOn Last day of the contract; null when it has no end
     * @param ?string $notes Free notes, up to 10000 characters
     * @param ?string $responsible Person responsible, up to 120 characters
     * @param string $renewal Renewal written in the contract: none, manual or automatic; nothing is renewed by the app
     * @param int $noticeDays Days of notice before the end, 0 to 730
     * @param ?LibreFinanceContractTerms $terms Billing terms; null for a contract without recurring billing
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceContractDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Contract edited, with a new version
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace, module, contract or contact not found
     * 409: concurrent_change, contract_number_conflict or contract_terms_locked
     * 422: Invalid details, period or billing terms
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/contracts/{contractId}')]
    public function update(int $spaceId, int $contractId, int $expectedVersion, string $kind, string $number, int
        $contactId, string $title, string $startsOn,
        ?string $endsOn = null, ?string $notes = null, ?string $responsible = null, string $renewal = 'none',
        int $noticeDays = 0, ?array $terms = null): JSONResponse {
        return $this->respond(fn(): array => $this->contracts->update($spaceId, $contractId, $expectedVersion, [
            'kind' => $kind, 'number' => $number, 'contactId' => $contactId, 'title' => $title, 'startsOn' =>
            $startsOn, 'endsOn' => $endsOn, 'notes' => $notes, 'responsible' => $responsible,
            'renewal' => $renewal, 'noticeDays' => $noticeDays, 'terms' => $terms]));
    }

    /**
     * Preview the dates and amounts a draft contract will bill (writes nothing)
     *
     * @param int $spaceId Workspace identifier
     * @param int $contractId Contract identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceContractBillingPreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Dates and exact amounts
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace, module, contract, contact or tax rule not found
     * 409: contract_status_conflict when the contract is not a draft
     * 422: Invalid schedule, lines or totals
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/contracts/{contractId}/billing-preview')]
    public function billingPreview(int $spaceId, int $contractId): JSONResponse {
        return $this->respond(fn(): array => $this->contracts->previewBilling($spaceId, $contractId));
    }

    /**
     * Activate a draft contract with the reviewed billing, or with a recurring template that already exists
     *
     * @param int $spaceId Workspace identifier
     * @param int $contractId Contract identifier
     * @param int $expectedVersion Version of the contract the change was made on
     * @param list<string> $approvedIssueOn Issue dates the approver reviewed
     * @param list<int> $approvedTotalsMinor Exact totals the approver reviewed, per date
     * @param ?int $templateId Active recurring template of the same party to take over instead of creating one
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceContractDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Contract active
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace, module, contract, template, contact or tax rule not found
     * 409: preview_changed, concurrent_change or contract_status_conflict
     * 422: The template belongs to another party or contract, or does not fit the period
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/contracts/{contractId}/activate')]
    public function activate(int $spaceId, int $contractId, int $expectedVersion, array $approvedIssueOn = [],
        array $approvedTotalsMinor = [], ?int $templateId = null): JSONResponse {
        return $this->respond(fn(): array => $this->contracts->activate($spaceId, $contractId, $expectedVersion,
            $approvedIssueOn,
            $approvedTotalsMinor, $templateId));
    }

    /**
     * Preview what an amendment changes in the periods still open (writes nothing)
     *
     * @param int $spaceId Workspace identifier
     * @param int $contractId Contract identifier
     * @param string $effectiveOn First day of the new terms (YYYY-MM-DD); earlier periods keep the old ones
     * @param ?list<LibreFinanceInvoiceLineInput> $lines New items; null keeps them (not together with percent)
     * @param ?string $percent Price adjustment in percent with up to four decimal places, for example 4.62 or -10
     * @param ?int $dueDays New payment term in days; null keeps it
     * @param bool $changeEnd Whether endsOn replaces the end of the contract
     * @param ?string $endsOn New last day of the contract; null when it has no end
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceContractAmendmentPreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Changed periods and the ones that already have a document
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace, module, contract or tax rule not found
     * 409: contract_status_conflict when the contract is not active
     * 422: Invalid date, percentage, lines or period, or nothing to change
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/contracts/{contractId}/amendments/preview')]
    public function amendmentPreview(int $spaceId, int $contractId, string $effectiveOn, ?array $lines = null,
        ?string $percent = null, ?int $dueDays = null, bool $changeEnd = false, ?string $endsOn = null): JSONResponse {
        return $this->respond(fn(): array => $this->contracts->previewAmendment($spaceId, $contractId, ['effectiveOn'
            => $effectiveOn, 'lines' => $lines, 'percent' => $percent, 'dueDays' => $dueDays,
            'changeEnd' => $changeEnd, 'endsOn' => $endsOn]));
    }

    /**
     * Record an amendment that matches the reviewed preview; issued documents never change
     *
     * @param int $spaceId Workspace identifier
     * @param int $contractId Contract identifier
     * @param int $expectedVersion Version of the contract the change was made on
     * @param string $reason Why the contract changed, 1 to 500 characters
     * @param string $effectiveOn First day of the new terms (YYYY-MM-DD); earlier periods keep the old ones
     * @param list<string> $approvedIssueOn Issue dates of the reviewed changes
     * @param list<int> $approvedTotalsMinor Totals of the reviewed changes, per date
     * @param ?list<LibreFinanceInvoiceLineInput> $lines New items; null keeps them (not together with percent)
     * @param ?string $percent Price adjustment in percent with up to four decimal places, for example 4.62 or -10
     * @param ?int $dueDays New payment term in days; null keeps it
     * @param bool $changeEnd Whether endsOn replaces the end of the contract
     * @param ?string $endsOn New last day of the contract; null when it has no end
     * @param ?string $indexName Name of the price index the percentage came from, up to 60 characters
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceContractDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Amendment recorded as a new version
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace, module, contract or tax rule not found
     * 409: preview_changed, concurrent_change or contract_status_conflict
     * 422: Invalid date, percentage, lines or period, no reason, or nothing to change
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/contracts/{contractId}/amendments')]
    public function amend(int $spaceId, int $contractId, int $expectedVersion, string $reason, string $effectiveOn,
        array $approvedIssueOn, array $approvedTotalsMinor, ?array $lines = null, ?string $percent = null,
        ?int $dueDays = null, bool $changeEnd = false, ?string $endsOn = null, ?string $indexName = null):
            JSONResponse {
        return $this->respond(fn(): array => $this->contracts->amend($spaceId, $contractId, $expectedVersion,
            ['effectiveOn' => $effectiveOn, 'lines' => $lines, 'percent' => $percent, 'dueDays' => $dueDays,
            'changeEnd' => $changeEnd, 'endsOn' => $endsOn, 'indexName' => $indexName],
            $reason, $approvedIssueOn, $approvedTotalsMinor));
    }

    /**
     * Suspend an active contract; no new document is created while suspended
     *
     * @param int $spaceId Workspace identifier
     * @param int $contractId Contract identifier
     * @param int $expectedVersion Version of the contract the change was made on
     * @param string $reason Why, up to 500 characters
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceContractDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Contract suspended
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace, module or contract not found
     * 409: concurrent_change or contract_status_conflict
     * 422: No reason, or a reason too long
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/contracts/{contractId}/suspend')]
    public function suspend(int $spaceId, int $contractId, int $expectedVersion, string $reason = ''): JSONResponse {
        return $this->respond(fn(): array => $this->contracts->suspend($spaceId, $contractId, $expectedVersion,
            $reason));
    }

    /**
     * Resume a suspended contract; the periods of the suspension are not billed
     *
     * @param int $spaceId Workspace identifier
     * @param int $contractId Contract identifier
     * @param int $expectedVersion Version of the contract the change was made on
     * @param string $reason Why, up to 500 characters (optional)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceContractDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Contract active again
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace, module or contract not found
     * 409: concurrent_change or contract_status_conflict
     * 422: No reason, or a reason too long
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/contracts/{contractId}/resume')]
    public function resume(int $spaceId, int $contractId, int $expectedVersion, string $reason = ''): JSONResponse {
        return $this->respond(fn(): array => $this->contracts->resume($spaceId, $contractId, $expectedVersion,
            $reason));
    }

    /**
     * End a contract; open periods are cancelled and existing documents are kept
     *
     * @param int $spaceId Workspace identifier
     * @param int $contractId Contract identifier
     * @param int $expectedVersion Version of the contract the change was made on
     * @param string $reason Why, up to 500 characters
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceContractDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Contract ended
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace, module or contract not found
     * 409: concurrent_change or contract_status_conflict
     * 422: No reason, or a reason too long
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/contracts/{contractId}/end')]
    public function end(int $spaceId, int $contractId, int $expectedVersion, string $reason = ''): JSONResponse {
        return $this->respond(fn(): array => $this->contracts->end($spaceId, $contractId, $expectedVersion, $reason));
    }
}
