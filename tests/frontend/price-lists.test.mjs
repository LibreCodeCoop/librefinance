// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import test from 'node:test'
import assert from 'node:assert/strict'
import { bpsToPercent, percentToBps, rulePayload } from '../../src/priceLists.js'

test('percentages are exact in both directions', () => {
  for (const [text, bps] of [['0', 0], ['5', 500], ['12,5', 1250], ['0,01', 1], ['100', 10000]]) {
    assert.equal(percentToBps(text), bps)
    assert.equal(bpsToPercent(bps), text)
  }
  for (const text of ['', '-1', '100,01', '1,234', 'x', '1e2']) assert.equal(percentToBps(text), null)
})

test('a rule is sent only when it is complete', () => {
  const price = value => { if (value === '') throw new Error('empty'); return Number(value) * 100 }
  assert.deepEqual(rulePayload({ itemId: 3, minQuantity: '10', mode: 'percent', value: '5' }, price), { itemId: 3, minQuantity: 10, mode: 'percent', value: 500 })
  assert.deepEqual(rulePayload({ itemId: 3, minQuantity: '1', mode: 'price', value: '9' }, price).value, 900)
  for (const change of [{ itemId: 0 }, { minQuantity: '0' }, { value: '' }, { mode: 'fixed', value: '' }]) {
    assert.equal(rulePayload({ itemId: 3, minQuantity: '1', mode: 'percent', value: '5', ...change }, price), null)
  }
})
