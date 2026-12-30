/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import test from 'node:test'
import assert from 'node:assert/strict'
import { daysBeforeOptions, dueReminderPayload } from '../../src/dueReminders.js'

test('daysBeforeOptions keeps a saved number that is not a usual choice', () => {
  assert.deepEqual(daysBeforeOptions(3).map(o => o.value), [0, 1, 2, 3, 5, 7, 15, 30])
  assert.deepEqual(daysBeforeOptions(10).map(o => o.value), [0, 1, 2, 3, 5, 7, 10, 15, 30])
})

test('dueReminderPayload sends the whole choice with one change and nothing else', () => {
  const reminder = { spaceId: 4, name: 'Synthetic', notifications: false, kinds: 'both', daysBefore: 3, showDetails: false, calendarAlarms: false }
  assert.deepEqual(dueReminderPayload(reminder, { notifications: true }),
    { notifications: true, kinds: 'both', daysBefore: 3, showDetails: false, calendarAlarms: false })
})
