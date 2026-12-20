/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import test from 'node:test'
import assert from 'node:assert/strict'
import { projectedCashFlowQuery, projectedMonthLabel } from '../../src/projectedCashFlow.js'

test('projected cash-flow query sends only valid options', () => {
  assert.equal(projectedCashFlowQuery(), 'months=6&includeDrafts=true')
  assert.equal(projectedCashFlowQuery({ months: 12, includeDrafts: false }), 'months=12&includeDrafts=false')
  assert.equal(projectedCashFlowQuery({ asOf: '2026-12-10', months: 3 }), 'asOf=2026-12-10&months=3&includeDrafts=true')
  assert.equal(projectedCashFlowQuery({ asOf: 'tomorrow', months: 99 }), 'months=6&includeDrafts=true')
})

test('projected month label is localized and safe', () => {
  assert.match(projectedMonthLabel('2027-01', 'en-US'), /January 2027/)
  assert.match(projectedMonthLabel('2026-12', 'pt-BR'), /dezembro de 2026/)
  assert.equal(projectedMonthLabel('overdue', 'en-US'), 'overdue')
  assert.equal(projectedMonthLabel(null, 'en-US'), '')
})
