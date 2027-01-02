<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Budgets\BudgetService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Yearly budgets by month and category, and their comparison with actual amounts.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceBudgetList from ResponseDefinitions
 * @psalm-import-type LibreFinanceBudgetDetail from ResponseDefinitions
 * @psalm-import-type LibreFinanceBudgetComparison from ResponseDefinitions
 * @psalm-import-type LibreFinanceBudgetEffect from ResponseDefinitions
 */
final class BudgetController extends ApiController {
    private const STATUS = ['budget_not_found' => 404, 'dimension_definition_not_found' => 404, 'invoice_not_found' => 404, 'budget_approved' => 409,
        'budget_draft_exists' => 409, 'dimension_definition_archived' => 409, 'ledger_report_changed' => 409,
        'ledger_report_busy' => 429, 'ledger_report_budget_exceeded' => 429];

    public function __construct(string $appName, IRequest $request, private BudgetService $budgets) {
        parent::__construct($appName, $request);
    }

    private function run(callable $callback, int $status = 200): JSONResponse {
        $response = $this->respond($callback, $status);
        $code = $response->getStatus() === 422 ? (string)($response->getData()['error'] ?? '') : '';
        return isset(self::STATUS[$code]) ? new JSONResponse($response->getData(), self::STATUS[$code]) : $response;
    }

    /**
     * Budgets of the workspace, newest first, with replaced versions
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBudgetList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Budgets
     * 401: Authentication required
     * 403: Capability reports.read denied
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/budgets')]
    public function index(int $spaceId): JSONResponse {
        return $this->run(fn() => $this->budgets->list($spaceId));
    }

    /**
     * Start a draft budget of twelve months, empty or copied
     *
     * @param int $spaceId Workspace identifier
     * @param string $firstMonth First month (Y-m)
     * @param string $label Name, 1 to 120 characters
     * @param int $dimensionId Dimension that divides the budget; 0 for categories only
     * @param int $warnPercent Percentage of the budget, 1 to 100, from which an expense is marked
     * @param string $copyFrom Empty, current (approved budget of the same year), previous_budget or previous_actual (the year before)
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceBudgetDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{}>
     *
     * 201: Draft
     * 401: Authentication required
     * 403: Capability reports.manage denied
     * 404: Workspace or dimension not found
     * 409: There is already a draft of that year and dimension, or the dimension is archived
     * 422: Invalid value, or nothing to copy
     * 429: Too many reports at once
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/budgets')]
    public function create(int $spaceId, string $firstMonth, string $label, int $dimensionId = 0, int $warnPercent = 80,
        string $copyFrom = ''): JSONResponse {
        return $this->run(fn() => $this->budgets->create($spaceId, $firstMonth, $label, $dimensionId, $warnPercent, $copyFrom), 201);
    }

    /**
     * One budget with its lines
     *
     * @param int $spaceId Workspace identifier
     * @param int $budgetId Budget identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBudgetDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Budget; a month without a line has no budget
     * 401: Authentication required
     * 403: Capability reports.read denied
     * 404: Workspace or budget not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/budgets/{budgetId}')]
    public function show(int $spaceId, int $budgetId): JSONResponse {
        return $this->run(fn() => $this->budgets->show($spaceId, $budgetId));
    }

    /**
     * Change a draft; months that are not sent stay as they are
     *
     * @param int $spaceId Workspace identifier
     * @param int $budgetId Budget identifier
     * @param int $expectedRevision Revision last read
     * @param string $label Name, 1 to 120 characters
     * @param int $warnPercent Percentage of the budget, 1 to 100, from which an expense is marked
     * @param list<array{categoryId: int, valueId?: ?int, month: string, amountMinor: ?int}> $lines Months to set, in minor units; a null amount removes the budget of that month
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBudgetDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Draft as saved
     * 401: Authentication required
     * 403: Capability reports.manage denied
     * 404: Workspace or budget not found
     * 409: Approved budgets do not change, or someone changed the draft meanwhile
     * 422: Invalid line, category or dimension value
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/budgets/{budgetId}')]
    public function update(int $spaceId, int $budgetId, int $expectedRevision, string $label, int $warnPercent, array $lines = []): JSONResponse {
        return $this->run(fn() => $this->budgets->update($spaceId, $budgetId, $expectedRevision, $label, $warnPercent, array_values($lines)));
    }

    /**
     * Approve a draft; it never changes again and replaces the former version, which is kept
     *
     * @param int $spaceId Workspace identifier
     * @param int $budgetId Budget identifier
     * @param int $expectedRevision Revision last read
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBudgetDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Approved budget
     * 401: Authentication required
     * 403: Capability reports.manage denied
     * 404: Workspace or budget not found
     * 409: Already approved, or changed meanwhile
     * 422: The draft is empty
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/budgets/{budgetId}/approve')]
    public function approve(int $spaceId, int $budgetId, int $expectedRevision): JSONResponse {
        return $this->run(fn() => $this->budgets->approve($spaceId, $budgetId, $expectedRevision));
    }

    /**
     * Delete a draft
     *
     * @param int $spaceId Workspace identifier
     * @param int $budgetId Budget identifier
     * @param int $expectedRevision Revision last read
     * @return JSONResponse<Http::STATUS_OK, array{id: int, deleted: bool}, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: Deleted
     * 401: Authentication required
     * 403: Capability reports.manage denied
     * 404: Workspace or budget not found
     * 409: Approved budgets are kept, or changed meanwhile
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/budgets/{budgetId}')]
    public function delete(int $spaceId, int $budgetId, int $expectedRevision): JSONResponse {
        return $this->run(fn() => $this->budgets->delete($spaceId, $budgetId, $expectedRevision));
    }

    /**
     * A budget beside the actual amounts of the financial summary
     *
     * @param int $spaceId Workspace identifier
     * @param int $budgetId Budget identifier
     * @param string $basis accrual or cash; only accrual when the budget has a dimension
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBudgetComparison, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{}>
     *
     * 200: Comparison in the currency of the budget; a month without a budget has null budget, difference and percentage
     * 401: Authentication required
     * 403: Capability reports.read denied
     * 404: Workspace or budget not found
     * 409: The ledger changed while it was read
     * 422: Invalid basis, or too many categories
     * 429: Too many reports at once
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/budgets/{budgetId}/comparison')]
    public function comparison(int $spaceId, int $budgetId, string $basis = 'accrual'): JSONResponse {
        return $this->run(fn() => $this->budgets->comparison($spaceId, $budgetId, $basis));
    }

    /**
     * What confirming a draft bill does to the approved budget
     *
     * For information before confirming: it changes and blocks nothing.
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Draft bill
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBudgetEffect, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{}>
     *
     * 200: Effect in the month of its due date, or null when there is nothing to compare
     * 401: Authentication required
     * 403: Capability reports.read or invoice.read denied
     * 404: Workspace or document not found
     * 409: The ledger changed while it was read
     * 429: Too many reports at once
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/budgets/bill-effect/{invoiceId}')]
    public function effect(int $spaceId, int $invoiceId): JSONResponse {
        return $this->run(fn() => $this->budgets->effect($spaceId, $invoiceId));
    }
}
