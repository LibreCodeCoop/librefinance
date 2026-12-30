<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Loans\LoanService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Loans taken, their installments and payments.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceLoanList from ResponseDefinitions
 * @psalm-import-type LibreFinanceLoanDetail from ResponseDefinitions
 * @psalm-import-type LibreFinanceLoanSchedule from ResponseDefinitions
 * @psalm-import-type LibreFinanceLoanReconciliation from ResponseDefinitions
 */
final class LoanController extends ApiController {
    private const STATUS = ['loan_not_found' => 404, 'category_not_found' => 404, 'account_not_found' => 404, 'bank_account_not_found' => 404,
        'contact_not_found' => 404, 'loan_closed' => 409, 'loan_installment_not_next' => 409, 'loan_installment_overdue' => 409,
        'loan_payment_out_of_order' => 409, 'early_payment_exceeds_balance' => 409, 'loan_event_not_newest' => 409,
        'concurrent_change' => 409, 'idempotency_conflict' => 409, 'fiscal_period_closed' => 409, 'account_reference_busy' => 409];

    public function __construct(string $appName, IRequest $request, private LoanService $loans) {
        parent::__construct($appName, $request);
    }

    private function run(callable $callback, int $status = 200): JSONResponse {
        $response = $this->respond($callback, $status);
        $code = $response->getStatus() === 422 ? (string)($response->getData()['error'] ?? '') : '';
        return isset(self::STATUS[$code]) ? new JSONResponse($response->getData(), self::STATUS[$code]) : $response;
    }

    /**
     * Loans of the workspace
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceLoanList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Loans with their outstanding principal
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/loans')]
    public function index(int $spaceId): JSONResponse {
        return $this->run(fn() => $this->loans->list($spaceId));
    }

    /**
     * Schedule of a loan before it is recorded
     *
     * @param int $spaceId Workspace identifier
     * @param string $method fixed (equal installments) or constant (equal amortization)
     * @param int $principalMinor Amount borrowed, in minor units
     * @param string $monthlyRate Interest a month in percent, with at most six decimals (1.5)
     * @param int $count Number of monthly installments, 1 to 600
     * @param string $firstDueOn Due date of the first installment (Y-m-d)
     * @param int $feeMinor Fees and insurance added to each installment
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceLoanSchedule, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Installments; nothing was written
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace not found
     * 422: Invalid value
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/loan-schedule')]
    public function preview(int $spaceId, string $method, int $principalMinor, string $monthlyRate, int $count, string $firstDueOn, int $feeMinor = 0): JSONResponse {
        return $this->run(fn() => $this->loans->preview($spaceId, $method, $principalMinor, $monthlyRate, $count, $firstDueOn, $feeMinor));
    }

    /**
     * Record a loan and create its payables
     *
     * @param int $spaceId Workspace identifier
     * @param string $name Name, 1 to 160 characters
     * @param string $method fixed (equal installments) or constant (equal amortization)
     * @param int $principalMinor Amount borrowed, in minor units
     * @param string $monthlyRate Interest a month in percent, with at most six decimals (1.5)
     * @param int $count Number of monthly installments, 1 to 600
     * @param string $releasedOn Date the money was received (Y-m-d)
     * @param string $firstDueOn Due date of the first installment (Y-m-d)
     * @param int $loanAccountId Liability account of the loan
     * @param int $categoryId Expense category of the interest
     * @param string $operationKey Idempotency key, 12 to 64 characters
     * @param int $feeMinor Fees and insurance added to each installment
     * @param int $bankAccountId Account that received the money, posted now; 0 when the balance is already in the ledger
     * @param int $upfrontFeeMinor Fees kept by the lender from the money released
     * @param int $feeAccountId Expense account of the fees; 0 to use the one of the interest
     * @param int $contactId Lender; 0 for none
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceLoanDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Loan; a retry returns the first one
     * 401: Authentication required
     * 403: Capability ledger.post denied
     * 404: Workspace, account, category or contact not found
     * 409: The key belongs to another request, or the period is closed
     * 422: Invalid value, account or category
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/loans')]
    public function create(int $spaceId, string $name, string $method, int $principalMinor, string $monthlyRate, int $count,
        string $releasedOn, string $firstDueOn, int $loanAccountId, int $categoryId, string $operationKey, int $feeMinor = 0,
        int $bankAccountId = 0, int $upfrontFeeMinor = 0, int $feeAccountId = 0, int $contactId = 0): JSONResponse {
        return $this->run(fn() => $this->loans->record($spaceId, ['name' => $name, 'method' => $method,
            'principalMinor' => $principalMinor, 'monthlyRate' => $monthlyRate, 'count' => $count, 'releasedOn' => $releasedOn,
            'firstDueOn' => $firstDueOn, 'loanAccountId' => $loanAccountId, 'categoryId' => $categoryId, 'feeMinor' => $feeMinor,
            'bankAccountId' => $bankAccountId, 'upfrontFeeMinor' => $upfrontFeeMinor, 'feeAccountId' => $feeAccountId,
            'contactId' => $contactId], $operationKey), 201);
    }

    /**
     * One loan with its open and paid installments and its history
     *
     * @param int $spaceId Workspace identifier
     * @param int $loanId Loan identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceLoanDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Loan
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace or loan not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/loans/{loanId}')]
    public function show(int $spaceId, int $loanId): JSONResponse {
        return $this->run(fn() => $this->loans->show($spaceId, $loanId));
    }

    /**
     * Pay the next installment
     *
     * @param int $spaceId Workspace identifier
     * @param int $loanId Loan identifier
     * @param int $installmentId The first open installment
     * @param int $bankAccountId Account that paid
     * @param string $paidOn Date of the payment (Y-m-d)
     * @param string $operationKey Idempotency key, 12 to 64 characters
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceLoanDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Paid, with principal, interest and fees in separate legs of one entry
     * 401: Authentication required
     * 403: Capability ledger.post denied
     * 404: Workspace, loan or account not found
     * 409: It is not the next installment, comes before another payment, the period is closed or the loan changed meanwhile
     * 422: Invalid value or account
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/loans/{loanId}/payments')]
    public function pay(int $spaceId, int $loanId, int $installmentId, int $bankAccountId, string $paidOn, string $operationKey): JSONResponse {
        return $this->run(fn() => $this->loans->pay($spaceId, $loanId, $installmentId, $bankAccountId, $paidOn, $operationKey), 201);
    }

    /**
     * Pay principal early and recalculate the open installments
     *
     * @param int $spaceId Workspace identifier
     * @param int $loanId Loan identifier
     * @param int $principalMinor Principal paid, in minor units
     * @param string $reduce term (fewer installments) or installment (smaller ones)
     * @param int $bankAccountId Account that paid
     * @param string $paidOn Date of the payment (Y-m-d)
     * @param string $operationKey Idempotency key, 12 to 64 characters
     * @param int $interestMinor Interest the lender charged since the last installment
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceLoanDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Paid; paid installments did not change
     * 401: Authentication required
     * 403: Capability ledger.reverse denied
     * 404: Workspace, loan or account not found
     * 409: More than the balance, an installment is overdue, the period is closed or the loan changed meanwhile
     * 422: Invalid value or account
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/loans/{loanId}/early-payments')]
    public function payEarly(int $spaceId, int $loanId, int $principalMinor, string $reduce, int $bankAccountId, string $paidOn,
        string $operationKey, int $interestMinor = 0): JSONResponse {
        return $this->run(fn() => $this->loans->payEarly($spaceId, $loanId, $principalMinor, $interestMinor, $reduce, $bankAccountId, $paidOn,
            $operationKey), 201);
    }

    /**
     * Undo the newest payment of a loan by reversal, or the loan itself when nothing was paid
     *
     * @param int $spaceId Workspace identifier
     * @param int $loanId Loan identifier
     * @param int $eventId The newest payment that was not undone
     * @param int $expectedRevision Revision last read
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceLoanDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Undone; the installments are as they were before it
     * 401: Authentication required
     * 403: Capability ledger.reverse denied
     * 404: Workspace or loan not found
     * 409: It is not the newest one, the loan changed meanwhile or the current period is closed
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/loans/{loanId}/events/{eventId}/undo')]
    public function undo(int $spaceId, int $loanId, int $eventId, int $expectedRevision): JSONResponse {
        return $this->run(fn() => $this->loans->undo($spaceId, $loanId, $eventId, $expectedRevision));
    }

    /**
     * Outstanding principal compared with the ledger, by account
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceLoanReconciliation, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Balances and differences
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/loan-reconciliation')]
    public function reconciliation(int $spaceId): JSONResponse {
        return $this->run(fn() => $this->loans->reconciliation($spaceId));
    }
}
