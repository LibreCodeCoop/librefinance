// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { splitParts, splitRemainder } from '../../src/documentSplit.js'
import { dimensionPages } from '../../src/dimensionPages.js'

const parse = text => { if (!/^\d+$/.test(text)) throw new Error('invalid'); return Number(text) }

test('the rest reaches zero only when the parts add up', () => {
  assert.equal(splitRemainder(100, [{ amount: '33' }, { amount: '' }], parse), 67)
  assert.equal(splitRemainder(100, [{ amount: '33' }, { amount: '67' }], parse), 0)
  assert.equal(splitRemainder(100, [{ amount: 'x' }], parse), null)
})

test('empty rows are not sent', () => {
  assert.deepEqual(splitParts([{ valueId: 0, amount: '' }, { valueId: 3, amount: '10' }], parse), [{ valueId: 3, amountMinor: 10 }])
})

test('a dimension list is read to its last page', async () => {
  const asked = []
  const found = await dimensionPages(async path => {
    asked.push(path)
    return path.endsWith('afterId=2') ? { values: [3], nextAfterId: null } : { values: [1, 2], nextAfterId: 2 }
  }, '/values?includeArchived=1', 'values')
  assert.deepEqual(found, [1, 2, 3])
  assert.deepEqual(asked, ['/values?includeArchived=1', '/values?includeArchived=1&afterId=2'])
})
