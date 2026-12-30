<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Invoicing\CreditService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Credits of customers and suppliers: credit notes, advances and what is done with them.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceCredit from ResponseDefinitions
 * @psalm-import-type LibreFinanceCreditPage from ResponseDefinitions
 * @psalm-import-type LibreFinanceCreditResult from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoiceCredits from ResponseDefinitions
 */
final class CreditController extends ApiController {
    private const STATUS = ['invoice_not_found' => 404, 'credit_not_found' => 404, 'credit_exceeds_invoice' => 409,
        'credit_exceeds_available' => 409, 'credit_exceeds_open_amount' => 409, 'credit_void' => 409, 'credit_in_use' => 409,
        'credit_basis_changed' => 409, 'accrual_not_posted' => 409, 'invoice_has_credit_notes' => 409,
        'invoice_obligation_mismatch' => 409];

    public function __construct(string $appName, IRequest $request, private CreditService $credits) {
        parent::__construct($appName, $request);
    }

    private function run(callable $callback, int $status = 200): JSONResponse {
        $response = $this->respond($callback, $status);
        $code = $response->getStatus() === 422 ? (string)($response->getData()['error'] ?? '') : '';
        return isset(self::STATUS[$code]) ? new JSONResponse($response->getData(), self::STATUS[$code]) : $response;
    }

    /**
     * Credit notes of a document and how much of it can still be credited
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Invoice or bill identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvoiceCredits, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Credit notes, void ones included, each with its uses
     * 401: Authentication required
     * 403: Capability invoice.read denied
     * 404: Workspace or document not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/credit-notes')]
    public function index(int $spaceId, int $invoiceId): JSONResponse {
        return $this->run(fn() => $this->credits->ofInvoice($spaceId, $invoiceId));
    }

    /**
     * Issue a credit note for part or all of an issued document
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Invoice or bill identifier
     * @param int $amountMinor Amount credited, tax included, in minor units; the base, tax and withholding follow the proportion of the document
     * @param string $issueOn Date of the credit note (Y-m-d), not before the document
     * @param string $reason Reason, 1 to 255 characters
     * @param string $operationKey Unique key of this request, 12 to 64 characters
     * @param string $number Number of the credit note; empty uses the document number and a sequence
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceCreditResult, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Credit note issued, or the same request replayed (replayed true)
     * 401: Authentication required
     * 403: Capability invoice.issue or ledger.post denied
     * 404: Workspace or document not found
     * 409: More than the document has left, not issued, waiting for accrual posting, closed period or changed meanwhile
     * 422: Invalid amount, date, reason, number or key
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/credit-notes')]
    public function create(int $spaceId, int $invoiceId, int $amountMinor, string $issueOn, string $reason,
        string $operationKey, string $number = ''): JSONResponse {
        return $this->run(fn() => $this->credits->issueNote($spaceId, $invoiceId, $amountMinor, $issueOn, $reason,
            $number, $operationKey), 201);
    }

    /**
     * Credits of the workspace or of one contact, newest first
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Optional contact filter; 0 for all contacts
     * @param string $kind invoice for credits of customers, bill for credits with suppliers, empty for both
     * @param bool $available Only credits with an amount available
     * @param int $beforeId Cursor: nextBeforeId of the previous page
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCreditPage, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of credits, void ones included unless only the available ones are asked for
     * 401: Authentication required
     * 403: Capability invoice.read denied
     * 404: Workspace not found
     * 422: Invalid filter or cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/credits')]
    public function list(int $spaceId, int $contactId = 0, string $kind = '', bool $available = false, int $beforeId = 0): JSONResponse {
        return $this->run(fn() => $this->credits->list($spaceId, $contactId, $kind, $available, $beforeId));
    }

    /**
     * Record an advance or an overpayment: money without a document yet, or above it
     *
     * @param int $spaceId Workspace identifier
     * @param string $kind invoice: received from a customer; bill: paid to a supplier
     * @param int $contactId Contact identifier
     * @param int $bankAccountId Bank or cash account of the money
     * @param int $holdingAccountId Account that holds the credit: a liability for a customer, an asset for a supplier
     * @param int $amountMinor Whole amount that moved, in minor units
     * @param string $receivedOn Date of the movement (Y-m-d)
     * @param string $description Description, 1 to 255 characters
     * @param string $operationKey Unique key of this request, 12 to 64 characters
     * @param string $number Own number; empty creates one
     * @param int $invoiceId Issued document that the money settles first; 0 for none. Only the rest is available
     * @param int $counterAccountId Revenue or expense account of that document when it is on the cash basis; 0 otherwise
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceCreditResult, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Recorded, or the same request replayed (replayed true)
     * 401: Authentication required
     * 403: Capability invoice.manage or ledger.post denied
     * 404: Workspace, contact, document or account not found
     * 409: Document without an open amount or waiting for its posting, closed period or changed meanwhile
     * 422: Invalid value or account
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/advances')]
    public function advance(int $spaceId, string $kind, int $contactId, int $bankAccountId, int $holdingAccountId,
        int $amountMinor, string $receivedOn, string $description, string $operationKey, string $number = '',
        int $invoiceId = 0, int $counterAccountId = 0): JSONResponse {
        return $this->run(fn() => $this->credits->recordAdvance($spaceId, $kind, $contactId, $bankAccountId, $holdingAccountId,
            $amountMinor, $receivedOn, $description, $number, $invoiceId, $counterAccountId, $operationKey), 201);
    }

    /**
     * One credit with its uses
     *
     * @param int $spaceId Workspace identifier
     * @param int $creditId Credit identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCredit, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: The credit
     * 401: Authentication required
     * 403: Capability invoice.read denied
     * 404: Workspace or credit not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/credits/{creditId}')]
    public function show(int $spaceId, int $creditId): JSONResponse {
        return $this->run(fn() => $this->credits->show($spaceId, $creditId));
    }

    /**
     * Settle part of another document of the same contact with the credit
     *
     * @param int $spaceId Workspace identifier
     * @param int $creditId Credit identifier
     * @param int $invoiceId Issued invoice or bill to settle
     * @param int $amountMinor Amount in minor units
     * @param string $usedOn Date (Y-m-d), not before the credit
     * @param string $operationKey Unique key of this request, 12 to 64 characters
     * @param int $counterAccountId Revenue or expense account of the one of the two documents that is on the cash basis; 0 when both are on the same basis
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceCreditResult, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Credit applied, or the same request replayed (replayed true)
     * 401: Authentication required
     * 403: Capability invoice.manage or ledger.post denied
     * 404: Workspace, credit, document or account not found
     * 409: More than is available or open, void credit, closed period or changed meanwhile
     * 422: Invalid value, or a document of another contact or direction
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/credits/{creditId}/applications')]
    public function apply(int $spaceId, int $creditId, int $invoiceId, int $amountMinor, string $usedOn,
        string $operationKey, int $counterAccountId = 0): JSONResponse {
        return $this->run(fn() => $this->credits->apply($spaceId, $creditId, $invoiceId, $amountMinor, $usedOn,
            $counterAccountId, $operationKey), 201);
    }

    /**
     * Record the refund of the credit; no money is sent
     *
     * @param int $spaceId Workspace identifier
     * @param int $creditId Credit identifier
     * @param int $bankAccountId Bank or cash account the money left (sale) or entered (purchase)
     * @param int $amountMinor Amount in minor units
     * @param string $paidOn Date of the movement (Y-m-d), not before the credit
     * @param string $operationKey Unique key of this request, 12 to 64 characters
     * @param int $counterAccountId Revenue or expense account when the credited document is on the cash basis; ignored otherwise
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceCreditResult, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Refund recorded, or the same request replayed (replayed true)
     * 401: Authentication required
     * 403: Capability invoice.manage or ledger.post denied
     * 404: Workspace, credit or account not found
     * 409: More than is available, void credit, closed period or changed meanwhile
     * 422: Invalid value or account
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/credits/{creditId}/refunds')]
    public function refund(int $spaceId, int $creditId, int $bankAccountId, int $amountMinor, string $paidOn,
        string $operationKey, int $counterAccountId = 0): JSONResponse {
        return $this->run(fn() => $this->credits->refund($spaceId, $creditId, $bankAccountId, $amountMinor, $paidOn,
            $counterAccountId, $operationKey), 201);
    }

    /**
     * Undo one application or refund; its amount is available again
     *
     * @param int $spaceId Workspace identifier
     * @param int $creditId Credit identifier
     * @param int $useId Application or refund identifier
     * @param string $reason Reason, 1 to 255 characters
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCreditResult, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Undone, or already undone before (replayed true)
     * 401: Authentication required
     * 403: Capability invoice.manage or ledger.reverse denied
     * 404: Workspace, credit or use not found
     * 409: Closed period, another credit note depends on it, or changed meanwhile
     * 422: Invalid reason
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/credits/{creditId}/uses/{useId}/reverse')]
    public function reverseUse(int $spaceId, int $creditId, int $useId, string $reason): JSONResponse {
        return $this->run(fn() => $this->credits->reverseUse($spaceId, $creditId, $useId, $reason));
    }

    /**
     * Void a credit note that was not used elsewhere
     *
     * @param int $spaceId Workspace identifier
     * @param int $creditId Credit identifier
     * @param string $reason Reason, 1 to 255 characters
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCreditResult, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Voided, or already void (replayed true)
     * 401: Authentication required
     * 403: Capability invoice.issue or ledger.reverse denied
     * 404: Workspace or credit not found
     * 409: Applied to another document or refunded, closed period or changed meanwhile
     * 422: Invalid reason
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/credits/{creditId}/void')]
    public function void(int $spaceId, int $creditId, string $reason): JSONResponse {
        return $this->run(fn() => $this->credits->void($spaceId, $creditId, $reason));
    }
}
