// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { amountParser, categoryFilterOptions, contactFilterOptions, searchText } from '../../src/listFilterOptions.js'

test('category choices show the full path, sorted, after the "all" choice', () => {
  const options = categoryFilterOptions([
    { id: 2, name: 'Energia', parent_id: 1, kind: 'expense' },
    { id: 1, name: 'Dispêndio', parent_id: null, kind: 'expense' },
    { id: 3, name: 'Serviços', parent_id: null, kind: 'income' },
  ])
  assert.deepEqual(options.map(o => o.value), [0, 1, 2, 3])
  assert.equal(options[2].label, 'Dispêndio › Energia')
  assert.equal(options[2].color, '#64748B')
  assert.deepEqual(categoryFilterOptions([], 'income').map(o => o.value), [0])
  assert.deepEqual(categoryFilterOptions([{ id: 3, name: 'S', parent_id: null, kind: 'income' },
    { id: 4, name: 'E', parent_id: null, kind: 'expense' }], 'income').map(o => o.value), [0, 3])
})

test('contact choices are sorted by name and tolerate a missing list', () => {
  assert.deepEqual(contactFilterOptions([{ id: '9', name: 'Zeta' }, { id: 4, name: 'Alfa' }]).map(o => o.value), [0, 4, 9])
  assert.deepEqual(contactFilterOptions(undefined).map(o => o.value), [0])
})

test('contacts past the first page are choices too, each once', () => {
  const first = [{ id: 4, name: 'Alfa' }]
  const more = [{ id: 4, name: 'Alfa' }, { id: 113, name: 'Daiane' }]
  assert.deepEqual(contactFilterOptions(first, 0, more).map(o => o.value), [0, 4, 113])
})

test('a search ignores case and accents', () => {
  assert.equal(searchText('  Conceição '), 'conceicao')
  assert.ok(searchText('Daiane Ávila').includes(searchText('AVI')))
})

test('archived contacts are left out unless they are the applied filter', () => {
  const contacts = [{ id: 4, name: 'Vitor', active: false }, { id: 26, name: 'Vitor', active: true }]
  assert.deepEqual(contactFilterOptions(contacts).map(o => o.value), [0, 26])
  assert.deepEqual(contactFilterOptions(contacts, 4).map(o => o.value), [0, 4, 26])
})

test('amount bounds are magnitudes; unreadable text is null', () => {
  const parse = amountParser(text => {
    if (text === 'x') throw new Error('bad')
    return Math.round(Number(text.replace(',', '.')) * 100)
  })
  assert.equal(parse('12,34'), 1234)
  assert.equal(parse('-5'), 500)
  assert.equal(parse('x'), null)
  assert.equal(parse('1e300'), null)
})
