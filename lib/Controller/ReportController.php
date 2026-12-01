<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Domain\Reports\GeneralLedgerService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceReportProfitLoss from ResponseDefinitions
 * @psalm-import-type LibreFinanceReportTrialBalance from ResponseDefinitions
 * @psalm-import-type LibreFinanceReportCashFlow from ResponseDefinitions
 * @psalm-import-type LibreFinanceLedgerPage from ResponseDefinitions
 * @psalm-import-type LibreFinanceLedgerJournal from ResponseDefinitions
 */
final class ReportController extends Controller {
    public function __construct(string $appName, IRequest $request, private FinanceApi $finance,
        private GeneralLedgerService $generalLedger) {
        parent::__construct($appName, $request);
    }

    /**
     * Get net revenue and expenses of a period, in exact minor units
     *
     * @param int $spaceId Workspace identifier
     * @param string $from Inclusive start date (YYYY-MM-DD)
     * @param string $through Inclusive end date (YYYY-MM-DD)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceReportProfitLoss, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Period totals
     * 403: Capability reports.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid date or period
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/profit-loss')]
    public function profitLoss(int $spaceId, string $from, string $through): JSONResponse {
        return $this->respond(fn() => $this->finance->profitLoss($spaceId, 'librefinance_reports', $from, $through));
    }

    /**
     * List account balances as of a date, 50 accounts per page
     *
     * @param int $spaceId Workspace identifier
     * @param string $through Inclusive balance date (YYYY-MM-DD)
     * @param int $afterId Cursor: only accounts with a greater identifier
     * @param ?string $accountClass Optional class: asset, liability, equity, revenue or expense
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceReportTrialBalance, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of account balances
     * 403: Capability reports.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid date, cursor or account class
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/trial-balance')]
    public function trialBalance(int $spaceId, string $through, int $afterId = 0,
        ?string $accountClass = null): JSONResponse {
        return $this->respond(fn() => $this->finance->trialBalance(
            $spaceId, 'librefinance_reports', $through, $afterId, $accountClass));
    }

    /**
     * Get realized monthly cash flow of the bank accounts (not a forecast)
     *
     * @param int $spaceId Workspace identifier
     * @param string $from Inclusive start date (YYYY-MM-DD)
     * @param string $through Inclusive end date (YYYY-MM-DD)
     * @param int $bankAccountId Optional bank account filter (0 means all)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceReportCashFlow, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Opening balance, monthly net amounts and closing balance
     * 403: Capability reports.read denied or module disabled
     * 404: Workspace, module or bank account not found
     * 422: Invalid date, period, account or money overflow
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/cash-flow')]
    public function cashFlow(int $spaceId, string $from, string $through, int $bankAccountId = 0): JSONResponse {
        return $this->respond(fn() =>
            $this->finance->cashFlow($spaceId, 'librefinance_reports', $from, $through, $bankAccountId));
    }

    /**
     * Read one page of the general ledger of an account
     *
     * @param int $spaceId Workspace identifier
     * @param int $accountId Ledger account identifier
     * @param string $from Inclusive start date (YYYY-MM-DD)
     * @param string $through Inclusive end date (YYYY-MM-DD)
     * @param string $snapshot Snapshot fingerprint of a previous page, empty for the first page
     * @param string $afterDate Cursor date of a previous page, empty for the first page
     * @param int $afterId Cursor posting identifier of a previous page, 0 for the first page
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceLedgerPage, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>|JSONResponse<Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{'Retry-After': string}>
     *
     * 200: Page of ledger rows with exact decimal-string amounts
     * 403: Capability reports.read denied or module disabled
     * 404: Workspace, module or account not found
     * 409: The ledger changed since the snapshot was taken
     * 422: Invalid date, period or cursor
     * 429: Ledger report budget exhausted, retry after the Retry-After seconds
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/general-ledger')]
    public function generalLedger(int $spaceId, int $accountId, string $from, string $through,
        string $snapshot = '', string $afterDate = '', int $afterId = 0): JSONResponse {
        return $this->respond(fn() => $this->generalLedger->page(
            $spaceId, $accountId, $from, $through, $snapshot, $afterDate, $afterId));
    }

    /**
     * Read one export page of the general ledger of an account
     *
     * @param int $spaceId Workspace identifier
     * @param int $accountId Ledger account identifier
     * @param string $from Inclusive start date (YYYY-MM-DD)
     * @param string $through Inclusive end date (YYYY-MM-DD)
     * @param string $snapshot Snapshot fingerprint of the ledger page being exported (required)
     * @param string $afterDate Cursor date of a previous page, empty for the first page
     * @param int $afterId Cursor posting identifier of a previous page, 0 for the first page
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceLedgerPage, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>|JSONResponse<Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{'Retry-After': string}>
     *
     * 200: Export page of ledger rows with exact decimal-string amounts
     * 403: Capability reports.export denied or module disabled
     * 404: Workspace, module or account not found
     * 409: The ledger changed since the snapshot was taken
     * 422: Invalid date, period, cursor or empty snapshot
     * 429: Ledger report budget exhausted, retry after the Retry-After seconds
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/general-ledger/export')]
    public function generalLedgerExport(int $spaceId, int $accountId, string $from, string $through,
        string $snapshot, string $afterDate = '', int $afterId = 0): JSONResponse {
        return $this->respond(function () use ($spaceId, $accountId, $from, $through, $snapshot, $afterDate, $afterId): array {
            if ($snapshot === '') {
                throw new DomainException('invalid_cursor');
            }
            return $this->generalLedger->page($spaceId, $accountId, $from, $through, $snapshot, $afterDate, $afterId, true);
        });
    }

    /**
     * Get one posted journal with both posted sides
     *
     * @param int $spaceId Workspace identifier
     * @param int $journalId Posted journal identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceLedgerJournal, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Journal and its postings
     * 403: Capability reports.read or ledger.read denied, or module disabled
     * 404: Workspace, module or journal not found
     * 422: Unsupported currency
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/general-ledger/journals/{journalId}')]
    public function generalLedgerJournal(int $spaceId, int $journalId): JSONResponse {
        return $this->respond(fn() => $this->generalLedger->journal($spaceId, $journalId));
    }

    private function respond(callable $operation): JSONResponse {
        try {
            return new JSONResponse($operation());
        } catch (DomainException $exception) {
            $code = $exception->getMessage();
            if ($code === 'ledger_report_busy') {
                $response = new JSONResponse(['error' => $code], 429);
                $response->addHeader('Retry-After', '5');
                return $response;
            }
            return new JSONResponse(['error' => $code], match ($code) {
                'module_not_found', 'space_not_found', 'bank_account_not_found',
                'account_not_found', 'journal_not_found' => 404,
                'ledger_report_changed' => 409,
                'module_disabled', 'permission_denied' => 403,
                default => 422,
            });
        }
    }
}
