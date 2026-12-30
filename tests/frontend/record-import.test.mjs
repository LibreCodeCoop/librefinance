// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import assert from 'node:assert/strict'
import test from 'node:test'
import { batches, decision, defaultAction, rowActions, rowProblem, sheetProblem, updateAll } from '../../src/recordImport.js'

const match = (id, changes = [{ field: 'email', from: 'a', to: 'b' }]) => ({ id, name: 'Ana ' + id, by: 'name', fingerprint: 'f' + id, changes })
const row = (number, status, matches = []) => ({ row: number, status, matches, errors: [] })
const values = (...args) => rowActions(...args).map(action => action.value)

test('only new rows are created without a choice', () => {
  assert.equal(defaultAction(row(2, 'new')), 'create')
  for (const status of ['duplicate', 'imported', 'invalid']) assert.equal(defaultAction(row(2, status, [match(1)])), 'skip')
})

test('the choices follow the row', () => {
  assert.deepEqual(values(row(2, 'invalid'), 'contacts'), [])
  assert.deepEqual(values(row(2, 'duplicate', [match(1), match(2, [])]), 'contacts'), ['skip', 'update:1', 'create'])
  assert.deepEqual(values(row(2, 'duplicate', [match(1)]), 'items'), ['skip', 'update:1'])
  assert.deepEqual(values(row(2, 'imported', [match(1)]), 'contacts'), ['skip', 'update:1'])
})

test('a decision carries what the person saw', () => {
  const found = row(3, 'duplicate', [match(7), match(8)])
  assert.deepEqual(decision(found, 'update:8'), { row: 3, action: 'update', id: 8, fingerprint: 'f8' })
  assert.deepEqual(decision(found, 'create'), { row: 3, action: 'create', seen: [7, 8] })
  assert.deepEqual(decision(found, 'skip'), { row: 3, action: 'skip' })
})

test('update all leaves the ambiguous and the equal alone', () => {
  const rows = [row(2, 'duplicate', [match(1)]), row(3, 'duplicate', [match(1), match(2)]), row(4, 'duplicate', [match(3, [])]), row(5, 'invalid', [match(4)])]
  assert.deepEqual(updateAll(rows, { 3: 'create' }), { 2: 'update:1', 3: 'create' })
})

test('rows go in batches of 100 without the invalid ones', () => {
  const rows = Array.from({ length: 205 }, (_, index) => row(index + 2, index === 0 ? 'invalid' : 'new'))
  assert.deepEqual(batches(rows, {}).map(batch => batch.length), [100, 100, 4])
  assert.equal(batches(rows, { 3: 'skip' })[0][0].action, 'skip')
})

test('unknown codes stay readable', () => {
  assert.equal(sheetProblem('permission_denied'), null)
  assert.ok(sheetProblem('sheet_not_csv'))
  assert.ok(rowProblem('something_new'))
})
