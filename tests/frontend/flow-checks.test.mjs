// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import test from 'node:test'
import assert from 'node:assert/strict'
import { existsSync } from 'node:fs'
import { flowChecks } from '../../src/flow/checks.js'

const checks = flowChecks((app, text) => text)

test('every condition has a server class', () => {
  for (const check of checks) {
    assert.ok(existsSync(new URL('../../lib/Flow/' + check.class.split('\\').pop() + '.php', import.meta.url)), check.class)
    assert.deepEqual(check.operators.map(item => item.operator), ['is', '!is'])
  }
})

test('values are checked before the rule is saved', () => {
  const [workspace, type] = checks
  assert.equal(workspace.validate({ value: '12, 15' }), true)
  for (const value of ['', ' , ', 'home', '1.5']) assert.equal(workspace.validate({ value }), false)
  assert.equal(type.validate({ value: 'invoice,bill' }), true)
  assert.equal(type.validate({ value: 'salary' }), false)
})
