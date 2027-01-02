// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { derivedNature, mappingError, mappingOn, mappingRows } from '../../src/accountMappings.js'

const mappings = [
  { id: 1, accountId: 10, code: 'A', validFrom: '2025-01-01', validThrough: '2025-12-31' },
  { id: 2, accountId: 10, code: 'B', validFrom: '2026-01-01', validThrough: null },
  { id: 3, accountId: 12, code: 'C', validFrom: '2026-01-01', validThrough: null },
]

test('the code in force respects both ends of its period', () => {
  assert.equal(mappingOn(mappings, 10, '2024-12-31'), null)
  assert.equal(mappingOn(mappings, 10, '2025-01-01').code, 'A')
  assert.equal(mappingOn(mappings, '10', '2025-12-31').code, 'A')
  assert.equal(mappingOn(mappings, 10, '2026-01-01').code, 'B')
  assert.equal(mappingOn(mappings, 11, '2026-01-01'), null)
})

test('active leaves take a code; other accounts are listed only while they have one', () => {
  const accounts = [
    { id: 11, code: '2', active: true, kind: 'leaf' }, { id: 10, code: '1', active: true, kind: 'leaf' },
    { id: 12, code: '3', active: false, kind: 'leaf' }, { id: 13, code: '4', active: false, kind: 'leaf' },
    { id: 14, code: '5', active: true, kind: 'group' },
  ]
  assert.deepEqual(mappingRows(accounts, mappings, '2026-06-01').map(row => [row.account.id, row.mapping?.code ?? null, row.required]),
    [[10, 'B', true], [11, null, true], [12, 'C', false]])
})

test('nature follows the class and unknown failures stay generic', () => {
  assert.deepEqual(['asset', 'revenue', 'expense'].map(derivedNature), ['asset', 'result', 'result'])
  assert.match(mappingError('account_mapping_overlap'), /already has a code/)
  assert.equal(mappingError('something_else'), '')
})
