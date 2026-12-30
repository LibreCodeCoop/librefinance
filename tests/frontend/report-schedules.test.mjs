// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

const source = readFileSync(new URL('../../src/reportSchedules.js', import.meta.url), 'utf8')
  .replace(/^import .*$/m, 'const t = (app, text) => text')
const { deliveryProblem, hasProblem, scheduleReason } = await import('data:text/javascript,' + encodeURIComponent(source))

test('only a delivery that finished well has no problem', () => {
  assert.equal(deliveryProblem(null), '')
  assert.equal(deliveryProblem({ status: 'sent' }), '')
  assert.match(deliveryProblem({ status: 'sending' }), /may or may not/)
  assert.match(deliveryProblem({ status: 'failed', error: 'recipient_without_email' }), /no e-mail/)
  assert.match(deliveryProblem({ status: 'skipped', error: 'space_not_found' }), /no access/)
})

test('an unknown reason never shows its code', () => {
  assert.doesNotMatch(scheduleReason('some_internal_code'), /_/)
})

test('a stopped schedule and a failed person are both problems', () => {
  assert.equal(hasProblem({ stoppedReason: 'space_not_found', recipients: [] }), true)
  assert.equal(hasProblem({ stoppedReason: null, recipients: [{ last: { status: 'failed' } }] }), true)
  assert.equal(hasProblem({ stoppedReason: null, recipients: [{ last: null }, { last: { status: 'sent' } }] }), false)
})
