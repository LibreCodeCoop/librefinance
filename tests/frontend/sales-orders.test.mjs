// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import test from 'node:test'
import assert from 'node:assert/strict'
import { exceeds, partsForm, partsPayload } from '../../src/salesOrders.js'

const lines = [{ id: 1, description: 'A', quantity: 5, delivered: 2, invoiced: 6 }, { id: 2, description: 'B', quantity: 1, delivered: 1, invoiced: 0 }]

test('the form starts with what is left', () => {
  assert.deepEqual(partsForm(lines, 'delivered').map(row => [row.lineId, row.left, row.quantity]), [[1, 3, '3'], [2, 0, '0']])
  assert.deepEqual(partsForm(lines, 'invoiced').map(row => row.left), [0, 1])
})

test('only whole quantities above zero are sent', () => {
  assert.deepEqual(partsPayload([{ lineId: 1, quantity: ' 2 ' }, { lineId: 2, quantity: '' }]), [{ lineId: 1, quantity: 2 }])
  for (const quantity of ['0', '-1', '1,5', 'x']) assert.equal(partsPayload([{ lineId: 1, quantity }]), null)
})

test('more than what is left asks for a reason', () => {
  assert.equal(exceeds([{ quantity: '3', left: 3 }]), false)
  assert.equal(exceeds([{ quantity: '4', left: 3 }]), true)
})
