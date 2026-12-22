<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\ListPreferencesService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceListPreferences from ResponseDefinitions
 * @psalm-import-type LibreFinanceListColumn from ResponseDefinitions
 */
final class ListPreferencesController extends ApiController {
    public function __construct(string $appName, IRequest $request,
        private ListPreferencesService $preferences) {
        parent::__construct($appName, $request);
    }

    /**
     * Read the caller's list preferences: columns, sort and the filters of each workspace
     *
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceListPreferences, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED, LibreFinanceError, array{}>
     *
     * 200: Preferences of every list (empty for lists never changed)
     * 401: Authentication required
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/list-preferences')]
    public function index(): JSONResponse {
        return $this->respond(fn(): array => $this->preferences->all());
    }

    /**
     * Save one list's columns and sort, and its filters in one workspace
     *
     * @param string $list List: activity, invoices or contacts
     * @param list<LibreFinanceListColumn> $columns Columns in display order, each once, up to 40
     * @param string $sortKey Column sorted by, empty for the list's default order
     * @param string $sortDirection Sort direction: asc or desc
     * @param int $spaceId Workspace whose filters are saved, 0 to keep the saved filters
     * @param string $filters The list's filters as a query string (up to 2000 characters), empty to forget them
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceListPreferences, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Preferences saved
     * 401: Authentication required
     * 403: Capability workspace.read denied
     * 404: Workspace not found
     * 422: Invalid list, columns, sort or filters
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/list-preferences/{list}')]
    public function save(string $list, array $columns = [], string $sortKey = '', string $sortDirection = 'asc',
        int $spaceId = 0, string $filters = ''): JSONResponse {
        return $this->respond(fn(): array => $this->preferences->save($list, $columns, $sortKey, $sortDirection,
            $spaceId, $filters));
    }
}
