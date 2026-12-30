<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\SignatureService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Signature requests in LibreSign for the files of a record.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceSignatures from ResponseDefinitions
 */
final class SignatureController extends ApiController {
    public function __construct(string $appName, IRequest $request, private SignatureService $signatures) {
        parent::__construct($appName, $request);
    }

    /**
     * List the signature requests of the files linked to one record
     *
     * @param int $spaceId Workspace identifier
     * @param string $subjectType Type of the record, as in the evidence list
     * @param string $subjectId Identifier of the record, as in the evidence list
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSignatures, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Requests of the files that the caller can open, and whether the caller can use LibreSign. The status is only in LibreSign
     * 401: Authentication required
     * 403: Role without access to the files of records
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/signatures')]
    public function index(int $spaceId, string $subjectType, string $subjectId): JSONResponse {
        return $this->respond(fn(): array => $this->signatures->list($spaceId, $subjectType, $subjectId));
    }

    /**
     * Reserve a linked file before asking LibreSign for a signature
     *
     * @param int $spaceId Workspace identifier
     * @param string $evidenceId Linked file
     * @return JSONResponse<Http::STATUS_OK, array{id: int}, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Reserved; the same caller gets the same reservation until LibreSign answers
     * 401: Authentication required
     * 403: Role without access to the files of records
     * 404: Workspace or file not found
     * 409: The file changed, cannot be opened or already has a request
     * 422: LibreSign is not available to the caller
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/signatures')]
    public function create(int $spaceId, string $evidenceId): JSONResponse {
        return $this->respond(fn(): array => $this->signatures->start($spaceId, $evidenceId));
    }

    /**
     * Keep the number that LibreSign gave to a request
     *
     * @param int $spaceId Workspace identifier
     * @param int $id Reservation
     * @param int $requestId Identifier of the file in LibreSign
     * @return JSONResponse<Http::STATUS_OK, array{id: int}, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Saved
     * 401: Authentication required
     * 403: Role without access to the files of records
     * 404: Workspace or reservation of the caller not found
     * 422: Invalid number
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/signatures/{id}')]
    public function update(int $spaceId, int $id, int $requestId): JSONResponse {
        return $this->respond(fn(): array => $this->signatures->finish($spaceId, $id, $requestId));
    }

    /**
     * Forget a signature request; nothing changes in LibreSign
     *
     * @param int $spaceId Workspace identifier
     * @param int $id Reservation or request
     * @return JSONResponse<Http::STATUS_OK, array{id: int}, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Forgotten
     * 401: Authentication required
     * 403: Role without access to the files of records
     * 404: Workspace or request not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/signatures/{id}')]
    public function destroy(int $spaceId, int $id): JSONResponse {
        return $this->respond(fn(): array => $this->signatures->forget($spaceId, $id));
    }
}
