/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import test from 'node:test'
import assert from 'node:assert/strict'
import { calendarErrorLabel, calendarTarget } from '../../src/calendarFeeds.js'

test('calendarTarget maps each mode to one select value', () => {
  assert.equal(calendarTarget({ mode: 'off' }), 'off')
  assert.equal(calendarTarget({ mode: 'calendar' }), 'calendar')
  assert.equal(calendarTarget({ mode: 'copy', calendarId: 7 }), 'copy:7')
  assert.equal(calendarTarget(null), 'off')
})

test('calendarErrorLabel explains lost access and missing calendars', () => {
  assert.match(calendarErrorLabel('calendar_not_found'), /calendar/)
  assert.match(calendarErrorLabel('permission_denied'), /access/)
  assert.match(calendarErrorLabel('anything'), /tried again/)
})
