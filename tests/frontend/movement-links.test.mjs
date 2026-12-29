// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { chosenTotal, documentChoices, movementChoices, namesContact, shiftDate } from '../../src/movementLinks.js'

const movement = (sourceId, amountMinor, date, extra = {}) => ({ source: 'journal', sourceId, amountMinor, date,
  accountId: 1, description: 'Synthetic transfer', counterparty: null, ...extra })

test('a bank text names a contact by the first name and one more', () => {
  assert.equal(namesContact('SYNTHIA MARIA DOS EXEMPLOS', 'Synthia M. dos Exemplos'), true)
  assert.equal(namesContact('SYNTHIA OUTRA', 'Synthia dos Exemplos'), false)
  assert.equal(namesContact('JOSE DOS EXEMPLOS', 'Synthia dos Exemplos'), false)
  assert.equal(namesContact('PIX ÁGUA', 'Agua'), true)
  assert.equal(namesContact('anything', ''), false)
})

test('movements that fit come with the ones naming the contact first, then the newest', () => {
  const rows = [
    movement(1, -400000, '2026-12-14', { counterparty: 'SYNTHIA MARIA DOS EXEMPLOS' }),
    movement(2, -100, '2026-12-22'),
    { ...movement(3, -117668, '2026-12-21', { counterparty: 'SYNTHIA MARIA DOS EXEMPLOS' }), source: 'statement' },
    movement(4, -600000, '2026-12-23'),
    movement(5, -100, '2026-12-23', { accountId: null }),
    movement(2, -100, '2026-12-22'),
  ]
  const found = movementChoices(rows, 517668, 'Synthia dos Exemplos')
  assert.deepEqual(found.map(item => item.key), ['statement:3', 'journal:1', 'journal:2'])
  assert.equal(chosenTotal(found.slice(0, 2)), 517668)
  assert.deepEqual(movementChoices(rows, 517668, '', false).map(item => item.sourceId), [2, 1])
})

test('documents with room for the movement come with its payee and the same amount first', () => {
  const record = (id, contact_id, total_minor, paid_minor = 0, due_on = '2026-12-11') => ({ id, contact_id, total_minor, paid_minor, due_on })
  const names = { 7: 'Synthia dos Exemplos', 8: 'Other supplier' }
  const found = documentChoices([record(1, 8, 400000), record(2, 8, 900000), record(3, 7, 517668), record(4, 7, 517668, 200000), record(3, 7, 517668)],
    movement(1, -400000, '2026-12-14', { counterparty: 'SYNTHIA MARIA DOS EXEMPLOS' }), id => names[id])
  assert.deepEqual(found.map(item => [item.id, item.leftMinor]), [[3, 117668], [1, 0], [2, 500000]])
})

test('a date is moved across months', () => {
  assert.equal(shiftDate('2026-01-10', -45), '2025-11-26')
})
