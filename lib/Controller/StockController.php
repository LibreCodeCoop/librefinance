<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Stock\StockService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Quantities of the catalog products. Nothing here creates an accounting entry.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceStockList from ResponseDefinitions
 * @psalm-import-type LibreFinanceStockMovementList from ResponseDefinitions
 * @psalm-import-type LibreFinanceStockProduct from ResponseDefinitions
 * @psalm-import-type LibreFinanceStockRecorded from ResponseDefinitions
 * @psalm-import-type LibreFinanceStockSettings from ResponseDefinitions
 */
final class StockController extends ApiController {
    /** Codes of this domain the shared mapping does not know. */
    private const STATUS = [
        'stock_product_not_found' => Http::STATUS_NOT_FOUND,
        'stock_movement_not_found' => Http::STATUS_NOT_FOUND,
        'stock_not_tracked' => Http::STATUS_CONFLICT,
        'stock_already_open' => Http::STATUS_CONFLICT,
        'stock_would_be_negative' => Http::STATUS_CONFLICT,
        'stock_value_missing' => Http::STATUS_CONFLICT,
        'stock_cost_unknown' => Http::STATUS_CONFLICT,
        'stock_value_needs_no_negative' => Http::STATUS_CONFLICT,
        'stock_value_off' => Http::STATUS_CONFLICT,
        'stock_decimals_in_use' => Http::STATUS_CONFLICT,
        'stock_movement_corrected' => Http::STATUS_CONFLICT,
        'stock_movement_is_correction' => Http::STATUS_CONFLICT,
    ];

    public function __construct(string $appName, IRequest $request, private StockService $stock) {
        parent::__construct($appName, $request);
    }

    /**
     * List the products that track stock with their balances, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param int $afterId Cursor: only products with a greater item identifier
     * @param string $search Part of the name, or the exact code or barcode
     * @param bool $belowMinimum Only the products with less than their minimum quantity
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceStockList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Products; quantities are exact decimal text
     * 401: Authentication required
     * 403: Capability stock.read denied or module disabled
     * 404: Workspace not found
     * 422: Invalid search
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/stock')]
    public function index(int $spaceId, int $afterId = 0, string $search = '', bool $belowMinimum = false): JSONResponse {
        return $this->answer(fn () => $this->stock->list($spaceId, $afterId, $search, $belowMinimum));
    }

    /**
     * Choose whether a balance may go below zero
     *
     * @param int $spaceId Workspace identifier
     * @param bool $allowNegative True records the movement and shows the negative balance; false refuses it
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceStockSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: Settings saved
     * 401: Authentication required
     * 403: Capability stock.manage denied or module disabled
     * 404: Workspace not found
     * 409: The stock value is on and needs balances that are never negative
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/stock/settings')]
    public function settings(int $spaceId, bool $allowNegative): JSONResponse {
        return $this->answer(fn () => $this->stock->settings($spaceId, $allowNegative));
    }

    /**
     * Track the stock of a product, change how it is counted, or stop tracking it
     *
     * @param int $spaceId Workspace identifier
     * @param int $itemId Catalog item identifier; services are refused
     * @param bool $tracked False stops new movements and keeps the history
     * @param int $decimals Decimal places of its quantities, from 0 to 3
     * @param ?string $minimum Minimum quantity as decimal text; null for none
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceStockProduct, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The product and its balance
     * 401: Authentication required
     * 403: Capability stock.manage denied or module disabled
     * 404: Workspace or item not found
     * 409: Recorded quantities use more decimal places
     * 422: Not a product, or an invalid number
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/stock/items/{itemId}')]
    public function track(int $spaceId, int $itemId, bool $tracked = true, int $decimals = 0, ?string $minimum = null): JSONResponse {
        return $this->answer(fn () => $this->stock->track($spaceId, $itemId, $tracked, $decimals, $minimum));
    }

    /**
     * The movements of a product, newest first, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param int $itemId Catalog item identifier
     * @param int $beforeId Cursor: only movements with a smaller identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceStockMovementList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: The product and its movements
     * 401: Authentication required
     * 403: Capability stock.read denied or module disabled
     * 404: Workspace not found, or the product never tracked stock
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/stock/items/{itemId}/movements')]
    public function movements(int $spaceId, int $itemId, int $beforeId = 0): JSONResponse {
        return $this->answer(fn () => $this->stock->movements($spaceId, $itemId, $beforeId));
    }

    /**
     * Record stock in, stock out, an adjustment or the opening quantity
     *
     * It creates no accounting entry, unless the stock value is on: then the value of the units is posted.
     *
     * @param int $spaceId Workspace identifier
     * @param int $itemId Catalog item identifier
     * @param string $kind in, out, adjustment or opening; the last two need stock.manage
     * @param string $quantity Decimal text such as "1.5"; only an adjustment has a sign
     * @param string $date Day of the movement (YYYY-MM-DD), not in the future
     * @param string $reason in: purchase, customer_return, production, other; out: sale, supplier_return, use, other; adjustment: count, loss, found, other; opening: opening
     * @param string $requestKey Key chosen by the client (8 to 80 letters, digits, colon, hyphen or underscore); repeating it records nothing new
     * @param ?string $note Note up to 500 characters; required for the reason other
     * @param ?int $costMinor With the stock value on, the total cost of what comes in, with freight and other costs, in minor units; required for in and opening, except for a customer return
     * @param ?int $saleMinor With the stock value on, the amount of the sale or of the return without taxes, in minor units; only for the margin report
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceStockRecorded, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: The movement and the new balance; replayed is true when the key was already used for it
     * 401: Authentication required
     * 403: Capability denied or module disabled
     * 404: Workspace not found
     * 409: Not tracked, already opened, it would be negative, the key belongs to another movement, the fiscal period is closed, or the product has units without a value
     * 422: Invalid kind, quantity, date, reason, note, key or amount
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/stock/items/{itemId}/movements')]
    public function record(int $spaceId, int $itemId, string $kind = '', string $quantity = '', string $date = '',
        string $reason = '', string $requestKey = '', ?string $note = null, ?int $costMinor = null, ?int $saleMinor = null): JSONResponse {
        return $this->answer(fn () => $this->stock->record($spaceId, $itemId, $kind, $quantity, $date, $reason, $note, $requestKey,
            $costMinor, $saleMinor), Http::STATUS_CREATED);
    }

    /**
     * Correct a movement with a new one of the opposite quantity, linked to it
     *
     * @param int $spaceId Workspace identifier
     * @param int $movementId Movement to correct; each one is corrected once
     * @param string $date Day of the correction (YYYY-MM-DD), not before the movement nor in the future
     * @param string $note Why it was wrong
     * @param string $requestKey As in the record operation
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceStockRecorded, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: The correction and the new balance
     * 401: Authentication required
     * 403: Capability denied or module disabled
     * 404: Workspace or movement not found
     * 409: Already corrected, itself a correction, not tracked, it would be negative, or the fiscal period is closed
     * 422: Invalid date, note or key
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/stock/movements/{movementId}/correct')]
    public function correct(int $spaceId, int $movementId, string $date = '', string $note = '', string $requestKey = ''): JSONResponse {
        return $this->answer(fn () => $this->stock->correct($spaceId, $movementId, $date, $note, $requestKey), Http::STATUS_CREATED);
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
