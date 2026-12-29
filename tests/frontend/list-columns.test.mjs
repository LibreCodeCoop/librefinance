// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { arrangeColumns, keepSavedColumns, moveColumn } from '../../src/listColumns.js'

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

test('a column known only later (a custom field) keeps the place and visibility the user saved', () => {
  const saved = [{ key: 'date', visible: true }, { key: 'cf:7', visible: true }, { key: 'amount', visible: true }]
  const before = arrangeColumns([{ key: 'date' }, { key: 'amount' }], saved)
  assert.deepEqual(before.map(item => item.key), ['date', 'amount'])
  // Saving before the field definitions arrive keeps the field's choice.
  assert.deepEqual(keepSavedColumns(before, saved).map(item => item.key), ['date', 'amount', 'cf:7'])
  const later = arrangeColumns([{ key: 'date' }, { key: 'amount' }, { key: 'cf:7', hidden: true }, { key: 'cf:8', hidden: true }],
    keepSavedColumns(saved, before))
  assert.deepEqual(later, [{ key: 'date', visible: true }, { key: 'cf:7', visible: true },
    { key: 'amount', visible: true }, { key: 'cf:8', visible: false }])
})
