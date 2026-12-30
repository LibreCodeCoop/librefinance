<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Stock\StockCountService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Stock counts and the approval of their differences.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceStockCountDetail from ResponseDefinitions
 * @psalm-import-type LibreFinanceStockCountList from ResponseDefinitions
 */
final class StockCountController extends ApiController {
    /** Codes of this domain the shared mapping does not know. */
    private const STATUS = [
        'stock_count_not_found' => Http::STATUS_NOT_FOUND,
        'stock_count_closed' => Http::STATUS_CONFLICT,
        'stock_count_empty' => Http::STATUS_CONFLICT,
        'stock_count_incomplete' => Http::STATUS_CONFLICT,
        'stock_second_count_only' => Http::STATUS_CONFLICT,
        'stock_second_count_missing' => Http::STATUS_CONFLICT,
        'stock_not_tracked' => Http::STATUS_CONFLICT,
        'stock_would_be_negative' => Http::STATUS_CONFLICT,
        'stock_value_missing' => Http::STATUS_CONFLICT,
        'stock_cost_unknown' => Http::STATUS_CONFLICT,
    ];

    public function __construct(string $appName, IRequest $request, private StockCountService $counts) {
        parent::__construct($appName, $request);
    }

    /**
     * List the stock counts of a workspace, newest first, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param int $beforeId Cursor: only counts with a smaller identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceStockCountList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Counts
     * 401: Authentication required
     * 403: Capability stock.read denied or module disabled
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/stock/counts')]
    public function index(int $spaceId, int $beforeId = 0): JSONResponse {
        return $this->answer(fn () => $this->counts->list($spaceId, $beforeId));
    }

    /**
     * Start a count. Stock changes only when it is approved
     *
     * @param int $spaceId Workspace identifier
     * @param string $name Name of the count, up to 120 characters
     * @param bool $whole Every tracked product is expected; the ones nobody counts are listed, never taken for zero
     * @param bool $blind Balances and differences are hidden while counting
     * @param bool $twice Products that differ are counted a second time before the review
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceStockCountDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: The count, ready to be counted
     * 401: Authentication required
     * 403: Capability stock.record denied or module disabled
     * 404: Workspace not found
     * 422: Invalid name
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/stock/counts')]
    public function create(int $spaceId, string $name = '', bool $whole = false, bool $blind = false, bool $twice = false): JSONResponse {
        return $this->answer(fn () => $this->counts->create($spaceId, $name, $whole, $blind, $twice), Http::STATUS_CREATED);
    }

    /**
     * A count with what was counted and what is missing
     *
     * @param int $spaceId Workspace identifier
     * @param int $countId Count identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceStockCountDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: The count
     * 401: Authentication required
     * 403: Capability stock.read denied or module disabled
     * 404: Workspace or count not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/stock/counts/{countId}')]
    public function show(int $spaceId, int $countId): JSONResponse {
        return $this->answer(fn () => $this->counts->show($spaceId, $countId));
    }

    /**
     * Type what was counted of a product, correct it, or take it back
     *
     * @param int $spaceId Workspace identifier
     * @param int $countId Count identifier
     * @param int $itemId Catalog item identifier
     * @param ?string $quantity Decimal text such as "1.5"; null takes the entry of this round back
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceStockCountDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The count
     * 401: Authentication required
     * 403: Capability stock.record denied or module disabled
     * 404: Workspace or count not found
     * 409: The count is not open, the product does not track stock, or it needs no second count
     * 422: Invalid quantity
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/stock/counts/{countId}/items/{itemId}')]
    public function enter(int $spaceId, int $countId, int $itemId, ?string $quantity = null): JSONResponse {
        return $this->answer(fn () => $this->counts->enter($spaceId, $countId, $itemId, $quantity));
    }

    /**
     * End the counting: to the second count when it is needed, otherwise to the review
     *
     * @param int $spaceId Workspace identifier
     * @param int $countId Count identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceStockCountDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: The count
     * 401: Authentication required
     * 403: Capability stock.record denied or module disabled
     * 404: Workspace or count not found
     * 409: The count is not open, is empty, or a second count is missing
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/stock/counts/{countId}/finish')]
    public function finish(int $spaceId, int $countId): JSONResponse {
        return $this->answer(fn () => $this->counts->finish($spaceId, $countId));
    }

    /**
     * Go back from the review to counting
     *
     * @param int $spaceId Workspace identifier
     * @param int $countId Count identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceStockCountDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: The count
     * 401: Authentication required
     * 403: Capability stock.manage denied or module disabled
     * 404: Workspace or count not found
     * 409: The count is not in review
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/stock/counts/{countId}/reopen')]
    public function reopen(int $spaceId, int $countId): JSONResponse {
        return $this->answer(fn () => $this->counts->reopen($spaceId, $countId));
    }

    /**
     * Approve the differences: each one becomes an adjustment, all or none
     *
     * @param int $spaceId Workspace identifier
     * @param int $countId Count identifier
     * @param string $reason Why the stock differed, up to 300 characters
     * @param bool $acceptMissing In a whole count, confirm that the products nobody counted keep their balance
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceStockCountDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The count
     * 401: Authentication required
     * 403: Capability stock.manage denied or module disabled
     * 404: Workspace or count not found
     * 409: Not in review, products missing from a whole count, changed meanwhile, a balance would be negative, or with the stock value on a closed fiscal period
     * 422: Missing reason
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/stock/counts/{countId}/approve')]
    public function approve(int $spaceId, int $countId, string $reason = '', bool $acceptMissing = false): JSONResponse {
        return $this->answer(fn () => $this->counts->approve($spaceId, $countId, $reason, $acceptMissing));
    }

    /**
     * Cancel a count. Stock does not change
     *
     * @param int $spaceId Workspace identifier
     * @param int $countId Count identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceStockCountDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: The count
     * 401: Authentication required
     * 403: Capability stock.manage denied or module disabled
     * 404: Workspace or count not found
     * 409: Already approved or cancelled
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/stock/counts/{countId}/cancel')]
    public function cancel(int $spaceId, int $countId): JSONResponse {
        return $this->answer(fn () => $this->counts->cancel($spaceId, $countId));
    }

    private function answer(callable $callback, int $successStatus = Http::STATUS_OK): JSONResponse {
        $response = $this->respond($callback, $successStatus);
        $data = $response->getData();
        $status = is_array($data) && is_string($data['error'] ?? null) ? (self::STATUS[$data['error']] ?? null) : null;
        if ($status !== null) {
            $response->setStatus($status);
        }
        return $response;
    }
}
