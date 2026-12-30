<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use DomainException;
use OCA\LibreFinance\Domain\Catalog\PublicCatalogService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;

/**
 * What managers decide about the public catalog page, and the images of catalog items.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceCatalogPage from ResponseDefinitions
 * @psalm-import-type LibreFinanceItemLogo from ResponseDefinitions
 */
final class CatalogPageController extends ApiController {
    /** Codes of this domain the shared mapping does not know. */
    private const STATUS = [
        'catalog_links_not_allowed' => Http::STATUS_CONFLICT,
        'catalog_link_not_found' => Http::STATUS_NOT_FOUND,
        'catalog_item_inactive' => Http::STATUS_CONFLICT,
        'item_logo_not_found' => Http::STATUS_NOT_FOUND,
    ];

    public function __construct(string $appName, IRequest $request, private PublicCatalogService $catalog) {
        parent::__construct($appName, $request);
    }

    /**
     * The public catalog page of the workspace, with its link and the published items
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCatalogPage, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: The page; off and without a link until a manager turns it on
     * 401: Authentication required
     * 403: Not a manager
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/catalog-page')]
    public function show(int $spaceId): JSONResponse {
        return $this->answer(fn () => $this->catalog->settings($spaceId));
    }

    /**
     * Change the page, and turn it on or off. Turning it on the first time creates its link
     *
     * @param int $spaceId Workspace identifier
     * @param bool $enabled Whether visitors can open it
     * @param string $title Name shown on the page, up to 120 characters
     * @param string $contactKind none, email, phone or website
     * @param string $contactValue The contact shown; a website starts with https://
     * @param bool $showPrices Show the sale price of the items that have one
     * @param ?int $logoCompanyId Company of the workspace whose logo is shown
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCatalogPage, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The page
     * 401: Authentication required
     * 403: Not a manager
     * 404: Workspace not found, or a company without a logo
     * 409: The administrator does not allow public links without password or end date
     * 422: Invalid title or contact
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/catalog-page')]
    public function save(int $spaceId, bool $enabled = false, string $title = '', string $contactKind = 'none', string $contactValue = '',
        bool $showPrices = false, ?int $logoCompanyId = null): JSONResponse {
        return $this->answer(fn () => $this->catalog->save($spaceId, $enabled, $title, $contactKind, $contactValue, $showPrices, $logoCompanyId));
    }

    /**
     * Replace the link of the page. The previous link stops at once
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCatalogPage, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: The page with its new link
     * 401: Authentication required
     * 403: Not a manager
     * 404: Workspace or link not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/catalog-page/link')]
    public function replaceLink(int $spaceId): JSONResponse {
        return $this->answer(fn () => $this->catalog->replaceLink($spaceId));
    }

    /**
     * Revoke the link and turn the page off
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCatalogPage, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: The page, off and without a link
     * 401: Authentication required
     * 403: Not a manager
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/catalog-page/link')]
    public function revokeLink(int $spaceId): JSONResponse {
        return $this->answer(fn () => $this->catalog->revokeLink($spaceId));
    }

    /**
     * Publish an item on the page, or take it off
     *
     * @param int $spaceId Workspace identifier
     * @param int $itemId Catalog item identifier
     * @param bool $published Whether it appears on the page
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCatalogPage, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: The page
     * 401: Authentication required
     * 403: Not a manager
     * 404: Workspace or item not found
     * 409: The item is inactive
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/catalog-page/items/{itemId}')]
    public function publish(int $spaceId, int $itemId, bool $published = false): JSONResponse {
        return $this->answer(fn () => $this->catalog->publish($spaceId, $itemId, $published));
    }

    /**
     * Upload or replace the image of a catalog item (PNG, JPEG or WebP)
     *
     * @param int $spaceId Workspace identifier
     * @param int $itemId Catalog item identifier
     * @param string $imageBase64 Base64-encoded image content
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceItemLogo, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Image stored; the new random version is returned
     * 401: Authentication required
     * 403: Not a manager
     * 404: Workspace or item not found
     * 422: Invalid or unsupported image
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/items/{itemId}/logo')]
    public function uploadLogo(int $spaceId, int $itemId, string $imageBase64 = ''): JSONResponse {
        return $this->answer(fn () => $this->catalog->saveImage($spaceId, $itemId, $imageBase64));
    }

    /**
     * Remove the image of a catalog item
     *
     * @param int $spaceId Workspace identifier
     * @param int $itemId Catalog item identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceItemLogo, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Image removed; logoVersion is null
     * 401: Authentication required
     * 403: Not a manager
     * 404: Workspace or item not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/items/{itemId}/logo')]
    public function removeLogo(int $spaceId, int $itemId): JSONResponse {
        return $this->answer(fn () => $this->catalog->removeImage($spaceId, $itemId));
    }

    /**
     * Read the image of a catalog item
     *
     * @param int $spaceId Workspace identifier
     * @param int $itemId Catalog item identifier
     * @return DataDisplayResponse<Http::STATUS_OK, array{Content-Type: 'image/png'|'image/jpeg'|'image/webp', Cache-Control: string, X-Content-Type-Options: string}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Image (Cache-Control private, no-store; X-Content-Type-Options nosniff)
     * 401: Authentication required
     * 403: Capability items.read denied
     * 404: Workspace, item or image not found
     * 422: Stored image is invalid
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/items/{itemId}/logo')]
    public function logo(int $spaceId, int $itemId): Response {
        try {
            $image = $this->catalog->image($spaceId, $itemId);
            return new DataDisplayResponse($image['content'], 200,
                ['Content-Type' => $image['mime'], 'Cache-Control' => 'private, no-store',
                 'X-Content-Type-Options' => 'nosniff']);
        } catch (DomainException $e) {
            return $this->answer(static fn () => throw $e);
        }
    }

    private function answer(callable $callback): JSONResponse {
        $response = $this->respond($callback);
        $data = $response->getData();
        $status = is_array($data) && is_string($data['error'] ?? null) ? (self::STATUS[$data['error']] ?? null) : null;
        if ($status !== null) {
            $response->setStatus($status);
        }
        return $response;
    }
}
