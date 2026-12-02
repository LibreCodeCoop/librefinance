<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\SaasExternalInvitationService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvitation from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvitationList from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvitationHistory from ResponseDefinitions
 */
final class SaasExternalInvitationController extends ApiController {
    public function __construct(string $appName, IRequest $request,
        private SaasExternalInvitationService $invitations) {
        parent::__construct($appName, $request);
    }

    /**
     * List the caller's unexpired invitations
     *
     * @param int $afterId Cursor: only invitations with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvitationList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of up to 50 invitations (invited or accepted)
     * 401: Authentication required
     * 403: Request denied
     * 404: Not found
     * 422: Invalid cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/saas/v1/invitations')]
    public function inbox(int $afterId = 0): JSONResponse {
        return $this->respond(fn(): array => $this->invitations->listForRecipient($afterId));
    }

    /**
     * List the external invitations of a workspace (capability roles.manage)
     *
     * @param int $spaceId Workspace identifier
     * @param int $afterId Cursor: only invitations with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvitationList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of up to 50 invitations
     * 401: Authentication required
     * 403: Capability roles.manage denied
     * 404: Workspace not found
     * 422: Invalid cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/saas/v1/workspaces/{spaceId}/invitations')]
    public function index(int $spaceId, int $afterId = 0): JSONResponse {
        return $this->respond(fn(): array => $this->invitations->listForOwner($spaceId, $afterId));
    }

    /**
     * Invite an external viewer or auditor to a workspace (capability roles.manage)
     *
     * @param int $spaceId Workspace identifier
     * @param string $recipientUid User identifier of the recipient
     * @param string $role Granted role: viewer or auditor
     * @param int $expiresAt Expiry as a Unix timestamp within the allowed lifetime
     * @param int $expectedRevision Revision of the previous invitation to this recipient, 0 for a first invitation
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceInvitation, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Invitation created or re-issued
     * 401: Authentication required
     * 403: Capability roles.manage denied, policy forbids it, or the recipient is the caller or a group member
     * 404: Workspace or recipient not found
     * 409: Revision conflict or an active invitation exists
     * 422: Invalid role, expiry or revision
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/saas/v1/workspaces/{spaceId}/invitations')]
    public function create(int $spaceId, string $recipientUid, string $role,
        int $expiresAt, int $expectedRevision = 0): JSONResponse {
        return $this->respond(fn(): array => $this->invitations->create(
            $spaceId, $recipientUid, $role, $expiresAt, $expectedRevision), 201);
    }

    /**
     * Accept an invitation addressed to the caller
     *
     * @param int $spaceId Workspace identifier
     * @param int $invitationId Invitation identifier
     * @param int $expectedRevision Revision the caller has seen
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvitation, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Invitation accepted
     * 401: Authentication required
     * 403: Request denied or policy forbids external sharing
     * 404: Workspace or invitation not found
     * 409: Revision conflict, or the invitation expired
     * 422: Invalid revision
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/saas/v1/workspaces/{spaceId}/invitations/{invitationId}/accept')]
    public function accept(int $spaceId, int $invitationId, int $expectedRevision): JSONResponse {
        return $this->respond(fn(): array => $this->invitations->accept(
            $spaceId, $invitationId, $expectedRevision));
    }

    /**
     * Revoke an invitation (capability roles.manage)
     *
     * @param int $spaceId Workspace identifier
     * @param int $invitationId Invitation identifier
     * @param int $expectedRevision Revision the caller has seen
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvitation, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Invitation revoked
     * 401: Authentication required
     * 403: Capability roles.manage denied
     * 404: Workspace or invitation not found
     * 409: Revision conflict
     * 422: Invalid revision
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/saas/v1/workspaces/{spaceId}/invitations/{invitationId}')]
    public function revoke(int $spaceId, int $invitationId, int $expectedRevision): JSONResponse {
        return $this->respond(fn(): array => $this->invitations->revoke(
            $spaceId, $invitationId, $expectedRevision));
    }

    /**
     * Read the invitation audit trail of a workspace (capability roles.manage)
     *
     * @param int $spaceId Workspace identifier
     * @param int $afterId Cursor: only events with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvitationHistory, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of up to 50 events, oldest first
     * 401: Authentication required
     * 403: Capability roles.manage denied
     * 404: Workspace not found
     * 422: Invalid cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/saas/v1/workspaces/{spaceId}/invitations/history')]
    public function history(int $spaceId, int $afterId = 0): JSONResponse {
        return $this->respond(fn(): array => $this->invitations->auditTrail($spaceId, $afterId));
    }
}
