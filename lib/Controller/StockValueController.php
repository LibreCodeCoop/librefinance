<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Stock\StockValueService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Value of the stock and margin of what was sold.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceStockProductValue from ResponseDefinitions
 * @psalm-import-type LibreFinanceStockValueReport from ResponseDefinitions
 * @psalm-import-type LibreFinanceStockValueSettings from ResponseDefinitions
 */
final class StockValueController extends ApiController {
    /** Codes of this domain the shared mapping does not know. */
    private const STATUS = [
        'stock_product_not_found' => Http::STATUS_NOT_FOUND,
        'stock_value_in_use' => Http::STATUS_CONFLICT,
        'stock_value_needs_no_negative' => Http::STATUS_CONFLICT,
        'stock_value_off' => Http::STATUS_CONFLICT,
        'stock_value_without_units' => Http::STATUS_CONFLICT,
    ];

    public function __construct(string $appName, IRequest $request, private StockValueService $values) {
        parent::__construct($appName, $request);
    }

    /**
     * The accounts of the stock value
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceStockValueSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: The accounts; all null while the stock value is off
     * 401: Authentication required
     * 403: Capability stock.read denied or module disabled
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/stock/value/settings')]
    public function settings(int $spaceId): JSONResponse {
        return $this->answer(fn () => $this->values->settings($spaceId));
    }

    /**
     * Turn the stock value on, or change its accounts before anything is posted
     *
     * The accounts are five different active leaf accounts in the currency of the workspace, none of them a bank account.
     *
     * @param int $spaceId Workspace identifier
     * @param int $inventoryAccountId Asset account that holds the value of the stock
     * @param int $purchasesAccountId Expense or liability account where the bills of these goods are recorded
     * @param int $costAccountId Expense account of the cost of goods sold
     * @param int $adjustmentsAccountId Expense account of losses, internal use, counts and rounding
     * @param int $openingAccountId Equity account of the stock that existed before
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceStockValueSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The accounts
     * 401: Authentication required
     * 403: Capability stock.manage or accounts.manage denied, or module disabled
     * 404: Workspace not found
     * 409: Values were already posted, or balances are or may be negative
     * 422: An account cannot be used
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/stock/value/settings')]
    public function saveSettings(int $spaceId, int $inventoryAccountId = 0, int $purchasesAccountId = 0, int $costAccountId = 0,
        int $adjustmentsAccountId = 0, int $openingAccountId = 0): JSONResponse {
        return $this->answer(fn () => $this->values->saveSettings($spaceId, ['inventoryAccountId' => $inventoryAccountId,
            'purchasesAccountId' => $purchasesAccountId, 'costAccountId' => $costAccountId,
            'adjustmentsAccountId' => $adjustmentsAccountId, 'openingAccountId' => $openingAccountId]));
    }

    /**
     * Stock value beside the ledger, and margin of what was sold in a period
     *
     * @param int $spaceId Workspace identifier
     * @param string $from First day of the margin (YYYY-MM-DD)
     * @param string $to Last day of the margin (YYYY-MM-DD)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceStockValueReport, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Values and margins
     * 401: Authentication required
     * 403: Capability stock.read or reports.read denied, or module disabled
     * 404: Workspace not found
     * 409: The stock value is off
     * 422: Invalid dates
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/stock/value')]
    public function report(int $spaceId, string $from = '', string $to = ''): JSONResponse {
        return $this->answer(fn () => $this->values->report($spaceId, $from, $to));
    }

    /**
     * Set the value of the units on hand: the first value of a product, or a correction
     *
     * @param int $spaceId Workspace identifier
     * @param int $itemId Catalog item identifier
     * @param int $valueMinor Total value of the units on hand, in minor units
     * @param int $currentMinor The value it has now, in minor units; another one is refused as a concurrent change
     * @param string $date Day of the entry (YYYY-MM-DD), not in the future
     * @param string $note Where the value comes from
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceStockProductValue, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The product and its value
     * 401: Authentication required
     * 403: Capability stock.manage denied or module disabled
     * 404: Workspace not found, or the product never tracked stock
     * 409: The stock value is off, no units on hand, the value changed meanwhile, or the fiscal period is closed
     * 422: Invalid value, date or note
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/stock/items/{itemId}/value')]
    public function setValue(int $spaceId, int $itemId, int $valueMinor = -1, int $currentMinor = 0, string $date = '', string $note = ''): JSONResponse {
        return $this->answer(fn () => $this->values->setValue($spaceId, $itemId, $valueMinor, $currentMinor, $date, $note));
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
