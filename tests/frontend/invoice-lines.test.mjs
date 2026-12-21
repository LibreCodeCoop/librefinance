// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { invoiceLineAmount, toggleLineComponents } from '../../src/invoiceLines.js'

const parse = text => {
  if (!/^\d+(,\d{2})?$/.test(text)) throw new Error('invalid')
  return Math.round(Number(text.replace(',', '.')) * 100)
}
const options = { parsePrice: parse, parseDiscount: parse }

test('line amount is quantity times price minus the discount in use', () => {
  assert.equal(invoiceLineAmount({ quantity: '3', price: '10,50' }, options), 3150)
  assert.equal(invoiceLineAmount({ quantity: 1, price: '100,00', components: true, discount: '10,00' }, options), 9000)
  // The discount only applies while the option is on.
  assert.equal(invoiceLineAmount({ quantity: 1, price: '100,00', discount: '10,00' }, options), 10000)
})

test('an incomplete or invalid line has no amount', () => {
  for (const line of [{ quantity: 1, price: '' }, { quantity: 0, price: '1,00' }, { quantity: '1.5', price: '1,00' },
    { quantity: 1, price: 'abc' }, { quantity: 1, price: '1,00', components: true, discount: '2,00' }]) {
    assert.equal(invoiceLineAmount(line, options), null)
  }
})

test('switching the tax mode keeps a single chosen rule', () => {
  const on = toggleLineComponents({ description: 'a', taxRuleId: 7, components: false })
  assert.deepEqual([on.components, on.taxRuleId, on.taxRuleIds], [true, 0, [7]])
  const off = toggleLineComponents({ ...on, discount: '1', persisted: {} })
  assert.deepEqual([off.components, off.taxRuleId, off.taxRuleIds, off.discount, off.persisted], [false, 7, [], '', null])
  assert.equal(toggleLineComponents({ components: true, taxRuleIds: [1, 2] }).taxRuleId, 0)
})
