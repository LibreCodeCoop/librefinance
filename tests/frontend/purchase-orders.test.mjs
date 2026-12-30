// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import assert from 'node:assert/strict'
import test from 'node:test'
import { exceeds, orderActions, proposed, purchaseRequestKey, wholeQuantity } from '../../src/purchaseOrders.js'

const line = { quantity: 10, received: 4, billed: 1, unitPriceMinor: 500 }

test('quantities are whole units', () => {
  assert.equal(wholeQuantity(' 12 '), 12)
  for (const text of ['', '0', '-1', '1.5', '1,5', 'x', '1000001', null]) assert.equal(wholeQuantity(text), null)
})

test('a receipt proposes what is left, a bill what arrived and was not billed', () => {
  assert.equal(proposed(line, 'receipt'), 6)
  assert.equal(proposed(line, 'bill'), 3)
  assert.equal(proposed({ ...line, received: 0 }, 'bill'), 9)
  assert.equal(proposed({ ...line, received: 12 }, 'receipt'), 0)
})

test('beyond the order is noticed in units and in price', () => {
  assert.equal(exceeds(line, 'receipt', 6), false)
  assert.equal(exceeds(line, 'receipt', 7), true)
  assert.equal(exceeds(line, 'bill', 9), false)
  assert.equal(exceeds(line, 'bill', 1, 501), true)
})

test('an order with receipts or bills is closed, not cancelled', () => {
  assert.ok(orderActions({ status: 'approved', received: 'none', billed: 'none' }).includes('cancel'))
  assert.ok(!orderActions({ status: 'approved', received: 'part', billed: 'none' }).includes('cancel'))
  assert.deepEqual(orderActions({ status: 'cancelled', received: 'none', billed: 'none' }), [])
  assert.deepEqual(orderActions({ status: 'closed', received: 'all', billed: 'all' }), ['reopen'])
})

test('each attempt has its own key, in the format of the server', () => {
  assert.match(purchaseRequestKey(), /^[A-Za-z0-9:_-]{8,80}$/)
  assert.notEqual(purchaseRequestKey(), purchaseRequestKey())
})
