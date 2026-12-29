// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { createJournalBookExport } from '../../src/journalBook.js'

const posting = (code, debitMinor, creditMinor) => ({ accountId: 1, code, name: 'Account ' + code, debitMinor, creditMinor })
const entry = (number, memo, amount) => ({ number, id: 100 + number, date: '2026-01-0' + number, memo, reversedJournalId: null,
  postings: [posting('1', amount, '0'), posting('4', '0', amount)] })
const book = { snapshot: 's', currency: 'BRL', currencyPrecision: 2, journalCount: 2, debitMinor: '9007199254740995', creditMinor: '9007199254740995' }

test('the file has every side of every entry, with exact amounts and safe text', () => {
  const csv = createJournalBookExport(book)
  csv.append({ snapshot: 's', journals: [entry(1, '=SUM(1,2)', '9007199254740993')] })
  csv.append({ snapshot: 's', journals: [entry(2, 'Sale', '2')] })
  const lines = csv.finish().split('\r\n')
  assert.equal(lines[1], '1,101,2026-01-01,"\'=SUM(1,2)",,1,Account 1,BRL,2,9007199254740993,0')
  assert.equal(lines[4], '2,102,2026-01-02,Sale,,4,Account 4,BRL,2,0,2')
  assert.equal(lines.length, 6)
})

test('an incomplete, repeated or changed book is never delivered', () => {
  const missing = createJournalBookExport(book)
  missing.append({ snapshot: 's', journals: [entry(1, 'Sale', '1')] })
  assert.throws(() => missing.finish(), /incomplete/)
  assert.throws(() => missing.append({ snapshot: 's', journals: [entry(1, 'Sale', '1')] }), /incomplete/)
  assert.throws(() => createJournalBookExport(book).append({ snapshot: 'other', journals: [] }), /changed/)
})
