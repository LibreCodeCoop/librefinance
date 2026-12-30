<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\CatalogService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceCustomValuesInput from ResponseDefinitions
 * @psalm-import-type LibreFinanceItem from ResponseDefinitions
 * @psalm-import-type LibreFinanceItemList from ResponseDefinitions
 */
final class ItemController extends ApiController {
    // The request's actual keys decide whether to preserve or clear pricing.
    private const OMITTED_PRICING = null;

    public function __construct(string $appName, IRequest $request, private CatalogService $catalog) {
        parent::__construct($appName, $request);
    }

    /**
     * List the catalogue items of a workspace, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param int $afterId Cursor: only items with a greater identifier
     * @param string $search Optional name substring or exact barcode, up to 120 characters
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceItemList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of items; prices are integers in minor units
     * 401: Authentication required
     * 403: Capability items.read denied
     * 404: Workspace not found
     * 422: Invalid search
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/items')]
    public function index(int $spaceId, int $afterId = 0, string $search = ''): JSONResponse {
        return $this->respond(fn(): array => $this->catalog->items($spaceId, $afterId, $search));
    }

    /**
     * Create a catalogue item
     *
     * The optional pricing keys unitCode, unitLabel, salePriceMinor and
     * purchasePriceMinor are documented as untyped (mixed) parameters so no
     * framework coercion applies; the values are read untouched from the raw
     * request body (omitted keeps the default, null clears, 0 means free) and
     * validated by the domain.
     *
     * @param int $spaceId Workspace identifier
     * @param string $sku Stock-keeping unit, unique in the workspace
     * @param string $name Item name
     * @param string $kind Item kind
     * @param int $unitPriceMinor Unit price in minor units
     * @param ?string $description Optional description
     * @param LibreFinanceCustomValuesInput $customFields Custom-field values keyed by field identifier
     * @param mixed $unitCode Optional unit code (string, null clears)
     * @psalm-param string|null $unitCode
     * @param mixed $unitLabel Optional unit label (string, null clears)
     * @psalm-param string|null $unitLabel
     * @param mixed $salePriceMinor Optional sale price in minor units (integer, null clears, 0 means free)
     * @psalm-param int|null $salePriceMinor
     * @param mixed $purchasePriceMinor Optional purchase price in minor units (integer, null clears, 0 means free)
     * @psalm-param int|null $purchasePriceMinor
     * @param mixed $barcode Optional barcode, unique in the workspace (string, null clears; leading zeros are kept)
     * @psalm-param string|null $barcode
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceItem, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Item created
     * 401: Authentication required
     * 403: Capability items.manage denied
     * 404: Workspace not found
     * 409: SKU or barcode already used in the workspace
     * 422: Invalid SKU, name, kind, price, pricing or custom-field value
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/items')]
    public function create(int $spaceId, string $sku, string $name, string $kind,
        int $unitPriceMinor, ?string $description = null, array $customFields = [],
        mixed $unitCode = null, mixed $unitLabel = null, mixed $salePriceMinor = null,
        mixed $purchasePriceMinor = null, mixed $barcode = null): JSONResponse {
        return $this->respond(fn(): array => $this->catalog->createItem(
            $spaceId, $sku, $name, $kind, $unitPriceMinor, $description, $customFields,
            $this->suppliedPricing(),
        ), 201);
    }

    /**
     * Update a catalogue item
     *
     * Omitted pricing keys keep the stored value (see the create operation).
     *
     * @param int $spaceId Workspace identifier
     * @param int $itemId Item identifier
     * @param string $sku Stock-keeping unit, unique in the workspace
     * @param string $name Item name
     * @param string $kind Item kind
     * @param int $unitPriceMinor Unit price in minor units
     * @param ?string $description Optional description
     * @param bool $active Whether the item stays active
     * @param LibreFinanceCustomValuesInput $customFields Custom-field values keyed by field identifier
     * @param mixed $unitCode Optional unit code (string, null clears)
     * @psalm-param string|null $unitCode
     * @param mixed $unitLabel Optional unit label (string, null clears)
     * @psalm-param string|null $unitLabel
     * @param mixed $salePriceMinor Optional sale price in minor units (integer, null clears, 0 means free)
     * @psalm-param int|null $salePriceMinor
     * @param mixed $purchasePriceMinor Optional purchase price in minor units (integer, null clears, 0 means free)
     * @psalm-param int|null $purchasePriceMinor
     * @param mixed $barcode Optional barcode, unique in the workspace (string, null clears; leading zeros are kept)
     * @psalm-param string|null $barcode
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceItem, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Item updated
     * 401: Authentication required
     * 403: Capability items.manage denied
     * 404: Workspace or item not found
     * 409: SKU or barcode already used in the workspace, or a product that tracks stock would become a service
     * 422: Invalid SKU, name, kind, price, pricing or custom-field value
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/items/{itemId}')]
    public function update(int $spaceId, int $itemId, string $sku, string $name, string $kind,
        int $unitPriceMinor, ?string $description = null, bool $active = true, array $customFields = [],
        mixed $unitCode = self::OMITTED_PRICING, mixed $unitLabel = self::OMITTED_PRICING, mixed $salePriceMinor = self::OMITTED_PRICING,
        mixed $purchasePriceMinor = self::OMITTED_PRICING, mixed $barcode = self::OMITTED_PRICING): JSONResponse {
        return $this->respond(fn(): array => $this->catalog->updateItem(
            $spaceId, $itemId, $sku, $name, $kind, $unitPriceMinor, $description, $active, $customFields,
            $this->suppliedPricing(),
        ));
    }

    /**
     * Only keys present in the request body are returned, so an omitted key
     * (keep / missing) stays distinct from an explicit null (clear) and from
     * 0 (free). Values are passed untouched; the domain validator rejects
     * strings, floats and out-of-range numbers instead of coercing them.
     *
     * @return array<string,mixed>
     */
    private function suppliedPricing(): array {
        $params = $this->request->getParams();
        $out = [];
        foreach (['unit_code' => 'unitCode', 'unit_label' => 'unitLabel',
            'sale_price_minor' => 'salePriceMinor', 'purchase_price_minor' => 'purchasePriceMinor',
            'barcode' => 'barcode'] as $column => $param) {
            if (array_key_exists($param, $params)) {
                $out[$column] = $params[$param];
            }
        }
        return $out;
    }
}
