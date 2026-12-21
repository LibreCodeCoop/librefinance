<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use DomainException;
use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\CalendarFeedService;
use OCA\LibreFinance\Service\CalendarSyncService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceCalendarFeeds from ResponseDefinitions
 * @psalm-import-type LibreFinanceCalendarFeed from ResponseDefinitions
 */
final class CalendarController extends Controller {
    public function __construct(string $appName, IRequest $request, private CalendarFeedService $feeds,
        private CalendarSyncService $sync, private AccessService $access) {
        parent::__construct($appName, $request);
    }

    /**
     * List how each workspace's financial dates appear in the current person's calendars
     *
     * A workspace is either off, shown as its own read-only calendar in the person's
     * CalDAV calendar home (for any CalDAV client), or copied into one of the
     * person's own calendars.
     *
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCalendarFeeds, array{}>
     *
     * 200: Workspaces with their calendar mode, and the person's calendars that can receive a copy
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/calendar-feeds')]
    public function index(): JSONResponse {
        $uid = $this->access->uid();
        $syncs = $this->sync->syncsOf($uid);
        $feeds = array_map(fn(array $f): array => $this->present($f, $syncs[$f['spaceId']] ?? null), $this->feeds->feeds());
        return new JSONResponse(['feeds' => $feeds, 'copyAvailable' => $this->sync->available(),
            'calendars' => $this->sync->calendars($uid)]);
    }

    /**
     * Choose how one workspace's financial dates appear in the current person's calendars
     *
     * @param int $spaceId Workspace identifier
     * @param 'off'|'calendar'|'copy' $mode off; calendar: own read-only calendar; copy: events copied into calendarId
     * @param int $calendarId With mode copy: one of the person's calendars, or 0 to create one for this workspace
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCalendarFeed, array{}>|JSONResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Calendar mode saved (a copy is synced right away)
     * 403: Capability obligations.read denied or module disabled
     * 404: Workspace, module or calendar not found
     * 422: Invalid mode, or copying into calendars is unavailable
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/calendar-feed')]
    public function update(int $spaceId, string $mode, int $calendarId = 0): JSONResponse {
        try {
            if (!in_array($mode, ['off', 'calendar', 'copy'], true) || $calendarId < 0) {
                throw new DomainException('invalid_calendar_mode');
            }
            $uid = $this->access->uid();
            // The modes are exclusive, so an event never shows twice in the person's calendars.
            if ($mode === 'copy') {
                $space = array_column($this->access->accessibleSpaces(), null, 'id')[$spaceId] ?? null;
                $this->sync->enable($spaceId, $calendarId, (string)($space['name'] ?? ''));
                $this->feeds->setEnabled($spaceId, false);
            } else {
                $this->feeds->setEnabled($spaceId, $mode === 'calendar');
                $this->sync->disable($uid, $spaceId);
            }
            $current = array_values(array_filter($this->feeds->feeds(),
                static fn(array $f): bool => $f['spaceId'] === $spaceId))[0] ?? null;
            if ($current === null) {
                throw new DomainException('space_not_found');
            }
            return new JSONResponse($this->present($current, $this->sync->syncsOf($uid)[$spaceId] ?? null));
        } catch (DomainException $e) {
            $code = $e->getMessage();
            return new JSONResponse(['error' => $code], match ($code) {
                'module_not_found', 'space_not_found', 'calendar_not_found' => Http::STATUS_NOT_FOUND,
                'module_disabled', 'permission_denied' => Http::STATUS_FORBIDDEN,
                default => Http::STATUS_UNPROCESSABLE_ENTITY,
            });
        }
    }

    /**
     * @param array{spaceId:int,name:string,enabled:bool,calendarUri:string,davUrl:string} $feed
     * @param array<string,mixed>|null $sync
     * @return LibreFinanceCalendarFeed
     */
    private function present(array $feed, ?array $sync): array {
        return [
            'spaceId' => $feed['spaceId'], 'name' => $feed['name'],
            'mode' => $sync !== null ? 'copy' : ($feed['enabled'] ? 'calendar' : 'off'),
            'calendarUri' => $feed['calendarUri'], 'davUrl' => $feed['davUrl'],
            'calendarId' => $sync !== null ? (int)$sync['calendar_id'] : null,
            'lastSyncAt' => $sync !== null && $sync['last_sync_at'] !== null ? (int)$sync['last_sync_at'] : null,
            'lastError' => $sync !== null && $sync['last_error'] !== null ? (string)$sync['last_error'] : null,
        ];
    }
}
