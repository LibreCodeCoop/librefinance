<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\FiscalDocumentService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Read-only fiscal documents (for example NFS-e) that installed apps provide,
 * for reports and statutory accounting. Needs reports.read.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceFiscalDocumentSourceList from ResponseDefinitions
 * @psalm-import-type LibreFinanceFiscalDocumentPage from ResponseDefinitions
 */
final class FiscalDocumentController extends ApiController {
    private const STATUS = [
        'fiscal_source_not_found' => 404,
        'fiscal_source_invalid' => 502,
        'fiscal_source_unavailable' => 503,
    ];

    public function __construct(string $appName, IRequest $request, private FiscalDocumentService $documents) {
        parent::__construct($appName, $request);
    }

    private function run(callable $callback): JSONResponse {
        $response = $this->respond($callback);
        $data = $response->getData();
        if ($response->getStatus() === 422 && is_array($data) && isset(self::STATUS[(string)($data['error'] ?? '')])) {
            return new JSONResponse($data, self::STATUS[(string)$data['error']]);
        }
        return $response;
    }

    /**
     * List the installed fiscal document sources
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceFiscalDocumentSourceList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Sources sorted by identifier (empty when no app provides one)
     * 401: Authentication required
     * 403: Capability reports.read denied
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/fiscal-document-sources')]
    public function sources(int $spaceId): JSONResponse {
        return $this->run(fn () => ['sources' => $this->documents->sources($spaceId)]);
    }

    /**
     * List the fiscal documents of a source by competence date
     *
     * @param int $spaceId Workspace identifier
     * @param string $source Source identifier
     * @param string $from First competence day (Y-m-d, inclusive)
     * @param string $to Last competence day (Y-m-d, inclusive; at most 366 days after from)
     * @param string $afterKey Cursor: only documents with a greater key (empty for the first page)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceFiscalDocumentPage, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_BAD_GATEWAY|Http::STATUS_SERVICE_UNAVAILABLE, LibreFinanceError, array{}>
     *
     * 200: Page of up to 200 documents ordered by key
     * 401: Authentication required
     * 403: Capability reports.read denied
     * 404: Workspace or source not found
     * 422: Invalid dates, range or cursor
     * 502: The source returned an invalid page
     * 503: The source failed
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/fiscal-documents')]
    public function index(int $spaceId, string $source = '', string $from = '', string $to = '', string $afterKey = ''): JSONResponse {
        return $this->run(fn () => $this->documents->documents($spaceId, $source, $from, $to, $afterKey));
    }
}
