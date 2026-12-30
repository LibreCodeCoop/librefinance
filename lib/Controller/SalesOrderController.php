<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Orders\SalesOrderService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Sales orders of a workspace.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceSalesOrder from ResponseDefinitions
 * @psalm-import-type LibreFinanceSalesOrderInput from ResponseDefinitions
 * @psalm-import-type LibreFinanceSalesOrderInvoice from ResponseDefinitions
 * @psalm-import-type LibreFinanceSalesOrderList from ResponseDefinitions
 * @psalm-import-type LibreFinanceSalesOrderPart from ResponseDefinitions
 */
final class SalesOrderController extends ApiController {
    public function __construct(string $appName, IRequest $request, private SalesOrderService $orders) {
        parent::__construct($appName, $request);
    }

    /**
     * Sales orders, newest first
     *
     * @param int $spaceId Workspace identifier
     * @param string $filter pending (something to deliver or invoice), all, open, closed or cancelled
     * @param int $beforeId Only orders older than this one; 0 starts at the newest
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSalesOrderList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: At most 50 orders
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace not found
     * 422: Invalid filter
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/sales-orders')]
    public function index(int $spaceId, string $filter = 'pending', int $beforeId = 0): JSONResponse {
        return $this->respond(fn() => $this->orders->list($spaceId, $filter, $beforeId));
    }

    /**
     * One order with its deliveries and invoices
     *
     * @param int $spaceId Workspace identifier
     * @param int $orderId Order identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSalesOrder, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The order
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace or order not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/sales-orders/{orderId}')]
    public function show(int $spaceId, int $orderId): JSONResponse {
        return $this->respond(fn() => $this->orders->show($spaceId, $orderId));
    }

    /**
     * Create a sales order
     *
     * It creates no ledger entry, receivable or stock movement.
     *
     * @param int $spaceId Workspace identifier
     * @param LibreFinanceSalesOrderInput $order Content
     * @param string $number Number, unique in the workspace; empty takes the next one
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceSalesOrder, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Created
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace or contact not found
     * 409: The number exists
     * 422: Invalid content
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/sales-orders')]
    public function create(int $spaceId, array $order, string $number = ''): JSONResponse {
        return $this->respond(fn() => $this->orders->create($spaceId, $order, $number), Http::STATUS_CREATED);
    }

    /**
     * Create the sales order of an accepted quote
     *
     * Repeating it returns the same order.
     *
     * @param int $spaceId Workspace identifier
     * @param int $quoteId Quote identifier
     * @param string $number Order number; empty takes the next one
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceSalesOrder, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: The order
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace or quote not found
     * 409: The quote is not accepted or already became an invoice, or the number exists
     * 422: The content is no longer valid
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/quotes/{quoteId}/order')]
    public function fromQuote(int $spaceId, int $quoteId, string $number = ''): JSONResponse {
        return $this->respond(fn() => $this->orders->fromQuote($spaceId, $quoteId, $number), Http::STATUS_CREATED);
    }

    /**
     * Change an order that has no delivery or invoice yet
     *
     * @param int $spaceId Workspace identifier
     * @param int $orderId Order identifier
     * @param int $expectedRevision Revision last read
     * @param LibreFinanceSalesOrderInput $order Content; kind of a line is service unless given, and never touches stock
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSalesOrder, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Saved
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace or order not found
     * 409: The order is closed or changed meanwhile, or it has a delivery or invoice
     * 422: Invalid content
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/sales-orders/{orderId}')]
    public function update(int $spaceId, int $orderId, int $expectedRevision, array $order): JSONResponse {
        return $this->respond(fn() => $this->orders->update($spaceId, $orderId, $expectedRevision, $order));
    }

    /**
     * Record a delivery
     *
     * More than what is left is refused. Repeating a key records nothing new.
     *
     * @param int $spaceId Workspace identifier
     * @param int $orderId Order identifier
     * @param int $expectedRevision Revision last read
     * @param string $requestKey One key per click, 12 to 64 characters of A-Z a-z 0-9 _ . : -
     * @param string $on Day of the delivery (YYYY-MM-DD)
     * @param list<LibreFinanceSalesOrderPart> $parts Quantity of each line
     * @param string|null $note Note, at most 500 characters
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSalesOrder, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Recorded
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace or order not found
     * 409: The order is closed or changed meanwhile, or the quantity exceeds what is left
     * 422: Invalid quantity, date or key
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/sales-orders/{orderId}/deliveries')]
    public function deliver(int $spaceId, int $orderId, int $expectedRevision, string $requestKey, string $on, array $parts, ?string $note = null): JSONResponse {
        return $this->respond(fn() => $this->orders->deliver($spaceId, $orderId, $expectedRevision, $requestKey, $on, $parts, $note));
    }

    /**
     * Undo a delivery recorded by mistake
     *
     * The record stays, marked as undone.
     *
     * @param int $spaceId Workspace identifier
     * @param int $orderId Order identifier
     * @param int $eventId Delivery identifier
     * @param int $expectedRevision Revision last read
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSalesOrder, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Undone
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace, order or delivery not found
     * 409: The order is closed or changed meanwhile
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/sales-orders/{orderId}/deliveries/{eventId}/undo')]
    public function undoDelivery(int $spaceId, int $orderId, int $eventId, int $expectedRevision): JSONResponse {
        return $this->respond(fn() => $this->orders->undoDelivery($spaceId, $orderId, $expectedRevision, $eventId));
    }

    /**
     * Create a draft invoice with a part of the order
     *
     * Repeating a key returns the same invoice.
     *
     * @param int $spaceId Workspace identifier
     * @param int $orderId Order identifier
     * @param int $expectedRevision Revision last read
     * @param string $requestKey One key per click, 12 to 64 characters of A-Z a-z 0-9 _ . : -
     * @param string $number Invoice number
     * @param string $issueOn Issue date (YYYY-MM-DD)
     * @param string $dueOn Due date (YYYY-MM-DD)
     * @param list<LibreFinanceSalesOrderPart> $parts Quantity of each line
     * @param string|null $excessReason Why more than the order is invoiced; needs invoice.issue
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSalesOrderInvoice, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The draft invoice, which a person still has to issue
     * 401: Authentication required
     * 403: Capability invoice.manage (or invoice.issue, for an excess) denied or module disabled
     * 404: Workspace or order not found
     * 409: The order is closed or changed meanwhile, the quantity exceeds what is left without a reason, or the invoice number exists
     * 422: Invalid invoice data, quantity or key
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/sales-orders/{orderId}/invoices')]
    public function invoice(int $spaceId, int $orderId, int $expectedRevision, string $requestKey, string $number, string $issueOn, string $dueOn, array $parts, ?string $excessReason = null): JSONResponse {
        return $this->respond(fn() => $this->orders->invoice($spaceId, $orderId, $expectedRevision, $requestKey, $number, $issueOn, $dueOn, $parts, $excessReason));
    }

    /**
     * Accept that an edited draft invoice exceeds the order
     *
     * Without it, issuing such an invoice is refused.
     *
     * @param int $spaceId Workspace identifier
     * @param int $orderId Order identifier
     * @param int $invoiceId Invoice made from this order
     * @param string $reason Reason, at most 500 characters
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSalesOrder, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Recorded with the user
     * 401: Authentication required
     * 403: Capability invoice.issue denied or module disabled
     * 404: Workspace, order or invoice not found, or already accepted
     * 422: Missing reason
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/sales-orders/{orderId}/invoices/{invoiceId}/excess')]
    public function acceptExcess(int $spaceId, int $orderId, int $invoiceId, string $reason): JSONResponse {
        return $this->respond(fn() => $this->orders->acceptExcess($spaceId, $orderId, $invoiceId, $reason));
    }

    /**
     * Close or cancel an order
     *
     * Close one that will not be completed; cancel one from which nothing was delivered or invoiced.
     *
     * @param int $spaceId Workspace identifier
     * @param int $orderId Order identifier
     * @param int $expectedRevision Revision last read
     * @param string $status closed or cancelled
     * @param string $reason Reason, at most 500 characters
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSalesOrder, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Saved
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace or order not found
     * 409: The order is closed or changed meanwhile, or it has a delivery or invoice
     * 422: Missing reason
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/sales-orders/{orderId}/finish')]
    public function finish(int $spaceId, int $orderId, int $expectedRevision, string $status, string $reason): JSONResponse {
        return $this->respond(fn() => $this->orders->finish($spaceId, $orderId, $expectedRevision, $status, $reason));
    }
}
