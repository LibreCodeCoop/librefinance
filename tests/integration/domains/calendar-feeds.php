<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Financial dates as a read-only CalDAV calendar per workspace, served by the
// dav app's calendar integration (no calendar app involved).
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$titleApp = 'librefinance_obligations';
$tag = bin2hex(random_bytes(6));
$space = $t->check('create space for calendar feeds', $a, 'POST', '/spaces',
    ['name' => 'Synthetic calendar ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$spaceId = (int)$space['id'];
$base = '/spaces/' . $spaceId;
$calendar = 'app-generated--librefinance--space-' . $spaceId;
$now = new DateTimeImmutable(gmdate('Y-m-d', time()), new DateTimeZone('UTC'));
$due = $now->modify('+10 days');

$contact = $t->check('create contact', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic supplier ' . $tag, 'kind' => 'both'], 201);
$title = $t->checkModule('open payable title', $a, $titleApp, 'POST', $base . '/obligations', [
    'kind' => 'payable', 'description' => 'Synthetic rent ' . $tag, 'amountMinor' => 123456,
    'issuedOn' => $now->format('Y-m-d'), 'dueOn' => $due->format('Y-m-d'), 'reference' => 'CAL-' . $tag,
    'contactId' => (int)$contact['id']], 201);

$propfind = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:displayname/></d:prop></d:propfind>';
$home = static fn(string $user): array => $t->calDav($user, 'PROPFIND', '', $propfind,
    ['Depth: 1', 'Content-Type: application/xml']);

$t->check('the workspace is listed and off by default', $a, 'GET', '/calendar-feeds', null, 200,
    static fn(array $v): bool => ($f = array_values(array_filter($v['feeds'] ?? [],
        static fn(array $x): bool => $x['spaceId'] === $spaceId))[0] ?? null) !== null && $f['mode'] === 'off');
$r = $home($a);
$t->record('no calendar appears before it is turned on', $r['code'] === 207 && !str_contains($r['body'], $calendar),
    'HTTP ' . $r['code'], []);

$t->check('an outsider cannot turn the calendar on', $b, 'PUT', $base . '/calendar-feed', ['mode' => 'calendar'], 404);
$t->check('an unknown mode is refused', $a, 'PUT', $base . '/calendar-feed', ['mode' => 'always'], 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_calendar_mode');
$t->check('turn the calendar on', $a, 'PUT', $base . '/calendar-feed', ['mode' => 'calendar'], 200,
    static fn(array $v): bool => $v['mode'] === 'calendar' && str_ends_with($v['davUrl'], '/' . $calendar . '/'));
$r = $home($a);
$t->record('the calendar appears in the person\'s calendar home', $r['code'] === 207 && str_contains($r['body'], $calendar)
    && str_contains($r['body'], 'LibreFinance: Synthetic calendar ' . $tag), 'HTTP ' . $r['code'], []);
$r = $home($b);
$t->record('another person never sees it', $r['code'] === 207 && !str_contains($r['body'], $calendar), 'HTTP ' . $r['code'], []);

$from = $now->modify('-1 day')->format('Ymd') . 'T000000Z';
$to = $now->modify('+30 days')->format('Ymd') . 'T000000Z';
$report = '<?xml version="1.0"?><c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
    . '<d:prop><d:getetag/><c:calendar-data/></d:prop><c:filter><c:comp-filter name="VCALENDAR">'
    . '<c:comp-filter name="VEVENT"><c:time-range start="' . $from . '" end="' . $to . '"/></c:comp-filter>'
    . '</c:comp-filter></c:filter></c:calendar-query>';
$r = $t->calDav($a, 'REPORT', $calendar, $report, ['Depth: 1', 'Content-Type: application/xml']);
$object = 'librefinance-' . $spaceId . '-title-' . (int)$title['id'] . '.ics';
$t->record('a time-range query returns the due date as an all-day event', $r['code'] === 207
    && str_contains($r['body'], $object) && str_contains($r['body'], 'DTSTART;VALUE=DATE:' . $due->format('Ymd'))
    && str_contains($r['body'], 'Synthetic rent ' . $tag) && str_contains($r['body'], 'BRL 1234\\,56'), // iCalendar escapes the comma (RFC 5545 3.3.11)
    'HTTP ' . $r['code'], ['body' => substr($r['body'], 0, 2000)]);
$late = '<?xml version="1.0"?><c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
    . '<d:prop><d:getetag/></d:prop><c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT">'
    . '<c:time-range start="' . $now->modify('+400 days')->format('Ymd') . 'T000000Z" end="'
    . $now->modify('+430 days')->format('Ymd') . 'T000000Z"/></c:comp-filter></c:comp-filter></c:filter></c:calendar-query>';
$r = $t->calDav($a, 'REPORT', $calendar, $late, ['Depth: 1', 'Content-Type: application/xml']);
$t->record('a range without due dates is empty', $r['code'] === 207 && !str_contains($r['body'], $object), 'HTTP ' . $r['code'], []);
$r = $t->calDav($a, 'GET', $calendar . '/' . $object);
$t->record('the event can be downloaded', $r['code'] === 200 && str_contains($r['body'], 'BEGIN:VEVENT')
    && str_contains($r['body'], 'UID:librefinance-' . $spaceId . '-title-' . (int)$title['id'] . '@librefinance'),
    'HTTP ' . $r['code'], []);
$r = $t->calDav($a, 'PUT', $calendar . '/' . $object, "BEGIN:VCALENDAR\r\nEND:VCALENDAR\r\n", ['Content-Type: text/calendar']);
$t->record('the calendar is read-only: changing an event is refused', $r['code'] === 403, 'HTTP ' . $r['code'], []);
$r = $t->calDav($a, 'PUT', $calendar . '/new.ics', "BEGIN:VCALENDAR\r\nEND:VCALENDAR\r\n", ['Content-Type: text/calendar']);
$t->record('the calendar is read-only: adding an event is refused', $r['code'] === 403, 'HTTP ' . $r['code'], []);
$r = $t->calDav($a, 'DELETE', $calendar);
$t->record('the calendar cannot be deleted through CalDAV', $r['code'] === 403, 'HTTP ' . $r['code'], []);
$r = $t->calDav($b, 'GET', $calendar . '/' . $object);
$t->record('another person cannot read the event', $r['code'] === 404, 'HTTP ' . $r['code'], []);

// A cancelled title leaves the calendar: events always follow the books.
$t->checkModule('cancel the title', $a, $titleApp, 'POST', $base . '/obligations/' . (int)$title['id'] . '/cancel', null, 200);
$r = $t->calDav($a, 'GET', $calendar . '/' . $object);
$t->record('a cancelled title is no longer in the calendar', $r['code'] === 404, 'HTTP ' . $r['code'], []);

// Copy into one of the person's own calendars: only LibreFinance's events are written there.
$second = $t->checkModule('another open title', $a, $titleApp, 'POST', $base . '/obligations', [
    'kind' => 'receivable', 'description' => 'Synthetic fee ' . $tag, 'amountMinor' => 5000,
    'issuedOn' => $now->format('Y-m-d'), 'dueOn' => $due->format('Y-m-d'), 'reference' => 'CAL2-' . $tag,
    'contactId' => (int)$contact['id']], 201);
$secondObject = 'librefinance-' . $spaceId . '-title-' . (int)$second['id'] . '.ics';
$feeds = $t->check('the person\'s calendars are offered as targets', $a, 'GET', '/calendar-feeds', null, 200,
    static fn(array $v): bool => $v['copyAvailable'] === true && $v['calendars'] !== []);
$personalUri = null;
$r = $home($a);
if (preg_match('#/remote\.php/dav/calendars/' . $a . '/(personal[^/<]*)/#', $r['body'], $m) === 1) {
    $personalUri = $m[1];
}
$mine = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Synthetic//EN\r\nBEGIN:VEVENT\r\nUID:synthetic-" . $tag
    . "\r\nDTSTAMP:20260101T000000Z\r\nDTSTART;VALUE=DATE:" . $due->format('Ymd') . "\r\nSUMMARY:Synthetic own event\r\n"
    . "END:VEVENT\r\nEND:VCALENDAR\r\n";
$t->record('the default personal calendar exists', $personalUri !== null, 'local assertion', []);
$personalUri ??= 'personal';
$r = $t->calDav($a, 'PUT', $personalUri . '/synthetic-' . $tag . '.ics', $mine, ['Content-Type: text/calendar']);
$t->record('a personal event is created by the person', in_array($r['code'], [201, 204], true), 'HTTP ' . $r['code'], []);
$personalId = 0;
foreach ($feeds['calendars'] ?? [] as $c) {
    if (str_contains(strtolower((string)$c['name']), 'personal') || $personalId === 0) {
        $personalId = (int)$c['id'];
    }
}
$t->check('an unknown target calendar is refused', $a, 'PUT', $base . '/calendar-feed', ['mode' => 'copy', 'calendarId' => 99999999], 404,
    static fn(array $v): bool => ($v['error'] ?? null) === 'calendar_not_found');
$t->check('copy into an existing calendar', $a, 'PUT', $base . '/calendar-feed', ['mode' => 'copy', 'calendarId' => $personalId], 200,
    static fn(array $v): bool => $v['mode'] === 'copy' && $v['calendarId'] === $personalId && $v['lastError'] === null
        && $v['lastSyncAt'] !== null);
$r = $home($a);
$t->record('copy mode turns the separate calendar off', !str_contains($r['body'], $calendar), 'HTTP ' . $r['code'], []);
$r = $t->calDav($a, 'GET', $personalUri . '/' . $secondObject);
$t->record('the due date was copied into the existing calendar', $r['code'] === 200
    && str_contains($r['body'], 'Synthetic fee ' . $tag), 'HTTP ' . $r['code'], []);
$t->checkModule('cancel the second title', $a, $titleApp, 'POST', $base . '/obligations/' . (int)$second['id'] . '/cancel', null, 200);
\OC::$server->get(\OCA\LibreFinance\Service\CalendarSyncService::class)->syncDue();
$r = $t->calDav($a, 'GET', $personalUri . '/' . $secondObject);
$t->record('the next sync removes a copied event that left the books', $r['code'] === 404, 'HTTP ' . $r['code'], []);
$r = $t->calDav($a, 'GET', $personalUri . '/synthetic-' . $tag . '.ics');
$t->record('the person\'s own event is never touched by a sync', $r['code'] === 200, 'HTTP ' . $r['code'], []);
$third = $t->checkModule('a third open title', $a, $titleApp, 'POST', $base . '/obligations', [
    'kind' => 'payable', 'description' => 'Synthetic tax ' . $tag, 'amountMinor' => 700,
    'issuedOn' => $now->format('Y-m-d'), 'dueOn' => $due->format('Y-m-d'), 'reference' => 'CAL3-' . $tag], 201);
$thirdObject = 'librefinance-' . $spaceId . '-title-' . (int)$third['id'] . '.ics';
$created = $t->check('copy into a new calendar created for the workspace', $a, 'PUT', $base . '/calendar-feed',
    ['mode' => 'copy', 'calendarId' => 0], 200,
    static fn(array $v): bool => $v['mode'] === 'copy' && $v['calendarId'] !== $personalId && $v['lastError'] === null);
$r = $home($a);
$t->record('the new calendar is named after its workspace', preg_match('#librefinance-' . $spaceId
    . '/</d:href>.*?LibreFinance: Synthetic calendar ' . $tag . '<#s', $r['body']) === 1, 'HTTP ' . $r['code'], []);
$r = $t->calDav($a, 'GET', $personalUri . '/' . $thirdObject);
$t->record('moving the copy empties the previous calendar', $r['code'] === 404, 'HTTP ' . $r['code'], []);
$r = $t->calDav($a, 'GET', 'librefinance-' . $spaceId . '/' . $thirdObject);
$t->record('the new calendar holds the events', $r['code'] === 200, 'HTTP ' . $r['code'], []);
$t->check('turn the calendar off', $a, 'PUT', $base . '/calendar-feed', ['mode' => 'off'], 200,
    static fn(array $v): bool => $v['mode'] === 'off' && $v['calendarId'] === null);
$r = $t->calDav($a, 'GET', 'librefinance-' . $spaceId . '/' . $thirdObject);
$t->record('turning off removes the copied events', $r['code'] === 404, 'HTTP ' . $r['code'], []);
$r = $t->calDav($a, 'GET', $personalUri . '/synthetic-' . $tag . '.ics');
$t->record('the person\'s own event survives', $r['code'] === 200, 'HTTP ' . $r['code'], []);
$r = $home($a);
$t->record('no LibreFinance calendar is served once turned off', $r['code'] === 207 && !str_contains($r['body'], $calendar),
    'HTTP ' . $r['code'], []);
$t->calDav($a, 'DELETE', $personalUri . '/synthetic-' . $tag . '.ics');
$t->finish();
