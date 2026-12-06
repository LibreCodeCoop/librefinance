<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Service\GovernanceService;
use OCA\LibreFinance\Service\SpaceService;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\IRequest;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;

/**
 * Explicit JSON administration surface. The service checks instance admin
 * for the administration operations; Nextcloud delegated group admins cannot
 * call these. The scoped workspace governance lookup instead requires the
 * viewer role of that workspace.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceGovernanceCapabilities from ResponseDefinitions
 * @psalm-import-type LibreFinanceGovernanceScoped from ResponseDefinitions
 * @psalm-import-type LibreFinanceGovernanceSettings from ResponseDefinitions
 * @psalm-import-type LibreFinanceGovernanceGroupList from ResponseDefinitions
 * @psalm-import-type LibreFinanceGovernanceDelegate from ResponseDefinitions
 * @psalm-import-type LibreFinanceGovernanceDelegateList from ResponseDefinitions
 * @psalm-import-type LibreFinanceGovernanceRevoked from ResponseDefinitions
 * @psalm-import-type LibreFinanceGovernanceContextList from ResponseDefinitions
 * @psalm-import-type LibreFinanceGovernanceBound from ResponseDefinitions
 * @psalm-import-type LibreFinanceSpaceCreated from ResponseDefinitions
 * @psalm-import-type LibreFinanceSpaceArchiveState from ResponseDefinitions
 */
final class GovernanceController extends ApiController {
    public function __construct(
        string $appName, IRequest $request,
        private GovernanceService $governance,
        private SpaceService $spaces,
        private AccessService $access,
    ) { parent::__construct($appName, $request); }

    /**
     * Tell whether workspace creation is centrally managed and whether the caller may create
     *
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceGovernanceCapabilities, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Governance capabilities of the caller
     * 401: Authentication required
     * 403: Request denied
     * 404: Not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/governance/capabilities')]
    public function capabilities(): JSONResponse {
        return $this->respond(fn() => [
            'managed' => $this->governance->enabled(),
            'canCreate' => !$this->governance->enabled()
                || $this->governance->isInstanceAdmin(),
        ]);
    }

    /**
     * Read the governance binding of a workspace (viewer role required)
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceGovernanceScoped, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Governance group and what the caller may change
     * 401: Authentication required
     * 403: Viewer role required
     * 404: Workspace not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/governance')]
    public function scoped(int $spaceId): JSONResponse {
        return $this->respond(function () use ($spaceId): array {
            $this->access->requireRole($spaceId, 'viewer');
            $group = $this->governance->groupFor($spaceId);
            return [
                'governanceGroup' => $group,
                'groupGoverned' => $group !== null,
                'canChangeGroupGrants' => $group === null
                    || $this->governance->isInstanceAdmin(),
                'canGrantManager' => $group === null
                    || $this->governance->isInstanceAdmin(),
            ];
        });
    }

    /**
     * Read the governance setting (instance administrator only)
     *
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceGovernanceSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Governance setting
     * 401: Authentication required
     * 403: Instance administrator required
     * 404: Not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/admin/governance')]
    public function show(): JSONResponse {
        return $this->respond(fn() => $this->governance->settings());
    }

    /**
     * Turn central governance of workspaces on or off (instance administrator only)
     *
     * @param bool $managed Whether workspaces are centrally managed
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceGovernanceSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Governance setting stored
     * 401: Authentication required
     * 403: Instance administrator required
     * 404: Not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/admin/governance')]
    public function configure(bool $managed): JSONResponse {
        return $this->respond(fn() => $this->governance->configure($managed));
    }

    /**
     * Search Nextcloud groups (instance administrator only)
     *
     * @param string $search Optional search text, up to 100 characters
     * @param int $offset Offset of the page, 0 to 100000
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceGovernanceGroupList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of up to 25 groups
     * 401: Authentication required
     * 403: Instance administrator required
     * 404: Not found
     * 422: Invalid search or offset
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/admin/groups')]
    public function groups(string $search = '', int $offset = 0): JSONResponse {
        return $this->respond(fn() => $this->governance->searchGroups($search, $offset));
    }

    /**
     * List the delegates of a group (instance administrator only)
     *
     * @param string $gid Nextcloud group identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceGovernanceDelegateList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Delegates of the group
     * 401: Authentication required
     * 403: Instance administrator required
     * 404: Group not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/admin/groups/{gid}/delegates')]
    public function delegates(string $gid): JSONResponse {
        return $this->respond(fn() => ['delegates' => $this->governance->delegates($gid)]);
    }

    /**
     * Grant the delegate role of a group to one of its members (instance administrator only)
     *
     * @param string $gid Nextcloud group identifier
     * @param string $uid User identifier of a member of the group
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceGovernanceDelegate, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Delegate granted (also returned when the grant already exists)
     * 401: Authentication required
     * 403: Instance administrator required, user not in the group, or self promotion
     * 404: Group or user not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/admin/groups/{gid}/delegates')]
    public function grantDelegate(string $gid, string $uid): JSONResponse {
        return $this->respond(fn() => $this->governance->grantDelegate($gid, $uid), 201);
    }

    /**
     * Revoke the delegate role of a user in a group (instance administrator only)
     *
     * @param string $gid Nextcloud group identifier
     * @param string $uid User identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceGovernanceRevoked, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Delegate revoked (idempotent)
     * 401: Authentication required
     * 403: Instance administrator required
     * 404: Group not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/admin/groups/{gid}/delegates/{uid}')]
    public function revokeDelegate(string $gid, string $uid): JSONResponse {
        return $this->respond(fn() => $this->governance->revokeDelegate($gid, $uid));
    }

    /**
     * List the legacy governance contexts (instance administrator only)
     *
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceGovernanceContextList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Contexts outside SaaS environments
     * 401: Authentication required
     * 403: Instance administrator required
     * 404: Not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/admin/contexts')]
    public function contexts(): JSONResponse {
        return $this->respond(fn() => ['contexts' => $this->governance->contexts()]);
    }

    /**
     * Provision a workspace bound to a group (instance administrator only, governance enabled)
     *
     * @param string $name Workspace name, 1 to 150 characters
     * @param string $kind Workspace kind: personal, collective or organization
     * @param string $gid Nextcloud group identifier
     * @param string $currency Currency code: BRL, JPY or KWD (default BRL)
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceSpaceCreated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Workspace created
     * 401: Authentication required
     * 403: Instance administrator required or governance disabled
     * 404: Group not found
     * 422: Invalid name, kind or currency
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/admin/contexts')]
    public function provision(string $name, string $kind, string $gid, string $currency = 'BRL'): JSONResponse {
        return $this->respond(function () use ($name, $kind, $gid, $currency) {
            $this->governance->requireInstanceAdmin();
            if (!$this->governance->enabled()) throw new \DomainException('governance_disabled');
            return $this->spaces->create($name, $kind, $currency, '#64748B', $gid);
        }, 201);
    }

    /**
     * Archive a workspace without deleting financial entries (instance administrator only)
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSpaceArchiveState, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Workspace archived
     * 401: Authentication required
     * 403: Instance administrator required
     * 404: Workspace not found
     * 409: Workspace already archived or concurrent change
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/admin/contexts/{spaceId}/archive')]
    public function archive(int $spaceId): JSONResponse {
        return $this->respond(function () use ($spaceId) {
            $this->governance->requireInstanceAdmin();
            return $this->spaces->archive($spaceId);
        });
    }

    /**
     * Restore an archived workspace (instance administrator only)
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSpaceArchiveState, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Workspace restored
     * 401: Authentication required
     * 403: Instance administrator required
     * 404: Workspace not found
     * 409: Workspace is not archived or concurrent change
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/admin/contexts/{spaceId}/restore')]
    public function restore(int $spaceId): JSONResponse {
        return $this->respond(function () use ($spaceId) {
            $this->governance->requireInstanceAdmin();
            return $this->spaces->restore($spaceId);
        });
    }

    /**
     * Bind an existing legacy workspace to a group without changing its ledger (instance administrator only)
     *
     * @param int $spaceId Workspace identifier
     * @param string $gid Nextcloud group identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceGovernanceBound, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Workspace bound (idempotent for the same group)
     * 401: Authentication required
     * 403: Instance administrator required, governance disabled or SaaS workspace
     * 404: Workspace or group not found
     * 409: Workspace already bound to another group
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/admin/contexts/{spaceId}/group')]
    public function bind(int $spaceId, string $gid): JSONResponse {
        return $this->respond(fn() => $this->governance->bind($spaceId, $gid));
    }
}
