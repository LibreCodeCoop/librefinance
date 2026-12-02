<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use DomainException;
use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\CompanyLogoService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceCompanyLogo from ResponseDefinitions
 */
final class CompanyLogoController extends ApiController {
    public function __construct(string $appName, IRequest $request,
        private CompanyLogoService $logos) { parent::__construct($appName, $request); }

    /**
     * Upload or replace the logo of a company (PNG, JPEG or WebP)
     *
     * @param int $spaceId Workspace identifier
     * @param int $companyId Company identifier
     * @param string $imageBase64 Base64-encoded image content
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCompanyLogo, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Logo stored; the new random logo version is returned
     * 401: Authentication required
     * 403: Capability companies.manage denied
     * 404: Workspace or company not found
     * 422: Invalid or unsupported image
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/logo')]
    public function upload(int $spaceId, int $companyId, string $imageBase64): JSONResponse {
        return $this->respond(fn() => $this->logos->upload($spaceId, $companyId, $imageBase64));
    }

    /**
     * Remove the logo of a company
     *
     * @param int $spaceId Workspace identifier
     * @param int $companyId Company identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCompanyLogo, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Logo removed; logoVersion is null
     * 401: Authentication required
     * 403: Capability companies.manage denied
     * 404: Workspace or company not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/companies/{companyId}/logo')]
    public function delete(int $spaceId, int $companyId): JSONResponse {
        return $this->respond(fn() => $this->logos->remove($spaceId, $companyId));
    }

    /**
     * Read the logo image of a company
     *
     * @param int $spaceId Workspace identifier
     * @param int $companyId Company identifier
     * @return DataDisplayResponse<Http::STATUS_OK, array{Content-Type: 'image/png'|'image/jpeg'|'image/webp', Cache-Control: string, X-Content-Type-Options: string}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Logo image (Cache-Control private, no-store; X-Content-Type-Options nosniff)
     * 401: Authentication required
     * 403: Capability companies.read denied
     * 404: Workspace, company or logo not found
     * 422: Stored image is invalid
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/companies/{companyId}/logo')]
    public function image(int $spaceId, int $companyId): Response {
        try {
            $result = $this->logos->read($spaceId, $companyId);
            return new DataDisplayResponse($result['content'], 200,
                ['Content-Type' => $result['mime'], 'Cache-Control' => 'private, no-store',
                 'X-Content-Type-Options' => 'nosniff']);
        } catch (DomainException $e) {
            $status = match ($e->getMessage()) {
                'company_not_found', 'space_not_found', 'company_logo_not_found' => 404,
                'permission_denied' => 403,
                'authentication_required' => 401,
                default => 422,
            };
            return new JSONResponse(['error' => $e->getMessage()], $status);
        }
    }
}
