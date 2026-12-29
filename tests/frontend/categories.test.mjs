// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { categoryAccountOptions, categoryIndex, categoryOptions, categoryOwnName, categoryPath, defaultCounterpart,
  documentCounterparts, movementCategoryOptions, movementCounterparts, newCategoryCode } from '../../src/categories.js'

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

const chart = [
  { id: 1, code: '1.1', name: 'Bank', class: 'asset', kind: 'leaf', active: true, is_bank: true },
  { id: 2, code: '1.2', name: 'Advances', class: 'asset', kind: 'leaf', active: true, is_bank: false },
  { id: 3, code: '2.3', name: 'Capital', class: 'equity', kind: 'leaf', active: true, is_bank: false },
  { id: 4, code: '3.1', name: 'Sales', class: 'revenue', kind: 'leaf', active: true, is_bank: false },
  { id: 5, code: '4.1', name: 'Costs', class: 'expense', kind: 'leaf', active: true, is_bank: false },
  { id: 6, code: '2', name: 'Group', class: 'equity', kind: 'group', active: true, is_bank: false },
  { id: 7, code: '2.4', name: 'Closed', class: 'liability', kind: 'leaf', active: false, is_bank: false },
]
const nature = [
  { id: 10, name: 'Capital', kind: 'income', active: true, effective_account_id: 3 },
  { id: 11, name: 'Sales', kind: 'income', active: true, effective_account_id: 4 },
  { id: 12, name: 'Advance', kind: 'expense', active: false, effective_account_id: 2 },
]
const ids = list => list.map(row => row.id ?? row.value)

test('a category points to its result class first or to a balance sheet account', () => {
  const options = categoryAccountOptions(chart, 'income', value => value.toUpperCase())
  assert.deepEqual(ids(options), [4, 2, 3])
  assert.deepEqual(options.map(o => o.label), ['3.1 · Sales', '1.2 · Advances (ASSET)', '2.3 · Capital (EQUITY)'])
  assert.deepEqual(ids(categoryAccountOptions(chart, 'expense', String)), [5, 2, 3])
  // The stored account stays visible even after it was deactivated.
  assert.deepEqual(ids(categoryAccountOptions(chart, 'expense', String, 7)), [5, 2, 3, 7])
})

test('a payment offers the result class and only the balance sheet account of its category', () => {
  assert.deepEqual(ids(documentCounterparts(chart, nature, 'income', 10)), [3, 4])
  assert.deepEqual(ids(documentCounterparts(chart, nature, 'income', 11)), [4])
  assert.deepEqual(ids(documentCounterparts(chart, nature, 'expense', 10)), [5])
  assert.deepEqual(ids(documentCounterparts(chart, nature, 'income', null)), [4])
  assert.deepEqual(ids(movementCounterparts(chart, nature, 'income')), [3, 4])
  assert.deepEqual(ids(movementCounterparts(chart, nature, 'expense')), [5])
})

test('the account of the category is the default counterpart', () => {
  const options = [{ value: 3 }, { value: 4 }]
  assert.equal(defaultCounterpart(options, nature, 10), 3)
  assert.equal(defaultCounterpart(options, nature, null), 0)
  assert.equal(defaultCounterpart([{ value: 4 }], nature, null), 4)
})

test('a movement receives an active category without subcategories of the direction of its money', () => {
  const tree = [
    { id: 1, name: 'Production', parent_id: null, kind: 'expense', active: true },
    { id: 2, name: 'External', parent_id: '1', kind: 'expense', active: true },
    { id: 3, name: 'Old', parent_id: null, kind: 'expense', active: false },
    { id: 4, name: 'Sales', parent_id: null, kind: 'income', active: true },
  ]
  const ids = (direction, stored) => movementCategoryOptions(tree, direction, stored).map(option => option.value)
  assert.deepEqual(ids('out'), [2])
  assert.deepEqual(ids('in'), [4])
  // The stored category stays visible even when it could not be chosen anew.
  assert.deepEqual(ids('out', 1).sort(), [1, 2])
  assert.deepEqual(ids('out', 3).sort(), [2, 3])
  assert.deepEqual(movementCategoryOptions(undefined, 'out'), [])
})
