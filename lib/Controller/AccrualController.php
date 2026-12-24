<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\AccrualPostingService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Accrual posting of sales invoices and bills: settings and the documents that wait for posting.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccrualSettings from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccrualPendingPage from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccrualPosting from ResponseDefinitions
 */
final class AccrualController extends ApiController {
    public function __construct(string $appName, IRequest $request, private AccrualPostingService $accruals) {
        parent::__construct($appName, $request);
    }

    /**
     * When and to which accounts documents are recognized
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAccrualSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Settings; enabled is false while revenue and expense are recognized at the payment
     * 401: Authentication required
     * 403: Capability accounts.read denied
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/accruals/settings')]
    public function show(int $spaceId): JSONResponse {
        return $this->respond(fn() => $this->accruals->settings($spaceId));
    }

    /**
     * Recognize documents issued from a date on when they are issued
     *
     * @param int $spaceId Workspace identifier
     * @param string $startOn First issue date (Y-m-d) recognized at the issue; fixed once a document was posted
     * @param int $receivableAccountId Asset leaf account of what customers owe
     * @param int $payableAccountId Liability leaf account of what is owed to suppliers
     * @param int|null $salesTaxAccountId Liability account of taxes charged on sales
     * @param int|null $withheldAssetAccountId Asset account of taxes that customers withheld
     * @param int|null $withheldDebtAccountId Liability account of taxes withheld from suppliers
     * @param int|null $openingAccountId Equity account against which documents still open the day before the start enter the balance; without it they stay on the cash basis
     * @param int $expectedVersion Version read before the change, 0 when there are no settings yet
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAccrualSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Stored settings
     * 401: Authentication required
     * 403: Capability accounts.manage denied
     * 404: Workspace not found
     * 409: Changed by someone else, or the start date has posted documents
     * 422: Invalid date or account
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/accruals/settings')]
    public function save(int $spaceId, string $startOn = '', int $receivableAccountId = 0, int $payableAccountId = 0,
        ?int $salesTaxAccountId = null, ?int $withheldAssetAccountId = null, ?int $withheldDebtAccountId = null,
        ?int $openingAccountId = null,
        int $expectedVersion = 0): JSONResponse {
        return $this->respond(fn() => $this->accruals->saveSettings($spaceId, $startOn, [
            'receivableAccountId' => $receivableAccountId, 'payableAccountId' => $payableAccountId,
            'salesTaxAccountId' => $salesTaxAccountId, 'withheldAssetAccountId' => $withheldAssetAccountId,
            'withheldDebtAccountId' => $withheldDebtAccountId, 'openingAccountId' => $openingAccountId], $expectedVersion));
    }

    /**
     * Recognize at the payment again, while no document was posted at the issue
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAccrualSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: Settings removed
     * 401: Authentication required
     * 403: Capability accounts.manage denied
     * 404: Workspace not found
     * 409: There are posted documents
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/accruals/settings')]
    public function destroy(int $spaceId): JSONResponse {
        return $this->respond(fn() => $this->accruals->removeSettings($spaceId));
    }

    /**
     * Documents that the ledger does not reflect yet, with the reason
     *
     * @param int $spaceId Workspace identifier
     * @param int $afterId Cursor: only documents with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAccrualPendingPage, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Up to 100 documents by identifier
     * 401: Authentication required
     * 403: Capability accounts.read or invoice.read denied
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/accruals/pending')]
    public function pending(int $spaceId, int $afterId = 0): JSONResponse {
        return $this->respond(fn() => $this->accruals->pending($spaceId, $afterId));
    }

    /**
     * Post the waiting documents, up to 100 per request
     *
     * @param int $spaceId Workspace identifier
     * @param int $afterId Cursor of the previous request, 0 for the first
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAccrualPosting, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: How many were posted and why the others were not
     * 401: Authentication required
     * 403: Capability ledger.post denied
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/accruals/post')]
    public function post(int $spaceId, int $afterId = 0): JSONResponse {
        return $this->respond(fn() => $this->accruals->postPending($spaceId, $afterId));
    }
}
