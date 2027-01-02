<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use DomainException;
use OCA\LibreFinance\Domain\Banking\ChargeRefundService;
use OCA\LibreFinance\Domain\Banking\ChargeService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceCharge from ResponseDefinitions
 * @psalm-import-type LibreFinanceChargeList from ResponseDefinitions
 * @psalm-import-type LibreFinanceChargeRefund from ResponseDefinitions
 * @psalm-import-type LibreFinanceChargeRefundList from ResponseDefinitions
 */
final class ChargeController extends Controller {
    public function __construct(string $appName, IRequest $request, private ChargeService $charges,
        private ChargeRefundService $refunds) {
        parent::__construct($appName, $request);
    }

    /**
     * Issue a bank charge (Pix or boleto) for what is still open on an issued sales invoice
     *
     * When the bank later reports it paid, the invoice is settled automatically on the
     * connection's bank account against the chosen revenue account.
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Sales invoice identifier
     * @param int $connectionId Bank connection whose provider issues the charge
     * @param string $method Method: pix or boleto
     * @param int $counterAccountId Revenue account credited when the charge is settled
     * @param string $requestKey Caller idempotency key (8-64 of A-Z a-z 0-9 _ -): repeating it replays the same charge
     * @param string|null $dueOn Due date (YYYY-MM-DD, Brasília), required for boleto; a Pix without it is an immediate charge
     * @param int|null $expiresInSeconds Validity of an immediate Pix charge in seconds (60 to 31536000, default 7 days)
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceCharge, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_TOO_MANY_REQUESTS|Http::STATUS_SERVICE_UNAVAILABLE, LibreFinanceError, array{}>
     *
     * 201: Charge recorded with the bank's answer (open, failed, or requested when the answer was lost)
     * 401: Authentication required
     * 403: Capability invoice.manage or bank.read denied, or module disabled
     * 404: Workspace, module, connection, invoice or account not found
     * 409: Request key reused with different data, invoice not issued, a live charge already exists, or connection not active
     * 422: Invalid method, date, key, payer data, nothing due, or provider without this charge method
     * 429: Bank rate limited
     * 503: Bank temporarily unavailable
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/charges')]
    public function create(int $spaceId, int $invoiceId, int $connectionId, string $method, int $counterAccountId,
        string $requestKey, ?string $dueOn = null, ?int $expiresInSeconds = null): JSONResponse {
        return $this->respond(fn () => $this->charges->create($spaceId, $invoiceId, $connectionId, $method, $dueOn,
            $counterAccountId, $requestKey, $expiresInSeconds), Http::STATUS_CREATED);
    }

    /**
     * List the bank charges of an invoice (newest first, up to 100)
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Sales invoice identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceChargeList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Stored charges
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/charges')]
    public function index(int $spaceId, int $invoiceId): JSONResponse {
        return $this->respond(fn () => $this->charges->forInvoice($spaceId, $invoiceId));
    }

    /**
     * Ask the bank again for a charge's state; settles the invoice when it was paid
     *
     * For a paid charge it also reads what was refunded or disputed since.
     *
     * @param int $spaceId Workspace identifier
     * @param int $chargeId Stored charge identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCharge, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_TOO_MANY_REQUESTS|Http::STATUS_SERVICE_UNAVAILABLE, LibreFinanceError, array{}>
     *
     * 200: Charge with the bank's current state
     * 401: Authentication required
     * 403: Capability invoice.manage or bank.read denied, or module disabled
     * 404: Workspace, module, connection or charge not found
     * 409: Connection not active
     * 422: Rejected access or provider without charges
     * 429: Bank rate limited
     * 503: Bank temporarily unavailable
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/charges/{chargeId}/refresh')]
    public function refresh(int $spaceId, int $chargeId): JSONResponse {
        return $this->respond(fn () => $this->refunds->refreshCharge($spaceId, $chargeId));
    }

    /**
     * Cancel an open charge at the bank so it can no longer be paid
     *
     * @param int $spaceId Workspace identifier
     * @param int $chargeId Stored charge identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCharge, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_TOO_MANY_REQUESTS|Http::STATUS_SERVICE_UNAVAILABLE, LibreFinanceError, array{}>
     *
     * 200: Charge after cancelling (or unchanged when it is no longer open)
     * 401: Authentication required
     * 403: Capability invoice.manage or bank.read denied, or module disabled
     * 404: Workspace, module, connection or charge not found
     * 409: Connection not active, or creation not yet confirmed by the bank
     * 422: Bank refused, rejected access or provider without charges
     * 429: Bank rate limited
     * 503: Bank temporarily unavailable
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/charges/{chargeId}/cancel')]
    public function cancel(int $spaceId, int $chargeId): JSONResponse {
        return $this->respond(fn () => $this->charges->cancel($spaceId, $chargeId));
    }

    /**
     * Return the money of a paid charge to its payer, in full or in part. MOVES MONEY
     *
     * Nothing is posted to the ledger: the money leaves in a statement line, and a person
     * reverses the receipt of the invoice.
     *
     * @param int $spaceId Workspace identifier
     * @param int $chargeId Stored charge identifier
     * @param int $amountCents Amount to return, up to what was paid and not yet returned
     * @param string $reason Why it is returned (1-140), kept in LibreFinance only
     * @param string $requestKey Caller idempotency key (8-64 of A-Z a-z 0-9 _ -): repeating it replays the same refund
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceChargeRefund, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_TOO_MANY_REQUESTS|Http::STATUS_SERVICE_UNAVAILABLE, LibreFinanceError, array{}>
     *
     * 201: Refund recorded with the provider's answer (refunded, processing or failed)
     * 401: Authentication required
     * 403: Capability bank.manage denied or module disabled
     * 404: Workspace, module, connection or charge not found
     * 409: Request key reused with different data, charge not paid or disputed, or connection not active
     * 422: Invalid amount, reason or key, amount no longer refundable, or provider without refunds
     * 429: Provider rate limited
     * 503: Provider temporarily unavailable
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/charges/{chargeId}/refunds')]
    public function refund(int $spaceId, int $chargeId, int $amountCents, string $reason, string $requestKey): JSONResponse {
        return $this->respond(fn () => $this->refunds->refund($spaceId, $chargeId, $amountCents, $reason, $requestKey), Http::STATUS_CREATED);
    }

    /**
     * List the refunds requested for a charge, newest first
     *
     * @param int $spaceId Workspace identifier
     * @param int $chargeId Stored charge identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceChargeRefundList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Stored refund requests
     * 401: Authentication required
     * 403: Capability bank.read denied or module disabled
     * 404: Workspace, module or charge not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/charges/{chargeId}/refunds')]
    public function refunds(int $spaceId, int $chargeId): JSONResponse {
        return $this->respond(fn () => $this->refunds->refunds($spaceId, $chargeId));
    }

    /**
     * Ask the provider about a refund without a final answer
     *
     * A refund the provider does not know is sent again with the same identifier.
     *
     * @param int $spaceId Workspace identifier
     * @param int $chargeId Stored charge identifier
     * @param int $refundId Stored refund identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceChargeRefund, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_TOO_MANY_REQUESTS|Http::STATUS_SERVICE_UNAVAILABLE, LibreFinanceError, array{}>
     *
     * 200: Refund with the provider's current state
     * 401: Authentication required
     * 403: Capability bank.manage denied or module disabled
     * 404: Workspace, module, connection, charge or refund not found
     * 409: Connection not active
     * 422: Rejected access or provider without refunds
     * 429: Provider rate limited
     * 503: Provider temporarily unavailable
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/charges/{chargeId}/refunds/{refundId}/refresh')]
    public function refreshRefund(int $spaceId, int $chargeId, int $refundId): JSONResponse {
        return $this->respond(fn () => $this->refunds->refresh($spaceId, $chargeId, $refundId));
    }

    private function respond(callable $operation, int $status = Http::STATUS_OK): JSONResponse {
        try {
            return new JSONResponse($operation(), $status);
        } catch (DomainException $exception) {
            $code = $exception->getMessage();
            return new JSONResponse(['error' => $code], match ($code) {
                'space_not_found', 'module_not_found', 'connection_not_found', 'charge_not_found', 'charge_refund_not_found', 'invoice_not_found',
                'payment_account_not_found' => Http::STATUS_NOT_FOUND,
                'permission_denied', 'module_disabled' => Http::STATUS_FORBIDDEN,
                'authentication_required' => Http::STATUS_UNAUTHORIZED,
                'idempotency_conflict', 'sync_connection_inactive', 'invoice_not_issued', 'charge_already_open',
                'charge_not_confirmed', 'charge_not_paid', 'charge_disputed' => Http::STATUS_CONFLICT,
                'charge_rate_limited' => Http::STATUS_TOO_MANY_REQUESTS,
                'charge_provider_unavailable' => Http::STATUS_SERVICE_UNAVAILABLE,
                default => Http::STATUS_UNPROCESSABLE_ENTITY,
            });
        }
    }
}
