// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { applyInvoiceTax, clearLineAttribution, hasLineAttribution, invoiceLineAmount, invoiceTaxOf,
  newDocumentAttribution, toggleLineComponents } from '../../src/invoiceLines.js'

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

test('the invoice tax is the most used one and exceptions are detected', () => {
  assert.deepEqual(invoiceTaxOf([{ taxRuleId: 7 }, { taxRuleId: '7' }]), { rule: 7, perLine: false })
  assert.deepEqual(invoiceTaxOf([{ taxRuleId: 0 }, { taxRuleId: 7 }, { taxRuleId: 7 }]), { rule: 7, perLine: true })
  assert.deepEqual(invoiceTaxOf([{ components: true, taxRuleIds: [1, 2] }]), { rule: 0, perLine: false })
  assert.deepEqual(invoiceTaxOf([]), { rule: 0, perLine: false })
})

test('the invoice tax reaches the items that follow it and keeps the exceptions', () => {
  const lines = [{ taxRuleId: 7 }, { taxRuleId: 3 }, { components: true, taxRuleId: 0, taxRuleIds: [1, 2] }]
  applyInvoiceTax(lines, 9, 7)
  assert.deepEqual(lines.map(line => line.taxRuleId), [9, 3, 0])
  applyInvoiceTax(lines, 5)
  assert.deepEqual(lines.map(line => line.taxRuleId), [5, 5, 0])
  assert.deepEqual(lines[2].taxRuleIds, [1, 2])
})

test('items attributed to another customer turn the advanced mode on, and turning it off makes them inherit', () => {
  assert.equal(hasLineAttribution([{ attributedContactId: 0 }, {}]), false)
  const lines = [{ attributedContactId: 0 }, { attributedContactId: '12' }]
  assert.equal(hasLineAttribution(lines), true)
  clearLineAttribution(lines)
  assert.deepEqual(lines.map(line => line.attributedContactId), [0, 0])
  assert.equal(hasLineAttribution(lines), false)
})

test('a new document sends the attributed customer only when the user chose it', () => {
  // The prefilled supplier default is a hint: the server applies the default itself.
  assert.deepEqual(newDocumentAttribution({ attributedContactId: 9, attributedContactTouched: false }), {})
  assert.deepEqual(newDocumentAttribution({ attributedContactId: 0 }), {})
  assert.deepEqual(newDocumentAttribution({ attributedContactId: '9', attributedContactTouched: true }), { attributedContactId: 9 })
  // Choosing none is an explicit none, overriding the supplier default.
  assert.deepEqual(newDocumentAttribution({ attributedContactId: 0, attributedContactTouched: true }), { attributedContactId: null })
})
