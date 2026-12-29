// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { cashFlowCsv, cashFlowLines, classifiableAccounts } from '../../src/cashFlowStatement.js'

const line = (accountId, amountMinor, type = 'balance') => ({ accountId, code: String(accountId), name: 'Account', type, amountMinor })
const data = {
  currency: 'BRL', currencyPrecision: 2, from: '2026-01-01', to: '2026-12-31', openingCashMinor: 5, netResultMinor: 100,
  sections: { operating: { totalMinor: 120, lines: [line(7, 20, 'reclassified')] }, investing: { totalMinor: 0, lines: [] },
    financing: { totalMinor: -20, lines: [line(7, -20, 'result')] } },
  changeMinor: 100, closingCashMinor: 105, differenceMinor: 0, balanced: true,
}

test('the statement goes from the result to the cash at the end, without empty activities', () => {
  assert.deepEqual(cashFlowLines(data, {}).map(item => item.key), ['operating', 'netResult', 'operating-7', 'operatingTotal',
    'financing', 'financing-7', 'financingTotal', 'change', 'openingCash', 'closingCash'])
  assert.ok(cashFlowLines({ ...data, balanced: false, differenceMinor: 3 }, {}).some(item => item.key === 'difference' && item.amountMinor === 3))
})

test('the file has exact minor units and tells a moved line apart', () => {
  const rows = cashFlowCsv(cashFlowLines(data, { netResult: '=Result' }), data).trimEnd().split('\r\n')
  assert.equal(rows.length, 9)
  assert.equal(rows[1], "total,netResult,,'=Result,BRL,2,2026-01-01,2026-12-31,100")
  assert.equal(rows[2], 'reclassified,operating,7,Account,BRL,2,2026-01-01,2026-12-31,20')
})

test('groups, cash and accounts outside the statement have no activity', () => {
  const account = (id, extra = {}) => ({ id, kind: 'leaf', is_bank: false, nature: 'asset', ...extra })
  assert.deepEqual(classifiableAccounts([account(1), account(2, { kind: 'group' }), account(3, { is_bank: true }),
    account(4, { nature: 'memorandum' }), account(5, { nature: 'result' })]).map(item => item.id), [1, 5])
})
