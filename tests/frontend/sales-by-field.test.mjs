// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { groupLabel, groupingFields, salesByFieldCsv } from '../../src/salesByField.js'

test('only active fields with repeating values group sales', () => {
  assert.deepEqual(groupingFields([
    { id: 1, label: 'Vendedor', type: 'select', active: true }, { id: 2, label: 'Nota', type: 'integer', active: true },
    { id: 3, label: 'Antigo', type: 'select', active: false }, { id: 4, label: 'Pessoa', type: 'contact', active: true },
  ]), [{ value: 1, label: 'Vendedor' }, { value: 4, label: 'Pessoa' }])
})

test('a contact shows its name, and a missing one its number', () => {
  assert.equal(groupLabel({ value: 7, label: 'Ana' }), 'Ana')
  assert.equal(groupLabel({ value: 7, label: null }), '#7')
  assert.equal(groupLabel({ value: 'Bia', label: 'Bia' }), 'Bia')
})

test('the CSV keeps exact amounts and neutralizes formulas', () => {
  const item = { value: 'Ana', label: 'Ana', number: '=1+1', contactName: 'A "B", C', issueOn: '2026-11-03', dueOn: '2026-12-10',
    status: 'paid', currency: 'BRL', invoicedMinor: 100001, cancelledMinor: 0, receivedMinor: -5, openMinor: 0, overdueMinor: 0 }
  const lines = salesByFieldCsv('Vendedor', [item]).split('\r\n')
  assert.equal(lines[1], `Ana,'=1+1,"A ""B"", C",2026-11-03,2026-12-10,paid,BRL,100001,0,-5,0,0`)
  assert.throws(() => salesByFieldCsv('Vendedor', [{ ...item, openMinor: 0.5 }]))
})
