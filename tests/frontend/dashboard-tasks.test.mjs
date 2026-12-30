/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import test from 'node:test'
import assert from 'node:assert/strict'
import { dashboardTasksPayload, daysAheadOptions } from '../../src/dashboardTasks.js'

const settings = { showAmounts: false, daysAhead: 7,
  spaces: [{ spaceId: 1, enabled: true }, { spaceId: 2, enabled: false }] }

test('one switch changes one workspace and keeps the rest of the choice', () => {
  assert.deepEqual(dashboardTasksPayload(settings, { spaceId: 2, enabled: true }),
    { spaceIds: [1, 2], showAmounts: false, daysAhead: 7 })
  assert.deepEqual(dashboardTasksPayload(settings, { spaceId: 1, enabled: false }),
    { spaceIds: [], showAmounts: false, daysAhead: 7 })
})

test('an option changes without touching the chosen workspaces', () => {
  assert.deepEqual(dashboardTasksPayload(settings, { showAmounts: true }),
    { spaceIds: [1], showAmounts: true, daysAhead: 7 })
})

test('the offered days are the ones the server accepts', () => {
  assert.deepEqual(daysAheadOptions().map(o => o.value), [0, 3, 7, 15, 30])
})
