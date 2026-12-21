// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { ledgerLocale } from './money.js'

function parseCalendarDate(value) {
  if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value) || value.startsWith('0000-')) return null
  const date = new Date(value + 'T00:00:00Z')
  return Number.isFinite(date.getTime()) && date.toISOString().slice(0, 10) === value ? date : null
}

/** The native date input supplies its Gregorian value as an ISO string. */
export function canonicalCalendarDate(value) {
  return parseCalendarDate(value) ? value : ''
}

// NcDateTimePickerNative reads local getters to render its Date model.
// Expose the UTC fields there so even a day skipped locally can be displayed.
class NativeCalendarDate extends Date {
  getFullYear() { return this.getUTCFullYear() }
  getMonth() { return this.getUTCMonth() }
  getDate() { return this.getUTCDate() }
}

export function parseNativeCalendarDate(value) {
  const date = parseCalendarDate(value)
  return date ? new NativeCalendarDate(date.getTime()) : null
}

/** Present a calendar date without changing its day in another timezone. */
export function formatLedgerDate(value, locale) {
  if (typeof value !== 'string') return ''
  const date = parseCalendarDate(value)
  if (!date) return value
  return new Intl.DateTimeFormat(ledgerLocale(locale), {
    year: 'numeric', month: '2-digit', day: '2-digit', timeZone: 'UTC',
  }).format(date)
}

// Business calendar (docs/DATES.md). Business dates (today, entry, due and payment
// dates) follow the workspace's time zone, which the server resolves (space
// setting, then the owner's Nextcloud time zone, then the instance default) and
// sends with each space. Instants (created at, sent at) are shown in the user's
// own browser time zone, like the rest of Nextcloud.
let currentBusinessTimeZone = ''

function validTimeZone(zone) {
  if (typeof zone !== 'string' || zone === '') return ''
  try {
    new Intl.DateTimeFormat('en-CA', { timeZone: zone })
    return zone
  } catch {
    return ''
  }
}

/** Set by the workspace state when the active space changes. */
export function setBusinessTimeZone(zone) {
  currentBusinessTimeZone = validTimeZone(zone)
}

/** The active workspace's time zone, or the browser's when none is known yet. */
export function businessTimeZone() {
  return currentBusinessTimeZone || Intl.DateTimeFormat().resolvedOptions().timeZone
}

function zonedParts(seconds, zone) {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: validTimeZone(zone) || businessTimeZone(), year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
  }).formatToParts(new Date(Number(seconds) * 1000))
  const part = type => parts.find(p => p.type === type)?.value || ''
  return { date: part('year') + '-' + part('month') + '-' + part('day'), time: part('hour') + ':' + part('minute'), second: part('second') }
}

/** Calendar date (YYYY-MM-DD) of Unix seconds in a time zone (default: the workspace's). */
export function businessDateOf(seconds, zone) {
  return zonedParts(seconds, zone).date
}

/** Today (YYYY-MM-DD) in the workspace calendar, optionally offset by whole days. */
export function businessToday(offsetDays = 0, zone) {
  const today = businessDateOf(Math.floor(Date.now() / 1000), zone)
  if (!offsetDays) return today
  const day = new Date(today + 'T00:00:00Z')
  day.setUTCDate(day.getUTCDate() + offsetDays)
  return day.toISOString().slice(0, 10)
}

/** Date (YYYY-MM-DD) and time (HH:MM) of Unix seconds in a time zone (default: the workspace's). */
export function zonedDateTimeParts(seconds, zone) {
  const { date, time } = zonedParts(seconds, zone)
  return { date, time }
}

/** Unix seconds of a wall-clock date (YYYY-MM-DD) and time (HH:MM) in a time zone; 0 when invalid. */
export function zonedDateTimeToSeconds(date, time, zone) {
  if (!parseCalendarDate(date) || !/^([01]\d|2[0-3]):[0-5]\d$/.test(time || '')) return 0
  const wall = Date.parse(date + 'T' + time + ':00Z') / 1000
  // The zone's offset at that wall time, found by converging on it (handles DST changes).
  let guess = wall
  for (let i = 0; i < 3; i++) {
    const p = zonedParts(guess, zone)
    const shown = Date.parse(p.date + 'T' + p.time + ':' + p.second + 'Z') / 1000
    guess += wall - shown
  }
  return Math.floor(guess)
}

/** An instant (Unix seconds) in the user's locale and own time zone. */
export function formatInstant(seconds, options = { dateStyle: 'short', timeStyle: 'short' }, locale) {
  const value = Number(seconds)
  if (!Number.isFinite(value) || value <= 0) return ''
  return new Intl.DateTimeFormat(ledgerLocale(locale), options).format(new Date(value * 1000))
}

/** The calendar date of an instant (Unix seconds) in the user's own time zone. */
export function formatInstantDate(seconds, locale) {
  return formatInstant(seconds, { year: 'numeric', month: '2-digit', day: '2-digit' }, locale)
}
