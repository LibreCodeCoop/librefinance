// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { creditError, creditNeedsAccount, creditTargets } from '../../src/credits.js'

const invoice = values => ({ id: 1, kind: 'invoice', contact_id: 7, currency: 'BRL', status: 'issued', total_minor: 100, paid_minor: 0, ...values })
const credit = { kind: 'invoice', contactId: 7, currency: 'BRL', journalId: null }

test('a credit settles only open documents of its contact, direction and currency', () => {
  const list = [invoice(), invoice({ id: 2, status: 'partially_paid' }), invoice({ kind: 'bill' }), invoice({ contact_id: 8 }),
    invoice({ currency: 'USD' }), invoice({ status: 'draft' }), invoice({ paid_minor: 100 })]
  assert.deepEqual(creditTargets(list, credit).map(item => item.id), [1, 2])
  assert.deepEqual(creditTargets(undefined, credit), [])
})

test('a result account is asked only for the document outside the ledger', () => {
  const posted = { ...credit, journalId: 5 }
  assert.equal(creditNeedsAccount(credit, null), true)
  assert.equal(creditNeedsAccount(posted, null), false)
  assert.equal(creditNeedsAccount(credit, { accrual: null }), false)
  assert.equal(creditNeedsAccount(credit, { accrual: { journalId: 9 } }), true)
  assert.equal(creditNeedsAccount(posted, { accrual: { journalId: 9 } }), false)
  assert.equal(creditNeedsAccount(posted, { accrual: { journalId: null } }), true)
})

test('unknown failures keep the generic message', () => {
  assert.notEqual(creditError('credit_exceeds_available'), '')
  assert.equal(creditError('something_else'), '')
})
