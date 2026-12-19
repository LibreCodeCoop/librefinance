<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use DomainException;
use OCA\LibreFinance\Domain\Banking\PixLiveService;
use OCA\LibreFinance\Domain\Banking\PixRefundService;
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
 * @psalm-import-type LibreFinanceLivePixList from ResponseDefinitions
 * @psalm-import-type LibreFinancePixRefund from ResponseDefinitions
 * @psalm-import-type LibreFinancePixRefundList from ResponseDefinitions
 * @psalm-import-type LibreFinanceReceivedPixList from ResponseDefinitions
 */
final class PixController extends Controller {
    public function __construct(string $appName, IRequest $request, private PixRefundService $pix,
        private PixLiveService $live) {
        parent::__construct($appName, $request);
    }

    /**
     * List the Pix received by a connection's account, live from the bank, with their refunds
     *
     * @param int $spaceId Workspace identifier
     * @param int $connectionId Connection identifier
     * @param string $from First calendar day (YYYY-MM-DD, Brasília)
     * @param string $to Last calendar day (YYYY-MM-DD, Brasília); at most 7 days, not in the future
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceReceivedPixList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_TOO_MANY_REQUESTS|Http::STATUS_SERVICE_UNAVAILABLE, LibreFinanceError, array{}>
     *
     * 200: Received Pix, newest first, with refundable amount and refunds
     * 401: Authentication required
     * 403: Capability bank.read denied or module disabled
     * 404: Workspace, module or connection not found
     * 409: Connection not active
     * 422: Invalid window, provider without Pix support or rejected access
     * 429: Bank rate limited
     * 503: Bank temporarily unavailable
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/connections/{connectionId}/pix')]
    public function received(int $spaceId, int $connectionId, string $from, string $to): JSONResponse {
        return $this->respond(fn () => $this->pix->received($spaceId, $connectionId, $from, $to));
    }

    /**
     * Refund (devolução) part or all of a received Pix. Moves money: needs bank.manage
     *
     * @param int $spaceId Workspace identifier
     * @param int $connectionId Connection identifier
     * @param string $endToEndId End-to-end id of the received Pix
     * @param int $amountCents Amount to refund in cents; at most the amount still refundable
     * @param string $description Reason shown to the payer (1-140 characters)
     * @param string $requestKey Caller idempotency key (8-64 of A-Z a-z 0-9 _ -): repeating it replays the same request
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinancePixRefund, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_TOO_MANY_REQUESTS|Http::STATUS_SERVICE_UNAVAILABLE, LibreFinanceError, array{}>
     *
     * 201: Refund recorded with the bank's answer (refunded, processing or failed)
     * 401: Authentication required
     * 403: Capability bank.manage denied or module disabled
     * 404: Workspace, module, connection or Pix not found
     * 409: Request key reused with different data, or connection not active
     * 422: Invalid amount, description, key or id, amount above what is refundable, or provider without Pix support
     * 429: Bank rate limited before anything was requested
     * 503: Bank temporarily unavailable before anything was requested
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/connections/{connectionId}/pix/{endToEndId}/refunds')]
    public function refund(int $spaceId, int $connectionId, string $endToEndId, int $amountCents,
        string $description, string $requestKey): JSONResponse {
        return $this->respond(fn () => $this->pix->refund($spaceId, $connectionId, $endToEndId,
            $amountCents, $description, $requestKey), Http::STATUS_CREATED);
    }

    /**
     * List the Pix refunds requested through a connection (newest first, up to 200)
     *
     * @param int $spaceId Workspace identifier
     * @param int $connectionId Connection identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePixRefundList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Stored refund requests
     * 401: Authentication required
     * 403: Capability bank.read denied or module disabled
     * 404: Workspace, module or connection not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/connections/{connectionId}/pix-refunds')]
    public function refunds(int $spaceId, int $connectionId): JSONResponse {
        return $this->respond(fn () => $this->pix->refunds($spaceId, $connectionId));
    }

    /**
     * Ask the bank again for the state of a refund that is still processing
     *
     * @param int $spaceId Workspace identifier
     * @param int $connectionId Connection identifier
     * @param int $refundId Stored refund request identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePixRefund, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_TOO_MANY_REQUESTS|Http::STATUS_SERVICE_UNAVAILABLE, LibreFinanceError, array{}>
     *
     * 200: Refund with the bank's current state
     * 401: Authentication required
     * 403: Capability bank.manage denied or module disabled
     * 404: Workspace, module, connection or refund not found
     * 409: Connection not active
     * 422: Rejected access or provider without Pix support
     * 429: Bank rate limited
     * 503: Bank temporarily unavailable
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/connections/{connectionId}/pix-refunds/{refundId}/refresh')]
    public function refresh(int $spaceId, int $connectionId, int $refundId): JSONResponse {
        return $this->respond(fn () => $this->pix->refresh($spaceId, $connectionId, $refundId));
    }

    /**
     * Received Pix recorded live and not yet in the statement (provisional), recently linked ones and the last poll
     *
     * @param int $spaceId Workspace identifier
     * @param int $connectionId Connection identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceLivePixList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Provisional and recently linked received Pix, newest first
     * 401: Authentication required
     * 403: Capability bank.read denied or module disabled
     * 404: Workspace, module or connection not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/connections/{connectionId}/pix-live')]
    public function live(int $spaceId, int $connectionId): JSONResponse {
        return $this->respond(fn () => $this->live->live($spaceId, $connectionId));
    }

    /**
     * Read the bank's Pix API now and record new received Pix (read-only at the bank)
     *
     * @param int $spaceId Workspace identifier
     * @param int $connectionId Connection identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceLivePixList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_TOO_MANY_REQUESTS|Http::STATUS_SERVICE_UNAVAILABLE, LibreFinanceError, array{}>
     *
     * 200: Updated provisional and recently linked received Pix
     * 401: Authentication required
     * 403: Capability bank.read denied or module disabled
     * 404: Workspace, module or connection not found
     * 409: Connection not active
     * 422: Provider without Pix support or rejected access
     * 429: Bank rate limited
     * 503: Bank temporarily unavailable
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/connections/{connectionId}/pix-live/poll')]
    public function poll(int $spaceId, int $connectionId): JSONResponse {
        return $this->respond(fn () => $this->live->pollNow($spaceId, $connectionId));
    }

    private function respond(callable $operation, int $status = Http::STATUS_OK): JSONResponse {
        try {
            return new JSONResponse($operation(), $status);
        } catch (DomainException $exception) {
            $code = $exception->getMessage();
            return new JSONResponse(['error' => $code], match ($code) {
                'space_not_found', 'module_not_found', 'connection_not_found', 'pix_not_found', 'pix_refund_not_found' => Http::STATUS_NOT_FOUND,
                'permission_denied', 'module_disabled' => Http::STATUS_FORBIDDEN,
                'authentication_required' => Http::STATUS_UNAUTHORIZED,
                'idempotency_conflict', 'sync_connection_inactive' => Http::STATUS_CONFLICT,
                'pix_rate_limited' => Http::STATUS_TOO_MANY_REQUESTS,
                'pix_provider_unavailable', 'pix_refund_not_sent' => Http::STATUS_SERVICE_UNAVAILABLE,
                default => Http::STATUS_UNPROCESSABLE_ENTITY,
            });
        }
    }
}
