// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { budgetEffectText, budgetLines, budgetPeriod, budgetTexts } from '../../src/budgets.js'

const months = ['2026-01', '2026-02', '2026-03']

test('an empty month removes the budget and zero keeps it', () => {
  const lines = budgetLines(months, ['10', '', '0'], 4, 0, text => Number(text) * 100)
  assert.deepEqual(lines, [{ categoryId: 4, month: '2026-01', amountMinor: 1000 }, { categoryId: 4, month: '2026-02', amountMinor: null },
    { categoryId: 4, month: '2026-03', amountMinor: 0 }])
  assert.equal(budgetLines(months, ['1'], 4, 9, Number)[0].valueId, 9)
})

test('saved amounts come back in their own months only', () => {
  const lines = [{ categoryId: 4, valueId: null, month: '2026-03', amountMinor: 0 }, { categoryId: 4, valueId: 9, month: '2026-01', amountMinor: 7 }]
  assert.deepEqual(budgetTexts(months, lines, 4, 0, String), ['', '', '0'])
  assert.deepEqual(budgetTexts(months, lines, 4, 9, String), ['7', '', ''])
})

test('a period lists what was planned or happened in it', () => {
  const cell = (month, budgetMinor, actualMinor) => ({ month, budgetMinor, actualMinor })
  const comparison = { rows: [{ categoryId: 1, months: [cell('2026-01', null, 0), cell('2026-02', 0, 0)], total: cell('', 0, 0) },
    { categoryId: 2, months: [cell('2026-01', null, 5), cell('2026-02', null, 0)], total: cell('', null, 5) }] }
  assert.deepEqual(budgetPeriod(comparison, '2026-01').map(row => row.categoryId), [2])
  assert.deepEqual(budgetPeriod(comparison, '2026-02').map(row => row.categoryId), [1])
  assert.deepEqual(budgetPeriod(comparison, '').map(row => row.categoryId), [1, 2])
  assert.deepEqual(budgetPeriod(null, ''), [])
})

test('a purchase over the budget says how much, without a minus sign', () => {
  const effect = { month: '2026-03', label: 'R&D', remainingMinor: -1, state: 'over' }
  assert.equal(budgetEffectText(effect, amount => '<' + amount + '>'), 'This purchase goes <1> over the budget of its category in 03/2026 (R&D).')
  assert.match(budgetEffectText({ ...effect, remainingMinor: 900, state: 'warning' }, String), /^After this purchase, 900 of the budget/)
})
