<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\PortalService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use DomainException;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use Psr\Log\LoggerInterface;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * The portal: Nextcloud accounts (guest or regular) that see only the documents of the contact they were
 * granted. A grant is not a workspace membership and opens no other endpoint.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinancePortalGrants from ResponseDefinitions
 * @psalm-import-type LibreFinancePortalAccessList from ResponseDefinitions
 * @psalm-import-type LibreFinancePortalDocuments from ResponseDefinitions
 * @psalm-import-type LibreFinanceDashboardLayout from ResponseDefinitions
 * @psalm-import-type LibreFinancePortalFiles from ResponseDefinitions
 * @psalm-import-type LibreFinancePortalUploaded from ResponseDefinitions
 * @psalm-import-type LibreFinancePortalUploads from ResponseDefinitions
 */
final class PortalController extends ApiController {
    public function __construct(string $appName, IRequest $request, private PortalService $portal,
        private LoggerInterface $logger) {
        parent::__construct($appName, $request);
    }

    /**
     * List the portal grants of a workspace
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePortalGrants, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Grants, by contact
     * 401: Authentication required
     * 403: Capability contacts.manage denied
     * 404: Workspace not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/portal-grants')]
    public function index(int $spaceId): JSONResponse {
        return $this->respond(fn() => $this->portal->grants($spaceId));
    }

    /**
     * Grant a Nextcloud account the portal view of one contact
     *
     * The account (guest or regular) then sees, in the portal, only that contact's documents. Granting the
     * same account and contact again changes nothing.
     *
     * @param int $spaceId Workspace identifier
     * @param string $uid Nextcloud account identifier
     * @param int $contactId Active contact of the workspace
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinancePortalGrants, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Granted; every grant of the workspace is returned
     * 401: Authentication required
     * 403: Capability contacts.manage denied
     * 404: Workspace, account or active contact not found
     * 409: portal_unavailable: the workspace is bound to a SaaS environment, whose outside recipients use invitations
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/portal-grants')]
    public function create(int $spaceId, string $uid, int $contactId): JSONResponse {
        return $this->respond(fn() => $this->portal->grant($spaceId, $uid, $contactId), Http::STATUS_CREATED);
    }

    /**
     * Revoke a portal grant
     *
     * @param int $spaceId Workspace identifier
     * @param int $grantId Grant identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePortalGrants, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Revoked; the remaining grants are returned
     * 401: Authentication required
     * 403: Capability contacts.manage denied
     * 404: Workspace or grant not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/portal-grants/{grantId}')]
    public function destroy(int $spaceId, int $grantId): JSONResponse {
        return $this->respond(fn() => $this->portal->revoke($spaceId, $grantId));
    }

    /**
     * List the caller's own portal access
     *
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePortalAccessList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Workspaces and contacts the caller may see in the portal
     * 401: Authentication required
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/portal')]
    public function mine(): JSONResponse {
        return $this->respond(fn() => $this->portal->mine());
    }

    /**
     * List the documents of a contact the caller was granted
     *
     * Sales invoices and bills of that contact, newest first, without drafts or archived history.
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Granted contact
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePortalDocuments, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The contact's documents
     * 401: Authentication required
     * 404: No grant of the caller for this contact
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/portal/spaces/{spaceId}/contacts/{contactId}/documents')]
    public function documents(int $spaceId, int $contactId): JSONResponse {
        return $this->respond(fn() => $this->portal->documents($spaceId, $contactId));
    }

    /**
     * Read the portal widget set of a workspace where the caller has portal access
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceDashboardLayout, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Portal widgets in display order
     * 401: Authentication required
     * 404: No portal access of the caller in this workspace
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/portal/spaces/{spaceId}/layout')]
    public function layout(int $spaceId): JSONResponse {
        return $this->respond(fn() => $this->portal->layout($spaceId));
    }

    /**
     * List the files of a document of a contact the caller was granted
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Granted contact
     * @param int $documentId Document of that contact
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePortalFiles, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The document's files; downloadable is false until the administrator configures the file reader
     * 401: Authentication required
     * 404: No grant of the caller for this contact, or no such document of the contact
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/portal/spaces/{spaceId}/contacts/{contactId}/documents/{documentId}/files')]
    public function files(int $spaceId, int $contactId, int $documentId): JSONResponse {
        return $this->respond(fn() => $this->portal->files($spaceId, $contactId, $documentId));
    }

    /**
     * Download a file of a document of a contact the caller was granted
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Granted contact
     * @param int $documentId Document of that contact
     * @param string $evidenceId Evidence identifier of the file
     * @return DataDownloadResponse<Http::STATUS_OK, 'application/octet-stream', array{Cache-Control: string, Content-Disposition: string, X-Content-Type-Options: string}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Original bytes (Cache-Control private, no-store; X-Content-Type-Options nosniff)
     * 401: Authentication required
     * 404: No grant, no such document of the contact, or no such file
     * 409: File reader not configured, or file unavailable (changed, deleted, revoked or hash mismatch)
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/portal/spaces/{spaceId}/contacts/{contactId}/documents/{documentId}/files/{evidenceId}')]
    public function download(int $spaceId, int $contactId, int $documentId, string $evidenceId): Response {
        try {
            $result = $this->portal->download($spaceId, $contactId, $documentId, $evidenceId);
        } catch (DomainException $e) {
            // Evidence codes keep the meaning they have on the member download route.
            return match ($e->getMessage()) {
                'evidence_not_found' => new JSONResponse(['error' => 'evidence_not_found'], Http::STATUS_NOT_FOUND),
                'evidence_unavailable' => new JSONResponse(['error' => 'evidence_unavailable'], Http::STATUS_CONFLICT),
                default => $this->respond(static fn() => throw $e),
            };
        }
        $response = new DataDownloadResponse($result['content'], $result['name'], 'application/octet-stream');
        $response->addHeader('Cache-Control', 'private, no-store');
        $response->addHeader('X-Content-Type-Options', 'nosniff');
        return $response;
    }

    /**
     * Download the PDF of a sales invoice of a contact the caller was granted
     *
     * The latest version the finance team made. A cancelled invoice only offers a version marked as cancelled.
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Granted contact
     * @param int $documentId Sales invoice of that contact
     * @return DataDownloadResponse<Http::STATUS_OK, 'application/pdf', array{Cache-Control: string, Content-Disposition: string, X-Content-Type-Options: string}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The PDF (Cache-Control private, no-store; X-Content-Type-Options nosniff)
     * 401: Authentication required
     * 404: No grant, no such document of the contact, or no PDF made yet
     * 409: The stored file is unavailable
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/portal/spaces/{spaceId}/contacts/{contactId}/documents/{documentId}/pdf')]
    public function pdf(int $spaceId, int $contactId, int $documentId): Response {
        try {
            $result = $this->portal->pdf($spaceId, $contactId, $documentId);
        } catch (DomainException $e) {
            return $this->respond(static fn() => throw $e);
        }
        $response = new DataDownloadResponse($result['content'], $result['name'], 'application/pdf');
        $response->addHeader('Cache-Control', 'private, no-store');
        $response->addHeader('X-Content-Type-Options', 'nosniff');
        return $response;
    }

    /**
     * Send a file for a document of a contact the caller was granted
     *
     * Multipart form with the field `file` (pdf, png, jpg, jpeg, webp or xml). The file is written by the
     * technical identity at the portal_upload layout path, linked to the document and waits for the finance
     * team's review.
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Granted contact
     * @param int $documentId Document of that contact
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinancePortalUploaded, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Saved, linked and waiting for review
     * 401: Authentication required
     * 404: No grant of the caller for this contact, or no such document of the contact
     * 409: Cancelled document, too many files waiting for review, file reader or folder not configured or not writable, no free file name, or the storage is busy
     * 422: Missing, empty, too large file, or a file type that is not accepted
     *
     * Any other failure while writing or linking the file answers 409 file_write_failed; more than 30 files an
     * hour per account are refused by Nextcloud's rate limit (429).
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[UserRateLimit(limit: 30, period: 3600)]
    #[FrontpageRoute(verb: 'POST', url: '/api/portal/spaces/{spaceId}/contacts/{contactId}/documents/{documentId}/files')]
    public function upload(int $spaceId, int $contactId, int $documentId): JSONResponse {
        try {
            $upload = $this->request->getUploadedFile('file');
            if (!is_array($upload) || is_array($upload['tmp_name'] ?? null)
                || (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
                || !is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])) {
                $tooLarge = is_array($upload) && in_array((int)($upload['error'] ?? 0), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
                throw new DomainException($tooLarge ? 'evidence_too_large' : 'file_required');
            }
            $content = file_get_contents($upload['tmp_name']);
            if ($content === false) {
                throw new DomainException('file_required');
            }
            return new JSONResponse($this->portal->upload($spaceId, $contactId, $documentId,
                (string)($upload['name'] ?? ''), $content), Http::STATUS_CREATED);
        } catch (DomainException $e) {
            $code = $e->getMessage();
            // The document left the portal while the file was being written.
            if ($code === 'file_subject_not_found') {
                $code = 'portal_document_not_found';
            }
            // Only the codes a portal account can act on leave as they are; anything else is a failed write.
            if (!in_array($code, ['authentication_required', 'portal_grant_not_found', 'portal_document_not_found',
                'portal_document_closed', 'portal_upload_limit', 'portal_files_unavailable', 'file_root_not_configured',
                'file_root_unavailable', 'file_path_conflict', 'file_required', 'file_empty', 'invalid_file_type',
                'evidence_too_large'], true)) {
                $this->logger->warning('Portal upload failed: ' . $code, ['app' => 'librefinance']);
                $code = 'file_write_failed';
            }
            $status = match ($code) {
                'authentication_required' => Http::STATUS_UNAUTHORIZED,
                'portal_grant_not_found', 'portal_document_not_found' => Http::STATUS_NOT_FOUND,
                'file_required', 'file_empty', 'invalid_file_type', 'evidence_too_large' => Http::STATUS_UNPROCESSABLE_ENTITY,
                default => Http::STATUS_CONFLICT,
            };
            // Folder problems are the finance team's to fix: the portal account learns only that sending failed.
            if (in_array($code, ['file_root_not_configured', 'file_root_unavailable'], true)) {
                $code = 'portal_files_unavailable';
            }
            return new JSONResponse(['error' => $code], $status);
        } catch (\Throwable $e) {
            $this->logger->error('Portal upload failed', ['app' => 'librefinance', 'exception' => $e]);
            return new JSONResponse(['error' => 'file_write_failed'], Http::STATUS_CONFLICT);
        }
    }

    /**
     * List the files sent through the portal
     *
     * @param int $spaceId Workspace identifier
     * @param string|null $status pending, accepted or rejected; all when omitted
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePortalUploads, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Newest first, at most 200
     * 401: Authentication required
     * 403: Capability evidence.read denied
     * 404: Workspace not found
     * 422: Invalid status
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/portal-uploads')]
    public function uploads(int $spaceId, ?string $status = null): JSONResponse {
        return $this->respond(fn() => $this->portal->uploads($spaceId, $status));
    }

    /**
     * Accept or reject a file sent through the portal
     *
     * Rejecting revokes the file's link to the document; the file stays in the folder.
     *
     * @param int $spaceId Workspace identifier
     * @param int $uploadId Sent file
     * @param string $decision accept or reject
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePortalUploads, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Decided; the updated list
     * 401: Authentication required
     * 403: Capability evidence.revoke denied
     * 404: Workspace or sent file not found
     * 409: Already decided
     * 422: Invalid decision
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/portal-uploads/{uploadId}/review')]
    public function review(int $spaceId, int $uploadId, string $decision = ''): JSONResponse {
        return $this->respond(fn() => $this->portal->review($spaceId, $uploadId, $decision));
    }
}
