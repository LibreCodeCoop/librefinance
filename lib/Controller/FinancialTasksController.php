<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\FinancialTasksService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceDashboardTasksSettings from ResponseDefinitions
 */
final class FinancialTasksController extends ApiController {
    public function __construct(string $appName, IRequest $request, private FinancialTasksService $tasks) {
        parent::__construct($appName, $request);
    }

    /**
     * Read what the caller's "Financial tasks" widget shows on the Nextcloud dashboard
     *
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceDashboardTasksSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED, LibreFinanceError, array{}>
     *
     * 200: Workspaces the caller can open, with the chosen ones, and the display options
     * 401: Authentication required
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/dashboard-tasks')]
    public function settings(): JSONResponse {
        return $this->respond(fn(): array => $this->tasks->settings());
    }

    /**
     * Choose what the caller's "Financial tasks" widget shows on the Nextcloud dashboard
     *
     * @param list<int> $spaceIds Workspaces to show, up to 20; empty shows none
     * @param bool $showAmounts Show open amounts on the dashboard
     * @param int $daysAhead Show titles due up to this many days ahead: 0, 3, 7, 15 or 30
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceDashboardTasksSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Choice saved
     * 401: Authentication required
     * 403: Capability workspace.read denied
     * 404: Workspace not found
     * 422: Invalid workspaces or number of days
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/dashboard-tasks')]
    public function save(array $spaceIds = [], bool $showAmounts = false,
        int $daysAhead = FinancialTasksService::DEFAULT_DAYS): JSONResponse {
        return $this->respond(fn(): array => $this->tasks->save($spaceIds, $showAmounts, $daysAhead));
    }
}
