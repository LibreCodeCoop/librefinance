<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use DomainException;
use OCA\LibreFinance\Domain\Banking\ReconciliationCandidateService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceReconciliationCandidatePage from ResponseDefinitions
 */
final class ReconciliationController extends Controller {
    public function __construct(string $appName, IRequest $request, private ReconciliationCandidateService $service) {
        parent::__construct($appName, $request);
    }

    /**
     * Suggest posted journals that could reconcile a pending bank transaction (advisory, read-only)
     *
     * @param int $spaceId Workspace identifier
     * @param int $transactionId Pending bank transaction identifier
     * @param int $windowDays Date window in days around the booking date, 0 to 30; invalid windows return 422
     * @param int $afterId Non-negative journal identifier cursor; invalid cursors return 422
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceReconciliationCandidatePage, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Candidate page with evidence and classification
     * 401: Authentication required
     * 403: Permission denied or module disabled
     * 404: Workspace, module, bank account or bank transaction not found
     * 409: Transaction already matched or evidence changed during the lookup
     * 422: Invalid window, cursor or stored date
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/transactions/{transactionId}/reconciliation-candidates')]
    public function candidates(int $spaceId, int $transactionId, int $windowDays = 3, int $afterId = 0): JSONResponse {
        try {
            return new JSONResponse($this->service->candidates($spaceId, $transactionId, $windowDays, $afterId));
        } catch (DomainException $exception) {
            $code = $exception->getMessage();
            return new JSONResponse(['error' => $code], match ($code) {
                'space_not_found', 'module_not_found', 'bank_account_not_found', 'bank_transaction_not_found' => 404,
                'permission_denied', 'module_disabled' => 403,
                'bank_transaction_matched', 'reconciliation_evidence_changed' => 409,
                'authentication_required' => 401,
                default => 422,
            });
        }
    }
}
