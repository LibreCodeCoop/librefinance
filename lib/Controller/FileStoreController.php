<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use DomainException;
use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\FileStoreService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Upload a receipt or supplier document: it is saved in Nextcloud where the workspace's file layout says
 * and linked to its record as evidence.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceStoredFile from ResponseDefinitions
 */
final class FileStoreController extends Controller {
    public function __construct(string $appName, IRequest $request, private FileStoreService $files) {
        parent::__construct($appName, $request);
    }

    /**
     * Save an uploaded file in the layout of its kind and link it to its record
     *
     * Multipart form with the field `file`. The file is written as the caller, in the kind's root folder
     * (the caller must be able to create files there), at the path the kind's template gives for the
     * record; an existing file is never overwritten (a new one gets " (2)", " (3)"...). A receipt belongs
     * to a posted journal with a receipt number (subject movement, journal:<id>); a supplier document to a
     * purchase document (subject document, invoice:<id>).
     *
     * @param int $spaceId Workspace identifier
     * @param string $kind receipt or supplier_document
     * @param string $subjectType movement (receipt) or document (supplier_document)
     * @param string $subjectId journal:<id> or invoice:<id>
     * @param string|null $description Replaces the record's description in the file name (at most 120 characters)
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceStoredFile, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Saved and linked; path is relative to the caller's own files
     * 401: Authentication required
     * 403: Capability evidence.link denied
     * 404: Workspace or record not found
     * 409: No root folder configured or usable by the caller, no receipt number yet, no free file name, or the storage is busy
     * 422: Invalid kind, subject, description, empty or too large file
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/files/{kind}')]
    public function store(int $spaceId, string $kind, string $subjectType = '', string $subjectId = '',
        ?string $description = null): JSONResponse {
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
            return new JSONResponse($this->files->store($spaceId, $kind, $subjectType, $subjectId,
                (string)($upload['name'] ?? ''), $content, $description), Http::STATUS_CREATED);
        } catch (DomainException $e) {
            $code = $e->getMessage();
            $status = match ($code) {
                'authentication_required' => Http::STATUS_UNAUTHORIZED,
                'permission_denied' => Http::STATUS_FORBIDDEN,
                'space_not_found', 'file_subject_not_found', 'file_not_found', 'evidence_not_found' => Http::STATUS_NOT_FOUND,
                'receipt_number_missing', 'file_root_not_configured', 'file_root_unavailable', 'file_path_conflict',
                'file_write_failed',
                'fiscal_period_closed' => Http::STATUS_CONFLICT,
                default => Http::STATUS_UNPROCESSABLE_ENTITY,
            };
            return new JSONResponse(['error' => $code], $status);
        }
    }
}
