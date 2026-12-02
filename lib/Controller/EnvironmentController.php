<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\EnvironmentService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Environment discovery and administration, not financial-workspace access.
 * All authorization is server-owned in EnvironmentService.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceEnvironmentList from ResponseDefinitions
 * @psalm-import-type LibreFinanceEnvironmentState from ResponseDefinitions
 * @psalm-import-type LibreFinanceEnvironmentAdminGroupList from ResponseDefinitions
 * @psalm-import-type LibreFinanceEnvironmentAudit from ResponseDefinitions
 */
final class EnvironmentController extends ApiController {
    public function __construct(string $appName, IRequest $request,
        private EnvironmentService $environments) {
        parent::__construct($appName, $request);
    }

    /**
     * Discover the environments of the caller's groups
     *
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceEnvironmentList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Environments of the caller's groups (nextCursor is always null)
     * 401: Authentication required
     * 403: Request denied
     * 404: Not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/saas/v1/environments')]
    public function index(): JSONResponse {
        return $this->respond(fn(): array => [
            'contractVersion' => 1,
            'environments' => $this->environments->discover(),
            'nextCursor' => null,
        ]);
    }

    /**
     * List the Nextcloud groups with their environment state (instance administrator only)
     *
     * @param string $search Optional group search text, up to 100 characters
     * @param int $offset Offset of the page, 0 to 100000
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceEnvironmentAdminGroupList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of up to 25 groups
     * 401: Authentication required
     * 403: Instance administrator required
     * 404: Not found
     * 422: Invalid search or offset
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/saas/v1/admin/groups')]
    public function adminGroups(string $search = '', int $offset = 0): JSONResponse {
        return $this->respond(fn(): array =>
            $this->environments->listAdminGroups($search, $offset));
    }

    /**
     * Read the lifecycle audit of a group's environment (instance administrator only)
     *
     * @param string $gid Nextcloud group identifier
     * @param int $beforeId Cursor: only events with a smaller identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceEnvironmentAudit, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of up to 30 events, newest first
     * 401: Authentication required
     * 403: Instance administrator required
     * 404: Environment not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/saas/v1/admin/groups/{gid}/audit')]
    public function audit(string $gid, int $beforeId = 0): JSONResponse {
        return $this->respond(fn(): array =>
            ['contractVersion' => 1] + $this->environments->groupAudit($gid, $beforeId));
    }

    /**
     * Enable the environment of a group, or suspend it (instance administrator only)
     *
     * @param string $gid Nextcloud group identifier
     * @param bool $enabled True enables the environment, false suspends it
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceEnvironmentState, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_LOCKED, LibreFinanceError, array{}>
     *
     * 200: Resulting environment
     * 401: Authentication required
     * 403: Instance administrator required, governance disabled or the environments policy is disabled
     * 404: Group or environment not found
     * 409: Concurrent change: the environment state changed before the suspension was applied
     * 422: Invalid request
     * 423: Environment is suspended and is never reactivated automatically
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/saas/v1/admin/groups/{gid}/enablement')]
    public function enable(string $gid, bool $enabled): JSONResponse {
        return $this->respond(fn(): array => [
            'contractVersion' => 1,
            'environment' => $enabled
                ? $this->environments->enableGroup($gid)
                : $this->environments->suspendGroup($gid),
        ]);
    }

    /**
     * Recover the suspended environment of a group (instance administrator only)
     *
     * @param string $gid Nextcloud group identifier
     * @param string $reasonCode Typed recovery reason code recorded in the audit
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceEnvironmentState, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_LOCKED, LibreFinanceError, array{}>
     *
     * 200: Recovered environment
     * 401: Authentication required
     * 403: Instance administrator required or governance disabled
     * 404: Group or environment not found
     * 409: Environment is not suspended
     * 422: Invalid reason code
     * 423: Environment is suspended
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/saas/v1/admin/groups/{gid}/recover')]
    public function recoverGroup(string $gid, string $reasonCode): JSONResponse {
        return $this->respond(fn(): array => [
            'contractVersion' => 1,
            'environment' => $this->environments->recoverGroup($gid, $reasonCode),
        ]);
    }

    /**
     * Activate an environment (current group manager only)
     *
     * @param string $environmentId Environment public identifier (UUID)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceEnvironmentState, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_LOCKED, LibreFinanceError, array{}>
     *
     * 200: Activated environment
     * 401: Authentication required
     * 403: Governance or the environments policy is disabled
     * 404: Environment not found or the caller does not manage it
     * 409: Provisioning conflict
     * 422: Invalid request
     * 423: Environment is suspended
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/saas/v1/environments/{environmentId}/provision')]
    public function provision(string $environmentId): JSONResponse {
        return $this->respond(fn(): array => [
            'contractVersion' => 1,
            'environment' => $this->environments->activate($environmentId),
        ]);
    }
}
