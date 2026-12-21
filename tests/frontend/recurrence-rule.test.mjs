/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import test from 'node:test'
import assert from 'node:assert/strict'
import { blankRule, describeRule, ruleParams, ruleProblem } from '../../src/recurrenceRule.js'

test('rule params send only the fields of the chosen end', () => {
  assert.deepEqual(ruleParams(blankRule()), {
    frequency: 'monthly', interval: 1, limitBy: 'count', endOfMonth: 'clamp', leadDays: 0, stepMonths: 1, count: 3,
  })
  assert.deepEqual(ruleParams(blankRule({ frequency: 'weekly', interval: '2', limitBy: 'until', untilOn: '2027-03-01', leadDays: '3' })), {
    frequency: 'weekly', interval: 2, limitBy: 'until', endOfMonth: 'clamp', leadDays: 3, stepMonths: 1, untilOn: '2027-03-01',
  })
  assert.equal('count' in ruleParams(blankRule({ limitBy: 'never' })), false)
})

test('rule problems are caught before any request', () => {
  assert.equal(ruleProblem(blankRule()), '')
  assert.notEqual(ruleProblem(blankRule({ interval: 13 })), '')
  assert.equal(ruleProblem(blankRule({ frequency: 'daily', interval: 30 })), '')
  assert.notEqual(ruleProblem(blankRule({ count: 1000 })), '')
  assert.notEqual(ruleProblem(blankRule({ limitBy: 'until', untilOn: '' })), '')
  assert.notEqual(ruleProblem(blankRule({ limitBy: 'never', leadDays: 400 })), '')
  assert.notEqual(ruleProblem(blankRule({ frequency: 'hourly' })), '')
})

test('a stored rule reads as one short sentence', () => {
  assert.equal(describeRule({ frequency: 'weekly', interval: 2, limitBy: 'never', leadDays: 0 }), 'Every 2 weeks, never ends')
  assert.equal(describeRule({ frequency: 'monthly', interval: 1, limitBy: 'count', count: 3, leadDays: 5 }),
    'Every month, 3 times, created 5 days before')
  assert.equal(describeRule(null), '')
})
