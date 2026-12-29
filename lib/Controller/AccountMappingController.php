<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\AccountMappingService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Account reporting nature and mappings of accounts to external code schemes
 * (for example a national referential chart). Reads need accounts.read,
 * changes need accounts.manage. Postings and balances are never changed.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccountSchemeList from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccountMapping from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccountMappingList from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccountMappingDeleted from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccountMappingCompleteness from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccountCashFlowActivity from ResponseDefinitions
 * @psalm-import-type LibreFinanceAccountNature from ResponseDefinitions
 */
final class AccountMappingController extends ApiController {
    private const STATUS = [
        'account_scheme_not_found' => 404,
        'account_mapping_not_found' => 404,
        'account_mapping_overlap' => 409,
    ];

    public function __construct(string $appName, IRequest $request, private AccountMappingService $mappings) {
        parent::__construct($appName, $request);
    }

    private function run(callable $callback, int $status = 200): JSONResponse {
        $response = $this->respond($callback, $status);
        $data = $response->getData();
        if ($response->getStatus() === 422 && is_array($data) && isset(self::STATUS[(string)($data['error'] ?? '')])) {
            return new JSONResponse($data, self::STATUS[(string)$data['error']]);
        }
        return $response;
    }

    /**
     * List the installed account code schemes
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAccountSchemeList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Schemes sorted by identifier; always includes the built-in custom scheme
     * 401: Authentication required
     * 403: Capability accounts.read denied
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/account-schemes')]
    public function schemes(int $spaceId): JSONResponse {
        return $this->run(fn () => ['schemes' => $this->mappings->schemes($spaceId)]);
    }

    /**
     * List account mappings
     *
     * @param int $spaceId Workspace identifier
     * @param string $scheme Only mappings of this scheme (empty for all)
     * @param int|null $accountId Only mappings of this account
     * @param int $afterId Cursor: only mappings with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAccountMappingList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of up to 200 mappings
     * 401: Authentication required
     * 403: Capability accounts.read denied
     * 404: Workspace not found
     * 422: Invalid cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/account-mappings')]
    public function index(int $spaceId, string $scheme = '', ?int $accountId = null, int $afterId = 0): JSONResponse {
        return $this->run(fn () => $this->mappings->list($spaceId, $scheme, $accountId, $afterId));
    }

    /**
     * Map an account to a scheme code for a validity range
     *
     * @param int $spaceId Workspace identifier
     * @param int $accountId Account identifier in the workspace
     * @param string $scheme Installed scheme identifier
     * @param string $code Code valid in the scheme
     * @param string $validFrom First day (Y-m-d) the mapping applies
     * @param string|null $validThrough Last day (Y-m-d, inclusive), or null for open-ended
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceAccountMapping, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Mapping stored
     * 401: Authentication required
     * 403: Capability accounts.manage denied
     * 404: Workspace, account or scheme not found
     * 409: Overlaps another mapping of the account in the scheme
     * 422: Invalid code or dates
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/account-mappings')]
    public function create(int $spaceId, int $accountId, string $scheme, string $code, string $validFrom,
        ?string $validThrough = null): JSONResponse {
        return $this->run(fn () => $this->mappings->create($spaceId, $accountId, $scheme, $code, $validFrom,
            $validThrough), Http::STATUS_CREATED);
    }

    /**
     * Delete an account mapping
     *
     * @param int $spaceId Workspace identifier
     * @param int $mappingId Mapping identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAccountMappingDeleted, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Mapping deleted
     * 401: Authentication required
     * 403: Capability accounts.manage denied
     * 404: Workspace or mapping not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/account-mappings/{mappingId}')]
    public function destroy(int $spaceId, int $mappingId): JSONResponse {
        return $this->run(fn () => $this->mappings->delete($spaceId, $mappingId));
    }

    /**
     * Leaf accounts without a mapping of a scheme on a date
     *
     * @param int $spaceId Workspace identifier
     * @param string $scheme Installed scheme identifier
     * @param string $date Reference day (Y-m-d)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAccountMappingCompleteness, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Active leaf accounts and those still unmapped, by code
     * 401: Authentication required
     * 403: Capability accounts.read denied
     * 404: Workspace or scheme not found
     * 422: Invalid date
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/account-mappings/completeness')]
    public function completeness(int $spaceId, string $scheme, string $date): JSONResponse {
        return $this->run(fn () => $this->mappings->completeness($spaceId, $scheme, $date));
    }

    /**
     * Set or clear the reporting nature override of an account
     *
     * @param int $spaceId Workspace identifier
     * @param int $accountId Account identifier
     * @param string|null $nature asset, liability, equity, result, memorandum or other; null derives it from the class
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAccountNature, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Effective nature and stored override
     * 401: Authentication required
     * 403: Capability accounts.manage denied
     * 404: Workspace or account not found
     * 422: Invalid nature
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/accounts/{accountId}/nature')]
    public function nature(int $spaceId, int $accountId, ?string $nature = null): JSONResponse {
        return $this->run(fn () => $this->mappings->setNature($spaceId, $accountId, $nature));
    }

    /**
     * Set the activity of an account in the cash flow statement
     *
     * Groups and bank or cash accounts have no activity. Balances and entries
     * never change.
     *
     * @param int $spaceId Workspace identifier
     * @param int $accountId Account identifier
     * @param string $activity operating, investing or financing
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAccountCashFlowActivity, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Stored activity
     * 401: Authentication required
     * 403: Capability accounts.manage denied
     * 404: Workspace or account not found
     * 422: Invalid activity, or an account that has none
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/accounts/{accountId}/cash-flow-activity')]
    public function cashFlowActivity(int $spaceId, int $accountId, string $activity): JSONResponse {
        return $this->run(fn () => $this->mappings->setCashFlowActivity($spaceId, $accountId, $activity));
    }
}
