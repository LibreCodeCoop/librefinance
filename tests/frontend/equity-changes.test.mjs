// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { equityCsv, equityLines } from '../../src/equityChanges.js'

const amounts = (openingMinor, resultMinor, transferredMinor, otherMinor, closingMinor) =>
  ({ openingMinor, resultMinor, transferredMinor, otherMinor, closingMinor })
const data = {
  currency: 'BRL', currencyPrecision: 2, from: '2026-01-01', to: '2026-12-31',
  accounts: [{ id: 3, code: '3', name: '=Capital, "A"', kind: 'leaf', parentId: null, depth: 0, ...amounts(100, 0, 70, 5, 175) }],
  unclosedResult: amounts(0, 70, -70, 0, 0),
  totals: amounts(100, 70, 0, 5, 175),
}
const titles = { unclosedResult: 'Open result', totals: 'Total' }

test('accounts come first, then the open result and the total', () => {
  assert.deepEqual(equityLines(data, titles).map(line => [line.type, line.code ?? line.key, line.closingMinor]),
    [['account', '3', 175], ['total', 'unclosedResult', 0], ['total', 'totals', 175]])
})

test('the file has exact minor units and neutral texts', () => {
  const rows = equityCsv(equityLines(data, titles), data).trimEnd().split('\r\n')
  assert.equal(rows.length, 4)
  assert.equal(rows[1], `account,3,"'=Capital, ""A""",BRL,2,2026-01-01,2026-12-31,100,0,70,5,175`)
  assert.equal(rows[3], 'total,,Total,BRL,2,2026-01-01,2026-12-31,100,70,0,5,175')
  assert.throws(() => equityCsv([{ ...equityLines(data, titles)[0], otherMinor: 0.5 }], data))
})
