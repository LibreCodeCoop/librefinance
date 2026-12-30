<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Invoicing\CreditLimitService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Credit limit of the customers of a workspace.
 *
 * @psalm-import-type LibreFinanceCreditStatus from ResponseDefinitions
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 */
final class CreditLimitController extends ApiController {
    public function __construct(string $appName, IRequest $request, private CreditLimitService $credit) {
        parent::__construct($appName, $request);
    }

    /**
     * What a customer owes, and the credit limit
     *
     * limit, exceeded and approvals are filled only for who has contacts.manage; visible says so.
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Customer
     * @param int $invoiceId Draft sale of the customer to add; 0 for none
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCreditStatus, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The amounts
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace, contact or invoice not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/contacts/{contactId}/credit')]
    public function show(int $spaceId, int $contactId, int $invoiceId = 0): JSONResponse {
        return $this->respond(fn() => $this->credit->status($spaceId, $contactId, $invoiceId));
    }

    /**
     * Set or remove the credit limit of a customer
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Customer
     * @param int|null $limitMinor Limit in minor units; null removes it
     * @param string $mode warn only shows it; approval refuses to issue without an approval
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCreditStatus, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Saved
     * 401: Authentication required
     * 403: Capability contacts.manage denied or module disabled
     * 404: Workspace or contact not found
     * 422: Invalid limit
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/contacts/{contactId}/credit')]
    public function save(int $spaceId, int $contactId, ?int $limitMinor = null, string $mode = 'approval'): JSONResponse {
        return $this->respond(fn() => $this->credit->save($spaceId, $contactId, $limitMinor, $mode));
    }

    /**
     * Approve a draft sale above the limit
     *
     * It covers only the exposure given; if the customer owes more when the sale is issued, it has to be approved again.
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Customer
     * @param int $invoiceId Draft sale
     * @param int $exposureMinor exposureMinor the approver saw
     * @param string $reason Reason, at most 500 characters
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCreditStatus, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Recorded with the user
     * 401: Authentication required
     * 403: Capability contacts.manage denied or module disabled
     * 404: Workspace, contact or invoice not found
     * 409: Not a draft, not above the limit, or the amounts changed
     * 422: Missing reason
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/contacts/{contactId}/credit/approvals')]
    public function approve(int $spaceId, int $contactId, int $invoiceId, int $exposureMinor, string $reason): JSONResponse {
        return $this->respond(fn() => $this->credit->approve($spaceId, $contactId, $invoiceId, $exposureMinor, $reason));
    }
}
