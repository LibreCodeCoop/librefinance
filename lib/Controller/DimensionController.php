<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Service\DimensionService;
use OCP\AppFramework\Http;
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

    /**
     * List dimension definitions (keyset page of up to 50; pass nextAfterId as afterId, stop when null).
     *
     * @return JSONResponse<Http::STATUS_OK, array{definitions: list<array<string, mixed>>, nextAfterId: ?int}, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array{error: string}, array{}>
     */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/dimensions')]
    public function index(int $spaceId, int $afterId = 0): JSONResponse {
        return $this->run(fn() => $this->service->listDefinitions($spaceId, $afterId));
    }

    /**
     * Create a definition with a stable ID and unique stable code.
     *
     * @return JSONResponse<Http::STATUS_CREATED, array<string, mixed>, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, array{error: string}, array{}>
     */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/dimensions')]
    public function create(int $spaceId, string $code, string $label): JSONResponse {
        return $this->run(function () use ($spaceId, $code, $label) {
            $this->assertRouteBound(['spaceId' => $spaceId]);
            return $this->service->createDefinition($spaceId, $code, $label);
        }, 201);
    }

    /**
     * Archive or restore a definition (revision-guarded; never deleted).
     *
     * @return JSONResponse<Http::STATUS_OK, array<string, mixed>, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, array{error: string}, array{}>
     */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/dimensions/{definitionId}/archive')]
    public function archiveDefinition(int $spaceId, int $definitionId, bool $archived,
        int $expectedRevision): JSONResponse {
        return $this->run(function () use ($spaceId, $definitionId) {
            $this->assertRouteBound(['spaceId' => $spaceId, 'definitionId' => $definitionId]);
            return $this->service->setDefinitionArchived($spaceId, $definitionId, $this->rawArchived(),
                $this->rawRevision());
        });
    }

    /**
     * List values of one definition (keyset page of up to 50; pass nextAfterId as afterId, stop when null).
     *
     * @return JSONResponse<Http::STATUS_OK, array{values: list<array<string, mixed>>, nextAfterId: ?int}, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, array{error: string}, array{}>
     */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/dimensions/{definitionId}/values')]
    public function values(int $spaceId, int $definitionId, int $afterId = 0,
        bool $includeArchived = false): JSONResponse {
        return $this->run(fn() => $this->service->listValues($spaceId, $definitionId, $afterId, $includeArchived));
    }

    /**
     * Create a value; parentId is an integer or null (omitted and null both mean top level).
     *
     * @param int|null $parentId Parent value ID in the same definition, or null for top level
     * @return JSONResponse<Http::STATUS_CREATED, array<string, mixed>, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, array{error: string}, array{}>
     */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/dimensions/{definitionId}/values')]
    public function createValue(int $spaceId, int $definitionId, string $code, string $label,
        ?int $parentId = null, ?string $effectiveFrom = null, ?string $effectiveTo = null): JSONResponse {
        return $this->run(function () use ($spaceId, $definitionId, $code, $label, $effectiveFrom, $effectiveTo) {
            $this->assertRouteBound(['spaceId' => $spaceId, 'definitionId' => $definitionId]);
            return $this->service->createValue($spaceId, $definitionId, $code, $label,
                $this->rawParentId(), $effectiveFrom, $effectiveTo);
        }, 201);
    }

    /**
     * Typed lookup/validation of one value for postings, reports and migration.
     *
     * @return JSONResponse<Http::STATUS_OK, array<string, mixed>, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, array{error: string}, array{}>
     */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/dimensions/{definitionId}/values/{valueId}')]
    public function resolve(int $spaceId, int $definitionId, int $valueId, bool $forNewFact = false,
        ?string $onDate = null): JSONResponse {
        return $this->run(fn() => $this->service->resolveValue($spaceId, $definitionId, $valueId,
            $forNewFact, $onDate));
    }

    /**
     * Revision-guarded relabel/reparent; omitted parentId keeps the parent, explicit null moves to top level.
     *
     * @param int|null $parentId New parent value ID, or null for top level
     * @return JSONResponse<Http::STATUS_OK, array<string, mixed>, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, array{error: string}, array{}>
     */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/dimension-values/{valueId}')]
    public function revise(int $spaceId, int $valueId, string $label, int $expectedRevision,
        ?int $parentId = null): JSONResponse {
        // `?int $parentId = null` cannot tell an omitted field from an explicit null; omission keeps the parent.
        $keepParent = !array_key_exists('parentId', $this->request->getParams());
        return $this->run(function () use ($spaceId, $valueId, $label, $keepParent) {
            $this->assertRouteBound(['spaceId' => $spaceId, 'valueId' => $valueId]);
            return $this->service->reviseValue($spaceId, $valueId, $label, $this->rawParentId(),
                $this->rawRevision(), $keepParent);
        });
    }

    /**
     * Archive or restore a value (revision-guarded; never deleted).
     *
     * @return JSONResponse<Http::STATUS_OK, array<string, mixed>, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, array{error: string}, array{}>
     */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/dimension-values/{valueId}/archive')]
    public function archive(int $spaceId, int $valueId, bool $archived, int $expectedRevision): JSONResponse {
        return $this->run(function () use ($spaceId, $valueId) {
            $this->assertRouteBound(['spaceId' => $spaceId, 'valueId' => $valueId]);
            return $this->service->setValueArchived($spaceId, $valueId, $this->rawArchived(), $this->rawRevision());
        });
    }

    /** Original (pre-coercion) parentId: absent/null => null; digit-only int/string => int; anything else is rejected. */
    private function rawParentId(): ?int {
        $params = $this->request->getParams();
        $raw = $params['parentId'] ?? null;
        if ($raw === null) {
            return null;
        }
        if (is_int($raw) && $raw > 0) {
            return $raw;
        }
        if (is_string($raw) && preg_match('/^[1-9][0-9]{0,17}$/', $raw) === 1) {
            return (int)$raw;
        }
        throw new \DomainException('dimension_invalid_parent_id');
    }

    /** Original (pre-coercion) expectedRevision: only a digit-only int/string is accepted; fractions are rejected. */
    private function rawRevision(): int {
        $raw = $this->request->getParams()['expectedRevision'] ?? null;
        if (is_int($raw) && $raw >= 0) {
            return $raw;
        }
        if (is_string($raw) && preg_match('/^(0|[1-9][0-9]{0,17})$/', $raw) === 1) {
            return (int)$raw;
        }
        throw new \DomainException('dimension_invalid_revision');
    }

    /**
     * Route-bound identifiers come from the URL only; a body/query field naming a different value is rejected.
     *
     * @param array<string, int> $bound route parameter name => effective value
     */
    private function assertRouteBound(array $bound): void {
        $url = $this->request->urlParams ?? [];
        foreach ($bound as $name => $value) {
            if (!isset($url[$name]) || (string)$url[$name] !== (string)$value) {
                throw new \DomainException('dimension_route_parameter_mismatch');
            }
            $merged = $this->request->getParams()[$name] ?? null;
            if ($merged !== null && (string)$merged !== (string)$url[$name]) {
                throw new \DomainException('dimension_route_parameter_mismatch');
            }
        }
    }

    /** Original (pre-coercion) archived flag: must be a boolean (or its exact string form from a query/form body). */
    private function rawArchived(): bool {
        $raw = $this->request->getParams()['archived'] ?? null;
        if (is_bool($raw)) {
            return $raw;
        }
        if ($raw === 'true' || $raw === '1') {
            return true;
        }
        if ($raw === 'false' || $raw === '0') {
            return false;
        }
        throw new \DomainException('dimension_invalid_archived');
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
