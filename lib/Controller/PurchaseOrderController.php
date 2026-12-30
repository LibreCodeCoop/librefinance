<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Purchasing\PurchaseOrderService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Purchase orders, their approval, receipts and supplier bills.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinancePurchaseOrderDetail from ResponseDefinitions
 * @psalm-import-type LibreFinancePurchaseOrderList from ResponseDefinitions
 * @psalm-import-type LibreFinancePurchaseOrderSettings from ResponseDefinitions
 */
final class PurchaseOrderController extends ApiController {
    /** Codes of this domain the shared mapping does not know. */
    private const STATUS = [
        'purchase_approval_limit' => Http::STATUS_FORBIDDEN,
        'purchase_other_approver' => Http::STATUS_FORBIDDEN,
        'purchase_order_not_found' => Http::STATUS_NOT_FOUND,
        'purchase_receipt_not_found' => Http::STATUS_NOT_FOUND,
        'purchase_order_status' => Http::STATUS_CONFLICT,
        'purchase_order_in_use' => Http::STATUS_CONFLICT,
        'purchase_line_in_use' => Http::STATUS_CONFLICT,
        'purchase_exceeds_order' => Http::STATUS_CONFLICT,
        'purchase_receipt_undone' => Http::STATUS_CONFLICT,
        'invoice_number_conflict' => Http::STATUS_CONFLICT,
    ];

    public function __construct(string $appName, IRequest $request, private PurchaseOrderService $orders) {
        parent::__construct($appName, $request);
    }

    /**
     * List the purchase orders, newest first, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param int $beforeId Cursor: only orders with a smaller identifier
     * @param string $status draft, pending, approved, closed or cancelled; empty for all
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePurchaseOrderList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Orders
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace not found
     * 422: Invalid status
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/purchase-orders')]
    public function index(int $spaceId, int $beforeId = 0, string $status = ''): JSONResponse {
        return $this->answer(fn () => $this->orders->list($spaceId, $beforeId, $status));
    }

    /**
     * Create a draft purchase order. It creates no accounting entry and no payable
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Supplier
     * @param list<array{id?: ?int, itemId?: ?int, description: string, quantity: int, unitPriceMinor: int}> $lines Lines in order, up to 200; id keeps an existing line, itemId names a catalog item
     * @param ?string $expectedOn Expected day (YYYY-MM-DD)
     * @param ?string $note Note up to 1000 characters
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinancePurchaseOrderDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: The draft
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace not found
     * 422: Invalid lines, date or note
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/purchase-orders')]
    public function create(int $spaceId, int $contactId = 0, array $lines = [], ?string $expectedOn = null, ?string $note = null): JSONResponse {
        return $this->answer(fn () => $this->orders->create($spaceId, $contactId, $expectedOn, $note, $lines), Http::STATUS_CREATED);
    }

    /**
     * Who may approve purchase orders
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePurchaseOrderSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: The rules
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/purchase-order-settings')]
    public function settings(int $spaceId): JSONResponse {
        return $this->answer(fn () => $this->orders->settings($spaceId));
    }

    /**
     * Change who may approve purchase orders. Owners only
     *
     * @param int $spaceId Workspace identifier
     * @param bool $otherApprover Who requested or last changed an order may not approve it
     * @param int $operatorLimitMinor Highest total an operator may approve, in minor units; 0 for none
     * @param ?int $managerLimitMinor Highest total a manager may approve, in minor units; null for no limit
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePurchaseOrderSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The rules
     * 401: Authentication required
     * 403: Owner role denied or module disabled
     * 404: Workspace not found
     * 422: Invalid limits
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/purchase-order-settings')]
    public function saveSettings(int $spaceId, bool $otherApprover = false, int $operatorLimitMinor = 0, ?int $managerLimitMinor = null): JSONResponse {
        return $this->answer(fn () => $this->orders->saveSettings($spaceId, $otherApprover, $operatorLimitMinor, $managerLimitMinor));
    }

    /**
     * A purchase order with its receipts, bills and history
     *
     * @param int $spaceId Workspace identifier
     * @param int $orderId Order identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePurchaseOrderDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: The order
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace or order not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/purchase-orders/{orderId}')]
    public function show(int $spaceId, int $orderId): JSONResponse {
        return $this->answer(fn () => $this->orders->show($spaceId, $orderId));
    }

    /**
     * Change an order. One that was approved needs a new approval
     *
     * @param int $spaceId Workspace identifier
     * @param int $orderId Order identifier
     * @param int $expectedVersion Version of the order the person saw
     * @param int $contactId Supplier
     * @param list<array{id?: ?int, itemId?: ?int, description: string, quantity: int, unitPriceMinor: int}> $lines Lines in order, up to 200; id keeps an existing line, itemId names a catalog item
     * @param ?string $expectedOn Expected day (YYYY-MM-DD)
     * @param ?string $note Note up to 1000 characters
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePurchaseOrderDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The order, back to draft
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace or order not found
     * 409: The order changed meanwhile, is closed, or a line already arrived or was billed
     * 422: Invalid lines, date or note
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/purchase-orders/{orderId}')]
    public function update(int $spaceId, int $orderId, int $expectedVersion = 0, int $contactId = 0, array $lines = [], ?string $expectedOn = null, ?string $note = null): JSONResponse {
        return $this->answer(fn () => $this->orders->update($spaceId, $orderId, $expectedVersion, $contactId, $expectedOn, $note, $lines));
    }

    /**
     * Request, approve, reject, close, reopen or cancel an order
     *
     * @param int $spaceId Workspace identifier
     * @param int $orderId Order identifier
     * @param int $expectedVersion Version of the order the person saw
     * @param string $action request, approve, reject, close, reopen or cancel
     * @param ?string $note Note up to 500 characters; required to reject or cancel
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePurchaseOrderDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The order
     * 401: Authentication required
     * 403: Capability invoice.manage, the approval is above the limit of the role or needs another person, denied or module disabled
     * 404: Workspace or order not found
     * 409: The order changed meanwhile, or its status does not allow the action
     * 422: Invalid action or missing note
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/purchase-orders/{orderId}/decision')]
    public function decide(int $spaceId, int $orderId, int $expectedVersion = 0, string $action = '', ?string $note = null): JSONResponse {
        return $this->answer(fn () => $this->orders->decide($spaceId, $orderId, $expectedVersion, $action, $note));
    }

    /**
     * Record what arrived, in full or in part. It creates no accounting entry
     *
     * @param int $spaceId Workspace identifier
     * @param int $orderId Order identifier
     * @param string $receivedOn Day of the receipt (YYYY-MM-DD), not in the future
     * @param list<array{lineId: int, quantity: int}> $lines Quantity that arrived of each line
     * @param string $requestKey Key chosen by the client (8 to 80 letters, digits, colon, hyphen or underscore); repeating it records nothing new
     * @param ?string $note Note up to 500 characters
     * @param bool $allowExcess Explicit decision to go beyond the order; needs a manager and a note
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinancePurchaseOrderDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: The order; also when the key was already used for this receipt
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace or order not found
     * 409: Not approved, beyond the order without the decision, or the key belongs to another request
     * 422: Invalid lines, date, note or key
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/purchase-orders/{orderId}/receipts')]
    public function receive(int $spaceId, int $orderId, string $receivedOn = '', array $lines = [], string $requestKey = '', ?string $note = null, bool $allowExcess = false): JSONResponse {
        return $this->answer(fn () => $this->orders->receive($spaceId, $orderId, $receivedOn, $lines, $note, $allowExcess, $requestKey), Http::STATUS_CREATED);
    }

    /**
     * Undo a receipt with an opposite one. Both stay in the order
     *
     * @param int $spaceId Workspace identifier
     * @param int $orderId Order identifier
     * @param int $receiptId Receipt to undo
     * @param string $note Why it was wrong
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinancePurchaseOrderDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: The order
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace or order not found
     * 409: Already undone, or the order is not approved
     * 422: Missing note
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/purchase-orders/{orderId}/receipts/{receiptId}/undo')]
    public function undoReceipt(int $spaceId, int $orderId, int $receiptId, string $note = ''): JSONResponse {
        return $this->answer(fn () => $this->orders->undoReceipt($spaceId, $orderId, $receiptId, $note), Http::STATUS_CREATED);
    }

    /**
     * Make a draft supplier bill from the order
     *
     * @param int $spaceId Workspace identifier
     * @param int $orderId Order identifier
     * @param string $number Number of the bill
     * @param string $issueOn Issue day of the bill (YYYY-MM-DD)
     * @param string $dueOn Due day of the bill (YYYY-MM-DD)
     * @param string $country Two-letter country code of the bill
     * @param list<array{lineId: int, quantity: int, unitPriceMinor?: int}> $lines Quantity to bill of each line; the price of the order unless another is given
     * @param string $requestKey Key chosen by the client (8 to 80 letters, digits, colon, hyphen or underscore); repeating it records nothing new
     * @param ?string $note Note up to 500 characters
     * @param bool $allowExcess Explicit decision to go beyond the order; needs a manager and a note
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinancePurchaseOrderDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: The order with its draft bill; the same bill when the key was already used for it
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace or order not found
     * 409: Not approved, beyond the order without the decision, number already used, or the key belongs to another request
     * 422: Invalid lines, dates, number, note or key
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/purchase-orders/{orderId}/bills')]
    public function bill(int $spaceId, int $orderId, string $number = '', string $issueOn = '', string $dueOn = '', string $country = '', array $lines = [], string $requestKey = '', ?string $note = null, bool $allowExcess = false): JSONResponse {
        return $this->answer(fn () => $this->orders->bill($spaceId, $orderId, $number, $issueOn, $dueOn, $country, $lines, $note, $allowExcess, $requestKey), Http::STATUS_CREATED);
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
