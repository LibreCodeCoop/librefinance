<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\AppearanceService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceAppearance from ResponseDefinitions
 */
final class AppearanceController extends ApiController {
    public function __construct(string $appName, IRequest $request, private AppearanceService $appearance) {
        parent::__construct($appName, $request);
    }

    /**
     * Read the caller's theme for the LibreFinance screens
     *
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAppearance, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED, LibreFinanceError, array{}>
     *
     * 200: Theme choice
     * 401: Authentication required
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/appearance')]
    public function show(): JSONResponse {
        return $this->respond(fn(): array => $this->appearance->read());
    }

    /**
     * Save the caller's theme for the LibreFinance screens
     *
     * @param string $theme Theme: nextcloud (follow Nextcloud), light or dark
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAppearance, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Theme choice saved
     * 401: Authentication required
     * 422: Unknown theme
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/appearance')]
    public function save(string $theme): JSONResponse {
        return $this->respond(fn(): array => $this->appearance->save($theme));
    }
}
