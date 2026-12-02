<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\SaasWorkspaceService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Environment administration never implies access to financial entries.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceSaasWorkspace from ResponseDefinitions
 * @psalm-import-type LibreFinanceSaasWorkspaceList from ResponseDefinitions
 */
final class SaasWorkspaceController extends ApiController {
    public function __construct(string $appName, IRequest $request,
        private SaasWorkspaceService $workspaces) {
        parent::__construct($appName, $request);
    }

    /**
     * List the workspaces of an environment (active environment manager only)
     *
     * @param string $environmentId Environment public identifier (UUID)
     * @param int $afterId Cursor: only workspaces with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSaasWorkspaceList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_LOCKED|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of up to 50 workspaces
     * 401: Authentication required
     * 403: Request denied
     * 404: Environment not found or not managed by the caller
     * 423: Environment suspended
     * 422: Invalid cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/saas/v1/environments/{environmentId}/workspaces')]
    public function index(string $environmentId, int $afterId = 0): JSONResponse {
        return $this->respond(fn(): array =>
            $this->workspaces->listForManager($environmentId, $afterId));
    }

    /**
     * Create an idempotent workspace in an environment (active environment manager only)
     *
     * @param string $environmentId Environment public identifier (UUID)
     * @param string $name Workspace name, 1 to 150 characters
     * @param string $ownerUid User identifier of the workspace owner
     * @param string $idempotencyKey Client key that makes a retry return the same workspace
     * @param string $kind Workspace kind
     * @param string $currency Currency code
     * @param string $color Accent colour as #RRGGBB
     * @param ?string $legalName Optional legal name of the initial company
     * @param string $companyCountry ISO 3166-1 alpha-2 country code of the initial company
     * @param ?string $companyTaxId Optional tax identifier of the initial company
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceSaasWorkspace, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_LOCKED|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Workspace created
     * 401: Authentication required
     * 403: Request denied or policy override forbidden
     * 404: Environment or owner not found
     * 409: Idempotency or provisioning conflict, or workspace limit exceeded
     * 423: Environment suspended
     * 422: Invalid name, kind, currency, colour, idempotency key or company data
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/saas/v1/environments/{environmentId}/workspaces')]
    public function create(string $environmentId, string $name, string $ownerUid,
        string $idempotencyKey, string $kind = 'organization',
        string $currency = 'BRL', string $color = '#64748B',
        ?string $legalName = null, string $companyCountry = 'BR',
        ?string $companyTaxId = null): JSONResponse {
        return $this->respond(fn(): array =>
            $this->workspaces->create($environmentId, $name, $kind,
                $currency, $ownerUid, $idempotencyKey, $color,
                $legalName, $companyCountry, $companyTaxId), 201);
    }
}
