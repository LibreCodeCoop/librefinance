// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { draftRefusal, draftRows } from '../../src/severalDrafts.js'

test('only ticked drafts are sent, with the revision that was shown', () => {
  const drafts = [{ id: '7', version: '2' }, { id: 8, version: 0 }, { id: 9, version: 1 }]
  assert.deepEqual(draftRows(drafts, new Set([7, 9, 100])), [{ id: 7, expectedVersion: 2 }, { id: 9, expectedVersion: 1 }])
})

test('an unknown reason is never shown as a code', () => {
  assert.equal(draftRefusal('synthetic_code'), 'This draft could not be changed. Open it to review.')
  assert.equal(draftRefusal('invalid_invoice_period'), 'The due date would be before the issue date of this draft.')
  assert.equal(draftRefusal('invoice_not_draft'), 'This document is no longer a draft.')
})
