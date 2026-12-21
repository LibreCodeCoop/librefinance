<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\DAV;

use OCA\DAV\CalDAV\Integration\ExternalCalendar;
use OCA\DAV\CalDAV\Plugin;
use OCA\LibreFinance\Service\CalendarFeedService;
use Psr\Log\LoggerInterface;
use Sabre\CalDAV\CalendarQueryValidator;
use Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\PropPatch;
use Sabre\VObject\Reader;

/**
 * Read-only calendar of one workspace's financial dates. Events are computed
 * from the books on each request; the person may only hide the calendar or
 * change its display properties in their client (stored by the dav app).
 */
class Calendar extends ExternalCalendar {
    /** @var array<string,CalendarObject>|null */
    private ?array $children = null;

    /** @param array{id:int,name:string,color:string} $space */
    public function __construct(
        private string $principalUri,
        string $calendarUri,
        private array $space,
        private CalendarFeedService $feeds,
        private LoggerInterface $logger,
    ) {
        parent::__construct('librefinance', $calendarUri);
    }

    public function getOwner() {
        return $this->principalUri;
    }

    public function getACL() {
        return [
            ['privilege' => '{DAV:}read', 'principal' => $this->getOwner(), 'protected' => true],
            ['privilege' => '{DAV:}write-properties', 'principal' => $this->getOwner(), 'protected' => true],
        ];
    }

    public function setACL(array $acl) {
        throw new Forbidden('Setting ACL is not supported on this node');
    }

    public function getSupportedPrivilegeSet() {
        return null;
    }

    public function calendarQuery(array $filters) {
        $result = [];
        $validator = new CalendarQueryValidator();
        foreach ($this->objects() as $name => $object) {
            $vObject = Reader::read($object->get());
            try {
                if ($validator->validate($vObject, $filters)) {
                    $result[] = $name;
                }
            } finally {
                $vObject->destroy();
            }
        }
        return $result;
    }

    public function createFile($name, $data = null) {
        throw new Forbidden('LibreFinance calendars are read-only: change the entry in LibreFinance');
    }

    public function getChild($name) {
        $objects = $this->objects();
        if (!isset($objects[$name])) {
            throw new NotFound('Node not found');
        }
        return $objects[$name];
    }

    public function getChildren() {
        return array_values($this->objects());
    }

    public function childExists($name) {
        return isset($this->objects()[$name]);
    }

    public function delete() {
        throw new Forbidden('Turn this calendar off in LibreFinance to remove it');
    }

    public function getLastModified() {
        return null;
    }

    public function getGroup() {
        return [];
    }

    public function propPatch(PropPatch $propPatch) {
        // Display name, color and visibility are kept per person by the dav app.
    }

    public function getProperties($properties) {
        return [
            '{DAV:}displayname' => 'LibreFinance: ' . $this->space['name'],
            '{http://apple.com/ns/ical/}calendar-color' => $this->space['color'],
            '{' . Plugin::NS_CALDAV . '}supported-calendar-component-set' => new SupportedCalendarComponentSet(['VEVENT']),
        ];
    }

    /** @return array<string,CalendarObject> */
    private function objects(): array {
        if ($this->children !== null) {
            return $this->children;
        }
        $this->children = [];
        try {
            $events = $this->feeds->events($this->space['id']);
        } catch (\DomainException $e) {
            // Access removed since the calendar was turned on: show it empty.
            $this->logger->info('LibreFinance calendar of workspace {space} hidden: {reason}',
                ['space' => $this->space['id'], 'reason' => $e->getMessage()]);
            return $this->children;
        } catch (\Throwable $e) {
            $this->logger->warning('LibreFinance calendar of workspace {space} unavailable: {reason}',
                ['space' => $this->space['id'], 'reason' => $e->getMessage(), 'exception' => $e]);
            return $this->children;
        }
        foreach ($events as $event) {
            try {
                $this->children[$event['name']] = new CalendarObject($this, $event['name'], CalendarFeedService::ics($event));
            } catch (\Throwable $e) {
                // One unreadable row never hides the rest of the calendar.
                $this->logger->warning('LibreFinance calendar event skipped: ' . $e->getMessage(), ['exception' => $e]);
            }
        }
        return $this->children;
    }
}
