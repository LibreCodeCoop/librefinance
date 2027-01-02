<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\FinancialEventService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceEventSettings from ResponseDefinitions
 */
final class FinancialEventController extends ApiController {
    public function __construct(string $appName, IRequest $request, private FinancialEventService $events) {
        parent::__construct($appName, $request);
    }

    /**
     * Read which events a workspace publishes to Nextcloud Flow and webhooks
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceEventSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Events of the catalog, and those turned on
     * 401: Authentication required
     * 403: Capability modules.configure denied
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/events')]
    public function show(int $spaceId): JSONResponse {
        return $this->respond(fn(): array => $this->events->read($spaceId));
    }

    /**
     * Choose which events a workspace publishes; none is published by default
     *
     * @param int $spaceId Workspace identifier
     * @param list<string> $events Every event to publish; the others are turned off at once
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceEventSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Choice saved
     * 401: Authentication required
     * 403: Capability modules.configure denied
     * 404: Workspace not found
     * 422: Unknown event
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/events')]
    public function save(int $spaceId, array $events = []): JSONResponse {
        return $this->respond(fn(): array => $this->events->save($spaceId, $events));
    }
}
