<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;

use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\SpaceService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceSpaceList from ResponseDefinitions
 * @psalm-import-type LibreFinanceSpaceCreated from ResponseDefinitions
 * @psalm-import-type LibreFinanceArchivedSpaceList from ResponseDefinitions
 * @psalm-import-type LibreFinanceSpaceContactRecency from ResponseDefinitions
 * @psalm-import-type LibreFinanceSpaceRenamed from ResponseDefinitions
 * @psalm-import-type LibreFinanceSpaceArchiveState from ResponseDefinitions
 * @psalm-import-type LibreFinanceSpaceMemberList from ResponseDefinitions
 * @psalm-import-type LibreFinanceSpaceGroupGrantList from ResponseDefinitions
 * @psalm-import-type LibreFinanceOk from ResponseDefinitions
 */
final class SpaceController extends ApiController {
    public function __construct(string $appName, IRequest $request, private SpaceService $spaces) {
        parent::__construct($appName, $request);
    }

    /**
     * List the workspaces accessible to the caller
     *
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSpaceList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Accessible, non-archived workspaces with the caller's effective role
     * 401: Authentication required
     * 403: Request denied
     * 404: Not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces')]
    public function index(): JSONResponse {
        return $this->respond(fn() => [
            'spaces' => $this->spaces->list(),
            'creatableCurrencies' => CurrencyMetadata::creatableList(),
        ]);
    }

    /**
     * Create a workspace owned by the caller
     *
     * @param string $name Workspace name, 1 to 150 characters
     * @param string $kind Workspace kind: personal, collective or organization
     * @param string $currency Currency code; must be one of the creatableCurrencies listed by the workspace list (BRL, JPY, KWD)
     * @param string $color Accent colour as #RRGGBB
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceSpaceCreated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Workspace created
     * 401: Authentication required
     * 403: Creation is restricted to instance administrators by governance
     * 404: Not found
     * 422: Invalid name, kind, colour or currency
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces')]
    public function create(string $name, string $kind = 'personal', string $currency = 'BRL',
        string $color = '#64748B'): JSONResponse {
        return $this->respond(fn() => $this->spaces->create($name, $kind, $currency, $color), 201);
    }

    /**
     * List the archived workspaces owned by the caller
     *
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceArchivedSpaceList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Archived workspaces the caller still owns
     * 401: Authentication required
     * 403: Request denied
     * 404: Not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/archived')]
    public function archived(): JSONResponse {
        return $this->respond(fn() => ['spaces' => $this->spaces->archived()]);
    }

    /**
     * Rename a workspace or change its accent colour
     *
     * @param int $spaceId Workspace identifier
     * @param string $name Workspace name, 1 to 150 characters
     * @param ?string $color Optional accent colour as #RRGGBB
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSpaceRenamed, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Workspace renamed
     * 401: Authentication required
     * 403: Only the owner (or the instance administrator for governed workspaces) may rename
     * 404: Workspace not found
     * 409: Workspace is archived or changed concurrently
     * 422: Invalid name or colour
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}')]
    public function rename(int $spaceId, string $name, ?string $color = null): JSONResponse {
        return $this->respond(fn() => $this->spaces->rename($spaceId, $name, $color));
    }

    /**
     * Set the time zone of the workspace's business dates (today, entry, due and payment dates)
     *
     * @param int $spaceId Workspace identifier
     * @param ?string $timezone IANA time zone such as America/Sao_Paulo; null or empty returns to the default (the owner's Nextcloud time zone, then the instance's)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSpaceTimeZone, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Time zone saved
     * 401: Authentication required
     * 403: Only the owner (or the instance administrator for governed workspaces) may change it
     * 404: Workspace not found
     * 409: Workspace is archived
     * 422: Unknown time zone
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/timezone')]
    public function timezone(int $spaceId, ?string $timezone = null): JSONResponse {
        return $this->respond(fn() => $this->spaces->setTimeZone($spaceId, $timezone));
    }

    /**
     * Set after how many years without use a contact leaves the opening selection lists; the search still finds it
     *
     * @param int $spaceId Workspace identifier
     * @param ?int $years Years without use, 1 to 10; 0 always lists every contact and null returns to the default (2)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSpaceContactRecency, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Setting saved
     * 401: Authentication required
     * 403: Only the owner (or the instance administrator for governed workspaces) may change it
     * 404: Workspace not found
     * 409: Workspace is archived
     * 422: Years out of range
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/contact-recency')]
    public function contactRecency(int $spaceId, ?int $years = null): JSONResponse {
        return $this->respond(fn() => $this->spaces->setContactRecentYears($spaceId, $years));
    }

    /**
     * Archive a workspace; financial entries are kept and the owner may restore it
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSpaceArchiveState, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Workspace archived
     * 401: Authentication required
     * 403: Only the owner (or the instance administrator for governed workspaces) may archive
     * 404: Workspace not found
     * 409: Workspace already archived or changed concurrently
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/archive')]
    public function archive(int $spaceId): JSONResponse {
        return $this->respond(fn() => $this->spaces->archive($spaceId));
    }

    /**
     * Restore an archived workspace
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSpaceArchiveState, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Workspace restored
     * 401: Authentication required
     * 403: Only the owner (or the instance administrator for governed workspaces) may restore
     * 404: Workspace not found
     * 409: Workspace is not archived or changed concurrently
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/restore')]
    public function restore(int $spaceId): JSONResponse {
        return $this->respond(fn() => $this->spaces->restore($spaceId));
    }

    /**
     * List the members of a workspace with the current grant revision
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSpaceMemberList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Members, grant revision (null when none) and whether the caller may manage members
     * 401: Authentication required
     * 403: Manager role or capability roles.read required
     * 404: Workspace not found
     * 409: Grants changed while reading; retry
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/members')]
    public function members(int $spaceId): JSONResponse {
        return $this->respond(fn() => $this->spaces->membersWithRevision($spaceId));
    }

    /**
     * Grant a role to a user in a workspace
     *
     * @param int $spaceId Workspace identifier
     * @param string $uid User identifier
     * @param string $role Granted role
     * @param int $expectedRevision Grant revision the caller has seen, -1 when not supplied
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceOk, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_PRECONDITION_REQUIRED, LibreFinanceError, array{}>
     *
     * 200: Role granted
     * 401: Authentication required
     * 403: Manager role required, governance forbids the grant or self promotion
     * 404: Workspace or user not found
     * 409: Grant revision conflict
     * 422: Invalid role or revision
     * 428: A grant revision is required
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/members')]
    public function share(int $spaceId, string $uid, string $role = 'viewer',
        int $expectedRevision = -1): JSONResponse {
        return $this->respond(function () use ($spaceId, $uid, $role, $expectedRevision): array {
            $this->spaces->shareUser($spaceId, $uid, $role, $expectedRevision);
            return ['ok' => true];
        });
    }

    /**
     * List the group grants of a workspace
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSpaceGroupGrantList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Group grants (always empty for SaaS workspaces)
     * 401: Authentication required
     * 403: Manager role or capability roles.read required
     * 404: Workspace not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/groups')]
    public function groups(int $spaceId): JSONResponse {
        return $this->respond(fn() => ['groups' => $this->spaces->groupGrants($spaceId)]);
    }

    /**
     * Grant a role to a Nextcloud group in a workspace
     *
     * @param int $spaceId Workspace identifier
     * @param string $gid Nextcloud group identifier
     * @param string $role Granted role
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceOk, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Group role granted
     * 401: Authentication required
     * 403: Manager role required or governance forbids the grant
     * 404: Workspace or group not found
     * 422: Invalid role
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/groups')]
    public function shareGroup(int $spaceId, string $gid, string $role = 'viewer'): JSONResponse {
        return $this->respond(function () use ($spaceId, $gid, $role): array {
            $this->spaces->shareGroup($spaceId, $gid, $role);
            return ['ok' => true];
        });
    }

    /**
     * Revoke the role of a user in a workspace
     *
     * @param int $spaceId Workspace identifier
     * @param string $uid User identifier
     * @param int $expectedRevision Grant revision the caller has seen, -1 when not supplied
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceOk, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_PRECONDITION_REQUIRED, LibreFinanceError, array{}>
     *
     * 200: Role revoked
     * 401: Authentication required
     * 403: Manager role required or governance forbids the revocation
     * 404: Workspace, user or membership not found
     * 409: Grant revision conflict
     * 422: Invalid revision
     * 428: A grant revision is required
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/members/{uid}')]
    public function unshare(int $spaceId, string $uid, int $expectedRevision = -1): JSONResponse {
        return $this->respond(function () use ($spaceId, $uid, $expectedRevision): array {
            $this->spaces->revokeUser($spaceId, $uid, $expectedRevision);
            return ['ok' => true];
        });
    }

    /**
     * Revoke the role of a Nextcloud group in a workspace
     *
     * @param int $spaceId Workspace identifier
     * @param string $gid Nextcloud group identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceOk, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Group role revoked
     * 401: Authentication required
     * 403: Manager role required or governance forbids the revocation
     * 404: Workspace or group not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/groups/{gid}')]
    public function unshareGroup(int $spaceId, string $gid): JSONResponse {
        return $this->respond(function () use ($spaceId, $gid): array {
            $this->spaces->revokeGroup($spaceId, $gid);
            return ['ok' => true];
        });
    }
}

