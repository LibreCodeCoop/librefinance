<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\PaymentWorkflowService;
use OCA\LibreFinance\Service\ReceiptNumberService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceSeveralPayments from ResponseDefinitions
 * @psalm-import-type LibreFinancePaymentRecorded from ResponseDefinitions
 * @psalm-import-type LibreFinancePaymentReversed from ResponseDefinitions
 * @psalm-import-type LibreFinancePaymentUnlinked from ResponseDefinitions
 * @psalm-import-type LibreFinanceReceiptNumberSettings from ResponseDefinitions
 * @psalm-import-type LibreFinanceReceiptNumber from ResponseDefinitions
 */
final class PaymentWorkflowController extends ApiController {
    public function __construct(string $appName, IRequest $request,
        private PaymentWorkflowService $payments,
        private ReceiptNumberService $receipts) {
        parent::__construct($appName, $request);
    }

    /**
     * Post a cash journal and allocate it to an issued invoice or bill in one transaction
     *
     * An exact retry of the same operation key is replayed and also answers 201.
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Document identifier
     * @param int $bankAccountId Bank account identifier
     * @param int $counterAccountId Revenue (invoice) or expense (bill) account identifier
     * @param int $amountMinor Amount in minor units, greater than zero
     * @param string $paidOn Payment date (YYYY-MM-DD)
     * @param string $operationKey Idempotency key, 12 to 55 characters of A-Z a-z 0-9 _ . : -
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinancePaymentRecorded, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Payment recorded or replayed
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace, module, bank account, counter account or journal not found
     * 409: Not issued, unlinked, overpayment, tax allocation required, idempotency conflict or journal claimed
     * 422: Invalid payment, date, idempotency key, document not found or counterpart class
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/cash-payments')]
    public function invoice(int $spaceId, int $invoiceId, int $bankAccountId,
        int $counterAccountId, int $amountMinor, string $paidOn, string $operationKey): JSONResponse {
        return $this->respond(fn() => $this->payments->forInvoice($spaceId, $invoiceId,
            $bankAccountId, $counterAccountId, $amountMinor, $paidOn, $operationKey), 201);
    }

    /**
     * Reverse one recorded payment of an invoice or bill (estorno)
     *
     * Releases the document's claim on the payment journal, posts its inverse journal today, removes the
     * allocation and its obligation settlement (the document is open again for that amount) and keeps a
     * history row. A bank charge settled by that payment is marked reversed. An exact retry of the same
     * operation key, or a second request for an allocation already reversed, is replayed.
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Document identifier
     * @param int $allocationId Payment allocation identifier, from the document's allocations
     * @param string $reason Why the payment is reversed, 1 to 255 characters
     * @param string $operationKey Idempotency key, 12 to 64 characters of A-Z a-z 0-9 _ . : -
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePaymentReversed, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Payment reversed or replayed
     * 401: Authentication required
     * 403: Capability invoice.manage, ledger.post or ledger.reverse denied, or module disabled
     * 404: Workspace, module, document or allocation not found
     * 409: Payment period closed, journal claimed by another module, concurrent change or idempotency conflict
     * 422: Invalid reason or idempotency key
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/allocations/{allocationId}/reverse')]
    public function reverseInvoice(int $spaceId, int $invoiceId, int $allocationId, string $reason,
        string $operationKey): JSONResponse {
        return $this->respond(fn() => $this->payments->reverseInvoicePayment($spaceId, $invoiceId,
            $allocationId, $reason, $operationKey));
    }

    /**
     * Unlink a movement from an invoice or bill, keeping the movement
     *
     * For a movement linked to the wrong document: the document is open again for that amount and the movement
     * stays in the ledger, with its bank match and balances, free to be linked again. Nothing is posted, except
     * that the transfer of a document posted on the accrual basis is reversed. An exact retry is replayed.
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Document identifier
     * @param int $allocationId Payment allocation identifier, from the document's allocations
     * @param string $operationKey Idempotency key, 12 to 64 characters of A-Z a-z 0-9 _ . : -
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePaymentUnlinked, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Movement unlinked or replayed
     * 401: Authentication required
     * 403: Capability invoice.manage or ledger.post denied (also ledger.reverse for a document posted on the accrual basis), or module disabled
     * 404: Workspace, module, document or allocation not found
     * 409: Payment period closed, payment made by a charge, a batch or straight to a receivable or payable (payment_unlink_unavailable), concurrent change or idempotency conflict
     * 422: Invalid idempotency key
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/allocations/{allocationId}/unlink')]
    public function unlinkInvoice(int $spaceId, int $invoiceId, int $allocationId, string $operationKey): JSONResponse {
        return $this->respond(fn() => $this->payments->unlinkInvoicePayment($spaceId, $invoiceId,
            $allocationId, $operationKey));
    }

    /**
     * Link an already posted cash journal to a standalone obligation (no new journal)
     *
     * @param int $spaceId Workspace identifier
     * @param int $obligationId Obligation identifier
     * @param int $bankAccountId Bank account identifier
     * @param int $journalId Posted journal identifier; its effective date must equal paidOn
     * @param int $amountMinor Amount in minor units, greater than zero
     * @param string $paidOn Payment date (YYYY-MM-DD)
     * @param string $operationKey Idempotency key, 12 to 55 characters of A-Z a-z 0-9 _ . : -
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinancePaymentRecorded, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Journal linked or replayed
     * 401: Authentication required
     * 403: Capability obligations.manage denied or module disabled
     * 404: Workspace, module, bank account or journal not found
     * 409: Invoice-linked, closed, amount exceeds balance, journal claimed or idempotency conflict
     * 422: Invalid payment, date, payment date mismatch or obligation not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/obligations/{obligationId}/existing-journal-payments')]
    public function existing(int $spaceId, int $obligationId, int $bankAccountId,
        int $journalId, int $amountMinor, string $paidOn, string $operationKey): JSONResponse {
        return $this->respond(fn() => $this->payments->linkExistingObligation(
            $spaceId, $obligationId, $bankAccountId, $journalId,
            $amountMinor, $paidOn, $operationKey), 201);
    }

    /**
     * Post a cash journal and settle a standalone obligation in one transaction
     *
     * An exact retry of the same operation key is replayed and also answers 201.
     *
     * @param int $spaceId Workspace identifier
     * @param int $obligationId Obligation identifier
     * @param int $bankAccountId Bank account identifier
     * @param int $counterAccountId Counter account identifier (active, non-bank, same currency)
     * @param int $amountMinor Amount in minor units, greater than zero
     * @param string $paidOn Payment date (YYYY-MM-DD)
     * @param string $operationKey Idempotency key, 12 to 55 characters of A-Z a-z 0-9 _ . : -
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinancePaymentRecorded, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Payment recorded or replayed
     * 401: Authentication required
     * 403: Capability obligations.manage denied or module disabled
     * 404: Workspace, module, bank account or counter account not found
     * 409: Invoice-linked, closed, amount exceeds balance, journal claimed or idempotency conflict
     * 422: Invalid payment, date, idempotency key or obligation not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/obligations/{obligationId}/cash-payments')]
    public function obligation(int $spaceId, int $obligationId, int $bankAccountId,
        int $counterAccountId, int $amountMinor, string $paidOn, string $operationKey): JSONResponse {
        return $this->respond(fn() => $this->payments->forObligation($spaceId, $obligationId,
            $bankAccountId, $counterAccountId, $amountMinor, $paidOn, $operationKey), 201);
    }

    /**
     * Record payments that already happened for several bills
     *
     * Each bill is recorded or refused alone and has its own result, so the answer is 200 even when some were refused. Sending the same request again records only what is missing. Nothing is sent to the bank.
     *
     * @param int $spaceId Workspace identifier
     * @param int $bankAccountId Bank or cash account of all payments
     * @param string $paidOn Date of all payments (YYYY-MM-DD)
     * @param list<array{obligationId: int, amountMinor: int, counterAccountId: int, operationKey: string}> $payments 1 to 50 rows, each bill once. amountMinor is in minor units and greater than zero; counterAccountId is the income or expense account; operationKey is a distinct idempotency key of 12 to 55 characters of A-Z a-z 0-9 _ . : -
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSeveralPayments, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Result of each bill, in the order of the request
     * 401: Authentication required
     * 403: Capability obligations.manage denied or module disabled
     * 404: Workspace, module or bank account not found
     * 422: Invalid list, date or idempotency key; nothing was recorded
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/obligations/cash-payments')]
    public function several(int $spaceId, int $bankAccountId, string $paidOn, array $payments): JSONResponse {
        return $this->respond(fn() => $this->payments->forSeveral($spaceId, $bankAccountId, $paidOn, $payments));
    }

    /**
     * Read the payment receipt number format of a workspace
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceReceiptNumberSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Format, yearly reset and whether a number was already assigned
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/receipt-numbers/settings')]
    public function receiptSettings(int $spaceId): JSONResponse {
        return $this->respond(fn() => $this->receipts->settings($spaceId));
    }

    /**
     * Configure the payment receipt number format of a workspace
     *
     * The format is literal text (letters, digits, space . _ # -) with exactly one {seq} or {seq:N}
     * (zero padded to N digits, 1 to 12) and optionally {year} or {yy} of the payment date. A new format
     * applies to numbers assigned afterwards only. The yearly reset can change only before the first
     * number is assigned.
     *
     * @param int $spaceId Workspace identifier
     * @param string $format Number format, at most 64 characters
     * @param bool $yearlyReset Restart the series every year
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceReceiptNumberSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Saved settings
     * 401: Authentication required
     * 403: Capability workspace.configure denied
     * 404: Workspace not found
     * 409: Yearly reset changed after a number was assigned
     * 422: Invalid format
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/receipt-numbers/settings')]
    public function configureReceipts(int $spaceId, string $format, bool $yearlyReset = true): JSONResponse {
        return $this->respond(fn() => $this->receipts->configure($spaceId, $format, $yearlyReset));
    }

    /**
     * Assign the next receipt number to a posted journal
     *
     * Idempotent: a journal that already has a number returns it. Payments recorded through the cash
     * payment routes get their number automatically.
     *
     * @param int $spaceId Workspace identifier
     * @param int $journalId Posted journal identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceReceiptNumber, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The journal number
     * 401: Authentication required
     * 403: Capability ledger.post denied
     * 404: Workspace or journal not found
     * 409: Journal not posted
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/journals/{journalId}/receipt-number')]
    public function assignReceipt(int $spaceId, int $journalId): JSONResponse {
        return $this->respond(fn() => $this->receipts->assignNext($spaceId, $journalId));
    }

    /**
     * Record the receipt number an earlier system gave to a posted journal (migration)
     *
     * The sequence belongs to the series of the journal date and the series moves past it. An exact repeat
     * is a replay; another sequence for the journal, or a sequence already used, is a conflict.
     *
     * @param int $spaceId Workspace identifier
     * @param int $journalId Posted journal identifier
     * @param int $seq Sequence within the series, at least 1
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceReceiptNumber, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The journal number
     * 401: Authentication required
     * 403: Capability workspace.configure denied
     * 404: Workspace or journal not found
     * 409: Journal not posted or number conflict
     * 422: Invalid sequence
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/journals/{journalId}/receipt-number')]
    public function importReceipt(int $spaceId, int $journalId, int $seq): JSONResponse {
        return $this->respond(fn() => $this->receipts->assignImported($spaceId, $journalId, $seq));
    }
}
