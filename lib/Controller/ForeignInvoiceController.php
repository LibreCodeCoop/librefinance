<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Invoicing\ForeignInvoiceService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Sales invoices in USD or EUR of a workspace that keeps its books in BRL.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceForeignInvoice from ResponseDefinitions
 * @psalm-import-type LibreFinanceForeignInvoiceSettings from ResponseDefinitions
 */
final class ForeignInvoiceController extends ApiController {
    private const STATUS = ['foreign_invoice_not_found' => 404, 'invoice_not_found' => 404, 'account_not_found' => 404, 'contact_not_found' => 404,
        'bank_account_not_found' => 404, 'invoice_number_conflict' => 409, 'invoice_concurrent_change' => 409, 'invoice_not_draft' => 409,
        'invoice_not_issued' => 409, 'invoice_overpayment' => 409, 'invoice_accrual_pending' => 409, 'concurrent_change' => 409,
        'idempotency_conflict' => 409, 'fiscal_period_closed' => 409, 'account_reference_busy' => 409];

    public function __construct(string $appName, IRequest $request, private ForeignInvoiceService $foreign) {
        parent::__construct($appName, $request);
    }

    private function run(callable $callback, int $status = 200): JSONResponse {
        $response = $this->respond($callback, $status);
        $code = $response->getStatus() === 422 ? (string)($response->getData()['error'] ?? '') : '';
        return isset(self::STATUS[$code]) ? new JSONResponse($response->getData(), self::STATUS[$code]) : $response;
    }

    /**
     * Accounts of exchange differences and bank fees
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceForeignInvoiceSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Accounts, and whether the workspace can invoice in another currency
     * 401: Authentication required
     * 403: Capability accounts.read denied
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/foreign-invoice-settings')]
    public function settings(int $spaceId): JSONResponse {
        return $this->run(fn() => $this->foreign->settings($spaceId));
    }

    /**
     * Choose the accounts of exchange differences and bank fees
     *
     * @param int $spaceId Workspace identifier
     * @param int $expectedVersion Version last read, 0 the first time
     * @param ?int $gainAccountId Revenue account of exchange gains
     * @param ?int $lossAccountId Expense account of exchange losses
     * @param ?int $feeAccountId Expense account of bank fees
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceForeignInvoiceSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Saved; entries already posted do not change
     * 401: Authentication required
     * 403: Capability accounts.manage denied
     * 404: Workspace or account not found
     * 409: Changed meanwhile
     * 422: Invalid account, or the workspace does not keep its books in BRL
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/foreign-invoice-settings')]
    public function saveSettings(int $spaceId, int $expectedVersion, ?int $gainAccountId = null, ?int $lossAccountId = null, ?int $feeAccountId = null): JSONResponse {
        return $this->run(fn() => $this->foreign->saveSettings($spaceId, ['gainAccountId' => $gainAccountId,
            'lossAccountId' => $lossAccountId, 'feeAccountId' => $feeAccountId], $expectedVersion));
    }

    /**
     * Create a draft sales invoice in USD or EUR
     *
     * @param int $spaceId Workspace identifier
     * @param string $number Number of the invoice
     * @param int $contactId Customer
     * @param string $issueOn Date of issue (Y-m-d)
     * @param string $dueOn Due date (Y-m-d)
     * @param string $currency USD or EUR
     * @param int $rateId Recorded exchange rate from that currency to BRL, not later than the issue
     * @param list<array{description: string, quantity: int, unitPriceMinor: int}> $lines Items, in the currency of the invoice, without taxes
     * @param string $country Country of the operation, two letters
     * @param ?string $region Region of the operation
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceForeignInvoice, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Draft, with its amount in both currencies
     * 401: Authentication required
     * 403: Capability invoice.manage denied
     * 404: Workspace or contact not found
     * 409: Number already in use
     * 422: Invalid value, or no recorded rate
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/foreign-invoices')]
    public function create(int $spaceId, string $number, int $contactId, string $issueOn, string $dueOn, string $currency, int $rateId, array $lines,
        string $country, ?string $region = null): JSONResponse {
        return $this->run(fn() => $this->foreign->save($spaceId, ['number' => $number, 'contactId' => $contactId, 'issueOn' => $issueOn, 'dueOn' => $dueOn,
            'currency' => $currency, 'rateId' => $rateId, 'country' => $country, 'region' => $region], $lines), 201);
    }

    /**
     * Correct a draft in USD or EUR
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Invoice identifier
     * @param int $expectedVersion Version last read
     * @param int $contactId Customer
     * @param string $issueOn Date of issue (Y-m-d)
     * @param string $dueOn Due date (Y-m-d)
     * @param string $currency USD or EUR
     * @param int $rateId Recorded exchange rate from that currency to BRL, not later than the issue
     * @param list<array{description: string, quantity: int, unitPriceMinor: int}> $lines Items, in the currency of the invoice, without taxes
     * @param string $country Country of the operation, two letters
     * @param ?string $region Region of the operation
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceForeignInvoice, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Corrected
     * 401: Authentication required
     * 403: Capability invoice.manage denied
     * 404: Workspace, invoice or contact not found
     * 409: Issued already, or changed meanwhile
     * 422: Invalid value, or no recorded rate
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/foreign-invoices/{invoiceId}')]
    public function update(int $spaceId, int $invoiceId, int $expectedVersion, int $contactId, string $issueOn, string $dueOn, string $currency, int $rateId, array $lines,
        string $country, ?string $region = null): JSONResponse {
        return $this->run(fn() => $this->foreign->save($spaceId, ['number' => '', 'contactId' => $contactId, 'issueOn' => $issueOn, 'dueOn' => $dueOn,
            'currency' => $currency, 'rateId' => $rateId, 'country' => $country, 'region' => $region], $lines, $invoiceId, $expectedVersion));
    }

    /**
     * What an invoice in USD or EUR says, and its payments
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Invoice identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceForeignInvoice, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Both currencies, the rate of the issue and the payments that were not reversed
     * 401: Authentication required
     * 403: Capability invoice.read denied
     * 404: Workspace not found, or not an invoice in another currency
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/foreign-invoices/{invoiceId}')]
    public function show(int $spaceId, int $invoiceId): JSONResponse {
        return $this->run(fn() => $this->foreign->show($spaceId, $invoiceId));
    }

    /**
     * Record a payment of an invoice in USD or EUR
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Invoice identifier
     * @param int $foreignMinor How much of the invoice this pays, in its currency
     * @param int $receivedMinor What reached the bank account, in BRL
     * @param int $bankAccountId Account that received it
     * @param string $paidOn Date of the payment (Y-m-d)
     * @param string $operationKey Idempotency key, 12 to 55 characters
     * @param int $feeMinor What the bank kept, in BRL
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceForeignInvoice, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Recorded; a retry returns the same payment
     * 401: Authentication required
     * 403: Capability invoice.manage denied
     * 404: Workspace, invoice or account not found
     * 409: Not issued, already paid, the period is closed, or the key belongs to another request
     * 422: Invalid value, or a category or account is missing
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/foreign-invoices/{invoiceId}/payments')]
    public function pay(int $spaceId, int $invoiceId, int $foreignMinor, int $receivedMinor, int $bankAccountId, string $paidOn,
        string $operationKey, int $feeMinor = 0): JSONResponse {
        return $this->run(fn() => $this->foreign->pay($spaceId, $invoiceId, $foreignMinor, $receivedMinor, $feeMinor, $bankAccountId, $paidOn, $operationKey), 201);
    }
}
