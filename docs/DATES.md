<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Dates, times and time zones

LibreFinance follows Nextcloud's own rules for time (server `ITimeFactory` and
`IDateTimeZone`, as Talk and LibreSign use them) and adds one rule of its own:
a financial workspace has a calendar.

## Two kinds of values

| Kind | Examples | Stored as | Comes from |
|---|---|---|---|
| Instant | `created_at`, `paid_at`, `sent_at`, `occurred_at` | UTC epoch seconds (integer) | `BusinessClock::timestamp()` / `ITimeFactory` |
| Business date | entry date, due date, reversal date, "paid on", report "as of" | `Y-m-d` string | `BusinessClock::today($spaceId)` / `dateOf($timestamp, $spaceId)` |

An instant is the same everywhere. A business date depends on a calendar: at
22:30 in Brasília it is already tomorrow in UTC. So a business date is never
derived from the server's clock (`date()`, `gmdate()`, `new DateTime('today')`)
and never from the browser's alone.

## The workspace calendar

`OCA\LibreFinance\Service\BusinessClock::timeZone($spaceId)` resolves, in order:

1. the workspace's own setting, `lf_spaces.timezone` (edited by the owner in
   Workspaces > Edit, or `PUT /api/spaces/{spaceId}/timezone`);
2. the workspace owner's Nextcloud time zone (Personal settings, user config
   `core`/`timezone`), read from the setting itself: when the owner never set one
   it is not guessed from the browser offset of whoever is signed in (as
   `IDateTimeZone::getTimeZone()` would), so every member and every background
   job get the same day;
3. the instance default (`default_timezone` in `config.php`; UTC when unset,
   `IDateTimeZone::getDefaultTimeZone()`).

`GET /api/spaces` returns `timezone` (the effective zone), `timezoneSource`
(`space`, `owner` or `instance`) and `timezoneSetting` (the stored value or null).

Background jobs have no user session, so they never use the signed-in user's
zone: they ask `BusinessClock` for each workspace they process.

## Bank calendars

A bank provider may declare its own calendar by implementing
`Domain\Banking\Providers\BankTimeZoneInterface` (for example
`America/Sao_Paulo` for a Brazilian bank). `Domain\Banking\BankCalendar` uses it
for booking dates of received Pix, charge due dates and payment dates, batch
scheduling and refund windows; a provider without it uses the workspace calendar.

## Modules

Modules use the same service through dependency injection
(`OCA\LibreFinance\Service\BusinessClock`). They never hard-code a zone: a
competence month, a payroll date or a Kimai timesheet day is counted in the
workspace calendar, and an external API's own zone (a bank, a tax authority) is
declared by that integration in one place.

## Frontend

`src/date.js`:

- `businessToday()`, `businessDateOf(seconds)`, `zonedDateTimeToSeconds(date, time)`
  and `zonedDateTimeParts(seconds)` use the active workspace's calendar, set by
  the workspace state from the space list (`setBusinessTimeZone`);
- `formatInstant(seconds)` and `formatInstantDate(seconds)` show instants in the
  user's own locale and browser time zone, like the rest of Nextcloud;
- `formatLedgerDate('Y-m-d')` shows a business date without moving its day.
