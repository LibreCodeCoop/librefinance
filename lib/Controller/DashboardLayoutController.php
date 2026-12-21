<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\DashboardLayoutService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceDashboardLayout from ResponseDefinitions
 * @psalm-import-type LibreFinanceDashboardWidget from ResponseDefinitions
 * @psalm-import-type LibreFinanceDashboardProfiles from ResponseDefinitions
 */
final class DashboardLayoutController extends ApiController {
    public function __construct(string $appName, IRequest $request,
        private DashboardLayoutService $layout) { parent::__construct($appName, $request); }
    /**
     * Read the caller's dashboard layout of a workspace (defaults when none is stored)
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceDashboardLayout, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Five widgets in display order
     * 401: Authentication required
     * 403: Capability workspace.read denied
     * 404: Workspace not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/dashboard-layout')]
    public function index(int $spaceId): JSONResponse {
        return $this->respond(fn() => $this->layout->get($spaceId));
    }
    /**
     * Save the caller's dashboard layout of a workspace
     *
     * @param int $spaceId Workspace identifier
     * @param list<LibreFinanceDashboardWidget> $widgets Exactly the five widgets summary, cashflow, bankAccounts, recentActivity and quickActions, each once, width 1 or 2, at least one visible
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceDashboardLayout, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Layout saved
     * 401: Authentication required
     * 403: Capability dashboard.configure denied
     * 404: Workspace not found
     * 422: Invalid dashboard layout
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/dashboard-layout')]
    public function save(int $spaceId, array $widgets): JSONResponse {
        return $this->respond(fn() => $this->layout->save($spaceId, $widgets));
    }
    /**
     * Reset the caller's dashboard layout of a workspace to the set of their role, else the defaults
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceDashboardLayout, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Layout of the caller's role (or the defaults) restored
     * 401: Authentication required
     * 403: Capability dashboard.configure denied
     * 404: Workspace not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/dashboard-layout')]
    public function reset(int $spaceId): JSONResponse {
        return $this->respond(fn() => $this->layout->reset($spaceId));
    }
    /**
     * List the widget set of every profile of a workspace
     *
     * One set per workspace role (viewer, auditor, operator, manager, owner) and one for portal accounts
     * (portal). A member's home uses their own saved layout, else the set of their role, else the defaults.
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceDashboardProfiles, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Every profile, with its saved set or the defaults
     * 401: Authentication required
     * 403: Capability workspace.configure denied
     * 404: Workspace not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/dashboard-profiles')]
    public function profiles(int $spaceId): JSONResponse {
        return $this->respond(fn() => $this->layout->profiles($spaceId));
    }
    /**
     * Save the widget set of one profile
     *
     * A set only arranges what the profile may already read; it grants nothing.
     *
     * @param int $spaceId Workspace identifier
     * @param string $profile viewer, auditor, operator, manager, owner or portal
     * @param list<LibreFinanceDashboardWidget> $widgets Every widget of the profile's registry once (members: summary, cashflow, bankAccounts, recentActivity, quickActions; portal: portalSummary, portalOpen, portalHistory, portalPayment), width 1 or 2, at least one visible
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceDashboardProfiles, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Saved; every profile is returned
     * 401: Authentication required
     * 403: Capability workspace.configure denied
     * 404: Workspace not found
     * 422: Invalid profile or widget set
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/dashboard-profiles/{profile}')]
    public function saveProfile(int $spaceId, string $profile, array $widgets): JSONResponse {
        return $this->respond(fn() => $this->layout->saveProfile($spaceId, $profile, $widgets));
    }
    /**
     * Reset the widget set of one profile to the defaults
     *
     * @param int $spaceId Workspace identifier
     * @param string $profile viewer, auditor, operator, manager, owner or portal
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceDashboardProfiles, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Reset; every profile is returned
     * 401: Authentication required
     * 403: Capability workspace.configure denied
     * 404: Workspace not found
     * 422: Invalid profile
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/dashboard-profiles/{profile}')]
    public function resetProfile(int $spaceId, string $profile): JSONResponse {
        return $this->respond(fn() => $this->layout->resetProfile($spaceId, $profile));
    }
}
