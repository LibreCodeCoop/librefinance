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
use OCA\LibreFinance\Domain\Reports\AgeingReportService;
use OCA\LibreFinance\Domain\Reports\GeneralLedgerService;
use OCA\LibreFinance\Domain\Reports\MigrationControlTotalsService;
use OCA\LibreFinance\Domain\Reports\LedgerControlService;
use OCA\LibreFinance\Domain\Reports\AuditInconsistenciesService;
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
 * @psalm-import-type LibreFinanceLedgerControls from ResponseDefinitions
 * @psalm-import-type LibreFinanceAuditInconsistencies from ResponseDefinitions
 * @psalm-import-type LibreFinanceAgeingSummary from ResponseDefinitions
 * @psalm-import-type LibreFinanceAgeingDetail from ResponseDefinitions
 * @psalm-import-type LibreFinanceMigrationControlTotals from ResponseDefinitions
 */
final class ReportController extends Controller {
    public function __construct(string $appName, IRequest $request, private FinanceApi $finance,
        private GeneralLedgerService $generalLedger, private AgeingReportService $ageing,
        private MigrationControlTotalsService $controlTotals,
        private LedgerControlService $ledgerControls,
        private AuditInconsistenciesService $auditInconsistencies) {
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
     * Get exact destination ledger controls and one page of account balances
     *
     * Read-only. Debit is the sum of positive posted amounts and credit the
     * absolute sum of negative posted amounts, in the functional currency. The
     * cutoff labels the inclusive effective date (its UTC end of day); no
     * transaction timestamp is converted. An unavailable total is omitted, never
     * zero. Matching totals alone do not prove source coverage or accounting
     * equivalence.
     *
     * @param int $spaceId Workspace identifier
     * @param string $effectiveOn Inclusive effective date (YYYY-MM-DD)
     * @param string $cutoff Optional expected cutoff label (YYYY-MM-DDT23:59:59Z); a different one is rejected
     * @param string $continuation Opaque continuation of a previous page, empty for the first page
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceLedgerControls, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>|JSONResponse<Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{'Retry-After': string}>
     *
     * 200: Controls and a deterministic page of account balances at the cutoff
     * 403: Capability reports.read denied or module disabled
     * 404: Workspace or module not found
     * 409: The ledger changed since the continuation was issued
     * 422: Invalid date, incompatible cutoff or invalid continuation
     * 429: Ledger report budget exhausted, retry after the Retry-After seconds
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/ledger-controls')]
    public function ledgerControls(int $spaceId, string $effectiveOn, string $cutoff = '',
        string $continuation = ''): JSONResponse {
        return $this->respond(fn() => $this->ledgerControls->controls($spaceId, $effectiveOn, $cutoff, $continuation));
    }

    /**
     * Audit authoritative records for inconsistencies (read-only)
     *
     * Checks categories, documents, settlements, fiscal periods and bank lines
     * against authoritative records. Tax postings, statement balances, member
     * capital and the annual reserve are reported as unsupported because the
     * repository defines no source or policy for them. A check whose evidence is
     * truncated, overflowing or not readable by the caller is unverified, never
     * clean. Findings on entities the caller cannot read are omitted. Nothing is
     * written or repaired.
     *
     * @param int $spaceId Workspace identifier
     * @param string $snapshot Fingerprint of a previous result, empty for none
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAuditInconsistencies, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>|JSONResponse<Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{'Retry-After': string}>
     *
     * 200: Checks, findings with evidence and permission-checked drill-down references
     * 403: Capability reports.read denied or module disabled
     * 404: Workspace or module not found
     * 409: The authoritative records changed since the snapshot was taken
     * 422: Invalid snapshot fingerprint
     * 429: Ledger report budget exhausted, retry after the Retry-After seconds
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/audit-inconsistencies')]
    public function auditInconsistencies(int $spaceId, string $snapshot = ''): JSONResponse {
        return $this->respond(fn() => $this->auditInconsistencies->report($spaceId, $snapshot));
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

    /**
     * Get the management ageing of payables or receivables as of a cutoff date
     *
     * Buckets are inclusive days past due: not due (0 or fewer), 1-30, 31-60,
     * 61-90 and over 90. Outstanding is the original amount minus only the
     * settlements paid on or before the cutoff. Cancelled titles and titles
     * without complete settlement evidence are reported as unavailable, never
     * as a verified zero balance. Currencies are never converted or mixed.
     *
     * @param int $spaceId Workspace identifier
     * @param string $asOf Cutoff date (YYYY-MM-DD)
     * @param string $direction payable or receivable
     * @param int $partyId Optional contact filter (0 means all)
     * @param string $currency Optional ISO currency filter (empty means all)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAgeingSummary, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>|JSONResponse<Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{'Retry-After': string}>
     *
     * 200: Exact bucket totals per currency
     * 403: Capability obligations.read denied or module disabled
     * 404: Workspace, module or party not found
     * 422: Invalid date, direction, currency or oversized scope
     * 429: Report budget exhausted, retry after the Retry-After seconds
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/ageing-report')]
    public function ageing(int $spaceId, string $asOf, string $direction, int $partyId = 0,
        string $currency = ''): JSONResponse {
        return $this->respond(fn() => $this->ageing->summary($spaceId, $asOf, $direction, $partyId, $currency));
    }

    /**
     * Read one page of ageing drill-down rows, ordered by obligation identifier
     *
     * @param int $spaceId Workspace identifier
     * @param string $asOf Cutoff date (YYYY-MM-DD)
     * @param string $direction payable or receivable
     * @param int $partyId Optional contact filter (0 means all)
     * @param string $currency Optional ISO currency filter (empty means all)
     * @param string $afterId Cursor: only obligations with a greater identifier
     * @param string $limit Page size, 1 to 50 (validated: 422 outside the range)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAgeingDetail, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>|JSONResponse<Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{'Retry-After': string}>
     *
     * 200: Page of obligations with their ageing state at the cutoff
     * 403: Capability obligations.read denied or module disabled
     * 404: Workspace, module or party not found
     * 422: Invalid date, direction, currency, cursor or limit
     * 429: Report budget exhausted, retry after the Retry-After seconds
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/ageing-report/detail')]
    public function ageingDetail(int $spaceId, string $asOf, string $direction, int $partyId = 0,
        string $currency = '', string $afterId = '0', string $limit = '50'): JSONResponse {
        return $this->respond(fn() => $this->ageing->detail(
            $spaceId, $asOf, $direction, $partyId, $currency,
            $this->boundedInt($afterId, 'invalid_cursor'), $this->boundedInt($limit, 'invalid_limit')));
    }

    /**
     * Read one export page of the ageing report with the same scope and cutoff
     *
     * @param int $spaceId Workspace identifier
     * @param string $asOf Cutoff date (YYYY-MM-DD)
     * @param string $direction payable or receivable
     * @param int $partyId Optional contact filter (0 means all)
     * @param string $currency Optional ISO currency filter (empty means all)
     * @param string $afterId Cursor: only obligations with a greater identifier
     * @param string $limit Page size, 1 to 250 (validated: 422 outside the range)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAgeingDetail, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>|JSONResponse<Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{'Retry-After': string}>
     *
     * 200: Export page of obligations with their ageing state at the cutoff
     * 403: Capability reports.export or obligations.read denied, or module disabled
     * 404: Workspace, module or party not found
     * 422: Invalid date, direction, currency, cursor or limit
     * 429: Report budget exhausted, retry after the Retry-After seconds
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/ageing-report/export')]
    public function ageingExport(int $spaceId, string $asOf, string $direction, int $partyId = 0,
        string $currency = '', string $afterId = '0', string $limit = '250'): JSONResponse {
        return $this->respond(fn() => $this->ageing->detail(
            $spaceId, $asOf, $direction, $partyId, $currency,
            $this->boundedInt($afterId, 'invalid_cursor'), $this->boundedInt($limit, 'invalid_limit'), true));
    }

    /**
     * Get read-only migration control totals of a workspace at an explicit cutoff
     *
     * Returns exact receivable_outstanding and payable_outstanding minor-unit
     * strings per workspace, currency and scale, in the shape the control total
     * comparator consumes. Directions are never netted and currencies never
     * summed. Only settlements paid on or before the cutoff count. A control
     * with unverified evidence (imported balances without dated settlements,
     * incomplete history, cancellation without an effective date) is omitted
     * and listed in the bounded diagnostics, never reported as zero.
     *
     * @param int $spaceId Workspace identifier
     * @param string $cutoff Comparator cutoff as UTC midnight (YYYY-MM-DDT00:00:00Z); the day is inclusive
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceMigrationControlTotals, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>|JSONResponse<Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{'Retry-After': string}>
     *
     * 200: Exact control totals and bounded unverified diagnostics
     * 403: Capability reports.read or obligations.read denied, or module disabled
     * 404: Workspace or module not found
     * 422: Invalid cutoff or oversized scope
     * 429: Report budget exhausted, retry after the Retry-After seconds
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/migration-control-totals')]
    public function migrationControlTotals(int $spaceId, string $cutoff): JSONResponse {
        return $this->respond(fn() => $this->controlTotals->controls($spaceId, $cutoff));
    }

    private function boundedInt(string $value, string $error): int {
        if (!preg_match('/^[0-9]{1,18}$/', $value)) {
            throw new DomainException($error);
        }
        return (int)$value;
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
                'account_not_found', 'journal_not_found', 'contact_not_found' => 404,
                'ledger_report_changed' => 409,
                'module_disabled', 'permission_denied' => 403,
                default => 422,
            });
        }
    }
}
