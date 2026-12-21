// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { matchingPreset, periodPresets } from '../../src/filterPresets.js'

const ranges = today => Object.fromEntries(periodPresets(today).map(p => [p.id, [p.from, p.through]]))

test('period shortcuts are closed calendar ranges from the business date', () => {
  assert.deepEqual(ranges('2026-12-21'), {
    thisMonth: ['2026-12-01', '2026-12-31'],
    lastMonth: ['2026-11-01', '2026-11-30'],
    last30: ['2026-11-22', '2026-12-21'],
    thisYear: ['2026-01-01', '2026-12-31'],
    lastYear: ['2025-01-01', '2025-12-31'],
  })
})

test('January, leap years and month ends roll over correctly', () => {
  const january = ranges('2028-01-15')
  assert.deepEqual(january.lastMonth, ['2027-12-01', '2027-12-31'])
  assert.deepEqual(ranges('2028-03-10').lastMonth, ['2028-02-01', '2028-02-29'])
  assert.deepEqual(ranges('2028-03-10').last30, ['2028-02-10', '2028-03-10'])
})

test('a range is shown by its shortcut name only when it matches exactly', () => {
  const presets = periodPresets('2026-12-21')
  assert.equal(matchingPreset(presets, '2026-12-01', '2026-12-31')?.id, 'thisMonth')
  assert.equal(matchingPreset(presets, '2026-12-01', '2026-12-30'), null)
  assert.equal(matchingPreset(presets, '', ''), null)
})
