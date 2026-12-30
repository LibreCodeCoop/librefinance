<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\DAV\CalDAV\CalDavBackend;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Copies the financial dates of a workspace into one of the person's own
 * calendars (an existing one, or one created for it), through the dav app's
 * CalDAV backend, so they show up next to their other events in any client.
 * Only objects named librefinance-{space}-... are ever written or removed in
 * that calendar; anything else in it is never touched. Events are replaced
 * from the books on every sync, so edits made in a client do not last.
 */
class CalendarSyncService {
    private const TABLE = 'lf_calendar_syncs';
    private const PRINCIPAL = 'principals/users/';
    private const NS_CALDAV = '{urn:ietf:params:xml:ns:caldav}';
    private const NS_OWNCLOUD = '{http://owncloud.org/ns}';
    /** Syncs per background run; the rest waits for the next run. */
    public const BATCH = 50;

    public function __construct(
        private CalendarFeedService $feeds,
        private AccessService $access,
        private IDBConnection $db,
        private IUserManager $users,
        private IUserSession $session,
        private ContainerInterface $container,
        private LoggerInterface $logger,
        private IFactory $l10nFactory,
    ) {}

    public function available(): bool {
        return class_exists(CalDavBackend::class);
    }

    /**
     * The person's own calendars that can hold events.
     *
     * @return list<array{id:int,name:string,color:string}>
     */
    public function calendars(string $uid): array {
        if (!$this->available()) {
            return [];
        }
        $principal = self::PRINCIPAL . $uid;
        $out = [];
        foreach ($this->backend()->getCalendarsForUser($principal) as $c) {
            $components = $c[self::NS_CALDAV . 'supported-calendar-component-set'] ?? null;
            $vevent = !is_object($components) || !method_exists($components, 'getValue')
                || in_array('VEVENT', (array)$components->getValue(), true);
            $owner = (string)($c[self::NS_OWNCLOUD . 'owner-principal'] ?? $c['principaluri'] ?? '');
            if (!$vevent || !empty($c[self::NS_OWNCLOUD . 'read-only']) || !in_array($owner, [$principal,
                'principal:' . $principal], true) || ($c['{http://nextcloud.com/ns}deleted-at'] ?? null) !== null
                || (string)$c['uri'] === 'contact_birthdays') {
                continue;
            }
            if ($this->isShared((int)$c['id'])) {
                // Shared with people or groups, or published by link: financial data would reach others.
                continue;
            }
            $out[] = ['id' => (int)$c['id'], 'name' => (string)($c['{DAV:}displayname'] ?? $c['uri']),
                'color' => (string)($c['{http://apple.com/ns/ical/}calendar-color'] ?? '')];
        }
        return $out;
    }

    private function isShared(int $calendarId): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('dav_shares')
            ->where($q->expr()->eq('resourceid', $q->createNamedParameter($calendarId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('type', $q->createNamedParameter('calendar')))
            ->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    /** @return array<int,array<string,mixed>> sync rows of $uid by workspace */
    public function syncsOf(string $uid): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::TABLE)
            ->where($q->expr()->eq('uid', $q->createNamedParameter($uid)));
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $out[(int)$row['space_id']] = $row;
        }
        return $out;
    }

    /**
     * Copy the workspace into $calendarId (0 = create a calendar for it). The
     * first sync runs now, so a problem is reported right away.
     *
     * @return array{calendarId:int,lastSyncAt:?int,lastError:?string}
     */
    public function enable(int $spaceId, int $calendarId, string $spaceName): array {
        if (!$this->available()) {
            throw new DomainException('calendar_unavailable');
        }
        $uid = $this->access->uid();
        // Reading the events proves access before anything is written.
        $this->feeds->events($spaceId);
        if ($calendarId === 0) {
            $calendarId = $this->createCalendar($uid, $spaceId, $spaceName);
        } elseif (!in_array($calendarId, array_column($this->calendars($uid), 'id'), true)) {
            throw new DomainException('calendar_not_found');
        }
        $previous = $this->syncsOf($uid)[$spaceId] ?? null;
        if ($previous !== null && (int)$previous['calendar_id'] !== $calendarId) {
            $this->clear($uid, (int)$previous['calendar_id'], $spaceId);
        }
        $now = time();
        $q = $this->db->getQueryBuilder();
        if ($previous === null) {
            try {
                $q->insert(self::TABLE)->values([
                    'uid' => $q->createNamedParameter($uid), 'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                    'calendar_id' => $q->createNamedParameter($calendarId, IQueryBuilder::PARAM_INT),
                    'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
                    'updated_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
                ])->executeStatement();
            } catch (\OCP\DB\Exception $e) {
                if ($e->getReason() !== \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                    throw $e;
                }
                // A concurrent request created it: the last choice wins below.
                $previous = $this->syncsOf($uid)[$spaceId];
            }
        }
        if ($previous !== null) {
            $q = $this->db->getQueryBuilder();
            $q->update(self::TABLE)
                ->set('calendar_id', $q->createNamedParameter($calendarId, IQueryBuilder::PARAM_INT))
                ->set('last_error', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
                ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('id', $q->createNamedParameter((int)$previous['id'], IQueryBuilder::PARAM_INT)))
                ->executeStatement();
        }
        $row = $this->syncsOf($uid)[$spaceId];
        $this->syncRow($row);
        $row = $this->syncsOf($uid)[$spaceId];
        return ['calendarId' => $calendarId, 'lastSyncAt' => $row['last_sync_at'] === null ? null : (int)$row['last_sync_at'],
            'lastError' => $row['last_error'] === null ? null : (string)$row['last_error']];
    }

    /** Copy again now, after the current person changed what the events hold. */
    public function refresh(int $spaceId): void {
        $row = $this->syncsOf($this->access->uid())[$spaceId] ?? null;
        if ($row !== null && $this->available()) {
            $this->syncRow($row);
        }
    }

    /** Stop copying: the copied events are removed; the calendar itself stays. */
    public function disable(string $uid, int $spaceId): void {
        $row = $this->syncsOf($uid)[$spaceId] ?? null;
        if ($row === null) {
            return;
        }
        if ($this->available()) {
            $this->clear($uid, (int)$row['calendar_id'], $spaceId);
        }
        $q = $this->db->getQueryBuilder();
        $q->delete(self::TABLE)
            ->where($q->expr()->eq('id', $q->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
            ->executeStatement();
    }

    /** Background entry point: refresh the copies that waited longest. */
    public function syncDue(int $limit = self::BATCH): int {
        if (!$this->available()) {
            return 0;
        }
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::TABLE)
            ->orderBy('last_sync_at', 'ASC')->addOrderBy('id', 'ASC')->setMaxResults($limit);
        $done = 0;
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $user = $this->users->get((string)$row['uid']);
            $previous = $this->session->getUser();
            try {
                if ($user === null || !$user->isEnabled()) {
                    $this->clear((string)$row['uid'], (int)$row['calendar_id'], (int)$row['space_id']);
                    $this->mark((int)$row['id'], 'user_unavailable');
                    continue;
                }
                $this->session->setUser($user);
                $this->syncRow($row, $this->l10nFactory->get('librefinance', $this->l10nFactory->getUserLanguage($user)));
                $done++;
            } catch (\Throwable $e) {
                $this->logger->warning('LibreFinance calendar copy failed: ' . $e->getMessage(), ['exception' => $e]);
            } finally {
                $this->session->setUser($previous);
            }
        }
        return $done;
    }

    /**
     * Make the calendar hold exactly the workspace's current events: create
     * missing ones, rewrite changed ones, remove those no longer due. A lost
     * access empties the copy instead of leaving stale financial data.
     *
     * @param array<string,mixed> $row
     */
    private function syncRow(array $row, ?IL10N $l = null): void {
        $calendarId = (int)$row['calendar_id'];
        $spaceId = (int)$row['space_id'];
        $uid = (string)$row['uid'];
        try {
            if (!in_array($calendarId, array_column($this->calendars($uid), 'id'), true)) {
                // Gone, no longer the person's, or now shared: remove the copies, never write there.
                $this->clear($uid, $calendarId, $spaceId);
                throw new DomainException('calendar_not_found');
            }
            try {
                $events = $this->feeds->events($spaceId, $l);
            } catch (DomainException $e) {
                $this->clear($uid, $calendarId, $spaceId);
                throw $e;
            }
            $backend = $this->backend();
            $wanted = [];
            foreach ($events as $event) {
                $wanted[$event['name']] = CalendarFeedService::ics($event);
            }
            $existing = $this->ours($calendarId, $spaceId);
            foreach ($wanted as $name => $ics) {
                if (!isset($existing[$name])) {
                    $backend->createCalendarObject($calendarId, $name, $ics);
                } elseif (trim($existing[$name], '"') !== md5($ics)) {
                    $backend->updateCalendarObject($calendarId, $name, $ics);
                }
            }
            foreach (array_diff_key($existing, $wanted) as $name => $etag) {
                $backend->deleteCalendarObject($calendarId, $name, CalDavBackend::CALENDAR_TYPE_CALENDAR, true);
            }
            $this->mark((int)$row['id'], null);
        } catch (DomainException $e) {
            $this->mark((int)$row['id'], substr($e->getMessage(), 0, 64));
        } catch (\Throwable $e) {
            $this->logger->warning('LibreFinance calendar copy failed: ' . $e->getMessage(), ['exception' => $e]);
            $this->mark((int)$row['id'], 'sync_failed');
        }
    }

    /** @return array<string,string> object name => etag, only LibreFinance objects of the workspace */
    private function ours(int $calendarId, int $spaceId): array {
        $prefix = 'librefinance-' . $spaceId . '-';
        $out = [];
        foreach ($this->backend()->getCalendarObjects($calendarId) as $o) {
            if (str_starts_with((string)$o['uri'], $prefix)) {
                $out[(string)$o['uri']] = (string)$o['etag'];
            }
        }
        return $out;
    }

    /** Remove every copied event of the workspace, including those a client moved to the trash bin. */
    private function clear(string $uid, int $calendarId, int $spaceId): void {
        $backend = $this->backend();
        foreach (array_keys($this->ours($calendarId, $spaceId)) as $name) {
            $backend->deleteCalendarObject($calendarId, $name, CalDavBackend::CALENDAR_TYPE_CALENDAR, true);
        }
        $prefix = 'librefinance-' . $spaceId . '-';
        foreach ($backend->getDeletedCalendarObjectsByPrincipal(self::PRINCIPAL . $uid) as $o) {
            if ((int)$o['calendarid'] === $calendarId && str_starts_with((string)$o['uri'], $prefix)) {
                $backend->deleteCalendarObject($calendarId, (string)$o['uri'], CalDavBackend::CALENDAR_TYPE_CALENDAR, true);
            }
        }
    }

    private function createCalendar(string $uid, int $spaceId, string $spaceName): int {
        $principal = self::PRINCIPAL . $uid;
        $uri = 'librefinance-' . $spaceId;
        foreach ($this->backend()->getCalendarsForUser($principal) as $c) {
            if ((string)$c['uri'] === $uri && ($c['{http://nextcloud.com/ns}deleted-at'] ?? null) === null) {
                return (int)$c['id'];
            }
        }
        for ($n = 2; $this->backend()->getCalendarByUri($principal, $uri) !== null; $n++) {
            $uri = 'librefinance-' . $spaceId . '-' . $n;
        }
        return (int)$this->backend()->createCalendar($principal, $uri, [
            '{DAV:}displayname' => 'LibreFinance: ' . $spaceName,
            self::NS_CALDAV . 'supported-calendar-component-set'
                => new \Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet(['VEVENT']),
        ]);
    }

    private function mark(int $id, ?string $error): void {
        $q = $this->db->getQueryBuilder();
        $q->update(self::TABLE)
            ->set('last_error', $error === null ? $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL)
                : $q->createNamedParameter($error))
            ->set('last_sync_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
    }

    private function backend(): CalDavBackend {
        return $this->container->get(CalDavBackend::class);
    }
}
