<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\DAV;

use OCA\DAV\CalDAV\Integration\ExternalCalendar;
use OCA\DAV\CalDAV\Integration\ICalendarProvider;
use OCA\LibreFinance\Service\CalendarFeedService;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Publishes one read-only calendar per workspace the person turned on, in
 * their own calendar home, through the CalDAV integration of the dav app.
 * Any CalDAV client (the Calendar app, Thunderbird, phones) sees it; no
 * calendar app is required. Only the person's own home is served: shared or
 * delegated homes never expose another person's workspaces.
 */
class CalendarPlugin implements ICalendarProvider {
    private const USER_PRINCIPAL_PREFIX = 'principals/users/';
    /** @var array<string,array<int,array{id:int,name:string,color:string}>> by user */
    private array $spaces = [];

    public function __construct(
        private CalendarFeedService $feeds,
        private IUserSession $session,
        private LoggerInterface $logger,
    ) {}

    public function getAppId(): string {
        return 'librefinance';
    }

    public function fetchAllForCalendarHome(string $principalUri): array {
        if (!$this->isOwnCalendarHome($principalUri)) {
            return [];
        }
        $out = [];
        foreach ($this->spaces() as $space) {
            $out[] = new Calendar($principalUri, CalendarFeedService::calendarUri($space['id']), $space, $this->feeds, $this->logger);
        }
        return $out;
    }

    public function hasCalendarInCalendarHome(string $principalUri, string $calendarUri): bool {
        return $this->spaceFor($principalUri, $calendarUri) !== null;
    }

    public function getCalendarInCalendarHome(string $principalUri, string $calendarUri): ?ExternalCalendar {
        $space = $this->spaceFor($principalUri, $calendarUri);
        return $space === null ? null : new Calendar($principalUri, $calendarUri, $space, $this->feeds, $this->logger);
    }

    /** @return array{id:int,name:string,color:string}|null */
    private function spaceFor(string $principalUri, string $calendarUri): ?array {
        if (!$this->isOwnCalendarHome($principalUri)) {
            return null;
        }
        $id = CalendarFeedService::spaceIdOf($calendarUri);
        return $id === null ? null : ($this->spaces()[$id] ?? null);
    }

    /** @return array<int,array{id:int,name:string,color:string}> */
    private function spaces(): array {
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null || $uid === '') {
            return [];
        }
        if (isset($this->spaces[$uid])) {
            return $this->spaces[$uid];
        }
        $found = [];
        try {
            foreach ($this->feeds->enabledSpaces($uid) as $space) {
                $found[$space['id']] = $space;
            }
        } catch (\Throwable $e) {
            // A broken workspace must never break the person's whole calendar home.
            $this->logger->warning('LibreFinance calendars unavailable: ' . $e->getMessage(), ['exception' => $e]);
            $found = [];
        }
        return $this->spaces[$uid] = $found;
    }

    private function isOwnCalendarHome(string $principalUri): bool {
        $uid = $this->session->getUser()?->getUID();
        return $uid !== null && $uid !== '' && $principalUri === self::USER_PRINCIPAL_PREFIX . $uid;
    }
}
