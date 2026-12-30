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
use OCA\LibreFinance\Domain\Reports\FinancialSummaryService;
use OCA\LibreFinance\Domain\Reports\GeneralLedgerService;
use OCA\LibreFinance\Domain\Reports\JournalBookService;
use OCA\LibreFinance\Domain\Reports\CutoverReconciliationService;
use OCA\LibreFinance\Domain\Reports\MigrationControlTotalsService;
use OCA\LibreFinance\Domain\Reports\LedgerControlService;
use OCA\LibreFinance\Domain\Reports\MemberCapitalPositionService;
use OCA\LibreFinance\Domain\Reports\MemberEquityReportService;
use OCA\LibreFinance\Domain\Reports\AuditInconsistenciesService;
use OCA\LibreFinance\Domain\Reports\ProjectedCashFlowService;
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
 * @psalm-import-type LibreFinanceProjectedCashFlow from ResponseDefinitions
 * @psalm-import-type LibreFinanceLedgerPage from ResponseDefinitions
 * @psalm-import-type LibreFinanceLedgerJournal from ResponseDefinitions
 * @psalm-import-type LibreFinanceJournalBook from ResponseDefinitions
 * @psalm-import-type LibreFinanceLedgerControls from ResponseDefinitions
 * @psalm-import-type LibreFinanceAuditInconsistencies from ResponseDefinitions
 * @psalm-import-type LibreFinanceAgeingSummary from ResponseDefinitions
 * @psalm-import-type LibreFinanceAgeingDetail from ResponseDefinitions
 * @psalm-import-type LibreFinanceMigrationControlTotals from ResponseDefinitions
 * @psalm-import-type LibreFinanceCutoverReconciliation from ResponseDefinitions
 * @psalm-import-type LibreFinanceMemberEquitySummary from ResponseDefinitions
 * @psalm-import-type LibreFinanceMemberEquityPostings from ResponseDefinitions
 * @psalm-import-type LibreFinanceMemberEquityAttribution from ResponseDefinitions
 * @psalm-import-type LibreFinanceFinancialSummary from ResponseDefinitions
 * @psalm-import-type LibreFinanceFinancialSummaryDetail from ResponseDefinitions
 */
final class ReportController extends Controller {
    public function __construct(string $appName, IRequest $request, private FinanceApi $finance,
        private GeneralLedgerService $generalLedger, private JournalBookService $journalBook, private AgeingReportService $ageing,
        private MigrationControlTotalsService $controlTotals,
        private LedgerControlService $ledgerControls, private MemberEquityReportService $memberEquity,
        private FinancialSummaryService $summaries, private CutoverReconciliationService $cutover,
        private AuditInconsistenciesService $auditInconsistencies,
        private MemberCapitalPositionService $memberCapital,
        private ProjectedCashFlowService $projectedCashFlow) {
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
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAuditInconsistencies, array{}>|JSONResponse<Http::STATUS_BAD_REQUEST, list<empty>, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>|JSONResponse<Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{'Retry-After': string}>
     *
     * 200: Checks, findings with evidence and permission-checked drill-down references
     * 400: Non-string snapshot parameter rejected by the request dispatcher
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
     * Get the projected monthly cash flow from open titles and draft documents
     *
     * Open and partially settled payables and receivables count by due date for
     * their outstanding amount; draft sales and purchase documents are reported
     * apart. Items already past due are listed as overdue and kept out of the
     * projected balance. The opening balance is the realized bank balance.
     *
     * @param int $spaceId Workspace identifier
     * @param string $asOf Reference date (YYYY-MM-DD, today or later), empty for today
     * @param int $months Number of months to project, from the reference month (1-24)
     * @param bool $includeDrafts Whether draft documents are part of the projection
     * @param bool $includeScheduled Whether approved recurrences not generated yet are part of the projection
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceProjectedCashFlow, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Opening balance, overdue items, monthly projection and the items behind it
     * 403: Capability reports.read or obligations.read denied, or module disabled
     * 404: Workspace or module not found
     * 422: Invalid or past date, period, too many upcoming items or money overflow
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/projected-cash-flow')]
    public function projectedCashFlow(int $spaceId, string $asOf = '', int $months = 6,
        bool $includeDrafts = true, bool $includeScheduled = true): JSONResponse {
        return $this->respond(fn() =>
            $this->projectedCashFlow->projection($spaceId, $asOf, $months, $includeDrafts, $includeScheduled));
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
     * Read one page of the journal book of a period
     *
     * Every posted entry in date order with all its debits and credits,
     * including reversals and year-end closings. The number of an entry is its
     * position in the period.
     *
     * @param int $spaceId Workspace identifier
     * @param string $from Inclusive start date (YYYY-MM-DD)
     * @param string $through Inclusive end date (YYYY-MM-DD)
     * @param string $snapshot Snapshot fingerprint of a previous page, empty for the first page
     * @param string $afterDate Cursor date of a previous page, empty for the first page
     * @param int $afterId Cursor journal identifier of a previous page, 0 for the first page
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceJournalBook, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>|JSONResponse<Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{'Retry-After': string}>
     *
     * 200: Page of entries with exact decimal-string amounts and the totals of the period
     * 401: Authentication required
     * 403: Capability reports.read or ledger.read denied, or module disabled
     * 404: Workspace or module not found
     * 409: The ledger changed since the snapshot was taken
     * 422: Invalid date, period or cursor
     * 429: Ledger report budget exhausted, retry after the Retry-After seconds
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/journal-book')]
    public function journalBook(int $spaceId, string $from = '', string $through = '', string $snapshot = '',
        string $afterDate = '', int $afterId = 0): JSONResponse {
        return $this->respond(fn () => $this->journalBook->page($spaceId, $from, $through, $snapshot, $afterDate, $afterId));
    }

    /**
     * Read one export page of the journal book of a period
     *
     * @param int $spaceId Workspace identifier
     * @param string $from Inclusive start date (YYYY-MM-DD)
     * @param string $through Inclusive end date (YYYY-MM-DD)
     * @param string $snapshot Snapshot fingerprint of a previous page being exported (required)
     * @param string $afterDate Cursor date of a previous page, empty for the first page
     * @param int $afterId Cursor journal identifier of a previous page, 0 for the first page
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceJournalBook, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>|JSONResponse<Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{'Retry-After': string}>
     *
     * 200: Page of entries with exact decimal-string amounts and the totals of the period
     * 401: Authentication required
     * 403: Capability reports.export or ledger.read denied, or module disabled
     * 404: Workspace or module not found
     * 409: The ledger changed since the snapshot was taken
     * 422: Invalid date, period or cursor
     * 429: Ledger report budget exhausted, retry after the Retry-After seconds
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/journal-book/export')]
    public function journalBookExport(int $spaceId, string $from, string $through, string $snapshot,
        string $afterDate = '', int $afterId = 0): JSONResponse {
        return $this->respond(function () use ($spaceId, $from, $through, $snapshot, $afterDate, $afterId): array {
            if ($snapshot === '') {
                throw new DomainException('invalid_cursor');
            }
            return $this->journalBook->page($spaceId, $from, $through, $snapshot, $afterDate, $afterId, true);
        });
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
     * @param bool $openOnly Only titles with an outstanding or unproven balance at the cutoff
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
        string $currency = '', string $afterId = '0', string $limit = '50', bool $openOnly = false): JSONResponse {
        return $this->respond(fn() => $this->ageing->detail(
            $spaceId, $asOf, $direction, $partyId, $currency,
            $this->boundedInt($afterId, 'invalid_cursor'), $this->boundedInt($limit, 'invalid_limit'), false, $openOnly));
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
     * @param bool $includeBankClosing Also return the independent ledger bank_closing_balance control; the default false keeps receivable and payable only. The control is omitted when the ledger has no posted bank postings up to the cutoff, and when the evidence is unverified (an unverified_control diagnostic carries the reason); absence is never zero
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
    public function migrationControlTotals(int $spaceId, string $cutoff, bool $includeBankClosing = false): JSONResponse {
        return $this->respond(fn() => $this->controlTotals->controls($spaceId, $cutoff, $includeBankClosing));
    }

    /**
     * Reconcile independently supplied source control totals with the destination at a cutover
     *
     * Read-only (POST only carries the source totals; nothing is written). Compares
     * receivable_outstanding, payable_outstanding, ledger_debit_total and
     * ledger_credit_total of the explicit source and destination workspace
     * pairing, currency, scale and UTC-midnight cutoff (its calendar day is
     * inclusive for every control). Each control is matched, different or
     * unverified; a missing source or destination total is unverified, never
     * zero. Matching proves only the four declared controls, not source
     * coverage, attestation or accounting equivalence.
     *
     * @param int $spaceId Destination workspace identifier
     * @param string $sourceWorkspaceId Identifier of the source workspace the totals belong to
     * @param string $currency ISO currency of every control; must be the destination functional currency
     * @param string $scale Currency precision of the minor units as a canonical integer string (0 to 9); must equal the registered precision
     * @param string $cutoff Cutoff as UTC midnight (YYYY-MM-DDT00:00:00Z); the day is inclusive
     * @param list<array{name: string, minor: string}> $sourceControls Source totals as canonical non-negative minor-unit strings (at most 4)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCutoverReconciliation, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>|JSONResponse<Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{'Retry-After': string}>
     *
     * 200: Per-control matched, different or unverified result
     * 403: Capability reports.read or obligations.read denied, or module disabled
     * 404: Workspace or module not found
     * 409: The ledger changed while the totals were read
     * 422: Invalid or incompatible workspace, currency, scale, cutoff or source totals
     * 429: Report budget exhausted, retry after the Retry-After seconds
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/cutover-reconciliation')]
    public function cutoverReconciliation(int $spaceId, string $sourceWorkspaceId = '', string $currency = '',
        string $scale = '', string $cutoff = '', array $sourceControls = []): JSONResponse {
        return $this->respond(fn() => $this->cutover->reconcile(
            $spaceId, $sourceWorkspaceId, $currency, $scale, $cutoff, $sourceControls));
    }

    /**
     * Get member capital and reserve totals by member and competence month
     *
     * Read-only and built only from explicit member attribution evidence, never
     * from a description, payment date or ledger category. Amounts are the exact
     * credit-positive minor-unit effect on member equity (integralization and
     * retention positive, refund negative). A production source takes priority over
     * an annual supplement of the same member, month and classification without
     * double counting. Equity postings without attribution and attributions that
     * cannot be verified are listed as unresolved, never guessed or counted as zero.
     *
     * @param int $spaceId Workspace identifier
     * @param int $year Competence year (2000 to 2100)
     * @param int $contactId Optional member contact filter (0 means all)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceMemberEquitySummary, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>|JSONResponse<Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{'Retry-After': string}>
     *
     * 200: Member totals, unresolved attribution and unavailable controls
     * 403: Capability reports.read denied or module disabled
     * 404: Workspace, module or member not found
     * 409: Attribution changed while the report was being read; apply it again
     * 422: Invalid year or filter, or oversized scope
     * 429: Ledger report budget exhausted, retry after the Retry-After seconds
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/member-equity')]
    public function memberEquity(int $spaceId, int $year, int $contactId = 0): JSONResponse {
        return $this->respond(fn() => $this->memberEquity->summary($spaceId, $year, $contactId));
    }

    /**
     * List imported member capital positions (cota parte): subscribed, paid in and unpaid per member
     *
     * Each position was posted as one historical journal and attributed to the member, so the member's net
     * capital in the member equity report is the paid-in amount. Read-only; amounts are exact minor-unit
     * strings and the totals cover the whole workspace.
     *
     * @param int $spaceId Workspace identifier
     * @param string $afterId Cursor: only positions with a greater identifier
     * @param string $limit Page size, 1 to 200 (validated: 422 outside the range)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceMemberCapitalPositionList, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of positions and workspace totals
     * 403: Capability reports.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid cursor or limit
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/member-capital/positions')]
    public function memberCapitalPositions(int $spaceId, string $afterId = '0', string $limit = '200'): JSONResponse {
        return $this->respond(fn() => $this->memberCapital->list($spaceId,
            $this->boundedInt($afterId, 'invalid_cursor'), $this->boundedInt($limit, 'invalid_limit')));
    }

    /**
     * Read one page of member equity drill-down rows with their source postings and evidence
     *
     * @param int $spaceId Workspace identifier
     * @param int $year Competence year (2000 to 2100)
     * @param int $contactId Optional member contact filter (0 means all)
     * @param int $month Optional competence month, 1 to 12 (0 means all)
     * @param string $classification Optional capital or reserve (empty means both)
     * @param string $afterId Cursor: only attributions with a greater identifier
     * @param string $limit Page size, 1 to 50 (validated: 422 outside the range)
     * @param string $snapshot Fingerprint returned by the first page, required with a cursor
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceMemberEquityPostings, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>|JSONResponse<Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{'Retry-After': string}>
     *
     * 200: Page of attributed postings and whether each is counted
     * 403: Capability reports.read or ledger.read denied, or module disabled
     * 404: Workspace, module or member not found
     * 409: Attribution or evidence state changed since the first page
     * 422: Invalid year, filter, cursor or limit
     * 429: Ledger report budget exhausted, retry after the Retry-After seconds
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/member-equity/postings')]
    public function memberEquityPostings(int $spaceId, int $year, int $contactId = 0, int $month = 0,
        string $classification = '', string $afterId = '0', string $limit = '50', string $snapshot = ''): JSONResponse {
        return $this->respond(fn() => $this->memberEquity->postings($spaceId, $year, $contactId, $month,
            $classification, $this->boundedInt($afterId, 'invalid_cursor'), $this->boundedInt($limit, 'invalid_limit'),
            false, $snapshot));
    }

    /**
     * Read one export page of member equity rows (the client builds the CSV)
     *
     * @param int $spaceId Workspace identifier
     * @param int $year Competence year (2000 to 2100)
     * @param int $contactId Optional member contact filter (0 means all)
     * @param int $month Optional competence month, 1 to 12 (0 means all)
     * @param string $classification Optional capital or reserve (empty means both)
     * @param string $afterId Cursor: only attributions with a greater identifier
     * @param string $limit Page size, 1 to 250 (validated: 422 outside the range)
     * @param string $snapshot Fingerprint returned by the first page, required with a cursor
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceMemberEquityPostings, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>|JSONResponse<Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{'Retry-After': string}>
     *
     * 200: Export page of attributed postings
     * 403: Capability reports.export or ledger.read denied, or module disabled
     * 404: Workspace, module or member not found
     * 409: Attribution or evidence state changed since the first page
     * 422: Invalid year, filter, cursor or limit
     * 429: Ledger report budget exhausted, retry after the Retry-After seconds
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/member-equity/export')]
    public function memberEquityExport(int $spaceId, int $year, int $contactId = 0, int $month = 0,
        string $classification = '', string $afterId = '0', string $limit = '250', string $snapshot = ''): JSONResponse {
        return $this->respond(fn() => $this->memberEquity->postings($spaceId, $year, $contactId, $month,
            $classification, $this->boundedInt($afterId, 'invalid_cursor'), $this->boundedInt($limit, 'invalid_limit'),
            true, $snapshot));
    }

    /**
     * Record one explicit member equity attribution of an existing equity posting
     *
     * Requires reports.manage. The posting must be a posted equity posting in the
     * workspace currency and the evidence an active reference of the same workspace.
     * Nothing is inferred and the ledger is never changed.
     *
     * @param int $spaceId Workspace identifier
     * @param int $postingId Posted equity posting identifier
     * @param int $contactId Member contact identifier
     * @param int $year Competence year (2000 to 2100)
     * @param int $month Competence month, 1 to 12
     * @param string $classification capital or reserve
     * @param string $origin production or annual
     * @param string $evidenceId Active evidence reference of the workspace
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceMemberEquityAttribution, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Attribution recorded
     * 403: Capability reports.manage denied or module disabled
     * 404: Workspace, posting, member or evidence not found
     * 409: The posting is already attributed
     * 422: Invalid year, month, classification, origin or evidence reference
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/member-equity/attributions')]
    public function memberEquityAttribute(int $spaceId, int $postingId, int $contactId, int $year, int $month,
        string $classification, string $origin, string $evidenceId): JSONResponse {
        return $this->respond(fn() => $this->memberEquity->attribute($spaceId, $postingId, $contactId, $year,
            $month, $classification, $origin, $evidenceId));
    }

    /**
     * Get an income, expense, income/expense, profit-and-loss or tax summary
     *
     * Read-only, exact minor-unit decimal strings per currency, never converted
     * or mixed. The source is either posted ledger postings (ledger) or issued
     * invoices and bills (invoices); the two are never added together. A
     * reversal journal carries the opposite sign. Documents whose evidence is
     * incomplete are counted and their values omitted, never reported as zero.
     * Equivalence with any reference product is never claimed.
     *
     * @param int $spaceId Workspace identifier
     * @param string $report income, expense, income_expense, profit_loss or tax
     * @param string $from Inclusive start date (YYYY-MM-DD)
     * @param string $through Inclusive end date (YYYY-MM-DD)
     * @param string $basis accrual or cash
     * @param string $source ledger or invoices (empty selects ledger, or invoices for tax)
     * @param int $categoryId Optional ledger category filter (0 means all)
     * @param string $currency Optional ISO currency filter (empty means all)
     * @param int $partyId Optional contact filter for invoices (0 means all)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceFinancialSummary, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>|JSONResponse<Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{'Retry-After': string}>
     *
     * 200: Exact totals per currency with explicit limitations
     * 403: Capability reports.read or invoice.read denied, or module disabled
     * 404: Workspace, module, category or contact not found
     * 409: The records changed while the report was being read; retry
     * 422: Invalid report, basis, source, date, currency, filter or oversized scope
     * 429: Report budget exhausted, retry after the Retry-After seconds
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/financial-summary')]
    public function financialSummary(int $spaceId, string $report, string $from, string $through,
        string $basis = 'accrual', string $source = '', int $categoryId = 0, string $currency = '',
        int $partyId = 0): JSONResponse {
        return $this->respond(fn() => $this->summaries->summary(
            $spaceId, $report, $from, $through, $basis, $source, $categoryId, $currency, $partyId));
    }

    /**
     * Read one page of the rows contributing to a financial summary (drill-down)
     *
     * @param int $spaceId Workspace identifier
     * @param string $report income, expense, income_expense, profit_loss or tax
     * @param string $from Inclusive start date (YYYY-MM-DD)
     * @param string $through Inclusive end date (YYYY-MM-DD)
     * @param string $basis accrual or cash
     * @param string $source ledger or invoices (empty selects ledger, or invoices for tax)
     * @param int $categoryId Optional ledger category filter (0 means all)
     * @param string $currency Optional ISO currency filter (empty means all)
     * @param int $partyId Optional contact filter for invoices (0 means all)
     * @param string $snapshot Snapshot fingerprint of a previous page, empty for the first page
     * @param string $afterId Cursor: only rows with a greater identifier
     * @param string $limit Page size, 1 to 50 (validated: 422 outside the range)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceFinancialSummaryDetail, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>|JSONResponse<Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{'Retry-After': string}>
     *
     * 200: Page of contributing rows with exact decimal-string amounts
     * 403: Capability reports.read or invoice.read denied, or module disabled
     * 404: Workspace, module, category or contact not found
     * 409: The records changed since the snapshot was taken
     * 422: Invalid report, basis, source, date, currency, filter, cursor or limit
     * 429: Report budget exhausted, retry after the Retry-After seconds
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/financial-summary/detail')]
    public function financialSummaryDetail(int $spaceId, string $report, string $from, string $through,
        string $basis = 'accrual', string $source = '', int $categoryId = 0, string $currency = '',
        int $partyId = 0, string $snapshot = '', string $afterId = '0', string $limit = '50'): JSONResponse {
        return $this->respond(fn() => $this->summaries->detail(
            $spaceId, $report, $from, $through, $basis, $source, $categoryId, $currency, $partyId, $snapshot,
            $this->boundedInt($afterId, 'invalid_cursor'), $this->boundedInt($limit, 'invalid_limit')));
    }

    /**
     * Read one export page of a financial summary with the same scope
     *
     * @param int $spaceId Workspace identifier
     * @param string $report income, expense, income_expense, profit_loss or tax
     * @param string $from Inclusive start date (YYYY-MM-DD)
     * @param string $through Inclusive end date (YYYY-MM-DD)
     * @param string $snapshot Snapshot fingerprint of the summary being exported (required)
     * @param string $basis accrual or cash
     * @param string $source ledger or invoices (empty selects ledger, or invoices for tax)
     * @param int $categoryId Optional ledger category filter (0 means all)
     * @param string $currency Optional ISO currency filter (empty means all)
     * @param int $partyId Optional contact filter for invoices (0 means all)
     * @param string $afterId Cursor: only rows with a greater identifier
     * @param string $limit Page size, 1 to 250 (validated: 422 outside the range)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceFinancialSummaryDetail, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>|JSONResponse<Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{'Retry-After': string}>
     *
     * 200: Export page of contributing rows
     * 403: Capability reports.export or invoice.read denied, or module disabled
     * 404: Workspace, module, category or contact not found
     * 409: The records changed since the snapshot was taken
     * 422: Invalid report, basis, source, date, currency, filter, cursor, limit or empty snapshot
     * 429: Report budget exhausted, retry after the Retry-After seconds
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/financial-summary/export')]
    public function financialSummaryExport(int $spaceId, string $report, string $from, string $through,
        string $snapshot, string $basis = 'accrual', string $source = '', int $categoryId = 0,
        string $currency = '', int $partyId = 0, string $afterId = '0', string $limit = '250'): JSONResponse {
        return $this->respond(fn() => $this->summaries->detail(
            $spaceId, $report, $from, $through, $basis, $source, $categoryId, $currency, $partyId, $snapshot,
            $this->boundedInt($afterId, 'invalid_cursor'), $this->boundedInt($limit, 'invalid_limit'), true));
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
                'account_not_found', 'journal_not_found', 'contact_not_found',
                'posting_not_found', 'evidence_not_found', 'category_not_found' => 404,
                'ledger_report_changed', 'attribution_exists' => 409,
                'module_disabled', 'permission_denied' => 403,
                default => 422,
            });
        }
    }
}
