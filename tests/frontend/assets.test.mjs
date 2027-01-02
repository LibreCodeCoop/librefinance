// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { assetChanges, disposalResult } from '../../src/assets.js'
import { availableSections, canOpenView } from '../../src/navigation.js'

test('ending an asset shows the gain or loss before it is confirmed', () => {
  assert.equal(disposalResult({ bookMinor: 700 }, 1000), 300)
  assert.equal(disposalResult({ bookMinor: 700 }, 0), -700)
  assert.equal(disposalResult({ bookMinor: 700 }, NaN), null)
  assert.equal(disposalResult({ bookMinor: 700 }, -1), null)
})

test('the register needs no optional feature', () => {
  assert.equal(canOpenView(availableSections([], false), 'assets'), true)
})

test('the history tells what each change was and became', () => {
  assert.deepEqual(assetChanges([{ field: 'location', from: null, to: 'Room 2' }, { field: 'situation', from: 'in_use', to: 'lent' },
    { field: 'condition', from: 'good', to: null }]), ['Location: — → Room 2', 'Situation: In use → Lent', 'State of conservation: Good → —'])
  assert.deepEqual(assetChanges(undefined), [])
})
