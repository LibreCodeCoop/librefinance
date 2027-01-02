// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { emptyLine, entryLines, entryTotals, fromTemplate, toTemplate, usedLines } from '../../src/journalEntry.js'

const parse = text => { if (!/^\d+$/.test(text)) throw new Error('amount'); return Number(text) }
const line = (accountId, debit = '', credit = '') => ({ accountId, debit, credit })
const totals = lines => entryTotals(entryLines(lines, parse))

test('an entry is ready only when complete and balanced', () => {
  assert.equal(totals([line(1, '300'), line(2, '45'), line(3, '', '345')]).ready, true)
  assert.deepEqual(totals([line(1, '300'), line(2, '', '299')]), { debitMinor: 300, creditMinor: 299, differenceMinor: 1, ready: false })
  for (const lines of [[line(1, '5')], [line(0, '5'), line(2, '', '5')], [line(1, '5', '5'), line(2, '', '5')],
    [line(1, 'x'), line(2, '', '5')], [line(1, '0'), line(2, '', '0')]]) assert.equal(totals(lines).ready, false)
})

test('untouched lines are left out', () => {
  assert.equal(usedLines([line(1, '5'), emptyLine(), line(0, '', '5')]).length, 2)
})

test('a template keeps the sides and asks again for a missing account', () => {
  const lines = [line(1, '300'), line(2, '', '0'), line(3)]
  const saved = toTemplate(lines, entryLines(lines, parse))
  assert.deepEqual(saved, [{ accountId: 1, side: 'debit', amountMinor: 300 }, { accountId: 2, side: 'credit', amountMinor: 0 },
    { accountId: 3, side: 'debit', amountMinor: 0 }])
  assert.deepEqual(fromTemplate({ lines: saved }, new Set([1, 3]), String), [line(1, '300'), line(0, '', '0'), line(3, '0')])
})
