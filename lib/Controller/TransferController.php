<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;

use DomainException;
use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\TransferImportService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Source transfer staging is separate from import of bank statement entries.
 * Reconciliation and posting require later explicit verified linkage.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceTransferPreview from ResponseDefinitions
 * @psalm-import-type LibreFinanceTransferApplied from ResponseDefinitions
 * @psalm-import-type LibreFinanceTransferCoverage from ResponseDefinitions
 */
final class TransferController extends Controller {
    public function __construct(string $appName, IRequest $request,
        private TransferImportService $service) {
        parent::__construct($appName, $request);
    }

    /**
     * Preview a source transfer import without writing anything
     *
     * @param int $spaceId Workspace identifier
     * @param string $exportJson Source transfer document
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceTransferPreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Preview with per-record status, conflicts and the hash to confirm
     * 401: Authentication required
     * 403: Capability denied or import module disabled
     * 404: Workspace or module not found
     * 422: Invalid import document
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/transfer-preview')]
    public function preview(int $spaceId, string $exportJson): JSONResponse {
        return $this->respond(fn(): array => $this->service->preview($spaceId, $exportJson));
    }

    /**
     * Apply a previewed transfer import as staged transfers (no statement legs, no ledger postings)
     *
     * @param int $spaceId Workspace identifier
     * @param string $exportJson The same document that was previewed
     * @param string $previewHash previewHash returned by the preview (64 hexadecimal characters)
     * @param bool $confirmed Must be true to import
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceTransferApplied, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Import applied (also when every record was already imported)
     * 401: Authentication required
     * 403: Capability denied or import module disabled
     * 404: Workspace, module or bank account not found
     * 409: Conflicting records, invalid or changed preview hash, or concurrent change
     * 422: Invalid document or missing confirmation
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/transfer-import')]
    public function apply(int $spaceId, string $exportJson, string $previewHash,
        bool $confirmed = false): JSONResponse {
        return $this->respond(fn(): array =>
            $this->service->apply($spaceId, $exportJson, $previewHash, $confirmed));
    }

    /**
     * Report how many source transfers are mapped and present
     *
     * @param int $spaceId Workspace identifier
     * @param string $sourceCompanyId Source company identifier
     * @param string $sourceSystem Source system identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceTransferCoverage, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Coverage counts; completeness flags are never claimed
     * 401: Authentication required
     * 403: Capability denied or import module disabled
     * 404: Workspace or module not found
     * 422: Invalid source system or company identifier
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/transfer-coverage')]
    public function coverage(int $spaceId, string $sourceCompanyId,
        string $sourceSystem = 'generic'): JSONResponse {
        return $this->respond(fn(): array =>
            $this->service->coverage($spaceId, $sourceCompanyId, $sourceSystem));
    }

    private function respond(callable $work): JSONResponse {
        try {
            return new JSONResponse($work(), 200);
        } catch (DomainException $e) {
            $code = $e->getMessage();
            return new JSONResponse(['error' => $code], match ($code) {
                'space_not_found', 'module_not_found', 'bank_account_not_found' => 404,
                'module_disabled', 'permission_denied' => 403,
                'authentication_required' => 401,
                'import_conflict', 'import_preview_changed',
                    'account_reference_busy', 'import_concurrent_change', 'transfer_import_collision' => 409,
                default => 422,
            });
        }
    }
}
