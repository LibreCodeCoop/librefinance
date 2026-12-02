<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use DomainException;
use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\BankAccountLogoService;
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
 * @psalm-import-type LibreFinanceBankAccountLogo from ResponseDefinitions
 */
final class BankAccountLogoController extends ApiController {
    public function __construct(string $appName, IRequest $request,
        private BankAccountLogoService $logos) { parent::__construct($appName, $request); }

    /**
     * Upload or replace the logo of a bank account (PNG, JPEG or WebP)
     *
     * @param int $spaceId Workspace identifier
     * @param int $accountId Bank account identifier
     * @param string $imageBase64 Base64-encoded image content
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBankAccountLogo, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Logo stored; the new random logo version is returned
     * 401: Authentication required
     * 403: Capability denied
     * 404: Workspace or bank account not found
     * 422: Invalid or unsupported image
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/accounts/{accountId}/logo')]
    public function upload(int $spaceId, int $accountId, string $imageBase64): JSONResponse {
        return $this->respond(fn() => $this->logos->upload($spaceId, $accountId, $imageBase64));
    }

    /**
     * Remove the logo of a bank account
     *
     * @param int $spaceId Workspace identifier
     * @param int $accountId Bank account identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBankAccountLogo, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Logo removed; logoVersion is null
     * 401: Authentication required
     * 403: Capability denied
     * 404: Workspace or bank account not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/accounts/{accountId}/logo')]
    public function delete(int $spaceId, int $accountId): JSONResponse {
        return $this->respond(fn() => $this->logos->remove($spaceId, $accountId));
    }

    /**
     * Read the logo image of a bank account
     *
     * @param int $spaceId Workspace identifier
     * @param int $accountId Bank account identifier
     * @return DataDisplayResponse<Http::STATUS_OK, array{Content-Type: 'image/png'|'image/jpeg'|'image/webp', Cache-Control: string, X-Content-Type-Options: string}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Logo image (Cache-Control private, no-store; X-Content-Type-Options nosniff)
     * 401: Authentication required
     * 403: Capability denied
     * 404: Workspace, bank account or logo not found
     * 422: Stored image is invalid
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/accounts/{accountId}/logo')]
    public function image(int $spaceId, int $accountId): Response {
        try {
            $result = $this->logos->read($spaceId, $accountId);
            return new DataDisplayResponse($result['content'], 200,
                ['Content-Type' => $result['mime'], 'Cache-Control' => 'private, no-store',
                 'X-Content-Type-Options' => 'nosniff']);
        } catch (DomainException $e) {
            $status = match ($e->getMessage()) {
                'account_not_found', 'space_not_found', 'account_logo_not_found' => 404,
                'permission_denied' => 403,
                'authentication_required' => 401,
                default => 422,
            };
            return new JSONResponse(['error' => $e->getMessage()], $status);
        }
    }
}
