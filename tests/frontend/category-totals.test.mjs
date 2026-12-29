// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { categoryTotals } from '../../src/categoryTotals.js'

test('months become one exact row per category, largest first', () => {
  const rows = [
    { currency: 'BRL', month: '2026-11', categoryId: 2, incomeMinor: '100', expenseMinor: '0' },
    { currency: 'BRL', month: '2026-12', categoryId: 2, incomeMinor: '9007199254740993', expenseMinor: '0' },
    { currency: 'BRL', month: '2026-12', categoryId: 0, incomeMinor: '7', expenseMinor: '30' },
    { currency: 'BRL', month: '2026-12', categoryId: 5, incomeMinor: '0', expenseMinor: '10' },
  ]
  assert.deepEqual(categoryTotals(rows, 'incomeMinor').map(row => [row.categoryId, row.minor]),
    [[2, '9007199254741093'], [0, '7']])
  assert.deepEqual(categoryTotals(rows, 'expenseMinor'), [
    { currency: 'BRL', categoryId: 0, minor: '30', share: 75 },
    { currency: 'BRL', categoryId: 5, minor: '10', share: 25 },
  ])
})

test('a reversed total has no share and a cancelled category disappears', () => {
  const rows = [
    { currency: 'BRL', categoryId: 1, expenseMinor: '-5' },
    { currency: 'BRL', categoryId: 2, expenseMinor: '5' },
    { currency: 'BRL', categoryId: 2, expenseMinor: '-5' },
  ]
  assert.deepEqual(categoryTotals(rows, 'expenseMinor'), [{ currency: 'BRL', categoryId: 1, minor: '-5', share: null }])
  assert.deepEqual(categoryTotals(undefined, 'expenseMinor'), [])
})
