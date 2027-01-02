// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { paymentKeys } from '../../src/severalPayments.js'

const row = { obligationId: 7, amountMinor: 1500, counterAccountId: 9 }

test('an unchanged payment keeps its key and any change gets another', () => {
  const key = paymentKeys()
  const first = key(row, 1, '2026-12-01')
  assert.equal(key({ ...row }, 1, '2026-12-01'), first)
  const others = [key({ ...row, obligationId: 8 }, 1, '2026-12-01'), key({ ...row, amountMinor: 1501 }, 1, '2026-12-01'),
    key({ ...row, counterAccountId: 10 }, 1, '2026-12-01'), key(row, 2, '2026-12-01'), key(row, 1, '2026-12-02')]
  assert.equal(new Set([first, ...others]).size, 6)
  // Going back to what was sent before must not pay it again.
  assert.equal(key(row, 1, '2026-12-01'), first)
})

test('the keys fit what the server accepts', () => {
  assert.match(paymentKeys()(row, 1, '2026-12-01'), /^[A-Za-z0-9_.:-]{12,55}$/)
  assert.notEqual(paymentKeys()(row, 1, '2026-12-01'), paymentKeys()(row, 1, '2026-12-01'))
})
