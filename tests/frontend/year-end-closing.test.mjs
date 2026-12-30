// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { closingBlockerReason, closingError, closingRules, percentToBasisPoints } from '../../src/yearEndClosing.js'

test('percentages become exact basis points', () => {
  assert.equal(percentToBasisPoints('10'), 1000)
  assert.equal(percentToBasisPoints('33,33'), 3333)
  assert.equal(percentToBasisPoints('0.5'), 50)
  assert.equal(percentToBasisPoints(' 100 '), 10000)
  for (const invalid of ['', '0', '0,00', '100,01', '-5', '1,234', '5%', 'abc', null]) {
    assert.equal(percentToBasisPoints(invalid), null, String(invalid))
  }
})

test('rules are sent only when complete, without repetition and up to 100%', () => {
  assert.deepEqual(closingRules([], 1), [])
  assert.deepEqual(closingRules([{ accountId: 2, percent: '10' }, { accountId: '3', percent: '90' }], 1),
    [{ accountId: 2, basisPoints: 1000 }, { accountId: 3, basisPoints: 9000 }])
  assert.equal(closingRules([{ accountId: 0, percent: '10' }], 1), null)
  assert.equal(closingRules([{ accountId: 2, percent: '' }], 1), null)
  assert.equal(closingRules([{ accountId: 1, percent: '10' }], 1), null, 'the account that receives the rest')
  assert.equal(closingRules([{ accountId: 2, percent: '10' }, { accountId: 2, percent: '5' }], 1), null)
  assert.equal(closingRules([{ accountId: 2, percent: '60' }, { accountId: 3, percent: '40,01' }], 1), null)
})

test('blocking items and failures are explained, unknown failures stay generic', () => {
  assert.match(closingBlockerReason({ kind: 'journal', reason: 'unbalanced' }), /do not match/)
  assert.match(closingBlockerReason({ kind: 'year', reason: 'earlier_result_open' }), /earlier years/)
  assert.match(closingBlockerReason({ kind: 'accrual', reason: 'category_missing' }), /no category/)
  assert.doesNotMatch(closingBlockerReason({ kind: 'accrual', reason: 'accrual_tax_account_missing' }), /below/)
  assert.match(closingError('closing_blocked'), /pending items/)
  assert.equal(closingError('something_else'), '')
})
