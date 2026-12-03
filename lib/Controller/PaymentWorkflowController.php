<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\PaymentWorkflowService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinancePaymentRecorded from ResponseDefinitions
 */
final class PaymentWorkflowController extends ApiController {
    public function __construct(string $appName, IRequest $request,
        private PaymentWorkflowService $payments) {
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
}
