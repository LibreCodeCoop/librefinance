// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import test from 'node:test'
import assert from 'node:assert/strict'
import { PROMPT_INTERVALS, PROMPT_MODES, destinationToConfirm, nextPrompt, nextStep, promptKey, promptSettingsPayload, promptSteps } from '../../src/paymentDetailsPrompt.js'

const missing = { spaceId: 1, contactId: 2, reason: 'missing', destinationId: null }
const confirm = { spaceId: 1, contactId: 3, reason: 'confirm', destinationId: 9 }

test('the modes are the ones the server accepts, off first', () => {
  assert.deepEqual(PROMPT_MODES, ['off', 'missing', 'missing_and_confirm'])
  assert.equal(PROMPT_INTERVALS[0], 0)
})

test('missing details go straight from the introduction to the form', () => {
  assert.deepEqual(promptSteps(missing), ['intro', 'details', 'done'])
  assert.equal(nextStep(missing, 'intro'), 'details')
  assert.equal(nextStep(missing, 'details'), 'done')
  assert.equal(nextStep(missing, 'done'), 'done')
})

test('confirming skips the form unless the member wants other details', () => {
  assert.deepEqual(promptSteps(confirm), ['intro', 'confirm', 'details', 'done'])
  assert.equal(nextStep(confirm, 'intro'), 'confirm')
  assert.equal(nextStep(confirm, 'confirm', { confirmed: true }), 'done')
  assert.equal(nextStep(confirm, 'confirm'), 'details')
  assert.equal(nextStep(confirm, 'unknown'), 'intro')
  assert.deepEqual(promptSteps(null), [])
})

test('each granted contact is handled once per visit', () => {
  assert.equal(promptKey(confirm), '1:3')
  assert.equal(nextPrompt([missing, confirm], []), missing)
  assert.equal(nextPrompt([missing, confirm], ['1:2']), confirm)
  assert.equal(nextPrompt([missing, confirm], ['1:2', '1:3']), null)
  assert.equal(nextPrompt(undefined, []), null)
})

test('the destination to confirm is the one the server named', () => {
  const list = [{ id: 8, masked: 'a' }, { id: 9, masked: 'b' }]
  assert.equal(destinationToConfirm(confirm, list).masked, 'b')
  assert.equal(destinationToConfirm(missing, list), null)
  assert.equal(destinationToConfirm({ ...confirm, destinationId: 10 }, list), null)
})

test('settings keep the interval only when confirming', () => {
  assert.deepEqual(promptSettingsPayload('missing_and_confirm', '12'), { mode: 'missing_and_confirm', intervalMonths: 12 })
  assert.deepEqual(promptSettingsPayload('missing', 12), { mode: 'missing', intervalMonths: 0 })
  assert.deepEqual(promptSettingsPayload('sometimes', 12), { mode: 'off', intervalMonths: 0 })
  assert.deepEqual(promptSettingsPayload('missing_and_confirm', 99), { mode: 'missing_and_confirm', intervalMonths: 60 })
  assert.deepEqual(promptSettingsPayload('missing_and_confirm', -3), { mode: 'missing_and_confirm', intervalMonths: 0 })
})
