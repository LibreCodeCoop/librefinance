// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import test from 'node:test'
import assert from 'node:assert/strict'
import { setupState, withSkipped } from '../../src/setupGuide.js'

const step = (id, done = false, skipped = false) => ({ id, done, skipped })

test('a person without steps, or without an answer from the server, sees nothing', () => {
  assert.equal(setupState(null).shown, false)
  assert.equal(setupState({ hidden: false, steps: [] }).available, false)
})

test('done and skipped steps count, and a hidden checklist can be reopened', () => {
  const guide = { hidden: true, steps: [step('account', true), step('opening', false, true), step('entry')] }
  assert.deepEqual(setupState(guide), { available: true, shown: false, handled: 2, total: 3, finished: false })
  assert.equal(setupState({ hidden: false, steps: [step('entry', true, true)] }).finished, true)
})

test('skipping one step keeps the others', () => {
  const guide = { steps: [step('account', false, true), step('entry')] }
  assert.deepEqual(withSkipped(guide, 'entry', true), ['account', 'entry'])
  assert.deepEqual(withSkipped(guide, 'account', false), [])
})
