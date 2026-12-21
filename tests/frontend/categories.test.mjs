// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { categoryIndex, categoryOptions, categoryPath, newCategoryCode } from '../../src/categories.js'

const records = [
  { id: 1, code: 'AKA_9F3C2B71', name: 'Dispêndio', parent_id: null, kind: 'expense', color: '#AA0000' },
  { id: '2', code: 'AKA_11D0', name: 'Energia', parent_id: '1', kind: 'expense', color: null },
]

test('category options show the path and the colour, never the code', () => {
  assert.deepEqual(categoryOptions(records), [
    { value: 1, label: 'Dispêndio', color: '#AA0000' },
    { value: 2, label: 'Dispêndio › Energia', color: '#64748B' },
  ])
  assert.deepEqual(categoryOptions(records, c => c.parent_id).map(o => o.value), [2])
  assert.deepEqual(categoryOptions(undefined), [])
})

test('a parent loop in bad data does not hang the path', () => {
  const loop = [{ id: 1, name: 'A', parent_id: 2 }, { id: 2, name: 'B', parent_id: 1 }]
  assert.match(categoryPath(loop[0], categoryIndex(loop)), /A$/)
})

test('generated codes satisfy the server rule', () => {
  for (const name of ['Água & Esgoto', '日本', 'x'.repeat(150), 'Serviços']) {
    for (const random of [() => 0, () => 0.999999999]) {
      assert.match(newCategoryCode(name, random), /^[A-Z0-9_-]{2,40}$/)
    }
  }
  assert.equal(newCategoryCode('Água & Esgoto', () => 0), 'AGUA_ESGOTO_000000')
})
