<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Reports\FinancialStatementService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Financial statements (reports module, reports.read).
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceBalanceSheet from ResponseDefinitions
 * @psalm-import-type LibreFinanceCashFlowStatement from ResponseDefinitions
 * @psalm-import-type LibreFinanceEquityChanges from ResponseDefinitions
 * @psalm-import-type LibreFinanceIncomeStatement from ResponseDefinitions
 */
final class FinancialStatementController extends ApiController {
    public function __construct(string $appName, IRequest $request, private FinancialStatementService $statements) {
        parent::__construct($appName, $request);
    }

    /**
     * Get the statement of financial position at a date
     *
     * Read-only, in exact functional minor units with natural signs (assets as
     * debit balances, liabilities and equity as credit balances). The result
     * of a year not yet closed is a computed equity line; memorandum and other
     * accounts are listed apart and never enter the totals.
     *
     * @param int $spaceId Workspace identifier
     * @param string $date Inclusive date (YYYY-MM-DD)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBalanceSheet, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Statement with sections by account nature
     * 401: Authentication required
     * 403: Capability reports.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid date
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/balance-sheet')]
    public function balanceSheet(int $spaceId, string $date = ''): JSONResponse {
        return $this->respond(fn () => $this->statements->balanceSheet($spaceId, $date));
    }

    /**
     * Get the income statement of a period
     *
     * Read-only movement of result accounts by hierarchy, revenue as credit
     * and expenses as debit movement. Year-end closing journals and their
     * reversals are left out, so a closed year still shows its result.
     *
     * @param int $spaceId Workspace identifier
     * @param string $from Inclusive start date (YYYY-MM-DD)
     * @param string $to Inclusive end date (YYYY-MM-DD; at most ten years)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceIncomeStatement, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Revenue and expense sections and the net result
     * 401: Authentication required
     * 403: Capability reports.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid date or period
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/income-statement')]
    public function incomeStatement(int $spaceId, string $from = '', string $to = ''): JSONResponse {
        return $this->respond(fn () => $this->statements->incomeStatement($spaceId, $from, $to));
    }

    /**
     * Get the statement of changes in equity of a period
     *
     * Read-only, as credit amounts. Every equity account goes from its opening
     * to its closing balance through what year-end closings brought to it and
     * its other movements. The result not closed yet is a line of its own, so
     * the totals match the equity of the balance sheet at both dates.
     *
     * @param int $spaceId Workspace identifier
     * @param string $from Inclusive start date (YYYY-MM-DD)
     * @param string $to Inclusive end date (YYYY-MM-DD; at most ten years)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceEquityChanges, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Equity accounts, the result not closed yet and the totals
     * 401: Authentication required
     * 403: Capability reports.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid date or period
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/equity-changes')]
    public function equityChanges(int $spaceId, string $from = '', string $to = ''): JSONResponse {
        return $this->respond(fn () => $this->statements->equityChanges($spaceId, $from, $to));
    }

    /**
     * Get the cash flow statement of a period by the indirect method
     *
     * Read-only. Starts from the result of the period and adds the movement
     * of every other account to its activity (operating, investing or
     * financing); a positive amount brings cash in. Cash is every bank or cash
     * account. Year-end closing journals are left out.
     *
     * @param int $spaceId Workspace identifier
     * @param string $from Inclusive start date (YYYY-MM-DD)
     * @param string $to Inclusive end date (YYYY-MM-DD; at most ten years)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCashFlowStatement, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Activities, opening and closing cash
     * 401: Authentication required
     * 403: Capability reports.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid date or period
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/cash-flow-statement')]
    public function cashFlowStatement(int $spaceId, string $from = '', string $to = ''): JSONResponse {
        return $this->respond(fn () => $this->statements->cashFlowStatement($spaceId, $from, $to));
    }
}
