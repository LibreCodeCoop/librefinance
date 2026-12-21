<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use DomainException;
use OCA\LibreFinance\Domain\Banking\PaymentBatchExecutor;
use OCA\LibreFinance\Domain\Banking\PaymentBatchService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Payment batches (lotes de pagamento): prepare, approve and follow outbound
 * payments sent by the background job through a bank connection.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinancePaymentBatchDetail from ResponseDefinitions
 * @psalm-import-type LibreFinancePaymentBatchList from ResponseDefinitions
 * @psalm-import-type LibreFinancePaymentApprovalRule from ResponseDefinitions
 * @psalm-import-type LibreFinancePaymentApprovalRules from ResponseDefinitions
 */
final class PaymentBatchController extends Controller {
    public function __construct(string $appName, IRequest $request, private PaymentBatchService $batches,
        private PaymentBatchExecutor $executor) {
        parent::__construct($appName, $request);
    }

    /**
     * List payment batches, newest first (50 per page)
     *
     * @param int $spaceId Workspace identifier
     * @param string|null $status Only batches in this status
     * @param int $afterId Continue after this batch identifier (from nextAfterId)
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePaymentBatchList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Batches
     * 401: Authentication required
     * 403: Capability payments.prepare denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid status
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/payment-batches')]
    public function index(int $spaceId, ?string $status = null, int $afterId = 0): JSONResponse {
        return $this->respond(fn () => $this->batches->list($spaceId, $status === '' ? null : $status, $afterId));
    }

    /**
     * Create a draft payment batch. Nothing is sent: the batch must be submitted and approved first
     *
     * @param int $spaceId Workspace identifier
     * @param int $connectionId Bank connection whose account pays; its provider must support outbound payments
     * @param string $description Batch description (1-140 characters)
     * @param int $scheduledAt When to pay (UTC Unix seconds); a past moment pays as soon as approved
     * @param list<array{destination: array<string, ?string>, amountCents?: int, description?: string, contactId?: int, destinationRef?: int, payeeTaxId?: string, obligationId?: int, invoiceId?: int, counterAccountId?: int}> $items 1 to 1000 payments. destination is a Pix key (method pix_key, keyType, key) or bank data (method pix_account, ted or internal with ispb, bankCode, branch, account, accountDigit, accountType, holderName, holderTaxId). A payable (obligationId or invoiceId) needs counterAccountId and defaults amountCents to its open amount
     * @param bool $bankScheduling Let the bank hold the payment when the scheduled day is later than today (date only: the time of day is not kept)
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinancePaymentBatchDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_SERVICE_UNAVAILABLE, LibreFinanceError, array{}>
     *
     * 201: Draft batch with its items
     * 401: Authentication required
     * 403: Capability payments.prepare denied or module disabled
     * 404: Workspace, module, connection, payable or contact not found
     * 409: Connection not active, or a payable already in another batch
     * 422: Invalid batch, item, destination or amount, or a method the connection does not offer
     * 503: Provider unavailable
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/payment-batches')]
    public function create(int $spaceId, int $connectionId, string $description, int $scheduledAt, array $items,
        bool $bankScheduling = false): JSONResponse {
        return $this->respond(fn () => $this->batches->create($spaceId, $connectionId, $description, $scheduledAt,
            $bankScheduling, $items), Http::STATUS_CREATED);
    }

    /**
     * Show a payment batch with its items, approvals and the approval rule that applies
     *
     * @param int $spaceId Workspace identifier
     * @param int $batchId Batch identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePaymentBatchDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Batch
     * 401: Authentication required
     * 403: Capability payments.prepare denied or module disabled
     * 404: Workspace, module or batch not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/payment-batches/{batchId}')]
    public function show(int $spaceId, int $batchId): JSONResponse {
        return $this->respond(fn () => $this->batches->show($spaceId, $batchId));
    }

    /**
     * Replace the description, schedule and items of a batch not sent yet; a submitted or approved batch goes back to draft
     *
     * @param int $spaceId Workspace identifier
     * @param int $batchId Batch identifier
     * @param int $expectedVersion Version last read
     * @param string $description Batch description (1-140 characters)
     * @param int $scheduledAt When to pay (UTC Unix seconds)
     * @param list<array{destination: array<string, ?string>, amountCents?: int, description?: string, contactId?: int, destinationRef?: int, payeeTaxId?: string, obligationId?: int, invoiceId?: int, counterAccountId?: int}> $items 1 to 1000 payments (each gets a new request key)
     * @param bool $bankScheduling Let the bank hold the payment on a later day
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePaymentBatchDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_SERVICE_UNAVAILABLE, LibreFinanceError, array{}>
     *
     * 200: Draft batch
     * 401: Authentication required
     * 403: Capability payments.prepare denied or module disabled
     * 404: Workspace, module, batch, payable or contact not found
     * 409: Stale version, batch already executing or finished, connection not active, or a payable in another batch
     * 422: Invalid batch, item, destination or amount
     * 503: Provider unavailable
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/payment-batches/{batchId}')]
    public function update(int $spaceId, int $batchId, int $expectedVersion, string $description, int $scheduledAt,
        array $items, bool $bankScheduling = false): JSONResponse {
        return $this->respond(fn () => $this->batches->update($spaceId, $batchId, $expectedVersion, $description,
            $scheduledAt, $bankScheduling, $items));
    }

    /**
     * Submit a draft for approval: its content hash is frozen and approvers approve exactly that content
     *
     * @param int $spaceId Workspace identifier
     * @param int $batchId Batch identifier
     * @param int $expectedVersion Version last read
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePaymentBatchDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_SERVICE_UNAVAILABLE, LibreFinanceError, array{}>
     *
     * 200: Batch waiting for approval
     * 401: Authentication required
     * 403: Capability payments.prepare denied or module disabled
     * 404: Workspace, module, batch or payable not found
     * 409: Stale version, not a draft, connection not active or a payable in another batch
     * 422: Payable no longer open or amount above it, or an item whose destinationRef names payment details a member sent through the portal that the finance team has not confirmed (payee_destination_unconfirmed)
     * 503: Provider unavailable
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/payment-batches/{batchId}/submit')]
    public function submit(int $spaceId, int $batchId, int $expectedVersion): JSONResponse {
        return $this->respond(fn () => $this->batches->submit($spaceId, $batchId, $expectedVersion));
    }

    /**
     * Approve a submitted batch. When the approval rule is satisfied the batch is approved and is paid at its scheduled time
     *
     * @param int $spaceId Workspace identifier
     * @param int $batchId Batch identifier
     * @param string $contentHash Content hash of the batch the approver reviewed
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePaymentBatchDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Batch with the new approval
     * 401: Authentication required
     * 403: Capability payments.approve denied, module disabled, the preparer may not approve, or the password was not confirmed recently
     * 404: Workspace, module or batch not found
     * 409: Batch changed since it was reviewed, not waiting for approval, or already approved by this user
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[PasswordConfirmationRequired]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/payment-batches/{batchId}/approve')]
    public function approve(int $spaceId, int $batchId, string $contentHash): JSONResponse {
        return $this->respond(fn () => $this->batches->approve($spaceId, $batchId, $contentHash));
    }

    /**
     * Take a submitted or approved batch back to draft; its approvals no longer count
     *
     * @param int $spaceId Workspace identifier
     * @param int $batchId Batch identifier
     * @param int $expectedVersion Version last read
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePaymentBatchDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Draft batch
     * 401: Authentication required
     * 403: Capability payments.prepare denied or module disabled
     * 404: Workspace, module or batch not found
     * 409: Stale version or batch already executing or finished
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/payment-batches/{batchId}/return-to-draft')]
    public function returnToDraft(int $spaceId, int $batchId, int $expectedVersion): JSONResponse {
        return $this->respond(fn () => $this->batches->returnToDraft($spaceId, $batchId, $expectedVersion));
    }

    /**
     * Cancel what was not sent: the whole batch before execution, the pending items while executing
     *
     * @param int $spaceId Workspace identifier
     * @param int $batchId Batch identifier
     * @param int $expectedVersion Version last read
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePaymentBatchDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Batch after cancellation
     * 401: Authentication required
     * 403: Capability payments.prepare denied or module disabled
     * 404: Workspace, module or batch not found
     * 409: Stale version or batch already finished
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/payment-batches/{batchId}/cancel')]
    public function cancel(int $spaceId, int $batchId, int $expectedVersion): JSONResponse {
        return $this->respond(fn () => $this->batches->cancel($spaceId, $batchId, $expectedVersion));
    }

    /**
     * Ask the bank again about every item not final yet and retry missing settlements; never sends a payment
     *
     * @param int $spaceId Workspace identifier
     * @param int $batchId Batch identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePaymentBatchDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Batch with the bank's current states
     * 401: Authentication required
     * 403: Capability payments.prepare denied or module disabled
     * 404: Workspace, module or batch not found
     * 409: Batch being processed right now; try again shortly
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/payment-batches/{batchId}/refresh')]
    public function refresh(int $spaceId, int $batchId): JSONResponse {
        return $this->respond(fn () => $this->executor->refresh($spaceId, $batchId));
    }

    /**
     * Approval rules: the workspace's global rule, the per-connection overrides and the default
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePaymentApprovalRules, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Rules
     * 401: Authentication required
     * 403: Capability payments.prepare denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/payment-approval-rules')]
    public function rules(int $spaceId): JSONResponse {
        return $this->respond(fn () => $this->batches->rules($spaceId));
    }

    /**
     * Set the global approval rule (connectionId 0) or the override of one bank connection
     *
     * @param int $spaceId Workspace identifier
     * @param int $connectionId 0 for the workspace's global rule, otherwise the bank connection
     * @param int $requiredApprovals Approvers needed (1 or 2)
     * @param int|null $twoApprovalsFromCents Batches with at least this total need 2 approvers
     * @param bool $preparerMayApprove Whether the preparer's own approval counts
     * @param list<string> $exemptUserIds Workspace members whose single approval approves a batch, also one they prepared
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePaymentApprovalRule, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Stored rule
     * 401: Authentication required
     * 403: Capability payments.rules.manage denied, module disabled, or the password was not confirmed recently
     * 404: Workspace, module or connection not found
     * 422: Invalid rule or an exempt user who is not a member
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[PasswordConfirmationRequired]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/payment-approval-rules')]
    public function setRule(int $spaceId, int $connectionId, int $requiredApprovals, ?int $twoApprovalsFromCents = null,
        bool $preparerMayApprove = false, array $exemptUserIds = []): JSONResponse {
        return $this->respond(fn () => $this->batches->setRule($spaceId, $connectionId, $requiredApprovals,
            $twoApprovalsFromCents, $preparerMayApprove, $exemptUserIds));
    }

    /**
     * Remove a connection's override (it follows the global rule again) or, with 0, the global rule (the default applies)
     *
     * @param int $spaceId Workspace identifier
     * @param int $connectionId 0 for the global rule, otherwise the bank connection
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePaymentApprovalRules, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Remaining rules
     * 401: Authentication required
     * 403: Capability payments.rules.manage denied, module disabled, or the password was not confirmed recently
     * 404: Workspace or module not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[PasswordConfirmationRequired]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/payment-approval-rules/{connectionId}')]
    public function deleteRule(int $spaceId, int $connectionId): JSONResponse {
        return $this->respond(function () use ($spaceId, $connectionId): array {
            $this->batches->deleteRule($spaceId, $connectionId);
            return $this->batches->rules($spaceId);
        });
    }

    private function respond(callable $operation, int $status = Http::STATUS_OK): JSONResponse {
        try {
            return new JSONResponse($operation(), $status);
        } catch (DomainException $exception) {
            $code = $exception->getMessage();
            return new JSONResponse(['error' => $code], match ($code) {
                'space_not_found', 'module_not_found', 'connection_not_found', 'payment_batch_not_found',
                'payable_not_found', 'contact_not_found', 'payment_account_not_found' => Http::STATUS_NOT_FOUND,
                'permission_denied', 'module_disabled', 'payment_preparer_cannot_approve' => Http::STATUS_FORBIDDEN,
                'authentication_required' => Http::STATUS_UNAUTHORIZED,
                'payment_batch_state_conflict', 'payment_batch_version_conflict', 'payment_batch_changed',
                'payment_already_approved', 'payment_batch_busy', 'payable_in_other_batch',
                'sync_connection_inactive' => Http::STATUS_CONFLICT,
                'payment_provider_unavailable' => Http::STATUS_SERVICE_UNAVAILABLE,
                default => Http::STATUS_UNPROCESSABLE_ENTITY,
            });
        }
    }
}
