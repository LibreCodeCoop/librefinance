<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;

use DomainException;
use OCA\LibreFinance\Domain\Reports\SavedReportService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceSavedReportList from ResponseDefinitions
 * @psalm-import-type LibreFinanceSavedReportCreated from ResponseDefinitions
 * @psalm-import-type LibreFinanceSavedReportUpdated from ResponseDefinitions
 * @psalm-import-type LibreFinanceSavedReportArchived from ResponseDefinitions
 * @psalm-import-type LibreFinanceSavedReportDeleted from ResponseDefinitions
 */
final class SavedReportController extends Controller {
    public function __construct(string $appName, IRequest $request, private SavedReportService $saved) {
        parent::__construct($appName, $request);
    }

    /**
     * List the active saved reports of a workspace, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param int $afterId Cursor: only reports with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSavedReportList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of saved reports
     * 401: Authentication required
     * 403: Capability reports.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/saved-reports')]
    public function index(int $spaceId, int $afterId = 0): JSONResponse {
        return $this->respond(fn() => $this->saved->list($spaceId, $afterId));
    }

    /**
     * Save a report configuration
     *
     * @param int $spaceId Workspace identifier
     * @param string $name Report name, 1 to 120 characters
     * @param string $kind Report kind: profit_loss, cash_flow or trial_balance
     * @param ?string $from Inclusive start date (YYYY-MM-DD); required except for trial_balance, where it is ignored
     * @param string $through Inclusive end date (YYYY-MM-DD)
     * @param list<string> $columns Trial-balance columns (code, name, class, balanceMinor); must be empty for other kinds
     * @param ?string $accountClass Trial-balance class filter; must be null for other kinds
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceSavedReportCreated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Saved report created
     * 401: Authentication required
     * 403: Capability reports.manage denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid name, kind, period, columns or account class
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/saved-reports')]
    public function create(int $spaceId, string $name, string $kind,
        ?string $from, string $through, array $columns = [], ?string $accountClass = null): JSONResponse {
        return $this->respond(fn() => $this->saved->create($spaceId, $name, $kind,
            $from, $through, $columns, $accountClass), 201);
    }

    /**
     * Replace the configuration of an active saved report
     *
     * @param int $spaceId Workspace identifier
     * @param int $reportId Saved report identifier
     * @param string $name Report name, 1 to 120 characters
     * @param string $kind Report kind: profit_loss, cash_flow or trial_balance
     * @param ?string $from Inclusive start date (YYYY-MM-DD); required except for trial_balance, where it is ignored
     * @param string $through Inclusive end date (YYYY-MM-DD)
     * @param list<string> $columns Trial-balance columns (code, name, class, balanceMinor); must be empty for other kinds
     * @param ?string $accountClass Trial-balance class filter; must be null for other kinds
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSavedReportUpdated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Saved report updated
     * 401: Authentication required
     * 403: Capability reports.manage denied or module disabled
     * 404: Workspace, module or active saved report not found
     * 422: Invalid name, kind, period, columns or account class
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/saved-reports/{reportId}')]
    public function update(int $spaceId, int $reportId, string $name, string $kind,
        ?string $from, string $through, array $columns = [], ?string $accountClass = null): JSONResponse {
        return $this->respond(fn() => $this->saved->update($spaceId, $reportId,
            $name, $kind, $from, $through, $columns, $accountClass));
    }

    /**
     * Archive an active saved report (the configuration is kept)
     *
     * @param int $spaceId Workspace identifier
     * @param int $reportId Saved report identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSavedReportArchived, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Saved report archived
     * 401: Authentication required
     * 403: Capability reports.manage denied or module disabled
     * 404: Workspace, module or active saved report not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/saved-reports/{reportId}')]
    public function archive(int $spaceId, int $reportId): JSONResponse {
        return $this->respond(fn() => $this->saved->archive($spaceId, $reportId));
    }

    /**
     * Permanently delete a saved report configuration (journals are never touched)
     *
     * @param int $spaceId Workspace identifier
     * @param int $reportId Saved report identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSavedReportDeleted, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Saved report deleted
     * 401: Authentication required
     * 403: Capability reports.manage denied or module disabled
     * 404: Workspace, module or saved report not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/saved-reports/{reportId}/permanent')]
    public function deletePermanently(int $spaceId, int $reportId): JSONResponse {
        return $this->respond(fn() => $this->saved->deletePermanently($spaceId, $reportId));
    }

    private function respond(callable $work, int $code = 200): JSONResponse {
        try { return new JSONResponse($work(), $code); }
        catch (DomainException $e) {
            return new JSONResponse(['error' => $e->getMessage()], match ($e->getMessage()) {
                'space_not_found', 'module_not_found', 'saved_report_not_found' => 404,
                'module_disabled', 'permission_denied' => 403,
                'authentication_required' => 401,
                default => 422,
            });
        }
    }
}
