// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { categoryIndex, categoryOptions, categoryOwnName, categoryPath, newCategoryCode } from '../../src/categories.js'

const records = [
  { id: 1, code: 'AKA_9F3C2B71', name: 'Dispêndio', parent_id: null, kind: 'expense', color: '#AA0000' },
  { id: '2', code: 'AKA_11D0', name: 'Energia', parent_id: '1', kind: 'expense', color: null },
]

test('category options show the path and the colour, never the code', () => {
  assert.deepEqual(categoryOptions(records), [
    { value: 1, label: 'Dispêndio', color: '#AA0000', name: 'Dispêndio', parents: '' },
    { value: 2, label: 'Dispêndio › Energia', color: '#64748B', name: 'Energia', parents: 'Dispêndio' },
  ])
  assert.deepEqual(categoryOptions(records, c => c.parent_id).map(o => o.value), [2])
  assert.deepEqual(categoryOptions(undefined), [])
})

test('a name that shares only the start of the parents path does not repeat it', () => {
  const index = categoryIndex([{ id: 1, name: 'Cooperado' }, { id: 2, name: 'Cooperado > Produção', parent_id: 1 },
    { id: 3, name: 'Cooperado > Imposto', parent_id: 2 }])
  assert.equal(categoryPath(index.get(3), index), 'Cooperado › Produção › Imposto')
  assert.equal(categoryOwnName(index.get(3), index), 'Imposto')
})

test('parents written in the name are not repeated', () => {
  const index = categoryIndex([{ id: 1, name: 'Cliente' }, { id: 2, name: 'Cliente > Interno', parent_id: 1 },
    { id: 3, name: 'Cliente > Interno > Rendimento', parent_id: 2 }, { id: 4, name: 'Juros', parent_id: 2 },
    { id: 5, name: 'Externo > Outros', parent_id: 1 }])
  const path = id => categoryPath(index.get(id), index)
  assert.equal(path(3), 'Cliente › Interno › Rendimento')
  assert.equal(path(4), 'Cliente › Interno › Juros')
  assert.equal(path(5), 'Cliente › Externo › Outros')
  const own = id => categoryOwnName(index.get(id), index)
  assert.deepEqual([1, 2, 3, 4, 5].map(own), ['Cliente', 'Interno', 'Rendimento', 'Juros', 'Externo › Outros'])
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
