<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\DimensionService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Organizational dimension definitions and values. Authorization is enforced by
 * DimensionService with the existing categories.* workspace capabilities.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceDimensionDefinition from ResponseDefinitions
 * @psalm-import-type LibreFinanceDimensionDefinitionPage from ResponseDefinitions
 * @psalm-import-type LibreFinanceDimensionValue from ResponseDefinitions
 * @psalm-import-type LibreFinanceDimensionValuePage from ResponseDefinitions
 * @psalm-import-type LibreFinanceDimensionValueEntry from ResponseDefinitions
 */
final class DimensionController extends ApiController {
    // Omission keeps the parent; only a supplied null moves to the top level.
    private const OMITTED_PARENT = null;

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
     * List dimension definitions
     *
     * Keyset page of up to 50; pass nextAfterId as afterId and stop when it is null.
     *
     * @param int $spaceId Workspace identifier
     * @param int $afterId Cursor: only definitions with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceDimensionDefinitionPage, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of definitions
     * 401: Authentication required
     * 403: Capability categories.read denied
     * 404: Workspace not found
     * 422: Invalid cursor or conflicting route identifier
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/dimensions')]
    public function index(int $spaceId, int $afterId = 0): JSONResponse {
        return $this->run(function () use ($spaceId, $afterId) {
            $this->assertRouteBound(['spaceId' => $spaceId]);
            return $this->service->listDefinitions($spaceId, $this->rawCursor());
        });
    }

    /**
     * Create a dimension definition
     *
     * The definition gets a stable ID and a unique stable code.
     *
     * @param int $spaceId Workspace identifier
     * @param string $code Stable code, unique case-insensitively within the workspace
     * @param string $label Display label
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceDimensionDefinition, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Definition created
     * 401: Authentication required
     * 403: Capability categories.manage denied
     * 404: Workspace not found
     * 409: Duplicate stable code
     * 422: Invalid code or label
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/dimensions')]
    public function create(int $spaceId, ?string $code, ?string $label): JSONResponse {
        return $this->run(function () use ($spaceId, $code, $label) {
            $this->assertRouteBound(['spaceId' => $spaceId]);
            if ($code === null) {
                throw new \DomainException('dimension_invalid_code');
            }
            if ($label === null) {
                throw new \DomainException('dimension_invalid_label');
            }
            return $this->service->createDefinition($spaceId, $code, $label);
        }, 201);
    }

    /**
     * Archive or restore a dimension definition
     *
     * Revision-guarded; definitions are never deleted.
     *
     * @param int $spaceId Workspace identifier
     * @param int $definitionId Definition identifier
     * @param bool $archived True to archive, false to restore
     * @param int $expectedRevision Current definition revision
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceDimensionDefinition, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Definition updated
     * 401: Authentication required
     * 403: Capability categories.manage denied
     * 404: Definition not found
     * 409: Stale revision
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/dimensions/{definitionId}/archive')]
    public function archiveDefinition(int $spaceId, int $definitionId, ?bool $archived,
        ?int $expectedRevision): JSONResponse {
        return $this->run(function () use ($spaceId, $definitionId) {
            $this->assertRouteBound(['spaceId' => $spaceId, 'definitionId' => $definitionId]);
            return $this->service->setDefinitionArchived($spaceId, $definitionId, $this->rawArchived(),
                $this->rawRevision());
        });
    }

    /**
     * List values of one dimension definition
     *
     * Keyset page of up to 50; pass nextAfterId as afterId and stop when it is null.
     *
     * @param int $spaceId Workspace identifier
     * @param int $definitionId Definition identifier
     * @param int $afterId Cursor: only values with a greater identifier
     * @param bool $includeArchived Include archived values
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceDimensionValuePage, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of values
     * 401: Authentication required
     * 403: Capability categories.read denied
     * 404: Definition not found
     * 409: Concurrent change; retry
     * 422: Invalid cursor or conflicting route identifier
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/dimensions/{definitionId}/values')]
    public function values(int $spaceId, int $definitionId, int $afterId = 0,
        bool $includeArchived = false): JSONResponse {
        return $this->run(function () use ($spaceId, $definitionId) {
            $this->assertRouteBound(['spaceId' => $spaceId, 'definitionId' => $definitionId]);
            return $this->service->listValues($spaceId, $definitionId, $this->rawCursor(),
                $this->rawFlag('includeArchived'));
        });
    }

    /**
     * Create a dimension value
     *
     * parentId is a positive integer, its decimal string representation, or null (omitted and null both mean top level).
     *
     * @param int $spaceId Workspace identifier
     * @param int $definitionId Definition identifier
     * @param string $code Stable code, unique case-insensitively within the definition
     * @param string $label Display label
     * @param mixed $parentId Parent value ID in the same definition, or null for top level (the server also accepts the decimal string returned by the API)
     * @psalm-param (?int)|string $parentId
     * @param string|null $effectiveFrom First effective date (YYYY-MM-DD, inclusive)
     * @param string|null $effectiveTo Last effective date (YYYY-MM-DD, inclusive)
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceDimensionValue, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Value created
     * 401: Authentication required
     * 403: Capability categories.manage denied
     * 404: Definition not found
     * 409: Duplicate code or archived definition
     * 422: Invalid value, cycle or foreign parent
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/dimensions/{definitionId}/values')]
    public function createValue(int $spaceId, int $definitionId, ?string $code, ?string $label,
        mixed $parentId = null, ?string $effectiveFrom = null, ?string $effectiveTo = null): JSONResponse {
        return $this->run(function () use ($spaceId, $definitionId, $code, $label, $effectiveFrom, $effectiveTo) {
            $this->assertRouteBound(['spaceId' => $spaceId, 'definitionId' => $definitionId]);
            if ($code === null) {
                throw new \DomainException('dimension_invalid_code');
            }
            if ($label === null) {
                throw new \DomainException('dimension_invalid_label');
            }
            return $this->service->createValue($spaceId, $definitionId, $code, $label,
                $this->rawParentId(), $effectiveFrom, $effectiveTo);
        }, 201);
    }

    /**
     * Resolve and validate one dimension value
     *
     * Typed lookup for postings, reports and migration.
     *
     * @param int $spaceId Workspace identifier
     * @param int $definitionId Definition identifier
     * @param int $valueId Value identifier
     * @param bool $forNewFact Reject archived definitions, values and ancestors (requires categories.use)
     * @param string|null $onDate Date (YYYY-MM-DD) checked against the effective bounds with forNewFact; effectiveness is checked only when supplied
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceDimensionValue, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Value resolved
     * 401: Authentication required
     * 403: Capability denied
     * 404: Definition or value not found
     * 409: Definition archived or concurrent change
     * 422: Invalid date, archived or ineffective value
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/dimensions/{definitionId}/values/{valueId}')]
    public function resolve(int $spaceId, int $definitionId, int $valueId, bool $forNewFact = false,
        ?string $onDate = null): JSONResponse {
        return $this->run(function () use ($spaceId, $definitionId, $valueId, $onDate) {
            $this->assertRouteBound(['spaceId' => $spaceId, 'definitionId' => $definitionId,
                'valueId' => $valueId]);
            return $this->service->resolveValue($spaceId, $definitionId, $valueId, $this->rawFlag('forNewFact'),
                $onDate);
        });
    }

    /**
     * Revise a dimension value
     *
     * Revision-guarded relabel or reparent; an omitted parentId keeps the parent and an explicit null moves the value to top level.
     *
     * @param int $spaceId Workspace identifier
     * @param int $valueId Value identifier
     * @param string $label New display label
     * @param int $expectedRevision Current value revision
     * @param mixed $parentId New parent value ID, or null for top level (the server also accepts the decimal string returned by the API); omit the field to keep the current parent
     * @psalm-param (?int)|string $parentId
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceDimensionValue, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Value revised
     * 401: Authentication required
     * 403: Capability categories.manage denied
     * 404: Value not found
     * 409: Stale revision or archived definition
     * 422: Invalid label, cycle or foreign parent
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/dimension-values/{valueId}')]
    public function revise(int $spaceId, int $valueId, ?string $label, ?int $expectedRevision,
        mixed $parentId = self::OMITTED_PARENT): JSONResponse {
        // `mixed $parentId = null` cannot tell an omitted field from an explicit null; omission keeps the parent.
        $keepParent = !array_key_exists('parentId', $this->request->getParams());
        return $this->run(function () use ($spaceId, $valueId, $label, $keepParent) {
            $this->assertRouteBound(['spaceId' => $spaceId, 'valueId' => $valueId]);
            if ($label === null) {
                throw new \DomainException('dimension_invalid_label');
            }
            return $this->service->reviseValue($spaceId, $valueId, $label, $this->rawParentId(),
                $this->rawRevision(), $keepParent);
        });
    }

    /**
     * Archive or restore a dimension value
     *
     * Revision-guarded; values are never deleted.
     *
     * @param int $spaceId Workspace identifier
     * @param int $valueId Value identifier
     * @param bool $archived True to archive, false to restore
     * @param int $expectedRevision Current value revision
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceDimensionValue, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Value archived or restored
     * 401: Authentication required
     * 403: Capability categories.manage denied
     * 404: Value not found
     * 409: Stale revision or archived definition
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/dimension-values/{valueId}/archive')]
    public function archive(int $spaceId, int $valueId, ?bool $archived,
        ?int $expectedRevision): JSONResponse {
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
        if (is_string($raw) && preg_match('/^[1-9][0-9]{0,17}$/D', $raw) === 1) {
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
        if (is_string($raw) && preg_match('/^(0|[1-9][0-9]{0,17})$/D', $raw) === 1) {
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
            // Nextcloud merges URL parameters over query/body values before dispatch, so a
            // conflicting identifier is only visible in the original, unmerged sources.
            foreach ($this->originalSources() as $source) {
                $original = $source[$name] ?? null;
                if ($original !== null && (!(is_int($original) || is_string($original))
                    || (string)$original !== (string)$url[$name])) {
                    throw new \DomainException('dimension_route_parameter_mismatch');
                }
            }
        }
    }

    /** @return list<array<string, mixed>> raw query string parameters (unmerged with URL parameters) */
    private function originalSources(): array {
        $query = [];
        $raw = $this->request->server['QUERY_STRING'] ?? '';
        if (is_string($raw) && $raw !== '') {
            parse_str($raw, $query);
        }
        $sources = $query === [] ? [] : [$query];
        // Decoded JSON/form body fields, before URL parameters are merged over them.
        // `post` is only readable on POST requests (the framework throws otherwise); `params`
        // holds the decoded JSON body for any method.
        $properties = $this->request->getMethod() === 'POST' ? ['params', 'post'] : ['params'];
        foreach ($properties as $property) {
            try {
                // No `??`: it would call __isset() first, which is false for `params`, hiding the PUT body.
                $body = $this->request->$property;
            } catch (\LogicException) {
                $body = null;
            }
            if (is_array($body) && $body !== []) {
                $sources[] = $body;
            }
        }
        // `params` can already hold URL values merged over the body on PUT, so the raw JSON body is
        // decoded separately (php://input is re-readable for non-multipart requests).
        if ($this->request->getMethod() !== 'POST') {
            $rawBody = @file_get_contents('php://input');
            if (is_string($rawBody) && $rawBody !== '') {
                $decoded = json_decode($rawBody, true);
                if (is_array($decoded) && $decoded !== []) {
                    $sources[] = $decoded;
                }
            }
        }
        // The framework merges route parameters over the parsed form fields, so the original
        // form-encoded body is read from the request superglobal for conflict detection.
        if ($this->request->getMethod() === 'POST' && is_array($_POST) && $_POST !== []) {
            $sources[] = $_POST;
        }
        return $sources;
    }

    /** Original (pre-coercion) afterId: omitted/null => 0; digit-only int/string >= 0; anything else is rejected. */
    private function rawCursor(): int {
        $raw = $this->request->getParams()['afterId'] ?? null;
        if ($raw === null) {
            return 0;
        }
        if (is_int($raw) && $raw >= 0) {
            return $raw;
        }
        if (is_string($raw) && preg_match('/^(0|[1-9][0-9]{0,17})$/D', $raw) === 1) {
            return (int)$raw;
        }
        throw new \DomainException('dimension_invalid_cursor');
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

    /** Original (pre-coercion) optional boolean query flag: omitted => false; true/1 and false/0 only; else rejected. */
    private function rawFlag(string $name): bool {
        $raw = $this->request->getParams()[$name] ?? null;
        if ($raw === null || $raw === false || $raw === 'false' || $raw === '0' || $raw === 0) {
            return false;
        }
        if ($raw === true || $raw === 'true' || $raw === '1' || $raw === 1) {
            return true;
        }
        throw new \DomainException('dimension_invalid_flag');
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
