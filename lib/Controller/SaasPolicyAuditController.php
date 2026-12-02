<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\SaasPolicyAuditService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinancePolicyAudit from ResponseDefinitions
 */
final class SaasPolicyAuditController extends ApiController {
    public function __construct(string $appName, IRequest $request,
        private SaasPolicyAuditService $audit) {
        parent::__construct($appName, $request);
    }

    /**
     * Read the instance policy audit (instance administrator only)
     *
     * @param int $beforeId Cursor: only events with a smaller identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePolicyAudit, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of policy audit events, newest first
     * 401: Authentication required
     * 403: Instance administrator required
     * 404: Not found
     * 422: Invalid cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/saas/v1/policy-audit/instance')]
    public function instance(int $beforeId = 0): JSONResponse {
        return $this->respond(fn(): array => $this->audit->instance($beforeId));
    }

    /**
     * Read the policy audit of an environment (active environment manager only)
     *
     * @param string $environmentId Environment public identifier (UUID)
     * @param int $beforeId Cursor: only events with a smaller identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePolicyAudit, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_LOCKED, LibreFinanceError, array{}>
     *
     * 200: Page of policy audit events, newest first
     * 401: Authentication required
     * 403: Request denied
     * 404: Environment not found or not managed by the caller
     * 422: Invalid cursor
     * 423: Environment is suspended or pending activation
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/saas/v1/policy-audit/environments/{environmentId}')]
    public function environment(string $environmentId, int $beforeId = 0): JSONResponse {
        return $this->respond(fn(): array =>
            $this->audit->environment($environmentId, $beforeId));
    }

    /**
     * Read the policy audit of a SaaS workspace (capability workspace.configure)
     *
     * @param int $spaceId Workspace identifier
     * @param int $beforeId Cursor: only events with a smaller identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePolicyAudit, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of policy audit events, newest first
     * 401: Authentication required
     * 403: Capability workspace.configure denied
     * 404: Workspace not found
     * 422: Invalid cursor or the workspace is not a SaaS workspace
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/saas/v1/policy-audit/workspaces/{spaceId}')]
    public function workspace(int $spaceId, int $beforeId = 0): JSONResponse {
        return $this->respond(fn(): array => $this->audit->workspace($spaceId, $beforeId));
    }

    /**
     * Read the caller's own policy audit in a SaaS workspace (capability workspace.read)
     *
     * @param int $spaceId Workspace identifier
     * @param int $beforeId Cursor: only events with a smaller identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePolicyAudit, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of policy audit events, newest first
     * 401: Authentication required
     * 403: Capability workspace.read denied
     * 404: Workspace not found
     * 422: Invalid cursor or the workspace is not a SaaS workspace
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/saas/v1/policy-audit/workspaces/{spaceId}/me')]
    public function user(int $spaceId, int $beforeId = 0): JSONResponse {
        return $this->respond(fn(): array => $this->audit->user($spaceId, $beforeId));
    }
}
