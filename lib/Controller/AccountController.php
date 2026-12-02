<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\LedgerService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccountList from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccountCreated from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccountUpdated from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccountDeletionPreview from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccountDeleted from ResponseDefinitions
 */
final class AccountController extends ApiController {
    public function __construct(string $appName, IRequest $request, private LedgerService $ledger) {
        parent::__construct($appName, $request);
    }

    /**
     * List the accounts of a workspace with their balances
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAccountList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Accounts ordered by code
     * 401: Authentication required
     * 403: Capability accounts.read denied
     * 404: Workspace not found or not visible
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/accounts')]
    public function index(int $spaceId): JSONResponse {
        return $this->respond(fn() => ['accounts' => array_map(
            // The service returns the driver's raw logo_version scalar (a numeric
            // string on some drivers); type it here and preserve null.
            static function (array $account): array {
                $account['logo_version'] = ($account['logo_version'] ?? null) === null
                    ? null : (int)$account['logo_version'];
                return $account;
            },
            $this->ledger->accounts($spaceId),
        )]);
    }

    /**
     * Create an account in the workspace currency
     *
     * @param int $spaceId Workspace identifier
     * @param string $code Account code, 1 to 32 characters of A-Z, 0-9, underscore or hyphen
     * @param string $name Account name, 1 to 150 characters
     * @param string $class Account class: asset, liability, equity, revenue or expense
     * @param bool $isBank Whether this is a bank account (asset class only)
     * @param array{institutionName?: string, institutionCode?: string, branchNumber?: string, accountNumber?: string, accountType?: string, iban?: string, swiftBic?: string} $bankDetails Optional bank identifiers; only for bank accounts
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceAccountCreated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Account created
     * 401: Authentication required
     * 403: Capability accounts.manage denied
     * 404: Workspace not found or not visible
     * 422: Invalid code, name, class or bank details
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/accounts')]
    public function create(int $spaceId, string $code, string $name, string $class, bool $isBank = false, array $bankDetails = []): JSONResponse {
        return $this->respond(fn() => $this->ledger->createAccount($spaceId, $code, $name, $class, $isBank, true, $bankDetails), 201);
    }

    /**
     * Edit account metadata; class, currency and history are never rewritten
     *
     * @param int $spaceId Workspace identifier
     * @param int $accountId Account identifier
     * @param string $name Account name, 1 to 150 characters
     * @param bool $active Whether the account accepts new postings; deactivation needs a zero balance
     * @param array{institutionName?: string, institutionCode?: string, branchNumber?: string, accountNumber?: string, accountType?: string, iban?: string, swiftBic?: string} $bankDetails Optional bank identifiers; only for bank accounts
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAccountUpdated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Account updated
     * 401: Authentication required
     * 403: Capability accounts.manage denied
     * 404: Workspace or account not found in this workspace
     * 409: Account has a balance or is being referenced concurrently
     * 422: Invalid name or bank details
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/accounts/{accountId}')]
    public function update(int $spaceId, int $accountId, string $name, bool $active = true, array $bankDetails = []): JSONResponse {
        return $this->respond(fn() => $this->ledger->updateAccount($spaceId, $accountId, $name, $active, $bankDetails));
    }

    /**
     * Preview whether an account can be physically deleted (not an authorization)
     *
     * @param int $spaceId Workspace identifier
     * @param int $accountId Account identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAccountDeletionPreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Deletion blockers, empty when the account is unused
     * 401: Authentication required
     * 403: Capability accounts.manage denied
     * 404: Workspace or account not found in this workspace
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/accounts/{accountId}/deletion')]
    public function deletionPreview(int $spaceId, int $accountId): JSONResponse {
        return $this->respond(fn() => $this->ledger->accountDeletionPreview($spaceId, $accountId));
    }

    /**
     * Physically delete an entirely unused account
     *
     * @param int $spaceId Workspace identifier
     * @param int $accountId Account identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAccountDeleted, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: Account deleted
     * 401: Authentication required
     * 403: Capability accounts.manage denied
     * 404: Workspace or account not found in this workspace
     * 409: Account is referenced by other records or is being used concurrently
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/accounts/{accountId}')]
    public function delete(int $spaceId, int $accountId): JSONResponse {
        return $this->respond(fn() => $this->ledger->deleteAccount($spaceId, $accountId));
    }
}
