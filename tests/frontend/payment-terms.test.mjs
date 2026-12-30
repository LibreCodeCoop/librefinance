// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import test from 'node:test'
import assert from 'node:assert/strict'
import { bpsToPercent, emptyTerm, equalShares, holidayText, parseHolidays, percentToBps, termDefinition, termForm } from '../../src/paymentTerms.js'

test('percentages are exact basis points', () => {
  assert.deepEqual(['100', '33,33', '0.5', '2', '100.01', 'x', '1,234', ''].map(percentToBps), [10000, 3333, 50, 200, null, null, null, null])
  assert.deepEqual([10000, 3333, 50, 200].map(bps => bpsToPercent(bps)), ['100', '33,33', '0,5', '2'])
})

test('equal shares always add up to 100%', () => {
  for (let count = 1; count <= 36; count++) assert.equal(equalShares(count).reduce((sum, share) => sum + share, 0), 10000)
})

test('a term survives the form, and late charges are off unless chosen', () => {
  const form = { ...emptyTerm(), rows: [{ days: '0', percent: '40' }, { days: '30', percent: '60' }] }
  assert.deepEqual(termDefinition(form), { installments: [{ days: 0, shareBps: 4000 }, { days: 30, shareBps: 6000 }], businessDays: 'next', discount: null, late: null })
  const full = { installments: [{ days: 30, shareBps: 10000 }], businessDays: 'none', discount: { withinDays: 5, bps: 150 },
    late: { graceDays: 2, fineBps: 200, monthlyInterestBps: 100 } }
  assert.deepEqual(termDefinition(termForm({ id: 1, name: 'x', active: true, version: 1, ...full })), full)
})

test('a term that does not add up, goes back in time or charges nothing is refused', () => {
  assert.equal(termDefinition({ ...emptyTerm(), rows: [{ days: '30', percent: '99' }] }), null)
  assert.equal(termDefinition({ ...emptyTerm(), rows: [{ days: '30', percent: '50' }, { days: '30', percent: '50' }] }), null)
  assert.equal(termDefinition({ ...emptyTerm(), lateOn: true }), null)
})

test('holidays are one per line', () => {
  const list = [{ on: '2027-01-01', name: 'Ano-novo' }, { on: '2027-04-21', name: '' }]
  assert.deepEqual(parseHolidays(holidayText(list) + '\n\n'), list)
  assert.equal(parseHolidays('01/01/2027 Ano-novo'), null)
})
