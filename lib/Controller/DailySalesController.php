<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Sales\DailySalesService;
use OCA\LibreFinance\Domain\Sales\SalesPayoutService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceSalesClosing from ResponseDefinitions
 * @psalm-import-type LibreFinanceSalesClosingList from ResponseDefinitions
 * @psalm-import-type LibreFinanceSalesDepositList from ResponseDefinitions
 * @psalm-import-type LibreFinanceSalesPayout from ResponseDefinitions
 */
final class DailySalesController extends ApiController {
    public function __construct(string $appName, IRequest $request, private DailySalesService $sales,
        private SalesPayoutService $payouts) {
        parent::__construct($appName, $request);
    }

    /**
     * List received daily sales, newest first, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param string $status received, posted, superseded or discarded; empty for all
     * @param int $beforeId Cursor: only closings with a smaller identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSalesClosingList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of closings
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace, store, closing, deposit or bank entry not found
     * 422: Invalid data, totals that do not add up, or a name without an account
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/sales-closings')]
    public function index(int $spaceId, string $status = '', int $beforeId = 0): JSONResponse {
        return $this->respond(fn(): array => $this->sales->list($spaceId, $status, $beforeId));
    }

    /**
     * Read a closing with the entry it would post
     *
     * @param int $spaceId Workspace identifier
     * @param int $closingId Closing identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSalesClosing, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Closing; entry is null once it was decided
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace, store, closing, deposit or bank entry not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/sales-closings/{closingId}')]
    public function show(int $spaceId, int $closingId): JSONResponse {
        return $this->respond(fn(): array => $this->sales->get($spaceId, $closingId));
    }

    /**
     * Receive the daily sales of a file, without posting them
     *
     * @param int $spaceId Workspace identifier
     * @param string $content The CSV or JSON file, format librefinance.daily-sales.v1, up to 1 MiB
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSalesClosing, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Closing waiting for a decision, or the one already received
     * 401: Authentication required
     * 403: Capability ledger.post denied
     * 404: Workspace, store, closing, deposit or bank entry not found
     * 409: The closing or bank entry changed or was already decided, or the period is closed
     * 422: Invalid data, totals that do not add up, or a name without an account
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/sales-closings')]
    public function receive(int $spaceId, string $content): JSONResponse {
        return $this->respond(fn(): array => $this->sales->receiveFile($spaceId, $content));
    }

    /**
     * Post the entry of a closing, or what a corrected closing changes
     *
     * @param int $spaceId Workspace identifier
     * @param int $closingId Closing identifier
     * @param string $previewHash previewHash of the entry that was seen
     * @param ?string $postOn Only for a correction: date of the entry, when the month of the sales is closed
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSalesClosing, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Closing posted
     * 401: Authentication required
     * 403: Capability ledger.post denied
     * 404: Workspace, store, closing, deposit or bank entry not found
     * 409: The closing or bank entry changed or was already decided, or the period is closed
     * 422: Invalid data, totals that do not add up, or a name without an account
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/sales-closings/{closingId}/post')]
    public function post(int $spaceId, int $closingId, string $previewHash, ?string $postOn = null): JSONResponse {
        return $this->respond(fn(): array => $this->sales->post($spaceId, $closingId, $previewHash, $postOn));
    }

    /**
     * Discard a closing that was not posted
     *
     * @param int $spaceId Workspace identifier
     * @param int $closingId Closing identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSalesClosing, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: Closing discarded; the record stays
     * 401: Authentication required
     * 403: Capability ledger.post denied
     * 404: Workspace, store, closing, deposit or bank entry not found
     * 409: The closing or bank entry changed or was already decided, or the period is closed
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/sales-closings/{closingId}/discard')]
    public function discard(int $spaceId, int $closingId): JSONResponse {
        return $this->respond(fn(): array => $this->sales->discard($spaceId, $closingId));
    }

    /**
     * List deposits of payment methods that did not arrive yet
     *
     * @param int $spaceId Workspace identifier
     * @param int $storeId Only this store; 0 for all
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSalesDepositList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Open deposits by expected date, up to 200, and the total of all
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace, store, closing, deposit or bank entry not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/sales-deposits')]
    public function deposits(int $spaceId, int $storeId = 0): JSONResponse {
        return $this->respond(fn(): array => $this->payouts->open($spaceId, $storeId));
    }

    /**
     * Record a pending bank entry as the payment of deposits of one store
     *
     * @param int $spaceId Workspace identifier
     * @param int $transactionId Pending entry of a bank statement
     * @param list<array{depositId: int, amountMinor: int}> $items Deposits it pays, whole or in part; negative for a deposit that takes money back
     * @param int $feeMinor Extra fee kept by the payment company
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceSalesPayout, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Entry posted and reconciled
     * 401: Authentication required
     * 403: Capability ledger.post or bank.reconcile denied, or the banking module is disabled
     * 404: Workspace, store, closing, deposit or bank entry not found
     * 409: The closing or bank entry changed or was already decided, or the period is closed
     * 422: Invalid data, totals that do not add up, or a name without an account
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/sales-payouts')]
    public function payout(int $spaceId, int $transactionId, array $items, int $feeMinor = 0): JSONResponse {
        return $this->respond(fn(): array => $this->payouts->record($spaceId, $transactionId, $items, $feeMinor), Http::STATUS_CREATED);
    }
}
