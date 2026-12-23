// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { accountConflict, mergeCandidates } from '../../src/contactMerge.js'

test('duplicates by name or document come first and selected; the kept contact is left out', () => {
  const kept = { id: 10, name: 'Exemplo Ação', tax_id: '000.000.001-91' }
  const list = mergeCandidates(kept, [
    { id: 30, name: 'Exemplo Ação Filho' },
    { id: 11, name: 'exemplo acao' },
    { id: 10, name: 'Exemplo Ação' },
    { id: 20, name: 'E. Ação', tax_id: '00000000191' },
  ])
  assert.deepEqual(list.map(c => [c.contact.id, c.likely]), [[11, true], [20, true], [30, false]])
})

test('a short or missing document never matches by itself', () => {
  const list = mergeCandidates({ id: 1, name: 'Synthetic', tax_id: '001' }, [{ id: 2, name: 'Other', tax_id: '001' }])
  assert.equal(list[0].likely, false)
})

test('contacts of two different accounts conflict', () => {
  assert.equal(accountConflict({ user_id: 'alice' }, { user_id: 'bob' }), true)
  assert.equal(accountConflict({ user_id: 'alice' }, { user_id: 'alice' }), false)
  assert.equal(accountConflict({ user_id: null }, { user_id: 'bob' }), false)
})
