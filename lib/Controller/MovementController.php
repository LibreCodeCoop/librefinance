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
use OCA\LibreFinance\Service\MovementImportService;
use OCA\LibreFinance\Service\MovementReconciliationService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Explicitly scoped historical statement import, without fiscal or ledger writes.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceMovementPreview from ResponseDefinitions
 * @psalm-import-type LibreFinanceMovementApplied from ResponseDefinitions
 * @psalm-import-type LibreFinanceMovementCoverage from ResponseDefinitions
 * @psalm-import-type LibreFinanceMovementReconciliation from ResponseDefinitions
 */
final class MovementController extends Controller {
    public function __construct(string $appName, IRequest $request,
        private MovementImportService $service,
        private MovementReconciliationService $reconciliation) {
        parent::__construct($appName, $request);
    }

    /**
     * Preview a normalized statement-movement import without writing anything
     *
     * @param int $spaceId Workspace identifier
     * @param string $exportJson librefinance.transactions.v1 document, at most 131072 bytes and 100 transactions
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceMovementPreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Preview with per-record status, conflicts and the hash to confirm
     * 401: Authentication required
     * 403: Capability denied or import module disabled
     * 404: Workspace or module not found
     * 422: Invalid import document
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/movement-preview')]
    public function preview(int $spaceId, string $exportJson): JSONResponse {
        return $this->respond(fn(): array => $this->service->preview($spaceId, $exportJson));
    }

    /**
     * Apply a previewed movement import as pending bank entries (never ledger postings)
     *
     * @param int $spaceId Workspace identifier
     * @param string $exportJson The same document that was previewed
     * @param string $previewHash previewHash returned by the preview (64 hexadecimal characters)
     * @param bool $confirmed Must be true to import
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceMovementApplied, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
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
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/movement-import')]
    public function apply(int $spaceId, string $exportJson,
        string $previewHash, bool $confirmed = false): JSONResponse {
        return $this->respond(fn(): array => $this->service->apply(
            $spaceId, $exportJson, $previewHash, $confirmed,
        ));
    }

    /**
     * Report how many source movements are mapped and present
     *
     * @param int $spaceId Workspace identifier
     * @param string $sourceCompanyId Source company identifier
     * @param string $sourceSystem Source system identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceMovementCoverage, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Coverage counts; completeness flags are never claimed
     * 401: Authentication required
     * 403: Capability denied or import module disabled
     * 404: Workspace or module not found
     * 422: Invalid source system or company identifier
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/movement-coverage')]
    public function coverage(int $spaceId, string $sourceCompanyId,
        string $sourceSystem = 'generic'): JSONResponse {
        return $this->respond(fn(): array => $this->service->coverage(
            $spaceId, $sourceCompanyId, $sourceSystem,
        ));
    }

    /**
     * Arithmetic of imported statements per source account (not a certified reconciliation)
     *
     * @param int $spaceId Workspace identifier
     * @param string $sourceCompanyId Source company identifier
     * @param string $sourceSystem Source system identifier
     * @param int $afterId Cursor: only mappings with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceMovementReconciliation, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of account reconciliation figures
     * 401: Authentication required
     * 403: Capability imports.read or bank.manage denied, or module disabled
     * 404: Workspace or module not found
     * 422: Invalid source or cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/movement-reconciliation')]
    public function reconciliation(int $spaceId, string $sourceCompanyId,
        string $sourceSystem = 'generic', int $afterId = 0): JSONResponse {
        return $this->respond(fn(): array => $this->reconciliation->list(
            $spaceId, $sourceCompanyId, $sourceSystem, $afterId,
        ));
    }

    private function respond(callable $work): JSONResponse {
        try {
            return new JSONResponse($work(), 200);
        } catch (DomainException $error) {
            $code = $error->getMessage();
            return new JSONResponse(['error' => $code], match ($code) {
                'space_not_found', 'module_not_found', 'bank_account_not_found' => 404,
                'module_disabled', 'permission_denied' => 403,
                'authentication_required' => 401,
                'import_conflict', 'import_preview_changed',
                    'account_reference_busy', 'import_concurrent_change', 'import_bank_entry_collision' => 409,
                default => 422,
            });
        }
    }
}
