// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { exchangeDifference, foreignTotal, rateText } from '../../src/foreignInvoices.js'

const parse = text => { if (!/^\d+,\d\d$/.test(text)) throw new Error('invalid'); return Number(text.replace(',', '')) }

test('a rate is kept as typed, never rounded or assumed', () => {
  assert.equal(rateText(' 5,4321 '), '5.4321')
  assert.equal(rateText('5.123456789012'), '5.123456789012')
  for (const wrong of ['', '0', '0,000', '-5', '1e3', '5.1234567890123', '05']) assert.equal(rateText(wrong), null)
})

test('the total is exact and incomplete items have none', () => {
  assert.equal(foreignTotal([{ quantity: '10', price: '100,00' }, { quantity: '1', price: '0,33' }], parse), 100033)
  assert.equal(foreignTotal([{ quantity: '1', price: '' }], parse), null)
  assert.equal(foreignTotal([{ quantity: '0', price: '1,00' }], parse), null)
  assert.equal(foreignTotal([], parse), null)
})

test('the preview of a payment agrees with the examples of the server', () => {
  const invoice = { openMinor: 100000, bookTotalMinor: 525000, bookPaidMinor: 0 }
  assert.deepEqual(exchangeDifference(invoice, 40000, 214000, 1000), { settledMinor: 210000, differenceMinor: 5000 })
  assert.deepEqual(exchangeDifference({ openMinor: 60000, bookTotalMinor: 525000, bookPaidMinor: 210000 }, 60000, 305000, 1500),
    { settledMinor: 315000, differenceMinor: -8500 })
  assert.equal(exchangeDifference({ openMinor: 10001, bookTotalMinor: 54326, bookPaidMinor: 0 }, 3333, 1, 0).settledMinor, 18105)
  assert.equal(exchangeDifference(invoice, 100001, 1, 0), null)
  assert.equal(exchangeDifference(invoice, NaN, 1, 0), null)
})
