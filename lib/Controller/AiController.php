<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\AiService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceAiCapabilities from ResponseDefinitions
 * @psalm-import-type LibreFinanceAiPreview from ResponseDefinitions
 * @psalm-import-type LibreFinanceAiTaskQueued from ResponseDefinitions
 * @psalm-import-type LibreFinanceAiTaskStatus from ResponseDefinitions
 */
final class AiController extends ApiController {
    public function __construct(string $appName, IRequest $request,
        private AiService $ai) {
        parent::__construct($appName, $request);
    }

    /**
     * Report whether AI analysis is available for the workspace and its data policy
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAiCapabilities, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: AI capabilities and data policy
     * 401: Authentication required
     * 403: Capability reports.analyze denied or module disabled
     * 404: Workspace or module not found
     * 422: Request rejected
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/ai/capabilities')]
    public function capabilities(int $spaceId): JSONResponse {
        return $this->respond(fn(): array => $this->ai->capabilities($spaceId));
    }

    /**
     * Preview the exact aggregate totals that would be sent to the AI provider (no provider call, no task)
     *
     * @param int $spaceId Workspace identifier
     * @param string $from First day of the period (YYYY-MM-DD)
     * @param string $through Last day of the period (YYYY-MM-DD), at most 366 days after from
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAiPreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_SERVICE_UNAVAILABLE, LibreFinanceError, array{}>
     *
     * 200: Aggregate totals and the consent-binding preview hash
     * 401: Authentication required
     * 403: Capability reports.analyze denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid date or period
     * 503: Preview fingerprint unavailable
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/ai/preview')]
    public function preview(int $spaceId, string $from, string $through): JSONResponse {
        return $this->respond(fn(): array => $this->ai->preview($spaceId, $from, $through));
    }

    /**
     * Schedule an AI analysis of previewed aggregate totals after explicit consent
     *
     * @param int $spaceId Workspace identifier
     * @param string $from First day of the period (YYYY-MM-DD)
     * @param string $through Last day of the period (YYYY-MM-DD)
     * @param true $consent Explicit consent to share the previewed aggregates with the provider; REQUIRED: absent or false is rejected
     * @param string|null $previewHash REQUIRED 64-character lowercase hexadecimal hash returned by the preview for the same period; absent is rejected as a changed preview
     * @return JSONResponse<Http::STATUS_ACCEPTED, LibreFinanceAiTaskQueued, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_SERVICE_UNAVAILABLE, LibreFinanceError, array{}>
     *
     * 202: Task scheduled
     * 401: Authentication required
     * 403: Capability reports.analyze denied or module disabled
     * 404: Workspace or module not found
     * 409: Preview changed since the hash was issued or invalid preview hash
     * 422: Consent missing or invalid period
     * 503: AI provider unavailable
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/ai/analyze')]
    public function analyze(int $spaceId, string $from, string $through,
        bool $consent = false, ?string $previewHash = null): JSONResponse {
        return $this->respond(fn(): array =>
            $this->ai->analyze($spaceId, $from, $through, $consent, $previewHash ?? ''), 202);
    }

    /**
     * Read the status and output of an AI analysis task of this workspace
     *
     * @param int $spaceId Workspace identifier
     * @param int $taskId Task identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAiTaskStatus, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Task status; output is present only for successful tasks
     * 401: Authentication required
     * 403: Capability reports.analyze denied or module disabled
     * 404: Workspace, module or task not found
     * 422: Request rejected
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/ai/tasks/{taskId}')]
    public function status(int $spaceId, int $taskId): JSONResponse {
        return $this->respond(fn(): array => $this->ai->status($spaceId, $taskId));
    }
}
