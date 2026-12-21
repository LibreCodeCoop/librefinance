<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\DAV;

use Sabre\CalDAV\ICalendarObject;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAVACL\IACL;

/** One financial date as a read-only iCalendar object. */
class CalendarObject implements ICalendarObject, IACL {
    public function __construct(
        private Calendar $calendar,
        private string $name,
        private string $data,
    ) {}

    public function getOwner() {
        return $this->calendar->getOwner();
    }

    public function getGroup() {
        return $this->calendar->getGroup();
    }

    public function getACL() {
        return [['privilege' => '{DAV:}read', 'principal' => $this->getOwner(), 'protected' => true]];
    }

    public function setACL(array $acl) {
        throw new Forbidden('Setting ACL is not supported on this node');
    }

    public function getSupportedPrivilegeSet() {
        return null;
    }

    public function put($data) {
        throw new Forbidden('LibreFinance calendars are read-only: change the entry in LibreFinance');
    }

    public function get() {
        return $this->data;
    }

    public function getContentType() {
        return 'text/calendar; charset=utf-8';
    }

    public function getETag() {
        return '"' . md5($this->data) . '"';
    }

    public function getSize() {
        return strlen($this->data);
    }

    public function delete() {
        throw new Forbidden('LibreFinance calendars are read-only: change the entry in LibreFinance');
    }

    public function getName() {
        return $this->name;
    }

    public function setName($name) {
        throw new Forbidden('LibreFinance calendars are read-only');
    }

    public function getLastModified() {
        return null;
    }
}
