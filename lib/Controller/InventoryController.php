<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;

use DomainException;
use OCA\LibreFinance\Service\InventoryParityService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Strictly read-only source inventory coverage audit.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceInventoryPreview from ResponseDefinitions
 */
final class InventoryController extends Controller {
    public function __construct(string $appName, IRequest $request,
        private InventoryParityService $service) {
        parent::__construct($appName, $request);
    }

    /**
     * Compare a source inventory manifest with the imported mappings (read-only)
     *
     * @param int $spaceId Workspace identifier
     * @param string $inventoryJson Source inventory manifest as JSON text
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInventoryPreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Per-resource count comparison; no data is stored
     * 401: Authentication required
     * 403: Capability imports.read or bank.manage denied, or the imports module is disabled (a disabled or missing banking module only omits bank resources)
     * 404: Workspace or module not found
     * 422: Invalid inventory manifest
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/inventory-preview')]
    public function preview(int $spaceId, string $inventoryJson): JSONResponse {
        try {
            return new JSONResponse($this->service->inspect($spaceId, $inventoryJson), 200);
        } catch (DomainException $exception) {
            $code = $exception->getMessage();
            return new JSONResponse(['error' => $code], match ($code) {
                'space_not_found', 'module_not_found' => 404,
                'module_disabled', 'permission_denied' => 403,
                'authentication_required' => 401,
                default => 422,
            });
        }
    }
}
