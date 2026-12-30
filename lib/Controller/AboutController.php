<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\AboutService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceAbout from ResponseDefinitions
 * @psalm-import-type LibreFinanceSupportContact from ResponseDefinitions
 */
final class AboutController extends ApiController {
    public function __construct(string $appName, IRequest $request, private AboutService $about) {
        parent::__construct($appName, $request);
    }

    /**
     * Read the installed versions and the organization's support contact
     *
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAbout, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED, LibreFinanceError, array{}>
     *
     * 200: Versions, extensions the caller can use and support contact; PHP and database only for administrators
     * 401: Authentication required
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/about')]
    public function index(): JSONResponse {
        return $this->respond(fn(): array => $this->about->about());
    }

    /**
     * Set the organization's own support contact, shown first on the help page (instance administrator only)
     *
     * @param string $name Who answers, up to 120 characters; empty with every other field empty removes the contact
     * @param string $url Support page (http or https)
     * @param string $email Support e-mail
     * @param string $phone Support telephone
     * @param string $notes Opening hours or instructions, up to 500 characters
     * @return JSONResponse<Http::STATUS_OK, array{support: ?LibreFinanceSupportContact}, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Contact saved or removed
     * 401: Authentication required
     * 403: Instance administrator required
     * 422: Invalid contact
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    #[FrontpageRoute(verb: 'PUT', url: '/api/about/support')]
    public function saveSupport(string $name = '', string $url = '', string $email = '', string $phone = '',
        string $notes = ''): JSONResponse {
        return $this->respond(fn(): array => ['support' => $this->about->saveSupport(
            ['name' => $name, 'url' => $url, 'email' => $email, 'phone' => $phone, 'notes' => $notes])]);
    }
}
