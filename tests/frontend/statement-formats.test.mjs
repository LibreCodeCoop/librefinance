// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { acceptedFiles, ALL_FORMATS, fileProblem, maxBytes, statementChoices } from '../../src/statementFormats.js'

test('the policy decides which formats are offered', () => {
  assert.deepEqual(statementChoices(ALL_FORMATS), ['csv', 'ofx', 'auto'])
  assert.deepEqual(statementChoices(['mt940']), ['auto'])
  assert.deepEqual(statementChoices(['csv', 'xml']), ['csv'])
  assert.deepEqual(statementChoices([]), [])
  assert.deepEqual(statementChoices(undefined), [])
  assert.deepEqual(statementChoices(null), [])
})

test('a file needs a known extension and an allowed size', () => {
  assert.equal(fileProblem('auto', { name: 'Statement.XML', size: 10 }), '')
  assert.equal(fileProblem('auto', { name: 'statement.sta', size: maxBytes('auto') }), '')
  assert.notEqual(fileProblem('auto', { name: 'statement.sta', size: maxBytes('auto') + 1 }), '')
  assert.notEqual(fileProblem('auto', { name: 'statement.pdf', size: 10 }), '')
  assert.notEqual(fileProblem('ofx', { name: 'statement.xml', size: 10 }), '')
  assert.notEqual(fileProblem('csv', { name: 'statement.csv', size: 0 }), '')
  assert.notEqual(fileProblem('csv', { name: 'statement.csv', size: 262145 }), '')
  assert.deepEqual(acceptedFiles('ofx'), ['.ofx', 'application/x-ofx'])
})
