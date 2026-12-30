<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Sales\SalesStoreService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceSalesStore from ResponseDefinitions
 * @psalm-import-type LibreFinanceSalesStoreList from ResponseDefinitions
 * @psalm-import-type LibreFinanceSalesToken from ResponseDefinitions
 * @psalm-import-type LibreFinanceSalesTokenRevoked from ResponseDefinitions
 */
final class SalesStoreController extends ApiController {
    public function __construct(string $appName, IRequest $request, private SalesStoreService $stores) {
        parent::__construct($appName, $request);
    }

    /**
     * List the stores that send daily sales, with their mapping and credentials
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSalesStoreList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Stores; a credential never shows its secret
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace, store or credential not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/sales-stores')]
    public function index(int $spaceId): JSONResponse {
        return $this->respond(fn(): array => $this->stores->list($spaceId));
    }

    /**
     * Register a store
     *
     * @param int $spaceId Workspace identifier
     * @param string $code Name the external system uses for the store
     * @param string $name Name shown to people
     * @param array<string, int> $roles Account identifier by total: discounts, cancellations, refunds, taxes, tips, shipping, paymentFees or platformFees
     * @param array<string, int> $methods Account identifier by payment method, as the external system names it
     * @param array<string, int> $categories Account identifier by sales category; "sales" is the one of a closing without categories
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceSalesStore, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Store registered
     * 401: Authentication required
     * 403: Capability accounts.manage denied
     * 404: Workspace, store or credential not found
     * 409: The code is in use or the store changed meanwhile
     * 422: Invalid data or an account of the wrong kind
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/sales-stores')]
    public function create(int $spaceId, string $code, string $name, array $roles = [], array $methods = [],
        array $categories = []): JSONResponse {
        return $this->respond(fn(): array => $this->stores->create($spaceId, $code, $name, $roles, $methods, $categories), Http::STATUS_CREATED);
    }

    /**
     * Save the name and the account mapping of a store; its code never changes
     *
     * @param int $spaceId Workspace identifier
     * @param int $storeId Store identifier
     * @param int $expectedVersion Version the change is based on
     * @param string $name Name shown to people
     * @param bool $active Whether it may send closings
     * @param array<string, int> $roles Account identifier by total: discounts, cancellations, refunds, taxes, tips, shipping, paymentFees or platformFees
     * @param array<string, int> $methods Account identifier by payment method, as the external system names it
     * @param array<string, int> $categories Account identifier by sales category; "sales" is the one of a closing without categories
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSalesStore, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Store saved
     * 401: Authentication required
     * 403: Capability accounts.manage denied
     * 404: Workspace, store or credential not found
     * 409: The code is in use or the store changed meanwhile
     * 422: Invalid data or an account of the wrong kind
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/sales-stores/{storeId}')]
    public function update(int $spaceId, int $storeId, int $expectedVersion, string $name, bool $active,
        array $roles = [], array $methods = [], array $categories = []): JSONResponse {
        return $this->respond(fn(): array => $this->stores->update($spaceId, $storeId, $expectedVersion, $name, $active,
            $roles, $methods, $categories));
    }

    /**
     * Create a credential that may only send closings of this store
     *
     * @param int $spaceId Workspace identifier
     * @param int $storeId Store identifier
     * @param string $name What uses the credential
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceSalesToken, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Credential, with its secret shown this once
     * 401: Authentication required
     * 403: Capability accounts.manage denied
     * 404: Workspace, store or credential not found
     * 422: Invalid data or an account of the wrong kind
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/sales-stores/{storeId}/tokens')]
    public function createToken(int $spaceId, int $storeId, string $name): JSONResponse {
        return $this->respond(fn(): array => $this->stores->createToken($spaceId, $storeId, $name), Http::STATUS_CREATED);
    }

    /**
     * Revoke a credential at once
     *
     * @param int $spaceId Workspace identifier
     * @param int $storeId Store identifier
     * @param int $tokenId Credential identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSalesTokenRevoked, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Credential revoked
     * 401: Authentication required
     * 403: Capability accounts.manage denied
     * 404: Workspace, store or credential not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/sales-stores/{storeId}/tokens/{tokenId}')]
    public function revokeToken(int $spaceId, int $storeId, int $tokenId): JSONResponse {
        return $this->respond(fn(): array => $this->stores->revokeToken($spaceId, $storeId, $tokenId));
    }
}
