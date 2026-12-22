// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { arrangeColumns, moveColumn } from '../../src/listColumns.js'

const columns = [
  { key: 'date' }, { key: 'description', required: true }, { key: 'city', hidden: true }, { key: 'amount' },
]

test('default columns follow the definition, hidden ones unchecked', () => {
  assert.deepEqual(arrangeColumns(columns), [
    { key: 'date', visible: true }, { key: 'description', visible: true },
    { key: 'city', visible: false }, { key: 'amount', visible: true },
  ])
})

test('the saved order wins, unknown keys leave and new columns keep their place', () => {
  const saved = [{ key: 'amount', visible: true }, { key: 'gone', visible: true }, { key: 'date', visible: false }]
  assert.deepEqual(arrangeColumns(columns, saved), [
    { key: 'amount', visible: true }, { key: 'date', visible: false },
    { key: 'description', visible: true }, { key: 'city', visible: false },
  ])
})

test('a required column is shown even when saved hidden', () => {
  const layout = arrangeColumns(columns, [{ key: 'description', visible: false }])
  assert.equal(layout.find(item => item.key === 'description').visible, true)
})

test('moving a column swaps it with its neighbour and stops at the ends', () => {
  const layout = arrangeColumns(columns)
  assert.deepEqual(moveColumn(layout, 'amount', -1).map(item => item.key), ['date', 'description', 'amount', 'city'])
  assert.equal(moveColumn(layout, 'date', -1), layout)
  assert.equal(moveColumn(layout, 'amount', 1), layout)
})
