// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import {
  amountFromInput, amountInput, exclusionList, exclusionParam, negatedFromList, periodFromInput, periodInput,
} from '../../src/filterOperators.js'

test('amount operators become inclusive ranges in minor units and read back as typed', () => {
  const cases = [
    ['between', 1000, 5000, { op: 'between', min: 1000, max: 5000 }],
    ['between', 1000, 0, { op: 'between', min: 1000, max: 0 }],
    ['eq', 1000, 0, { op: 'eq', min: 1000, max: 1000 }],
    ['neq', 1000, 0, { op: 'neq', min: 1000, max: 1000 }],
    ['gt', 1000, 0, { op: 'gt', min: 1001, max: 0 }],
    ['gt', 0, 0, { op: 'gt', min: 1, max: 0 }],
    ['lt', 1000, 0, { op: 'lt', min: 0, max: 999 }],
  ]
  for (const [op, first, second, range] of cases) {
    assert.deepEqual(amountFromInput(op, first, second), range, op)
    const typed = amountInput(range)
    assert.equal(typed.op, op)
    assert.equal(typed.first, first, op)
  }
})

test('amounts that cannot be filtered are refused', () => {
  assert.equal(amountFromInput('between', 5000, 1000), null)
  assert.equal(amountFromInput('eq', 0), null)
  assert.equal(amountFromInput('neq', 0), null)
  assert.equal(amountFromInput('lt', 1), null)
  assert.equal(amountFromInput('unknown', 10), null)
  assert.deepEqual(amountInput({ min: 10, max: 20 }), { op: 'between', first: 10, second: 20 })
})

test('date operators work on whole days, across month and year ends', () => {
  assert.deepEqual(periodFromInput('eq', '2026-12-22'), { op: 'eq', from: '2026-12-22', through: '2026-12-22' })
  assert.deepEqual(periodFromInput('gt', '2026-12-31'), { op: 'gt', from: '2027-01-01', through: '' })
  assert.deepEqual(periodFromInput('lt', '2026-03-01'), { op: 'lt', from: '', through: '2026-02-28' })
  assert.deepEqual(periodFromInput('between', '2026-01-01', ''), { op: 'between', from: '2026-01-01', through: '' })
  assert.equal(periodFromInput('between', '2026-02-01', '2026-01-01'), null)
  assert.equal(periodFromInput('gt', ''), null)
  assert.deepEqual(periodInput({ op: 'gt', from: '2027-01-01', through: '' }), { op: 'gt', first: '2026-12-31', second: '' })
  assert.deepEqual(periodInput({ op: 'lt', from: '', through: '2026-02-28' }), { op: 'lt', first: '2026-03-01', second: '' })
  assert.deepEqual(periodInput({ from: '2026-01-01', through: '2026-01-31' }),
    { op: 'between', first: '2026-01-01', second: '2026-01-31' })
})

test('only inverted filters with a value reach the server, plus a different amount', () => {
  assert.equal(exclusionParam({ contact: true, category: true }, { contact: 4, category: 0 }), 'contact')
  assert.equal(exclusionParam({ contact: false }, { contact: 4 }, { op: 'neq', min: 100, max: 100 }), 'amount')
  assert.equal(exclusionParam({}, {}, { op: 'eq', min: 100, max: 100 }), '')
  assert.equal(exclusionParam({}, {}, { op: 'neq', min: 0, max: 0 }), '')
})

test('the URL list of inverted filters is a closed list', () => {
  const parse = exclusionList(['contact', 'category'])
  assert.equal(parse('contact,category,contact'), 'contact,category')
  assert.equal(parse('contact,amount'), undefined)
  assert.equal(parse(''), undefined)
  assert.deepEqual(negatedFromList('category', ['contact', 'category']), { contact: false, category: true })
  assert.deepEqual(negatedFromList(undefined, ['contact']), { contact: false })
})
