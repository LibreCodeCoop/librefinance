<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\FiscalPeriodService;
use OCA\LibreFinance\Service\YearEndClosingService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Accounting period definitions and closure. Defining or preparing a year never
 * blocks a posting; closing a period denies new postings dated inside it until
 * an explicit reopen. Every route requires capability workspace.configure.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceFiscalYearList from ResponseDefinitions
 * @psalm-import-type LibreFinanceFiscalYearResult from ResponseDefinitions
 * @psalm-import-type LibreFinanceFiscalPeriodResult from ResponseDefinitions
 * @psalm-import-type LibreFinanceFiscalLookup from ResponseDefinitions
 * @psalm-import-type LibreFinanceFiscalYearDeleted from ResponseDefinitions
 */
final class FiscalPeriodController extends ApiController {
    /** Error codes this controller refines beyond the shared ApiController map. */
    private const STATUS = [
        'fiscal_year_not_found' => 404,
        'fiscal_period_not_found' => 404,
        'fiscal_year_overlap' => 409,
        'fiscal_period_overlap' => 409,
        'fiscal_key_conflict' => 409,
        'fiscal_year_not_draft' => 409,
        'fiscal_year_not_prepared' => 409,
        'fiscal_period_closed' => 409,
        'fiscal_period_busy' => 409,
        'fiscal_period_already_closed' => 409,
        'fiscal_period_not_closed' => 409,
        'fiscal_year_has_closed_periods' => 409,
    ];

    public function __construct(string $appName, IRequest $request, private FiscalPeriodService $periods,
        private YearEndClosingService $closing) {
        parent::__construct($appName, $request);
    }

    private function run(callable $callback, int $status = 200): JSONResponse {
        $response = $this->respond($callback, $status);
        $data = $response->getData();
        if ($response->getStatus() === 422 && is_array($data) && isset(self::STATUS[(string)($data['error'] ?? '')])) {
            return new JSONResponse($data, self::STATUS[(string)$data['error']]);
        }
        return $response;
    }

    /**
     * List fiscal-year definitions with their periods
     *
     * @param int $spaceId Workspace identifier
     * @param int $afterId Cursor: only years with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceFiscalYearList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of up to 50 definitions; no posting is blocked by them
     * 401: Authentication required
     * 403: Capability workspace.configure denied
     * 404: Workspace not found
     * 409: State conflict
     * 422: Invalid cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/fiscal-years')]
    public function index(int $spaceId, int $afterId = 0): JSONResponse {
        return $this->run(fn() => $this->periods->list($spaceId, $afterId));
    }

    /**
     * Create a draft fiscal-year definition
     *
     * @param int $spaceId Workspace identifier
     * @param string $key Stable workspace-unique key
     * @param string $label Display label
     * @param string $startsOn Inclusive first day (YYYY-MM-DD)
     * @param string $endsOn Inclusive last day (YYYY-MM-DD)
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceFiscalYearResult, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Created draft definition; posting is not affected
     * 401: Authentication required
     * 403: Capability workspace.configure denied
     * 404: Workspace not found
     * 409: Overlap or key conflict
     * 422: Invalid key, label or dates
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/fiscal-years')]
    public function createYear(int $spaceId, string $key, string $label, string $startsOn, string $endsOn): JSONResponse {
        return $this->run(fn() => $this->periods->createYear($spaceId, $key, $label, $startsOn, $endsOn), 201);
    }

    /**
     * Edit a draft fiscal-year definition
     *
     * @param int $spaceId Workspace identifier
     * @param int $yearId Fiscal-year identifier
     * @param string $label Display label
     * @param string $startsOn Inclusive first day (YYYY-MM-DD)
     * @param string $endsOn Inclusive last day (YYYY-MM-DD)
     * @param int $expectedRevision Revision the client last read
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceFiscalYearResult, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Updated definition
     * 401: Authentication required
     * 403: Capability workspace.configure denied
     * 404: Workspace or year not found
     * 409: Stale revision, overlap or not a draft
     * 422: Invalid label, dates or periods outside the year
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/fiscal-years/{yearId}')]
    public function updateYear(int $spaceId, int $yearId, string $label, string $startsOn, string $endsOn,
        int $expectedRevision): JSONResponse {
        return $this->run(fn() => $this->periods->updateYear($spaceId, $yearId, $label, $startsOn, $endsOn, $expectedRevision));
    }

    /**
     * Delete a draft fiscal-year definition and its periods
     *
     * @param int $spaceId Workspace identifier
     * @param int $yearId Fiscal-year identifier
     * @param int $expectedRevision Required revision the client last read (at least 1); omitting it or sending a non-positive value returns 422 invalid_revision
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceFiscalYearDeleted, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Deleted
     * 401: Authentication required
     * 403: Capability workspace.configure denied
     * 404: Workspace or year not found
     * 409: Stale revision or not a draft
     * 422: Invalid revision
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/fiscal-years/{yearId}')]
    public function deleteYear(int $spaceId, int $yearId, ?int $expectedRevision): JSONResponse {
        return $this->run(fn() => $this->periods->deleteYear($spaceId, $yearId, $expectedRevision ?? 0));
    }

    /**
     * Mark a contiguous year ready for a later closure (no lock is applied)
     *
     * @param int $spaceId Workspace identifier
     * @param int $yearId Fiscal-year identifier
     * @param int $expectedRevision Revision the client last read
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceFiscalYearResult, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Prepared; posting remains unchanged
     * 401: Authentication required
     * 403: Capability workspace.configure denied
     * 404: Workspace or year not found
     * 409: Stale revision or not a draft
     * 422: Periods missing or not contiguous over the whole year
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/fiscal-years/{yearId}/prepare')]
    public function prepareYear(int $spaceId, int $yearId, int $expectedRevision): JSONResponse {
        return $this->run(fn() => $this->periods->prepareYear($spaceId, $yearId, $expectedRevision));
    }

    /**
     * Return a prepared year to draft
     *
     * @param int $spaceId Workspace identifier
     * @param int $yearId Fiscal-year identifier
     * @param int $expectedRevision Revision the client last read
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceFiscalYearResult, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Year is a draft again; its result closing, if any, was reversed on the last day of the year
     * 401: Authentication required
     * 403: Capability workspace.configure denied, or ledger.reverse when the year has a result closing
     * 404: Workspace or year not found
     * 409: Stale revision, year not prepared, or the year still has closed periods (fiscal_year_has_closed_periods); explicitly reopen every closed period first, then return the year to draft
     * 422: Invalid revision
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/fiscal-years/{yearId}/reopen')]
    public function reopenYear(int $spaceId, int $yearId, int $expectedRevision): JSONResponse {
        return $this->run(fn() => $this->closing->reopenYear($spaceId, $yearId, $expectedRevision));
    }

    /**
     * Add a period definition to a draft year
     *
     * @param int $spaceId Workspace identifier
     * @param int $yearId Fiscal-year identifier
     * @param string $key Stable workspace-unique key
     * @param string $label Display label
     * @param string $startsOn Inclusive first day (YYYY-MM-DD)
     * @param string $endsOn Inclusive last day (YYYY-MM-DD)
     * @param int $expectedRevision Current revision of the parent year
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceFiscalYearResult, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Parent year with the new period
     * 401: Authentication required
     * 403: Capability workspace.configure denied
     * 404: Workspace or year not found
     * 409: Stale revision, overlap, key conflict or not a draft
     * 422: Invalid values or bounds outside the year
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/fiscal-years/{yearId}/periods')]
    public function createPeriod(int $spaceId, int $yearId, string $key, string $label, string $startsOn,
        string $endsOn, int $expectedRevision): JSONResponse {
        return $this->run(fn() => $this->periods->createPeriod($spaceId, $yearId, $key, $label, $startsOn, $endsOn, $expectedRevision), 201);
    }

    /**
     * Resolve the period definition covering an inclusive date
     *
     * @param int $spaceId Workspace identifier
     * @param string $date Calendar day (YYYY-MM-DD)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceFiscalLookup, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Covering year and period, each null when absent
     * 401: Authentication required
     * 403: Capability workspace.configure denied
     * 404: Workspace not found
     * 409: State conflict
     * 422: Invalid date
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/fiscal-periods/lookup')]
    public function lookup(int $spaceId, ?string $date): JSONResponse {
        return $this->run(fn() => $this->periods->lookup($spaceId, $date ?? ''));
    }

    /**
     * Edit a period definition of a draft year
     *
     * @param int $spaceId Workspace identifier
     * @param int $periodId Period identifier
     * @param string $label Display label
     * @param string $startsOn Inclusive first day (YYYY-MM-DD)
     * @param string $endsOn Inclusive last day (YYYY-MM-DD)
     * @param int $expectedRevision Revision the client last read
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceFiscalYearResult, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Parent year with the updated period
     * 401: Authentication required
     * 403: Capability workspace.configure denied
     * 404: Workspace or period not found
     * 409: Stale revision, overlap or year not a draft
     * 422: Invalid values or bounds outside the year
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/fiscal-periods/{periodId}')]
    public function updatePeriod(int $spaceId, int $periodId, string $label, string $startsOn, string $endsOn,
        int $expectedRevision): JSONResponse {
        return $this->run(fn() => $this->periods->updatePeriod($spaceId, $periodId, $label, $startsOn, $endsOn, $expectedRevision));
    }

    /**
     * Delete a period definition of a draft year
     *
     * @param int $spaceId Workspace identifier
     * @param int $periodId Period identifier
     * @param int $expectedRevision Required revision the client last read (at least 1); omitting it or sending a non-positive value returns 422 invalid_revision
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceFiscalYearResult, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Parent year without the period
     * 401: Authentication required
     * 403: Capability workspace.configure denied
     * 404: Workspace or period not found
     * 409: Stale revision or year not a draft
     * 422: Invalid revision
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/fiscal-periods/{periodId}')]
    public function deletePeriod(int $spaceId, int $periodId, ?int $expectedRevision): JSONResponse {
        return $this->run(fn() => $this->periods->deletePeriod($spaceId, $periodId, $expectedRevision ?? 0));
    }

    /**
     * Close a period: new postings dated inside it are denied
     *
     * @param int $spaceId Workspace identifier
     * @param int $periodId Period identifier
     * @param int $expectedRevision Revision the client last read
     * @param string $reason Mandatory reason, 1 to 255 characters
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceFiscalPeriodResult, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Closed period with actor, reason, revision and cutoff
     * 401: Authentication required
     * 403: Capability workspace.configure denied
     * 404: Workspace or period not found
     * 409: Stale revision, already closed or year not prepared for closure
     * 422: Invalid revision or reason
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/fiscal-periods/{periodId}/close')]
    public function closePeriod(int $spaceId, int $periodId, ?int $expectedRevision, ?string $reason): JSONResponse {
        // Nullable only so an omitted field reaches the service and answers 422.
        return $this->run(fn() => $this->periods->close($spaceId, $periodId, $expectedRevision ?? 0, $reason ?? ''));
    }

    /**
     * Explicitly reopen a closed period (audited, reason required)
     *
     * @param int $spaceId Workspace identifier
     * @param int $periodId Period identifier
     * @param int $expectedRevision Revision the client last read
     * @param string $reason Mandatory reason, 1 to 255 characters
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceFiscalPeriodResult, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Open period; no posted fact and no access grant changed
     * 401: Authentication required
     * 403: Capability workspace.configure denied
     * 404: Workspace or period not found
     * 409: Stale revision or period not closed
     * 422: Invalid revision or reason
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/fiscal-periods/{periodId}/reopen')]
    public function reopenPeriod(int $spaceId, int $periodId, ?int $expectedRevision, ?string $reason): JSONResponse {
        return $this->run(fn() => $this->periods->reopen($spaceId, $periodId, $expectedRevision ?? 0, $reason ?? ''));
    }
}
