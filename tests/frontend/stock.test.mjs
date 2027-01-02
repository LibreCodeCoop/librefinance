// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import assert from 'node:assert/strict'
import test from 'node:test'
import { formatQuantity, movementKinds, parseQuantity, reasonNames, stockRequestKey } from '../../src/stock.js'

test('quantities are read exactly, with comma or point', () => {
  assert.equal(parseQuantity('1,5', 1), '1.5')
  assert.equal(parseQuantity(' 0010.250 ', 2), '10.25')
  assert.equal(parseQuantity('0', 0), '0')
  for (const [text, decimals] of [['1,5', 0], ['1.234', 2], ['1.234,5', 3], ['-1', 0], ['', 0], ['1e3', 3], ['abc', 0]]) {
    assert.equal(parseQuantity(text, decimals), null, text)
  }
})

test('quantities are shown with the separator of the language and the same digits', () => {
  assert.equal(formatQuantity('1234.050', 'pt-BR'), '1234,050')
  assert.equal(formatQuantity('-1.5', 'en'), '-1.5')
  assert.equal(formatQuantity(null, 'en'), '')
})

test('every choice has a name and only managers adjust or open', () => {
  const kinds = movementKinds()
  const names = reasonNames()
  assert.deepEqual(Object.keys(kinds).filter(key => !kinds[key].manager), ['in', 'out'])
  for (const kind of Object.values(kinds)) for (const reason of kind.reasons) assert.ok(names[reason], reason)
})

test('each attempt has its own key', () => {
  assert.match(stockRequestKey(), /^stock:[0-9a-f]{32}$/)
  assert.notEqual(stockRequestKey(), stockRequestKey())
})
