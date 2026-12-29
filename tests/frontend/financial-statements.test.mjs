// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { comparedAccounts, previousYearDate, statementCsv, statementLines } from '../../src/financialStatements.js'

const account = (id, code, amountMinor, extra = {}) => ({ id, code, name: 'Account ' + code, kind: 'leaf', parentId: null, depth: 0, amountMinor, ...extra })
const section = (...accounts) => ({ totalMinor: accounts.reduce((sum, item) => sum + item.amountMinor, 0), accounts })

test('the previous year keeps the day, and the end of a month stays its end', () => {
  assert.equal(previousYearDate('2026-12-31'), '2025-12-31')
  assert.equal(previousYearDate('2026-01-01'), '2025-01-01')
  assert.equal(previousYearDate('2028-02-29'), '2027-02-28')
  assert.equal(previousYearDate('2029-02-28'), '2028-02-29')
})

test('accounts present in only one period appear in both, in their place', () => {
  const rows = comparedAccounts(section(account(1, '1', 10), account(3, '3', 30)),
    section(account(0, '0', 5), account(1, '1', 11), account(2, '2', 22)))
  assert.deepEqual(rows.map(row => [row.code, row.amountMinor, row.otherMinor]), [['0', 0, 5], ['1', 10, 11], ['2', 0, 22], ['3', 30, 0]])
  assert.equal(comparedAccounts(section(account(1, '1', 10)))[0].otherMinor, null)
})

test('the balance sheet adds the open result to equity and keeps memorandum accounts apart', () => {
  const data = { sections: { asset: section(account(1, '1', 100)), liability: section(account(2, '2', 30)),
    equity: section(account(3, '3', 50)), memorandum: section(account(9, '9', 7)), other: section() },
  unclosedResultMinor: 20, liabilitiesAndEquityMinor: 100 }
  const lines = statementLines('balance_sheet', data, null, {})
  const totals = Object.fromEntries(lines.filter(line => line.type === 'total').map(line => [line.key, line.amountMinor]))
  assert.deepEqual(totals, { totalAsset: 100, totalLiability: 30, unclosedResult: 20, totalEquity: 70, liabilitiesAndEquity: 100 })
  assert.deepEqual(lines.slice(-2).map(line => line.key), ['memorandum', 'memorandum-9'])
})

test('the file has exact amounts, escapes text and compares only when asked', () => {
  const data = { sections: { revenue: section(account(4, '4', 90000, { name: '=1+1, "x"' })), expense: section() }, netResultMinor: 90000 }
  const titles = { totalRevenue: 'Total revenue', totalExpense: 'Total expenses', netResult: 'Result' }
  const meta = { currency: 'BRL', currencyPrecision: 2, period: '2026-01-01/2026-12-31' }
  const csv = statementCsv(statementLines('income_statement', data, null, titles), meta).split('\r\n')
  assert.equal(csv[0], 'type,section,code,name,currency,currencyPrecision,period,amountMinor')
  assert.equal(csv[1], 'account,revenue,4,"\'=1+1, ""x""",BRL,2,2026-01-01/2026-12-31,90000')
  assert.equal(csv.at(-2), 'total,netResult,,Result,BRL,2,2026-01-01/2026-12-31,90000')
  const compared = statementCsv(statementLines('income_statement', data, data, titles), { ...meta, otherPeriod: '2025' })
  assert.match(compared, /comparisonPeriod,comparisonMinor\r\n/)
  assert.throws(() => statementCsv([{ type: 'total', key: 'x', amountMinor: 1.5 }], meta))
})
