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
 * @psalm-import-type LibreFinanceReconciliationBatchPair from ResponseDefinitions
 * @psalm-import-type LibreFinanceReconciliationBatchResult from ResponseDefinitions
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

    /**
     * Confirm reviewed transaction/journal pairs in a bounded batch with per-pair outcomes
     *
     * Requires bank.reconcile and ledger.post. At most 25 pairs; duplicate
     * transactions or journals are rejected. Pairs are processed in ascending
     * transaction order, each in its own transaction through the single-match
     * path: a failed pair stays unchanged while the others complete. An exact
     * retry reports already_matched_by_this_request without a new claim or
     * audit. Nothing is posted or paid, and no claim is ever released.
     *
     * @param int $spaceId Workspace identifier
     * @param list<LibreFinanceReconciliationBatchPair> $pairs Explicit reviewed pairs (1 to 25)
     * @param int $windowDays Date window in days used to revalidate the unique candidate, 0 to 30
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceReconciliationBatchResult, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Per-pair outcomes in deterministic order
     * 401: Authentication required
     * 403: Permission denied or module disabled
     * 404: Workspace or module not found
     * 422: Empty, oversized, malformed or duplicate batch, or invalid window
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/reconciliation-matches/batch')]
    public function confirmBatch(int $spaceId, array $pairs = [], int $windowDays = 3): JSONResponse {
        try {
            return new JSONResponse($this->service->confirmBatch($spaceId, $pairs, $windowDays));
        } catch (DomainException $exception) {
            $code = $exception->getMessage();
            return new JSONResponse(['error' => $code], match ($code) {
                'space_not_found', 'module_not_found' => 404,
                'permission_denied', 'module_disabled' => 403,
                'authentication_required' => 401,
                default => 422,
            });
        }
    }
}
