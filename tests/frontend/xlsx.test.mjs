// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { strFromU8, unzipSync } from 'fflate'
import { decimalText, xlsxFile } from '../../src/xlsx.js'
import { createJournalBookExport } from '../../src/journalBook.js'
import { statementSheet } from '../../src/financialStatements.js'

const sheetOf = options => strFromU8(unzipSync(xlsxFile({ name: 'Sheet', widths: [10], precision: 2, ...options }))['xl/worksheets/sheet1.xml'])

test('amounts become decimals without floating point', () => {
  assert.equal(decimalText(5, 2), '0.05')
  assert.equal(decimalText(-123456, 2), '-1234.56')
  assert.equal(decimalText('9007199254740993', 2), '90071992547409.93')
  assert.equal(decimalText(1200, 0), '1200')
  assert.throws(() => decimalText(0.5, 2))
  assert.throws(() => decimalText('1e3', 2))
})

test('texts are never formulas and stay valid XML', () => {
  const sheet = sheetOf({ rows: [['=1+1', '<a & "b">\u0001']] })
  assert.match(sheet, /<c r="A1" s="0" t="inlineStr"><is><t xml:space="preserve">=1\+1<\/t>/)
  assert.ok(sheet.includes('&lt;a &amp; &quot;b&quot;&gt;</t>'))
  assert.ok(!sheet.includes('<f>'))
})

test('numbers that a spreadsheet cannot keep exact are written as text', () => {
  const sheet = sheetOf({ rows: [[{ minor: '123456789012345' }, { minor: '9007199254740993' }, { date: '2026-01-01' }]] })
  assert.ok(sheet.includes('<c r="A1" s="2"><v>1234567890123.45</v></c>'))
  assert.ok(sheet.includes('<c r="B1" s="2" t="inlineStr"><is><t>90071992547409.93</t></is></c>'))
  assert.ok(sheet.includes('<c r="C1" s="4"><v>46023</v></c>'))
})

test('a statement keeps its lines, its total and the comparison', () => {
  const sheet = statementSheet([{ type: 'heading', name: 'Assets' },
    { type: 'account', code: '1.1', name: 'Bank', depth: 1, group: false, amountMinor: 10, otherMinor: 0 },
    { type: 'total', name: 'Total', amountMinor: 10, otherMinor: 0 }],
  { title: 'Balance', currency: 'BRL', code: 'Code', account: 'Account', periods: ['2026', '2025'] }, 2)
  assert.deepEqual(sheet.rows.at(-2), ['1.1', '  Bank', { minor: 10, bold: false }, { minor: 0, bold: false }])
  assert.equal(sheet.rows.at(-1).length, 4)
})

test('an incomplete journal book gives no spreadsheet', () => {
  const book = { snapshot: 's', currency: 'BRL', currencyPrecision: 2, journalCount: 1, debitMinor: '5', creditMinor: '5' }
  const texts = { title: 'Book', period: '', currency: '', columns: [], total: 'Total' }
  const file = createJournalBookExport(book)
  assert.throws(() => file.sheet(texts), /incomplete/)
  file.append({ snapshot: 's', journals: [{ number: 1, id: 9, date: '2026-01-02', memo: 'Sale', reversedJournalId: null, postings: [
    { code: '1', name: 'Cash', debitMinor: '5', creditMinor: '0' }, { code: '4', name: 'Sales', debitMinor: '0', creditMinor: '5' }] }] })
  assert.deepEqual(file.sheet(texts).rows.at(-2), [{ text: '1' }, { date: '2026-01-02' }, 'Sale', '4', 'Sales', '', { minor: '5' }])
})
