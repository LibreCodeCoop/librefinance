<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\SearchService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceSearchResults from ResponseDefinitions
 */
final class SearchController extends ApiController {
    public function __construct(string $appName, IRequest $request, private SearchService $search) {
        parent::__construct($appName, $request);
    }

    /**
     * Search active contacts, categories and items of a workspace by name (up to 20 per kind)
     *
     * @param int $spaceId Workspace identifier
     * @param string $query Literal search text, 2 to 80 characters without control characters
     * @param string $type Result kind: all, contacts, categories or items
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSearchResults, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Matches grouped by kind; only the requested kinds are present
     * 401: Authentication required
     * 403: Capability workspace.read denied
     * 404: Workspace not found
     * 422: Invalid query or type
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/search')]
    public function index(int $spaceId, string $query, string $type = 'all'): JSONResponse {
        return $this->respond(fn(): array => $this->search->search($spaceId, $query, $type));
    }
}
