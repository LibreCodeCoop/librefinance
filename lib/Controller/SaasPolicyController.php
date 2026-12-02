<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use DomainException;
use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\SaasPolicyService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Phase-one instance policy configuration. Never opens financial workspaces.
 * Per-environment and per-user APIs will require authenticated tenant scopes.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinancePolicy from ResponseDefinitions
 * @psalm-import-type LibreFinancePolicyList from ResponseDefinitions
 */
final class SaasPolicyController extends ApiController {
    public function __construct(string $appName, IRequest $request,
        private SaasPolicyService $policies) {
        parent::__construct($appName, $request);
    }

    /**
     * List the effective policies of an environment (active environment manager only)
     *
     * @param string $environmentId Environment public identifier (UUID)
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePolicyList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_LOCKED|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Effective policies
     * 401: Authentication required
     * 403: Request denied
     * 404: Environment not found or not managed by the caller
     * 423: Environment suspended
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/saas/v1/environments/{environmentId}/policies/effective')]
    public function effective(string $environmentId): JSONResponse {
        return $this->respond(fn(): array => $this->policies->listEnvironment($environmentId));
    }

    /**
     * Read one effective policy of an environment (active environment manager only)
     *
     * @param string $environmentId Environment public identifier (UUID)
     * @param string $policyKey Policy key
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePolicy, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_LOCKED|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Effective policy
     * 401: Authentication required
     * 403: Request denied
     * 404: Environment or policy key not found
     * 423: Environment suspended
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/saas/v1/environments/{environmentId}/policies/{policyKey}')]
    public function readEnvironment(string $environmentId, string $policyKey): JSONResponse {
        return $this->respond(fn(): array => $this->policies->getEnvironment($environmentId, $policyKey));
    }

    /**
     * Narrow a policy for an environment (active environment manager only)
     *
     * @param string $environmentId Environment public identifier (UUID)
     * @param string $policyKey Policy key
     * @param string $valueJson JSON-encoded policy value, up to 16384 bytes
     * @param int $expectedRevision Revision the caller has seen, 0 when unset
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePolicy, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_LOCKED|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Resulting effective policy
     * 401: Authentication required
     * 403: Request denied or the value is not narrower than the parent
     * 404: Environment or policy key not found
     * 409: Revision conflict
     * 423: Environment suspended
     * 422: Invalid policy value or unsupported scope
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/saas/v1/environments/{environmentId}/policies/{policyKey}')]
    public function writeEnvironment(string $environmentId, string $policyKey,
        string $valueJson, int $expectedRevision): JSONResponse {
        return $this->respond(function () use ($environmentId, $policyKey, $valueJson, $expectedRevision): array {
            if (strlen($valueJson) > 16384) {
                throw new DomainException('invalid_policy_value');
            }
            try {
                $value = json_decode($valueJson, true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new DomainException('invalid_policy_value');
            }
            return $this->policies->writeEnvironment($environmentId, $policyKey,
                $value, $expectedRevision);
        });
    }

    /**
     * Clear the environment override of a policy (active environment manager only)
     *
     * @param string $environmentId Environment public identifier (UUID)
     * @param string $policyKey Policy key
     * @param int $expectedRevision Revision the caller has seen
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePolicy, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_LOCKED|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Resulting effective policy
     * 401: Authentication required
     * 403: Request denied
     * 404: Environment or policy key not found
     * 409: Revision conflict
     * 423: Environment suspended
     * 422: Unsupported scope
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/saas/v1/environments/{environmentId}/policies/{policyKey}')]
    public function clearEnvironment(string $environmentId, string $policyKey,
        int $expectedRevision): JSONResponse {
        return $this->respond(fn(): array => $this->policies->clearEnvironment(
            $environmentId, $policyKey, $expectedRevision));
    }

    /**
     * List the caller's effective user policies in a workspace
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePolicyList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Effective policies
     * 401: Authentication required
     * 403: Capability workspace.read denied
     * 404: Workspace not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/saas/v1/workspaces/{spaceId}/policies/me/effective')]
    public function effectiveUser(int $spaceId): JSONResponse {
        return $this->respond(fn(): array => $this->policies->listUser($spaceId));
    }

    /**
     * Read one effective user policy of the caller in a workspace
     *
     * @param int $spaceId Workspace identifier
     * @param string $policyKey Policy key
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePolicy, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Effective policy
     * 401: Authentication required
     * 403: Capability workspace.read denied
     * 404: Workspace or policy key not found
     * 422: Unsupported scope
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/saas/v1/workspaces/{spaceId}/policies/me/{policyKey}')]
    public function readUser(int $spaceId, string $policyKey): JSONResponse {
        return $this->respond(fn(): array => $this->policies->getUser($spaceId, $policyKey));
    }

    /**
     * Set a user policy of the caller in a workspace
     *
     * @param int $spaceId Workspace identifier
     * @param string $policyKey Policy key
     * @param string $valueJson JSON-encoded policy value, up to 16384 bytes
     * @param int $expectedRevision Revision the caller has seen, 0 when unset
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePolicy, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Resulting effective policy
     * 401: Authentication required
     * 403: Request denied or the value is not narrower than the parent
     * 404: Workspace or policy key not found
     * 409: Revision conflict
     * 422: Invalid policy value or unsupported scope
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/saas/v1/workspaces/{spaceId}/policies/me/{policyKey}')]
    public function writeUser(int $spaceId, string $policyKey,
        string $valueJson, int $expectedRevision): JSONResponse {
        return $this->respond(function () use ($spaceId, $policyKey, $valueJson, $expectedRevision): array {
            if (strlen($valueJson) > 16384) {
                throw new DomainException('invalid_policy_value');
            }
            try {
                $value = json_decode($valueJson, true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new DomainException('invalid_policy_value');
            }
            return $this->policies->writeUser($spaceId, $policyKey, $value, $expectedRevision);
        });
    }

    /**
     * Clear a user policy of the caller in a workspace
     *
     * @param int $spaceId Workspace identifier
     * @param string $policyKey Policy key
     * @param int $expectedRevision Revision the caller has seen
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePolicy, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Resulting effective policy
     * 401: Authentication required
     * 403: Request denied
     * 404: Workspace or policy key not found
     * 409: Revision conflict
     * 422: Unsupported scope
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/saas/v1/workspaces/{spaceId}/policies/me/{policyKey}')]
    public function clearUser(int $spaceId, string $policyKey,
        int $expectedRevision): JSONResponse {
        return $this->respond(fn(): array =>
            $this->policies->clearUser($spaceId, $policyKey, $expectedRevision));
    }

    /**
     * List the effective policies of a workspace
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePolicyList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Effective policies
     * 401: Authentication required
     * 403: Capability workspace.read denied
     * 404: Workspace not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/saas/v1/workspaces/{spaceId}/policies/effective')]
    public function effectiveWorkspace(int $spaceId): JSONResponse {
        return $this->respond(fn(): array => $this->policies->listWorkspace($spaceId));
    }

    /**
     * Read one effective policy of a workspace
     *
     * @param int $spaceId Workspace identifier
     * @param string $policyKey Policy key
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePolicy, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Effective policy
     * 401: Authentication required
     * 403: Capability workspace.read denied
     * 404: Workspace or policy key not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/saas/v1/workspaces/{spaceId}/policies/{policyKey}')]
    public function readWorkspace(int $spaceId, string $policyKey): JSONResponse {
        return $this->respond(fn(): array => $this->policies->getWorkspace($spaceId, $policyKey));
    }

    /**
     * Narrow a policy for a workspace (capability workspace.configure)
     *
     * @param int $spaceId Workspace identifier
     * @param string $policyKey Policy key
     * @param string $valueJson JSON-encoded policy value, up to 16384 bytes
     * @param int $expectedRevision Revision the caller has seen, 0 when unset
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePolicy, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Resulting effective policy
     * 401: Authentication required
     * 403: Capability workspace.configure denied or the value is not narrower than the parent
     * 404: Workspace or policy key not found
     * 409: Revision conflict
     * 422: Invalid policy value or unsupported scope
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/saas/v1/workspaces/{spaceId}/policies/{policyKey}')]
    public function writeWorkspace(int $spaceId, string $policyKey,
        string $valueJson, int $expectedRevision): JSONResponse {
        return $this->respond(function () use ($spaceId, $policyKey, $valueJson, $expectedRevision): array {
            if (strlen($valueJson) > 16384) {
                throw new DomainException('invalid_policy_value');
            }
            try {
                $value = json_decode($valueJson, true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new DomainException('invalid_policy_value');
            }
            return $this->policies->writeWorkspace($spaceId, $policyKey,
                $value, $expectedRevision);
        });
    }

    /**
     * Clear the workspace override of a policy (capability workspace.configure)
     *
     * @param int $spaceId Workspace identifier
     * @param string $policyKey Policy key
     * @param int $expectedRevision Revision the caller has seen
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePolicy, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Resulting effective policy
     * 401: Authentication required
     * 403: Capability workspace.configure denied
     * 404: Workspace or policy key not found
     * 409: Revision conflict
     * 422: Unsupported scope
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/saas/v1/workspaces/{spaceId}/policies/{policyKey}')]
    public function clearWorkspace(int $spaceId, string $policyKey,
        int $expectedRevision): JSONResponse {
        return $this->respond(fn(): array => $this->policies->clearWorkspace(
            $spaceId, $policyKey, $expectedRevision));
    }

    /**
     * List the instance policies (instance administrator only)
     *
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePolicyList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Instance policies
     * 401: Authentication required
     * 403: Instance administrator required
     * 404: Not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/saas/v1/admin/policies')]
    public function index(): JSONResponse {
        return $this->respond(fn(): array => $this->policies->listInstance());
    }

    /**
     * Read one instance policy (instance administrator only)
     *
     * @param string $policyKey Policy key
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePolicy, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Instance policy
     * 401: Authentication required
     * 403: Instance administrator required
     * 404: Policy key not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/saas/v1/admin/policies/{policyKey}')]
    public function read(string $policyKey): JSONResponse {
        return $this->respond(fn(): array => $this->policies->getInstance($policyKey));
    }

    /**
     * Set an instance policy (instance administrator only)
     *
     * @param string $policyKey Policy key
     * @param string $valueJson JSON-encoded policy value, up to 16384 bytes
     * @param int $expectedRevision Revision the caller has seen, 0 when unset
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePolicy, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Resulting instance policy
     * 401: Authentication required
     * 403: Instance administrator required
     * 404: Policy key not found
     * 409: Revision conflict
     * 422: Invalid policy value
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/saas/v1/admin/policies/{policyKey}')]
    public function write(string $policyKey, string $valueJson, int $expectedRevision): JSONResponse {
        return $this->respond(function () use ($policyKey, $valueJson, $expectedRevision): array {
            if (strlen($valueJson) > 16384) {
                throw new DomainException('invalid_policy_value');
            }
            try {
                $value = json_decode($valueJson, true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new DomainException('invalid_policy_value');
            }
            return $this->policies->writeInstance($policyKey, $value, $expectedRevision);
        });
    }

    /**
     * Clear an instance policy back to its registry default (instance administrator only)
     *
     * @param string $policyKey Policy key
     * @param int $expectedRevision Revision the caller has seen
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePolicy, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Resulting instance policy
     * 401: Authentication required
     * 403: Instance administrator required
     * 404: Policy key not found
     * 409: Revision conflict
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/saas/v1/admin/policies/{policyKey}')]
    public function clear(string $policyKey, int $expectedRevision): JSONResponse {
        return $this->respond(fn(): array =>
            $this->policies->clearInstance($policyKey, $expectedRevision));
    }
}
