<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;

use DomainException;
use OCA\LibreFinance\Service\ImportService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceImportApplied from ResponseDefinitions
 * @psalm-import-type LibreFinanceImportCoverage from ResponseDefinitions
 * @psalm-import-type LibreFinanceImportMappingPlan from ResponseDefinitions
 * @psalm-import-type LibreFinanceImportPreview from ResponseDefinitions
 * @psalm-import-type LibreFinanceImportReport from ResponseDefinitions
 * @psalm-import-type LibreFinanceImportSourceAccountList from ResponseDefinitions
 */
final class ImportController extends Controller {
    public function __construct(string $appName, IRequest $request,
        private ImportService $service) {
        parent::__construct($appName, $request);
    }

    /**
     * List read-only source bank-account snapshots (numbers masked, no postings)
     *
     * @param int $spaceId Workspace identifier
     * @param string $sourceCompanyId Identifier of the source company
     * @param string $sourceSystem Identifier of the source system
     * @param int $afterId Cursor: only mappings with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceImportSourceAccountList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of up to 50 source account snapshots
     * 401: Authentication required
     * 403: Capability imports.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid source or cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/source-accounts')]
    public function accounts(int $spaceId, string $sourceCompanyId,
        string $sourceSystem = 'generic', int $afterId = 0): JSONResponse {
        return $this->respond(fn(): array =>
            $this->service->accountSnapshots($spaceId, $sourceCompanyId,
                $sourceSystem, $afterId));
    }

    /**
     * Count durable source mappings (read-only, never proves source completeness)
     *
     * @param int $spaceId Workspace identifier
     * @param string $sourceCompanyId Identifier of the source company
     * @param string $sourceSystem Identifier of the source system
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceImportCoverage, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Mapping counts per record kind
     * 401: Authentication required
     * 403: Capability imports.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid source
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/coverage')]
    public function coverage(int $spaceId, string $sourceCompanyId,
        string $sourceSystem = 'generic'): JSONResponse {
        return $this->respond(fn(): array =>
            $this->service->coverage($spaceId, $sourceCompanyId, $sourceSystem));
    }

    /**
     * Dry-run a source export import (never mutates the database or retains data)
     *
     * @param int $spaceId Workspace identifier
     * @param string $exportJson Source export document as JSON text
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceImportPreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Classification of every record and the preview hash
     * 401: Authentication required
     * 403: Capability imports.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid export document
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/preview')]
    public function preview(int $spaceId, string $exportJson): JSONResponse {
        return $this->respond(function () use ($spaceId, $exportJson): array {
            $result = $this->service->preview($spaceId, $exportJson);
            unset($result['_account_map']);
            return $result;
        });
    }

    /**
     * Build a read-only destination mapping plan for supported catalog records (writes nothing)
     *
     * @param int $spaceId Workspace identifier
     * @param string $exportJson Source export document as JSON text
     * @param string $cutoff Optional UTC cutoff date (YYYY-MM-DD)
     * @param int $destinationCompanyId Optional destination company in the workspace (0 for none)
     * @param string $sourceHash Optional expected source content hash
     * @param string $mappingRevision Optional expected destination mapping revision
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceImportMappingPlan, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Mapping state of every source record
     * 401: Authentication required
     * 403: Capability imports.read denied or module disabled
     * 404: Workspace, module or destination company not found
     * 409: Source content or destination mapping changed since the expected value
     * 422: Invalid export document, cutoff or binding
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/mapping-plan')]
    public function plan(int $spaceId, string $exportJson, string $cutoff = '',
        int $destinationCompanyId = 0, string $sourceHash = '',
        string $mappingRevision = ''): JSONResponse {
        return $this->respond(fn(): array => $this->service->mappingPlan($spaceId,
            $exportJson, $cutoff, $destinationCompanyId, $sourceHash, $mappingRevision));
    }

    /**
     * Apply a source export import (requires a matching preview hash and confirmation)
     *
     * @param int $spaceId Workspace identifier
     * @param string $exportJson Source export document as JSON text
     * @param string $previewHash SHA-256 hash returned by the preview
     * @param bool $confirmed Deliberate confirmation, must be true
     * @param string $planHash Optional exact mapping plan hash; enables the bounded, plan-bound batch mode
     * @param int $destinationCompanyId Optional destination company bound by the plan (0 for none)
     * @param string $cutoff Optional UTC cutoff date bound by the plan (YYYY-MM-DD)
     * @param int $limit Optional batch size from 1 to 100 (0 selects the default of 25)
     * @param int $offset Zero-based position in the deterministic apply order to resume from
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceImportApplied, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Counts, per-item results and the next offset
     * 401: Authentication required
     * 403: Capability imports.apply denied or module disabled
     * 404: Workspace, module or destination company not found
     * 409: Import conflict, changed preview, stale mapping or concurrent change
     * 422: Missing confirmation, invalid export document or invalid plan binding
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/import')]
    public function apply(int $spaceId, string $exportJson,
        string $previewHash, bool $confirmed = false, string $planHash = '',
        int $destinationCompanyId = 0, string $cutoff = '', int $limit = 0,
        int $offset = 0): JSONResponse {
        return $this->respond(fn(): array =>
            $this->service->apply($spaceId, $exportJson, $previewHash, $confirmed,
                $planHash, $destinationCompanyId, $cutoff, $limit, $offset));
    }

    /**
     * Report verified source-to-destination identities and relations (read-only)
     *
     * @param int $spaceId Workspace identifier
     * @param string $sourceCompanyId Identifier of the source company
     * @param string $sourceSystem Identifier of the source system
     * @param int $afterId Cursor: only mappings with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceImportReport, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of up to 100 verified identities and the unresolved resources
     * 401: Authentication required
     * 403: Capability imports.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid source or cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/import-report')]
    public function report(int $spaceId, string $sourceCompanyId,
        string $sourceSystem = 'generic', int $afterId = 0): JSONResponse {
        return $this->respond(fn(): array => $this->service->importReport($spaceId,
            $sourceCompanyId, $sourceSystem, $afterId));
    }

    private function respond(callable $work): JSONResponse {
        try {
            return new JSONResponse($work(), 200);
        } catch (DomainException $e) {
            $name = $e->getMessage();
            return new JSONResponse(['error' => $name], match ($name) {
                'space_not_found', 'module_not_found',
                    'destination_company_not_found' => 404,
                'module_disabled', 'permission_denied' => 403,
                'authentication_required' => 401,
                'import_conflict', 'import_preview_changed',
                    'account_reference_busy', 'import_concurrent_change', 'category_code_conflict',
                    'company_tax_id_conflict', 'import_mapping_stale' => 409,
                default => 422,
            });
        }
    }
}
