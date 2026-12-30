<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\CalendarSyncService;
use OCA\LibreFinance\Service\DueReminderService;
use OCA\LibreFinance\Service\DueReminderSettings;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceDueReminders from ResponseDefinitions
 * @psalm-import-type LibreFinanceDueReminderChoice from ResponseDefinitions
 */
final class DueReminderController extends ApiController {
    public function __construct(string $appName, IRequest $request, private DueReminderSettings $settings,
        private DueReminderService $reminders, private CalendarSyncService $calendars, private AccessService $access) {
        parent::__construct($appName, $request);
    }

    /**
     * List the caller's due date reminders, per workspace
     *
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceDueReminders, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED, LibreFinanceError, array{}>
     *
     * 200: Workspaces the caller can open, with the caller's choice for each one
     * 401: Authentication required
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/due-reminders')]
    public function index(): JSONResponse {
        return $this->respond(fn(): array => ['reminders' => $this->settings->all()]);
    }

    /**
     * Choose the caller's due date reminders for one workspace
     *
     * @param int $spaceId Workspace identifier
     * @param bool $notifications Send Nextcloud notifications; turning them off removes the pending ones
     * @param 'payable'|'receivable'|'both' $kinds Which titles to remind about
     * @param int $daysBefore Days before the due date of the first reminder, 0 to 30; 0 reminds only on the day
     * @param bool $showDetails Show the workspace, names and open amounts in the notification, not only the number of items
     * @param bool $calendarAlarms Add alarms to the due dates LibreFinance publishes in the caller's calendars
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceDueReminderChoice, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Choice saved
     * 401: Authentication required
     * 403: Capability obligations.read denied or module disabled
     * 404: Workspace not found
     * 422: Invalid kind or number of days
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/due-reminders')]
    public function update(int $spaceId, bool $notifications, string $kinds = 'both', int $daysBefore = 3,
        bool $showDetails = false, bool $calendarAlarms = false): JSONResponse {
        return $this->respond(function () use ($spaceId, $notifications, $kinds, $daysBefore, $showDetails, $calendarAlarms): array {
            $uid = $this->access->uid();
            $before = $this->settings->of($uid, $spaceId);
            $choice = $this->settings->save($spaceId, $notifications, $kinds, $daysBefore, $showDetails, $calendarAlarms);
            if (!$choice['notifications']) {
                $this->reminders->clear($uid, $spaceId);
            }
            // The alarms are part of the copied events: rewrite them only when they change.
            $alarms = static fn(array $c): ?array => $c['calendarAlarms'] ? [$c['kinds'], $c['daysBefore']] : null;
            if ($alarms($before) !== $alarms($choice)) {
                $this->calendars->refresh($spaceId);
            }
            return $choice;
        });
    }
}
