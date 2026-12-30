<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\PayeePromptService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Asking portal members for their payment details: the workspace setting, and what the portal asks the caller.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinancePayeePromptSettings from ResponseDefinitions
 * @psalm-import-type LibreFinancePayeePrompt from ResponseDefinitions
 * @psalm-import-type LibreFinancePayeePromptPostponed from ResponseDefinitions
 */
final class PayeePromptController extends ApiController {
    public function __construct(string $appName, IRequest $request, private PayeePromptService $prompts) {
        parent::__construct($appName, $request);
    }

    /**
     * Read whether the portal asks members for their payment details in a workspace
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePayeePromptSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The setting; off when never set
     * 401: Authentication required
     * 403: Capability payees.read denied
     * 404: Workspace not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/payment-details-prompt')]
    public function show(int $spaceId): JSONResponse {
        return $this->respond(fn () => $this->prompts->settings($spaceId));
    }

    /**
     * Set whether the portal asks members for their payment details when they open LibreFinance
     *
     * off: never; missing: when their contact has no payment details payments can use; missing_and_confirm: also asks them to confirm the details payments use, again after intervalMonths (0: once).
     *
     * @param int $spaceId Workspace identifier
     * @param string $mode off, missing or missing_and_confirm
     * @param int $intervalMonths Months after which a member confirms again, 0 to 60; 0 asks only once
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePayeePromptSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Saved (audited when changed)
     * 401: Authentication required
     * 403: Capability payees.manage denied
     * 404: Workspace not found
     * 422: Unknown mode or interval out of range (invalid_payee_prompt)
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/payment-details-prompt')]
    public function update(int $spaceId, string $mode, int $intervalMonths = 0): JSONResponse {
        return $this->respond(fn () => $this->prompts->setSettings($spaceId, $mode, $intervalMonths));
    }

    /**
     * Whether the portal asks the caller for their payment details now
     *
     * Only accounts with a portal grant and no workspace access are asked, for the granted contacts of workspaces that ask.
     *
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePayeePrompt, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED, LibreFinanceError, array{}>
     *
     * 200: What to ask (reason none when nothing)
     * 401: Authentication required
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/portal/payment-details/prompt')]
    public function prompt(): JSONResponse {
        return $this->respond(fn () => $this->prompts->prompt());
    }

    /**
     * Ask again tomorrow ("not now")
     *
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePayeePromptPostponed, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED, LibreFinanceError, array{}>
     *
     * 200: Postponed until the start of the next day in the caller's time zone
     * 401: Authentication required
     *
     * More than 30 requests an hour per account are refused by Nextcloud's rate limit (429).
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[UserRateLimit(limit: 30, period: 3600)]
    #[FrontpageRoute(verb: 'POST', url: '/api/portal/payment-details/postpone')]
    public function postpone(): JSONResponse {
        return $this->respond(fn () => $this->prompts->postpone());
    }
}
