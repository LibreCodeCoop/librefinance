// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { countDifference, needsExplanation } from '../../src/cashRegister.js'

const parse = text => { if (!/^\d+(,\d\d)?$/.test(text)) throw new Error('invalid'); return String(BigInt(text.replace(',', '')) * (text.includes(',') ? 1n : 100n)) }

test('the difference is counted less expected, and an empty count is not zero', () => {
  assert.equal(countDifference('86,00', 8650, parse), -50)
  assert.equal(countDifference('0', 0, parse), 0)
  assert.equal(countDifference('  ', 0, parse), null)
  assert.equal(countDifference('8x', 0, parse), null)
})

test('any difference, at opening or closing, needs an explanation', () => {
  assert.equal(needsExplanation({ openingDifferenceMinor: 0 }, 0), false)
  assert.equal(needsExplanation({ openingDifferenceMinor: 0 }, null), false)
  assert.equal(needsExplanation({ openingDifferenceMinor: 0 }, -1), true)
  assert.equal(needsExplanation({ openingDifferenceMinor: 5 }, 0), true)
})
