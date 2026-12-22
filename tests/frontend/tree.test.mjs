// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { treeRows } from '../../src/tree.js'

const items = [
  { id: 4, parent_id: 2 }, { id: 1, parent_id: null }, { id: 3, parent_id: 1 },
  { id: 2, parent_id: 1 }, { id: 9, parent_id: 99 },
]
const shape = rows => rows.map(({ item, depth }) => [item.id, depth])

test('children follow their parent and siblings keep the order received', () => {
  assert.deepEqual(shape(treeRows(items)), [[1, 0], [3, 1], [2, 1], [4, 2], [9, 0]])
})

test('a closed branch hides everything below it', () => {
  assert.deepEqual(shape(treeRows(items, item => item.id !== 2)), [[1, 0], [3, 1], [2, 1], [9, 0]])
  assert.deepEqual(shape(treeRows(items, () => false)), [[1, 0], [9, 0]])
})
