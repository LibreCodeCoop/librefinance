// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { monthlyRate, newestEvent, nextInstallment } from '../../src/loans.js'

test('the monthly rate is read as typed and never rounded', () => {
  assert.equal(monthlyRate(' 1,5 '), '1.5')
  assert.equal(monthlyRate('0.797414'), '0.797414')
  for (const wrong of ['', '1.2345678', '100', '-1', '1,5,0', 'x']) assert.equal(monthlyRate(wrong), null)
})

test('only the next installment and the newest event can be acted on', () => {
  const loan = { installments: [{ id: 1, status: 'paid' }, { id: 2, status: 'open' }, { id: 3, status: 'open' }],
    events: [{ id: 9, undoneOn: '2026-01-01' }, { id: 8, undoneOn: null }, { id: 7, undoneOn: null }] }
  assert.equal(nextInstallment(loan).id, 2)
  assert.equal(newestEvent(loan).id, 8)
  assert.equal(nextInstallment(null), null)
})
