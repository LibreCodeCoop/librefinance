<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use DomainException;
use OCA\LibreFinance\Domain\Expenses\ExpenseClaimService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceExpenseItemInput from ResponseDefinitions
 * @psalm-import-type LibreFinanceExpenseClaim from ResponseDefinitions
 * @psalm-import-type LibreFinanceExpenseClaimList from ResponseDefinitions
 */
final class ExpenseClaimController extends ApiController {
    public function __construct(string $appName, IRequest $request, private ExpenseClaimService $claims) {
        parent::__construct($appName, $request);
    }

    /**
     * List expense claims and advances, newest first, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param string $scope mine for the own claims; all requires expenses.read and never shows drafts of other people
     * @param string $status Only this status; empty for all
     * @param int $beforeId Cursor: only claims with a smaller identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceExpenseClaimList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of claims
     * 401: Authentication required
     * 403: Claims of other people denied or module disabled
     * 404: Workspace, module or claim not found
     * 422: Invalid data
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/expense-claims')]
    public function index(int $spaceId, string $scope = 'mine', string $status = '', int $beforeId = 0): JSONResponse {
        return $this->respond(fn(): array => $this->claims->list($spaceId, $scope, $status, $beforeId));
    }

    /**
     * Read one claim
     *
     * @param int $spaceId Workspace identifier
     * @param int $claimId Claim identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceExpenseClaim, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Claim with its items
     * 401: Authentication required
     * 403: Role without expense claims or module disabled
     * 404: Workspace, module or claim not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/expense-claims/{claimId}')]
    public function show(int $spaceId, int $claimId): JSONResponse {
        return $this->respond(fn(): array => $this->claims->get($spaceId, $claimId));
    }

    /**
     * Write a draft of an own expense claim or advance request
     *
     * @param int $spaceId Workspace identifier
     * @param string $kind expense or advance
     * @param string $title What the money was or will be used for
     * @param ?string $notes Free notes
     * @param ?int $advanceId Expense: own approved advance it accounts for
     * @param int $amountMinor Advance: amount asked for; ignored for an expense, whose total is the sum of its items
     * @param list<LibreFinanceExpenseItemInput> $items Expense: 1 to 50 items; an advance has none
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceExpenseClaim, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Draft created
     * 401: Authentication required
     * 403: Capability expenses.submit denied or module disabled
     * 404: Workspace, module or claim not found
     * 409: The claim changed, its status does not allow this, or a receipt or advance is not as expected
     * 422: Invalid data
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/expense-claims')]
    public function create(int $spaceId, string $kind, string $title, ?string $notes = null, ?int $advanceId = null,
        int $amountMinor = 0, array $items = []): JSONResponse {
        return $this->respond(fn(): array => $this->claims->create($spaceId, [
            'kind' => $kind, 'title' => $title, 'notes' => $notes, 'advanceId' => $advanceId, 'amountMinor' => $amountMinor,
            'items' => $items,
        ]), Http::STATUS_CREATED);
    }

    /**
     * Rewrite an own draft; its kind never changes
     *
     * @param int $spaceId Workspace identifier
     * @param int $claimId Claim identifier
     * @param int $expectedVersion Version the change is based on
     * @param string $title What the money was or will be used for
     * @param ?string $notes Free notes
     * @param ?int $advanceId Expense: own approved advance it accounts for
     * @param int $amountMinor Advance: amount asked for; ignored for an expense, whose total is the sum of its items
     * @param list<LibreFinanceExpenseItemInput> $items Expense: 1 to 50 items; an advance has none
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceExpenseClaim, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Draft saved
     * 401: Authentication required
     * 403: Capability expenses.submit denied or module disabled
     * 404: Workspace, module or claim not found
     * 409: The claim changed, its status does not allow this, or a receipt or advance is not as expected
     * 422: Invalid data
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/expense-claims/{claimId}')]
    public function update(int $spaceId, int $claimId, int $expectedVersion, string $title, ?string $notes = null,
        ?int $advanceId = null, int $amountMinor = 0, array $items = []): JSONResponse {
        return $this->respond(fn(): array => $this->claims->update($spaceId, $claimId, $expectedVersion, [
            'title' => $title, 'notes' => $notes, 'advanceId' => $advanceId, 'amountMinor' => $amountMinor, 'items' => $items,
        ]));
    }

    /**
     * Send an own draft for review
     *
     * @param int $spaceId Workspace identifier
     * @param int $claimId Claim identifier
     * @param int $expectedVersion Version the change is based on
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceExpenseClaim, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Claim waiting for review
     * 401: Authentication required
     * 403: Capability expenses.submit denied or module disabled
     * 404: Workspace, module or claim not found
     * 409: The claim changed, its status does not allow this, or a receipt or advance is not as expected
     * 422: Invalid data
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/expense-claims/{claimId}/submit')]
    public function submit(int $spaceId, int $claimId, int $expectedVersion): JSONResponse {
        return $this->respond(fn(): array => $this->claims->submit($spaceId, $claimId, $expectedVersion));
    }

    /**
     * Take back an own claim nobody decided yet
     *
     * @param int $spaceId Workspace identifier
     * @param int $claimId Claim identifier
     * @param int $expectedVersion Version the change is based on
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceExpenseClaim, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: Claim is a draft again
     * 401: Authentication required
     * 403: Capability expenses.submit denied or module disabled
     * 404: Workspace, module or claim not found
     * 409: The claim changed, its status does not allow this, or a receipt or advance is not as expected
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/expense-claims/{claimId}/withdraw')]
    public function withdraw(int $spaceId, int $claimId, int $expectedVersion): JSONResponse {
        return $this->respond(fn(): array => $this->claims->withdraw($spaceId, $claimId, $expectedVersion));
    }

    /**
     * Discard an own draft; the record stays
     *
     * @param int $spaceId Workspace identifier
     * @param int $claimId Claim identifier
     * @param int $expectedVersion Version the change is based on
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceExpenseClaim, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: Claim cancelled
     * 401: Authentication required
     * 403: Capability expenses.submit denied or module disabled
     * 404: Workspace, module or claim not found
     * 409: The claim changed, its status does not allow this, or a receipt or advance is not as expected
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/expense-claims/{claimId}/cancel')]
    public function cancel(int $spaceId, int $claimId, int $expectedVersion): JSONResponse {
        return $this->respond(fn(): array => $this->claims->cancel($spaceId, $claimId, $expectedVersion));
    }

    /**
     * Approve a claim of somebody else and create its payable once
     *
     * @param int $spaceId Workspace identifier
     * @param int $claimId Claim identifier
     * @param int $expectedVersion Version the change is based on
     * @param int $payableMinor Amount to pay the reviewer saw, after the advance
     * @param string $dueOn Due date of the payable
     * @param ?int $contactId Contact to pay
     * @param string $note Note of the reviewer
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceExpenseClaim, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Claim approved; payable is null when the advance covered everything
     * 401: Authentication required
     * 403: Own claim, capability expenses.review denied or module disabled
     * 404: Workspace, module or claim not found
     * 409: The claim changed, its status does not allow this, or a receipt or advance is not as expected
     * 422: Invalid data
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/expense-claims/{claimId}/approve')]
    public function approve(int $spaceId, int $claimId, int $expectedVersion, int $payableMinor, string $dueOn,
        ?int $contactId = null, string $note = ''): JSONResponse {
        return $this->respond(fn(): array => $this->claims->approve($spaceId, $claimId, $expectedVersion,
            $payableMinor, $dueOn, $contactId, $note));
    }

    /**
     * Decline a claim of somebody else; no payable is created
     *
     * @param int $spaceId Workspace identifier
     * @param int $claimId Claim identifier
     * @param int $expectedVersion Version the change is based on
     * @param string $note Reason shown to the claimant
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceExpenseClaim, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Claim declined
     * 401: Authentication required
     * 403: Own claim, capability expenses.review denied or module disabled
     * 404: Workspace, module or claim not found
     * 409: The claim changed, its status does not allow this, or a receipt or advance is not as expected
     * 422: Invalid data
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/expense-claims/{claimId}/decline')]
    public function decline(int $spaceId, int $claimId, int $expectedVersion, string $note): JSONResponse {
        return $this->respond(fn(): array => $this->claims->decline($spaceId, $claimId, $expectedVersion, $note));
    }

    /**
     * Close a paid advance of somebody else; the unspent part becomes a receivable
     *
     * @param int $spaceId Workspace identifier
     * @param int $claimId Claim identifier
     * @param int $expectedVersion Version the change is based on
     * @param int $returnMinor Unspent amount the reviewer saw
     * @param string $dueOn Due date of the receivable
     * @param ?int $contactId Contact that gives the money back
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceExpenseClaim, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Advance closed
     * 401: Authentication required
     * 403: Own claim, capability expenses.review denied or module disabled
     * 404: Workspace, module or claim not found
     * 409: The claim changed, its status does not allow this, or a receipt or advance is not as expected
     * 422: Invalid data
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/expense-claims/{claimId}/close')]
    public function close(int $spaceId, int $claimId, int $expectedVersion, int $returnMinor, string $dueOn,
        ?int $contactId = null): JSONResponse {
        return $this->respond(fn(): array => $this->claims->closeAdvance($spaceId, $claimId, $expectedVersion,
            $returnMinor, $dueOn, $contactId));
    }

    /**
     * Download the receipt of an item, only while the file is still the one that was attached
     *
     * @param int $spaceId Workspace identifier
     * @param int $claimId Claim identifier
     * @param int $itemId Item identifier
     * @return DataDownloadResponse<Http::STATUS_OK, 'application/octet-stream', array{Cache-Control: string, Content-Disposition: string, X-Content-Type-Options: string}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Receipt content
     * 401: Authentication required
     * 403: Role without expense claims or module disabled
     * 404: Workspace, module, claim or file not found
     * 409: The file changed since it was attached
     * 422: The file is too large
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/expense-claims/{claimId}/items/{itemId}/receipt')]
    public function receipt(int $spaceId, int $claimId, int $itemId): DataDownloadResponse|JSONResponse {
        try {
            $file = $this->claims->receipt($spaceId, $claimId, $itemId);
        } catch (DomainException $e) {
            return $this->respond(static fn(): array => throw $e);
        }
        $response = new DataDownloadResponse($file['content'], $file['name'], 'application/octet-stream');
        $response->addHeader('Cache-Control', 'private, no-store');
        $response->addHeader('X-Content-Type-Options', 'nosniff');
        return $response;
    }
}
