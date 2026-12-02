<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\ModuleService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceModuleList from ResponseDefinitions
 * @psalm-import-type LibreFinanceModuleToggled from ResponseDefinitions
 */
final class ModuleController extends ApiController {
    public function __construct(string $appName, IRequest $request, private ModuleService $modules) {
        parent::__construct($appName, $request);
    }

    /**
     * List the modules available to the caller's role in a workspace
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceModuleList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Modules with their effective state
     * 401: Authentication required
     * 403: Viewer role required
     * 404: Workspace not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/modules')]
    public function index(int $spaceId): JSONResponse {
        return $this->respond(fn(): array => $this->modules->listForSpace($spaceId));
    }

    /**
     * Enable or disable a module in a workspace
     *
     * The response reports the effective state: a module that an ancestor
     * policy prohibits stays disabled and reports blockedByPolicy.
     *
     * @param int $spaceId Workspace identifier
     * @param string $moduleId Module identifier
     * @param bool $enabled Requested state
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceModuleToggled, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Effective module state
     * 401: Authentication required
     * 403: Capability modules.configure denied
     * 404: Workspace or module not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/modules/{moduleId}')]
    public function toggle(int $spaceId, string $moduleId, bool $enabled): JSONResponse {
        return $this->respond(fn(): array => $this->modules->toggle($spaceId, $moduleId, $enabled));
    }
}
