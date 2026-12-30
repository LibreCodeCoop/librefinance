<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\ReportScheduleService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceReportSchedule from ResponseDefinitions
 * @psalm-import-type LibreFinanceReportScheduleList from ResponseDefinitions
 * @psalm-import-type LibreFinanceReportScheduleDeleted from ResponseDefinitions
 */
final class ReportScheduleController extends ApiController {
    public function __construct(string $appName, IRequest $request, private ReportScheduleService $schedules) {
        parent::__construct($appName, $request);
    }

    /**
     * List the scheduled reports of a workspace, with the last delivery to each person
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceReportScheduleList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Schedules of the workspace
     * 401: Authentication required
     * 403: Capability reports.manage denied
     * 404: Workspace not found
     * 422: Reports are not enabled in this workspace
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/report-schedules')]
    public function index(int $spaceId): JSONResponse {
        return $this->respond(fn(): array => $this->schedules->list($spaceId));
    }

    /**
     * Schedule a saved report every week or month
     *
     * @param int $spaceId Workspace identifier
     * @param int $reportId Saved report identifier
     * @param string $frequency weekly (Monday to Sunday) or monthly (calendar month)
     * @param string $channel files (a CSV file in the caller's own Files) or email (a link, without data)
     * @param list<string> $recipients Account ids of members who receive the e-mail; ignored for files
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceReportSchedule, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Schedule created
     * 401: Authentication required
     * 403: Capability reports.manage denied
     * 404: Workspace or saved report not found
     * 422: Invalid frequency, channel or recipients
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/report-schedules')]
    public function create(int $spaceId, int $reportId, string $frequency, string $channel, array $recipients = []): JSONResponse {
        return $this->respond(fn(): array => $this->schedules->create($spaceId, $reportId, $frequency, $channel, $recipients),
            Http::STATUS_CREATED);
    }

    /**
     * Remove a schedule and its delivery history
     *
     * @param int $spaceId Workspace identifier
     * @param int $scheduleId Schedule identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceReportScheduleDeleted, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Schedule removed
     * 401: Authentication required
     * 403: Capability reports.manage denied
     * 404: Workspace or schedule not found
     * 422: Reports are not enabled in this workspace
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/report-schedules/{scheduleId}')]
    public function delete(int $spaceId, int $scheduleId): JSONResponse {
        return $this->respond(fn(): array => $this->schedules->delete($spaceId, $scheduleId));
    }
}
