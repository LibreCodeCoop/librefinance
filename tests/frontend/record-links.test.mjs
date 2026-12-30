// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import test from 'node:test'
import assert from 'node:assert/strict'
import { otherPeople, recordFromSearch, recordStatus } from '../../src/recordLinks.js'

test('only a complete record link is read', () => {
  assert.deepEqual(recordFromSearch('?view=documents&spaceId=5&record=invoice-12'), { spaceId: 5, record: 'invoice-12', type: 'invoice', id: 12 })
  for (const search of ['', '?record=invoice-12', '?spaceId=5', '?spaceId=5&record=journal-1', '?spaceId=5x&record=invoice-1', '?spaceId=5&record=invoice-01']) {
    assert.equal(recordFromSearch(search), null)
  }
})

test('payables and invoices share the status names', () => {
  assert.equal(recordStatus({ kind: 'payable', status: 'open' }), 'To pay')
  assert.equal(recordStatus({ kind: 'receivable', status: 'settled' }), 'Received')
  assert.equal(recordStatus({ kind: 'bill', status: 'overdue' }), 'Overdue')
})

test('the person is not offered to themselves', () => {
  assert.deepEqual(otherPeople([{ uid: 'a', displayName: 'Ana' }, { uid: 'b' }], 'a'), [{ uid: 'b', name: 'b' }])
})
