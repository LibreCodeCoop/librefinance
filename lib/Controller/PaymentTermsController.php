<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Invoicing\PaymentTermsService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Payment terms, installments and late charges.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceHoliday from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoiceTerms from ResponseDefinitions
 * @psalm-import-type LibreFinancePaymentTerm from ResponseDefinitions
 * @psalm-import-type LibreFinancePaymentTermDefinition from ResponseDefinitions
 * @psalm-import-type LibreFinancePaymentTerms from ResponseDefinitions
 */
final class PaymentTermsController extends ApiController {
    public function __construct(string $appName, IRequest $request, private PaymentTermsService $terms) {
        parent::__construct($appName, $request);
    }

    /**
     * Payment terms and holidays of the workspace
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePaymentTerms, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Terms, also the inactive ones, and the registered holidays
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/payment-terms')]
    public function index(int $spaceId): JSONResponse {
        return $this->respond(fn() => $this->terms->list($spaceId));
    }

    /**
     * Create a payment term
     *
     * @param int $spaceId Workspace identifier
     * @param string $name Name, unique in the workspace, at most 80 characters
     * @param LibreFinancePaymentTermDefinition $definition Shares and rates in basis points (100 = 1%); the shares add up to 10000. Without late there are no late charges
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinancePaymentTerm, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Created
     * 401: Authentication required
     * 403: Capability workspace.configure denied or module disabled
     * 404: Workspace not found
     * 409: The name exists, or the limit of terms was reached
     * 422: Invalid name or definition
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/payment-terms')]
    public function create(int $spaceId, string $name, array $definition): JSONResponse {
        return $this->respond(fn() => $this->terms->create($spaceId, $name, $definition), Http::STATUS_CREATED);
    }

    /**
     * Change a payment term
     *
     * Documents that already received it keep their own copy and never change.
     *
     * @param int $spaceId Workspace identifier
     * @param int $termId Payment term identifier
     * @param string $name Name, unique in the workspace, at most 80 characters
     * @param LibreFinancePaymentTermDefinition $definition Shares and rates in basis points (100 = 1%); the shares add up to 10000. Without late there are no late charges
     * @param bool $active Whether new documents can use it
     * @param int $expectedVersion Version last read
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePaymentTerm, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Saved
     * 401: Authentication required
     * 403: Capability workspace.configure denied or module disabled
     * 404: Workspace or payment term not found
     * 409: The name exists, or the term changed meanwhile
     * 422: Invalid name or definition
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/payment-terms/{termId}')]
    public function update(int $spaceId, int $termId, string $name, array $definition, bool $active, int $expectedVersion): JSONResponse {
        return $this->respond(fn() => $this->terms->update($spaceId, $termId, $name, $definition, $active, $expectedVersion));
    }

    /**
     * Replace the holidays of the workspace
     *
     * They move only due dates calculated afterwards.
     *
     * @param int $spaceId Workspace identifier
     * @param list<LibreFinanceHoliday> $holidays Every holiday, at most 1000
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePaymentTerms, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Saved
     * 401: Authentication required
     * 403: Capability workspace.configure denied or module disabled
     * 404: Workspace not found
     * 422: Invalid or repeated date
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/holidays')]
    public function holidays(int $spaceId, array $holidays): JSONResponse {
        return $this->respond(fn() => $this->terms->saveHolidays($spaceId, $holidays));
    }

    /**
     * Installments, early discount and late charges of a document
     *
     * Read only: showing late charges never creates them.
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Document identifier
     * @param string|null $on Day of the calculation (YYYY-MM-DD); null is today in the workspace
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvoiceTerms, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The copy of the term that the document received; termId is null without one
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace or document not found
     * 422: Invalid date
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/terms')]
    public function show(int $spaceId, int $invoiceId, ?string $on = null): JSONResponse {
        return $this->respond(fn() => $this->terms->document($spaceId, $invoiceId, $on));
    }

    /**
     * Give a draft a payment term, or none
     *
     * The due date becomes the one of the last installment.
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Document identifier
     * @param int $expectedVersion Document version last read
     * @param int|null $termId Active payment term; null removes it
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvoiceTerms, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Installments calculated from the issue date and total
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace, document or active payment term not found
     * 409: Not a draft, or changed meanwhile
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/terms')]
    public function apply(int $spaceId, int $invoiceId, int $expectedVersion, ?int $termId = null): JSONResponse {
        return $this->respond(fn() => $this->terms->apply($spaceId, $invoiceId, $termId, $expectedVersion));
    }

    /**
     * Charge or waive the late charges accrued so far
     *
     * A charge becomes a separate receivable; the document itself never changes.
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Document identifier
     * @param string $action charge or waive
     * @param string $on Last day of the calculation, today or earlier
     * @param int $expectedMinor Pending fine plus interest that the person saw
     * @param string|null $reason Required to waive, at most 500 characters
     * @param string|null $dueOn Due date of the charge; null is today
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvoiceTerms, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Recorded
     * 401: Authentication required
     * 403: Capability invoice.issue or obligations.manage denied or module disabled
     * 404: Workspace or document not found
     * 409: The amount changed, nothing is due, or the document has no late charges
     * 422: Invalid request, future day or missing reason
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/late-charges')]
    public function decide(int $spaceId, int $invoiceId, string $action, string $on, int $expectedMinor, ?string $reason = null, ?string $dueOn = null): JSONResponse {
        return $this->respond(fn() => $this->terms->decide($spaceId, $invoiceId, $action, $on, $expectedMinor, $reason, $dueOn));
    }

    protected function respond(callable $callback, int $successStatus = 200): JSONResponse {
        $response = parent::respond($callback, $successStatus);
        // Codes other controllers of the base class answer with 422.
        $status = match ($response->getData()['error'] ?? null) {
            'invoice_not_found' => Http::STATUS_NOT_FOUND,
            'invoice_not_draft' => Http::STATUS_CONFLICT,
            default => null,
        };
        if ($status !== null) {
            $response->setStatus($status);
        }
        return $response;
    }
}
