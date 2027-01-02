<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Pricing\PriceListService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Price lists and discount limits of a workspace.
 *
 * @psalm-import-type LibreFinanceDiscountLimitInput from ResponseDefinitions
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceItemPrice from ResponseDefinitions
 * @psalm-import-type LibreFinancePriceListInput from ResponseDefinitions
 * @psalm-import-type LibreFinancePriceLists from ResponseDefinitions
 */
final class PriceListController extends ApiController {
    public function __construct(string $appName, IRequest $request, private PriceListService $prices) {
        parent::__construct($appName, $request);
    }

    /**
     * Price lists and discount limits
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePriceLists, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: All lists, active or not
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/price-lists')]
    public function index(int $spaceId): JSONResponse {
        return $this->respond(fn() => $this->prices->lists($spaceId));
    }

    /**
     * Create a price list
     *
     * @param int $spaceId Workspace identifier
     * @param LibreFinancePriceListInput $list Content. value is minor units, or basis points for percent
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinancePriceLists, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: All lists
     * 401: Authentication required
     * 403: Capability items.manage denied or module disabled
     * 404: Workspace, item or customer not found
     * 409: The workspace reached the limit of lists
     * 422: Invalid list
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/price-lists')]
    public function create(int $spaceId, array $list): JSONResponse {
        return $this->respond(fn() => $this->prices->save($spaceId, null, 0, $list), Http::STATUS_CREATED);
    }

    /**
     * Replace a price list
     *
     * Documents already saved keep their prices.
     *
     * @param int $spaceId Workspace identifier
     * @param int $listId Price list identifier
     * @param int $expectedRevision Revision last read
     * @param LibreFinancePriceListInput $list Content. value is minor units, or basis points for percent
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePriceLists, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: All lists
     * 401: Authentication required
     * 403: Capability items.manage denied or module disabled
     * 404: Workspace, list, item or customer not found
     * 409: The list changed meanwhile
     * 422: Invalid list
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/price-lists/{listId}')]
    public function update(int $spaceId, int $listId, int $expectedRevision, array $list): JSONResponse {
        return $this->respond(fn() => $this->prices->save($spaceId, $listId, $expectedRevision, $list));
    }

    /**
     * Price of an item for a customer, and the rule that set it
     *
     * @param int $spaceId Workspace identifier
     * @param int $itemId Product or service
     * @param string $on Day (YYYY-MM-DD)
     * @param int $quantity Quantity
     * @param int $contactId Customer; 0 for none
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceItemPrice, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The price; rule is null for the catalogue price
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace or item not found
     * 422: Invalid quantity or date
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/item-price')]
    public function price(int $spaceId, int $itemId, string $on, int $quantity = 1, int $contactId = 0): JSONResponse {
        return $this->respond(fn() => $this->prices->price($spaceId, $itemId, $contactId, $quantity, $on));
    }

    /**
     * Replace the discount limits of the roles
     *
     * A role that is absent or has a null maxBps has no limit.
     *
     * @param int $spaceId Workspace identifier
     * @param list<LibreFinanceDiscountLimitInput> $limits Limits in basis points
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePriceLists, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Saved
     * 401: Authentication required
     * 403: The owner role denied or module disabled
     * 404: Workspace not found
     * 422: Invalid limit
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/discount-limits')]
    public function limits(int $spaceId, array $limits): JSONResponse {
        return $this->respond(fn() => $this->prices->saveLimits($spaceId, $limits));
    }
}
