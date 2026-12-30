<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\SetupGuideService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceSetupGuide from ResponseDefinitions
 */
final class SetupGuideController extends ApiController {
    public function __construct(string $appName, IRequest $request, private SetupGuideService $guide) {
        parent::__construct($appName, $request);
    }

    /**
     * Read the caller's first-setup checklist in a workspace
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSetupGuide, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Steps the caller's role can do, marked done from the workspace's records
     * 401: Authentication required
     * 403: Capability workspace.read denied
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/setup-guide')]
    public function show(int $spaceId): JSONResponse {
        return $this->respond(fn(): array => $this->guide->read($spaceId));
    }

    /**
     * Save the caller's own choices for the checklist: purpose, skipped steps and visibility
     *
     * @param int $spaceId Workspace identifier
     * @param string $purpose What the workspace is for: personal, business or organization
     * @param bool $hidden Whether the checklist is hidden for the caller
     * @param list<string> $skipped Steps that the caller skipped
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSetupGuide, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Choices saved
     * 401: Authentication required
     * 403: Capability workspace.read denied
     * 404: Workspace not found
     * 422: Unknown purpose or step
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/setup-guide')]
    public function save(int $spaceId, string $purpose, bool $hidden = false, array $skipped = []): JSONResponse {
        return $this->respond(fn(): array => $this->guide->save($spaceId, $purpose, $hidden, $skipped));
    }
}
