// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import test from 'node:test'
import assert from 'node:assert/strict'
import { statementCsv } from '../../src/contactStatement.js'

const account = (currency, over = {}) => ({ currency, openingMinor: 0, closingMinor: 100, entries: [], open: [], ...over })
const statement = accounts => ({ from: '2027-01-01', through: '2027-01-31', accounts })

test('each currency keeps its own rows and balances', () => {
  const lines = statementCsv(statement([account('BRL'), account('EUR', { closingMinor: 7 })])).trim().split('\r\n')
  assert.equal(lines.length, 5)
  assert.equal(lines[2], 'BRL,closing,2027-01-31,,,,,100')
  assert.equal(lines[4], 'EUR,closing,2027-01-31,,,,,7')
})

test('text cannot become a formula and negative amounts stay numbers', () => {
  const csv = statementCsv(statement([account('BRL', { entries: [{ type: 'payment', date: '2027-01-02', dueOn: '2027-01-03',
    number: '=1+1', description: 'a "b", c', amountMinor: -50, balanceMinor: 100 }] })]))
  assert.match(csv, /BRL,payment,2027-01-02,2027-01-03,'=1\+1,"a ""b"", c",-50,100\r\n/)
})

test('an inexact amount is refused', () => {
  assert.throws(() => statementCsv(statement([account('BRL', { closingMinor: 1.5 })])))
})
