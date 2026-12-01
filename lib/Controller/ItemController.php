<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;

use OCA\LibreFinance\Service\CatalogService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

final class ItemController extends ApiController {
    public function __construct(string $appName, IRequest $request, private CatalogService $catalog) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/items')]
    public function index(int $spaceId, int $afterId = 0, string $search = ''): JSONResponse {
        return $this->respond(fn(): array => $this->catalog->items($spaceId, $afterId, $search));
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/items')]
    public function create(int $spaceId, string $sku, string $name, string $kind,
        int $unitPriceMinor, ?string $description = null, array $customFields = []): JSONResponse {
        return $this->respond(fn(): array => $this->catalog->createItem(
            $spaceId, $sku, $name, $kind, $unitPriceMinor, $description, $customFields,
            $this->suppliedPricing(),
        ), 201);
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/items/{itemId}')]
    public function update(int $spaceId, int $itemId, string $sku, string $name, string $kind,
        int $unitPriceMinor, ?string $description = null, bool $active = true, array $customFields = []): JSONResponse {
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
            'sale_price_minor' => 'salePriceMinor', 'purchase_price_minor' => 'purchasePriceMinor'] as $column => $param) {
            if (array_key_exists($param, $params)) {
                $out[$column] = $params[$param];
            }
        }
        return $out;
    }
}
