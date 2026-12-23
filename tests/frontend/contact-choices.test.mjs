// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { contactOptions, contactRows, isIdleContact, recentSince } from '../../src/contactChoices.js'
import { contactFilterOptions } from '../../src/listFilterOptions.js'

const contact = (id, name, last_used_on, extra = {}) => ({ id, name, last_used_on, has_planned: false, active: true, ...extra })
const since = recentSince('2026-12-23', 2)
const ids = rows => rows.map(row => row.heading ?? (row.showAll ? 'all:' + row.showAll : row.value))
const many = [
  ...Array.from({ length: 10 }, (_, i) => contact(i + 1, 'Ativo ' + String.fromCharCode(65 + i), '2026-0' + (i % 9 + 1) + '-10')),
  contact(20, 'Conceição Antiga', '2019-03-01'), contact(21, 'Nunca Usado', null),
]

test('the period is counted back from today; zero never hides', () => {
  assert.equal(since, '2024-12-23')
  assert.equal(recentSince('2026-12-23'), '2024-12-23')
  assert.equal(recentSince('2026-12-23', 0), '')
  assert.equal(isIdleContact(contact(1, 'A', '2024-12-23'), since), false)
  assert.equal(isIdleContact(contact(1, 'A', '2024-12-22'), since), true)
  assert.equal(isIdleContact(contact(1, 'A', null), since), true)
  assert.equal(isIdleContact(contact(1, 'A', '2019-01-01', { has_planned: true }), since), false)
  assert.equal(isIdleContact({ id: 1, name: 'Just registered' }, since), false)
  assert.equal(isIdleContact(contact(1, 'A', '2001-01-01'), ''), false)
})

test('the list opens with the last used contacts, then the others in use by name', () => {
  const rows = contactRows(contactOptions(many, { since }))
  assert.deepEqual(ids(rows), ['recent', 9, 8, 7, 6, 5, 'others', 1, 2, 3, 4, 10, 'all:2'])
})

test('"show all" lists everyone and typing finds contacts out of use', () => {
  const options = contactOptions(many, { since })
  const all = contactRows(options, { all: true })
  assert.equal(all.filter(row => row.contact).length, 12)
  assert.ok(!all.some(row => row.showAll))
  const found = contactRows(options, { search: ' conceicao' })
  assert.deepEqual(ids(found), [20])
  assert.equal(found[0].idle, true)
})

test('the selected contact is listed even when out of use', () => {
  assert.ok(ids(contactRows(contactOptions(many, { since, selected: 20 }), { selected: 20 })).includes(20))
})

test('a short list has no sections and keeps the choice without a contact first', () => {
  const options = contactFilterOptions([contact(2, 'Beta', '2026-01-01'), contact(1, 'Alfa', '2025-01-01'),
    contact(3, 'Velho', '2010-01-01')], 0, [], since)
  assert.deepEqual(ids(contactRows(options)), [0, 1, 2, 'all:1'])
})

test('reports also find archived contacts, marked and out of the opening list', () => {
  const archived = [contact(1, 'Alfa', '2026-01-01'), contact(2, 'Beta', '2026-01-01', { active: false })]
  assert.deepEqual(contactOptions(archived, { since }).map(o => o.value), [1])
  const options = contactOptions(archived, { since, archived: true })
  assert.deepEqual(ids(contactRows(options)), [1, 'all:1'])
  assert.equal(contactRows(options, { search: 'beta' })[0].archived, true)
})
