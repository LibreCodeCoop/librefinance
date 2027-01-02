// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { groupBillChoices, groupCounterpart, loadedEntries, nearAmountRange, openBillChoices, passageAccount, recordableCategory } from '../../src/statementRecord.js'

test('near amounts are ten percent around the statement amount, never zero', () => {
  assert.deepEqual(nearAmountRange(-117668), { min: 105902, max: 129434 })
  assert.deepEqual(nearAmountRange(1), { min: 1, max: 1 })
})

test('open bills: same direction, closest amount first, then closest due date', () => {
  const bill = (id, amountMinor, date, more = {}) => ({ source: 'obligation', state: 'planned',
    kind: amountMinor > 0 ? 'in' : 'out', obligationId: id, amountMinor, date, ...more })
  const list = openBillChoices([
    bill(1, -11000, '2026-12-20'), bill(2, -10000, '2026-11-01'), bill(3, -10000, '2026-12-22'),
    bill(4, 10000, '2026-12-21'), bill(5, -9500, '2026-12-21'), bill(6, -10000, '2026-12-21', { state: 'posted' }),
  ], -10000, '2026-12-21')
  assert.deepEqual(list.map(item => [item.obligationId, item.leftMinor]), [[3, 0], [2, 0], [5, -500], [1, 1000]])
  assert.equal(openBillChoices(Array.from({ length: 9 }, (_, i) => bill(i + 1, -100, '2026-12-21')), -100, '2026-12-21').length, 5)
  assert.deepEqual(openBillChoices(null, -1, '2026-12-21'), [])
})

test('loaded entries need the same account, amount and direction', () => {
  const journal = (id, accountId, amountMinor) => ({ id, effective_on: '2026-12-01', memo: 'Fee',
    postings: [{ accountId, amountMinor }, { accountId: 99, amountMinor: -amountMinor }] })
  assert.deepEqual(loadedEntries([journal(1, 7, -500), journal(2, 8, -500), journal(3, 7, 500)], 7, -500),
    [{ journalId: 1, effectiveOn: '2026-12-01', description: 'Fee' }])
})

test('categories offered are active leaves of the direction with a ledger account', () => {
  const category = (id, more = {}) => ({ id, parent_id: null, kind: 'expense', active: true, effective_account_id: 6, ...more })
  const records = [category(1), category(2, { parent_id: 1 }), category(3, { active: false }),
    category(4, { kind: 'income' }), category(5, { effective_account_id: null }), category(6)]
  assert.deepEqual(records.filter(recordableCategory(records, -1)).map(c => c.id), [2, 6])
  assert.deepEqual(records.filter(recordableCategory(records, 1)).map(c => c.id), [4])
})

test('bills of a group: same direction, first due first, whatever the amount', () => {
  const bill = (id, kind, date, more = {}) => ({ source: 'obligation', state: 'planned', kind, obligationId: id, amountMinor: -1, date, ...more })
  const items = [bill(3, 'out', '2026-12-22'), bill(1, 'in', '2026-12-01'), bill(2, 'out', '2026-12-20'),
    bill(4, 'out', '2026-12-01', { state: 'posted' }), bill(5, 'out', '2026-12-20', { source: 'journal' })]
  assert.deepEqual(groupBillChoices(items, -5000).map(item => item.obligationId), [2, 3])
  assert.deepEqual(groupBillChoices(items, 5000).map(item => item.obligationId), [1])
  assert.deepEqual(groupBillChoices(null, 1), [])
})

test('the category of a bill tells its account only when the payment may use it', () => {
  const accounts = [{ id: 5, class: 'expense', active: true, is_bank: false }, { id: 6, class: 'expense', active: false, is_bank: false }]
  const records = [{ id: 1, kind: 'expense', active: true, effective_account_id: 5 }, { id: 2, kind: 'expense', active: true, effective_account_id: 6 }]
  assert.equal(groupCounterpart({ categoryId: 1 }, accounts, records, 'expense'), 5)
  assert.equal(groupCounterpart({ categoryId: 2 }, accounts, records, 'expense'), 0)
  assert.equal(groupCounterpart({ categoryId: null }, accounts, records, 'expense'), 0)
})

test('the passage account is an active own account other than the one of the statement', () => {
  const account = (id, more = {}) => ({ id, code: 'GROUPED', is_bank: true, active: true, ...more })
  assert.equal(passageAccount([account(1, { code: '1000' }), account(2)], 1).id, 2)
  assert.equal(passageAccount([account(2)], 2), null)
  assert.equal(passageAccount([account(2, { active: false }), account(3, { is_bank: false })], 1), null)
})
