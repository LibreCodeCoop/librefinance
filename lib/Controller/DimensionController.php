<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Service\DimensionService;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Organizational dimension definitions and values. Authorization is enforced by
 * DimensionService with the existing categories.* workspace capabilities.
 */
final class DimensionController extends ApiController {
    private const STATUS = [
        'dimension_definition_not_found' => 404,
        'dimension_value_not_found' => 404,
        'dimension_foreign_parent' => 422,
        'dimension_code_conflict' => 409,
        'dimension_duplicate_code' => 409,
        'dimension_stale_revision' => 409,
        'dimension_definition_archived' => 409,
    ];

    public function __construct(string $appName, IRequest $request, private DimensionService $service) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/dimensions')]
    public function index(int $spaceId, int $afterId = 0): JSONResponse {
        return $this->run(fn() => $this->service->listDefinitions($spaceId, $afterId));
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/dimensions')]
    public function create(int $spaceId, string $code, string $label): JSONResponse {
        return $this->run(fn() => $this->service->createDefinition($spaceId, $code, $label), 201);
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/dimensions/{definitionId}/archive')]
    public function archiveDefinition(int $spaceId, int $definitionId, bool $archived,
        int $expectedRevision): JSONResponse {
        return $this->run(fn() => $this->service->setDefinitionArchived($spaceId, $definitionId, $archived,
            $expectedRevision));
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/dimensions/{definitionId}/values')]
    public function values(int $spaceId, int $definitionId, int $afterId = 0,
        bool $includeArchived = false): JSONResponse {
        return $this->run(fn() => $this->service->listValues($spaceId, $definitionId, $afterId, $includeArchived));
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/dimensions/{definitionId}/values')]
    public function createValue(int $spaceId, int $definitionId, string $code, string $label,
        ?int $parentId = null, ?string $effectiveFrom = null, ?string $effectiveTo = null): JSONResponse {
        return $this->run(fn() => $this->service->createValue($spaceId, $definitionId, $code, $label,
            $parentId, $effectiveFrom, $effectiveTo), 201);
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/dimensions/{definitionId}/values/{valueId}')]
    public function resolve(int $spaceId, int $definitionId, int $valueId, bool $forNewFact = false,
        ?string $onDate = null): JSONResponse {
        return $this->run(fn() => $this->service->resolveValue($spaceId, $definitionId, $valueId,
            $forNewFact, $onDate));
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/dimension-values/{valueId}')]
    public function revise(int $spaceId, int $valueId, string $label, int $expectedRevision,
        ?int $parentId = null): JSONResponse {
        // `?int $parentId = null` cannot tell an omitted field from an explicit null; omission keeps the parent.
        $keepParent = !array_key_exists('parentId', $this->request->getParams());
        return $this->run(fn() => $this->service->reviseValue($spaceId, $valueId, $label, $parentId,
            $expectedRevision, $keepParent));
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/dimension-values/{valueId}/archive')]
    public function archive(int $spaceId, int $valueId, bool $archived, int $expectedRevision): JSONResponse {
        return $this->run(fn() => $this->service->setValueArchived($spaceId, $valueId, $archived,
            $expectedRevision));
    }

    /** Shared error mapping, extended only for dimension-specific codes. */
    private function run(callable $operation, int $successStatus = 200): JSONResponse {
        $response = $this->respond($operation, $successStatus);
        $data = $response->getData();
        if ($response->getStatus() === 422 && is_array($data) && isset(self::STATUS[$data['error'] ?? ''])) {
            return new JSONResponse($data, self::STATUS[$data['error']]);
        }
        return $response;
    }
}
